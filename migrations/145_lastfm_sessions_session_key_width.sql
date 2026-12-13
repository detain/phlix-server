-- Migration: 145_lastfm_sessions_session_key_width.sql
-- Description: widen lastfm_sessions.session_key VARCHAR(64) -> VARCHAR(255)
-- (089-family mirror of the catalog plugin's landed DDL shape; PLATE2-SRV-INFO).
--
-- WHY: the host column was created 64-wide (023, restated 64-wide in 089's
-- dead-letter CREATE block) because legacy v1 Last.fm session keys fit 32 hex
-- chars. The catalog plugin phlix-plugin-lastfm now stores a cipher-envelope
-- value in this column (plugin 968242e3 'wire host cipher at-rest + DDL 255
-- parity'): a v1 envelope 'v1:<base64(iv)|<base64(ciphertext)|<base64(tag)>'
-- over a <=255-char source is bounded by VARCHAR(255), and the plugin's own
-- landed migration spells session_key VARCHAR(255). The live hub.phlix host is
-- PROVEN varchar(255) already (owner ALTER executed; information_schema probe
-- 2026-12-12). This file mirrors the DDL story so fresh host chain applies and
-- every box converge on the same effective shape instead of leaving the plugin
-- guard's SHAPE_LAG pair [plugin 255, host 64] permanently convicted.
--
-- ORDER: follows 144; takes the next free ordinal per the numbering law
-- (retired numbers are never reused; forward fix-up files take the next free
-- number — docs/data-model.md). 023/089 bytes stay VERBATIM HISTORY: this is a
-- forward mirror, not an edit of frozen shipped files.
--
-- IDEMPOTENCY (replay law, 132 idiom): the MODIFY is guarded by an
-- INFORMATION_SCHEMA.COLUMNS CHARACTER_MAXIMUM_LENGTH probe — once the column
-- is 255 wide the leg selects 'SELECT 1' and replay is a zero-change no-op.
-- Widening 64 -> 255 is lossless and the column is not indexed, so there is no
-- key-length or rebuild hazard on boxes that still carry 64.
--
-- SCOPE: exactly one column of one table. username/expires_at/connected_at and
-- the table defaults stay untouched; user_id stays the 089-aligned shape.

SET @dbname = DATABASE();

-- (A) session_key: envelope width (VARCHAR(255) restated with the plugin's
-- landed COMMENT verbatim; NOT NULL from 023/089 kept explicit through the
-- MODIFY, matching the owner-host ALTER that widened the live box).
SET @sessionKeyWidthLeg = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @dbname AND TABLE_NAME = 'lastfm_sessions'
      AND COLUMN_NAME = 'session_key' AND CHARACTER_MAXIMUM_LENGTH <> 255);
SET @widenSessionKey = (SELECT IF(
    @sessionKeyWidthLeg = 0,
    'SELECT 1',
    'ALTER TABLE `lastfm_sessions` MODIFY COLUMN `session_key` VARCHAR(255) NOT NULL COMMENT ''Last.fm session key from auth.getSession (v1: cipher envelope once the host cipher leg is wired)'''
));
PREPARE widenSessionKey FROM @widenSessionKey;
EXECUTE widenSessionKey;
DEALLOCATE PREPARE widenSessionKey;
