<?php

/**
 * Phlix media server component: Detection.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Media\Markers\Detection;

use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Logger\LogChannels;
use Psr\Log\LoggerInterface;

/**
 * File-based job queue for marker detection.
 *
 * Uses a directory with one lock file per show being processed: created on
 * enqueue, claimed on dequeue, removed on complete.
 *
 * This store mirrors the {@see \Phlix\Media\Support\JsonJobStore} engine law
 * — stamped names, strcmp-only ordering, rename-atomic writes, in-flight
 * claims with a boot reap, fail-closed reads, oldest-logged eviction and
 * injective id sanitization — but does not extend it: its payload is the raw
 * show id on line 1, not a JSON object, so folding it in would bend the base
 * into a per-store mode flag (the same reason MediaAssetJobStore keeps its own
 * copy of the chapter-kind law; see that class's family note).
 *
 * Grammar (names embed the enqueue time; the name is the queue-time
 * authority — the old content line-2 float was never read back in order):
 *
 *   pending name : {%020d enqueue-stamp µs}-{sanitizeId(showId)}.lock
 *   legacy name  : {preg_replace('/[^a-zA-Z0-9_-]/','_',showId)}.lock — still
 *                  drains; the legacy bucket sorts BEFORE stamped names.
 *   payload      : showId . "\n" (legacy two-line payloads still parse).
 *   claim        : dequeue renames to `{name}.inflight.{%020d claim}` before
 *                  reading (digit tail: no pending glob matches it);
 *                  unreadable entries are LEFT (fail-closed),
 *                  corrupt ones are logged, dropped and end the call.
 *   ladder       : a failed run calls failAndRequeue() — the claimed entry
 *                  re-queues at the tail with a fresh stamp up to
 *                  MAX_FAILED_ATTEMPTS consecutive failures (counted in a
 *                  dot-named per-show sidecar), then is preserved as a
 *                  {pending-basename}.deadletter file; neither kind matches
 *                  any queue glob, completeShow() resets the counter, and
 *                  clear() sweeps the residue (finding -013).
 *
 * DORMANT QUEUE (phlix-server-library-003): no production code calls
 * enqueueShow() today — the queue is fed only by manual seeding and
 * tests. The {@see BackgroundDetectorWorker} drains it faithfully and is
 * ready for the day a producer (scan path or admin action) is wired.
 *
 * @since 0.12.0
 */
final class MarkerCandidateStore
{
    /** Lock file extension */
    private const LOCK_EXT = '.lock';

    /** Maximum queue size to prevent unbounded disk usage */
    private const MAX_QUEUE_SIZE = 1000;

    /** Width of the zero-padded microsecond stamps */
    private const STAMP_WIDTH = 20;

    /** Marker joining a pending basename and its claim stamp in an in-flight name */
    private const IN_FLIGHT_MARK = '.inflight.';

    /** Extension of a dot-named in-progress temp write; invisible to every pending glob */
    private const TEMP_EXT = '.tmp';

    /** Age, in microseconds, after which an in-flight entry is re-queued (killed-worker residue) */
    private const IN_FLIGHT_TTL_US = 3_600_000_000;

    /** Same age bound for abandoned temps, in seconds (mtimes are whole seconds) */
    private const TEMP_TTL_SECONDS = 3600;

    /** Number of oldest pending names one dequeue call walks */
    private const DEQUEUE_WINDOW = 512;

    /** Unreadable entries one dequeue call skips before giving up until the next tick */
    private const UNREADABLE_SKIP_BUDGET = 16;

    /** A current-generation pending name: group 1 the stamp, group 2 the sanitised show id */
    private const STAMPED_NAME_RE = '/^(\d{20})-([a-zA-Z0-9%-]+)\.lock$/';

    /** An in-flight entry name: group 1 the original pending basename, group 2 the claim stamp */
    private const IN_FLIGHT_RE = '/^(.+)\.inflight\.(\d{20})$/';

    /**
     * Failed runs a show is granted before its entry is dead-lettered
     * (finding -013). Matches the engine bound: {@see
     * \Phlix\Media\Support\JsonJobStore} and StreamProbeJob::MAX_ATTEMPTS.
     */
    private const MAX_FAILED_ATTEMPTS = 3;

    /**
     * Dot-named per-show attempts sidecar suffix; invisible to every
     * `/*`-prefixed glob because glob does not match dot files with a
     * non-dot pattern (same invisibility law as the temps).
     */
    private const ATTEMPTS_EXT = '.attempts';

    /**
     * Suffix of a dead-lettered entry — the pending basename plus this
     * extension. It ends neither `.lock` nor `.inflight.{20 digits}`, so it
     * is invisible to every queue glob; it is deliberate audit residue,
     * swept only by clear().
     */
    private const DEADLETTER_EXT = '.deadletter';

    /** @var string Queue directory path */
    private string $queueDir;

    /**
     * In-flight paths claimed by THIS process, keyed by show id, FIFO.
     *
     * @var array<string, list<string>>
     */
    private array $inFlightTokens = [];

    /** Whether this instance has already run the lazy boot reap */
    private bool $reapedAtBoot = false;

    /** MEDIA-channel logger, built on first use; only failure paths log */
    private ?LoggerInterface $logger = null;

    /**
     * Creates a new MarkerCandidateStore.
     *
     * @param string|null $queueDir Optional custom queue directory (null =
     *                              {@see \Phlix\Config\JobQueuePaths::dir()}
     *                              'marker' — R14-14: env-tunable, defaults
     *                              under repo var/jobs/, no longer /tmp, so
     *                              the backlog survives systemd PrivateTmp).
     *
     * @since 0.12.0
     */
    public function __construct(?string $queueDir = null)
    {
        $this->queueDir = $queueDir ?? \Phlix\Config\JobQueuePaths::dir('marker');
        $this->ensureQueueDir();
    }

    /**
     * Ensure the queue directory exists.
     *
     * @return void
     *
     * @since 0.12.0
     */
    private function ensureQueueDir(): void
    {
        if (!is_dir($this->queueDir)) {
            mkdir($this->queueDir, 0755, true);
        }
    }

    /**
     * Enqueue a show for intro/outro detection.
     *
     * Idempotent - if the show is already enqueued, this is a no-op. At the
     * queue bound the oldest pending entry is evicted and logged before the
     * newcomer is written; the write is rename-atomic and throws on failure.
     *
     * No production producer calls this today — see the class note
     * (phlix-server-library-003).
     *
     * @param string $showId The show/series media item ID
     *
     * @return void
     *
     * @since 0.12.0
     */
    public function enqueueShow(string $showId): void
    {
        if ($this->hasPendingForId($showId)) {
            return;
        }

        $this->evictOldestIfNeeded();

        $path = $this->queueDir . '/' . self::padded(self::stampNow())
            . '-' . self::sanitizeId($showId) . self::LOCK_EXT;
        $this->writeAtomically($path, $showId . "\n");
    }

    /**
     * Dequeue the next show ID from the queue.
     *
     * Returns null if the queue is empty or the oldest claimable entry is
     * corrupt. Unreadable entries are left in place (fail-closed) and skipped.
     *
     * @return string|null The next show ID or null if queue empty
     *
     * @since 0.12.0
     */
    public function dequeueShow(): ?string
    {
        $this->reapAtBoot();

        $files = $this->pendingFilesOrdered();
        $unreadable = 0;

        foreach (array_slice($files, 0, self::DEQUEUE_WINDOW) as $file) {
            $claimed = $this->claimInFlight($file);
            if ($claimed === null) {
                continue;
            }

            $content = @file_get_contents($claimed);
            if ($content === false) {
                $this->log()->warning('Marker candidate queue: entry unreadable, left in flight: ' . $claimed);
                if (++$unreadable >= self::UNREADABLE_SKIP_BUDGET) {
                    return null;
                }
                continue;
            }

            $lines = explode("\n", trim($content));
            $showId = $lines[0] ?? '';
            if ($showId === '') {
                $this->log()->warning('Marker candidate queue: corrupt (empty) entry dropped: ' . $claimed);
                @unlink($claimed);
                return null;
            }

            $this->inFlightTokens[$showId][] = $claimed;

            return $showId;
        }

        return null;
    }

    /**
     * Mark a show's job as complete.
     *
     * Consumes this process's oldest in-flight entry for the id when one
     * exists; otherwise deletes pending entries matched by id (the old
     * behaviour, still correct across processes and for
     * complete-without-dequeue callers).
     *
     * @param string $showId The show/series media item ID
     *
     * @return void
     *
     * @since 0.12.0
     */
    public function completeShow(string $showId): void
    {
        // A run that SUCCEEDED resets the ladder: the counter counts
        // consecutive failures, not lifetime failures (finding -013).
        // is_file() first: a warning from unlinking a never-created sidecar
        // must not surface inside a Swoole coroutine (PHPUnit event crash).
        $sidecar = $this->attemptsPath($showId);
        if (is_file($sidecar)) {
            @unlink($sidecar);
        }

        if (isset($this->inFlightTokens[$showId]) && $this->inFlightTokens[$showId] !== []) {
            $claimed = array_shift($this->inFlightTokens[$showId]);
            if ($this->inFlightTokens[$showId] === []) {
                unset($this->inFlightTokens[$showId]);
            }
            if (file_exists($claimed)) {
                @unlink($claimed);
            }
            return;
        }

        foreach ($this->pendingFilesForId($showId) as $file) {
            @unlink($file);
        }
    }

    /**
     * Record a failed run and advance the requeue ladder (finding -013) —
     * the show-queue mirror of the engine's {@see
     * \Phlix\Media\Support\JsonJobStore::failAndRequeue()}, written against
     * this class's own `.lock` grammar.
     *
     * The old worker law was `completeShow()` on any throwable — "don't
     * spin forever" — which turned one transient DB hiccup into permanent
     * detection loss for the show. The ladder instead re-queues the claimed
     * entry at the TAIL (fresh stamp) up to {@see self::MAX_FAILED_ATTEMPTS}
     * consecutive failures, then preserves the payload bytes as a
     * dead-letter file and logs it loudly. The retry bound lives in a
     * dot-named per-show sidecar, so a requeued entry carries its counter
     * across process restarts; a successful {@see self::completeShow()}
     * resets it.
     *
     * With no in-flight token for the id (the claim belongs to another
     * process or to the reap), NOTHING is touched: a blind sweep here would
     * resurrect the -019 collision the token law exists to prevent.
     *
     * @param string $showId The show ID of the failed detection run
     */
    public function failAndRequeue(string $showId): void
    {
        if (!isset($this->inFlightTokens[$showId]) || $this->inFlightTokens[$showId] === []) {
            $this->log()->warning('MarkerCandidateStore: fail without a claim — entry left to its owner', [
                'show_id' => $showId,
            ]);

            return;
        }

        $claimed = array_shift($this->inFlightTokens[$showId]);
        if ($this->inFlightTokens[$showId] === []) {
            unset($this->inFlightTokens[$showId]);
        }

        $attempts = $this->bumpAttempts($showId);

        if ($attempts >= self::MAX_FAILED_ATTEMPTS) {
            $this->deadLetter($claimed, $showId, $attempts);

            return;
        }

        $pending = $this->queueDir . '/' . self::padded(self::stampNow())
            . '-' . self::sanitizeId($showId) . self::LOCK_EXT;
        if (@rename($claimed, $pending)) {
            // Tail-of-queue requeue: the fresh stamp orders the retry behind
            // everything enqueued before it, so a hot loop is paced by the
            // queue depth, not by the poll tick.
            $this->log()->warning('MarkerCandidateStore: show failed, re-queued', [
                'show_id' => $showId,
                'attempts' => $attempts,
            ]);

            return;
        }

        // Rename failed (read-only fs, disk full): leave the entry in flight.
        // The boot reap re-queues it once the claim ages out, and the
        // counter already counted this run, so the ladder stays bounded on
        // the recovery path too.
        $this->log()->error('MarkerCandidateStore: re-queue rename failed — entry left in flight for the reap', [
            'show_id' => $showId,
            'entry' => $claimed,
        ]);
    }

    /**
     * Path of the dot-named attempts sidecar for a show.
     */
    private function attemptsPath(string $showId): string
    {
        return $this->queueDir . '/.' . self::sanitizeId($showId) . self::ATTEMPTS_EXT;
    }

    /**
     * Read, increment and write back the attempts counter; returns the new
     * value (1 on the first failure).
     */
    private function bumpAttempts(string $showId): int
    {
        $sidecar = $this->attemptsPath($showId);

        $current = 0;
        if (is_file($sidecar)) {
            $bytes = @file_get_contents($sidecar);
            if (is_string($bytes) && preg_match('/^\d+/', $bytes, $match) === 1) {
                $current = (int) $match[0];
            }
        }

        $next = $current + 1;
        if (@file_put_contents($sidecar, (string) $next, LOCK_EX) === false) {
            // The write is best-effort: losing the counter only under-bounds
            // the ladder on the conservative (requeue) side, never over-bounds
            // it into a spin, because each run still has to succeed to clear.
            $this->log()->warning('MarkerCandidateStore: attempts counter write failed', [
                'show_id' => $showId,
            ]);
        }

        return $next;
    }

    /**
     * Preserve a finally-failed entry as a dead-letter file and delete its
     * sidecar. Never deletes the payload: the bytes stay on disk for audit
     * until an operator (or clear()) sweeps them.
     */
    private function deadLetter(string $claimed, string $showId, int $attempts): void
    {
        $name = basename($claimed);
        $pendingBasename = preg_match(self::IN_FLIGHT_RE, $name, $match) === 1 ? $match[1] : $name;
        $dead = $this->queueDir . '/' . $pendingBasename . self::DEADLETTER_EXT;

        if (!@rename($claimed, $dead)) {
            // Could not preserve the bytes either — leave the claim in place
            // for the reap. The counter is KEPT at the bound, so the next
            // failed run dead-letters again: the loud direction, never the
            // silent-drop direction.
            $this->log()->error('MarkerCandidateStore: dead-letter rename failed — entry left in flight', [
                'show_id' => $showId,
                'entry' => $claimed,
            ]);

            return;
        }

        $sidecar = $this->attemptsPath($showId);
        if (is_file($sidecar)) {
            @unlink($sidecar);
        }

        $this->log()->error('MarkerCandidateStore: show dead-lettered after failed attempts', [
            'show_id' => $showId,
            'attempts' => $attempts,
            'dead_letter' => $dead,
        ]);
    }

    /**
     * Ladder residue in the queue dir: every dead-letter entry and every
     * attempts sidecar. Swept only by clear().
     *
     * @return list<string>
     */
    private function ladderFiles(): array
    {
        if (!is_dir($this->queueDir)) {
            return [];
        }

        $dead = glob($this->queueDir . '/*' . self::DEADLETTER_EXT);
        $sidecars = glob($this->queueDir . '/.' . '*' . self::ATTEMPTS_EXT);

        return array_values(array_filter(
            array_merge($dead === false ? [] : $dead, $sidecars === false ? [] : $sidecars),
            'is_file',
        ));
    }

    /**
     * Get all pending show IDs, in drain order. Corrupt and unreadable
     * entries are skipped, not fatal.
     *
     * @return array<string> Array of pending show IDs
     *
     * @since 0.12.0
     */
    public function getPendingShows(): array
    {
        $showIds = [];

        foreach ($this->pendingFilesOrdered() as $file) {
            $content = @file_get_contents($file);
            if ($content === false) {
                continue;
            }
            $lines = explode("\n", trim($content));
            $showId = $lines[0] ?? '';
            if ($showId !== '') {
                $showIds[] = $showId;
            }
        }

        return $showIds;
    }

    /**
     * Check if a show is enqueued (pending only: a claimed, mid-flight show
     * is not pending).
     *
     * @param string $showId The show/series media item ID
     *
     * @return bool True if show is in queue
     *
     * @since 0.12.0
     */
    public function isEnqueued(string $showId): bool
    {
        return $this->hasPendingForId($showId);
    }

    /**
     * Get the queue size (pending entries only).
     *
     * @return int Number of shows in queue
     *
     * @since 0.12.0
     */
    public function queueSize(): int
    {
        return count($this->pendingFiles());
    }

    /**
     * Clear the entire queue: pending entries, in-flight entries and temps.
     *
     * @return void
     *
     * @since 0.12.0
     */
    public function clear(): void
    {
        $files = array_merge($this->pendingFiles(), $this->inFlightFiles(), $this->tempFiles(), $this->ladderFiles());
        foreach ($files as $file) {
            @unlink($file);
        }

        $this->inFlightTokens = [];
    }

    /**
     * Re-queue in-flight entries older than {@see self::IN_FLIGHT_TTL_US}
     * (killed-worker residue) and drop abandoned stale temps. Malformed
     * `.inflight.` junk is removed quietly.
     *
     * @return int Number of entries reclaimed or removed
     */
    public function reapStaleInFlight(): int
    {
        if (!is_dir($this->queueDir)) {
            return 0;
        }

        $now = self::stampNow();
        $handled = 0;

        foreach ($this->inFlightFiles() as $file) {
            $name = basename($file);

            if (preg_match(self::IN_FLIGHT_RE, $name, $match) !== 1) {
                @unlink($file);
                $handled++;
                continue;
            }

            $claimStamp = (int) $match[2];
            if ($claimStamp > $now - self::IN_FLIGHT_TTL_US) {
                continue;
            }

            $pending = $this->queueDir . '/' . $match[1];
            clearstatcache(true, $pending);
            if (file_exists($pending)) {
                @unlink($file);
            } else {
                if (!@rename($file, $pending)) {
                    continue;
                }
                $this->inFlightTokens = self::forgetTokenPath($this->inFlightTokens, $file);
            }
            $handled++;
        }

        foreach ($this->tempFiles() as $temp) {
            clearstatcache(true, $temp);
            $mtime = @filemtime($temp);
            if ($mtime !== false && time() - $mtime >= self::TEMP_TTL_SECONDS) {
                @unlink($temp);
                $handled++;
            }
        }

        return $handled;
    }

    /**
     * Run the reap once per store instance, on the first drain attempt.
     */
    private function reapAtBoot(): void
    {
        if ($this->reapedAtBoot) {
            return;
        }

        $this->reapedAtBoot = true;
        $this->reapStaleInFlight();
    }

    /**
     * Rename a pending file to its in-flight entry.
     *
     * @return string|null the in-flight path, or null when the rename lost
     *                     (the entry was claimed by someone else first)
     */
    private function claimInFlight(string $pendingPath): ?string
    {
        $claimed = $pendingPath . self::IN_FLIGHT_MARK . self::padded(self::stampNow());

        return @rename($pendingPath, $claimed) ? $claimed : null;
    }

    /**
     * Write bytes to a dot-named temp and rename into place; never leaves a
     * half-written file under the final name, never leaves the temp behind.
     */
    private function writeAtomically(string $path, string $bytes): void
    {
        $temp = $this->queueDir . '/.' . bin2hex(random_bytes(8)) . self::TEMP_EXT;

        if (@file_put_contents($temp, $bytes) === false) {
            @unlink($temp);
            throw new \RuntimeException('Marker candidate queue: failed to write temp for ' . $path);
        }

        if (!@rename($temp, $path)) {
            @unlink($temp);
            throw new \RuntimeException('Marker candidate queue: failed to rename temp into place for ' . $path);
        }
    }

    /**
     * Whether the show has a pending entry (stamped or legacy name).
     */
    private function hasPendingForId(string $showId): bool
    {
        // Rolling-deploy belt: a co-running older build writes exact legacy
        // names; check the cheap exact path before the listing scan.
        $legacyPath = $this->queueDir . '/' . self::legacySanitizeId($showId) . self::LOCK_EXT;
        clearstatcache(true, $legacyPath);
        if (file_exists($legacyPath)) {
            return true;
        }

        return $this->pendingFilesForId($showId) !== [];
    }

    /**
     * Pending files whose name identifies this exact show id.
     *
     * @return list<string>
     */
    private function pendingFilesForId(string $showId): array
    {
        $sanitized = self::sanitizeId($showId);

        $matched = [];
        foreach ($this->pendingFiles() as $file) {
            if (preg_match(self::STAMPED_NAME_RE, basename($file), $match) === 1 && $match[2] === $sanitized) {
                $matched[] = $file;
            }
        }

        return $matched;
    }

    /**
     * Every pending file (both name generations; in-flight entries end in
     * `.inflight.` plus the 20-digit claim stamp, so no pending glob matches
     * their digit tail; only the temps are dot-named).
     *
     * @return list<string>
     */
    private function pendingFiles(): array
    {
        if (!is_dir($this->queueDir)) {
            return [];
        }

        $files = glob($this->queueDir . '/*' . self::LOCK_EXT);

        return $files === false ? [] : $files;
    }

    /**
     * Pending files in drain order: legacy-named entries first, each bucket
     * by strcmp alone — for stamped names lexical order IS enqueue order.
     * No file content is opened here (the old comparator read both operands
     * per comparison, O(n log n) full reads over an uncapped backlog).
     *
     * @return list<string>
     */
    private function pendingFilesOrdered(): array
    {
        $legacy = [];
        $stamped = [];

        foreach ($this->pendingFiles() as $file) {
            if (preg_match(self::STAMPED_NAME_RE, basename($file)) === 1) {
                $stamped[] = $file;
            } else {
                $legacy[] = $file;
            }
        }

        sort($legacy);
        sort($stamped);

        return array_merge($legacy, $stamped);
    }

    /**
     * In-flight entries of this queue (explicit dot pattern).
     *
     * @return list<string>
     */
    private function inFlightFiles(): array
    {
        if (!is_dir($this->queueDir)) {
            return [];
        }

        $files = glob($this->queueDir . '/*' . self::IN_FLIGHT_MARK . str_repeat('?', self::STAMP_WIDTH));

        return $files === false ? [] : $files;
    }

    /**
     * Abandoned temps of this queue (dot-named `.{16-hex}.tmp` only).
     *
     * @return list<string>
     */
    private function tempFiles(): array
    {
        if (!is_dir($this->queueDir)) {
            return [];
        }

        $files = glob($this->queueDir . '/.' . str_repeat('?', 16) . self::TEMP_EXT);

        return $files === false ? [] : $files;
    }

    /**
     * Evict the oldest pending entry (drain order) at the bound, logging the
     * victim — eviction must never be a silent hole.
     */
    private function evictOldestIfNeeded(): void
    {
        $files = $this->pendingFilesOrdered();

        if (count($files) < self::MAX_QUEUE_SIZE) {
            return;
        }

        $victim = $files[0];
        $name = basename($victim);
        $id = preg_match(self::STAMPED_NAME_RE, $name, $match) === 1 ? $match[2] : $name;

        $this->log()->warning(
            'Marker candidate queue at bound; evicted oldest pending show id ' . $id . ' (file ' . $name . ')'
        );

        @unlink($victim);
    }

    /**
     * Current wall-clock time in microseconds (cross-process ordering key;
     * mirrors the stream kind's name stamp rationale).
     */
    private static function stampNow(): int
    {
        return (int) round(microtime(true) * 1000000);
    }

    /**
     * Zero-pad a microsecond stamp to the fixed name width.
     */
    private static function padded(int $stamp): string
    {
        return sprintf('%0' . self::STAMP_WIDTH . 'd', $stamp);
    }

    /**
     * Encode a show id for use in a file name, injectively — the
     * MediaAssetJobStore::sanitizeId idiom. The output contains only
     * `[a-zA-Z0-9%-]`: no glob metacharacters, and distinct ids never share
     * a name (the old `_`-replace was collision-prone).
     */
    private static function sanitizeId(string $showId): string
    {
        return preg_replace_callback(
            '/[^a-zA-Z0-9-]/',
            static fn (array $match): string => sprintf('%%%02X', ord($match[0])),
            $showId,
        ) ?? '';
    }

    /**
     * The superseded name sanitizer, kept only so idempotency checks
     * recognise files a rolling deploy may still write.
     */
    private static function legacySanitizeId(string $showId): string
    {
        return preg_replace('/[^a-zA-Z0-9_-]/', '_', $showId) ?? '';
    }

    /**
     * Drop a re-queued path from the token map.
     *
     * @param array<string, list<string>> $tokens
     *
     * @return array<string, list<string>>
     */
    private static function forgetTokenPath(array $tokens, string $path): array
    {
        foreach ($tokens as $showId => $paths) {
            $kept = array_values(array_filter($paths, static fn (string $p): bool => $p !== $path));
            if ($kept === []) {
                unset($tokens[$showId]);
            } else {
                $tokens[$showId] = $kept;
            }
        }

        return $tokens;
    }

    /**
     * The MEDIA-channel logger, built on first use. Only failure paths use it.
     */
    private function log(): LoggerInterface
    {
        return $this->logger ??= LoggerFactory::get(LogChannels::MEDIA);
    }
}
