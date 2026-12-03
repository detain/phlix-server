<?php

/**
 * Phlix media server component: Media Asset.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Media\MediaAsset;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * Removes a media item's derived-asset directories from the transcode tree.
 *
 * finding phlix-server-library-018: chapter thumbnails live under
 * `chapters/<itemId>/` and trickplay artefacts under `trickplay/<itemId>/`
 * (both rooted at the FfmpegRunner transcode dir). The delete paths that
 * remove the DB row left those subtrees behind forever, and a shrinking
 * chapter re-extraction left stale JPEGs under the old indices, served by
 * the marker rows that happened to survive plus any direct file access.
 *
 * Scope discipline: this class only ever touches the two named subtrees
 * (`chapters/<id>` and `trickplay/<id>`). Transcode segment directories are
 * owned by the streaming lanes and are never in its vocabulary — item ids
 * that do not fit the id grammar are refused rather than resolved.
 *
 * Posture: best-effort. The DB row is the authority; a failed or partial
 * file cleanup must never turn a successful delete into an error, so every
 * removal failure is logged and swallowed (mirrors the StatsCollector
 * recordChange posture in the delete paths that call this).
 *
 * @since S-server-library-15
 */
final class MediaAssetArtifactPruner
{
    /** @var string Chapter thumbnail subtree (relative to the transcode root). */
    public const CHAPTERS_SUBDIR = 'chapters';

    /** @var string Trickplay artefact subtree (relative to the transcode root). */
    public const TRICKPLAY_SUBDIR = 'trickplay';

    /**
     * Recursion cap for the subtree walk. Real subtrees are one directory of
     * files deep; the cap only exists so a pathological symlink/hardlink nest
     * can never drive unbounded recursion.
     *
     * @var int
     */
    private const MAX_DEPTH = 8;

    /** @var LoggerInterface */
    private LoggerInterface $logger;

    /**
     * @param string             $transcodeDir Absolute root of the transcode tree
     *        (the same value FfmpegRunner::getTranscodeDir() reports — the DI
     *        factory derives it from the runner so the two can never diverge).
     * @param LoggerInterface|null $logger     Optional logger; defaults to NullLogger.
     */
    public function __construct(private readonly string $transcodeDir, ?LoggerInterface $logger = null)
    {
        $this->logger = $logger ?? new NullLogger();
    }

    /**
     * Resolve one artifact directory, refusing anything that is not a plain
     * item id (path traversal, absolute paths, hidden names, separators).
     *
     * @param string $transcodeDir Transcode root.
     * @param string $subdir       One of the two named subtrees.
     * @param string $itemId       Media item id.
     * @return string|null The directory path, or null when the id is refused.
     */
    public static function artifactDir(string $transcodeDir, string $subdir, string $itemId): ?string
    {
        // The id grammar is the estate's UUID/short-id shape: no dot-leading
        // names (blocks '.' and '..'), no separators, no absolute paths.
        if (preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]*$/', $itemId) !== 1) {
            return null;
        }

        return $transcodeDir . '/' . $subdir . '/' . $itemId;
    }

    /**
     * Remove both derived-asset subtrees for one item (chapters + trickplay).
     *
     * Never throws; a missing subtree is a no-op, a failed removal is logged.
     */
    public function pruneItem(string $itemId): void
    {
        foreach ([self::CHAPTERS_SUBDIR, self::TRICKPLAY_SUBDIR] as $subdir) {
            $dir = self::artifactDir($this->transcodeDir, $subdir, $itemId);
            if ($dir === null) {
                $this->logger->warning('media-asset prune refused unsafe item id', [
                    'subdir' => $subdir,
                    'item_id' => $itemId,
                ]);
                continue;
            }

            $this->removeSubtree($dir);
        }
    }

    /**
     * Drop the item's whole chapter thumbnail directory so a regeneration
     * writes its new set into an empty tree (finding library-018: thumbnails
     * are keyed by list INDEX, so a shrunk re-extraction leaves the stale
     * higher-index JPEGs on disk). No-op when the directory does not exist;
     * never creates it.
     *
     * Trickplay needs no truncate: its artefacts use fixed filenames and are
     * overwritten in place by each generation pass.
     */
    public function truncateChapters(string $itemId): void
    {
        $dir = self::artifactDir($this->transcodeDir, self::CHAPTERS_SUBDIR, $itemId);
        if ($dir === null) {
            $this->logger->warning('media-asset truncate refused unsafe item id', ['item_id' => $itemId]);
            return;
        }

        if (!is_dir($dir)) {
            return;
        }

        $this->removeSubtree($dir);
    }

    /**
     * Remove one resolved subtree, logging (never throwing) on trouble.
     *
     * @param string $dir Absolute directory path already resolved by artifactDir().
     */
    private function removeSubtree(string $dir): void
    {
        try {
            self::removeTree($dir, 0);

            if (is_dir($dir)) {
                $this->logger->warning('media-asset prune left residue', ['dir' => $dir]);
            }
        } catch (Throwable $e) {
            $this->logger->warning('media-asset prune failed', [
                'dir' => $dir,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Recursive delete. Symlinks are unlinked, never followed, so a planted
     * link out of the subtree cannot escape it; the depth cap bounds the walk
     * against pathological nesting inside the subtree itself.
     *
     * @param string $path  File or directory to remove.
     * @param int    $depth Current recursion depth.
     */
    private static function removeTree(string $path, int $depth): void
    {
        // [S-server-library-15 fix1] (r1 minor): is_dir() follows links, so a
        // symlink AT the subtree root would be entered and its target's
        // contents deleted — unlink the link itself and never descend.
        if (is_link($path)) {
            @unlink($path);

            return;
        }

        if (!is_dir($path)) {
            return;
        }

        if ($depth >= self::MAX_DEPTH) {
            return;
        }

        $entries = @scandir($path);
        if ($entries === false) {
            return;
        }

        foreach (array_diff($entries, ['.', '..']) as $entry) {
            $child = $path . '/' . $entry;
            if (is_link($child)) {
                @unlink($child);
                continue;
            }

            if (is_dir($child)) {
                self::removeTree($child, $depth + 1);
                continue;
            }

            @unlink($child);
        }

        @rmdir($path);
    }
}
