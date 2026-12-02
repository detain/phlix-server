-- Migration: 130_syncplay_snapshots_rev.sql
-- Description: auth-007 — monotonic revision counter on the SyncPlay snapshot
-- ledger, the CAS arm the outbound publish gate now requires.
--
-- WHY THIS COLUMN EXISTS:
-- publishGroup() wrote the snapshot row with a blind upsert: whichever writer
-- reached the table LAST won, regardless of which view of the group it carried.
-- The WS worker is the single authority and never reads this table, so its
-- publishes are safe to always-win; but the REST rails read-modify-write over
-- exactly these rows (S445 write-through: hydrate, mutate, persist, publish),
-- and two HTTP workers — or an HTTP worker and the WS worker's own snapshot
-- write — interleaving between one worker's read and its write produced the
-- classic lost update: the stale view silently reverts fields a newer write
-- had already committed.
--
-- THE CURE, one column:
--   `rev` BIGINT UNSIGNED NOT NULL DEFAULT 0 — bumped exactly once per durable
--   write. A writer that read the row carries the rev it saw; its publish is an
--   UPDATE guarded by `WHERE group_id = ? AND rev < newRev`, so a view that is
--   no longer current writes zero rows and the caller learns it lost (the
--   snapshot-write-failure law in SyncPlayController: a lost durability claim
--   surfaces, it never silently reverts). Writers with no provenance read at
--   all (the WS authority, the REST create rail) keep the always-win upsert,
--   with `rev = rev + 1` on the duplicate arm so their bumps stay monotonic.
--
-- The counter is a revision token, not a clock: `issued_at_ms` on the bridge
-- envelope stays the inbound staleness gate (that law is untouched here);
-- `rev` orders only the DURABLE writes to this table, which is the exact
-- surface where the lost update lived.
--
-- Idempotent: ALTER TABLE IF NOT EXISTS is not valid MySQL, so the statement
-- guards with the established INFORMATION_SCHEMA + PREPARE pattern (see 128
-- for the most recent example, 107 for the column probe); a re-run executes
-- `SELECT 1` and records nothing. Rows predating the column carry 0 — the
-- DEFAULT — and the first write to any of them advances it like any other.

SET @dbname = DATABASE();
SET @preparedStatement = (SELECT IF(
    (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
     WHERE TABLE_SCHEMA = @dbname AND TABLE_NAME = 'syncplay_snapshots' AND COLUMN_NAME = 'rev') = 0,
    'ALTER TABLE syncplay_snapshots ADD COLUMN rev BIGINT UNSIGNED NOT NULL DEFAULT 0',
    'SELECT 1'
));
PREPARE addColumnIfNotExists FROM @preparedStatement;
EXECUTE addColumnIfNotExists;
DEALLOCATE PREPARE addColumnIfNotExists;
