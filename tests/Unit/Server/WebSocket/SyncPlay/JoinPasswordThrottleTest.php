<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\WebSocket\SyncPlay;

use PHPUnit\Framework\TestCase;
use Phlix\Server\WebSocket\ConnectionPool;
use Phlix\Server\WebSocket\MessageHandler;
use Phlix\Server\WebSocket\SyncPlay\JoinPasswordThrottle;
use Phlix\Session\SyncPlay\Messages;
use Phlix\Tests\Unit\Server\WebSocket\TestableSyncPlayManager;
use Phlix\Tests\Unit\Server\WebSocket\TestConnection;

/**
 * R17-04: sliding-window arithmetic of {@see JoinPasswordThrottle} plus the
 * production trip wiring in SyncPlayManager::handleGroupJoin().
 *
 * S-server-auth-28 (phlix-server-auth-048) widens the budget math: failures
 * are keyed per (connection, group) and a cross-connection (client IP,
 * group) tally survives socket churn. This suite pins both the throttle
 * directly and the wire handler end-to-end, including the acceptance
 * demands: eleven guesses across reconnects on one group refuse, and an
 * honest ten-try stream on one room never charged by another room's
 * counter. The pre-existing wire cases carry no IP stamp, so they double as
 * the documented no-stamp fallback pins (socket window only).
 *
 * The manager-level cases drive the REAL wire handlers; every join inside a
 * burst uses a distinct connection id except the ones intentionally sharing
 * a throttle window.
 */
final class JoinPasswordThrottleTest extends TestCase
{
    #[\Override]
    protected function setUp(): void
    {
        ConnectionPool::getInstance()->clear();
    }

    public function testCeilingIsTenPerMinuteByDefault(): void
    {
        $this->assertSame(10, JoinPasswordThrottle::MAX_FAILED_ATTEMPTS_PER_WINDOW);
        $this->assertSame(60, JoinPasswordThrottle::WINDOW_SECONDS);
    }

    public function testTripsOnlyAfterTheCeilingIsExceededWithinTheWindow(): void
    {
        $throttle = new JoinPasswordThrottle();
        $now = 1_000_000;

        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->assertFalse(
                $throttle->recordFailure('conn-1', $now + $attempt),
                "attempt $attempt of 10 must stay allowed"
            );
        }

        $this->assertTrue(
            $throttle->recordFailure('conn-1', $now + 11),
            'the 11th failure inside the window must trip'
        );
    }

    public function testOldFailuresSlideOutOfTheWindow(): void
    {
        $throttle = new JoinPasswordThrottle();
        $start = 2_000_000;

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $throttle->recordFailure('conn-2', $start + $attempt);
        }

        // 61s later the original burst is outside the 60s window: fresh
        // attempts get the full ceiling again.
        $later = $start + 61;
        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->assertFalse(
                $throttle->recordFailure('conn-2', $later + $attempt),
                "post-window attempt $attempt must be judged against the slid window only"
            );
        }
        $this->assertTrue($throttle->recordFailure('conn-2', $later + 11));
    }

    public function testWindowsArePerConnection(): void
    {
        $throttle = new JoinPasswordThrottle();
        $now = 3_000_000;

        for ($attempt = 0; $attempt < 11; $attempt++) {
            $throttle->recordFailure('noisy', $now);
        }

        $this->assertFalse($throttle->recordFailure('quiet', $now), 'one socket must not exhaust another');
    }

    public function testResetClearsTheWindow(): void
    {
        $throttle = new JoinPasswordThrottle();
        $now = 4_000_000;

        for ($attempt = 0; $attempt < 11; $attempt++) {
            $this->assertTrue(
                $throttle->recordFailure('conn-3', $now) === ($attempt === 10),
                'exactly the 11th failure trips'
            );
        }

        $throttle->reset('conn-3');
        $this->assertFalse($throttle->recordFailure('conn-3', $now), 'reset must restore the full ceiling');
    }

    public function testConstructorRefusesDegenerateLimits(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new JoinPasswordThrottle(0);
    }

    // ------------------------------------------------------------------
    // S-server-auth-28 (phlix-server-auth-048): per-group socket windows and
    // the cross-connection (client IP, group) tally.
    // ------------------------------------------------------------------

    public function testSocketFailureBudgetsAreScopedPerGroup(): void
    {
        $throttle = new JoinPasswordThrottle();
        $now = 5_000_000;

        for ($attempt = 1; $attempt <= 11; $attempt++) {
            $tripped = $throttle->recordFailure('conn-g', $now, 'room-B');
            $this->assertSame($attempt === 11, $tripped, "room-B attempt $attempt");
        }

        // The tripped room-B counter must not touch room-A's budget at all.
        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->assertFalse(
                $throttle->recordFailure('conn-g', $now, 'room-A'),
                "one socket's room-B stream must not exhaust its room-A budget (attempt $attempt)"
            );
        }
        $this->assertTrue($throttle->recordFailure('conn-g', $now, 'room-A'), 'room-A trips on its own 11th');
    }

    public function testGuessesAcrossReconnectsOnOneGroupTrip(): void
    {
        $throttle = new JoinPasswordThrottle();
        $now = 6_000_000;
        $ip = '203.0.113.7';

        for ($attempt = 1; $attempt <= 6; $attempt++) {
            $this->assertFalse($throttle->recordFailure('conn-old', $now, 'room-1', $ip));
        }
        for ($attempt = 7; $attempt <= 10; $attempt++) {
            // A brand-new socket per burst would previously reset the budget;
            // the tally follows the source instead.
            $this->assertFalse(
                $throttle->recordFailure('conn-new-' . $attempt, $now, 'room-1', $ip),
                "reconnect attempt $attempt of 10 must still be judged against the shared tally"
            );
        }

        $this->assertTrue(
            $throttle->recordFailure('conn-fresh', $now, 'room-1', $ip),
            'the 11th guess across reconnects on one group must trip'
        );
    }

    public function testSocketResetDoesNotClearTheIpTally(): void
    {
        $throttle = new JoinPasswordThrottle();
        $now = 7_000_000;
        $ip = '203.0.113.8';

        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->assertFalse($throttle->recordFailure('conn-1', $now, 'room-1', $ip));
        }

        // Honest re-join (or socket close) clears only the socket-side windows.
        $throttle->reset('conn-1');

        for ($attempt = 6; $attempt <= 10; $attempt++) {
            $this->assertFalse($throttle->recordFailure('conn-2', $now, 'room-1', $ip));
        }
        $this->assertTrue(
            $throttle->recordFailure('conn-3', $now, 'room-1', $ip),
            'the per-IP tally must survive the socket reset and trip at 11'
        );
    }

    public function testIpTallyIsScopedPerGroup(): void
    {
        $throttle = new JoinPasswordThrottle();
        $now = 8_000_000;
        $ip = '203.0.113.9';

        for ($attempt = 1; $attempt <= 11; $attempt++) {
            $this->assertSame(
                $attempt === 11,
                $throttle->recordFailure('c-' . $attempt, $now, 'room-B', $ip),
                "room-B guess $attempt"
            );
        }

        // A different source cycling rooms is throttled per room, never
        // globally: room-A keeps its honest ceiling despite the room-B stream.
        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->assertFalse(
                $throttle->recordFailure('quiet-' . $attempt, $now, 'room-A', $ip),
                "room-A guess $attempt must be unaffected by the room-B tally"
            );
        }
    }

    public function testIpTallySlidesOutOfTheWindow(): void
    {
        $throttle = new JoinPasswordThrottle();
        $start = 9_000_000;
        $ip = '203.0.113.10';

        for ($attempt = 0; $attempt < 11; $attempt++) {
            $throttle->recordFailure('c-' . $attempt, $start, 'room-1', $ip);
        }

        $later = $start + 61;
        $this->assertFalse(
            $throttle->recordFailure('conn-after', $later, 'room-1', $ip),
            'a tripped source gets fresh budget only once the window has slid'
        );
    }

    public function testUnstampedPeersFallBackToTheSocketWindowOnly(): void
    {
        $throttle = new JoinPasswordThrottle();
        $now = 10_000_000;

        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->assertFalse($throttle->recordFailure('conn-x', $now, 'room-1'));
        }
        $this->assertTrue($throttle->recordFailure('conn-x', $now, 'room-1'), 'socket window still trips');

        // Without an IP there is no cross-connection tally: a fresh socket is
        // untouched by the earlier stream (the pre-auth-048 behavior, kept as
        // the documented no-stamp fallback).
        $this->assertFalse($throttle->recordFailure('conn-y', $now, 'room-1'));
    }

    // ------------------------------------------------------------------
    // Production wiring: handleGroupJoin reject-closes on trip and the
    // success arm resets the window.
    // ------------------------------------------------------------------

    public function testRepeatedWrongPasswordsRejectCloseTheSocket(): void
    {
        $wire = $this->wireManager();
        $groupId = $this->createLockedRoom($wire, 'throttle-host', 'user-throttle-host', 'Throttle Room');

        $guest = $this->authedConnection('throttle-guest', 'user-throttle-guest');
        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->tryWrongPassword($wire, $guest, $groupId, 'wrong-' . $attempt);
            $this->assertFalse($guest->wasClosed(), "attempt $attempt of 10 must not close the socket");
        }

        // 11th wrong digest: told why, then reject-closed.
        $this->tryWrongPassword($wire, $guest, $groupId, 'wrong-11');

        $this->assertTrue($guest->wasClosed(), 'the 11th failure inside the window must close the socket');
        $frames = $guest->getSentMessages();
        $n = count($frames);
        // Guards the tail-offset for psalm (count() ranges from 0; the offset is only
        // meaningful — and only asserted — with frames in hand).
        if ($n < 1) {
            $this->fail("expected at least one sent frame, got 0");
        }
        $last = $frames[$n - 1];
        $this->assertSame(Messages::TYPE_ERROR, $last['type'] ?? null);
        $this->assertSame('syncplay.join_failed', $last['error_code'] ?? null);
        $this->assertStringContainsString('Too many incorrect password attempts', (string) ($last['message'] ?? ''));

        // Close vacates the throttle bookkeeping (bounded map) — must not throw.
        $wire->onConnectionClose('throttle-guest');
        $this->assertFalse($wire->getGroup($groupId) === null);
    }

    public function testSuccessfulJoinResetsTheFailureWindow(): void
    {
        $wire = $this->wireManager();
        $hash = hash('sha256', 'hunter2');
        $groupId = $this->createLockedRoom($wire, 'reset-host', 'user-reset-host', 'Reset Room', $hash);

        $guest = $this->authedConnection('reset-guest', 'user-reset-guest');
        for ($attempt = 0; $attempt < 9; $attempt++) {
            $this->tryWrongPassword($wire, $guest, $groupId, 'wrong-' . $attempt);
        }

        // Admitted join clears the window.
        $wire->publicHandleMessage($guest, [
            'type' => Messages::TYPE_GROUP_JOIN,
            'group_id' => $groupId,
            'password_hash' => $hash,
        ]);
        $this->assertCount(1, $guest->framesOfType(Messages::TYPE_GROUP_STATE));

        // Leave, then a fresh burst gets the FULL ceiling again (no carryover).
        $wire->publicHandleMessage($guest, ['type' => Messages::TYPE_GROUP_LEAVE]);
        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->tryWrongPassword($wire, $guest, $groupId, 'wrong-again-' . $attempt);
            $this->assertFalse($guest->wasClosed(), "post-reset attempt $attempt of 10 must stay allowed");
        }
    }

    public function testReconnectGuessStreamTripsAcrossSockets(): void
    {
        $wire = $this->wireManager();
        $groupId = $this->createLockedRoom($wire, 'xs-host', 'user-xs-host', 'Cycle Room');
        $ip = '198.51.100.9';

        $first = $this->authedConnection('xs-guest-1', 'user-xs-guest');
        $first->set(JoinPasswordThrottle::CLIENT_IP_SESSION_KEY, $ip);
        for ($attempt = 1; $attempt <= 6; $attempt++) {
            $this->tryWrongPassword($wire, $first, $groupId, 'wrong-' . $attempt);
            $this->assertFalse($first->wasClosed(), "first-socket attempt $attempt must stay allowed");
        }
        // The brute-forcer drops the socket and reconnects: exactly the
        // churn that used to refresh the budget (phlix-server-auth-048).
        $wire->onConnectionClose('xs-guest-1');

        $second = $this->authedConnection('xs-guest-2', 'user-xs-guest');
        $second->set(JoinPasswordThrottle::CLIENT_IP_SESSION_KEY, $ip);
        for ($attempt = 7; $attempt <= 10; $attempt++) {
            $this->tryWrongPassword($wire, $second, $groupId, 'wrong-' . $attempt);
            $this->assertFalse($second->wasClosed(), "reconnected attempt $attempt of 10 must stay allowed");
        }

        // 11th guess from the same SOURCE on the same group: reject-closed.
        $this->tryWrongPassword($wire, $second, $groupId, 'wrong-11');
        $this->assertTrue($second->wasClosed(), 'the 11th guess across reconnects must close the socket');
        $frames = $second->getSentMessages();
        $n = count($frames);
        if ($n < 1) {
            $this->fail('expected at least one sent frame, got 0');
        }
        $last = $frames[$n - 1];
        $this->assertSame(Messages::TYPE_ERROR, $last['type'] ?? null);
        $this->assertSame('syncplay.join_failed', $last['error_code'] ?? null);
        $this->assertStringContainsString('Too many incorrect password attempts', (string) ($last['message'] ?? ''));
    }

    public function testHonestGroupABudgetUnaffectedByGroupBCounterOnTheWire(): void
    {
        $wire = $this->wireManager();
        $roomA = $this->createLockedRoom($wire, 'ab-host-a', 'user-ab-host-a', 'Room A');
        $roomB = $this->createLockedRoom($wire, 'ab-host-b', 'user-ab-host-b', 'Room B');

        $guest = $this->authedConnection('ab-guest', 'user-ab-guest');
        $guest->set(JoinPasswordThrottle::CLIENT_IP_SESSION_KEY, '198.51.100.10');

        // Exactly 10 mistypes against each room on one socket + one source:
        // every window and tally sits AT the ceiling, never over it.
        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->tryWrongPassword($wire, $guest, $roomB, 'wrong-b-' . $attempt);
            $this->assertFalse($guest->wasClosed(), "room-B attempt $attempt must stay allowed");
        }
        for ($attempt = 1; $attempt <= 10; $attempt++) {
            $this->tryWrongPassword($wire, $guest, $roomA, 'wrong-a-' . $attempt);
            $this->assertFalse($guest->wasClosed(), "room-A attempt $attempt must be unaffected by room-B");
        }
    }

    private function wireManager(): TestableSyncPlayManager
    {
        return new TestableSyncPlayManager(new MessageHandler(ConnectionPool::getInstance()));
    }

    /**
     * Create a password-protected room through the real wire handler.
     *
     * @param string|null $hash digest to gate the room; defaults to sha256('hunter2')
     */
    private function createLockedRoom(
        TestableSyncPlayManager $wire,
        string $hostId,
        string $hostUserId,
        string $roomName,
        ?string $hash = null
    ): string {
        $hash ??= hash('sha256', 'hunter2');
        $host = $this->authedConnection($hostId, $hostUserId);
        $wire->publicHandleMessage($host, [
            'type' => Messages::TYPE_GROUP_CREATE,
            'group_name' => $roomName,
            'password_hash' => $hash,
        ]);
        $stateFrames = $host->framesOfType(Messages::TYPE_GROUP_STATE);
        $this->assertCount(1, $stateFrames, 'spec-shape create with a valid digest must succeed');
        $groupId = $stateFrames[0]['group']['group_id'];
        $this->assertIsString($groupId);

        return $groupId;
    }

    private function tryWrongPassword(
        TestableSyncPlayManager $wire,
        TestConnection $guest,
        string $groupId,
        string $candidate
    ): void {
        $wire->publicHandleMessage($guest, [
            'type' => Messages::TYPE_GROUP_JOIN,
            'group_id' => $groupId,
            'password_hash' => hash('sha256', $candidate),
        ]);
    }

    private function authedConnection(string $id, string $userId): TestConnection
    {
        $connection = new TestConnection($id);
        $connection->setAuthenticated(true, $userId);

        return $connection;
    }
}
