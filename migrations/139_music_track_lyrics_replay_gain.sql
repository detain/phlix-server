-- ============================================================================
-- Migration 139: per-track lyrics + ReplayGain columns on `music_tracks`
-- ----------------------------------------------------------------------------
-- WHY: phlix-server-once-035. The scanner parsed audio for eight canonical tag
-- fields and threw the rest away — getID3's `option_tag_lyrics3` /
-- `option_tag_apetag` flags were left TRUE with a docblock admitting nothing
-- consumed the result, so embedded lyrics (USLT/SYLT/Lyrics3/APE `Lyrics`)
-- never reached storage, and ReplayGain values (`TXXX` / VorbisComment / APE
-- `RGA`-family items) were never parsed at all. There was no column to put
-- either into. This adds them; the scanner side lands in the same step
-- (`MusicLibraryScanner::mapId3Comments` / `probeViaFfprobe` / `upsertTrack`).
--
-- SEMANTICS (deliberate, and load-bearing for the client contract in 35b):
--   * `lyrics` MEDIUMTEXT NULL — the file's embedded UN SYNCHRONISED lyric text
--     as extracted at scan time (USLT first, then VorbisComment/APE `Lyrics`,
--     then Lyrics3v2, then a flattened SYLT frame as a last resort). Newlines
--     normalized to \n; trailing whitespace trimmed; values above ~1 MiB
--     truncated by the scanner (pathological tags must not bloat the row).
--     NULL means "the file carries no embedded lyric text the reader could
--     parse" — NOT "lyrics do not exist anywhere".
--   * `replay_gain_track` / `replay_gain_album` DOUBLE NULL — the RAW dB gain
--     values exactly as tagged ('-8.42 dB' -> -8.42), track/album reference
--     respectively. NULL = absent/unparseable ('N/A', 'infinite', garbage).
--     The SERVER NEVER APPLIES THESE VALUES. Adjudicated posture (finding,
--     review r1): playback normalization is a CLIENT decision against these
--     numbers (pregain / JS WebAudio); the existing ffmpeg `loudnorm` path in
--     `config/ffmpeg.php` stays exactly what it always was — a TRANSCODE-TIME
--     operation on re-encoded rungs only (SV-3.3), never a playback-gain
--     mechanism. Storing the tag is storage of metadata, not behavior.
--   * Values are NOT normalized, clamped or re-derived from album gain —
--     round-trip fidelity to the tag is the contract.
--
-- NO BACKFILL: every row stays NULL until the next successful probe of its
-- file rewrites it — `upsertTrack`'s change predicate compares these columns
-- (NULL-safe), so files whose tags now extract differently update naturally
-- rather than lying about having no lyrics. A SQL backfill would manufacture
-- exactly the false-negative the predicate is designed to avoid.
--
-- IDEMPOTENCE: each column is added only when absent (information_schema guard
-- + PREPARE), so a re-run against a migrated database is a clean no-op.
-- ============================================================================

SET @p139_lyrics_exists = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'music_tracks'
      AND COLUMN_NAME = 'lyrics'
);
SET @p139_lyrics = IF(
    @p139_lyrics_exists = 0,
    'ALTER TABLE `music_tracks` ADD COLUMN `lyrics` MEDIUMTEXT NULL DEFAULT NULL AFTER `duration_secs`',
    'SELECT 1'
);
PREPARE p139_lyrics_stmt FROM @p139_lyrics;
EXECUTE p139_lyrics_stmt;
DEALLOCATE PREPARE p139_lyrics_stmt;

SET @p139_rgtrack_exists = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'music_tracks'
      AND COLUMN_NAME = 'replay_gain_track'
);
SET @p139_rgtrack = IF(
    @p139_rgtrack_exists = 0,
    'ALTER TABLE `music_tracks` ADD COLUMN `replay_gain_track` DOUBLE NULL DEFAULT NULL AFTER `lyrics`',
    'SELECT 1'
);
PREPARE p139_rgtrack_stmt FROM @p139_rgtrack;
EXECUTE p139_rgtrack_stmt;
DEALLOCATE PREPARE p139_rgtrack_stmt;

SET @p139_rgalbum_exists = (
    SELECT COUNT(*)
    FROM information_schema.COLUMNS
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME = 'music_tracks'
      AND COLUMN_NAME = 'replay_gain_album'
);
SET @p139_rgalbum = IF(
    @p139_rgalbum_exists = 0,
    'ALTER TABLE `music_tracks` ADD COLUMN `replay_gain_album` DOUBLE NULL DEFAULT NULL AFTER `replay_gain_track`',
    'SELECT 1'
);
PREPARE p139_rgalbum_stmt FROM @p139_rgalbum;
EXECUTE p139_rgalbum_stmt;
DEALLOCATE PREPARE p139_rgalbum_stmt;
