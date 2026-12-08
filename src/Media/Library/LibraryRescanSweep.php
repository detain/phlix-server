<?php

/**
 * Phlix media server component: Library.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Media\Library;

use Phlix\Admin\SettingsRepository;

/**
 * Due-decision and enqueue fan-out for the scheduled library rescan (S-server-once-30).
 *
 * ## The gap this closes (finding phlix-server-once-007)
 *
 * Folder watching ships disabled by design — a blocking `stat()` storm over a
 * network mount must never run on an event-loop worker, which is exactly the
 * law {@see FolderWatchScheduler}'s class docblock states and its `enabled`
 * flag enforces. The consequence was that a library only ever learned about
 * new files when someone pressed Scan: nothing at boot or on any timer ever
 * re-scanned. This class is the opt-in reconciliation companion to the
 * disabled watcher: `config/scanner.php` `scan_interval_minutes` (default 0,
 * off) arms a sweep that ENQUEUES one `rescan` job per library through the
 * existing `library_scan_jobs` queue whenever an interval has genuinely
 * elapsed. The count=1 `library-scan` managed worker (`config/process.php`)
 * then does the walk on its own process — the same worker a manual scan
 * already uses — so the stat()-storm law holds: this sweep touches zero
 * filesystem entries, it only inserts queue rows.
 *
 * ## The shape (S340's, not a bare interval)
 *
 * Following {@see \Phlix\Server\Integrations\Trakt\TraktSyncBoot} (and behind
 * it the hub's S308 structural due-check), the timer in `start.php` is a SHORT
 * SWEEP at {@see DEFAULT_SWEEP_SECONDS}, and the interval decision lives here.
 * A bare `Timer::add($interval, …)` fires its FIRST tick a full interval after
 * the process starts, so on a box restarted (deploy, reboot, admin Restart)
 * more often than the interval it would rescan NEVER. A 60-second sweep plus a
 * persisted last-run makes the catch-up structural: the first sweep a minute
 * after every boot runs the fan-out exactly when a rescan was actually missed.
 *
 * ## The queue cannot flood
 *
 * Every enqueue goes through
 * {@see ScanJobRepository::enqueueIfNoneActiveOfType()} — a single
 * `INSERT ... SELECT ... WHERE NOT EXISTS` scoped to (library, `rescan`), so a
 * library with an already-queued or running rescan is REFUSED, not doubled.
 * Sweeps can never outrun the worker; at worst they find the queue busy.
 *
 * ## Persistence
 *
 * The last-run lives in `server_settings` under {@see STATE_LAST_RUN_AT}, the
 * same DB-backed store TraktSyncBoot and the core-update check use, and it
 * survives restart by construction. The persisted timestamp is the COMPLETION
 * time taken AFTER the fan-out callback returns, so a fan-out that throws
 * leaves the stale last-run in place and the next sweep retries — a failed
 * sweep is never recorded as a success. Callers that want to swallow a
 * fan-out error (as `start.php` does, so a queue-store hiccup cannot take
 * the worker's tick) catch INSIDE the callback; the last-run is then
 * persisted on the callback's normal return, which is what production does:
 * a failing sweep is retried after a full interval, not on every 60-second
 * sweep. The class-level law (throw ⇒ nothing recorded) and the wired
 * behaviour (inner catch ⇒ stamped ⇒ interval-paced retry) are two different
 * mechanisms — the retry never pins the worker to sweep-cadence retries.
 *
 * ## What this class will never do
 *
 * It never walks a filesystem, never spawns a scanner, and never talks to
 * HTTP. The walk belongs to `LibraryScanWorker`; the testable surface here is
 * exactly the due-decision, the per-library enqueue accounting, and the
 * persistence.
 *
 * @package Phlix\Media\Library
 * @since   S-server-once-30 (scheduled library rescan via the job queue)
 */
final class LibraryRescanSweep
{
    /**
     * Sweep cadence: how often the daemon ASKS whether a rescan is due.
     *
     * 60s, the same cadence TraktSyncBoot (S340) and the hub's S308 check
     * chose. A sweep is a single `server_settings` read; the fan-out (one
     * INSERT per library at most) is touched only when the configured interval
     * has elapsed.
     */
    public const DEFAULT_SWEEP_SECONDS = 60;

    /**
     * Persisted result: unix timestamp of the last completed fan-out.
     *
     * Stored in `server_settings` as its own row (not a config key): read via
     * {@see SettingsRepository::getOverride()}, written via
     * {@see SettingsRepository::set()}.
     */
    public const STATE_LAST_RUN_AT = 'library.rescan_last_run_at';

    /**
     * The job type this sweep enqueues — the existing non-destructive
     * rescan+prune operation the `library-scan` worker already dispatches.
     */
    public const JOB_TYPE = 'rescan';

    /**
     * Is a rescan fan-out due? True when it has never run, when the configured
     * interval has elapsed since the last completed fan-out, or when the
     * stored timestamp is in the future (a clock that moved backwards must not
     * silence the rescan for years).
     *
     * Pure: no I/O, no clock reads — every branch is testable.
     *
     * @param int|null $lastRunAt       Persisted last-run timestamp, or null when the sweep never ran.
     * @param int      $intervalSeconds Steady-state rescan interval, seconds.
     * @param int      $now             The current unix timestamp being evaluated against.
     *
     * @return bool True when the fan-out should run now.
     *
     * @since S-server-once-30
     */
    public static function isDue(?int $lastRunAt, int $intervalSeconds, int $now): bool
    {
        if ($lastRunAt === null) {
            return true;
        }

        if ($lastRunAt > $now) {
            return true;
        }

        return ($now - $lastRunAt) >= max(0, $intervalSeconds);
    }

    /**
     * Run the enqueue fan-out, but only if {@see isDue()} says an interval has
     * elapsed.
     *
     * This is what the daemon's sweep calls: it is safe at any cadence, because
     * the interval — not the sweep — decides when the fan-out runs. The
     * `$enqueueRescans` callback is the caller's production fan-out (in
     * `start.php`, {@see enqueueRescansForAllLibraries()} over the container's
     * real repositories). It runs BEFORE the last-run is persisted, so a
     * fan-out that throws leaves the stale last-run in place and the next
     * sweep retries — a failed fan-out is never recorded as a success.
     * Callers that want to swallow a fan-out error (as `start.php` does,
     * with an inner catch around the enqueue so a queue-store failure
     * cannot take the worker's tick) return normally from the callback;
     * the last-run is then persisted on that normal return, so under the
     * wired composition a failing sweep is retried after a full interval,
     * not on every 60-second sweep. A test that injects a throwing
     * callback directly exercises the CLASS contract (nothing recorded),
     * which is the stronger guarantee the two mechanisms together preserve.
     *
     * @param SettingsRepository $settings        Server settings store (read + persist the last-run).
     * @param int                $intervalSeconds Steady-state rescan interval, seconds.
     * @param callable           $enqueueRescans  The fan-out to run when due.
     * @param int|null           $now             Current unix timestamp; injectable for tests.
     *
     * @return bool True when the fan-out ran, false when none was due.
     *
     * @since S-server-once-30
     */
    public static function runIfDue(
        SettingsRepository $settings,
        int $intervalSeconds,
        callable $enqueueRescans,
        ?int $now = null,
    ): bool {
        $now ??= time();
        $lastRunAt = self::readLastRunAt($settings);

        if (!self::isDue($lastRunAt, $intervalSeconds, $now)) {
            return false;
        }

        $enqueueRescans();
        $settings->set(self::STATE_LAST_RUN_AT, time(), 'int');

        return true;
    }

    /**
     * Enqueue one `rescan` job per library through the existing scan-job queue.
     *
     * Every insert goes through {@see ScanJobRepository::enqueueIfNoneActiveOfType()},
     * so a library that already has a queued/running `rescan` is SKIPPED rather
     * than doubled — the observable guarantee behind "dispatched through the
     * existing job queue so it never blocks a worker": queue pressure is
     * bounded by library count per interval, never by sweep count.
     *
     * Library rows that carry no usable id are skipped rather than guessed at;
     * the walk stays strictly over what {@see LibraryManager::getAllLibraries()}
     * reports.
     *
     * @param LibraryManager   $libraries Library catalogue (source of ids).
     * @param ScanJobRepository $jobs      The existing `library_scan_jobs` queue.
     *
     * @return array{seen: int, enqueued: int, skipped_active: int} Accounting
     *         summary: libraries considered, rows actually inserted, and the
     *         dedupe refusals.
     *
     * @since S-server-once-30
     */
    public static function enqueueRescansForAllLibraries(LibraryManager $libraries, ScanJobRepository $jobs): array
    {
        $seen = 0;
        $enqueued = 0;
        $skippedActive = 0;

        foreach ($libraries->getAllLibraries() as $library) {
            $id = is_array($library) ? ($library['id'] ?? null) : null;
            if (!is_string($id) || $id === '') {
                continue;
            }

            $seen++;
            $outcome = $jobs->enqueueIfNoneActiveOfType($id, self::JOB_TYPE);
            if ($outcome['created'] === true) {
                $enqueued++;
            } else {
                $skippedActive++;
            }
        }

        return [
            'seen' => $seen,
            'enqueued' => $enqueued,
            'skipped_active' => $skippedActive,
        ];
    }

    /**
     * Read the persisted last-run timestamp, or null when unset/zero.
     *
     * Mirrors {@see \Phlix\Server\Integrations\Trakt\TraktSyncBoot}'s contract:
     * the row is read through `getOverride()` (never `getEffective()`), and a
     * non-positive or non-int value counts as "never ran".
     *
     * @param SettingsRepository $settings Server settings store.
     *
     * @return int|null
     */
    private static function readLastRunAt(SettingsRepository $settings): ?int
    {
        $row = $settings->getOverride(self::STATE_LAST_RUN_AT);
        if ($row === null) {
            return null;
        }

        /** @var mixed $value */
        $value = $row['value'];
        if (!is_int($value) || $value <= 0) {
            return null;
        }

        return $value;
    }
}
