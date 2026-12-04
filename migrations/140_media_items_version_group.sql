-- 140_media_items_version_group.sql
--
-- S-once-36 (finding phlix-server-once-034): give `media_items` an alternate-
-- version grouping key.
--
-- Two encodes of the same title (a remux, a 1080p and a 4K copy, an extended
-- cut) are today unrelated rows: each carries its own watched state, so the UI
-- shows them as separate items with independent progress. This adds the schema
-- half of the grouping concept: a nullable `version_group` CHAR(36) whose value
-- is shared by all members of one version group.
--
-- NULL means "not grouped" — every pre-existing row, and every first copy of a
-- title, keeps NULL, so all current readers behave byte-identically. The group
-- id is minted by the repository (ItemRepository::resolveVersionGroupForInsert)
-- when a second row with the SAME (library_id, type, canonical_key) is
-- created: the twin that lacks a group adopts a freshly minted UUID and the
-- new insert shares it, so a row is never SPLIT across two group values.
-- A concurrent double-mint can no longer strand a single-member group: the
-- adoption protocol is locking (S-server-once-36e) — the twin probe is a
-- SELECT ... FOR UPDATE locking read and the mint stamp is a
-- compare-and-set (WHERE version_group IS NULL), so concurrent creators of
-- one ungrouped twin serialize on the twin's row lock. The
-- (library_id, type, canonical_key) index stays non-unique by design (043);
-- the serialization lives in the locking read, not in a constraint. See the
-- LOCKED ADOPTION note in ItemRepository::resolveVersionGroupForInsert.
--
-- Shape mirrors 136_media_streams_item_index_unique.sql (same family): each
-- schema step behind an INFORMATION_SCHEMA guard with PREPARE/EXECUTE, replaying
-- to a no-op at any halfway point (column applied but index not, etc.).

SET @dbname = DATABASE();

-- Add the grouping column when it is absent; replay after a successful add is
-- a no-op. Placed after `canonical_key` — the key whose match is what minted
-- the group — so the two columns sit together in the row layout.
SET @preparedStatement = (SELECT IF(
                           (SELECT COUNT(*) FROM INFORMATION_SCHEMA.COLUMNS
                            WHERE TABLE_SCHEMA = @dbname
                              AND TABLE_NAME = 'media_items'
                              AND COLUMN_NAME = 'version_group') > 0,
                           'SELECT 1',
                           'ALTER TABLE media_items ADD COLUMN version_group CHAR(36) NULL AFTER canonical_key'
                       ));
PREPARE alterIfAbsent FROM @preparedStatement;
EXECUTE alterIfAbsent;
DEALLOCATE PREPARE alterIfAbsent;

-- Add the group-lookup index when it is absent. Both new readers
-- (ItemRepository::findByVersionGroup for the sources[] detail view, and the
-- watched-projection join in UserItemDataRepository) drive off this column;
-- without it each would scan the whole table. Replays no-op.
SET @preparedStatement = (SELECT IF(
                           (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
                            WHERE TABLE_SCHEMA = @dbname
                              AND TABLE_NAME = 'media_items'
                              AND INDEX_NAME = 'idx_media_items_version_group') > 0,
                           'SELECT 1',
                           'ALTER TABLE media_items ADD INDEX idx_media_items_version_group (version_group)'
                       ));
PREPARE alterIfAbsent FROM @preparedStatement;
EXECUTE alterIfAbsent;
DEALLOCATE PREPARE alterIfAbsent;
