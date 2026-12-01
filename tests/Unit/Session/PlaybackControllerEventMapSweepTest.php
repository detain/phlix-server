<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Session;

use Phlix\Session\PlaybackController;
use Phlix\Session\SessionManager;
use Phlix\Stats\StatsCollector;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use ReflectionClass;
use Workerman\MySQL\Connection;

/**
 * S-auth-34 (finding phlix-server-auth-044): the dispatchPlaybackStarted
 * dedupe map (sessionId:mediaItemId -> eventId) was entered on every stats
 * play and left ONLY by an explicit client stop. Abandoned plays — closed
 * tab, dropped network, crashed client — never send the stop, so their
 * entries rode the resident worker forever, unbounded.
 *
 * Cure legs pinned here:
 *  1. the map is capped and overflow evicts the OLDEST entry;
 *  2. session teardown (endSession) clears that session's entries;
 *  3. the stale-session sweep (cleanupStaleSessions) clears them too;
 *  4. the normal stop path's dedupe semantics are byte-unchanged: a play
 *     finalizes its stats event exactly once, later stops are no-ops.
 */
final class PlaybackControllerEventMapSweepTest extends TestCase
{
    /**
     * Leg 1: more starts than the ceiling must keep the newest entries and
     * evict one oldest entry per overflow, never grow past the cap.
     */
    public function testCapOverflowEvictsOldestEntries(): void
    {
        $cap = PlaybackController::MAX_TRACKED_PLAYBACK_EVENTS;

        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /** @return mixed */
            static function ($sql = '', $params = null): array {
                if (is_string($sql) && str_contains($sql, 'SELECT type FROM media_items')) {
                    return [['type' => 'movie']];
                }

                return [];
            }
        );

        $sessionManager = $this->createMock(SessionManager::class);
        $sessionManager->method('getSession')->willReturn([
            'user_id'   => 'user-cap',
            'device_id' => 'device-cap',
        ]);

        $stats = $this->createMock(StatsCollector::class);
        $stats->method('recordPlaybackStart')->willReturnCallback(
            /** @param mixed $deviceId */
            static function ($userId = '', $mediaItemId = '', $type = '', $deviceId = ''): string {
                return 'evt-' . (string) $mediaItemId;
            }
        );

        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnArgument(0);

        $controller = new PlaybackController($db, $sessionManager, null, $dispatcher, $stats);

        $total = $cap + 5;
        for ($i = 0; $i < $total; $i++) {
            // Every media id is fresh, so every report is a start transition.
            $controller->reportProgress('sess-cap', 'media-' . $i, 100, 2000, false);
        }

        $map = self::eventMap($controller);
        self::assertCount($cap, $map, 'the map never grows past its ceiling');
        for ($i = 0; $i < 5; $i++) {
            self::assertArrayNotHasKey('sess-cap:media-' . $i, $map, 'oldest entry ' . $i . ' was evicted');
        }
        self::assertArrayHasKey('sess-cap:media-5', $map, 'the first survivor stayed');
        self::assertArrayHasKey('sess-cap:media-' . ($total - 1), $map, 'the newest entry is always kept');
    }

    /**
     * Leg 2: an explicit logout (endSession) clears the session's entries.
     * Uses a REAL SessionManager so the listener wiring itself is exercised.
     */
    public function testSessionTeardownClearsItsEntries(): void
    {
        $managerDb = $this->createMock(Connection::class);
        $managerDb->method('query')->willReturnCallback(
            /** @return mixed */
            static function ($sql = '', $params = null): array {
                if (is_string($sql) && str_contains($sql, 'WHERE user_id = ? AND device_id = ?')) {
                    return []; // no reusable row → createSession mints a fresh id
                }

                return []; // INSERT / DELETE writes: nothing to read back
            }
        );

        $manager = new SessionManager($managerDb);
        $sessionId = $manager->createSession('user-1', 'device-1', 'Phone', 'mobile');

        $controller = $this->controllerOver($manager);
        $controller->reportProgress($sessionId, 'media-1', 100, 2000, false);

        self::assertArrayHasKey($sessionId . ':media-1', self::eventMap($controller));

        $manager->endSession($sessionId, 'user-1');

        self::assertSame([], self::eventMap($controller), 'teardown cleared every entry of the session');
    }

    /**
     * Leg 3: the idle sweep (abandoned sessions) clears the swept sessions'
     * entries — the cure for plays whose clients never sent a stop.
     */
    public function testStaleSweepClearsSweptSessionsEntries(): void
    {
        $managerDb = $this->createMock(Connection::class);
        $managerDb->method('query')->willReturnCallback(
            /** @return mixed */
            static function ($sql = '', $params = null) {
                if (!is_string($sql)) {
                    return [];
                }
                if (str_contains($sql, 'SELECT id FROM sessions WHERE last_activity')) {
                    return [['id' => 'sess-stale-1'], ['id' => 'sess-stale-2']];
                }
                if (str_contains($sql, 'SELECT * FROM sessions WHERE id = ?')) {
                    $id = is_array($params) && isset($params[0]) && is_string($params[0]) ? $params[0] : '';

                    return [['id' => $id, 'user_id' => 'user-1', 'device_id' => 'device-1']];
                }

                return [];
            }
        );

        $manager = new SessionManager($managerDb);
        $controller = $this->controllerOver($manager);

        $controller->reportProgress('sess-stale-1', 'media-a', 100, 2000, false);
        $controller->reportProgress('sess-stale-2', 'media-b', 100, 2000, false);

        self::assertCount(2, self::eventMap($controller), 'both abandoned plays tracked before the sweep');

        $swept = $manager->cleanupStaleSessions(3600);

        self::assertSame(2, $swept);
        self::assertSame([], self::eventMap($controller), 'the sweep reclaimed both sessions state');
    }

    /**
     * The sweep only notifies for the sessions it harvested: a live
     * session's tracked play must survive an unrelated sweep.
     */
    public function testStaleSweepLeavesUnrelatedSessionsAlone(): void
    {
        $managerDb = $this->createMock(Connection::class);
        $managerDb->method('query')->willReturnCallback(
            /** @return mixed */
            static function ($sql = '', $params = null) {
                if (!is_string($sql)) {
                    return [];
                }
                if (str_contains($sql, 'SELECT id FROM sessions WHERE last_activity')) {
                    return [['id' => 'sess-gone']];
                }
                if (str_contains($sql, 'SELECT * FROM sessions WHERE id = ?')) {
                    $id = is_array($params) && isset($params[0]) && is_string($params[0]) ? $params[0] : '';

                    return [['id' => $id, 'user_id' => 'user-1', 'device_id' => 'device-1']];
                }

                return [];
            }
        );

        $manager = new SessionManager($managerDb);
        $controller = $this->controllerOver($manager);

        $controller->reportProgress('sess-gone', 'media-a', 100, 2000, false);
        $controller->reportProgress('sess-live', 'media-b', 100, 2000, false);

        $manager->cleanupStaleSessions(3600);

        $map = self::eventMap($controller);
        self::assertArrayNotHasKey('sess-gone:media-a', $map);
        self::assertArrayHasKey('sess-live:media-b', $map, 'the sweep clears only the sessions it removed');
    }

    /**
     * Leg 4: the normal stop path is byte-unchanged — the first stop
     * finalizes the stats event exactly once and removes the entry; every
     * later stop finds no id and is a silent no-op (the dedupe law).
     */
    public function testNormalStopPathDedupeSemanticsUnchanged(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /** @return mixed */
            static function ($sql = '', $params = null): array {
                if (!is_string($sql)) {
                    return [];
                }
                if (str_contains($sql, 'SELECT type FROM media_items')) {
                    return [['type' => 'movie']];
                }
                if (str_contains($sql, 'SELECT * FROM playback_state')) {
                    // clearProgress keeps finding a row: only the map may
                    // stop the second finalization, never the DB lookup.
                    return [['position_ticks' => 50000000]];
                }

                return []; // status SELECT (fresh start) + DELETE write
            }
        );

        $sessionManager = $this->createMock(SessionManager::class);
        $sessionManager->method('getSession')->willReturn([
            'user_id'   => 'user-1',
            'device_id' => 'device-1',
        ]);

        $stats = $this->createMock(StatsCollector::class);
        $stats->method('recordPlaybackStart')->willReturn('evt-1');
        $stats->expects($this->once())
            ->method('recordPlaybackEnd')
            ->with('evt-1', 5, false); // 50,000,000 ticks = 5s; clearProgress is not "end reached"

        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnArgument(0);

        $controller = new PlaybackController($db, $sessionManager, null, $dispatcher, $stats);

        $controller->reportProgress('sess-1', 'media-1', 100, 2000, false);
        self::assertArrayHasKey('sess-1:media-1', self::eventMap($controller));

        $controller->clearProgress('sess-1', 'media-1');
        self::assertSame([], self::eventMap($controller), 'the stop consumed its entry');

        $controller->clearProgress('sess-1', 'media-1');
        // expects($this->once()) above fails the test if the second stop re-finalized.
        $this->addToAssertionCount(1);
    }

    /**
     * Wire a controller whose stats path records real event ids over a
     * SessionManager (mock or real — createMock absorbs onSessionEnded).
     */
    private function controllerOver(SessionManager $sessionManager): PlaybackController
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /** @return mixed */
            static function ($sql = '', $params = null): array {
                if (is_string($sql) && str_contains($sql, 'SELECT type FROM media_items')) {
                    return [['type' => 'movie']];
                }

                return [];
            }
        );

        $stats = $this->createMock(StatsCollector::class);
        $stats->method('recordPlaybackStart')->willReturnCallback(
            /** @param mixed $deviceId */
            static function ($userId = '', $mediaItemId = '', $type = '', $deviceId = ''): string {
                return 'evt-' . (string) $mediaItemId;
            }
        );

        $dispatcher = $this->createMock(EventDispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnArgument(0);

        return new PlaybackController($db, $sessionManager, null, $dispatcher, $stats);
    }

    /**
     * Read the controller's private dedupe map (the object under test owns
     * the state; the pins are about that state, so reflection is the honest
     * measurement seam).
     *
     * @return array<string, string>
     */
    private static function eventMap(PlaybackController $controller): array
    {
        $property = (new ReflectionClass($controller))->getProperty('playbackEventIds');

        /** @var array<string, string> $map */
        $map = $property->getValue($controller);

        return $map;
    }
}
