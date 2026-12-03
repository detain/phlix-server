-- Migration: 131_plugin_install_jobs.sql
-- Description: Queue table for the blocking plugin install/update legs (S-server-plugins-06,
-- finding phlix-server-plugins-017).
--
-- ── WHY THIS TABLE EXISTS ───────────────────────────────────────────────────
--
-- Installing or updating a plugin is minutes of blocking work: download to a
-- temp file, archive extraction, and up to two 120-second Composer `Process`
-- legs. All of it used to run INLINE on the resident HTTP workers whenever an
-- admin pressed Install or Update. A Workerman HTTP worker that is busy
-- shelling out to composer serves nobody else — the finding measured the whole
-- fleet updateAll() worst case sitting on one of only 14 workers.
--
-- The cure is the same shape the estate already uses twice (migration 098
-- `maintenance_jobs`, migration 084-era `library_scan_jobs`): the request
-- enqueues a job row and returns 202 with the id; the EXISTING count=1
-- `plugin-auto-update` managed worker drains the queue on a fast 5-second
-- timer. Blocking legs therefore only ever run on that one dedicated fork —
-- never on a serving worker. {@see \Phlix\Plugins\Installer\InstallExecutionSeat}
-- enforces the posture at the installer entry points themselves.
--
-- ── Columns ─────────────────────────────────────────────────────────────────
--
-- `kind` is a VARCHAR, deliberately NOT an ENUM: the vocabulary lives in
-- `Phlix\Plugins\Catalog\PluginInstallJobRepository::ALL_KINDS` and is
-- validated in PHP before an INSERT, so adding a kind does not need a schema
-- change (same law as `maintenance_jobs.task`).
--
-- `state` mirrors the queue lifecycle vocabulary; `done` is the success
-- terminal the status endpoint promises (`queued -> running -> done|failed`).
--
-- `payload_json` / `result_json` are TEXT holding a JSON object (or NULL),
-- read back with `json_decode(..., true)` behind an `is_array()` guard so a
-- malformed value degrades rather than propagates.
--
-- Idempotent: `CREATE TABLE IF NOT EXISTS` means the runner can replay this
-- file safely.
--
-- NOTE: keep this statement free of semicolons inside string literals — the
-- migration runner strips comments then splits on `;` (MigrationRunner::
-- splitStatements), so a `;` inside a COMMENT string would shred the DDL.

CREATE TABLE IF NOT EXISTS `plugin_install_jobs` (
    `id` CHAR(36) NOT NULL PRIMARY KEY COMMENT 'UUID identifier',
    `kind` VARCHAR(32) NOT NULL
        COMMENT 'job kind, validated against Phlix\\Plugins\\Catalog\\PluginInstallJobRepository::ALL_KINDS',
    `state` ENUM('queued', 'running', 'done', 'failed') NOT NULL DEFAULT 'queued'
        COMMENT 'job lifecycle state, same vocabulary as maintenance_jobs',
    `payload_json` TEXT NULL COMMENT 'JSON object of job parameters (url/sha/ref or name)',
    `result_json` TEXT NULL COMMENT 'JSON object summarising what the job did',
    `error` TEXT NULL COMMENT 'failure message when state=failed',
    `requested_by` CHAR(36) NULL COMMENT 'users.id of the admin who queued it, NULL for a system enqueue',
    `queued_at` TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP COMMENT 'when enqueued',
    `started_at` TIMESTAMP NULL COMMENT 'when the worker claimed it',
    `completed_at` TIMESTAMP NULL COMMENT 'when it finished (done or failed)',
    INDEX `idx_pij_state_queued` (`state`, `queued_at`),
    INDEX `idx_pij_queued_at` (`queued_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
  COMMENT='Blocking plugin install/update legs queued off the HTTP workers (S-server-plugins-06)';
