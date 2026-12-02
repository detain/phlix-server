<?php

/**
 * Phlix media server component: Subtitles.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Media\Subtitles;

/**
 * Persisted WebVTT cache for EMBEDDED subtitle tracks (direct-play extraction).
 *
 * The on-demand endpoint ({@see \Phlix\Server\Http\Controllers\SubtitleController})
 * converts one embedded TEXT track to WebVTT with ffmpeg. Downloaded remote
 * subtitles are already persisted (SubtitleStorage normalises to `.vtt` on
 * store so serving is a trivial static read); the embedded path used to re-run
 * the extraction on EVERY request — a player that re-fetches `<track>` srcs
 * (seek, reload, Safari's per-track-mode toggling) paid a cold ffmpeg
 * transcode of the same unchanged track every time (minors M-SERVER-54(a)).
 *
 * Layout mirrors {@see SubtitleStorage}'s per-item-directory idiom under its
 * own `embedded/` root so the two namespaces never intermingle:
 *
 *     <base>/<itemId>/embedded-<index>-<mtime>-<size>.vtt
 *
 * The source-file fingerprint (mtime + size, supplied by the caller) is part
 * of the FILENAME, which is the invalidation idiom: replace or re-download the
 * media file and the fingerprint changes, the next request misses cleanly and
 * re-extracts, and the stale entry simply orphans (SubtitleStorage documents
 * the same orphan-tolerant posture — sweeping is not a request-path duty).
 *
 * ## Eviction: the two paths (S-server-stream-32)
 *
 *  - {@see self::deleteFor()} — the item-purge hook. Library maintenance that
 *    deletes an item's cached artifacts (the artwork-clear precedent in
 *    {@see \Phlix\Media\Library\LibraryManager::clearArtwork()}) also removes
 *    this item's whole embedded subtree here, so "extract then delete the
 *    item" leaves zero residue instead of orphaning VTTs forever.
 *  - {@see self::sweep()} — the age path. Orphaned generations (a re-download
 *    that changed the fingerprint) are invisible to the request path, so the
 *    maintenance queue periodically reclaims entries untouched for
 *    {@see self::DEFAULT_TTL_SECONDS}. Sweeping stays OUT of the request path
 *    exactly as the header always promised; it is a runner task, not a serve
 *    step.
 *
 * The base dir is INJECTED (never hard-wired) so tests point it at a temp
 * directory and never touch `/var`.
 *
 * @package Phlix\Media\Subtitles
 */
final class EmbeddedSubtitleCache
{
    /**
     * Default age after which the maintenance sweep reclaims a cached VTT.
     *
     * Seven days, deliberately generous: the sweep's job is residue, not
     * pressure — an entry a player has not re-requested in a full week (and
     * whose fingerprint generation can no longer be current across a weekly
     * re-download cadence) is cold enough to re-extract on a future miss at
     * the cost of ONE ffmpeg run, while anything genuinely in use survives
     * every sweep and only the truly abandoned generations ever leave.
     */
    public const DEFAULT_TTL_SECONDS = 604800;

    /**
     * Absolute base directory, normalised WITHOUT a trailing slash.
     */
    private readonly string $baseDir;

    /**
     * @param string $baseDir Root directory for cached embedded VTT files.
     *        Defaults to `<subtitle storage root>/embedded`; wired as
     *        `subtitles.storage_path` + `/embedded` by the container, injected
     *        as a temp dir in tests.
     */
    public function __construct(string $baseDir = '/var/subtitles/embedded')
    {
        $this->baseDir = rtrim($baseDir, '/');
    }

    /**
     * The configured base directory (no trailing slash).
     */
    public function baseDir(): string
    {
        return $this->baseDir;
    }

    /**
     * The cache-file path for one (item, track, source-fingerprint) triple.
     *
     * Pure path computation — nothing is created or read. The fingerprint is
     * deliberately part of the name (see class header) rather than stored
     * beside the content, so a changed source can never alias an old entry.
     *
     * @param string $itemId      Media item UUID (a path component — sanitised).
     * @param int    $index       Per-type subtitle ordinal (0:s:{index}).
     * @param int    $sourceMtime Source file mtime (unix seconds).
     * @param int    $sourceSize  Source file size (bytes).
     */
    public function pathFor(string $itemId, int $index, int $sourceMtime, int $sourceSize): string
    {
        $name = sprintf('embedded-%d-%d-%d.vtt', $index, $sourceMtime, $sourceSize);

        return $this->baseDir . DIRECTORY_SEPARATOR . $this->safeComponent($itemId, 'item')
            . DIRECTORY_SEPARATOR . $name;
    }

    /**
     * Read a cached VTT's content, or null when absent / unreadable.
     *
     * SECURITY (path traversal): like {@see SubtitleStorage::read()}, the
     * resolved real path MUST live under the base directory — a path that
     * escapes (or predates a base-dir change) is refused, never served.
     *
     * @param string $path Absolute path previously returned by {@see pathFor()}.
     */
    public function read(string $path): ?string
    {
        if ($path === '') {
            return null;
        }

        $real = realpath($path);
        if ($real === false) {
            return null;
        }

        $baseReal = realpath($this->baseDir);
        if ($baseReal === false || !str_starts_with($real, $baseReal . DIRECTORY_SEPARATOR)) {
            return null;
        }

        $content = @file_get_contents($real);

        return $content === false ? null : $content;
    }

    /**
     * Persist one extracted VTT, returning whether it stuck.
     *
     * Best-effort BY DESIGN: the caller already holds the extracted content in
     * memory and serves it this request; a cache-write failure (disk full,
     * read-only mount) must not turn a playable subtitle into a 500. The next
     * request then re-extracts — which is exactly the pre-cache behavior.
     *
     * The write is atomic in the house idiom (temp file in the destination
     * directory + rename) so a concurrent reader can never observe a partially
     * written VTT. Re-writing the same path (two racing cold extractions of
     * the same track) is content-identical and benign.
     *
     * @param string $path    Absolute destination from {@see pathFor()}.
     * @param string $content The cleaned WebVTT text.
     */
    public function write(string $path, string $content): bool
    {
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0o755, true) && !is_dir($dir)) {
            return false;
        }

        $tmp = $dir . DIRECTORY_SEPARATOR . basename($path) . '.tmp.' . getmypid();
        if (@file_put_contents($tmp, $content) === false) {
            @unlink($tmp);
            return false;
        }
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            return false;
        }

        return true;
    }

    /**
     * Remove EVERY cached entry for one item — the delete-path eviction hook.
     *
     * Mirrors the {@see \Phlix\Media\Storage\ArtworkStorage::deleteItemArtwork()}
     * precedent this class is hooked beside: the per-item directory is resolved
     * through the SAME {@see self::safeComponent()} sanitisation {@see pathFor()}
     * uses (a crafted id collapses to one in-jail component, never a traversal
     * segment) and re-checked against the jail via realpath before any unlink.
     * Every regular file inside the directory goes — current and orphaned
     * fingerprint generations, plus any atomic-write scratch a failed rename
     * left behind — then the emptied directory itself.
     *
     * Idempotent and fail-safe: a missing item directory is a clean no-op
     * (zero removed, nothing thrown), an unlinked-file failure is skipped, and
     * a directory that still holds anything (a subdirectory, or a file that
     * could not be unlinked) is LEFT in place rather than force-removed — the
     * next sweep passes over it again. Touches ONLY this cache's namespace.
     *
     * @param string $itemId Media item UUID (a path component — sanitised).
     *
     * @return int Number of files removed.
     */
    public function deleteFor(string $itemId): int
    {
        return $this->purgeItemDirectory($this->baseDir . DIRECTORY_SEPARATOR . $this->safeComponent($itemId, 'item'));
    }

    /**
     * Reclaim cache entries that have not been touched for `$ttlSeconds`.
     *
     * The age path for the orphan-tolerant posture this class's header always
     * documented: request-path misses simply re-extract, so stale generations
     * accrue silently and only a maintenance sweep (see
     * {@see \Phlix\Admin\Maintenance\MaintenanceTaskRunner::SWEEP_EMBEDDED_SUBTITLES})
     * ever takes the disk back. Files are aged by their own mtime — the moment
     * the VTT was (re)written — never by the fingerprint values embedded in
     * the NAME, which describe the SOURCE file, not the cache entry.
     *
     * Walks only this cache's own layout (per-item directories under the base,
     * flat inside them), unlinks `embedded-*.vtt` entries and their `.tmp.<pid>`
     * scratch older than the cutoff, and prunes item directories that end up
     * empty. Fail-safe throughout: an unreadable mtime or a refused unlink
     * skips the entry (a later sweep retries), and a base directory that does
     * not exist yet is a zero-removal no-op — an install that never extracted
     * a subtitle has nothing to sweep.
     *
     * @param int $ttlSeconds Age after which an entry is reclaimed; a negative
     *        request is clamped up to zero, which makes the sweep "everything
     *        strictly older than now" rather than a silent no-op.
     *
     * @return int Number of files removed.
     */
    public function sweep(int $ttlSeconds = self::DEFAULT_TTL_SECONDS): int
    {
        $cutoff = time() - max(0, $ttlSeconds);

        if (!is_dir($this->baseDir)) {
            return 0;
        }

        $items = scandir($this->baseDir);
        if ($items === false) {
            return 0;
        }

        $removed = 0;
        foreach ($items as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $dir = $this->baseDir . DIRECTORY_SEPARATOR . $entry;
            if (!is_dir($dir)) {
                // The layout only ever creates per-item directories; a stray
                // top-level file is not ours to age and not ours to remove.
                continue;
            }

            $removed += $this->ageOutItemDirectory($dir, $cutoff);
        }

        return $removed;
    }

    /**
     * Delete every regular file in one item directory, then remove the
     * directory if it is left empty. Shared body of {@see self::deleteFor()}.
     *
     * @param string $dir Candidate item directory, already component-sanitised
     *        by the caller but STILL jail-checked here (defense-in-depth — the
     *        realpath checks anchor to the base the operator actually has,
     *        surviving symlink swaps the sanitiser cannot see).
     */
    private function purgeItemDirectory(string $dir): int
    {
        if (!is_dir($dir)) {
            return 0;
        }

        if (!$this->isInsideJail($dir)) {
            return 0;
        }

        $files = scandir($dir);
        if ($files === false) {
            return 0;
        }

        $removed = 0;
        $emptied = true;
        foreach ($files as $file) {
            if ($file === '.' || $file === '..') {
                continue;
            }

            $path = $dir . DIRECTORY_SEPARATOR . $file;
            if (is_dir($path)) {
                // Our layout is flat; a subdirectory is foreign — keep the
                // parent too rather than risk removing someone else's tree.
                $emptied = false;
                continue;
            }

            if (@unlink($path)) {
                $removed++;
                continue;
            }

            $emptied = false;
        }

        if ($emptied) {
            @rmdir($dir);
        }

        return $removed;
    }

    /**
     * Unlink this namespace's aged entries in one item directory and prune it
     * when empty. Body of {@see self::sweep()}.
     *
     * @param string $dir Item directory inside the base (already an is_dir()).
     * @param int    $cutoff Unix time; files with mtime strictly below it age out.
     */
    private function ageOutItemDirectory(string $dir, int $cutoff): int
    {
        $files = scandir($dir);
        if ($files === false) {
            return 0;
        }

        $removed = 0;
        $emptied = true;
        foreach ($files as $file) {
            if ($file === '.' || $file === '..') {
                continue;
            }

            if (!self::isCacheEntry($file)) {
                // Not our name shape → not ours to age → the directory has
                // foreign content and must survive the sweep whole.
                $emptied = false;
                continue;
            }

            $path = $dir . DIRECTORY_SEPARATOR . $file;
            if (is_dir($path)) {
                $emptied = false;
                continue;
            }

            $mtime = @filemtime($path);
            if ($mtime === false || $mtime >= $cutoff) {
                // Unreadable age or still fresh: keep (a later sweep retries).
                $emptied = false;
                continue;
            }

            if (@unlink($path)) {
                $removed++;
                continue;
            }

            $emptied = false;
        }

        if ($emptied) {
            @rmdir($dir);
        }

        return $removed;
    }

    /**
     * Whether the name is one this cache writes — a `write()` destination from
     * {@see self::pathFor()} (`embedded-<index>-<mtime>-<size>.vtt`) or its
     * atomic-write scratch (`…​.vtt.tmp.<pid>`). The age filter uses NAME
     * (not just "any file") so a sweep can never age out anything a different
     * component later places inside this namespace.
     */
    private static function isCacheEntry(string $name): bool
    {
        return preg_match('/^embedded-[0-9]+-[0-9]+-[0-9]+\.vtt(\.tmp\.[0-9]+)?$/', $name) === 1;
    }

    /**
     * Realpath jail check shared by the eviction paths: the resolved path must
     * sit INSIDE the resolved base at DIRECTORY granularity (a shared-prefix
     * sibling is refused, matching {@see self::read()}).
     */
    private function isInsideJail(string $path): bool
    {
        $real = realpath($path);
        $baseReal = realpath($this->baseDir);

        return $real !== false
            && $baseReal !== false
            && str_starts_with($real, $baseReal . DIRECTORY_SEPARATOR);
    }

    /**
     * Reduce a caller-supplied string to a safe single path component.
     *
     * Strips directory separators and anything outside `[A-Za-z0-9._-]`, so an
     * item id can never introduce a traversal segment. Falls back to
     * `$fallback` when nothing usable remains. (Mirrors
     * {@see SubtitleStorage}'s private helper byte-for-byte in behavior; the
     * classes keep independent storage namespaces.)
     *
     * @param string $value    Raw value.
     * @param string $fallback Component to use when $value sanitises to empty.
     */
    private function safeComponent(string $value, string $fallback): string
    {
        $clean = preg_replace('/[^A-Za-z0-9._-]/', '', basename($value));

        // Reject empty, and the traversal components `.`/`..` which survive the
        // allowlist (dots are permitted for extensions) — defense-in-depth so a
        // single component can never be a relative-path segment.
        if (!is_string($clean) || $clean === '' || $clean === '.' || $clean === '..') {
            return $fallback;
        }

        return $clean;
    }
}
