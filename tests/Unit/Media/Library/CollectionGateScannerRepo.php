<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Library;

use Phlix\Media\Library\ItemRepository;
use Workerman\MySQL\Connection;

/**
 * Minimal self-contained scanner repo double for the S33 auto-collections gate
 * test ({@see MediaScannerAutoCollectionsTest}).
 *
 * Extends the real {@see ItemRepository} so {@see ItemRepository::upsertByPath()}
 * find-or-create logic is genuine, but overrides the handful of read/write
 * methods the movie-leaf scan path touches so no query ever reaches the mock
 * Connection:
 *   - findByPath()/findPathsMap()/findTopLevelByCanonical() → "brand new file";
 *   - create() → store the row and return its id;
 *   - findById() → return the created row WITH a `tmdb_id` injected (when one is
 *     configured), which is the precondition the scanner's per-item
 *     collection-JOB-ENQUEUE block (S215) checks before it enqueues a
 *     {@see \Phlix\Media\CollectionJob}. Pass null as $tmdbId to simulate an
 *     UNMATCHED item — the enqueue precondition must then keep the queue empty.
 *
 * S215: also counts findById() invocations so the gate test can prove a
 * disabled library skips the whole block — including the item lookup — exactly
 * as the S33 gate contract states.
 *
 * In its OWN PSR-4 file (rather than inline in the test) so it is autoloadable
 * independently and each file holds a single class (PSR-12).
 */
final class CollectionGateScannerRepo extends ItemRepository
{
    /** @var array<int, array<string, mixed>> */
    private array $store = [];

    private int $seq = 0;

    private ?int $tmdbId;

    /** Number of findById() calls made by the scan (gate-skip proof, S215). */
    private int $findByIdCalls = 0;

    public function __construct(Connection $db, ?int $tmdbId)
    {
        parent::__construct($db);
        $this->tmdbId = $tmdbId;
    }

    public function findByIdCalls(): int
    {
        return $this->findByIdCalls;
    }

    #[\Override]
    public function findByPath(string $path, ?string $libraryId = null): ?array
    {
        return null;
    }

    /**
     * @param array<int, string> $paths
     * @return array<string, array<string, mixed>>
     */
    #[\Override]
    public function findPathsMap(array $paths, ?string $libraryId = null): array
    {
        return [];
    }

    #[\Override]
    public function findTopLevelByCanonical(string $libraryId, string $type, string $canonicalKey): ?array
    {
        return null;
    }

    /**
     * @param array<string, mixed> $data
     */
    #[\Override]
    public function create(array $data): string
    {
        $id = 'id-' . (++$this->seq);
        $this->store[] = [
            'id' => $id,
            'library_id' => $data['library_id'] ?? null,
            'parent_id' => $data['parent_id'] ?? null,
            'name' => $data['name'] ?? null,
            'type' => $data['type'] ?? null,
            'path' => $data['path'] ?? null,
            'metadata_json' => $data['metadata_json'] ?? [],
        ];
        return $id;
    }

    #[\Override]
    public function findById(string $id): ?array
    {
        $this->findByIdCalls++;
        foreach ($this->store as $item) {
            if (($item['id'] ?? null) === $id) {
                $meta = is_array($item['metadata_json'] ?? null) ? $item['metadata_json'] : [];
                if ($this->tmdbId !== null) {
                    // Inject the tmdb_id the scanner's collection-enqueue precondition requires.
                    $meta['tmdb_id'] = $this->tmdbId;
                    $item['metadata_json'] = $meta;
                }
                return $item;
            }
        }
        return null;
    }

    /** @return array<int, array<string, mixed>> */
    public function items(): array
    {
        return $this->store;
    }
}
