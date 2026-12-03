-- Migration: 132_login_rate_limit_identifier_bin.sql
-- Description: make the login throttle keys case-exact (finding phlix-server-auth-040).
--
-- WHY: both throttle key columns were created under the table default
-- utf8mb4_unicode_ci (074: login_rate_limit.ip, 126:
-- login_rate_limit_account.identifier). A case-insensitive PK collation means
-- 'Alice' and 'alice' are the SAME key: one submitted identifier variant burns
-- the budget of every case variant of it, so an attacker who knows any account
-- name can spend another user's login attempts before that user ever mistypes
-- (a cross-account lockout vector on the per-account SH-017 budget, and the
-- same merge on the ip key for IPv6 addresses, which are hex-case-mixed).
-- The cure is the byte-exact collation these keys always wanted: throttle
-- identity IS exact-string identity.
--
-- ORDER: ip window first (074 lineage), account window second (126 lineage).
-- The two legs are independent; the order is convention only.
--
-- IDEMPOTENCY (replay law): each ALTER MODIFY is guarded by an
-- INFORMATION_SCHEMA.COLUMNS COLLATION_NAME probe — once a column already is
-- utf8mb4_bin the leg selects 'SELECT 1' and replay is a zero-change no-op.
--
-- SCOPE: exactly the two throttle key columns. attempts/reset_at/created_at
-- and the table DEFAULT CHARSET/COLLATE stay untouched (the latter is the
-- template for any future non-key column and is not read by the throttle).
-- No FKs reference these tables, so the implicit PK rebuild is contained.
-- Converting unicode_ci -> bin can never create duplicate keys: bin is a
-- STRICTLY FINER equality than unicode_ci (fewer pairs compare equal), so
-- existing rows, unique under the coarser collation, stay unique under it.

SET @dbname = DATABASE();

-- (A) login_rate_limit.ip: byte-exact per-IP window key (VARCHAR(45) restated
-- verbatim; NOT NULL is PK-implicit and kept explicit through the MODIFY).
SET @ipWindowCollationLeg = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @dbname AND TABLE_NAME = 'login_rate_limit'
      AND COLUMN_NAME = 'ip' AND COLLATION_NAME <> 'utf8mb4_bin');
SET @binarizeIpWindowKey = (SELECT IF(
    @ipWindowCollationLeg = 0,
    'SELECT 1',
    'ALTER TABLE login_rate_limit MODIFY ip VARCHAR(45) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL'
));
PREPARE binarizeIpWindowKey FROM @binarizeIpWindowKey;
EXECUTE binarizeIpWindowKey;
DEALLOCATE PREPARE binarizeIpWindowKey;

-- (B) login_rate_limit_account.identifier: byte-exact per-account window key
-- (VARCHAR(255) restated verbatim; 1020 bytes stays inside the InnoDB 3072
-- index key limit unchanged).
SET @accountWindowCollationLeg = (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
    WHERE TABLE_SCHEMA = @dbname AND TABLE_NAME = 'login_rate_limit_account'
      AND COLUMN_NAME = 'identifier' AND COLLATION_NAME <> 'utf8mb4_bin');
SET @binarizeAccountWindowKey = (SELECT IF(
    @accountWindowCollationLeg = 0,
    'SELECT 1',
    'ALTER TABLE login_rate_limit_account MODIFY identifier VARCHAR(255) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL'
));
PREPARE binarizeAccountWindowKey FROM @binarizeAccountWindowKey;
EXECUTE binarizeAccountWindowKey;
DEALLOCATE PREPARE binarizeAccountWindowKey;
