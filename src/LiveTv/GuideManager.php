<?php

/**
 * Phlix media server component: LiveTv.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\LiveTv;

use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Common\Uuid;
use Phlix\LiveTv\Dto\RowAccess;
use Phlix\LiveTv\Dto\RowQuery;
use Phlix\Shared\Database\UpsertSyntax;
use Workerman\MySQL\Connection;

/**
 * Guide Manager - Electronic Program Guide (EPG) functionality.
 *
 * Provides functionality for:
 * - Program info retrieval
 * - Guide data caching
 * - Program search
 * - EPG data import/export
 *
 * ## Program Categories
 *
 * - CATEGORY_MOVIE: Feature films
 * - CATEGORY_SERIES: TV series episodes
 * - CATEGORY_NEWS: News broadcasts
 * - CATEGORY_SPORTS: Sports events
 * - CATEGORY_KIDS: Children's programming
 * - CATEGORY_MUSIC: Music broadcasts
 * - CATEGORY_EDUCATION: Educational content
 * - CATEGORY_OTHER: Miscellaneous content
 *
 * ## Rating Systems
 *
 * - RATING_SYSTEM_TV: US TV ratings (TV-Y, TV-G, etc.)
 * - RATING_SYSTEM_MPAA: MPAA film ratings (G, PG, etc.)
 * - RATING_SYSTEM_ACB: Australian Classification Board
 *
 * ## EPG Data Structure
 *
 * Each program contains:
 * - channel_id: Source channel
 * - title: Program title
 * - description: Program description
 * - start_time/end_time: Air time (Unix timestamps)
 * - category: Program category
 * - series_id: Series grouping (for episodes)
 * - episode info: episode_number, episode_title, series_episode
 * - rating: Content rating
 * - year: Release/production year
 * - is_repeat/is_film: Flags
 *
 * @author Phlix Development Team
 * @version 1.0.0
 * @see LiveTvManager For channel integration
 */
class GuideManager
{
    /** @var Connection Database connection */
    private Connection $db;

    /** @var StructuredLogger Structured logger instance */
    private StructuredLogger $logger;

    /**
     * In-memory cache for single-program lookups, keyed by program id.
     *
     * Entries are TTL-bound: ['data' => mapped program, 'expires_at' => unix second].
     *
     * @var array<string, array{data: array<string, mixed>, expires_at: int}>
     */
    private array $programCache = [];

    /**
     * In-memory cache for channel program listings, keyed
     * "$channelId:$bucketStart:$bucketEnd" with request windows bucketed to
     * self::CACHE_BUCKET_SECONDS. Entries are TTL-bound:
     * ['rows' => mapped programs, 'expires_at' => unix second].
     *
     * @var array<string, array{rows: array<int, array<string, mixed>>, expires_at: int}>
     */
    private array $channelCache = [];

    /** @var int Cache TTL in seconds (default: 1 hour) */
    private int $cacheTtl = 3600;

    /**
     * Aligns guide cache windows to this many seconds so lookups seconds
     * apart share one cached superset instead of leaking a never-hit entry
     * per distinct second-granular window (phlix-server-stream-003).
     */
    public const CACHE_BUCKET_SECONDS = 900;

    /** @var int Normalized records per batched import statement (phlix-server-stream-019). */
    public const PROGRAM_IMPORT_CHUNK_SIZE = 100;

    /** @var int Live program-cache entries allowed before FIFO eviction */
    private const PROGRAM_CACHE_LIMIT = 500;

    /** @var int Live channel-cache entries allowed before FIFO eviction */
    private const CHANNEL_CACHE_LIMIT = 200;

    /** @var \Closure|null Test seam returning "now" in unix seconds (null = time()) */
    private ?\Closure $clock = null;

    /**
     * Movie category.
     *
     * @var string
     */
    public const CATEGORY_MOVIE = 'movie';

    /**
     * TV series episode category.
     *
     * @var string
     */
    public const CATEGORY_SERIES = 'series';

    /**
     * News broadcast category.
     *
     * @var string
     */
    public const CATEGORY_NEWS = 'news';

    /**
     * Sports category.
     *
     * @var string
     */
    public const CATEGORY_SPORTS = 'sports';

    /**
     * Children's programming category.
     *
     * @var string
     */
    public const CATEGORY_KIDS = 'kids';

    /**
     * Music broadcast category.
     *
     * @var string
     */
    public const CATEGORY_MUSIC = 'music';

    /**
     * Educational content category.
     *
     * @var string
     */
    public const CATEGORY_EDUCATION = 'education';

    /**
     * Miscellaneous content category.
     *
     * @var string
     */
    public const CATEGORY_OTHER = 'other';

    /**
     * US TV rating system.
     *
     * @var string
     */
    public const RATING_SYSTEM_TV = 'tv';

    /**
     * MPAA film rating system.
     *
     * @var string
     */
    public const RATING_SYSTEM_MPAA = 'mpaa';

    /**
     * Australian Classification Board rating system.
     *
     * @var string
     */
    public const RATING_SYSTEM_ACB = 'acb';

    /**
     * Creates a new GuideManager instance.
     *
     * @param Connection $db Database connection
     * @param StructuredLogger|null $logger Optional logger, defaults to Livetv channel
     * @param callable|null $clock Optional test seam returning the current unix
     *                             second; cache TTL enforcement reads it through
     *                             now() instead of calling time() directly
     */
    public function __construct(Connection $db, ?StructuredLogger $logger = null, ?callable $clock = null)
    {
        $this->db = $db;
        $this->logger = $logger ?? LoggerFactory::get(LogChannels::LIVETV);
        $this->clock = $clock === null ? null : \Closure::fromCallable($clock);
    }

    /**
     * Current unix second — the injected clock when present, else time().
     */
    private function now(): int
    {
        return $this->clock !== null ? (int) ($this->clock)() : time();
    }

    /**
     * Get the currently airing program for a channel.
     *
     * @param string $channelId The channel identifier
     * @return array<string, mixed>|null The current program or null if none airing
     */
    public function getCurrentProgram(string $channelId): ?array
    {
        $now = time();

        $result = $this->db->query(
            "SELECT * FROM livetv_programs
             WHERE channel_id = ? AND start_time <= ? AND end_time > ?
             ORDER BY start_time DESC LIMIT 1",
            [$channelId, $now, $now]
        );

        $row = RowQuery::firstRow($result);
        if ($row === null) {
            return null;
        }

        return $this->mapProgram($row);
    }

    /**
     * Get a program by its ID.
     *
     * Uses in-memory cache for repeated lookups. Entries live for
     * $cacheTtl seconds inside this worker (the service is a container
     * singleton, so cache life is worker life, not request life) and the
     * row is re-read once an entry expires (phlix-server-stream-003).
     *
     * @param string $programId The program identifier
     * @return array<string, mixed>|null The program or null if not found
     */
    public function getProgram(string $programId): ?array
    {
        $entry = $this->programCache[$programId] ?? null;
        if ($entry !== null) {
            if ($entry['expires_at'] > $this->now()) {
                return $entry['data'];
            }

            unset($this->programCache[$programId]);
        }

        $result = $this->db->query(
            "SELECT * FROM livetv_programs WHERE program_id = ?",
            [$programId]
        );

        $row = RowQuery::firstRow($result);
        if ($row === null) {
            return null;
        }

        $program = $this->mapProgram($row);
        $this->programCache[$programId] = ['data' => $program, 'expires_at' => $this->now() + $this->cacheTtl];
        $this->pruneProgramCache();

        return $program;
    }

    /**
     * Get programs for a channel within a time range.
     *
     * Results are cached in this worker for $cacheTtl seconds (the service
     * is a container singleton; cache life is worker life, not request
     * life). Request windows are aligned to CACHE_BUCKET_SECONDS boundaries
     * for both the cache key and the underlying superset query, then rows
     * are re-filtered to the exact requested window on every call — so
     * second-granular lookups seconds apart share one entry instead of
     * leaking a never-hit entry each (phlix-server-stream-003).
     *
     * @param string $channelId The channel identifier
     * @param int $startTime Start timestamp (Unix)
     * @param int $endTime End timestamp (Unix)
     * @return array<int, array<string, mixed>> List of programs in time range
     *
     * @example
     * ```php
     * $programs = $guide->getProgramsForChannel('ch_1', time(), time() + 86400);
     * // Get all programs for the next 24 hours
     * ```
     */
    public function getProgramsForChannel(string $channelId, int $startTime, int $endTime): array
    {
        $bucketStart = $startTime - ($startTime % self::CACHE_BUCKET_SECONDS);
        $bucketSpan = self::CACHE_BUCKET_SECONDS - ($endTime % self::CACHE_BUCKET_SECONDS);
        $bucketEnd = $endTime + ($bucketSpan % self::CACHE_BUCKET_SECONDS);
        $cacheKey = "$channelId:$bucketStart:$bucketEnd";

        $rows = null;
        $entry = $this->channelCache[$cacheKey] ?? null;
        if ($entry !== null) {
            if ($entry['expires_at'] > $this->now()) {
                $rows = $entry['rows'];
            } else {
                unset($this->channelCache[$cacheKey]);
            }
        }

        if ($rows === null) {
            $result = $this->db->query(
                "SELECT * FROM livetv_programs
                 WHERE channel_id = ? AND start_time < ? AND end_time > ?
                 ORDER BY start_time ASC",
                [$channelId, $bucketEnd, $bucketStart]
            );

            $rows = [];
            foreach (RowQuery::rows($result) as $row) {
                $rows[] = $this->mapProgram($row);
            }

            $this->channelCache[$cacheKey] = ['rows' => $rows, 'expires_at' => $this->now() + $this->cacheTtl];
            $this->pruneChannelCache();
        }

        return $this->filterRowsToWindow($rows, $startTime, $endTime);
    }

    /**
     * Re-apply the exact requested window to (bucketed) cached rows.
     *
     * @param array<int, array<string, mixed>> $rows
     * @return array<int, array<string, mixed>>
     */
    private function filterRowsToWindow(array $rows, int $startTime, int $endTime): array
    {
        $filtered = [];
        foreach ($rows as $program) {
            $programStart = RowAccess::int($program, 'start_time');
            $programEnd = RowAccess::int($program, 'end_time');
            if ($programStart < $endTime && $programEnd > $startTime) {
                $filtered[] = $program;
            }
        }

        return $filtered;
    }

    /**
     * Sweep expired program-cache entries, then evict oldest-first until the
     * cache fits its cap. Insertion order is PHP array order, so shift() is FIFO.
     */
    private function pruneProgramCache(): void
    {
        $now = $this->now();
        foreach ($this->programCache as $key => $entry) {
            if ($entry['expires_at'] <= $now) {
                unset($this->programCache[$key]);
            }
        }

        while (count($this->programCache) > self::PROGRAM_CACHE_LIMIT) {
            array_shift($this->programCache);
        }
    }

    /**
     * Sweep expired channel-listing cache entries, then evict oldest-first
     * until the cache fits its cap.
     */
    private function pruneChannelCache(): void
    {
        $now = $this->now();
        foreach ($this->channelCache as $key => $entry) {
            if ($entry['expires_at'] <= $now) {
                unset($this->channelCache[$key]);
            }
        }

        while (count($this->channelCache) > self::CHANNEL_CACHE_LIMIT) {
            array_shift($this->channelCache);
        }
    }

    /**
     * Get programs for multiple channels within a time range.
     *
     * Returns programs grouped by channel ID.
     *
     * @param array<string> $channelIds List of channel identifiers
     * @param int $startTime Start timestamp (Unix)
     * @param int $endTime End timestamp (Unix)
     * @return array<string, array<int, array<string, mixed>>> Programs grouped by channel
     */
    public function getProgramsForChannels(array $channelIds, int $startTime, int $endTime): array
    {
        if (empty($channelIds)) {
            return [];
        }

        $placeholders = implode(',', array_fill(0, count($channelIds), '?'));
        $params = array_merge($channelIds, [$endTime, $startTime]);

        $result = $this->db->query(
            "SELECT * FROM livetv_programs
             WHERE channel_id IN ($placeholders) AND start_time < ? AND end_time > ?
             ORDER BY channel_id, start_time ASC",
            $params
        );

        $programsByChannel = [];
        foreach (RowQuery::rows($result) as $row) {
            $channelId = RowAccess::string($row, 'channel_id');
            if (!isset($programsByChannel[$channelId])) {
                $programsByChannel[$channelId] = [];
            }
            $programsByChannel[$channelId][] = $this->mapProgram($row);
        }

        return $programsByChannel;
    }

    /**
     * Search programs by title.
     *
     * Performs a LIKE search on program titles, returning upcoming programs.
     *
     * @param string $query Search query string
     * @param int $limit Maximum number of results (default: 50)
     * @return array<int, array<string, mixed>> Matching programs
     */
    public function searchPrograms(string $query, int $limit = 50): array
    {
        $searchTerm = "%$query%";

        $result = $this->db->query(
            "SELECT * FROM livetv_programs
             WHERE title LIKE ? AND end_time > ?
             ORDER BY start_time ASC
             LIMIT ?",
            [$searchTerm, time(), $limit]
        );

        $programs = [];
        foreach (RowQuery::rows($result) as $row) {
            $programs[] = $this->mapProgram($row);
        }

        return $programs;
    }

    /**
     * Get programs by category.
     *
     * @param string $category One of the CATEGORY_* constants
     * @param int $limit Maximum number of results (default: 100)
     * @return array<int, array<string, mixed>> Programs in category
     */
    public function getProgramsByCategory(string $category, int $limit = 100): array
    {
        $result = $this->db->query(
            "SELECT * FROM livetv_programs
             WHERE category = ? AND end_time > ?
             ORDER BY start_time ASC
             LIMIT ?",
            [$category, time(), $limit]
        );

        $programs = [];
        foreach (RowQuery::rows($result) as $row) {
            $programs[] = $this->mapProgram($row);
        }

        return $programs;
    }

    /**
     * Get upcoming episodes for a series.
     *
     * @param string $seriesId The series identifier
     * @param int $limit Maximum number of results (default: 20)
     * @return array<int, array<string, mixed>> Upcoming episodes
     */
    public function getUpcomingBySeries(string $seriesId, int $limit = 20): array
    {
        $result = $this->db->query(
            "SELECT * FROM livetv_programs
             WHERE series_id = ? AND end_time > ?
             ORDER BY start_time ASC
             LIMIT ?",
            [$seriesId, time(), $limit]
        );

        $programs = [];
        foreach (RowQuery::rows($result) as $row) {
            $programs[] = $this->mapProgram($row);
        }

        return $programs;
    }

    /**
     * Add or update a program in the guide.
     *
     * @param array<string, mixed> $data Program data including:
     *   - channel_id: string Required
     *   - title: string (default: 'Unknown')
     *   - description: string|null
     *   - start_time: int (default: current time)
     *   - end_time: int (default: current time + 1 hour)
     *   - category: string (default: CATEGORY_OTHER)
     *   - series_id: string|null
     *   - episode_number: int|null
     *   - episode_title: string|null
     *   - rating_system: string (default: RATING_SYSTEM_TV)
     *   - rating: string|null
     *   - year: int|null
     *   - series_episode: string|null
     *   - is_repeat: bool (default: false)
     *   - is_film: bool (default: false)
     *   - xmltv_id: string|null (EPG/xmltv channel ID for IPTV matching)
     * @return array<string, mixed>|null The upserted program or null on failure
     * @throws \InvalidArgumentException When an id-column value cannot fit
     *         CHAR(36) (F-11 refuse-loud, see normalizeProgramRow)
     */
    public function upsertProgram(array $data): ?array
    {
        $row = $this->normalizeProgramRow($data);

        $this->writeProgramChunk([$row]);

        // Scoped invalidation for the channel the record names, plus an
        // unconditional forget of the program id itself: the stale cached
        // row can live under a DIFFERENT stored channel (r1 finding 1).
        $this->invalidateCacheForChannel($row[1]);
        $this->invalidateImportedProgram($row[0], $row[1]);

        $this->logger->debug('Program upserted', ['program_id' => $row[0], 'title' => $row[2]]);

        return $this->getProgram($row[0]);
    }

    /**
     * Normalize one feed record into the 16 positional column values for
     * livetv_programs (order of writeProgramChunk()).
     *
     * Boundary defense in depth (the F-11 note moved here with the logic):
     * oversized feed ids are refused loud — clamping would silently re-key
     * rows — and every sized text column is clamped mb-safe so MySQL 1406
     * cannot abort a whole import batch.
     *
     * @param array<string, mixed> $data
     * @return array{0:string,1:string,2:string|null,3:mixed,4:mixed,5:mixed,6:mixed,7:mixed,8:mixed,9:mixed,10:mixed,11:mixed,12:mixed,13:mixed,14:mixed,15:mixed}
     *         16 positional column values, offsets 0-2 typed because call
     *         sites read them positionally (program_id/channel_id are string
     *         by construction; title is the clampToChars pass-through type).
     */
    private function normalizeProgramRow(array $data): array
    {
        $programIdRaw = $data['program_id'] ?? $this->generateUuid();
        $programId = is_string($programIdRaw) ? $programIdRaw : $this->generateUuid();
        $channelId = is_string($data['channel_id'] ?? null) ? (string) $data['channel_id'] : '';

        // F-11 follow-up: program_id/channel_id are CHAR(36) (migrations/
        // 028_livetv_base.sql:56/:57), so an oversized feed id hits the same
        // MySQL 1406 batch-abort the text clamps below defend against — but
        // unlike guide TEXT an id must NEVER be clamped: a truncated id
        // silently mis-keys the row, and the ON DUPLICATE KEY UPDATE write
        // would then overwrite an unrelated sibling program while orphaning
        // the real one. Legit ids are fixed-width by construction (UUIDs,
        // the SD md5 ids), so an over-long id is malformed feed data by
        // definition: refuse it loud and SKIP the record. Both import paths
        // (upsertPrograms, SdEpgService) count a refused record as one error
        // and the batch survives — the honest shape of "skip with counted
        // log" here.
        self::assertFitsIdColumn('program_id', $programId);
        self::assertFitsIdColumn('channel_id', $channelId);

        // F-11: guide text arrives from third-party EPG feeds (XMLTV, Schedules
        // Direct) with NO length contract. An over-long value aborts the whole
        // import batch with MySQL 1406 under strict mode, so every sized column
        // is clamped mb-safe at this boundary (widths from
        // migrations/028_livetv_base.sql). See clampToChars/clampToBytes.
        $title = self::clampToChars(is_string($data['title'] ?? null) ? $data['title'] : 'Unknown', 512);
        $description = isset($data['description']) && is_string($data['description'])
            ? self::clampToBytes($data['description'], 65535) // TEXT is a BYTE budget under utf8mb4
            : null;
        $category = isset($data['category']) && is_string($data['category'])
            ? self::clampToChars($data['category'], 64)
            : ($data['category'] ?? self::CATEGORY_OTHER);
        $seriesId = isset($data['series_id']) && is_string($data['series_id'])
            ? self::clampToChars($data['series_id'], 255)
            : ($data['series_id'] ?? null);
        $episodeTitle = isset($data['episode_title']) && is_string($data['episode_title'])
            ? self::clampToChars($data['episode_title'], 255)
            : ($data['episode_title'] ?? null);
        $ratingSystem = isset($data['rating_system']) && is_string($data['rating_system'])
            ? self::clampToChars($data['rating_system'], 16)
            : ($data['rating_system'] ?? self::RATING_SYSTEM_TV);
        $rating = isset($data['rating']) && is_string($data['rating'])
            ? self::clampToChars($data['rating'], 16)
            : ($data['rating'] ?? null);
        $seriesEpisode = isset($data['series_episode']) && is_string($data['series_episode'])
            ? self::clampToChars($data['series_episode'], 32)
            : ($data['series_episode'] ?? null);

        return [
            $programId,
            $channelId,
            $title,
            $description,
            $data['start_time'] ?? $this->now(),
            $data['end_time'] ?? ($this->now() + 3600),
            $category,
            $seriesId,
            $data['episode_number'] ?? null,
            $episodeTitle,
            $ratingSystem,
            $rating,
            $data['year'] ?? null,
            $seriesEpisode,
            $data['is_repeat'] ?? false,
            $data['is_film'] ?? false,
        ];
    }

    /**
     * Write normalized rows with one INSERT ... ON DUPLICATE KEY UPDATE
     * statement (the house batched-upsert shape, e.g.
     * {@see \Phlix\Server\Arr\CustomFormatSyncer::recordSyncEntries()}).
     *
     * Result intentionally discarded (WriteResult census: non-consumer).
     *
     * @param array<int, array<int, mixed>> $chunk Each row: 16 positional column values
     */
    private function writeProgramChunk(array $chunk): void
    {
        $tuple = '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, NOW(), NOW())';
        $placeholders = implode(', ', array_fill(0, count($chunk), $tuple));

        $params = [];
        foreach ($chunk as $row) {
            foreach ($row as $value) {
                $params[] = $value;
            }
        }

        $this->db->query(
            UpsertSyntax::adapt("INSERT INTO livetv_programs
             (program_id, channel_id, title, description, start_time, end_time,
              category, series_id, episode_number, episode_title, rating_system,
              rating, year, series_episode, is_repeat, is_film, created_at, updated_at)
             VALUES $placeholders
              AS new_row
             ON DUPLICATE KEY UPDATE
                title = new_row.title,
                description = new_row.description,
                start_time = new_row.start_time,
                end_time = new_row.end_time,
                category = new_row.category,
                series_id = new_row.series_id,
                episode_number = new_row.episode_number,
                episode_title = new_row.episode_title,
                rating_system = new_row.rating_system,
                rating = new_row.rating,
                year = new_row.year,
                series_episode = new_row.series_episode,
                is_repeat = new_row.is_repeat,
                is_film = new_row.is_film,
                updated_at = NOW()"),
            $params
        );
    }

    /**
     * Import program records with batched upserts and scoped invalidation.
     *
     * phlix-server-stream-019: one statement per PROGRAM_IMPORT_CHUNK_SIZE
     * records replaces the per-program statement loop, and guide cache
     * invalidation afterwards reaches only the channels the records touched.
     * Per-record problems keep the error strings importGuideData has always
     * returned ("Missing required fields: ", "Error importing program: ");
     * if a whole batched statement is rejected, the chunk is retried
     * row-by-row so one hostile record cannot sink the rest — the same
     * isolation the old per-record loop provided.
     *
     * @param array<int, array<string, mixed>> $records
     * @return array{imported: int, errors: array<string>}
     */
    public function upsertPrograms(array $records): array
    {
        $rows = [];
        $errors = [];

        foreach ($records as $data) {
            try {
                if (!isset($data['channel_id']) || !isset($data['start_time']) || !isset($data['end_time'])) {
                    $errors[] = "Missing required fields: " . json_encode($data);
                    continue;
                }

                $rows[] = $this->normalizeProgramRow($data);
            } catch (\Throwable $e) {
                $errors[] = "Error importing program: " . $e->getMessage();
            }
        }

        $imported = 0;
        $touchedChannels = [];
        $writtenPrograms = [];

        foreach (array_chunk($rows, self::PROGRAM_IMPORT_CHUNK_SIZE) as $chunk) {
            try {
                $this->writeProgramChunk($chunk);
                $imported += count($chunk);
            } catch (\Throwable) {
                // The batch statement was rejected wholesale: retry per
                // record so the failure is attributed to the records that
                // caused it and healthy rows still land.
                foreach ($chunk as $row) {
                    try {
                        $this->writeProgramChunk([$row]);
                        $imported++;
                    } catch (\Throwable $e) {
                        $errors[] = "Error importing program: " . $e->getMessage();
                    }
                }
            }

            foreach ($chunk as $row) {
                $touchedChannels[(string) $row[1]] = true;
                $writtenPrograms[(string) $row[0]] = (string) $row[1];
            }
        }

        foreach (array_keys($touchedChannels) as $channelId) {
            $this->invalidateCacheForChannel((string) $channelId);
        }

        // Read-after-write coherence for re-used program ids (r1 finding 1):
        // channel-scoped invalidation above keys on the INPUT channel, but
        // writeProgramChunk never rewrites channel_id, so the pre-write row
        // may still be cached — and listed — under its OLD channel.
        foreach ($writtenPrograms as $programId => $importedChannelId) {
            $this->invalidateImportedProgram((string) $programId, (string) $importedChannelId);
        }

        $this->logger->info('Guide data imported', ['imported' => $imported, 'errors' => count($errors)]);

        return [
            'imported' => $imported,
            'errors' => $errors,
        ];
    }

    /**
     * Width of the CHAR(36) id columns on livetv_programs (program_id,
     * channel_id — migrations/028_livetv_base.sql:56/:57).
     */
    private const ID_COLUMN_CHARS = 36;

    /**
     * Refuse a record whose id-column value cannot fit CHAR(36).
     *
     * Deliberately NOT a clamp (see the F-11 follow-up note in
     * {@see self::upsertProgram()}): truncation of an id silently re-keys
     * the row, so malformed feed ids fail loud instead. The echoed value is
     * bounded — a hostile feed could carry megabytes in these fields and
     * exception text flows into import error lists and logs.
     *
     * @throws \InvalidArgumentException When the value exceeds the column width.
     */
    private static function assertFitsIdColumn(string $column, string $value): void
    {
        if (mb_strlen($value, 'UTF-8') <= self::ID_COLUMN_CHARS) {
            return;
        }

        throw new \InvalidArgumentException(sprintf(
            'Refusing guide program record: %s exceeds the %d-character id column width: %s',
            $column,
            self::ID_COLUMN_CHARS,
            json_encode(mb_substr($value, 0, 80, 'UTF-8') . '…')
        ));
    }

    /**
     * Clamp a string to a CHARACTER budget (VARCHAR(n) under utf8mb4 counts
     * characters, not bytes).
     *
     * Ellipsis policy: a clamped value ends with `…` inside the budget (budget
     * - 1 characters + the ellipsis), signalling truncation to readers without
     * ever exceeding the column width. Never used for binary-ish fields; guide
     * text is UTF-8 by contract from both EPG sources.
     */
    private static function clampToChars(?string $value, int $charBudget): ?string
    {
        if ($value === null) {
            return null;
        }

        if (mb_strlen($value, 'UTF-8') <= $charBudget) {
            return $value;
        }

        return mb_substr($value, 0, $charBudget - 1, 'UTF-8') . '…';
    }

    /**
     * Clamp a string to a BYTE budget (TEXT columns are byte-capped
     * regardless of charset).
     *
     * {@see mb_strcut()} cuts at a UTF-8 character boundary so the stored
     * value can never end mid-sequence (a byte-wise substr would be rejected
     * with MySQL 1366 and lose the whole batch — the exact failure mode
     * media_streams learned the hard way, cf. MediaScanner::streamLanguage()).
     * Ellipsis policy mirrors {@see self::clampToChars()}: `…` (3 UTF-8 bytes)
     * occupies the tail of the budget.
     */
    private static function clampToBytes(?string $value, int $byteBudget): ?string
    {
        if ($value === null) {
            return null;
        }

        if (strlen($value) <= $byteBudget) {
            return $value;
        }

        return mb_strcut($value, 0, $byteBudget - 3, 'UTF-8') . '…';
    }

    /**
     * Delete a program from the guide.
     *
     * @param string $programId The program to delete
     * @return bool True if deleted, false if not found
     */
    public function deleteProgram(string $programId): bool
    {
        $program = $this->getProgram($programId);
        if (!$program) {
            return false;
        }

        $this->db->query("DELETE FROM livetv_programs WHERE program_id = ?", [$programId]);

        $channelId = is_string($program['channel_id'] ?? null) ? (string) $program['channel_id'] : '';
        $this->invalidateCacheForChannel($channelId);

        $this->logger->debug('Program deleted', ['program_id' => $programId]);

        return true;
    }

    /**
     * Remove programs that have ended before the cutoff date.
     *
     * @param int $daysToKeep Number of days of programs to retain (default: 7)
     * @return int Number of programs deleted
     */
    public function cleanupOldPrograms(int $daysToKeep = 7): int
    {
        $cutoff = time() - ($daysToKeep * 86400);

        $result = $this->db->query(
            "DELETE FROM livetv_programs WHERE end_time < ?",
            [$cutoff]
        );

        // Workerman MySQL\Connection::query() returns rowCount for DELETE
        // statements; fall back to 0 for unexpected return shapes.
        $deleted = is_int($result) ? $result : 0;

        if ($deleted > 0) {
            $this->logger->info('Cleaned up old programs', ['deleted' => $deleted, 'cutoff_days' => $daysToKeep]);
            $this->clearCache();
        }

        return $deleted;
    }

    /**
     * Import guide data from an external source.
     *
     * Accepts an array of program data arrays and inserts/updates them with
     * batched upserts and channel-scoped invalidation (delegates to
     * {@see self::upsertPrograms()}).
     * Requires channel_id, start_time, and end_time for each program.
     *
     * @param array<int, array<string, mixed>> $programs Array of program data
     * @return array{imported: int, errors: array<string>} Import results with count and errors
     *
     * @example
     * ```php
     * $result = $guide->importGuideData([
     *     ['channel_id' => 'ch_1', 'title' => 'News', 'start_time' => time(), 'end_time' => time() + 3600],
     * ]);
     * echo "Imported: {$result['imported']}, Errors: " . count($result['errors']);
     * ```
     */
    public function importGuideData(array $programs): array
    {
        return $this->upsertPrograms($programs);
    }

    /**
     * Export guide data for a time range.
     *
     * @param int $startTime Start timestamp (Unix)
     * @param int $endTime End timestamp (Unix)
     * @return array<int, array<string, mixed>> Programs in the time range
     */
    public function exportGuideData(int $startTime, int $endTime): array
    {
        $result = $this->db->query(
            "SELECT * FROM livetv_programs
             WHERE start_time >= ? AND start_time <= ?
             ORDER BY channel_id, start_time ASC",
            [$startTime, $endTime]
        );

        $programs = [];
        foreach (RowQuery::rows($result) as $row) {
            $programs[] = $this->mapProgram($row);
        }

        return $programs;
    }

    /**
     * Get guide data for a specific channel.
     *
     * Convenience method that fetches programs for the next N days.
     *
     * @param string $channelId The channel identifier
     * @param int $days Number of days to fetch (default: 7)
     * @return array<int, array<string, mixed>> Upcoming programs
     */
    public function getChannelGuide(string $channelId, int $days = 7): array
    {
        $startTime = time();
        $endTime = $startTime + ($days * 86400);

        return $this->getProgramsForChannel($channelId, $startTime, $endTime);
    }

    /**
     * Set the cache TTL (time-to-live).
     *
     * @param int $seconds Cache TTL in seconds
     * @return void
     */
    public function setCacheTtl(int $seconds): void
    {
        $this->cacheTtl = $seconds;
    }

    /**
     * Clear all cached program data.
     *
     * @return void
     */
    public function clearCache(): void
    {
        $this->programCache = [];
        $this->channelCache = [];
        $this->logger->debug('Guide cache cleared');
    }

    /**
     * Get cache statistics.
     *
     * @return array{entries: int, ttl: int} Cache stats
     */
    public function getCacheStats(): array
    {
        return [
            'entries' => count($this->programCache) + count($this->channelCache),
            'ttl' => $this->cacheTtl,
        ];
    }

    /**
     * Invalidate cache entries for one channel.
     *
     * Scoped (phlix-server-stream-019): drops this channel's listing
     * entries and its cached single-program lookups; every other channel's
     * entries survive. The old full-clear let each record imported by an
     * EPG sync wipe the entire guide cache once per program.
     *
     * Coherence for a written program id itself is handled separately by
     * {@see self::invalidateImportedProgram()} — a re-assigned id's stale
     * row lives under a different channel than the write names.
     *
     * @param string $channelId The channel whose cache should be invalidated
     * @return void
     */
    private function invalidateCacheForChannel(string $channelId): void
    {
        $this->invalidateChannelListings($channelId);

        foreach ($this->programCache as $programId => $entry) {
            if (($entry['data']['channel_id'] ?? null) === $channelId) {
                unset($this->programCache[$programId]);
            }
        }
    }

    /**
     * Drop every cached listing bucket for one channel.
     *
     * Keys are "channelId:bucketStart:bucketEnd", so the ':' separator
     * keeps the prefix match exact per channel.
     *
     * @param string $channelId
     * @return void
     */
    private function invalidateChannelListings(string $channelId): void
    {
        $prefix = $channelId . ':';
        foreach (array_keys($this->channelCache) as $key) {
            if (str_starts_with($key, $prefix)) {
                unset($this->channelCache[$key]);
            }
        }
    }

    /**
     * Forget one written program from the lookup cache, whatever channel it
     * was cached under (r1 finding 1: scoping invalidation by the INPUT
     * channel alone left a read-after-write hole — writeProgramChunk never
     * rewrites channel_id, so a feed that re-uses a program id rewrites the
     * row still stored (and listed) under its OLD channel; both the entry
     * and that channel's buckets are stale the moment the write lands).
     *
     * @param string $programId         Program id just written.
     * @param string $importedChannelId Channel the import record named.
     * @return void
     */
    private function invalidateImportedProgram(string $programId, string $importedChannelId): void
    {
        $entry = $this->programCache[$programId] ?? null;
        unset($this->programCache[$programId]);

        if (!is_array($entry)) {
            return;
        }

        $storedChannel = is_string($entry['data']['channel_id'] ?? null) ? $entry['data']['channel_id'] : '';
        if ($storedChannel !== '' && $storedChannel !== $importedChannelId) {
            // The row beneath the old channel's buckets WAS just modified.
            $this->invalidateChannelListings($storedChannel);
        }
    }

    /**
     * Map a database row to a program array.
     *
     * @param array<string, mixed> $row Raw database row
     * @return array<string, mixed> Normalized program data
     */
    private function mapProgram(array $row): array
    {
        $start = RowAccess::int($row, 'start_time');
        $end = RowAccess::int($row, 'end_time');

        return [
            'id' => $row['program_id'] ?? null,
            'program_id' => $row['program_id'] ?? null,
            'channel_id' => $row['channel_id'] ?? null,
            'title' => $row['title'] ?? null,
            'description' => $row['description'] ?? null,
            'start_time' => $start,
            'end_time' => $end,
            'duration' => $end - $start,
            'category' => $row['category'] ?? null,
            'series_id' => $row['series_id'] ?? null,
            'episode_number' => RowAccess::intOrNull($row, 'episode_number'),
            'episode_title' => $row['episode_title'] ?? null,
            'rating_system' => $row['rating_system'] ?? null,
            'rating' => $row['rating'] ?? null,
            'year' => RowAccess::intOrNull($row, 'year'),
            'series_episode' => $row['series_episode'] ?? null,
            'is_repeat' => RowAccess::bool($row, 'is_repeat'),
            'is_film' => RowAccess::bool($row, 'is_film'),
            'created_at' => $row['created_at'] ?? null,
            'updated_at' => $row['updated_at'] ?? null,
        ];
    }

    /**
     * Generate a unique UUID v4 string.
     *
     * @return string A UUID in the format xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx
     */
    private function generateUuid(): string
    {
        return Uuid::v4();
    }
}
