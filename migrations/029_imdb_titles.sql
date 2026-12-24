-- Step: IMDb Data Layer
-- Creates the `imdb_titles` table that holds a local copy of IMDb's free daily
-- datasets (title.basics.tsv.gz joined with title.ratings.tsv.gz), filtered to
-- movie-type titles. This is the foundation for movie metadata matching; the
-- importer (ImdbDatasetImporter) UPSERTs into it and ImdbLookup queries it.
--
-- Uses CREATE TABLE IF NOT EXISTS so it is safe to re-run: the ledger in
-- schema_migrations (SV-4.9, migration 076) normally SKIPS this file outright
-- — a recorded file whose checksum matches is not re-applied at all — and it
-- re-applies the file only when never recorded or checksum-diverged, where
-- the IF NOT EXISTS form is what keeps that replay safe. (The "no tracking
-- table" claim this header once carried was false — the ledger predates it;
-- see the numbering law in docs/data-model.md.)

CREATE TABLE IF NOT EXISTS imdb_titles (
    tconst            VARCHAR(16)       NOT NULL,
    primary_title     VARCHAR(512)      NOT NULL,
    original_title    VARCHAR(512)      NULL,
    normalized_title  VARCHAR(255)      NOT NULL,
    title_type        VARCHAR(20)       NOT NULL,
    start_year        SMALLINT UNSIGNED NULL,
    genres            VARCHAR(255)      NULL,
    runtime_minutes   INT UNSIGNED      NULL,
    average_rating    DECIMAL(3,1)      NULL,
    num_votes         INT UNSIGNED      NULL,
    PRIMARY KEY (tconst),
    INDEX idx_norm_year (normalized_title, start_year)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;
