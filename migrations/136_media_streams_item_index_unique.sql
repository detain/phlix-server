-- 136_media_streams_item_index_unique.sql
--
-- Give `media_streams` a real uniqueness contract on (media_item_id, stream_index).
--
-- Rationale (finding phlix-server-library-025): `ItemRepository::addExternalSubtitleStream()`
-- computed its row's position with a SELECT MAX(stream_index)+1 probe immediately before the
-- INSERT, with no unique key behind it: two concurrent adds for the same item read the SAME
-- next index and both inserted, writing twin subtitle rows at one position — the row the UI
-- later reads back by (media_item_id, stream_index) is then whichever the storage engine
-- happens to surface first, and the twin is silently unreachable. The probe-then-insert race
-- cannot be closed at the read side (there is no lock to take between two statements on
-- autocommit); it is closed here, by making the database reject the twin so the repository
-- can retry around a real 1062 instead of losing to a silent last-writer-wins.
--
-- Legacy twins can already exist in the wild (the race was live since the table was created
-- in migration 001, and a probe re-insert on a re-scanned item could overlap a row the probe
-- never deleted). The key cannot be added until they are collapsed. Dedup rule: within each
-- (media_item_id, stream_index) group, keep the row with the smallest `id` (CHAR(36)
-- compares lexicographically, so the survivor is deterministic across replays) and delete
-- the rest. media_streams rows carry no created_at and no downstream table references
-- media_streams.id (a zero-hit census over every migration's REFERENCES), so the survivor
-- rule is positionally stable and cascade-free.
--
-- Shape mirrors 125_newsletter_queue_user_week_unique.sql (same family): pre-pass, then each
-- schema step behind an INFORMATION_SCHEMA.STATISTICS guard with PREPARE/EXECUTE, replaying
-- to no-op at any halfway point. ONE deliberate ordering deviation: 125 dropped its redundant
-- non-unique index before adding the replacement, which is safe only because neither column
-- is FK-backed. Here `media_item_id` IS the FK column of the media_items foreign key (001
-- declared it inline, so InnoDB auto-named it `media_streams_ibfk_1`), and MySQL
-- refuses (error 1553) to drop the last index that supports a foreign key — so the ADD UNIQUE
-- must land FIRST, its leftmost prefix becomes the FK's supporting index, and only then is
-- `idx_media_item` retired as a strict left-prefix duplicate of
-- `uk_media_streams_item_index (media_item_id, stream_index)`.
--
-- Guard order below is therefore dedup -> ADD UNIQUE (guarded: absent only) -> DROP
-- idx_media_item (guarded: present only). A replay after a partial apply (ADD committed,
-- DROP not) re-runs the dedup to zero rows, skips the ADD, completes the DROP.

-- Pre-pass: collapse legacy (media_item_id, stream_index) twins to one row per group, keeping
-- the smallest id. Written as a JOIN-form multi-table delete so the surviving rows are never
-- read from the table being modified (MySQL 1093 keeps single-table self-subquery deletes from
-- working here; the join form is the same idiom 125 uses for its cross-table collapse).
DELETE dup
FROM media_streams dup
         JOIN media_streams keeper
             ON keeper.media_item_id = dup.media_item_id
                 AND keeper.stream_index = dup.stream_index
                 AND keeper.id < dup.id;

-- The guarded branches below compare indexes by name inside the current database only, so
-- table-specific index names like `idx_media_item` cannot be confused with same-named indexes
-- on unrelated tables.
SET @dbname = DATABASE();

-- Add the unique key when it is absent; replay after a successful add is a no-op.
SET @preparedStatement = (SELECT IF(
                           (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
                            WHERE TABLE_SCHEMA = @dbname
                              AND TABLE_NAME = 'media_streams'
                              AND INDEX_NAME = 'uk_media_streams_item_index') > 0,
                           'SELECT 1',
                           'ALTER TABLE media_streams ADD UNIQUE KEY uk_media_streams_item_index (media_item_id, stream_index)'
                       ));
PREPARE alterIfAbsent FROM @preparedStatement;
EXECUTE alterIfAbsent;
DEALLOCATE PREPARE alterIfAbsent;

-- Retire the plain (media_item_id) index once the unique key can carry it: it is a strict
-- left prefix of uk_media_streams_item_index, and every consumer (the FK's support index, the
-- repository MAX(stream_index) probes) is satisfied by the unique key. This DROP follows the
-- ADD precisely because `media_item_id` is FK-backed — see the header note on MySQL 1553.
-- Replays after a successful drop are no-ops.
SET @preparedStatement = (SELECT IF(
                           (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
                            WHERE TABLE_SCHEMA = @dbname
                              AND TABLE_NAME = 'media_streams'
                              AND INDEX_NAME = 'idx_media_item') = 0,
                           'SELECT 1',
                           'ALTER TABLE media_streams DROP INDEX idx_media_item'
                       ));
PREPARE alterIfPresent FROM @preparedStatement;
EXECUTE alterIfPresent;
DEALLOCATE PREPARE alterIfPresent;
