-- Migrations: 141_media_item_people_join_table.sql
-- Date: 2026-12-05
--
-- Description: materialised cast index for the people browse rails
-- (S-server-once-34, finding phlix-server-once-008).
--
-- Problem: cast/crew metadata is stored inside every item's metadata_json
-- blob, and the ONLY people-aware route in the estate was
-- GET /api/v1/people/{personId}/photo (S73), which reads the flat artwork
-- cache by TMDB person id. There was no way to enumerate who appears in the
-- library or to fetch one person's filmography without scanning and decoding
-- every item's JSON.
--
-- Fix: a derived join table media_item_people (media_item_id, person_key,
-- name), identical in role to media_item_genres (migration 051): the blob
-- metadata_json.$.cast stays the canonical source of truth, this table is a
-- materialised index reconciled by the write path — insertCastRows() at
-- create() and syncCastRows() (DELETE+INSERT) whenever update() rewrites
-- metadata_json. A one-time JSON_TABLE backfill indexes existing rows here;
-- re-running it is a no-op guarded by INSERT IGNORE on the PRIMARY KEY, so
-- the migration file is replay-safe (the runner applies every file on every
-- run; there is no tracking table).
--
-- person_key law (derivation mirrors LibraryMetadataMatcher::personArtworkKey,
-- the same gate the photo rail serves on):
--   * a TMDB person id of at most 12 digits -> the digit string verbatim;
--   * else a non-empty raw profile_path     -> LOWER(SHA1(profile_path));
--   * else (pathless entry, name required)  -> LOWER(SHA1(CONCAT('name:', name))).
-- Digit keys (<= 12 chars) and hex keys (40 chars) are disjoint by length, so
-- the two namespaces cannot collide and need no prefix. MySQL SHA1() returns
-- uppercase hex — LOWER() is mandatory to match PHP sha1(); the CASE arms emit
-- exactly the lowercased form. Both sides trim the stored name; a person with
-- no usable name is not indexed at all (mirrors peopleList()'s filter).
--
-- Collation: person_key and name are utf8mb4_bin so the PK matches keys
-- EXACTLY (case/accent-sensitive), same law as media_item_genres.genre —
-- reads must never add a query-time COLLATE override, it defeats the index.
-- name is stored as provided for display; MIN(name) at read time keeps
-- pagination a total order across spelling variants.
--
-- Scope note: the cast list is indexed; crew entries stay per-item JSON.
-- Cast is the browse-relevant subset (the finding's ask); indexing crew too
-- would multiply the index for a surface nobody exposes (documented defer).
--
-- Sizing note (CRLF-safe): every statement below is terminated by ';' on its
-- own line end; the runner splits statements quote/comment-aware.

CREATE TABLE IF NOT EXISTS media_item_people (
    media_item_id CHAR(36) NOT NULL,
    person_key VARCHAR(64) COLLATE utf8mb4_bin NOT NULL,
    name VARCHAR(255) COLLATE utf8mb4_bin NOT NULL,
    PRIMARY KEY (media_item_id, person_key),
    INDEX idx_media_item_people_person_key (person_key),
    CONSTRAINT fk_media_item_people_media_item_id FOREIGN KEY (media_item_id) REFERENCES media_items (id) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- Backfill: derive (person_key, name) from every existing item's canonical
-- metadata_json.$.cast array. JSON_TABLE silently yields no rows for NULL or
-- non-JSON-blob metadata; the WHERE guard skips entries without a usable
-- name (NULL or blank after TRIM), matching the write-path filter. The PK
-- dedupes one person listed twice on one item; INSERT IGNORE makes any
-- overlap with rows the write path already reconciled a no-op, and replay
-- after a full apply changes nothing.
INSERT IGNORE INTO media_item_people (media_item_id, person_key, name)
SELECT mi.id,
    CASE
        WHEN jt.pid REGEXP '^[0-9]{1,12}$' THEN jt.pid
        WHEN jt.profile_path IS NOT NULL AND jt.profile_path <> '' THEN LOWER(SHA1(jt.profile_path))
        ELSE LOWER(SHA1(CONCAT('name:', TRIM(jt.name))))
    END,
    TRIM(jt.name)
    FROM media_items mi,
         JSON_TABLE(mi.metadata_json, '$.cast[*]' COLUMNS (name VARCHAR(255) PATH '$.name', pid VARCHAR(64) PATH '$.id', profile_path VARCHAR(511) PATH '$.profile_path')) AS jt
 WHERE jt.name IS NOT NULL AND TRIM(jt.name) <> '';
