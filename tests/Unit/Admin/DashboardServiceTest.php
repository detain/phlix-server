<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Admin;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Phlix\Admin\DashboardService;
use Phlix\Media\Library\ItemRepository;
use Phlix\Session\PlaybackController;
use Phlix\Session\SessionManager;
use Phlix\Stats\StatsCollector;
use Workerman\MySQL\Connection;

class DashboardServiceTest extends TestCase
{
    /** @return Connection&MockObject */
    private function createMockConnection(): Connection
    {
        return $this->createMock(Connection::class);
    }

    /** @return StatsCollector&MockObject */
    private function createMockStatsCollector(): StatsCollector
    {
        return $this->createMock(StatsCollector::class);
    }

    /** @return SessionManager&MockObject */
    private function createMockSessionManager(): SessionManager
    {
        return $this->createMock(SessionManager::class);
    }

    /** @return PlaybackController&MockObject */
    private function createMockPlaybackController(): PlaybackController
    {
        return $this->createMock(PlaybackController::class);
    }

    /** @return ItemRepository&MockObject */
    private function createMockItemRepository(): ItemRepository
    {
        return $this->createMock(ItemRepository::class);
    }

    public function test_get_now_playing_returns_active_sessions(): void
    {
        // One live playback_state row as PlaybackController projects it
        // (S-server-stream-18 re-home: the dashboard now reads the real
        // progress source, not an in-memory stream map).
        $activeRow = [
            'id' => 'stream-123',
            'session_id' => 'session-789',
            'media_item_id' => 'media-456',
            'user_id' => 'user-abc',
            'position_ticks' => 300000000,
            'duration_ticks' => 600000000,
            'playback_status' => 'playing',
        ];

        $mockConnection = $this->createMockConnection();
        $mockConnection->method('query')->willReturn([
            ['id' => 'user-abc', 'username' => 'testuser', 'avatar_url' => null],
        ]);

        $mockPlayback = $this->createMockPlaybackController();
        $mockPlayback->method('getActivePlaybackStates')->willReturn([$activeRow]);

        $mockItemRepository = $this->createMockItemRepository();
        // M10: getNowPlaying() hydrates through the batched findByIds() map
        // (same law, one query); the session/username lookups batch likewise.
        $mockItemRepository->method('findByIds')->willReturn([[
            'id' => 'media-456',
            'name' => 'Test Movie',
            'type' => 'movie',
            'metadata' => ['poster_url' => '/poster.jpg'],
        ]]);

        $mockSessionManager = $this->createMockSessionManager();
        $mockSessionManager->method('getSessionsByIds')->willReturn([
            'session-789' => [
                'id' => 'session-789',
                'device_name' => 'Chrome',
                'device_type' => 'desktop',
            ],
        ]);

        $mockStatsCollector = $this->createMockStatsCollector();

        $service = new DashboardService(
            $mockStatsCollector,
            $mockSessionManager,
            $mockPlayback,
            $mockItemRepository,
            $mockConnection
        );

        $result = $service->getNowPlaying();

        $this->assertCount(1, $result);
        $this->assertEquals('stream-123', $result[0]['stream_id']);
        $this->assertEquals('user-abc', $result[0]['user_id']);
        $this->assertEquals('testuser', $result[0]['username']);
        $this->assertEquals('Test Movie', $result[0]['media_title']);
        $this->assertEquals(50.0, $result[0]['progress_percent']);
        $this->assertEquals('playing', $result[0]['status']);
        $this->assertEquals('Chrome', $result[0]['device_name']);
    }

    public function test_get_now_playing_batches_instead_of_per_row_queries(): void
    {
        // M10 (srphp major 3) law pin: a now-playing poll of N active streams
        // must resolve items, sessions and usernames in ONE batched call each —
        // never findById/getSession/username-per-row. The estate's batch-query
        // law ("Never loop with individual queries", AGENTS.md) in executable
        // form: this test reddens the moment any surface regresses to N+1.
        $streams = [];
        foreach (['a', 'b', 'c'] as $n) {
            $streams[] = [
                'id' => "stream-{$n}",
                'session_id' => "session-{$n}",
                'media_item_id' => "media-{$n}",
                'user_id' => "user-{$n}",
                'position_ticks' => 100,
                'duration_ticks' => 200,
                'playback_status' => 'playing',
            ];
        }

        $mockPlayback = $this->createMockPlaybackController();
        $mockPlayback->method('getActivePlaybackStates')->willReturn($streams);

        $mockItemRepository = $this->createMockItemRepository();
        $mockItemRepository->expects($this->once())->method('findByIds')->willReturn([]);

        $mockSessionManager = $this->createMockSessionManager();
        $mockSessionManager->expects($this->once())->method('getSessionsByIds')->willReturn([]);

        $mockConnection = $this->createMockConnection();
        $mockConnection->expects($this->once())
            ->method('query')
            ->with(
                $this->stringContains('WHERE id IN'),
                $this->equalTo(['user-a', 'user-b', 'user-c'])
            )
            ->willReturn([]);

        $service = new DashboardService(
            $this->createMockStatsCollector(),
            $mockSessionManager,
            $mockPlayback,
            $mockItemRepository,
            $mockConnection
        );

        $result = $service->getNowPlaying();

        // All three streams still render (map misses = null fields, the old
        // per-row null semantics), with zero per-row queries.
        $this->assertCount(3, $result);
        $this->assertNull($result[0]['media_title']);
        $this->assertNull($result[0]['username']);
    }

    public function test_get_top_users_returns_leaderboard(): void
    {

        $mockConnection = $this->createMockConnection();
        $mockConnection->method('query')
            ->willReturnCallback(function (string $sql, array $params = []): array {
                // S-platform-12: the leaderboard hydrates via batched IN
                // queries (one username, one avatar). The fake answers every
                // requested id it knows, mirroring real users-table rows.
                if (strpos($sql, 'WHERE id IN') === false) {
                    return [];
                }
                $known = [
                    'user-123' => ['id' => 'user-123', 'username' => 'alice', 'avatar_url' => '/avatar1.png'],
                    'user-456' => ['id' => 'user-456', 'username' => 'bob', 'avatar_url' => '/avatar2.png'],
                ];
                $rows = [];
                foreach ($params as $id) {
                    if (is_string($id) && isset($known[$id])) {
                        $rows[] = $known[$id];
                    }
                }
                return $rows;
            });

        $mockStatsCollector = $this->createMockStatsCollector();
        $mockStatsCollector->method('getTopUsers')->willReturn([
            ['user_id' => 'user-123', 'total_watch_time' => 7200, 'play_count' => 5],
            ['user_id' => 'user-456', 'total_watch_time' => 3600, 'play_count' => 3],
        ]);

        $mockSessionManager = $this->createMockSessionManager();
        $mockPlayback = $this->createMockPlaybackController();
        $mockItemRepository = $this->createMockItemRepository();

        $service = new DashboardService(
            $mockStatsCollector,
            $mockSessionManager,
            $mockPlayback,
            $mockItemRepository,
            $mockConnection
        );

        $result = $service->getTopUsers(10, 30);

        $this->assertCount(2, $result);
        $this->assertEquals('user-123', $result[0]['user_id']);
        $this->assertEquals('alice', $result[0]['username']);
        $this->assertEquals(7200, $result[0]['total_watch_time']);
        $this->assertEquals(5, $result[0]['play_count']);
        $this->assertEquals('/avatar1.png', $result[0]['avatar_url']);

        $this->assertEquals('user-456', $result[1]['user_id']);
        $this->assertEquals('bob', $result[1]['username']);
    }

    public function test_get_top_media_returns_popular_items(): void
    {
        $mockConnection = $this->createMockConnection();
        $mockConnection->method('query')->willReturn([]);

        $mockStatsCollector = $this->createMockStatsCollector();
        $mockStatsCollector->method('getTopMedia')->willReturn([
            ['media_item_id' => 'media-123', 'play_count' => 10, 'total_duration' => 18000],
            ['media_item_id' => 'media-456', 'play_count' => 5, 'total_duration' => 9000],
        ]);

        $mockItemRepository = $this->createMockItemRepository();
        // M10: getTopMedia() hydrates one batched findByIds() now; the map the
        // service builds is keyed by the rows' 'id', exactly what the old
        // per-row findById() callbacks resolved.
        $mockItemRepository->method('findByIds')->willReturn([
            [
                'id' => 'media-123',
                'name' => 'Popular Movie',
                'type' => 'movie',
                'metadata' => ['poster_url' => '/poster1.jpg'],
            ],
            [
                'id' => 'media-456',
                'name' => 'Another Movie',
                'type' => 'movie',
                'metadata' => ['poster_url' => '/poster2.jpg'],
            ],
        ]);

        $mockSessionManager = $this->createMockSessionManager();
        $mockPlayback = $this->createMockPlaybackController();

        $service = new DashboardService(
            $mockStatsCollector,
            $mockSessionManager,
            $mockPlayback,
            $mockItemRepository,
            $mockConnection
        );

        $result = $service->getTopMedia(10, 30);

        $this->assertCount(2, $result);
        $this->assertEquals('media-123', $result[0]['media_item_id']);
        $this->assertEquals('Popular Movie', $result[0]['title']);
        $this->assertEquals(10, $result[0]['play_count']);
        $this->assertEquals('/poster1.jpg', $result[0]['poster_url']);

        $this->assertEquals('media-456', $result[1]['media_item_id']);
        $this->assertEquals('Another Movie', $result[1]['title']);
        $this->assertEquals(5, $result[1]['play_count']);
    }

    public function test_get_top_media_excludes_orphaned_deleted_item(): void
    {
        // S14 orphan guard (behavioural proof of the consumer-side skip).
        // A play-count row whose media item has since been deleted must NOT
        // surface as a blank (null-title) dashboard entry: getTopMedia() skips
        // any row the batched ItemRepository::findByIds() hydrate left out
        // (M10 moved the hydrate from per-row findById to one batch; the skip
        // law is the same map-miss test).
        $mockConnection = $this->createMockConnection();
        $mockConnection->method('query')->willReturn([]);

        $mockStatsCollector = $this->createMockStatsCollector();
        // The aggregate still reports the deleted item's historical plays here —
        // this is exactly the TOCTOU window the defense-in-depth guard closes
        // (item removed after StatsCollector's INNER JOIN would have dropped it).
        $mockStatsCollector->method('getTopMedia')->willReturn([
            ['media_item_id' => 'media-live', 'play_count' => 10, 'total_duration' => 18000],
            ['media_item_id' => 'media-gone', 'play_count' => 7, 'total_duration' => 12600],
        ]);

        $mockItemRepository = $this->createMockItemRepository();
        $mockItemRepository->method('findByIds')
            ->willReturnCallback(function (array $ids): array {
                $rows = [];
                if (in_array('media-live', $ids, true)) {
                    $rows[] = [
                        'id' => 'media-live',
                        'name' => 'Surviving Movie',
                        'type' => 'movie',
                        'metadata' => ['poster_url' => '/poster-live.jpg'],
                    ];
                }
                // The deleted item is simply absent from the batch result — the
                // repository has no row for it.
                return $rows;
            });

        $service = new DashboardService(
            $mockStatsCollector,
            $this->createMockSessionManager(),
            $this->createMockPlaybackController(),
            $mockItemRepository,
            $mockConnection
        );

        $result = $service->getTopMedia(10, 30);

        // Only the surviving item is returned; the orphaned row is hidden.
        $this->assertCount(1, $result);
        $this->assertSame('media-live', $result[0]['media_item_id']);
        $this->assertSame('Surviving Movie', $result[0]['title']);

        // The deleted item never leaks through, and no blank-title row exists.
        foreach ($result as $row) {
            $this->assertNotSame('media-gone', $row['media_item_id']);
            $this->assertNotSame('', $row['title'], 'no blank-title row may reach the dashboard');
        }

        // Regression: the surviving neighbour's aggregates are passed through
        // unchanged by the orphan skip — no double-count, no perturbation.
        $this->assertSame(10, $result[0]['play_count']);
        $this->assertSame(18000, $result[0]['total_duration']);
        $this->assertSame('/poster-live.jpg', $result[0]['poster_url']);
    }

    public function test_get_top_users_excludes_deleted_user(): void
    {
        // S14 orphan guard (analogous, user side). A watch-time row whose user
        // account has since been deleted must NOT surface as a blank (no-name)
        // leaderboard entry: getTopUsers() skips any row whose username map
        // entry is null (the batched users SELECT carries no row for a removed
        // account — the same null the per-id lookup used to return).
        $mockConnection = $this->createMockConnection();
        $mockConnection->method('query')
            ->willReturnCallback(function (string $sql, array $params = []): array {
                // S-platform-12: both hydration queries are batched IN
                // queries; the deleted user simply has no row to answer with,
                // so both the username and avatar maps miss its key.
                if (strpos($sql, 'WHERE id IN') === false) {
                    return [];
                }
                $rows = [];
                foreach ($params as $id) {
                    if ($id === 'user-live') {
                        $rows[] = ['id' => 'user-live', 'username' => 'alice', 'avatar_url' => '/avatar1.png'];
                    }
                }
                return $rows;
            });

        $mockStatsCollector = $this->createMockStatsCollector();
        $mockStatsCollector->method('getTopUsers')->willReturn([
            ['user_id' => 'user-live', 'total_watch_time' => 7200, 'play_count' => 5],
            ['user_id' => 'user-gone', 'total_watch_time' => 3600, 'play_count' => 3],
        ]);

        $service = new DashboardService(
            $mockStatsCollector,
            $this->createMockSessionManager(),
            $this->createMockPlaybackController(),
            $this->createMockItemRepository(),
            $mockConnection
        );

        $result = $service->getTopUsers(10, 30);

        // Only the surviving user is returned; the deleted account is hidden.
        $this->assertCount(1, $result);
        $this->assertSame('user-live', $result[0]['user_id']);
        $this->assertSame('alice', $result[0]['username']);

        // The deleted user never leaks through, and no blank-username row exists.
        foreach ($result as $row) {
            $this->assertNotSame('user-gone', $row['user_id']);
            $this->assertNotSame('', $row['username'], 'no blank-username row may reach the dashboard');
        }

        // Regression: the surviving neighbour's aggregates are passed through
        // unchanged by the orphan skip — no double-count, no perturbation.
        $this->assertSame(7200, $result[0]['total_watch_time']);
        $this->assertSame(5, $result[0]['play_count']);
        $this->assertSame('/avatar1.png', $result[0]['avatar_url']);
    }

    /**
     * S-platform-12 law-pin: the N-row leaderboard hydrates names + avatars
     * in O(1) total queries, not O(N). Before this step every row cost its
     * own pair of per-id lookups (`SELECT username … WHERE id = ?` +
     * `SELECT avatar_url … WHERE id = ?`); now the page costs exactly TWO
     * user-table queries (one username IN + one avatar IN). The counting
     * fake also holds the S14 survivor shape — all five users resolve, so
     * the whole page renders with batched fields intact.
     */
    public function test_get_top_users_uses_batched_query_count(): void
    {
        $userQueries = 0;
        $mockConnection = $this->createMockConnection();
        $mockConnection->method('query')
            ->willReturnCallback(function (string $sql, array $params = []) use (&$userQueries): array {
                if (strpos($sql, 'FROM users') === false) {
                    return [];
                }
                $userQueries++;
                // One id-keyed row per requested id — what a real
                // users-table IN lookup returns for existing accounts.
                $rows = [];
                foreach ($params as $id) {
                    if (is_string($id)) {
                        $rows[] = [
                            'id' => $id,
                            'username' => 'name-' . $id,
                            'avatar_url' => '/a-' . $id . '.png',
                        ];
                    }
                }
                return $rows;
            });

        $mockStatsCollector = $this->createMockStatsCollector();
        $mockStatsCollector->method('getTopUsers')->willReturn([
            ['user_id' => 'user-1', 'total_watch_time' => 500, 'play_count' => 5],
            ['user_id' => 'user-2', 'total_watch_time' => 400, 'play_count' => 4],
            ['user_id' => 'user-3', 'total_watch_time' => 300, 'play_count' => 3],
            ['user_id' => 'user-4', 'total_watch_time' => 200, 'play_count' => 2],
            ['user_id' => 'user-5', 'total_watch_time' => 100, 'play_count' => 1],
        ]);

        $service = new DashboardService(
            $mockStatsCollector,
            $this->createMockSessionManager(),
            $this->createMockPlaybackController(),
            $this->createMockItemRepository(),
            $mockConnection
        );

        $result = $service->getTopUsers(10, 30);

        // The full page survives (all resolve) with batch-hydrated fields.
        $this->assertCount(5, $result);
        $this->assertSame('name-user-3', $result[2]['username']);
        $this->assertSame('/a-user-3.png', $result[2]['avatar_url']);

        // O(1): 5 rows cost exactly 2 user queries (was 2N = 10).
        $this->assertSame(2, $userQueries, 'N-row leaderboard must issue a constant 2 user queries');
    }

    public function test_get_storage_summary_aggregates_by_type(): void
    {
        $mockConnection = $this->createMockConnection();
        $mockConnection->method('query')->willReturn([
            [
                'media_type' => 'movie',
                'item_count' => 150,
                'total_bytes' => 50000000000,
                'transcode_cache_bytes' => 2000000000,
            ],
            [
                'media_type' => 'series',
                'item_count' => 300,
                'total_bytes' => 120000000000,
                'transcode_cache_bytes' => 5000000000,
            ],
        ]);

        $mockStatsCollector = $this->createMockStatsCollector();
        $mockSessionManager = $this->createMockSessionManager();
        $mockPlayback = $this->createMockPlaybackController();
        $mockItemRepository = $this->createMockItemRepository();

        $service = new DashboardService(
            $mockStatsCollector,
            $mockSessionManager,
            $mockPlayback,
            $mockItemRepository,
            $mockConnection
        );

        $result = $service->getStorageSummary();

        $this->assertArrayHasKey('movie_bytes', $result);
        $this->assertArrayHasKey('series_bytes', $result);
        $this->assertArrayHasKey('music_bytes', $result);
        $this->assertArrayHasKey('photo_bytes', $result);
        $this->assertArrayHasKey('book_bytes', $result);
        $this->assertArrayHasKey('transcode_cache_bytes', $result);
        $this->assertArrayHasKey('items', $result);
        $this->assertArrayHasKey('formatted_transcode_cache', $result);

        $this->assertEquals(50000000000, $result['movie_bytes']);
        $this->assertEquals(120000000000, $result['series_bytes']);
        $this->assertEquals(7000000000, $result['transcode_cache_bytes']);

        $this->assertCount(2, $result['items']);
        $this->assertEquals('movie', $result['items'][0]['media_type']);
        $this->assertEquals(150, $result['items'][0]['item_count']);
        $this->assertEquals(50000000000, $result['items'][0]['total_bytes']);
        $this->assertEquals(2000000000, $result['items'][0]['transcode_cache_bytes']);
        $this->assertEquals('46.57 GB', $result['items'][0]['formatted_total']);
        $this->assertEquals('1.86 GB', $result['items'][0]['formatted_cache']);

        $this->assertEquals('series', $result['items'][1]['media_type']);
        $this->assertEquals(300, $result['items'][1]['item_count']);
    }

    /**
     * S102 review r2 MED-1 — the PHP half of the aggregation, pinned ON ITS OWN.
     *
     * `getStorageSummary()` aggregates TWICE: `SUM(…) GROUP BY media_type` in SQL
     * and `+=` in the `match` arms. Each half hides the other — the `GROUP BY`
     * collapses the result set so the `+=` never sees a second row, and with `+=`
     * present the `SUM` is invisible — so the entire suite stayed green with EITHER
     * one reverted, and only the simultaneous revert was caught (measured on real
     * MySQL: `+=` → `=` alone, `OK (12 tests, 163 assertions)`).
     *
     * This test needs no database and no `GROUP BY`: it hands the reader TWO rows
     * for the SAME bucket, exactly what a per-library snapshot writer will produce,
     * and asserts the bytes ADD. With `=` instead of `+=` the first row's bytes are
     * overwritten and the assertion reads 2,000 instead of 3,000 — i.e. three 1 TB
     * libraries rendering as one.
     */
    public function test_get_storage_summary_sums_two_rows_for_one_bucket(): void
    {
        $mockConnection = $this->createMockConnection();
        $mockConnection->method('query')->willReturn([
            [
                'media_type' => 'movie',
                'item_count' => 10,
                'total_bytes' => 1000,
                'transcode_cache_bytes' => 100,
            ],
            [
                'media_type' => 'movie',
                'item_count' => 20,
                'total_bytes' => 2000,
                'transcode_cache_bytes' => 200,
            ],
        ]);

        $service = new DashboardService(
            $this->createMockStatsCollector(),
            $this->createMockSessionManager(),
            $this->createMockPlaybackController(),
            $this->createMockItemRepository(),
            $mockConnection
        );

        $result = $service->getStorageSummary();

        $this->assertSame(
            3000,
            $result['movie_bytes'],
            'Two rows for one bucket must ADD (`+=`), never overwrite (`=`): a second row is what a '
            . 'per-library snapshot looks like, and the smallest one used to win.'
        );
        $this->assertSame(300, $result['transcode_cache_bytes']);
        $this->assertCount(2, $result['items'], 'The per-row items[] list is not aggregated in PHP');
    }

    public function test_get_storage_summary_surfaces_the_book_bucket(): void
    {
        $mockConnection = $this->createMockConnection();
        $mockConnection->method('query')->willReturn([
            [
                'media_type' => 'book',
                'item_count' => 42,
                'total_bytes' => 3000000000,
                'transcode_cache_bytes' => 0,
            ],
        ]);

        $service = new DashboardService(
            $this->createMockStatsCollector(),
            $this->createMockSessionManager(),
            $this->createMockPlaybackController(),
            $this->createMockItemRepository(),
            $mockConnection
        );

        $result = $service->getStorageSummary();

        $this->assertEquals(3000000000, $result['book_bytes']);
        $this->assertCount(1, $result['items']);
        $this->assertEquals('book', $result['items'][0]['media_type']);
        $this->assertEquals(42, $result['items'][0]['item_count']);
    }

    public function test_get_recent_activity_returns_feed(): void
    {
        $mockConnection = $this->createMockConnection();

        // Mock for different queries - return playback events first, then empty for others
        $mockConnection->method('query')
            ->willReturnCallback(function (string $sql): array {
                if (strpos($sql, 'stats_playback_events') !== false) {
                    return [
                        [
                            'id' => 'event-1',
                            'user_id' => 'user-123',
                            'media_item_id' => 'media-456',
                            'duration_seconds' => 3600,
                            'completed' => true,
                            'started_at' => '2024-01-15 10:00:00',
                            'ended_at' => '2024-01-15 11:00:00',
                        ],
                    ];
                }
                if (strpos($sql, 'stats_library_changes') !== false) {
                    return [
                        [
                            'id' => 'event-2',
                            'change_type' => 'item_added',
                            'media_item_id' => 'media-789',
                            'library_id' => 'lib-123',
                            'user_id' => 'user-456',
                            'changed_at' => '2024-01-15 09:00:00',
                            'details_json' => '{"path":"/movies/new.mkv"}',
                        ],
                    ];
                }
                if (strpos($sql, 'stats_user_activity') !== false) {
                    return [
                        [
                            'id' => 'event-3',
                            'user_id' => 'user-123',
                            'activity_type' => 'login',
                            'occurred_at' => '2024-01-15 08:00:00',
                            'ip_address' => '192.168.1.1',
                            'details_json' => null,
                        ],
                    ];
                }
                if (strpos($sql, 'FROM users') !== false) {
                    // S220: getRecentPlaybackEvents() now applies the S14 HIDE
                    // decision — a playback row is surfaced only while its user
                    // resolves. M10 (playback) and S-platform-12 (library/auth
                    // feeds) batch every username lookup into one id-keyed
                    // SELECT id, username … WHERE id IN per surface, so the
                    // fake row must carry its id; user-456 (the library event)
                    // is deliberately absent and renders username null, the
                    // map-miss contract. Mirror the resolvable-user mock the
                    // S14 Top-Users orphan test uses, so this feed's survivor
                    // stays listed.
                    return [['id' => 'user-123', 'username' => 'alice']];
                }
                return [];
            });

        $mockItemRepository = $this->createMockItemRepository();
        // M10: playback events hydrate via the batched findByIds() map.
        $mockItemRepository->method('findByIds')->willReturn([[
            'id' => 'media-456',
            'name' => 'Test Movie',
            'metadata' => [],
        ]]);

        $mockStatsCollector = $this->createMockStatsCollector();
        $mockSessionManager = $this->createMockSessionManager();
        $mockPlayback = $this->createMockPlaybackController();

        $service = new DashboardService(
            $mockStatsCollector,
            $mockSessionManager,
            $mockPlayback,
            $mockItemRepository,
            $mockConnection
        );

        $result = $service->getRecentActivity(20);

        $this->assertGreaterThanOrEqual(1, count($result));

        // Find the playback event
        $playbackEvent = null;
        foreach ($result as $event) {
            if ($event['event_type'] === 'playback_completed') {
                $playbackEvent = $event;
                break;
            }
        }

        $this->assertNotNull($playbackEvent);
        $this->assertEquals('event-1', $playbackEvent['id']);
        $this->assertEquals('playback', $playbackEvent['category']);
        $this->assertEquals('user-123', $playbackEvent['user_id']);
        $this->assertArrayHasKey('details', $playbackEvent);
        $this->assertEquals(3600, $playbackEvent['details']['duration_seconds']);
        // S220: a surfaced row carries a resolved identity on both axes.
        $this->assertSame('alice', $playbackEvent['username']);
        $this->assertSame('Test Movie', $playbackEvent['details']['media_title']);
    }

    /**
     * S-platform-12 law-pin: recent-activity username hydration is O(1) per
     * feed. Playback was batched at M10; the library and auth feeds join it
     * here — each page costs exactly ONE `WHERE id IN` username query. The
     * counting fake asserts 3 user queries for a 9-event (3 per feed) page
     * and ZERO queries of the per-row `WHERE id = ?` shape.
     */
    public function test_get_recent_activity_uses_batched_query_count(): void
    {
        $userQueries = 0;
        $perRow = 0;
        $mockConnection = $this->createMockConnection();
        $mockConnection->method('query')
            ->willReturnCallback(function (string $sql, array $params = []) use (&$userQueries, &$perRow): array {
                if (strpos($sql, 'FROM users') !== false) {
                    $userQueries++;
                    if (strpos($sql, 'WHERE id = ?') !== false) {
                        $perRow++;
                    }
                    $rows = [];
                    foreach ($params as $id) {
                        if (is_string($id)) {
                            $rows[] = ['id' => $id, 'username' => 'name-' . $id];
                        }
                    }
                    return $rows;
                }
                if (strpos($sql, 'stats_playback_events') !== false) {
                    return [
                        [
                            'id' => 'p-1', 'user_id' => 'u-1', 'media_item_id' => 'm-1',
                            'duration_seconds' => 10, 'completed' => 1,
                            'started_at' => '2024-01-15 10:00:00', 'ended_at' => '2024-01-15 10:01:00',
                        ],
                        [
                            'id' => 'p-2', 'user_id' => 'u-2', 'media_item_id' => 'm-2',
                            'duration_seconds' => 20, 'completed' => 0,
                            'started_at' => '2024-01-15 09:00:00', 'ended_at' => '2024-01-15 09:02:00',
                        ],
                        [
                            'id' => 'p-3', 'user_id' => 'u-3', 'media_item_id' => 'm-1',
                            'duration_seconds' => 30, 'completed' => 1,
                            'started_at' => '2024-01-15 08:00:00', 'ended_at' => '2024-01-15 08:03:00',
                        ],
                    ];
                }
                if (strpos($sql, 'stats_library_changes') !== false) {
                    return [
                        [
                            'id' => 'l-1', 'change_type' => 'add', 'media_item_id' => 'm-1',
                            'library_id' => 'lib-1', 'user_id' => 'u-1',
                            'changed_at' => '2024-01-15 07:00:00', 'details_json' => null,
                        ],
                        [
                            'id' => 'l-2', 'change_type' => 'remove', 'media_item_id' => 'm-2',
                            'library_id' => 'lib-1', 'user_id' => 'u-2',
                            'changed_at' => '2024-01-15 06:00:00', 'details_json' => null,
                        ],
                        [
                            'id' => 'l-3', 'change_type' => 'add', 'media_item_id' => 'm-3',
                            'library_id' => 'lib-2', 'user_id' => 'u-4',
                            'changed_at' => '2024-01-15 05:00:00', 'details_json' => null,
                        ],
                    ];
                }
                if (strpos($sql, 'stats_user_activity') !== false) {
                    return [
                        [
                            'id' => 'a-1', 'user_id' => 'u-3', 'activity_type' => 'login',
                            'occurred_at' => '2024-01-15 04:00:00', 'ip_address' => null, 'details_json' => null,
                        ],
                        [
                            'id' => 'a-2', 'user_id' => 'u-5', 'activity_type' => 'logout',
                            'occurred_at' => '2024-01-15 03:00:00', 'ip_address' => '10.0.0.5', 'details_json' => null,
                        ],
                        [
                            'id' => 'a-3', 'user_id' => 'u-1', 'activity_type' => 'login',
                            'occurred_at' => '2024-01-15 02:00:00', 'ip_address' => null, 'details_json' => null,
                        ],
                    ];
                }
                return [];
            });

        $mockItemRepository = $this->createMockItemRepository();
        $mockItemRepository->method('findByIds')->willReturn([
            ['id' => 'm-1', 'name' => 'Movie One', 'metadata' => []],
            ['id' => 'm-2', 'name' => 'Movie Two', 'metadata' => []],
            ['id' => 'm-3', 'name' => 'Movie Three', 'metadata' => []],
        ]);

        $service = new DashboardService(
            $this->createMockStatsCollector(),
            $this->createMockSessionManager(),
            $this->createMockPlaybackController(),
            $mockItemRepository,
            $mockConnection
        );

        $result = $service->getRecentActivity(20);

        // Nothing skipped: all 9 events render, usernames resolved from the
        // batched maps on every feed.
        $this->assertCount(9, $result);
        $byId = [];
        foreach ($result as $event) {
            $byId[$event['id']] = $event;
        }
        $this->assertSame('name-u-1', $byId['p-1']['username']);
        $this->assertSame('name-u-4', $byId['l-3']['username']);
        $this->assertSame('name-u-5', $byId['a-2']['username']);

        // O(1): three feeds cost exactly 3 user queries (was 1 + N + M).
        $this->assertSame(3, $userQueries, 'the three activity feeds must issue a constant 3 user queries total');
        $this->assertSame(0, $perRow, 'no username lookup may use the per-row WHERE id = ? shape');
    }

    /**
     * S-platform-12 fix (review r1 issue 1) — the empty-id-list law, two-sided.
     *
     * The empty-page guards in usernamesByIds() and avatarUrlsByIds() are the
     * sole defense that keeps an empty dashboard page from ever building a
     * users query: a zero-id page that skips a guard issues the bare
     * "WHERE id IN ()" shape, which real MySQL rejects as a syntax error —
     * i.e. "admin dashboard 500s on a fresh/empty install". Before this test
     * the guards were unpinned: with BOTH deleted the entire tests/Unit/Admin
     * directory stayed green (verdict executed, 274T/1280A RC=0).
     *
     * The counting fake (a) answers every FROM users query with [], (b) fails
     * the test the moment any received SQL carries the bare "IN ()" shape
     * (the auth feed's IN ('login', 'logout') must never match), and asserts
     * (c) ZERO user-table queries for an empty leaderboard page — getTopUsers
     * calls the username helper and the avatar helper back to back before any
     * loop, so this arm convicts the username strip AND the avatar strip —
     * and for an activity page whose three feed SELECTs all return [].
     */
    public function test_empty_dashboard_pages_never_reach_the_users_table(): void
    {
        $userQueries = 0;
        $mockConnection = $this->createMockConnection();
        $mockConnection->method('query')
            ->willReturnCallback(function (string $sql) use (&$userQueries): array {
                if (strpos($sql, 'FROM users') === false) {
                    return [];
                }
                $userQueries++;
                if (preg_match('/IN\s*\(\s*\)/', $sql) === 1) {
                    $this->fail(
                        'An empty id list reached the database as a bare "IN ()" query: the'
                        . ' empty-page guard in usernamesByIds()/avatarUrlsByIds() must return'
                        . ' before any SQL is built (real MySQL rejects the shape).'
                    );
                }
                return [];
            });

        $mockStatsCollector = $this->createMockStatsCollector();
        $mockStatsCollector->method('getTopUsers')->willReturn([]);

        $service = new DashboardService(
            $mockStatsCollector,
            $this->createMockSessionManager(),
            $this->createMockPlaybackController(),
            $this->createMockItemRepository(),
            $mockConnection
        );

        $this->assertSame([], $service->getTopUsers(10, 30), 'empty stats data renders an empty leaderboard');
        $this->assertSame(
            0,
            $userQueries,
            'an empty leaderboard page must never touch the users table'
            . ' (convicts a stripped usernamesByIds guard and a stripped avatarUrlsByIds guard)'
        );

        // Every feed SELECT answers [] (the fake default): an empty page costs
        // zero user queries because each feed's id list is empty.
        $this->assertSame([], $service->getRecentActivity(20), 'empty feeds render an empty activity page');
        $this->assertSame(
            0,
            $userQueries,
            'an empty activity page must never touch the users table'
        );
    }

    /**
     * S-platform-12 fix (review r1 issue 1) — the empty-string-id arm.
     *
     * Both helpers drop the empty string during de-duplication before their
     * guard, so a page whose only user id is '' still arrives at the guard
     * with an empty map and must never build a WHERE id IN (...) query. The
     * library feed keeps the row (it never skips) and renders username null —
     * the map-miss contract — while the users table stays untouched.
     */
    public function test_empty_string_user_id_renders_null_username_with_zero_id_queries(): void
    {
        $userQueries = 0;
        $mockConnection = $this->createMockConnection();
        $mockConnection->method('query')
            ->willReturnCallback(function (string $sql) use (&$userQueries): array {
                if (strpos($sql, 'FROM users') !== false) {
                    $userQueries++;
                    if (preg_match('/IN\s*\(\s*\)/', $sql) === 1) {
                        $this->fail(
                            'A page whose only user id is the empty string reached the database'
                            . ' as a bare "IN ()" query.'
                        );
                    }
                    return [];
                }
                if (strpos($sql, 'stats_library_changes') !== false) {
                    return [[
                        'id' => 'event-blank-user',
                        'change_type' => 'item_added',
                        'media_item_id' => 'media-1',
                        'library_id' => 'lib-1',
                        'user_id' => '',
                        'changed_at' => '2024-01-15 07:00:00',
                        'details_json' => null,
                    ]];
                }
                return [];
            });

        $service = new DashboardService(
            $this->createMockStatsCollector(),
            $this->createMockSessionManager(),
            $this->createMockPlaybackController(),
            $this->createMockItemRepository(),
            $mockConnection
        );

        $events = $service->getRecentActivity(20);

        $this->assertCount(
            1,
            $events,
            'the library feed never skips rows: a blank user id renders, it does not vanish'
        );
        $this->assertSame('', $events[0]['user_id']);
        $this->assertNull($events[0]['username'], 'a blank user id resolves to the null per-id contract');
        $this->assertSame(
            0,
            $userQueries,
            'a page whose only id is the empty string must never query the users table'
        );
    }

    /**
     * E-09 cohort 5a legacy oracle: the three DashboardService row-decode legs
     * (getTopMedia int legs, getStorageSummary isset+is_numeric legs,
     * getRecentPlaybackEvents duration/completed legs) transcribed verbatim
     * from the 6cd39c5d state of src/Admin/DashboardService.php and compared
     * across the type domain their feeds can deliver.
     *
     * @param array<string, mixed> $row
     * @return array{play_count: int, total_duration: int}
     */
    private function legacyTopMediaShaping(array $row): array
    {
        return [
            'play_count' => is_int($row['play_count']) ? $row['play_count'] : 0,
            'total_duration' => is_int($row['total_duration']) ? $row['total_duration'] : 0,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{item_count: int, total_bytes: int, transcode_cache_bytes: int}
     */
    private function legacyStorageShaping(array $row): array
    {
        return [
            'item_count' => isset($row['item_count']) && is_numeric($row['item_count']) ? (int)$row['item_count'] : 0,
            'total_bytes' => isset($row['total_bytes'])
                && is_numeric($row['total_bytes']) ? (int)$row['total_bytes'] : 0,
            'transcode_cache_bytes' => isset($row['transcode_cache_bytes'])
                && is_numeric($row['transcode_cache_bytes']) ? (int)$row['transcode_cache_bytes'] : 0,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{duration_seconds: int, completed: bool}
     */
    private function legacyPlaybackEventShaping(array $row): array
    {
        return [
            'duration_seconds' => isset($row['duration_seconds']) && is_numeric($row['duration_seconds'])
                ? (int)$row['duration_seconds'] : 0,
            'completed' => isset($row['completed']) && $row['completed'],
        ];
    }

    public function test_top_media_int_legs_are_byte_identical_to_legacy_across_vectors(): void
    {
        $vectors = [
            'typed' => ['media_item_id' => 'm-1', 'play_count' => 10, 'total_duration' => 18000],
            'nulls' => ['media_item_id' => 'm-1', 'play_count' => null, 'total_duration' => null],
            'false-and-zero' => ['media_item_id' => 'm-1', 'play_count' => false, 'total_duration' => 0],
            'numeric-strings-are-not-ints' => [
                'media_item_id' => 'm-1',
                'play_count' => '10',
                'total_duration' => '18000',
            ],
            'floats-are-not-ints' => ['media_item_id' => 'm-1', 'play_count' => 10.0, 'total_duration' => 18000.0],
            'array-values' => ['media_item_id' => 'm-1', 'play_count' => ['x'], 'total_duration' => ['y']],
        ];

        foreach ($vectors as $label => $row) {
            $mockConnection = $this->createMockConnection();
            $mockConnection->method('query')->willReturn([]);

            $mockStatsCollector = $this->createMockStatsCollector();
            $mockStatsCollector->method('getTopMedia')->willReturn([$row]);

            $mockItemRepository = $this->createMockItemRepository();
            $mockItemRepository->method('findByIds')->willReturn([[
                'id' => 'm-1',
                'name' => 'Popular Movie',
                'type' => 'movie',
                'metadata' => ['poster_url' => '/poster1.jpg'],
            ]]);

            $service = new DashboardService(
                $mockStatsCollector,
                $this->createMockSessionManager(),
                $this->createMockPlaybackController(),
                $mockItemRepository,
                $mockConnection
            );

            $result = $service->getTopMedia(10, 30);
            $this->assertCount(1, $result, $label);
            $this->assertSame($this->legacyTopMediaShaping($row), [
                'play_count' => $result[0]['play_count'],
                'total_duration' => $result[0]['total_duration'],
            ], $label);
        }
    }

    public function test_storage_summary_numeric_legs_are_byte_identical_to_legacy_across_vectors(): void
    {
        $full = [
            'media_type' => 'movie',
            'item_count' => 12,
            'total_bytes' => 12345,
            'transcode_cache_bytes' => 678,
        ];

        $strings = [
            'media_type' => 'movie',
            'item_count' => '12',
            'total_bytes' => '12345',
            'transcode_cache_bytes' => '-678',
        ];
        $floats = [
            'media_type' => 'movie',
            'item_count' => 1.9,
            'total_bytes' => 12.9,
            'transcode_cache_bytes' => true,
        ];
        $nulls = [
            'media_type' => 'movie',
            'item_count' => null,
            'total_bytes' => null,
            'transcode_cache_bytes' => null,
        ];
        $empties = ['media_type' => 'movie', 'item_count' => '', 'total_bytes' => '', 'transcode_cache_bytes' => 'abc'];
        $missing = ['media_type' => 'movie'];
        $partial = ['media_type' => 'movie', 'total_bytes' => 42];

        $vectors = [
            'typed' => $full,
            'numeric-strings' => $strings,
            'floats-and-bools' => $floats,
            'nulls' => $nulls,
            'non-numeric' => $empties,
            'all-keys-missing' => $missing,
            'partial-keys' => $partial,
        ];

        foreach ($vectors as $label => $row) {
            $mockConnection = $this->createMockConnection();
            $mockConnection->method('query')->willReturn([$row]);

            $service = new DashboardService(
                $this->createMockStatsCollector(),
                $this->createMockSessionManager(),
                $this->createMockPlaybackController(),
                $this->createMockItemRepository(),
                $mockConnection
            );

            $result = $service->getStorageSummary();
            $this->assertCount(1, $result['items'], $label);
            $expected = $this->legacyStorageShaping($row);
            $this->assertSame($expected['item_count'], $result['items'][0]['item_count'], $label);
            $this->assertSame($expected['total_bytes'], $result['items'][0]['total_bytes'], $label);
            $this->assertSame($expected['transcode_cache_bytes'], $result['items'][0]['transcode_cache_bytes'], $label);
            $this->assertSame($expected['total_bytes'], $result['movie_bytes'], $label);
        }
    }

    public function test_recent_activity_playback_legs_are_byte_identical_to_legacy_across_vectors(): void
    {
        $base = [
            'id' => 'event-1',
            'user_id' => 'user-123',
            'media_item_id' => 'media-456',
            'duration_seconds' => 3600,
            'completed' => true,
            'started_at' => '2024-01-15 10:00:00',
            'ended_at' => '2024-01-15 11:00:00',
        ];

        $vectors = [
            'typed' => $base,
            'numeric-strings' => array_merge($base, ['duration_seconds' => '3600', 'completed' => '1']),
            'decimal-string-truncates' => array_merge($base, ['duration_seconds' => '3600.9']),
            'float-value' => array_merge($base, ['duration_seconds' => 3600.9]),
            'zero-and-false' => array_merge($base, ['duration_seconds' => 0, 'completed' => false]),
            'empty-string-completed' => array_merge($base, ['completed' => '']),
            'int-completed-255' => array_merge($base, ['completed' => 255]),
            'array-values' => array_merge($base, ['duration_seconds' => ['x'], 'completed' => [1]]),
            'null-values' => array_merge($base, ['duration_seconds' => null, 'completed' => null]),
            'missing-keys' => [
                'id' => 'event-1',
                'user_id' => 'user-123',
                'media_item_id' => 'media-456',
                'started_at' => '2024-01-15 10:00:00',
                'ended_at' => '2024-01-15 11:00:00',
            ],
        ];

        foreach ($vectors as $label => $row) {
            $mockConnection = $this->createMockConnection();
            $mockConnection->method('query')->willReturnCallback(
                function (string $sql) use ($row): array {
                    if (strpos($sql, 'stats_playback_events') !== false) {
                        return [$row];
                    }
                    if (strpos($sql, 'FROM users') !== false) {
                        return [['id' => 'user-123', 'username' => 'alice']];
                    }
                    return [];
                }
            );

            $mockItemRepository = $this->createMockItemRepository();
            $mockItemRepository->method('findByIds')->willReturn([[
                'id' => 'media-456',
                'name' => 'Test Movie',
                'metadata' => [],
            ]]);

            $service = new DashboardService(
                $this->createMockStatsCollector(),
                $this->createMockSessionManager(),
                $this->createMockPlaybackController(),
                $mockItemRepository,
                $mockConnection
            );

            $events = $service->getRecentActivity(20);
            $playback = null;
            foreach ($events as $event) {
                if ($event['event_type'] === 'playback_completed') {
                    $playback = $event;
                }
            }
            $this->assertNotNull($playback, $label);
            $expected = $this->legacyPlaybackEventShaping($row);
            $this->assertSame($expected['duration_seconds'], $playback['details']['duration_seconds'], $label);
            $this->assertSame($expected['completed'], $playback['details']['completed'], $label);
        }
    }

    /**
     * S-metadata-12 forwarding pins. This service's documented days=>null arm
     * means all-time, so it must reach the collector as the explicit opt-in
     * (limit, null, true); a finite days window still forwards as
     * (limit, DateTime, false) and NEVER as the opt-in — the wire behavior of
     * every DashboardService caller is byte-identical to pre-fix.
     */
    public function test_top_user_days_null_forwards_the_all_time_opt_in(): void
    {
        $mockConnection = $this->createMockConnection();
        $mockConnection->method('query')->willReturnCallback(
            static fn(string $sql, array $params = []): array => []
        );

        $collector = $this->createMockStatsCollector();
        $collector->expects($this->once())
            ->method('getTopUsers')
            ->with(10, null, true)
            ->willReturn([]);

        $service = new DashboardService(
            $collector,
            $this->createMockSessionManager(),
            $this->createMockPlaybackController(),
            $this->createMockItemRepository(),
            $mockConnection
        );

        $this->assertSame([], $service->getTopUsers(10, null));
    }

    public function test_top_media_days_null_forwards_the_all_time_opt_in(): void
    {
        $mockConnection = $this->createMockConnection();
        $mockConnection->method('query')->willReturnCallback(
            static fn(string $sql, array $params = []): array => []
        );

        $collector = $this->createMockStatsCollector();
        $collector->expects($this->once())
            ->method('getTopMedia')
            ->with(10, null, true)
            ->willReturn([]);

        $service = new DashboardService(
            $collector,
            $this->createMockSessionManager(),
            $this->createMockPlaybackController(),
            $this->createMockItemRepository(),
            $mockConnection
        );

        $this->assertSame([], $service->getTopMedia(10, null));
    }

    public function test_top_user_finite_days_forwards_a_window_and_never_the_opt_in(): void
    {
        $mockConnection = $this->createMockConnection();
        $mockConnection->method('query')->willReturnCallback(
            static fn(string $sql, array $params = []): array => []
        );

        $collector = $this->createMockStatsCollector();
        $collector->expects($this->once())
            ->method('getTopUsers')
            ->with(
                10,
                $this->callback(
                    static fn (mixed $d): bool => $d instanceof \DateTime
                        && $d->format('Y-m-d') === (new \DateTime('-30 days'))->format('Y-m-d')
                ),
                false
            )
            ->willReturn([]);

        $service = new DashboardService(
            $collector,
            $this->createMockSessionManager(),
            $this->createMockPlaybackController(),
            $this->createMockItemRepository(),
            $mockConnection
        );

        $this->assertSame([], $service->getTopUsers(10, 30));
    }
}
