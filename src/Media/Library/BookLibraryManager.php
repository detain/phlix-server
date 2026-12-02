<?php

/**
 * Phlix media server component: Library.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Media\Library;

use Phlix\Common\Logger\StructuredLogger;
use Psr\Log\LoggerInterface;

/**
 * BookLibraryManager orchestrates book library scanning and metadata upsert.
 *
 * This class coordinates between the BookScanner for file discovery and
 * metadata extraction, and the ItemRepository for persistence. It handles
 * full library rescans and single-item upserts.
 *
 * @author Phlix Development Team
 * @version 1.0.0
 * @description Orchestrates book library scanning and metadata enrichment
 * @since 0.17.0
 */
class BookLibraryManager
{
    /** @var BookScanner Scanner for discovering book files */
    private BookScanner $scanner;

    /** @var ItemRepository Repository for media item persistence */
    private ItemRepository $itemRepo;

    /** @var BookProgressStore|null Progress store for per-user tracking */
    private ?BookProgressStore $progressStore = null;

    /** @var StructuredLogger|null Logger instance */
    private ?StructuredLogger $logger;

    /**
     * Sets the progress store for per-user reading progress tracking.
     *
     * @param BookProgressStore $progressStore Progress store for per-user tracking
     * @return void
     *
     * @since 0.17.0
     */
    public function setProgressStore(BookProgressStore $progressStore): void
    {
        $this->progressStore = $progressStore;
    }

    /**
     * Constructor for BookLibraryManager.
     *
     * @param BookScanner $scanner Book scanner for file discovery and metadata extraction
     * @param ItemRepository $itemRepo Repository for media item persistence
     * @param LoggerInterface|null $logger Optional logger
     * @param BookProgressStore|null $progressStore Optional progress store for per-user tracking
     *
     * @since 0.17.0
     */
    public function __construct(
        BookScanner $scanner,
        ItemRepository $itemRepo,
        ?LoggerInterface $logger = null,
        ?BookProgressStore $progressStore = null
    ) {
        $this->scanner = $scanner;
        $this->itemRepo = $itemRepo;
        $this->logger = $logger instanceof StructuredLogger ? $logger : null;
        $this->progressStore = $progressStore;
    }

    /**
     * Rescans a book library, removing existing items and re-importing.
     *
     * This performs a full refresh of the library:
     * 1. Removes all existing media items for the library
     * 2. Scans the library paths for book files
     * 3. Extracts metadata from each file
     * 4. Creates new media items in the repository
     *
     * @param string $libraryId The library's unique identifier
     * @param array<string> $paths Array of filesystem paths to scan
     * @param callable|null $onProgress Optional progress callback
     * @return ScanResult Result containing scan statistics
     *
     * @since 0.17.0
     */
    public function rescanLibrary(string $libraryId, array $paths = [], ?callable $onProgress = null): ScanResult
    {
        // hrtime(), not microtime() — monotonic elapsed interval (review r2 F6).
        $startTime = hrtime(true);

        // Remove existing items
        $this->itemRepo->deleteByLibrary($libraryId);

        $scanned = 0;
        $added = 0;
        $errors = 0;

        foreach ($paths as $path) {
            if (!is_dir($path)) {
                $this->logger?->warning('Library path does not exist', [
                    'library_id' => $libraryId,
                    'path' => $path,
                ]);
                continue;
            }

            foreach ($this->scanner->scanBookLibrary($libraryId, $path) as $item) {
                $scanned++;
                try {
                    $itemId = $this->itemRepo->create($item);
                    $added++;
                    $this->logger?->debug('Book scanned', [
                        'item_id' => $itemId,
                        'name' => $item['name'],
                        'path' => $item['path'],
                    ]);
                } catch (\Throwable $e) {
                    $errors++;
                    $this->logger?->error('Failed to create book item', [
                        'path' => $item['path'],
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        }

        $durationMs = (int) ((hrtime(true) - $startTime) / 1_000_000.0);

        $result = new ScanResult();
        $result->scanned = $scanned;
        $result->added = $added;
        $result->updated = 0;
        $result->durationMs = $durationMs;

        return $result;
    }

    /**
     * Upserts a single book, extracting and updating its metadata.
     *
     * If the book already exists (by path), updates its metadata.
     * Otherwise, creates a new media item.
     *
     * @param string $libraryId The library's unique identifier
     * @param string $path Absolute filesystem path to the book file
     * @return array<string, mixed>|null The created/updated media item, or null on failure
     *
     * @since 0.17.0
     */
    public function upsertBook(string $libraryId, string $path): ?array
    {
        // Check if already exists. 'book' is a deduped type (non-NULL path_hash),
        // so the fast pass resolves it; passing libraryId still scopes the lookup
        // correctly when the same path exists in another library.
        $existing = $this->itemRepo->findByPath($path, $libraryId);

        // Determine file extension and harvest metadata
        $extension = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        $metadata = match ($extension) {
            'epub' => $this->scanner->harvestEpub($path),
            'pdf' => $this->scanner->harvestPdf($path),
            'cbz' => $this->scanner->harvestCbz($path),
            default => [],
        };

        if (empty($metadata) && $extension !== 'epub' && $extension !== 'pdf' && $extension !== 'cbz') {
            return null;
        }

        $itemData = [
            'library_id' => $libraryId,
            'name' => $metadata['title'] ?? pathinfo($path, PATHINFO_FILENAME),
            'type' => 'book',
            'path' => $path,
            'metadata_json' => $metadata,
        ];

        if ($existing !== null) {
            // Update existing item
            /** @var string $existingId */
            $existingId = $existing['id'];
            $this->purgeStaleCover($existing, $metadata);
            $this->itemRepo->update($existingId, $itemData);
            $itemId = $existingId;
        } else {
            // Create new item
            $itemId = $this->itemRepo->create($itemData);
        }

        return $this->itemRepo->findById($itemId);
    }

    /**
     * Purges the cover file a superseded metadata row pointed at.
     *
     * S-library-04 (finding -016): the metadata-write path used to mint a NEW
     * `sys_get_temp_dir()/phlix_cover_<uniqid>.<ext>` file on every harvest
     * while the previous one stayed on disk forever — /tmp grew unboundedly
     * under rescan-after-rescan. This cleanup deletes the old file when an
     * upsert replaces the reference, recognising only the two safe shapes:
     * the legacy temp pattern and the {@see BookScanner::COVER_DIR_NAME}
     * managed directory (whose per-book name changes when a cover extension
     * changes). Arbitrary database paths are NEVER unlinked.
     *
     * Note: {@see rescanLibrary()} deletes the library's rows wholesale before
     * re-creating them, so {@see upsertBook()} is the only row-level
     * metadata-write path carrying a superseded reference.
     *
     * @param array<string, mixed> $existing     The pre-update hydrated item row.
     * @param array<string, mixed> $newMetadata  The metadata about to be written.
     */
    private function purgeStaleCover(array $existing, array $newMetadata): void
    {
        $existingMetadata = $existing['metadata'] ?? null;
        if (!is_array($existingMetadata)) {
            return;
        }

        $old = $existingMetadata['cover_path'] ?? null;
        if (!is_string($old) || $old === '') {
            return;
        }

        $new = $newMetadata['cover_path'] ?? null;
        if (is_string($new) && $new === $old) {
            // Reference survived the write (managed name is deterministic per
            // book+extension); nothing to purge.
            return;
        }

        $tempPattern = sys_get_temp_dir() . '/phlix_cover_';
        $isManaged = basename(dirname($old)) === BookScanner::COVER_DIR_NAME;
        if (!str_starts_with($old, $tempPattern) && !$isManaged) {
            return;
        }

        if (is_file($old) && @unlink($old)) {
            $this->logger?->debug('Purged stale book cover on metadata write', ['path' => $old]);
        }
    }

    /**
     * Gets user's progress for a book.
     *
     * @param string $userId The user's unique identifier
     * @param string $bookId The book's unique identifier
     * @return BookProgress The user's progress (fresh progress if none exists)
     *
     * @since 0.17.0
     */
    public function getProgress(string $userId, string $bookId): BookProgress
    {
        if ($this->progressStore === null) {
            return BookProgress::fresh($bookId, $userId);
        }

        $progress = $this->progressStore->getProgress($userId, $bookId);

        if ($progress === null) {
            return BookProgress::fresh($bookId, $userId);
        }

        return $progress;
    }

    /**
     * Saves user's progress for a book.
     *
     * @param string $userId The user's unique identifier
     * @param string $bookId The book's unique identifier
     * @param BookProgress $progress The progress to save
     * @return void
     *
     * @since 0.17.0
     */
    public function saveProgress(string $userId, string $bookId, BookProgress $progress): void
    {
        if ($this->progressStore === null) {
            return;
        }

        $this->progressStore->saveProgress($progress);
    }
}
