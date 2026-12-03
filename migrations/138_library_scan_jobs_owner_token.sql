-- Migration: 138_library_scan_jobs_owner_token.sql
-- Description: per-job worker ownership for `library_scan_jobs` — add a
-- nullable `owner_token` column stamped by whichever process moves a row to
-- `running` (finding phlix-server-library-044, S-server-library-19).
--
-- WHY THIS COLUMN EXISTS:
-- `migrations/027_library_scan_jobs.sql` records only WHEN a job started, never
-- WHO started it. {@see \Phlix\Media\Library\ScanJobRepository::reapStaleJobs()}
-- therefore had to fail EVERY `running` row at managed-worker boot: a process
-- restart cannot tell its own orphans from a live scan owned by somebody else.
-- S150/S151 made that lie visible — `php bin/phlix library:scan`
-- ({@see \Phlix\Media\Library\ScanJobRepository::startRunning()}) and
-- `scripts/run-library-scan-worker.php` run real scans whose rows the boot
-- reaper marks `failed` mid-flight (spinner-to-badge lie first, then
-- `hasActiveJobForLibrary()` reports the library idle and a second scan starts
-- over the same library), and the same reaper on a restart of the CLI process
-- does the reverse to managed scans. The recorded adjudications in
-- `LibraryScanWorker::start()` and the reaper's own docblock both named the
-- missing ingredient: "an owner id / heartbeat column, which is a schema
-- change" out of those steps' scope. This migration is that column.
--
-- SEMANTICS (enforced in ScanJobRepository):
--   * owner_token = 'v1:<kind>:<boot-id>:<instance>:<host>:<pid>:<start-ticks>'
--       - kind: `worker` (row moved `queued`→`running` via claimNext(), the
--         managed or standalone worker process) or `cli` (row inserted
--         `running` by startRunning()/startRunningIfIdle(), sole caller
--         LibraryScanCommand).
--       - boot-id: the machine boot uuid from
--         /proc/sys/kernel/random/boot_id. After a reboot the recorded pid may
--         be RECYCLED by an unrelated live process, and a pid-only probe would
--         then swear the old owner is alive; comparing boot generations is what
--         makes "previous boot ⇒ dead" trustworthy across reboots. Empty when
--         unreadable: the probe then SKIPS that arm (blind-spot law: a missing
--         reading is never evidence of death).
--       - instance: BootIdentity::current() token when a managed boot stamped
--         one, else 'unstamped' — correlation/audit only, never a gate.
--       - host+pid+start-ticks: the claiming process's identity; a reap probe
--         on the same machine reads /proc/<pid>/stat and compares starttime
--         to the recorded ticks (PID-reuse detection, the Detached::isAlive
--         contract). Rows stamped on a DIFFERENT machine cannot be probed
--         here and stay reapable (old behaviour, honest default).
--   * owner_token IS NULL → legacy row (written before this migration) or a
--       queued row that was never claimed: the boot reaper treats it exactly
--       as before — it IS reaped when `running`, preserving the
--       spinner-forever-closed property for pre-upgrade state.
--
-- NO INDEX: the reaper selects `WHERE status = 'running'`, already served by
-- `idx_lsj_status` (027). The token is read per-row and judged in PHP against
-- live process state; no SQL predicate will ever filter on it. 191 bytes caps
-- utf8mb4 index compatibility for any future use while the longest real token
-- (kind 6 + boot-id 36 + instance 16 + hostname ≤64 + pid + starttime ticks
-- + separators) stays below it; oversized/unparseable tokens parse as dead on
-- the probe, which is the fail-visible direction for hand-written junk.
--
-- IDEMPOTENCE: INFORMATION_SCHEMA.COLUMNS guard with PREPARE/EXECUTE (107/112
-- idiom — ADD COLUMN has no IF-[NOT-]EXISTS form), so a replay is a no-op even
-- through the raw mysql CLI, not just through the runner's 1060 note-downgrade.
-- Rows written before this file lands simply carry NULL and follow the legacy
-- rule above; nothing backfilled, nothing rewritten.

SET @dbname = DATABASE();

-- Owner column, guarded (107/112 idiom); replay after a successful add is a no-op.
SET @preparedStatement = (SELECT IF(
    (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
     WHERE TABLE_SCHEMA = @dbname AND TABLE_NAME = 'library_scan_jobs' AND COLUMN_NAME = 'owner_token') = 0,
    'ALTER TABLE library_scan_jobs ADD COLUMN owner_token VARCHAR(191) NULL DEFAULT NULL COMMENT ''v1 ownership stamp: kind:boot-id:instance:host:pid:start-ticks of the process that moved this row to running'' AFTER status',
    'SELECT 1'
));
PREPARE addColumnIfNotExists FROM @preparedStatement;
EXECUTE addColumnIfNotExists;
DEALLOCATE PREPARE addColumnIfNotExists;
