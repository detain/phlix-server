<?php

/**
 * Phlix media server component: Media.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Media\Support;

use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Logger\LogChannels;
use Psr\Log\LoggerInterface;

/**
 * Shared file-based JSON job-queue engine behind the per-feature stores
 * (D-10: SimilarityJobStore, CollectionJobStore, MetadataWriteJobStore).
 *
 * One JSON file per pending job in a queue directory: created on enqueue,
 * claimed on dequeue, removed on complete. The three stores are the same
 * engine with three payload shapes, so the engine — grammar, name
 * sanitization, listing, ordering, eviction, in-flight claiming, boot reap
 * and both constants — lives here once. A store re-declares NONE of it:
 * JsonJobStoreFormatTest's fold census asserts the extension and the bound
 * are absent from the concrete classes, so a future "convenience" copy that
 * could drift away from the engine cannot land quietly.
 *
 * On-disk grammar (pinned by JsonJobStoreFormatTest):
 *
 *   pending name : {queueDir}/{%020d enqueue-stamp µs}-{sanitizeId(itemId)}.job.json
 *   legacy name  : {queueDir}/{preg_replace('/[^a-zA-Z0-9_-]/','_',itemId)}.job.json
 *                  — still drains (back-compat vector): files an older build
 *                  wrote before this rename. The legacy bucket sorts BEFORE
 *                  stamped names because legacy entries predate the deploy.
 *   payload      : json_encode($payload, JSON_THROW_ON_ERROR) . "\n" — a
 *                  single line. The name's zero-padded microsecond enqueue
 *                  stamp is THE queue-time authority (generalising the
 *                  stream-kind finding -047: the old content line-2 float
 *                  was written and never read back in order). Legacy
 *                  two-line payloads still parse: line 1 is decoded, the
 *                  stamp line is never read.
 *   ordering     : strcmp of names only. The fixed-width stamp makes lexical
 *                  order equal enqueue order, so no comparator ever opens a
 *                  job file (findings -008 / -009 / -021: the old usort
 *                  comparator did two file_get_contents() per comparison
 *                  over an uncapped listing).
 *   write        : a dot-named temp `.{16-hex}.tmp` is written and rename()d
 *                  into place, so a concurrent reader never sees a partial
 *                  file under a matching name (finding -005 torn reads). A
 *                  failed write or rename unlinks the temp and throws
 *                  RuntimeException — nothing half-written survives, and the
 *                  caller learns the enqueue did not happen.
 *   claim        : dequeue renames the pending file to an in-flight entry
 *                  `{pendingBasename}.inflight.{%020d claim-stamp}` BEFORE
 *                  reading it. The name ends in digits, so no pending glob
 *                  (extension-pinned `*.job.json` and friends) can match it,
 *                  while bare directory sweeps still see and clean it.
 *                  A worker killed mid-job used to lose the job outright
 *                  (unlink-before-parse, finding -012); now the entry
 *                  survives as an in-flight file and the reap re-queues it.
 *                  An unreadable entry is LEFT in place and logged — never
 *                  deleted (finding -021 fail-closed decode: the old path
 *                  read `(float)0`, sorted first, and evicted the job). A
 *                  corrupt entry is logged, dropped, and the call returns
 *                  null (one corrupt entry consumes one drain attempt, the
 *                  pre-fold law the format test pins).
 *   completion   : complete() first consumes an in-flight entry this process
 *                  claimed for that item id (FIFO); with no token it falls
 *                  back to deleting pending files matched by id, keeping the
 *                  cross-process and complete-without-dequeue behaviour of
 *                  the old name-keyed unlink. Keying on the claimed identity
 *                  fixes finding -019: re-enqueueing an item while its job
 *                  is mid-flight no longer lets complete() reap the fresh
 *                  pending file out from under the running work.
 *   reap         : in-flight entries whose claim stamp is older than
 *                  IN_FLIGHT_TTL_US are renamed back to the pending name
 *                  embedded in their own name — or dropped when a newer
 *                  pending entry for that job already exists. Stale temps
 *                  are removed by mtime. The reap runs lazily on the first
 *                  dequeue of each store instance and is callable directly
 *                  at boot (reapStaleInFlight()).
 *   eviction     : once the listing holds MAX_QUEUE_SIZE pending files, the
 *                  enqueue drops the OLDEST in drain order — legacy bucket
 *                  first, then by stamp — and logs the victim before it
 *                  writes the newcomer (finding -020: the old drop took the
 *                  lexicographically first name, which under UUID-era names
 *                  was an arbitrary job, and the comment called it "oldest"
 *                  falsely).
 *
 * Item ids are percent-encoded into names by sanitizeId() below — the
 * stream-probe idiom of MediaAssetJobStore, applied to every kind now
 * (finding -042: the old `preg_replace('/[^a-zA-Z0-9_-]/','_')` was not
 * injective, so `a.b` and `a_b` silently shared one job file). Every byte
 * outside [a-zA-Z0-9-] becomes %XX uppercase hex: injective, invertible,
 * and free of glob metacharacters.
 *
 * Directory minting is lazy by default: nothing under the queue directory is
 * touched until the first write. Stores whose constructors mint eagerly do so
 * through their own constructor calling ensureQueueDir(); the base never mints
 * on a read path (S439 zero-residue census law: a resolved-but-never-written
 * store leaves no residue) — the boot reap only scans an existing directory.
 *
 * Payload file modes are the file_put_contents default (the family never
 * chmods; no 0600 exists in this lineage — grep-verified at fold time).
 *
 * Requeue ladder (finding -013): a FAILED run calls failAndRequeue(), which
 * re-queues the claimed entry at the tail with a fresh stamp up to
 * MAX_FAILED_ATTEMPTS consecutive failures (counted in a dot-named per-item
 * sidecar) and then preserves the bytes as a {pending-basename}.deadletter
 * file. Neither file kind matches any queue glob; complete() resets the
 * counter; clear() sweeps the residue.
 */
abstract class JsonJobStore
{
    /** Job file extension */
    private const JOB_EXT = '.job.json';

    /** Maximum queue size to prevent unbounded disk usage */
    private const MAX_QUEUE_SIZE = 1000;

    /** Width of the zero-padded microsecond stamps in names and in-flight entries */
    private const STAMP_WIDTH = 20;

    /** Marker joining a pending basename and its claim stamp in an in-flight name */
    private const IN_FLIGHT_MARK = '.inflight.';

    /** Extension of a dot-named in-progress temp write; invisible to every pending glob */
    private const TEMP_EXT = '.tmp';

    /**
     * Age, in microseconds, after which an in-flight entry is treated as the
     * residue of a killed worker and re-queued. Mirrors the stream kind's
     * SENTINEL_TTL_SECONDS (MediaAssetJobStore) in the only unit stamps use.
     */
    private const IN_FLIGHT_TTL_US = 3_600_000_000;

    /** Same age bound for abandoned temp files, in seconds (mtimes are whole seconds) */
    private const TEMP_TTL_SECONDS = 3600;

    /** Number of oldest pending names one dequeue call walks */
    private const DEQUEUE_WINDOW = 512;

    /** Unreadable entries one dequeue call skips before giving up until the next tick */
    private const UNREADABLE_SKIP_BUDGET = 16;

    /** A current-generation pending name: group 1 the stamp, group 2 the sanitised item id */
    private const STAMPED_NAME_RE = '/^(\d{20})-([a-zA-Z0-9%-]+)\.job\.json$/';

    /** An in-flight entry name: group 1 the original pending basename, group 2 the claim stamp */
    private const IN_FLIGHT_RE = '/^(.+)\.inflight\.(\d{20})$/';

    /**
     * Failed runs a job is granted before it is dead-lettered (finding
     * -013). Matches StreamProbeJob::MAX_ATTEMPTS so every ladder in the
     * file-queue family holds the same bound.
     */
    private const MAX_FAILED_ATTEMPTS = 3;

    /**
     * Dot-named per-item attempts sidecar suffix; invisible to every
     * `/*`-prefixed glob because glob does not match dot files with a
     * non-dot pattern (same invisibility law as the temps).
     */
    private const ATTEMPTS_EXT = '.attempts';

    /**
     * Suffix of a dead-lettered entry — the pending basename plus this
     * extension. It ends neither `.job.json` nor `.inflight.{20 digits}`,
     * so it is invisible to every queue glob; it is deliberate audit
     * residue, swept only by clear().
     */
    private const DEADLETTER_EXT = '.deadletter';

    /** @var string Queue directory path */
    protected string $queueDir;

    /**
     * In-flight entry paths claimed by THIS process, keyed by item id, FIFO.
     * Process-local by design: a crashed process's entries are recovered by
     * the reap, not by another process's map.
     *
     * @var array<string, list<string>>
     */
    private array $inFlightTokens = [];

    /** Whether this instance has already run the lazy boot reap */
    private bool $reapedAtBoot = false;

    /** MEDIA-channel logger, built on first use; only failure paths log */
    private ?LoggerInterface $logger = null;

    /**
     * @param string|null $queueDir Optional custom queue directory (null =
     *                              {@see \Phlix\Config\JobQueuePaths::dir()}
     *                              under $queueKey — R14-14: env-tunable,
     *                              defaults under repo var/jobs/, survives
     *                              systemd PrivateTmp)
     * @param string      $queueKey JobQueuePaths name for this store's queue
     */
    protected function __construct(?string $queueDir, string $queueKey)
    {
        $this->queueDir = $queueDir ?? \Phlix\Config\JobQueuePaths::dir($queueKey);
    }

    /**
     * Ensure the queue directory exists (writes call this; reads never do).
     */
    protected function ensureQueueDir(): void
    {
        if (!is_dir($this->queueDir)) {
            mkdir($this->queueDir, 0755, true);
        }
    }

    /**
     * Write one job file unless the item is already queued.
     *
     * Idempotent — re-enqueueing the same item id is a byte-level no-op. At
     * the bound, the oldest pending entry in drain order is evicted and
     * logged before the newcomer is written. The write itself is
     * rename-atomic; a failed write or rename throws RuntimeException after
     * cleaning up the temp, so a caller never proceeds on a phantom enqueue.
     *
     * @param string               $itemId  Job item id (sanitized into the name)
     * @param array<string, mixed> $payload Job array as the value object's toArray()
     */
    protected function writeJob(string $itemId, array $payload): void
    {
        $this->ensureQueueDir();

        if ($this->hasPendingForId($itemId)) {
            return;
        }

        $this->evictOldestIfNeeded();

        $path = $this->queueDir . '/' . self::padded(self::stampNow())
            . '-' . self::sanitizeId($itemId) . self::JOB_EXT;
        $this->writeAtomically($path, json_encode($payload, JSON_THROW_ON_ERROR) . "\n");
    }

    /**
     * Claim and remove the oldest queued job, hydrating it through $hydrate.
     *
     * The lazy boot reap runs first. The call walks at most
     * {@see self::DEQUEUE_WINDOW} oldest pending names: each candidate is
     * renamed to an in-flight entry before it is read (a lost rename means
     * another claimer won — move on). An unreadable entry is left in place
     * and skipped; a corrupt entry is dropped and ends the call with null.
     *
     * @template T
     * @param \Closure(array<string, mixed>): T $hydrate
     *
     * @return T|null null when nothing could be claimed
     */
    protected function takeOldestJob(\Closure $hydrate): mixed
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
                // Fail-closed: the job's bytes are unknown to us, so they are
                // theirs to keep — leave the in-flight entry for the reap.
                $this->log()->warning('Media job queue: pending entry unreadable, left in flight: ' . $claimed);
                if (++$unreadable >= self::UNREADABLE_SKIP_BUDGET) {
                    return null;
                }
                continue;
            }

            $data = self::decodeFirstLine($content);
            if ($data === null) {
                $this->log()->warning('Media job queue: corrupt entry dropped: ' . $claimed);
                @unlink($claimed);
                return null;
            }

            $itemId = $data['item_id'] ?? null;
            if (is_string($itemId) && $itemId !== '') {
                $this->inFlightTokens[$itemId][] = $claimed;
            }

            return $hydrate($data);
        }

        return null;
    }

    /**
     * All queued item ids from the payload line, in drain order; corrupt and
     * unreadable entries are skipped, not fatal.
     *
     * @return array<string>
     */
    protected function pendingItemIds(): array
    {
        $itemIds = [];

        foreach ($this->pendingFilesOrdered() as $file) {
            $content = @file_get_contents($file);
            if ($content === false) {
                continue;
            }

            $data = self::decodeFirstLine($content);
            if ($data === null) {
                continue;
            }

            $itemId = $data['item_id'] ?? null;
            if (is_string($itemId) && $itemId !== '') {
                $itemIds[] = $itemId;
            }
        }

        return $itemIds;
    }

    /**
     * Mark a job as complete (remove it from the queue).
     *
     * Consumes this process's oldest in-flight entry for the id when one
     * exists; otherwise deletes pending entries matched by id (the old
     * behaviour, still correct across processes and for complete-without-
     * dequeue callers).
     *
     * @param string $itemId The media item ID
     */
    public function complete(string $itemId): void
    {
        // A run that SUCCEEDED resets the ladder: the counter counts
        // consecutive failures, not lifetime failures (finding -013).
        // is_file() first: a warning from unlinking a never-created sidecar
        // must not surface inside a Swoole coroutine (PHPUnit event crash).
        $sidecar = $this->attemptsPath($itemId);
        if (is_file($sidecar)) {
            @unlink($sidecar);
        }

        if (isset($this->inFlightTokens[$itemId]) && $this->inFlightTokens[$itemId] !== []) {
            $claimed = array_shift($this->inFlightTokens[$itemId]);
            if ($this->inFlightTokens[$itemId] === []) {
                unset($this->inFlightTokens[$itemId]);
            }
            if (file_exists($claimed)) {
                @unlink($claimed);
            }
            return;
        }

        foreach ($this->pendingFilesForId($itemId) as $file) {
            @unlink($file);
        }
    }

    /**
     * Record a failed run and advance the requeue ladder (finding -013).
     *
     * The old worker law was `complete()` on any throwable — "don't spin
     * forever" — which turned one transient DB/IO hiccup into permanent work
     * loss. The ladder instead re-queues the claimed entry at the TAIL
     * (fresh stamp, stream-probe semantics) up to
     * {@see self::MAX_FAILED_ATTEMPTS} consecutive failures, then preserves
     * the payload bytes as a dead-letter file and logs it loudly. The retry
     * bound lives in a dot-named per-item sidecar, so a requeued entry
     * carries its counter across process restarts; a successful
     * {@see self::complete()} resets it.
     *
     * With no in-flight token for the id (the claim belongs to another
     * process or to the reap), NOTHING is touched: a blind sweep here would
     * resurrect the -019 collision the token law exists to prevent. The
     * owner's failAndRequeue call in that state is a bug in the caller, and
     * it is logged as one.
     *
     * @param string $itemId The media item ID of the failed job
     */
    public function failAndRequeue(string $itemId): void
    {
        if (!isset($this->inFlightTokens[$itemId]) || $this->inFlightTokens[$itemId] === []) {
            $this->log()->warning('JsonJobQueue: fail without an in-flight claim — entry left to its owner', [
                'item_id' => $itemId,
            ]);

            return;
        }

        $claimed = array_shift($this->inFlightTokens[$itemId]);
        if ($this->inFlightTokens[$itemId] === []) {
            unset($this->inFlightTokens[$itemId]);
        }

        $attempts = $this->bumpAttempts($itemId);

        if ($attempts >= self::MAX_FAILED_ATTEMPTS) {
            $this->deadLetter($claimed, $itemId, $attempts);

            return;
        }

        $pending = $this->queueDir . '/' . self::padded(self::stampNow())
            . '-' . self::sanitizeId($itemId) . self::JOB_EXT;
        if (@rename($claimed, $pending)) {
            // Tail-of-queue requeue: the fresh stamp orders the retry behind
            // everything enqueued before it, so a hot loop is paced by the
            // queue depth, not by the poll tick.
            $this->log()->warning('JsonJobQueue: job failed, re-queued', [
                'item_id' => $itemId,
                'attempts' => $attempts,
            ]);

            return;
        }

        // Rename failed (read-only fs, disk full): leave the entry in flight.
        // The boot reap re-queues it once the claim ages out, and the
        // counter already counted this run, so the ladder stays bounded on
        // the recovery path too.
        $this->log()->error('JsonJobQueue: re-queue rename failed — entry left in flight for the reap', [
            'item_id' => $itemId,
            'entry' => $claimed,
        ]);
    }

    /**
     * Path of the dot-named attempts sidecar for an item.
     */
    private function attemptsPath(string $itemId): string
    {
        return $this->queueDir . '/.' . self::sanitizeId($itemId) . self::ATTEMPTS_EXT;
    }

    /**
     * Read, increment and write back the attempts counter; returns the new
     * value (1 on the first failure).
     */
    private function bumpAttempts(string $itemId): int
    {
        $sidecar = $this->attemptsPath($itemId);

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
            $this->log()->warning('JsonJobQueue: attempts counter write failed', [
                'item_id' => $itemId,
            ]);
        }

        return $next;
    }

    /**
     * Preserve a finally-failed entry as a dead-letter file and delete its
     * sidecar. Never deletes the payload: the bytes stay on disk for audit
     * until an operator (or clear()) sweeps them.
     */
    private function deadLetter(string $claimed, string $itemId, int $attempts): void
    {
        $name = basename($claimed);
        $pendingBasename = preg_match(self::IN_FLIGHT_RE, $name, $match) === 1 ? $match[1] : $name;
        $dead = $this->queueDir . '/' . $pendingBasename . self::DEADLETTER_EXT;

        if (!@rename($claimed, $dead)) {
            // Could not preserve the bytes either — leave the claim in place
            // for the reap. The counter is KEPT at the bound, so the next
            // failed run dead-letters again: the loud direction, never the
            // silent-drop direction.
            $this->log()->error('JsonJobQueue: dead-letter rename failed — entry left in flight', [
                'item_id' => $itemId,
                'entry' => $claimed,
            ]);

            return;
        }

        $sidecar = $this->attemptsPath($itemId);
        if (is_file($sidecar)) {
            @unlink($sidecar);
        }

        $this->log()->error('JsonJobQueue: job dead-lettered after failed attempts', [
            'item_id' => $itemId,
            'attempts' => $attempts,
            'dead_letter' => $dead,
        ]);
    }

    /**
     * Check if an item is already enqueued (pending only: a claimed,
     * mid-flight job is not pending).
     *
     * @param string $itemId The media item ID
     *
     * @return bool True if already in queue
     */
    public function isEnqueued(string $itemId): bool
    {
        return $this->pendingFilesForId($itemId) !== [];
    }

    /**
     * Get the queue size (pending entries only).
     *
     * @return int Number of jobs in queue
     */
    public function queueSize(): int
    {
        return count($this->pendingFiles());
    }

    /**
     * Clear the entire queue: pending entries, in-flight entries and temps.
     */
    public function clear(): void
    {
        $files = array_merge(
            $this->pendingFiles(),
            $this->inFlightFiles(),
            $this->tempFiles(),
            $this->ladderFiles()
        );
        foreach ($files as $file) {
            @unlink($file);
        }

        $this->inFlightTokens = [];
    }

    /**
     * Ladder residue in the queue dir: every dead-letter entry and every
     * attempts sidecar. Swept only by clear() — dead-letters are audit
     * residue by design and sidecars are per-item counters the queue
     * globs must never see.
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
     * Re-queue in-flight entries older than {@see self::IN_FLIGHT_TTL_US} and
     * drop abandoned temps older than {@see self::TEMP_TTL_SECONDS}.
     *
     * An old entry is renamed back to the pending basename embedded in its
     * own name; when that pending name already holds a newer entry (the item
     * was re-enqueued since the crash), the older payload is the stale one
     * and the in-flight file is removed instead. Malformed `.inflight.`
     * junk is removed quietly. Never mints the directory: an absent queue
     * dir has nothing to reap (S439 zero-residue law).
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
     *                     (the file was claimed by someone else first)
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
            throw new \RuntimeException('Media job queue: failed to write temp for ' . $path);
        }

        if (!@rename($temp, $path)) {
            @unlink($temp);
            throw new \RuntimeException('Media job queue: failed to rename temp into place for ' . $path);
        }
    }

    /**
     * Whether the item has a pending entry (stamped or legacy name).
     */
    private function hasPendingForId(string $itemId): bool
    {
        // Rolling-deploy belt: a co-running older build writes exact legacy
        // names; check the cheap exact path before the listing scan.
        $legacyPath = $this->queueDir . '/' . self::legacySanitizeId($itemId) . self::JOB_EXT;
        clearstatcache(true, $legacyPath);
        if (file_exists($legacyPath)) {
            return true;
        }

        return $this->pendingFilesForId($itemId) !== [];
    }

    /**
     * Pending files whose name identifies this exact item id.
     *
     * @return list<string>
     */
    private function pendingFilesForId(string $itemId): array
    {
        $sanitized = self::sanitizeId($itemId);

        $matched = [];
        foreach ($this->pendingFiles() as $file) {
            if (preg_match(self::STAMPED_NAME_RE, basename($file), $match) === 1 && $match[2] === $sanitized) {
                $matched[] = $file;
            }
        }

        return $matched;
    }

    /**
     * Every pending file (both name generations; dot-named in-flight entries
     * and temps cannot match the glob). Empty when the dir was never minted.
     *
     * @return list<string>
     */
    private function pendingFiles(): array
    {
        if (!is_dir($this->queueDir)) {
            return [];
        }

        $files = glob($this->queueDir . '/*' . self::JOB_EXT);

        return $files === false ? [] : $files;
    }

    /**
     * Pending files in drain order: legacy-named entries first (they predate
     * the deploy), each bucket sorted by strcmp alone — for stamped names
     * lexical order IS enqueue order. No file is opened here.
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
     * In-flight entries of this store (name ends in the 20-digit claim stamp,
     * so no extension-pinned pending glob matches them; a literal `.inflight.`
     * plus stamp-width pattern lists only claims).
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
     * Abandoned temps of this store (dot-named `.{16-hex}.tmp` only).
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
     * Evict the oldest pending entry (drain order) when the queue is at the
     * bound, logging the victim — eviction must never be a silent hole
     * (finding -020).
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
            'Media job queue at bound; evicted oldest pending job id ' . $id . ' (file ' . $name . ')'
        );

        @unlink($victim);
    }

    /**
     * Decode the payload from the file's first line (both name generations'
     * payloads put the JSON there); null when empty or corrupt.
     *
     * @return array<string, mixed>|null
     */
    private static function decodeFirstLine(string $content): ?array
    {
        $lines = explode("\n", trim($content));
        $json = $lines[0] ?? '';
        if ($json === '') {
            return null;
        }

        try {
            /** @var mixed $data */
            $data = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return null;
        }

        /** @var array<string, mixed> $data */
        return is_array($data) ? $data : null;
    }

    /**
     * Current wall-clock time in microseconds, the stamp width the names pad to.
     *
     * A wall-clock authority (not hrtime): entries must order across
     * processes and restarts, mirroring the stream kind's name stamp.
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
     * Encode an item id for use in a pending file name, injectively.
     *
     * Every byte outside `[a-zA-Z0-9-]` is written as `%XX` (uppercase hex),
     * including `%` itself — the MediaAssetJobStore::sanitizeId idiom, now
     * the family law. The output contains only `[a-zA-Z0-9%-]`, so names
     * carry no glob metacharacters and distinct ids never share a name.
     */
    private static function sanitizeId(string $itemId): string
    {
        return preg_replace_callback(
            '/[^a-zA-Z0-9-]/',
            static fn (array $match): string => sprintf('%%%02X', ord($match[0])),
            $itemId,
        ) ?? '';
    }

    /**
     * The superseded (2026-11 and earlier) name sanitizer, kept only so
     * idempotency checks recognise files a rolling deploy may still write.
     */
    private static function legacySanitizeId(string $itemId): string
    {
        return preg_replace('/[^a-zA-Z0-9_-]/', '_', $itemId) ?? '';
    }

    /**
     * Drop a re-queued path from the token map (an in-flight file that went
     * back to pending must not be unlinked by a later complete()).
     *
     * @param array<string, list<string>> $tokens
     *
     * @return array<string, list<string>>
     */
    private static function forgetTokenPath(array $tokens, string $path): array
    {
        foreach ($tokens as $itemId => $paths) {
            $kept = array_values(array_filter($paths, static fn (string $p): bool => $p !== $path));
            if ($kept === []) {
                unset($tokens[$itemId]);
            } else {
                $tokens[$itemId] = $kept;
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
