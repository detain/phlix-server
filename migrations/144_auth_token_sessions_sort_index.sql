-- 144_auth_token_sessions_sort_index.sql
--
-- Give `auth_token_sessions` the covering index its session list actually reads.
--
-- Rationale (finding phlix-server-auth-020, S-server-auth-17):
-- TokenSessionRepository::listActiveSessions() answers the device-sessions
-- page with `WHERE user_id = ? AND status = 'active' ORDER BY last_used_at
-- DESC LIMIT 200`. Migration 127 left it with idx_ats_user (user_id) and
-- idx_ats_user_status (user_id, status) — either one finds the rows but
-- NEITHER carries `last_used_at`, so MySQL sorted the whole active set with a
-- filesort on every read. The D-1a era deliberately made this a live,
-- per-request read (docs/session-family-revocation.md), and the same era's
-- MAX_LISTED_SESSIONS cap bounded the OUTPUT but not the SORT — an account
-- with a long device history paid a full sort every time it opened the page.
-- (user_id, status, last_used_at) resolves filter AND ordering inside the
-- index, so the read walks the matching range in order and stops at the LIMIT.
--
-- ADD-ONLY by deliberate choice, per the 136 FK-support lesson: `idx_ats_user`
-- is the index InnoDB uses to support the users FK 127 declared inline (error
-- 1553 territory — dropping the last FK-supporting index is refused), and
-- `idx_ats_user_status` still serves pruneRevokedFamilies()'s
-- (user_id, status='revoked') lookup; the strict-left-prefix redundancy costs
-- one small index write on a low-churn table, and retiring either pre-144 key
-- is a separate decision that this migration does not make.
--
-- Shape mirrors 136_media_streams_item_index_unique.sql: each schema step
-- behind an INFORMATION_SCHEMA.STATISTICS guard with PREPARE/EXECUTE, so a
-- replay against a database that already carries the index is a no-op at any
-- point. The branches compare index names INSIDE the current database only,
-- so same-named indexes on unrelated tables can never confuse them.
--
-- @copyright 2026 Joe Huss <detain@interserver.net>
-- @license   MPL-2.0

SET @dbname = DATABASE();

-- Add the covering index when it is absent; replay after a successful add is
-- a no-op (the guard branch becomes SELECT 1).
SET @preparedStatement = (SELECT IF(
                           (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
                            WHERE TABLE_SCHEMA = @dbname
                              AND TABLE_NAME = 'auth_token_sessions'
                              AND INDEX_NAME = 'idx_ats_user_status_last') > 0,
                           'SELECT 1',
                           'ALTER TABLE auth_token_sessions ADD INDEX idx_ats_user_status_last (user_id, status, last_used_at)'
                       ));
PREPARE alterIfAbsent FROM @preparedStatement;
EXECUTE alterIfAbsent;
DEALLOCATE PREPARE alterIfAbsent;
