-- 137_media_markers_unique.sql
--
-- Give `media_markers` a real uniqueness contract on
-- (media_item_id, marker_type, start_time_ms, user_id) so `MarkerService::upsert()`'s
-- ON DUPLICATE KEY UPDATE clause can fire at all.
--
-- Rationale (finding phlix-server-library-028): the service has always written
-- `INSERT INTO media_markers (...) VALUES (...) AS new_row ON DUPLICATE KEY UPDATE
-- label = new_row.label, ...`, but the table carries no UNIQUE key other than its
-- AUTO_INCREMENT PRIMARY — and a fresh auto-increment id never collides. MySQL only
-- evaluates the update arm when a UNIQUE/PRIMARY key rejects the insert, so the ODKU
-- was dead syntax from day one: every re-save of the same marker APPENDED a twin row
-- instead of updating the stored one, and the read-back `SELECT * WHERE id = ?`
-- happily returned the twin. Deduplication on read (findByMediaItem) hides the
-- growth from the UI but the table silently bloats one row per save per marker.
--
-- Key composition: user_id IS part of the key. The update arm assigns
-- `user_id = new_row.user_id`, so a key over only (media_item_id, marker_type,
-- start_time_ms) would let a second user's save at the same position silently
-- CLOBBER the first user's marker and steal its ownership — the exact regression the
-- per-user ownership model (migration 069: NULL = legacy system marker, non-NULL =
-- owner enforced on delete) exists to prevent. With user_id in the key each owner
-- upserts only their own row at a position. The sole live producer
-- (MediaMarkerController::createMarker) always supplies an authenticated user id.
--
-- There are exactly two callers of upsert() in src (census):
-- MediaMarkerController::createMarker (the only path that passes a user, and it is
-- authenticated — a null user id is 401'd before the call) and
-- MediaAssetGenerationJob::generateChapterThumbnails (system-owned chapter rows,
-- user_id NULL). The NULL exemption is therefore named honestly: MySQL unique
-- indexes treat NULLs as distinct, so the key can never collapse a re-scan of the
-- scanner's own NULL-user row — the scanner keeps its append-today behavior and
-- nothing regresses — but the dedup pre-pass below is NULL-safe (`<=>`) and does
-- collapse whatever NULL-user twins the append era already accumulated.
--
-- Dedup survivor rule: within each (media_item_id, marker_type, start_time_ms,
-- user_id) group keep the LARGEST id — the most recently inserted row is the most
-- recent save, and `upsert()`'s whole contract is last-write-wins, so keeping the
-- newest survivor keeps the label/end_time/thumbnail the last save wrote. id is the
-- AUTO_INCREMENT PRIMARY KEY, so the survivor is deterministic and replay-stable.
-- No table references media_markers.id (zero-hit census over every migration's
-- REFERENCES), so the rule is cascade-free; delete(id) targets stay resolvable
-- because exactly one survivor per key remains.
--
-- Shape mirrors 136_media_streams_item_index_unique.sql /
-- 125_newsletter_queue_user_week_unique.sql (same family): dedup pre-pass first
-- (the key cannot land while any group holds 2+ rows — MySQL refuses), then each
-- schema step behind an INFORMATION_SCHEMA.STATISTICS guard with PREPARE/EXECUTE,
-- replaying to no-op at any halfway point. The 1553 ordering worry that FORCED
-- 136's add-before-drop does NOT apply here: media_markers has no foreign key on
-- media_item_id (053 created the table key-less and no later migration added an FK
-- — census). The ADD-before-DROP order is KEPT anyway for a different reason: if
-- the ADD ever fails (e.g. on a future amendment that re-opens twin formation),
-- `idx_media_item_id` is still present to serve the findByMediaItem reads, whereas
-- 125's drop-first order would leave those scans index-less on a partial apply.
--
-- No dialect directive: every statement below (JOIN-form self-delete, `<=>`,
-- INFORMATION_SCHEMA.STATISTICS, SET + PREPARE/EXECUTE) runs on both engines the
-- estate supports, and per the M28 law a directive could not guard this shape
-- anyway (124's measured MariaDB-10.6 venue note covers the family).

-- Pre-pass: collapse legacy twin groups to one row each, keeping the newest id.
-- The three NOT NULL columns join on plain `=`; `user_id` joins NULL-safely via
-- `<=>` so legacy NULL-user twin groups collapse too. JOIN-form multi-table
-- delete keeps the survivors out of the modified-table read (MySQL 1093).
DELETE dup
FROM media_markers dup
         JOIN media_markers keeper
             ON keeper.media_item_id = dup.media_item_id
                 AND keeper.marker_type = dup.marker_type
                 AND keeper.start_time_ms = dup.start_time_ms
                 AND keeper.user_id <=> dup.user_id
                 AND keeper.id > dup.id;

-- The guarded branches below compare indexes by name inside the current database
-- only, so table-specific index names cannot be confused with same-named indexes
-- on unrelated tables.
SET @dbname = DATABASE();

-- Add the unique key when it is absent; replay after a successful add is a no-op.
SET @preparedStatement = (SELECT IF(
                           (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
                            WHERE TABLE_SCHEMA = @dbname
                              AND TABLE_NAME = 'media_markers'
                              AND INDEX_NAME = 'uk_media_markers_item_type_start_user') > 0,
                           'SELECT 1',
                           'ALTER TABLE media_markers ADD UNIQUE KEY uk_media_markers_item_type_start_user (media_item_id, marker_type, start_time_ms, user_id)'
                       ));
PREPARE alterIfAbsent FROM @preparedStatement;
EXECUTE alterIfAbsent;
DEALLOCATE PREPARE alterIfAbsent;

-- Retire the plain (media_item_id) index once the unique key can carry it: it is a
-- strict left prefix of uk_media_markers_item_type_start_user, and every consumer
-- (findByMediaItem's WHERE media_item_id ORDER start_time_ms, the repository scans
-- the 136 family enumerated for this shape) is served by the unique key. Replays
-- after a successful drop are no-ops.
SET @preparedStatement = (SELECT IF(
                           (SELECT COUNT(*) FROM INFORMATION_SCHEMA.STATISTICS
                            WHERE TABLE_SCHEMA = @dbname
                              AND TABLE_NAME = 'media_markers'
                              AND INDEX_NAME = 'idx_media_item_id') = 0,
                           'SELECT 1',
                           'ALTER TABLE media_markers DROP INDEX idx_media_item_id'
                       ));
PREPARE alterIfPresent FROM @preparedStatement;
EXECUTE alterIfPresent;
DEALLOCATE PREPARE alterIfPresent;
