<?php

/**
 * Phlix media server component: Library.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Media\Library;

use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Playlists\LibraryUpdated;
use Psr\EventDispatcher\EventDispatcherInterface;

/**
 * FolderWatcher monitors filesystem directories for media file changes.
 *
 * This class tracks multiple library paths and detects when files are added,
 * modified, or deleted by calculating directory checksums. It uses mtime-based
 * change detection for efficiency. When changes are detected, it dispatches
 * LibraryUpdated events to notify subscribers (such as SmartPlaylistRefreshHandler).
 *
 * @author Phlix Development Team
 * @version 1.0.0
 * @description Filesystem watcher for detecting media library changes
 * @see LibraryManager For library management operations
 * @see MediaScanner For media file scanning
 * @see SmartPlaylistRefreshHandler For handling library updates
 *
 * Containment (S-library-03): the checksum walk skips symlinked entries — files
 * AND directories alike — so a link created inside a watched path neither moves
 * the checksum nor smuggles an out-of-root mtime into it.
 *
 * Extras scope (S-library-03, finding library-043): this watcher emits only
 * LibraryUpdated. There is no extras-change producer anywhere in the estate for
 * it to signal into, so the previously dead `shouldRescanExtras()` gate helper
 * was DELETED rather than left as a public surface implying a feature that does
 * not exist. If an extras-rescan signal is ever introduced, re-add the gate in
 * the same change that produces the signal — never as a dangling claim again.
 */
class FolderWatcher
{
    /** @var StructuredLogger Logger instance for structured logging */
    private StructuredLogger $logger;

    /** @var EventDispatcherInterface|null PSR-14 event dispatcher for library events */
    private ?EventDispatcherInterface $eventDispatcher = null;

    /** @var array<string, array{library_id: string, paths: array<string>}> Watched path information keyed by path */
    private array $watchedPaths = [];

    /** @var array<string, string> Directory checksum by path for change detection */
    private array $fileChecksums = [];

    /** @var int Interval in seconds between change checks */
    private int $checkInterval = 30;

    /**
     * Ceiling on the number of file entries one watched path may materialise.
     *
     * The checksum walk necessarily holds one `path:mtime` string per file
     * while it sorts (review server__srphp M3 sized a realistic large library
     * at 300-500k files); this ceiling is 2x above that cited scale and turns
     * a runaway walk into a loud, contained failure instead of an OOM in the
     * resident library-scan worker. {@see FolderWatchScheduler} catches
     * Throwable around both entry points, and (since rider R-SERVER-07)
     * {@see LibraryManager::createLibrary()} catches it around the creation-
     * time kick, so an over-cap directory is logged and backed off — never
     * silently watched with a truncated checksum, and never a 500 over an
     * INSERT that already landed.
     */
    private const MAX_WATCHED_FILES_PER_PATH = 1000000;

    /** @var int Watch cap currently in force, see {@see setMaxWatchedFilesPerPath()} */
    private int $maxWatchedFilesPerPath = self::MAX_WATCHED_FILES_PER_PATH;

    /**
     * Constructor for FolderWatcher.
     *
     * @param StructuredLogger|null $logger Optional custom logger, creates default if not provided
     * @param EventDispatcherInterface|null $eventDispatcher Optional PSR-14 dispatcher for LibraryUpdated events
     *
     * @since 0.14.0
     */
    public function __construct(
        ?StructuredLogger $logger = null,
        ?EventDispatcherInterface $eventDispatcher = null
    ) {
        $this->logger = $logger ?? $this->createDefaultLogger();
        $this->eventDispatcher = $eventDispatcher;
    }

    /**
     * The shared MEDIA-channel logger — not a private one in a temp directory.
     *
     * The old body `mkdir()`ed a `sys_get_temp_dir()/phlix_media_<uniqid>`
     * directory on every construction and pointed a private `StructuredLogger`
     * at a log file inside it — a per-instance leak that survived for the life
     * of the worker. `LoggerFactory::get()` returns one cached instance per
     * channel, so the whole family shares a single logger.
     *
     * @return StructuredLogger The shared MEDIA channel logger, routed by
     *         `config/logger.php` to `.logs/app.log` and `.logs/error.log` —
     *         an install-dir destination that creates no directory.
     */
    private function createDefaultLogger(): StructuredLogger
    {
        return LoggerFactory::get(LogChannels::MEDIA);
    }

    /**
     * Starts watching the specified paths for changes.
     *
     * Calculates initial checksum for each path to establish baseline.
     *
     * @param string $libraryId The library's unique identifier to associate with watched paths
     * @param array<string> $paths Array of filesystem paths to watch
     * @return void
     *
     * @example
     * ```php
     * $watcher->watch('library-123', ['/mnt/media/movies', '/mnt/media/shows']);
     * ```
     */
    public function watch(string $libraryId, array $paths): void
    {
        foreach ($paths as $path) {
            if (!is_dir($path)) {
                $this->logger->warning('Cannot watch non-existent path', ['path' => $path]);
                continue;
            }

            $this->watchedPaths[$path] = [
                'library_id' => $libraryId,
                'paths' => $paths,
            ];

            // Initial checksum scan
            $this->fileChecksums[$path] = $this->calculateDirectoryChecksum($path);

            $this->logger->info('Started watching path', ['path' => $path, 'library_id' => $libraryId]);
        }
    }

    /**
     * Stops watching all paths associated with a library.
     *
     * @param string $libraryId The library's unique identifier
     * @return void
     */
    public function unwatch(string $libraryId): void
    {
        foreach ($this->watchedPaths as $path => $info) {
            if ($info['library_id'] === $libraryId) {
                unset($this->watchedPaths[$path], $this->fileChecksums[$path]);
                $this->logger->info('Stopped watching path', ['path' => $path]);
            }
        }
    }

    /**
     * Checks all watched paths for changes since last check.
     *
     * When changes are detected, dispatches LibraryUpdated events to
     * notify subscribers such as SmartPlaylistRefreshHandler.
     *
     * The production driver ({@see FolderWatchScheduler}) does NOT call this:
     * it calls {@see checkLibrary()}, one library per timer tick, because
     * walking every watched directory in one call would block the library-scan
     * worker's event loop for the sum of them. This all-libraries form has no
     * production caller today and is retained as the check-everything entry
     * point; it is exercised by the unit tests.
     *
     * @return array<int, array{library_id: string, path: string, change_detected: bool}> Array of changes detected
     *
     * @example
     * ```php
     * $changes = $watcher->checkForChanges();
     * foreach ($changes as $change) {
     *     echo "Change detected in: {$change['path']}";
     * }
     * ```
     *
     * @since 0.14.0
     */
    public function checkForChanges(): array
    {
        $changes = [];

        foreach ($this->watchedPaths as $path => $info) {
            $change = $this->checkPath($path, $info['library_id']);
            if ($change !== null) {
                $changes[] = $change;
            }
        }

        return $changes;
    }

    /**
     * Checks only the watched paths belonging to one library.
     *
     * Same semantics as {@see checkForChanges()} — re-checksum, update the
     * stored checksum, dispatch {@see LibraryUpdated} per changed path — but
     * restricted to a single library, so a caller can spread the work of many
     * libraries across several turns of an event loop instead of walking every
     * watched directory in one blocking call.
     *
     * A library that was never passed to {@see watch()} yields an empty array
     * and does no filesystem work.
     *
     * @param string $libraryId The library's unique identifier
     * @return array<int, array{library_id: string, path: string, change_detected: bool}> Changes detected
     *
     * @see FolderWatchScheduler The production caller
     *
     * @since 0.14.0
     */
    public function checkLibrary(string $libraryId): array
    {
        $changes = [];

        foreach ($this->watchedPaths as $path => $info) {
            if ($info['library_id'] !== $libraryId) {
                continue;
            }

            $change = $this->checkPath($path, $libraryId);
            if ($change !== null) {
                $changes[] = $change;
            }
        }

        return $changes;
    }

    /**
     * Re-checksums one watched path and dispatches on change.
     *
     * @param string $path The watched path to re-check
     * @param string $libraryId The library the path belongs to
     * @return array{library_id: string, path: string, change_detected: bool}|null
     *     The change record, or null when the checksum is unchanged
     */
    private function checkPath(string $path, string $libraryId): ?array
    {
        $newChecksum = $this->calculateDirectoryChecksum($path);

        if ($newChecksum === ($this->fileChecksums[$path] ?? null)) {
            return null;
        }

        $this->fileChecksums[$path] = $newChecksum;

        // Dispatch LibraryUpdated event for smart playlist refresh
        $this->dispatchLibraryUpdated($libraryId, $path);

        return [
            'library_id' => $libraryId,
            'path' => $path,
            'change_detected' => true,
        ];
    }

    /**
     * Dispatches a LibraryUpdated event to the event dispatcher.
     *
     * @param string $libraryId The library that was updated
     * @param string $path The path that triggered the update
     * @return void
     *
     * @since 0.14.0
     */
    private function dispatchLibraryUpdated(string $libraryId, string $path): void
    {
        if ($this->eventDispatcher === null) {
            return;
        }

        $event = new LibraryUpdated($libraryId, $path);
        $this->eventDispatcher->dispatch($event);
    }

    /**
     * Calculates a checksum for a directory based on file paths and modification times.
     *
     * The digest is the md5 of the sorted `path:mtime` entries — the same
     * bytes as the historical `md5(implode(...))` form, because streaming a
     * hash context over a sequence yields the digest of the concatenation.
     * The entries are folded one at a time through hash_init/hash_update/
     * hash_final instead of first being concatenated into one whole-tree
     * string: the file list is materialised once (it must be sorted), the
     * duplicated megabyte copy is never built (review server__srphp M3 —
     * two O(library size) materialisations per poll in a resident worker).
     *
     * Past {@see self::MAX_WATCHED_FILES_PER_PATH} files the walk fails loud
     * rather than growing the list without bound; a truncated checksum would
     * silently mis-detect every later change, which is worse than none.
     *
     * @param string $path The directory path to calculate checksum for
     * @return string The MD5 checksum string
     *
     * @throws \RuntimeException when the directory holds more files than the
     *                           watch cap in force
     */
    private function calculateDirectoryChecksum(string $path): string
    {
        $iterator = new \RecursiveIteratorIterator(
            new \RecursiveDirectoryIterator($path, \RecursiveDirectoryIterator::SKIP_DOTS)
        );

        $files = [];
        foreach ($iterator as $file) {
            if (!$file instanceof \SplFileInfo) {
                continue;
            }
            // S-library-03: symlinked entries never enter the checksum — the
            // baseline walk and the re-check walk share this one link-skipping
            // policy, so creating or deleting a link inside a watched path
            // cannot raise a spurious LibraryUpdated, and no link target's
            // mtime outside the library is ever consulted.
            if (is_link($file->getPathname())) {
                continue;
            }
            if ($file->isFile()) {
                if (count($files) >= $this->maxWatchedFilesPerPath) {
                    throw new \RuntimeException(sprintf(
                        'Refusing to checksum %s: it holds more than %d files (the watch cap). '
                        . 'Raise the cap via setMaxWatchedFilesPerPath() or watch a smaller path.',
                        $path,
                        $this->maxWatchedFilesPerPath
                    ));
                }
                $files[] = $file->getPathname() . ':' . $file->getMTime();
            }
        }

        sort($files);

        $hash = hash_init('md5');
        foreach ($files as $entry) {
            hash_update($hash, $entry);
        }

        return hash_final($hash);
    }

    /**
     * Gets all currently watched paths with their library associations.
     *
     * @return array<string, array{library_id: string, paths: array<string>}> Watched paths information
     */
    public function getWatchedPaths(): array
    {
        return $this->watchedPaths;
    }

    /**
     * Sets the interval between change detection checks.
     *
     * @param int $seconds Interval in seconds
     * @return void
     */
    public function setCheckInterval(int $seconds): void
    {
        $this->checkInterval = $seconds;
    }

    /**
     * Gets the configured interval between change detection checks.
     *
     * @return int Interval in seconds
     */
    public function getCheckInterval(): int
    {
        return $this->checkInterval;
    }

    /**
     * Sets the ceiling on file entries one watched path may materialise.
     *
     * Exists for the same reason as {@see setCheckInterval()} — a tuning seam
     * exercised by the tests — while the shipped default stays the class
     * ceiling {@see self::MAX_WATCHED_FILES_PER_PATH}.
     *
     * @param int $max Files allowed per watched path before the walk fails loud
     * @return void
     */
    public function setMaxWatchedFilesPerPath(int $max): void
    {
        $this->maxWatchedFilesPerPath = $max;
    }

    /**
     * Gets the watch cap currently in force.
     *
     * @return int Files allowed per watched path before the walk fails loud
     */
    public function getMaxWatchedFilesPerPath(): int
    {
        return $this->maxWatchedFilesPerPath;
    }
}
