<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Session;

use Phlix\Session\PlaybackController;
use Phlix\Session\SessionManager;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Workerman\MySQL\Connection;

final class PlaybackControllerTest extends TestCase
{
    /** @var array{query: string, params: array<int|string, mixed>}|null */
    private ?array $captured = null;

    public function testContinueWatchingDeduplicatesByMediaItemBeforeLimiting(): void
    {
        // Two rows for the same media item (two sessions/devices) plus a distinct
        // one — the raw table would return all three.
        $rows = [
            [
                'id' => 'p1',
                'media_item_id' => 'm1',
                'name' => 'MASH S09E02',
                'type' => 'series',
                'position_ticks' => 1234567890,
                'duration_ticks' => 3612345678,
                'metadata_json' => '{"poster_url":"/a.jpg"}',
            ],
            [
                'id' => 'p2',
                'media_item_id' => 'm2',
                'name' => 'Other',
                'type' => 'movie',
                'position_ticks' => 1234567890,
                'duration_ticks' => 3612345678,
                'metadata_json' => '{}',
            ],
        ];
        $sessionManager = $this->createMock(SessionManager::class);
        $controller = new PlaybackController($this->captureConnection($rows), $sessionManager);

        $result = $controller->getContinueWatching('user-1', 10);

        self::assertNotNull($this->captured);
        $query = $this->captured['query'];

        // The dedup happens in SQL: one row per media item, newest first, BEFORE
        // the limit applies.
        self::assertMatchesRegularExpression('/ROW_NUMBER\(\)\s*OVER/i', $query);
        self::assertMatchesRegularExpression('/PARTITION BY\s+ps\.media_item_id/i', $query);
        self::assertStringContainsString('WHERE ranked.rn = 1', $query);

        // The limit is applied to the de-duplicated set, not the raw rows.
        self::assertStringContainsString('LIMIT ?', $query);
        self::assertSame(['user-1', 10], $this->captured['params']);

        // metadata_json is decoded onto a `metadata` key for the client.
        $metadata = $result[0]['metadata'];
        self::assertIsArray($metadata);
        self::assertSame('/a.jpg', $metadata['poster_url'] ?? null);
    }

    public function testContinueWatchingPassesThroughTheConfiguredLimit(): void
    {
        $controller = new PlaybackController($this->captureConnection([]), $this->createMock(SessionManager::class));

        $controller->getContinueWatching('user-9', 3);

        self::assertNotNull($this->captured);
        self::assertSame(['user-9', 3], $this->captured['params']);
    }

    public function testContinueWatchingReturnsMediaItemIdNotPlaybackStateId(): void
    {
        // The top-level `id` field must be the media item UUID (mi.id),
        // NOT the playback_state.id — the SQL now selects mi.id AS id.
        $rows = [
            [
                'id' => 'media-item-uuid',
                'media_item_id' => 'media-item-uuid',
                'session_id' => 'session-1',
                'position_ticks' => 1000,
                'duration_ticks' => 10000,
                'playback_status' => 'playing',
                'updated_at' => date('Y-m-d H:i:s'),
                'name' => 'S01E01',
                'type' => 'episode',
                'metadata_json' => '{"poster_url":"/episode.jpg"}',
                'parent_metadata_json' => '{"poster_url":"/season.jpg"}',
                'series_metadata_json' => '{"poster_url":"/series.jpg"}',
            ],
        ];
        $sessionManager = $this->createMock(SessionManager::class);
        $controller = new PlaybackController($this->captureConnection($rows), $sessionManager);

        $result = $controller->getContinueWatching('user-1', 10);

        self::assertCount(1, $result);
        // id must be the media item UUID, not the playback_state row id
        self::assertSame('media-item-uuid', $result[0]['id']);
        self::assertSame('media-item-uuid', $result[0]['media_item_id']);
    }

    public function testContinueWatchingEpisodeUsesSeriesPosterWhenStoredPosterIsStill(): void
    {
        // Episode with a still as poster → override with series poster.
        // The stored poster_url matches still_url, indicating it's a TMDB still.
        // Also carries a `runtime` (minutes) in metadata_json so the TOP-LEVEL
        // `runtime` field the SPA MediaCard reads (progress = runtime * 60) is
        // actually exercised.
        $rows = [
            [
                'id' => 'ep-media-uuid',
                'media_item_id' => 'ep-media-uuid',
                'session_id' => 'session-1',
                'position_ticks' => 1000,
                'duration_ticks' => 10000,
                'playback_status' => 'playing',
                'updated_at' => date('Y-m-d H:i:s'),
                'name' => 'S01E01',
                'type' => 'episode',
                'metadata_json' => '{"poster_url":"/stills/ep01.jpg","still_url":"/stills/ep01.jpg","runtime":45}',
                'parent_metadata_json' => '{"poster_url":"/season/poster.jpg"}',
                'series_metadata_json' => '{"poster_url":"/series/poster.jpg"}',
            ],
        ];
        $sessionManager = $this->createMock(SessionManager::class);
        $controller = new PlaybackController($this->captureConnection($rows), $sessionManager);

        $result = $controller->getContinueWatching('user-1', 10);

        self::assertCount(1, $result);
        // Series poster must be used, not the still (console/gate metadata path).
        self::assertSame('/series/poster.jpg', $result[0]['metadata']['poster_url']);

        // THE ACTUAL /app bug: the SPA MediaCard reads the TOP-LEVEL `poster_url`
        // (produced by MediaItemShaper::shape from the resolved metadata), NOT the
        // nested metadata one. It must be the resolved SERIES poster, not the still.
        self::assertSame('/series/poster.jpg', $result[0]['poster_url'] ?? null);

        // The SPA derives the progress bar from the TOP-LEVEL `runtime` (minutes);
        // it must be > 0 when the media_items row's metadata_json carries a runtime.
        $runtime = $result[0]['runtime'] ?? null;
        self::assertIsInt($runtime);
        self::assertGreaterThan(0, $runtime);
        self::assertSame(45, $runtime);

        // Top-level id must be the media item id (not the playback_state id).
        self::assertSame('ep-media-uuid', $result[0]['id']);
    }

    public function testContinueWatchingEpisodeUsesSeasonPosterWhenSeriesPosterUnavailable(): void
    {
        // Episode with still as poster, but series poster is null → use season poster.
        $rows = [
            [
                'id' => 'ep-media-uuid',
                'media_item_id' => 'ep-media-uuid',
                'session_id' => 'session-1',
                'position_ticks' => 1000,
                'duration_ticks' => 10000,
                'playback_status' => 'playing',
                'updated_at' => date('Y-m-d H:i:s'),
                'name' => 'S01E01',
                'type' => 'episode',
                'metadata_json' => '{"poster_url":"/stills/ep01.jpg","still_url":"/stills/ep01.jpg"}',
                'parent_metadata_json' => '{"poster_url":"/season/poster.jpg"}',
                'series_metadata_json' => '{}',
            ],
        ];
        $sessionManager = $this->createMock(SessionManager::class);
        $controller = new PlaybackController($this->captureConnection($rows), $sessionManager);

        $result = $controller->getContinueWatching('user-1', 10);

        self::assertCount(1, $result);
        // Season poster must be used as fallback when series poster is unavailable
        self::assertSame('/season/poster.jpg', $result[0]['metadata']['poster_url']);
    }

    public function testContinueWatchingMovieKeepsOwnPoster(): void
    {
        // Movies (and series) retain their own poster_url — no override.
        // The movie has a non-still poster, so it should be preserved.
        $rows = [
            [
                'id' => 'movie-uuid',
                'media_item_id' => 'movie-uuid',
                'session_id' => 'session-1',
                'position_ticks' => 1000,
                'duration_ticks' => 10000,
                'playback_status' => 'playing',
                'updated_at' => date('Y-m-d H:i:s'),
                'name' => 'Big Movie',
                'type' => 'movie',
                // Movie's own poster is set; not a still_url
                'metadata_json' => '{"poster_url":"/movies/big.jpg","title":"Big Movie"}',
                'parent_metadata_json' => null,
                'series_metadata_json' => null,
            ],
        ];
        $sessionManager = $this->createMock(SessionManager::class);
        $controller = new PlaybackController($this->captureConnection($rows), $sessionManager);

        $result = $controller->getContinueWatching('user-1', 10);

        self::assertCount(1, $result);
        // Movie keeps its own poster — series/season posters are not applied to movies
        self::assertSame('/movies/big.jpg', $result[0]['metadata']['poster_url']);
    }

    public function testContinueWatchingRetainsPositionDurationMediaItemIdAndMetadata(): void
    {
        // Verify all required fields are present and correct.
        $rows = [
            [
                'id' => 'media-uuid-123',
                'media_item_id' => 'media-uuid-123',
                'session_id' => 'session-abc',
                'position_ticks' => 3600000,   // 1 hour in ticks
                'duration_ticks' => 7200000,   // 2 hours in ticks
                'playback_status' => 'paused',
                'updated_at' => date('Y-m-d H:i:s'),
                'name' => 'Test Movie',
                'type' => 'movie',
                'metadata_json' => '{"poster_url":"/movie.jpg","title":"Test Movie","year":2024}',
                'parent_metadata_json' => null,
                'series_metadata_json' => null,
            ],
        ];
        $sessionManager = $this->createMock(SessionManager::class);
        $controller = new PlaybackController($this->captureConnection($rows), $sessionManager);

        $result = $controller->getContinueWatching('user-1', 10);

        self::assertCount(1, $result);
        self::assertSame(3600000, $result[0]['position_ticks']);
        self::assertSame(7200000, $result[0]['duration_ticks']);
        self::assertSame('media-uuid-123', $result[0]['media_item_id']);
        self::assertIsArray($result[0]['metadata']);
        self::assertSame('/movie.jpg', $result[0]['metadata']['poster_url']);
        self::assertSame('Test Movie', $result[0]['metadata']['title']);
        self::assertSame(2024, $result[0]['metadata']['year']);
    }

    public function testContinueWatchingEpisodeAlwaysPrefersSeriesPosterOverOwnPoster(): void
    {
        // WS-A hardening: the CW rail is a series-of-cards view — for an episode
        // it must show the SERIES art, not a per-episode image. Even when the
        // episode row carries its own distinct poster_url + cover_image_large,
        // the resolved series poster wins whenever one exists. (Previously an
        // episode with a "real own poster" kept it; that let non-TMDB stills —
        // which look like real posters because they have no still_url marker —
        // slip through and render a frame grab in the rail.)
        $rows = [
            [
                'id' => 'ep-media-uuid',
                'media_item_id' => 'ep-media-uuid',
                'session_id' => 'session-1',
                'position_ticks' => 1000,
                'duration_ticks' => 10000,
                'playback_status' => 'playing',
                'updated_at' => date('Y-m-d H:i:s'),
                'name' => 'S01E01',
                'type' => 'episode',
                // Episode carries its own poster + cover image, but in the CW rail
                // the series poster still takes precedence.
                'metadata_json' => '{"poster_url":"/episodes/realposter.jpg","still_url":"/stills/ep01.jpg","cover_image_large":"/episodes/cover.jpg"}',
                'parent_metadata_json' => '{"poster_url":"/season/poster.jpg"}',
                'series_metadata_json' => '{"poster_url":"/series/poster.jpg"}',
            ],
        ];
        $sessionManager = $this->createMock(SessionManager::class);
        $controller = new PlaybackController($this->captureConnection($rows), $sessionManager);

        $result = $controller->getContinueWatching('user-1', 10);

        self::assertCount(1, $result);
        // Series poster wins — both in the metadata block and at the top level.
        self::assertSame('/series/poster.jpg', $result[0]['metadata']['poster_url']);
        self::assertSame('/series/poster.jpg', $result[0]['poster_url'] ?? null);
    }

    public function testContinueWatchingEpisodeKeepsOwnPosterWhenNoSeriesOrSeasonPoster(): void
    {
        // When NEITHER a series nor a season poster is available, the episode's
        // own poster is the only image we have — it must be retained (not blanked).
        $rows = [
            [
                'id' => 'ep-media-uuid',
                'media_item_id' => 'ep-media-uuid',
                'session_id' => 'session-1',
                'position_ticks' => 1000,
                'duration_ticks' => 10000,
                'playback_status' => 'playing',
                'updated_at' => date('Y-m-d H:i:s'),
                'name' => 'S01E01',
                'type' => 'episode',
                'metadata_json' => '{"poster_url":"/episodes/own.jpg"}',
                'parent_metadata_json' => '{}',
                'series_metadata_json' => '{}',
            ],
        ];
        $sessionManager = $this->createMock(SessionManager::class);
        $controller = new PlaybackController($this->captureConnection($rows), $sessionManager);

        $result = $controller->getContinueWatching('user-1', 10);

        self::assertCount(1, $result);
        self::assertSame('/episodes/own.jpg', $result[0]['metadata']['poster_url']);
        self::assertSame('/episodes/own.jpg', $result[0]['poster_url'] ?? null);
    }

    public function testContinueWatchingRemintsNestedMetadataPosterUrlForEpisode(): void
    {
        // The console TUI reads the NESTED metadata.poster_url and fetches artwork
        // WITHOUT a session (authorising by signature). The stored series poster is
        // an INTERNAL artwork URL signed at scan time with a now-STALE exp/sig; the
        // shaper re-mints the TOP-LEVEL poster_url, and getContinueWatching() must
        // copy that fresh value back into metadata so the nested field is also
        // re-minted (otherwise the console 401s on the expired signature → blank).
        $stalePoster = '/api/v1/artwork/series-1?size=w500&exp=100&sig=deadbeefdeadbeef';
        $rows = [
            [
                'id' => 'ep-media-uuid',
                'media_item_id' => 'ep-media-uuid',
                'session_id' => 'session-1',
                'position_ticks' => 1000,
                'duration_ticks' => 10000,
                'playback_status' => 'playing',
                'updated_at' => date('Y-m-d H:i:s'),
                'name' => 'S01E01',
                'type' => 'episode',
                'metadata_json' => '{"poster_url":"/stills/ep01.jpg","still_url":"/stills/ep01.jpg"}',
                'parent_metadata_json' => '{}',
                'series_metadata_json' => '{"poster_url":"' . $stalePoster . '"}',
            ],
        ];
        $sessionManager = $this->createMock(SessionManager::class);
        $controller = new PlaybackController($this->captureConnection($rows), $sessionManager);

        $result = $controller->getContinueWatching('user-1', 10);

        self::assertCount(1, $result);

        // The top-level poster_url is the re-minted internal artwork URL.
        $topLevel = $result[0]['poster_url'] ?? null;
        self::assertIsString($topLevel);
        self::assertStringStartsWith('/api/v1/artwork/series-1?size=w500', $topLevel);
        // The stale signature must have been stripped/re-minted (not passed through).
        self::assertStringNotContainsString('sig=deadbeefdeadbeef', $topLevel);

        // THE FIX: the NESTED metadata.poster_url must equal the re-minted top-level
        // value — NOT the stale scan-time-signed input the console would 401 on.
        $nested = $result[0]['metadata']['poster_url'] ?? null;
        self::assertSame($topLevel, $nested);
        self::assertNotSame($stalePoster, $nested);
    }

    /**
     * [review xrepo__server-ui] The SPA's 'Add to playlist → Create new' flow
     * POSTs the card row's library_id and CollectionController::create() 400s
     * ("Library ID is required") on a non-string — so every rail card that
     * carries library_id: null cannot start a playlist. c42e166a cured the
     * GRID rows (shape()'s whitelist gained the key; grid queries are
     * SELECT *); the continue-watching rail is a narrow projection and dropped
     * the column TWICE over — absent from the SQL AND from the $item array
     * fed to shape(). This test pins both legs from the wire inward.
     */
    public function testContinueWatchingRailCarriesRealLibraryIdForPlaylistCreate(): void
    {
        $rows = [
            [
                'media_item_id' => 'm-cw-1',
                'name' => 'Interstellar',
                'type' => 'movie',
                'path' => '/movies/interstellar.mkv',
                'parent_id' => null,
                'created_at' => '2026-01-01 00:00:00',
                'updated_at' => '2026-01-02 00:00:00',
                'metadata_json' => '{}',
                'position_ticks' => 1000,
                'duration_ticks' => 10000,
                'library_id' => 'lib-42',
            ],
        ];
        $controller = new PlaybackController(
            $this->captureConnection($rows),
            $this->createMock(SessionManager::class)
        );

        $result = $controller->getContinueWatching('user-1', 10);

        self::assertNotNull($this->captured);
        self::assertStringContainsString(
            'mi.library_id',
            $this->captured['query'],
            'the rail SQL must project the owning-library column — shape() can only carry what the row holds'
        );
        self::assertSame(
            'lib-42',
            $result[0]['library_id'] ?? null,
            'the shaped rail row must carry the string library_id the SPA POSTs to /api/v1/playlists'
        );
    }

    /**
     * A Connection stub that records the query + params and returns $rows.
     *
     * @param list<array<string, mixed>> $rows
     */
    private function captureConnection(array $rows): Connection
    {
        $test = $this;

        return new class ($test, $rows) extends Connection {
            /** @param list<array<string, mixed>> $rows */
            public function __construct(
                private readonly PlaybackControllerTest $test,
                private readonly array $rows,
            ) {
                // Skip parent constructor — no real DB connection in unit tests.
            }

            /**
             * @param string                       $query
             * @param array<int|string, mixed>|null $params
             * @param int                          $fetchmode
             * @return list<array<string, mixed>>
             */
            #[\Override]
            public function query($query = '', $params = null, $fetchmode = \PDO::FETCH_ASSOC)
            {
                $this->test->record((string) $query, is_array($params) ? $params : []);

                return $this->rows;
            }
        };
    }

    /** @param array<int|string, mixed> $params */
    public function record(string $query, array $params): void
    {
        $this->captured = ['query' => $query, 'params' => $params];
    }
    public function testControllerRowDecodeLegsAreByteIdenticalToLegacyAcrossVectors(): void
    {
        // E-09 cohort 5a (PlaybackController): the pre-fold strict-guard
        // ternaries of finalizeWatchedForUser() (session_id leg) and
        // getContinueWatching() (position/duration ticks + media_item_id legs)
        // transcribed verbatim from the parent tree.
        $sessionVectors = ['sess-1', '', 5, null, '5.0', 7];
        foreach ($sessionVectors as $sessionId) {
            $row = ['session_id' => $sessionId, 'position_ticks' => 123];
            $dispatches = 0;
            $dispatcher = $this->createMock(EventDispatcherInterface::class);
            $dispatcher->method('dispatch')->willReturnCallback(
                static function (mixed $event) use (&$dispatches): mixed {
                    $dispatches++;
                    return $event;
                }
            );
            $controller = new PlaybackController(
                $this->captureConnection([$row]),
                $this->createMock(SessionManager::class),
                null,
                $dispatcher
            );
            $legacyVisible = is_string($row['session_id'] ?? null) && $row['session_id'] !== '';
            $controller->finalizeWatchedForUser('user-1', 'media-1');
            $this->assertSame($legacyVisible ? 1 : 0, $dispatches);
        }
        // Missing-key arm: ??-guarded on both sides, safe vector.
        $missingRow = ['position_ticks' => 123];
        $dispatches = 0;
        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnCallback(
            static function (mixed $event) use (&$dispatches): mixed {
                $dispatches++;
                return $event;
            }
        );
        (new PlaybackController(
            $this->captureConnection([$missingRow]),
            $this->createMock(SessionManager::class),
            null,
            $dispatcher
        ))->finalizeWatchedForUser('user-1', 'media-1');
        $this->assertSame(0, $dispatches);

        $tickVectors = [
            ['position_ticks' => 900, 'duration_ticks' => 4500],
            ['position_ticks' => '900', 'duration_ticks' => '4500'],
            ['position_ticks' => 900.9, 'duration_ticks' => 4500.4],
            ['position_ticks' => true, 'duration_ticks' => false],
            ['position_ticks' => null, 'duration_ticks' => null],
            ['position_ticks' => 'x', 'duration_ticks' => '1e3'],
        ];
        foreach ($tickVectors as $index => $ticks) {
            $row = array_merge([
                'id' => 'ps-1',
                'media_item_id' => 'm-1',
                'name' => 'Dune',
                'type' => 'movie',
                'metadata_json' => '{}',
            ], $ticks);
            $controller = new PlaybackController(
                $this->captureConnection([$row]),
                $this->createMock(SessionManager::class)
            );
            $result = $controller->getContinueWatching('user-1', 10);
            $legacyPosition = is_numeric($row['position_ticks'] ?? null) ? intval($row['position_ticks']) : 0;
            $legacyDuration = is_numeric($row['duration_ticks'] ?? null) ? intval($row['duration_ticks']) : 0;
            $legacyMediaItemId = is_string($row['media_item_id'] ?? null) ? $row['media_item_id'] : '';
            $this->assertSame(
                [
                    'media_item_id' => $legacyMediaItemId,
                    'position_ticks' => $legacyPosition,
                    'duration_ticks' => $legacyDuration,
                ],
                [
                    'media_item_id' => $result[0]['media_item_id'],
                    'position_ticks' => $result[0]['position_ticks'],
                    'duration_ticks' => $result[0]['duration_ticks'],
                ],
                "tick vector $index"
            );
        }
        // Empty media_item_id leg: value flows through unchanged (no skip arm).
        $row = [
            'id' => 'ps-2',
            'media_item_id' => '',
            'name' => 'Dune',
            'type' => 'movie',
            'position_ticks' => 9,
            'duration_ticks' => 10,
            'metadata_json' => '{}',
        ];
        $controller = new PlaybackController(
            $this->captureConnection([$row]),
            $this->createMock(SessionManager::class)
        );
        $result = $controller->getContinueWatching('user-1', 10);
        $this->assertSame('', $result[0]['media_item_id']);
    }

    /**
     * S-server-stream-18 r2 — the re-homed admin now-playing read. The mock
     * harness records the one query the method issues, so these pins lock its
     * SQL contract (live-status filter, session join key, recency ordering,
     * joined user projection) and the hydrated row shape. Each mutation arm the
     * r1 review executed must redden at least one assertion here: widening the
     * status list to include 'stopped' breaks the exact IN (...) pin and trips
     * the 'stopped' absence pin; breaking the join key (e.g. onto
     * playback_state.media_item_id) breaks the INNER JOIN pin; renaming a
     * projection key (e.g. position_ticks -> pos_ticks) breaks the hydration
     * pin; dropping the ORDER BY breaks the recency pin.
     */
    public function testGetActivePlaybackStatesPinsTheLiveStatusFilterSessionJoinAndRowShape(): void
    {
        // Numeric strings + NULL duration mimic PDO emulated prepares (the
        // production read path), so the hydration coercion is what is tested.
        $rows = [[
            'id' => 'ps-1',
            'session_id' => 'sess-1',
            'media_item_id' => 'media-1',
            'position_ticks' => '300000000',
            'duration_ticks' => null,
            'playback_status' => 'playing',
            'user_id' => 'user-9',
        ]];
        $controller = new PlaybackController(
            $this->captureConnection($rows),
            $this->createMock(SessionManager::class)
        );

        $result = $controller->getActivePlaybackStates();

        self::assertNotNull($this->captured);
        $query = $this->captured['query'];

        // WHERE arm: exactly the two live statuses, closing paren included.
        self::assertStringContainsString(
            "playback_state.playback_status IN ('playing', 'paused')",
            $query,
            'the now-playing read must select exactly the live statuses — including '
                . "'stopped' would re-introduce the silent dead read this step cured",
        );
        self::assertStringNotContainsString(
            "'stopped'",
            $query,
            "'stopped' must never appear in the active-status SQL",
        );

        // JOIN arm: the session identity key (a broken key yields zero rows).
        self::assertStringContainsString(
            'INNER JOIN sessions ON sessions.id = playback_state.session_id',
            $query,
        );

        // ORDER arm: newest playback first (admin panel contract).
        self::assertStringContainsString('ORDER BY playback_state.updated_at DESC', $query);

        // The owning user comes from the joined sessions row, not playback_state.
        self::assertStringContainsString('sessions.user_id', $query);

        // HYDRATION arm: every projection key present, ticks as ints, the
        // NULL duration coerced to 0.
        self::assertSame([[
            'id' => 'ps-1',
            'session_id' => 'sess-1',
            'media_item_id' => 'media-1',
            'user_id' => 'user-9',
            'position_ticks' => 300000000,
            'duration_ticks' => 0,
            'playback_status' => 'playing',
        ]], $result);
    }
}
