<?php

/**
 * Phlix media server component: Admin.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Admin;

use DateTime;
use Phlix\Common\Util\RowMap;
use Phlix\Media\Library\ItemRepository;
use Phlix\Session\PlaybackController;
use Phlix\Session\SessionManager;
use Phlix\Stats\StatsCollector;
use Workerman\MySQL\Connection;

/**
 * Dashboard service providing aggregated data for the admin dashboard.
 *
 * This service aggregates data from StatsCollector, SessionManager, and PlaybackController
 * to provide:
 * - Currently active playback sessions (now playing)
 * - Top users leaderboard by watch time
 * - Top media items by play count
 * - Storage usage summary by media type
 * - Recent activity feed (playback, library, auth events)
 *
 * @author Phlix Team
 * @version 1.0.0
 * @description Admin dashboard data aggregation service
 *
 * @see StatsCollector For stats aggregation
 * @see SessionManager For session management
 * @see PlaybackController For real playback-state (now playing) reads
 */
class DashboardService
{
    /** @var StatsCollector Stats aggregation service */
    private StatsCollector $stats;

    /** @var SessionManager Session management service */
    private SessionManager $sessions;

    /** @var PlaybackController Real playback-state (now playing) reads */
    private PlaybackController $playback;

    /** @var ItemRepository Media item data access */
    private ItemRepository $items;

    /** @var Connection Database connection */
    private Connection $db;

    /**
     * Creates a new DashboardService instance.
     *
     * @param StatsCollector $stats Stats aggregation service
     * @param SessionManager $sessions Session management service
     * @param PlaybackController $playback Real playback-state (now playing) reads
     * @param ItemRepository $items Media item data access
     * @param Connection $db Database connection
     */
    public function __construct(
        StatsCollector $stats,
        SessionManager $sessions,
        PlaybackController $playback,
        ItemRepository $items,
        Connection $db
    ) {
        $this->stats = $stats;
        $this->sessions = $sessions;
        $this->playback = $playback;
        $this->items = $items;
        $this->db = $db;
    }

    /**
     * Get all currently active playback sessions.
     *
     * Returns data for every `playback_state` row currently marked 'playing'
     * or 'paused' (the real progress source, joined to its session's owner),
     * including user info, media info, playback progress, and device
     * information. S-server-stream-18 re-home: the earlier implementation
     * polled an in-memory streaming subsystem that no caller ever fed, so
     * the endpoint was permanently empty.
     *
     * @return array<int, array{
     *     stream_id: string,
     *     user_id: string,
     *     username: string|null,
     *     media_item_id: string,
     *     media_title: string|null,
     *     media_type: string|null,
     *     poster_url: string|null,
     *     position_ticks: int,
     *     duration_ticks: int,
     *     progress_percent: float,
     *     status: string,
     *     device_name: string|null,
     *     device_type: string|null
     * }> Active playback sessions
     */
    public function getNowPlaying(): array
    {
        $states = $this->playback->getActivePlaybackStates();
        if ($states === []) {
            return [];
        }

        // M10 (srphp major 3): batch-then-render. The per-row findById /
        // getSession / username lookups made one admin refresh cost ~3N
        // queries; the poll now resolves items, sessions and usernames in
        // three batched reads and renders from the maps. A map miss is
        // exactly the old per-row null, so no rendering behavior moved.
        // The old isActive() filter loop is gone: the SQL status predicate
        // is now the single source of that decision.
        $itemsById = $this->itemsByIds(array_map(
            static fn (array $state): string => $state['media_item_id'],
            $states
        ));
        $sessionsById = $this->sessions->getSessionsByIds(array_map(
            static fn (array $state): string => $state['session_id'],
            $states
        ));
        $usernamesById = $this->usernamesByIds(array_map(
            static fn (array $state): string => $state['user_id'],
            $states
        ));

        $result = [];
        foreach ($states as $state) {
            $mediaItem = $itemsById[$state['media_item_id']] ?? null;
            $session = $sessionsById[$state['session_id']] ?? null;

            $mediaTitle = is_array($mediaItem) ? $this->toString($mediaItem['name'] ?? null) : null;
            $mediaType = is_array($mediaItem) ? $this->toString($mediaItem['type'] ?? null) : null;
            $deviceName = is_array($session) ? $this->toString($session['device_name'] ?? null) : null;
            $deviceType = is_array($session) ? $this->toString($session['device_type'] ?? null) : null;

            $positionTicks = $state['position_ticks'];
            $durationTicks = $state['duration_ticks'];

            $result[] = [
                'stream_id' => $state['id'],
                'user_id' => $state['user_id'],
                'username' => $usernamesById[$state['user_id']] ?? null,
                'media_item_id' => $state['media_item_id'],
                'media_title' => $mediaTitle,
                'media_type' => $mediaType,
                'poster_url' => $this->getPosterUrl($mediaItem),
                'position_ticks' => $positionTicks,
                'duration_ticks' => $durationTicks,
                'progress_percent' => $durationTicks > 0 ? ($positionTicks / $durationTicks) * 100 : 0.0,
                'status' => $state['playback_status'],
                'device_name' => $deviceName,
                'device_type' => $deviceType,
            ];
        }

        return $result;
    }

    /**
     * Get top users leaderboard by watch time.
     *
     * @param int $limit Maximum number of users to return (default: 10)
     * @param int|null $days Number of days to look back (default: 30, null for all time)
     *
     * Rows for since-deleted accounts are excluded, so every returned entry
     * carries a resolved username — no blank rows.
     *
     * @return array<int, array{
     *     user_id: string,
     *     username: string,
     *     total_watch_time: int,
     *     play_count: int,
     *     avatar_url: string|null
     * }> Top users sorted by total watch time
     */
    public function getTopUsers(int $limit = 10, ?int $days = 30): array
    {
        $since = $days !== null ? new DateTime("-{$days} days") : null;
        // S-metadata-12: $days === null means all-time on THIS service's
        // documented contract, so it forwards as the collector's explicit
        // opt-in — the wire behavior of every DashboardService caller is
        // byte-identical to pre-fix.
        $statsData = $this->stats->getTopUsers($limit, $since, $days === null);

        // S-platform-12: the prefetch face of the leaderboard — one username
        // IN-query and one avatar IN-query instead of the historical per-row
        // WHERE id = ? pair (N rows used to cost 2N queries). StatsCollector::
        // getTopUsers() normalises user_id to string, so raw-key map misses
        // below match the old helper's null contract exactly.
        $userIds = array_map(static fn (array $row): string => $row['user_id'], $statsData);
        $usernamesById = $this->usernamesByIds($userIds);
        $avatarUrlsById = $this->avatarUrlsByIds($userIds);

        $result = [];
        foreach ($statsData as $row) {
            $username = $usernamesById[$row['user_id']] ?? null;

            // S14 orphan guard (defense-in-depth). StatsCollector::getTopUsers()
            // already INNER JOINs users so deleted-account events are dropped at
            // the query level; a map miss here means the account was removed in
            // the TOCTOU window — the same null the per-id lookup returned — so
            // skip it rather than surface a blank leaderboard row.
            if ($username === null) {
                continue;
            }

            $result[] = [
                'user_id' => $row['user_id'],
                'username' => $username,
                'total_watch_time' => $row['total_watch_time'],
                'play_count' => $row['play_count'],
                'avatar_url' => $avatarUrlsById[$row['user_id']] ?? null,
            ];
        }

        return $result;
    }

    /**
     * Get top media items by play count.
     *
     * @param int $limit Maximum number of items to return (default: 10)
     * @param int|null $days Number of days to look back (default: 30, null for all time)
     *
     * Orphaned rows (plays whose media item was deleted) are excluded, so the
     * returned entries always carry a resolved title/type — no blank rows.
     *
     * @return array<int, array{
     *     media_item_id: string,
     *     title: string,
     *     type: string,
     *     poster_url: string|null,
     *     play_count: int,
     *     total_duration: int
     * }> Top media items sorted by play count
     */
    public function getTopMedia(int $limit = 10, ?int $days = 30): array
    {
        $since = $days !== null ? new DateTime("-{$days} days") : null;
        // S-metadata-12: $days === null means all-time on THIS service's
        // documented contract, so it forwards as the collector's explicit
        // opt-in — the wire behavior of every DashboardService caller is
        // byte-identical to pre-fix.
        $statsData = $this->stats->getTopMedia($limit, $since, $days === null);

        // M10 (srphp major 3): one batched hydrate instead of findById per
        // stats row. The S14 orphan guard is unchanged in law and order:
        // rows are still walked in rank order and a row whose item no longer
        // hydrates is hidden, not blanked.
        $itemsById = $this->itemsByIds(array_map(
            fn (array $row): string => $this->toString($row['media_item_id']),
            $statsData
        ));

        $result = [];
        foreach ($statsData as $row) {
            $mediaItem = $itemsById[$this->toString($row['media_item_id'])] ?? null;

            // S14 orphan guard (defense-in-depth). StatsCollector::getTopMedia()
            // already INNER JOINs media_items so deleted-item plays are dropped
            // at the query level; this also covers the TOCTOU race where an item
            // is removed between that aggregate query and this hydrate. Either
            // way a blank (null-title / no-poster) row can never reach the
            // dashboard — orphaned rows are hidden, not shown as a placeholder.
            if (!is_array($mediaItem)) {
                continue;
            }

            // E-09 cohort 5a: RowMap fold of the pre-fold strict-guard ternaries
            // (fallbacks transcribed); byte-identity pinned by the legacy-oracle
            // vectors in tests/Unit/Admin/DashboardServiceTest.php. The feed is
            // StatsCollector::getTopMedia(), which re-builds every row through
            // its own integer normalizer, so the pre-fold false arm could never
            // fire on a real row; the fold only drops that never-fires hazard.
            $playCount = RowMap::int($row, 'play_count', 0);
            $totalDuration = RowMap::int($row, 'total_duration', 0);

            $result[] = [
                'media_item_id' => $this->toString($row['media_item_id']),
                'title' => $this->toString($mediaItem['name'] ?? null),
                'type' => $this->toString($mediaItem['type'] ?? null),
                'poster_url' => $this->getPosterUrl($mediaItem),
                'play_count' => $playCount,
                'total_duration' => $totalDuration,
            ];
        }

        return $result;
    }

    /**
     * Get storage usage summary grouped by media type.
     *
     * Returns the most recent storage snapshot for each media type,
     * including item count, total bytes, and transcode cache usage.
     *
     * ## Why the query AGGREGATES (S102 review r1, MED-2)
     *
     * The latest-snapshot join can legitimately return SEVERAL rows for the same
     * `media_type` — one per `library_id` when a snapshot is recorded per library,
     * and historically one per raw `media_items.type` folded into the same coarse
     * bucket. The `match` below used to ASSIGN (`=`) while the query ordered by
     * `total_bytes DESC`, so the SMALLEST colliding row won and the rest vanished
     * from the headline totals: measured on real MySQL, 13 folded types worth
     * 91,000 bytes produced five totals summing to 31,000. Both halves are now
     * additive — `SUM(…) GROUP BY media_type` in SQL, and `+=` in PHP — so a
     * bucket's bytes cannot be dropped by a duplicate row no matter which side
     * produced it. `ORDER BY SUM(ss.total_bytes)` is spelled out rather than using
     * the select alias, because an alias that shadows a real column name is
     * exactly the kind of `GROUP BY`/`ORDER BY` ambiguity `ONLY_FULL_GROUP_BY`
     * has bitten this repo with before.
     *
     * ## The two halves are pinned SEPARATELY, on purpose (S102 review r2, MED-1)
     *
     * The halves hide each other: the SQL `GROUP BY` collapses the result set to one
     * row per `media_type`, so the `+=` never sees a second row — and with `+=` in
     * place the `SUM` is equally invisible. Every test therefore used to pass with
     * EITHER half reverted, and only the simultaneous revert was caught. That is a
     * live trap, because the deferred per-library snapshot writer will start
     * emitting one row per `library_id` per bucket, and "the SQL already groups" is
     * a plausible reason to simplify these arms back to `=` — three 1 TB libraries
     * would then render as 1 TB with a green suite. So each half now has its own
     * regression:
     *
     * - the PHP `+=` arms →
     *   {@see \Phlix\Tests\Unit\Admin\DashboardServiceTest::test_get_storage_summary_sums_two_rows_for_one_bucket}
     *   (mocked, no database: two `movie` rows, 1,000 + 2,000, must be 3,000)
     * - the SQL `SUM`/`GROUP BY` →
     *   {@see \Phlix\Tests\Integration\Stats\PlaybackEventMediaTypeEnumTest::testTheQueryItselfCollapsesDuplicateRowsIntoOneItemPerBucket}
     *   (real MySQL: two rows per bucket in one second must be FIVE `items` rows)
     *
     * Do not "simplify" either half without watching one of those go red.
     *
     * @return array{
     *     movie_bytes: int,
     *     series_bytes: int,
     *     music_bytes: int,
     *     photo_bytes: int,
     *     book_bytes: int,
     *     transcode_cache_bytes: int,
     *     items: array<int, array{
     *         media_type: string,
     *         item_count: int,
     *         total_bytes: int,
     *         transcode_cache_bytes: int,
     *         formatted_total: string,
     *         formatted_cache: string
     *     }>,
     *     formatted_transcode_cache: string
     * } Storage summary
     */
    public function getStorageSummary(): array
    {
        /** @var array<array<string, mixed>> $rows */
        $rows = $this->db->query(
            "SELECT
                ss.media_type,
                SUM(ss.item_count) AS item_count,
                SUM(ss.total_bytes) AS total_bytes,
                SUM(ss.transcode_cache_bytes) AS transcode_cache_bytes,
                MAX(ss.recorded_at) AS recorded_at
             FROM stats_storage ss
             INNER JOIN (
                 SELECT
                     media_type,
                     MAX(recorded_at) AS max_recorded_at
                 FROM stats_storage
                 GROUP BY media_type
             ) latest ON ss.media_type = latest.media_type
                 AND ss.recorded_at = latest.max_recorded_at
             GROUP BY ss.media_type
             ORDER BY SUM(ss.total_bytes) DESC"
        );

        /** @var array{movie_bytes: int, series_bytes: int, music_bytes: int, photo_bytes: int, book_bytes: int, transcode_cache_bytes: int, items: array<int, array{media_type: string, item_count: int, total_bytes: int, transcode_cache_bytes: int, formatted_total: string, formatted_cache: string}>, formatted_transcode_cache: string} $result */
        $result = [
            'movie_bytes' => 0,
            'series_bytes' => 0,
            'music_bytes' => 0,
            'photo_bytes' => 0,
            'book_bytes' => 0,
            'transcode_cache_bytes' => 0,
            'items' => [],
        ];

        foreach ($rows as $row) {
            // E-09 cohort 5a: RowMap fold of the isset+is_numeric ternaries (the
            // storage snapshot rows carry stringy SUM()/COUNT() results, which
            // intFromNumeric casts exactly like the pre-fold (int) arms). Tests:
            // tests/Unit/Admin/DashboardServiceTest.php legacy-oracle vectors.
            $totalBytes = RowMap::intFromNumeric($row, 'total_bytes', 0);
            $cacheBytes = RowMap::intFromNumeric($row, 'transcode_cache_bytes', 0);
            $itemCount = RowMap::intFromNumeric($row, 'item_count', 0);
            $mediaType = $this->toString($row['media_type']);

            // ACCUMULATE, never assign: see the method docblock. A second row for
            // the same bucket must add to the total, not replace it.
            match ($mediaType) {
                'movie' => $result['movie_bytes'] += $totalBytes,
                'series' => $result['series_bytes'] += $totalBytes,
                'music' => $result['music_bytes'] += $totalBytes,
                'photo' => $result['photo_bytes'] += $totalBytes,
                'book' => $result['book_bytes'] += $totalBytes,
                default => null,
            };

            $result['transcode_cache_bytes'] += $cacheBytes;

            /** @var array{media_type: string, item_count: int, total_bytes: int, transcode_cache_bytes: int, formatted_total: string, formatted_cache: string} $item */
            $item = [
                'media_type' => $mediaType,
                'item_count' => $itemCount,
                'total_bytes' => $totalBytes,
                'transcode_cache_bytes' => $cacheBytes,
                'formatted_total' => $this->formatBytes($totalBytes),
                'formatted_cache' => $this->formatBytes($cacheBytes),
            ];
            $result['items'][] = $item;
        }

        $result['formatted_transcode_cache'] = $this->formatBytes($result['transcode_cache_bytes']);

        return $result;
    }

    /**
     * Get recent activity feed combining playback, library, and auth events.
     *
     * Returns the most recent events from all stats tables, sorted by
     * timestamp in descending order (most recent first).
     *
     * @param int $limit Maximum number of events to return (default: 20)
     *
     * @return array<int, array{
     *     id: string,
     *     event_type: string,
     *     category: string,
     *     user_id: string|null,
     *     username: string|null,
     *     details: array<string, mixed>,
     *     occurred_at: string
     * }> Recent activity events
     */
    public function getRecentActivity(int $limit = 20): array
    {
        $playbackEvents = $this->getRecentPlaybackEvents($limit);
        $libraryEvents = $this->getRecentLibraryEvents($limit);
        $authEvents = $this->getRecentAuthEvents($limit);

        $allEvents = array_merge($playbackEvents, $libraryEvents, $authEvents);

        usort($allEvents, function (array $a, array $b): int {
            return strcmp($b['occurred_at'], $a['occurred_at']);
        });

        return array_slice($allEvents, 0, $limit);
    }

    /**
     * Get recent playback events.
     *
     * @param int $limit Maximum number of events
     *
     * @return array<int, array{
     *     id: string,
     *     event_type: string,
     *     category: string,
     *     user_id: string,
     *     username: string,
     *     details: array<string, mixed>,
     *     occurred_at: string
     * }> Playback events — S220: rows whose user or media item no longer resolves
     * are hidden (never a null username / null media_title), mirroring the S14
     * orphan guard on the Top Users / Top Media cards.
     */
    private function getRecentPlaybackEvents(int $limit): array
    {
        /** @var array<array<string, mixed>> $rows */
        $rows = $this->db->query(
            "SELECT
                spe.id,
                'playback_completed' AS event_type,
                'playback' AS category,
                spe.user_id,
                spe.media_item_id,
                spe.duration_seconds,
                spe.completed,
                spe.started_at,
                spe.ended_at
             FROM stats_playback_events spe
             WHERE spe.ended_at IS NOT NULL
             ORDER BY spe.ended_at DESC
             LIMIT ?",
            [$limit]
        );

        // M10 (srphp major 3): both hydrations are batched (items in one
        // findByIds, users in one WHERE id IN) — the S220 skip law below is
        // unchanged: it keys off the same per-row null/miss the N+1 produced.
        $itemsById = $this->itemsByIds(array_map(
            fn (array $row): string => $this->toString($row['media_item_id']),
            $rows
        ));
        $usernamesById = $this->usernamesByIds(array_map(
            fn (array $row): string => $this->toString($row['user_id']),
            $rows
        ));

        $result = [];
        foreach ($rows as $row) {
            $mediaItem = $itemsById[$this->toString($row['media_item_id'])] ?? null;
            $mediaTitle = is_array($mediaItem) ? $this->toString($mediaItem['name'] ?? null) : null;
            $username = $usernamesById[$this->toString($row['user_id'])] ?? null;

            // S220 — the S14 HIDE decision, finished on this missed surface.
            // A playback event whose media item or user account has since been
            // deleted must not surface as a blank-identity activity row: skip it
            // rather than emit a null username or a null media_title, exactly as
            // getTopUsers()/getTopMedia() skip their orphaned rows (S14).
            if ($username === null || $mediaTitle === null) {
                continue;
            }

            // E-09 cohort 5a: RowMap fold of the isset+is_numeric ternary and the
            // isset-truthiness arm (bool && returns bool exactly as boolFromCast
            // reads null/absent as false). Tests: tests/Unit/Admin/
            // DashboardServiceTest.php legacy-oracle vectors.
            $durationSecs = RowMap::intFromNumeric($row, 'duration_seconds', 0);
            $completed = RowMap::boolFromCast($row, 'completed', false);

            $result[] = [
                'id' => $this->toString($row['id']),
                'event_type' => 'playback_completed',
                'category' => 'playback',
                'user_id' => $this->toString($row['user_id']),
                'username' => $username,
                'details' => [
                    'media_title' => $mediaTitle,
                    'duration_seconds' => $durationSecs,
                    'completed' => $completed,
                ],
                'occurred_at' => $this->toString($row['ended_at'] ?? ($row['started_at'] ?? '')),
            ];
        }

        return $result;
    }

    /**
     * Get recent library change events.
     *
     * @param int $limit Maximum number of events
     *
     * @return array<int, array{
     *     id: string,
     *     event_type: string,
     *     category: string,
     *     user_id: string,
     *     username: string|null,
     *     details: array<string, mixed>,
     *     occurred_at: string
     * }> Library events
     */
    private function getRecentLibraryEvents(int $limit): array
    {
        /** @var array<array<string, mixed>> $rows */
        $rows = $this->db->query(
            "SELECT
                id,
                change_type,
                media_item_id,
                library_id,
                user_id,
                changed_at,
                details_json
             FROM stats_library_changes
             ORDER BY changed_at DESC
             LIMIT ?",
            [$limit]
        );

        // S-platform-12: batch the username resolution — one id-keyed IN query
        // per page replaces the historical per-row WHERE id = ? lookup; a map
        // miss renders null exactly as the per-id contract did (the shape's
        // username is string|null and this feed never skips rows).
        $usernamesById = $this->usernamesByIds(
            array_map(fn (array $row): string => $this->toString($row['user_id']), $rows)
        );

        $result = [];
        foreach ($rows as $row) {
            $details = [];
            if (!empty($row['details_json']) && is_string($row['details_json'])) {
                $decoded = json_decode($row['details_json'], true);
                if (is_array($decoded)) {
                    $details = $decoded;
                }
            }

            $result[] = [
                'id' => $this->toString($row['id']),
                'event_type' => $this->toString($row['change_type']),
                'category' => 'library',
                'user_id' => $this->toString($row['user_id']),
                'username' => $usernamesById[$this->toString($row['user_id'])] ?? null,
                'details' => $details,
                'occurred_at' => $this->toString($row['changed_at']),
            ];
        }

        return $result;
    }

    /**
     * Get recent user authentication events.
     *
     * @param int $limit Maximum number of events
     *
     * @return array<int, array{
     *     id: string,
     *     event_type: string,
     *     category: string,
     *     user_id: string,
     *     username: string|null,
     *     details: array<string, mixed>,
     *     occurred_at: string
     * }> Auth events
     */
    private function getRecentAuthEvents(int $limit): array
    {
        /** @var array<array<string, mixed>> $rows */
        $rows = $this->db->query(
            "SELECT
                id,
                user_id,
                activity_type,
                occurred_at,
                ip_address,
                details_json
             FROM stats_user_activity
             WHERE activity_type IN ('login', 'logout')
             ORDER BY occurred_at DESC
             LIMIT ?",
            [$limit]
        );

        // S-platform-12: batched usernames, same contract as the library feed.
        $usernamesById = $this->usernamesByIds(
            array_map(fn (array $row): string => $this->toString($row['user_id']), $rows)
        );

        $result = [];
        foreach ($rows as $row) {
            $details = [];
            if (!empty($row['details_json']) && is_string($row['details_json'])) {
                $decoded = json_decode($row['details_json'], true);
                if (is_array($decoded)) {
                    $details = $decoded;
                }
            }
            if (!empty($row['ip_address'])) {
                $details['ip_address'] = $this->toString($row['ip_address']);
            }

            $result[] = [
                'id' => $this->toString($row['id']),
                'event_type' => $this->toString($row['activity_type']),
                'category' => 'auth',
                'user_id' => $this->toString($row['user_id']),
                'username' => $usernamesById[$this->toString($row['user_id'])] ?? null,
                'details' => $details,
                'occurred_at' => $this->toString($row['occurred_at']),
            ];
        }

        return $result;
    }

    /**
     * Batch-hydrate media items into an id-keyed map.
     *
     * M10 (srphp major 3): the single-query face of ItemRepository::findByIds().
     * The profile-tag filter is the same per-item predicate findById() applied,
     * so map membership equals the old per-row results exactly. Empty ids are
     * dropped — the DB never had a row for them.
     *
     * @param array<int, string> $ids
     *
     * @return array<string, array<string, mixed>>
     */
    private function itemsByIds(array $ids): array
    {
        $unique = [];
        foreach ($ids as $id) {
            if ($id !== '' && !isset($unique[$id])) {
                $unique[$id] = true;
            }
        }
        if ($unique === []) {
            return [];
        }

        $map = [];
        foreach ($this->items->findByIds(array_keys($unique)) as $item) {
            $id = $item['id'] ?? null;
            if (is_string($id)) {
                $map[$id] = $item;
            }
        }

        return $map;
    }

    /**
     * Batch-resolve usernames in ONE query.
     *
     * M10 (srphp major 3): replaces the historical per-row username loop on
     * the batched dashboard surfaces (S-platform-12 retired the per-id method
     * once the Top-Users and library/auth activity feeds migrated). A
     * deleted/unknown account maps to null — the per-id lookup's own
     * contract — so the S14/S220 orphan-skip law is kept exactly.
     *
     * @param array<int, string> $ids
     *
     * @return array<string, string|null>
     */
    private function usernamesByIds(array $ids): array
    {
        $unique = [];
        foreach ($ids as $id) {
            if ($id !== '' && !isset($unique[$id])) {
                $unique[$id] = true;
            }
        }
        $byId = array_fill_keys(array_keys($unique), null);
        if ($byId === []) {
            return $byId;
        }

        $placeholders = implode(',', array_fill(0, count($byId), '?'));
        /** @var array<array<string, mixed>> $result */
        $result = $this->db->query(
            "SELECT id, username FROM users WHERE id IN ({$placeholders})",
            array_keys($byId)
        );

        foreach ($result as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = $row['id'] ?? null;
            if (is_string($id) && array_key_exists($id, $byId)) {
                $byId[$id] = $this->toString($row['username'] ?? null);
            }
        }

        return $byId;
    }

    /**
     * Batch-resolve user avatar URLs in ONE query.
     *
     * S-platform-12: batched face of the Top-Users leaderboard's avatar
     * lookup, mirroring {@see self::usernamesByIds()} exactly. A
     * deleted/unknown account maps to null (the per-id lookup's contract);
     * an existing user whose avatar_url is NULL renders through toString()
     * as the historical '' value, so the wire shape is byte-identical.
     *
     * @param array<int, string> $ids
     *
     * @return array<string, string|null>
     */
    private function avatarUrlsByIds(array $ids): array
    {
        $unique = [];
        foreach ($ids as $id) {
            if ($id !== '' && !isset($unique[$id])) {
                $unique[$id] = true;
            }
        }
        $byId = array_fill_keys(array_keys($unique), null);
        if ($byId === []) {
            return $byId;
        }

        $placeholders = implode(',', array_fill(0, count($byId), '?'));
        /** @var array<array<string, mixed>> $result */
        $result = $this->db->query(
            "SELECT id, avatar_url FROM users WHERE id IN ({$placeholders})",
            array_keys($byId)
        );

        foreach ($result as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = $row['id'] ?? null;
            if (is_string($id) && array_key_exists($id, $byId)) {
                $byId[$id] = $this->toString($row['avatar_url'] ?? null);
            }
        }

        return $byId;
    }

    /**
     * Get poster URL from media item.
     *
     * @param array<string, mixed>|null $mediaItem Media item array
     * @return string|null Poster URL or null
     */
    private function getPosterUrl(?array $mediaItem): ?string
    {
        if ($mediaItem === null) {
            return null;
        }

        $metadata = $mediaItem['metadata'] ?? null;
        if (!is_array($metadata)) {
            return null;
        }

        return $this->toString($metadata['poster_url'] ?? null);
    }

    /**
     * Convert a mixed value to string.
     *
     * @param mixed $value The value to convert
     * @return string The string value
     */
    private function toString(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value) || is_bool($value)) {
            return (string) $value;
        }
        return '';
    }

    /**
     * Format bytes into human-readable string.
     *
     * @param int $bytes Number of bytes
     * @return string Formatted string (e.g., "1.5 GB")
     */
    private function formatBytes(int $bytes): string
    {
        if ($bytes === 0) {
            return '0 B';
        }

        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $size = (float) $bytes;

        // S146: consume the unit list instead of indexing it. Behaviour is
        // identical to the previous `while ($size >= 1024 && $unitIndex <
        // count($units) - 1)` + `$units[$unitIndex]` (including the 1024 TB
        // saturation at the top of the scale), but the label is now a value that
        // provably exists rather than an offset the analysers have to bound:
        // Psalm widened the index to int<0, max> and reported InvalidArrayOffset,
        // while the `?? 'TB'` fallback that silences Psalm makes PHPStan report
        // nullCoalesce.offset. The two gates contradict each other on the indexed
        // form; neither has anything to say about this one.
        $unit = array_shift($units);
        while ($size >= 1024 && $units !== []) {
            $size /= 1024;
            $unit = array_shift($units);
        }

        return round($size, 2) . ' ' . $unit;
    }
}
