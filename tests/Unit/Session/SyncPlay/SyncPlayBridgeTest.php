<?php

/**
 * Phlix media server component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Session\SyncPlay;

use PHPUnit\Framework\TestCase;
use Phlix\Session\SyncPlay\GroupState;
use Phlix\Session\SyncPlay\SyncPlayBridge;
use Phlix\Session\SyncPlay\SyncPlayBridgeListener;
use Phlix\Session\SyncPlay\SyncPlayBridgePublisher;

/**
 * S445 write-through bridge — envelope contract + real unix-socket transport.
 *
 * The envelope is the private REST→WS channel (NOT a Messages::frame client
 * type — see SyncPlayBridge's docblock); these tests pin its parse/validate
 * gate and prove the publisher→listener pair over a REAL filesystem unix
 * socket in this venue. The cross-process apply semantics live in
 * {@see SyncPlayBridgeApplyTest}; the end-to-end served-state AC lives in
 * tests/Integration/Session/SyncPlay/SyncPlayWriteThroughBridgeTest.php.
 */
final class SyncPlayBridgeTest extends TestCase
{
    private string $socketPath = '';

    private ?SyncPlayBridgeListener $listener = null;

    /**
     * MED-1(1) — the lane secret is NO LONGER code-resident. Unpinned, it boots
     * to fresh random hex, and two boots differ: the retired const let anyone
     * who could read the repo forge bridge frames, so the hash_equals gate was
     * theater; a per-boot secret makes the tripwire real.
     */
    public function testTokenDefaultsToFreshRandomPerBoot(): void
    {
        putenv('PHLIX_SYNCPLAY_BRIDGE_TOKEN');
        SyncPlayBridge::resetTokenForTesting();
        try {
            $first = SyncPlayBridge::initToken();
            $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $first);

            SyncPlayBridge::resetTokenForTesting();
            $second = SyncPlayBridge::token();
            $this->assertNotSame($first, $second, 'each boot must mint its own secret');
        } finally {
            putenv('PHLIX_SYNCPLAY_BRIDGE_TOKEN');
            SyncPlayBridge::resetTokenForTesting();
        }
    }

    /**
     * MED-1(1) — resolution precedence config value → env → random, and once
     * pinned the token NEVER moves (that is what makes start.php's pre-fork pin
     * survive every defensive post-fork re-call in all 17 workers).
     */
    public function testTokenResolvesEnvThenExplicitAndPinsIdempotently(): void
    {
        try {
            putenv('PHLIX_SYNCPLAY_BRIDGE_TOKEN=env-lane-secret');
            SyncPlayBridge::resetTokenForTesting();
            $this->assertSame('env-lane-secret', SyncPlayBridge::initToken());

            SyncPlayBridge::resetTokenForTesting();
            $this->assertSame('config-lane-secret', SyncPlayBridge::initToken('config-lane-secret'));

            $this->assertSame('config-lane-secret', SyncPlayBridge::initToken('late-rival'));
            $this->assertSame('config-lane-secret', SyncPlayBridge::token());
        } finally {
            putenv('PHLIX_SYNCPLAY_BRIDGE_TOKEN');
            SyncPlayBridge::resetTokenForTesting();
        }
    }

    /**
     * A frame minted by frame() always parses back through parse() in the same
     * process (one shared pin) — and a frame carrying any other value is
     * dropped: the pin only ever round-trips with itself.
     */
    public function testFrameTokenRoundTripsOnlyWithThePinnedToken(): void
    {
        $line = SyncPlayBridge::encode(
            SyncPlayBridge::frame(SyncPlayBridge::OP_GROUP_DELETE, ['group_id' => 'sp_a'], 7)
        );
        $this->assertIsArray(SyncPlayBridge::parse($line));

        $decoded = json_decode($line, true);
        $this->assertIsArray($decoded);
        $decoded['token'] = strrev((string) SyncPlayBridge::token());
        $this->assertNull(SyncPlayBridge::parse((string) json_encode($decoded)));
    }

    public function testFrameCarriesTheEnvelopeAndPayload(): void
    {
        $frame = SyncPlayBridge::frame(SyncPlayBridge::OP_GROUP_DELETE, ['group_id' => 'sp_x'], 123456789);

        $this->assertSame(SyncPlayBridge::OP_GROUP_DELETE, $frame['op']);
        $this->assertSame(SyncPlayBridge::VERSION, $frame['bridge_version']);
        $this->assertSame(SyncPlayBridge::token(), $frame['token']);
        $this->assertSame(123456789, $frame['issued_at_ms']);
        $this->assertSame('sp_x', $frame['group_id']);
    }

    public function testPayloadCanNeverShadowEnvelopeKeys(): void
    {
        $frame = SyncPlayBridge::frame(SyncPlayBridge::OP_GROUP_DELETE, [
            'group_id' => 'sp_x',
            'op' => 'evil',
            'token' => 'evil',
            'bridge_version' => 99,
            'issued_at_ms' => -5,
        ], 42);

        $this->assertSame(SyncPlayBridge::OP_GROUP_DELETE, $frame['op']);
        $this->assertSame(SyncPlayBridge::token(), $frame['token']);
        $this->assertSame(SyncPlayBridge::VERSION, $frame['bridge_version']);
        $this->assertSame(42, $frame['issued_at_ms']);
    }

    public function testParseRoundTripsBothOps(): void
    {
        $upsert = SyncPlayBridge::parse(SyncPlayBridge::encode(SyncPlayBridge::frame(
            SyncPlayBridge::OP_GROUP_UPSERT,
            ['group' => ['id' => 'sp_a', 'name' => 'A']],
            1000
        )));
        $this->assertIsArray($upsert);
        $this->assertSame(SyncPlayBridge::OP_GROUP_UPSERT, $upsert['op']);
        $this->assertSame(1000, $upsert['issued_at_ms']);
        $this->assertSame('sp_a', $upsert['group']['id']);

        $delete = SyncPlayBridge::parse(SyncPlayBridge::encode(SyncPlayBridge::frame(
            SyncPlayBridge::OP_GROUP_DELETE,
            ['group_id' => 'sp_a'],
            1001
        )));
        $this->assertIsArray($delete);
        $this->assertSame('sp_a', $delete['group_id'] ?? null);
    }

    /**
     * parse() is the trust boundary: every malformed or unauthorized shape
     * collapses to null, never to a partially trusted frame.
     */
    public function testParseRejectsEveryMalformedOrUnauthorizedShape(): void
    {
        $cases = [
            'not json' => 'definitely not json',
            'json scalar' => '"just a string"',
            'unknown op' => (string) json_encode(['op' => 'rm_rf', 'bridge_version' => 1, 'token' => SyncPlayBridge::token(), 'issued_at_ms' => 5, 'group_id' => 'sp_a']),
            'wrong token' => (string) json_encode(['op' => SyncPlayBridge::OP_GROUP_DELETE, 'bridge_version' => 1, 'token' => 'nope', 'issued_at_ms' => 5, 'group_id' => 'sp_a']),
            'missing token' => (string) json_encode(['op' => SyncPlayBridge::OP_GROUP_DELETE, 'bridge_version' => 1, 'issued_at_ms' => 5, 'group_id' => 'sp_a']),
            'wrong version' => (string) json_encode(['op' => SyncPlayBridge::OP_GROUP_DELETE, 'bridge_version' => 2, 'token' => SyncPlayBridge::token(), 'issued_at_ms' => 5, 'group_id' => 'sp_a']),
            'negative stamp' => (string) json_encode(['op' => SyncPlayBridge::OP_GROUP_DELETE, 'bridge_version' => 1, 'token' => SyncPlayBridge::token(), 'issued_at_ms' => -1, 'group_id' => 'sp_a']),
            'delete without id' => (string) json_encode(['op' => SyncPlayBridge::OP_GROUP_DELETE, 'bridge_version' => 1, 'token' => SyncPlayBridge::token(), 'issued_at_ms' => 5]),
            'upsert without group' => (string) json_encode(['op' => SyncPlayBridge::OP_GROUP_UPSERT, 'bridge_version' => 1, 'token' => SyncPlayBridge::token(), 'issued_at_ms' => 5]),
            'upsert group without id' => (string) json_encode(['op' => SyncPlayBridge::OP_GROUP_UPSERT, 'bridge_version' => 1, 'token' => SyncPlayBridge::token(), 'issued_at_ms' => 5, 'group' => ['name' => 'x']]),
            'oversized line' => str_repeat('x', SyncPlayBridge::MAX_LINE_BYTES + 1),
            'blank' => "   \n",
        ];

        foreach ($cases as $label => $line) {
            $this->assertNull(SyncPlayBridge::parse($line), "parse must reject: {$label}");
        }
    }

    // -----------------------------------------------------------------
    // Real unix-socket transport (in-venue, real filesystem socket pair)
    // -----------------------------------------------------------------

    #[\Override]
    protected function tearDown(): void
    {
        $this->listener?->close();
        $this->listener = null;
        if ($this->socketPath !== '' && file_exists($this->socketPath)) {
            @unlink($this->socketPath);
        }
        $this->socketPath = '';
    }

    private function boundListener(?callable $monotonicClock = null): SyncPlayBridgeListener
    {
        $this->socketPath = sys_get_temp_dir() . '/s445-test-' . bin2hex(random_bytes(6)) . '.sock';
        $listener = new SyncPlayBridgeListener($this->socketPath, null, $monotonicClock);
        $listener->listen();
        $this->listener = $listener;

        return $listener;
    }

    /**
     * One connected-but-silent peer (connects, writes nothing, stays open).
     *
     * @return resource
     */
    private function openSilentPeer()
    {
        $peer = @stream_socket_client('unix://' . $this->socketPath, $errno, $errstr, 2.0);
        $this->assertIsResource($peer, "silent peer connect failed: {$errstr}");

        return $peer;
    }

    /**
     * A peer was refused/expired exactly when the listener closed its side:
     * a drained read returns EOF with no bytes. A tracked client stays open.
     *
     * @param resource $peer
     */
    private function assertPeerClosed($peer, string $message): void
    {
        $this->assertSame('', @fread($peer, 1), $message . ' (a tracked client survives one drained read)');
        $this->assertTrue(stream_get_meta_data($peer)['eof'], $message);
    }

    /**
     * @param list<array<string, mixed>> $sink
     */
    private function collectFrames(SyncPlayBridgeListener $listener, array &$sink): void
    {
        $listener->setApplier(static function (array $frame) use (&$sink): void {
            $sink[] = $frame;
        });
    }

    /**
     * Wait for `$expected` frames to have been applied (kernel buffering makes
     * this a formality; the bound keeps a regression from hanging the suite).
     *
     * @param list<mixed> $sink
     */
    private function waitForFrames(SyncPlayBridgeListener $listener, array $sink, int $expected, int $maxMs = 2000): void
    {
        $waited = 0;
        // The copy's count is invariant inside this loop (by-value param; the
        // applier writes the CALLER's list), so the entry condition IS the
        // per-iteration gate — phpstan 2.4.0 convicted the duplicated inner
        // arm as always-true. Poll/sleep cadence and the time bound unchanged.
        while (count($sink) < $expected && $waited < $maxMs) {
            $listener->poll();
            usleep(10_000);
            $waited += 10;
        }
    }

    public function testPublishUpsertAndDeleteCrossTheSocketAndParseCleanly(): void
    {
        $listener = $this->boundListener();
        $sink = [];
        $this->collectFrames($listener, $sink);

        $group = GroupState::deserialize([
            'id' => 'sp_transport',
            'name' => 'Transport Room',
            'members' => ['u1' => ['name' => 'One', 'connection_id' => null, 'joined_at' => 5, 'is_active' => true]],
            'host_id' => 'u1',
        ]);

        $publisher = new SyncPlayBridgePublisher($this->socketPath, 250);
        $this->assertTrue($publisher->publishUpsert($group));
        $this->assertTrue($publisher->publishDelete('sp_gone'));

        $this->waitForFrames($listener, $sink, 2);
        $this->assertCount(2, $sink);
        $this->assertSame(SyncPlayBridge::OP_GROUP_UPSERT, $sink[0]['op']);
        $this->assertSame('sp_transport', $sink[0]['group']['id']);
        $this->assertSame(SyncPlayBridge::OP_GROUP_DELETE, $sink[1]['op']);
        $this->assertSame('sp_gone', $sink[1]['group_id']);
    }

    public function testTwoFramesOnOneConnectionAreSplitOnTheNewline(): void
    {
        $listener = $this->boundListener();
        $sink = [];
        $this->collectFrames($listener, $sink);

        $bytes = SyncPlayBridge::encode(SyncPlayBridge::frame(SyncPlayBridge::OP_GROUP_DELETE, ['group_id' => 'sp_one'], 10))
            . SyncPlayBridge::encode(SyncPlayBridge::frame(SyncPlayBridge::OP_GROUP_DELETE, ['group_id' => 'sp_two'], 11));

        $client = @stream_socket_client('unix://' . $this->socketPath, $errno, $errstr, 2.0);
        $this->assertIsResource($client, "connect failed: {$errstr}");
        fwrite($client, $bytes);
        fclose($client);

        $this->waitForFrames($listener, $sink, 2);
        $this->assertSame(['sp_one', 'sp_two'], array_map(static fn (array $f): string => $f['group_id'], $sink));
    }

    public function testAFrameWithTheWrongTokenNeverReachesTheApplier(): void
    {
        $listener = $this->boundListener();
        $sink = [];
        $this->collectFrames($listener, $sink);

        $forged = (string) json_encode([
            'op' => SyncPlayBridge::OP_GROUP_DELETE,
            'bridge_version' => SyncPlayBridge::VERSION,
            'token' => 'not-the-lane-token',
            'issued_at_ms' => 5,
            'group_id' => 'sp_any',
        ]);
        $client = @stream_socket_client('unix://' . $this->socketPath, $errno, $errstr, 2.0);
        $this->assertIsResource($client, "connect failed: {$errstr}");
        fwrite($client, $forged . "\n");
        fclose($client);

        $listener->poll();
        $listener->poll();
        $this->assertSame([], $sink, 'a token-mismatch frame must be dropped at the parse gate');
    }

    public function testTheSocketFileIsOwnerOnlyAndThePublisherStillFailsFastWhenNoListenerExists(): void
    {
        $listener = $this->boundListener();
        $this->assertSame(0600, fileperms($this->socketPath) & 0777, 'the bridge socket must be owner-only');

        $orphanPath = sys_get_temp_dir() . '/s445-orphan-' . bin2hex(random_bytes(6)) . '.sock';
        $publisher = new SyncPlayBridgePublisher($orphanPath, 250);
        $started = hrtime(true);
        $this->assertFalse($publisher->publishDelete('sp_x'), 'publishing to a missing listener must report false');
        $elapsedMs = (hrtime(true) - $started) / 1_000_000.0;
        $this->assertLessThan(250.0, $elapsedMs, 'connect-to-absent-file must not spend the budget');
    }

    /**
     * The anti-hang pair that replaced the select-retry write loop (whose
     * second fwrite provably blocks under the swoole unix hook against a
     * wedged listener — measurement in docs/dev/BLOCKING_IO_EXCEPTIONS.md):
     *  - a normal frame to a listener that NEVER drains must publish true
     *    instantly (single in-kernel write), and
     *  - an oversized frame must be REFUSED instantly, never chunked.
     */
    public function testPublishAgainstAWedgedListenerIsBoundedNotBlocked(): void
    {
        $listener = $this->boundListener(); // deliberately never polled

        $publisher = new SyncPlayBridgePublisher($this->socketPath, 250);

        $group = GroupState::deserialize([
            'id' => 'sp_wedged',
            'name' => 'Wedged But Fine',
            'members' => ['u1' => ['name' => 'One', 'connection_id' => null, 'joined_at' => 1, 'is_active' => true]],
            'host_id' => 'u1',
        ]);
        $started = hrtime(true);
        $this->assertTrue($publisher->publishUpsert($group), 'a capped frame must be accepted by the kernel buffer without the listener draining');
        $this->assertLessThan(250.0, (hrtime(true) - $started) / 1_000_000.0, 'the write must not stall');

        $huge = GroupState::deserialize([
            'id' => 'sp_huge',
            'name' => str_repeat('X', SyncPlayBridge::MAX_PUBLISH_FRAME_BYTES),
            'members' => [],
            'host_id' => null,
        ]);
        $started = hrtime(true);
        $this->assertFalse($publisher->publishUpsert($huge), 'oversized frames are refused, never chunked');
        $this->assertLessThan(100.0, (hrtime(true) - $started) / 1_000_000.0, 'the refusal costs no I/O at all');
    }

    public function testListenClearsAStaleSocketFileButRefusesASecondLiveListener(): void
    {
        $path = sys_get_temp_dir() . '/s445-stale-' . bin2hex(random_bytes(6)) . '.sock';
        $this->socketPath = $path;
        // A dead worker's leftover file: plain non-socket content at the path.
        file_put_contents($path, 'stale');
        $staleListener = new SyncPlayBridgeListener($path);
        $staleListener->listen();
        $this->listener = $staleListener;
        $this->assertTrue($staleListener->isListening(), 'a stale socket file must be cleared and bound over');

        $secondListener = new SyncPlayBridgeListener($path);
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('live listener already owns');
        $secondListener->listen();
    }

    // -----------------------------------------------------------------
    // auth-016: connection cap + idle expiry (bounded, self-healing set)
    // -----------------------------------------------------------------

    /**
     * The bounds are pinned numbers, not drifting literals: the cap is sized
     * far above the honest fleet (17 workers, one-shot publishers) and the
     * horizon reaps a wedged peer well inside a minute.
     */
    public function testTheCapAndIdleHorizonAreThePinnedNumbers(): void
    {
        $this->assertSame(64, SyncPlayBridgeListener::MAX_CLIENTS);
        $this->assertSame(30, SyncPlayBridgeListener::IDLE_TIMEOUT_SECONDS);
    }

    /**
     * The 65th concurrent peer is refused at the door (closed, never tracked),
     * and capacity frees again once tracked peers close — a flood can pin the
     * set, but it can never grow it.
     */
    public function testTheSixtyFifthConcurrentPeerIsRefusedAndCapacityFreesAgain(): void
    {
        // Frozen clock: nothing here may expire on the idle horizon; only the
        // cap and EOF paths may act.
        $listener = $this->boundListener(static fn (): int => 1_000_000);
        $sink = [];
        $this->collectFrames($listener, $sink);

        $peers = [];
        for ($i = 0; $i < SyncPlayBridgeListener::MAX_CLIENTS; $i++) {
            // Accept after each connect so the kernel backlog never overflows
            // (a unix listener queues only a handful unaccepted); by the last
            // iteration every tracked slot is full.
            $peers[] = $this->openSilentPeer();
            $listener->poll();
        }

        $crowd = $this->openSilentPeer(); // 65th: the kernel completes the connect…
        $listener->poll(); // …but the listener must refuse it at the door
        $this->assertPeerClosed($crowd, 'the 65th concurrent peer must be refused, not tracked');
        fclose($crowd);

        // Two tracked peers close → their slots free on the next tick's EOF
        // detection; a late publisher then crosses the rail through a slot the
        // flood had occupied (proves the refused peer was never counted and
        // the tracked set truly shrank).
        fclose($peers[0]);
        fclose($peers[1]);
        $listener->poll();

        $late = $this->openSilentPeer();
        fwrite($late, SyncPlayBridge::encode(SyncPlayBridge::frame(
            SyncPlayBridge::OP_GROUP_DELETE,
            ['group_id' => 'sp_after_cap'],
            7
        )));
        fclose($late);

        $listener->poll();
        $this->assertCount(1, $sink, 'a healthy publish must land once a slot frees');
        $this->assertSame('sp_after_cap', $sink[0]['group_id']);

        foreach ($peers as $peer) {
            if (is_resource($peer)) {
                fclose($peer);
            }
        }
    }

    /**
     * A silent peer survives one tick short of the horizon, gets its window
     * refreshed by traffic, and is dropped by the poll tick once the silence
     * reaches it — with the slot reusable right after.
     */
    public function testASilentPeerIsDroppedOnceTheIdleHorizonPassesWithinAPollTick(): void
    {
        $now = 1_000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $listener = $this->boundListener($clock);
        $sink = [];
        $this->collectFrames($listener, $sink);

        // The advances below are LITERAL seconds (the constant-pinning test
        // above owns the number): a horizon widened away from 30 must break
        // these behavioural convictions, never silently re-scale them.
        $peer = $this->openSilentPeer();
        $listener->poll(); // accepted at t=1000

        // 29s of silence: still inside the window — must still be live.
        $now += 29;
        $listener->poll(); // tick must NOT drop it yet
        fwrite($peer, SyncPlayBridge::encode(SyncPlayBridge::frame(
            SyncPlayBridge::OP_GROUP_DELETE,
            ['group_id' => 'sp_alive_at_29s'],
            8
        )));
        $listener->poll(); // traffic consumes AND restarts the silence window
        $this->assertCount(1, $sink, 'a peer inside the horizon is fully healthy');

        // 29s more silence: still one tick short.
        $now += 29;
        $listener->poll();
        fwrite($peer, SyncPlayBridge::encode(SyncPlayBridge::frame(
            SyncPlayBridge::OP_GROUP_DELETE,
            ['group_id' => 'sp_alive_at_58s'],
            9
        )));
        $listener->poll();
        $this->assertCount(2, $sink, 'the horizon measures from the LAST byte, not from accept');

        // Exactly 30s of silence: the poll tick itself is the reaper.
        $now += 30;
        $listener->poll();
        $this->assertPeerClosed($peer, 'a peer silent for the horizon must be dropped within the poll tick');
        fclose($peer);

        // Freed slot, healthy path intact: a one-shot publisher crosses right after.
        $fresh = $this->openSilentPeer();
        fwrite($fresh, SyncPlayBridge::encode(SyncPlayBridge::frame(
            SyncPlayBridge::OP_GROUP_DELETE,
            ['group_id' => 'sp_after_idle'],
            10
        )));
        fclose($fresh);
        $listener->poll();
        $this->assertCount(3, $sink);
        $this->assertSame('sp_after_idle', $sink[2]['group_id']);
    }

    /**
     * The production venue has no poll() driver — attachToLoop must arm its
     * own sweep tick, that tick must reap silent peers without any poll()
     * call, and close() must precisely disarm the timer it armed.
     */
    public function testAttachToLoopArmsItsOwnIdleSweepTickWhichReapsAndDisarmsOnClose(): void
    {
        $now = 1_000;
        $clock = static function () use (&$now): int {
            return $now;
        };
        $listener = $this->boundListener($clock);
        $loop = new RecordingBridgeEventLoop();

        $this->assertTrue($listener->attachToLoop($loop));
        $this->assertSame(1, $loop->repeatCalls, 'attaching must arm exactly one idle sweep tick');
        $this->assertIsCallable($loop->repeatCallback);
        $this->assertLessThanOrEqual(
            SyncPlayBridgeListener::IDLE_TIMEOUT_SECONDS,
            $loop->repeatInterval,
            'the sweep must tick well inside the horizon it enforces'
        );
        // Re-attaching never double-arms (the worker calls attachToLoop once;
        // the guard keeps any future re-attach cheap).
        $this->assertTrue($listener->attachToLoop($loop));
        $this->assertSame(1, $loop->repeatCalls);

        $peer = $this->openSilentPeer();
        $listener->poll(); // venue-agnostic accept; the peer becomes tracked

        // Literal past-horizon advance (same anti-vacuity law as the poll-tick
        // test): only a sweep that honours the pinned 30s may reap at 31s.
        $now += 31;
        ($loop->repeatCallback)(); // the LOOP TICK reaps — no poll() involved
        $this->assertPeerClosed($peer, 'the armed sweep tick must expire silent peers in the loop venue');
        fclose($peer);

        $listener->close();
        $this->assertSame(1, $loop->offRepeatCalls, 'close must disarm the sweep timer it armed (precisely, by id)');
        $this->assertSame(
            [$loop->lastArmedTimerId],
            $loop->offRepeatIds,
            'the cancel must name the exact timer id the sweep armed'
        );
    }
}

/**
 * File-local double for the listener's loop surface (same co-located-doubles
 * idiom as TlsRelayConnectionTest's RecordingTlsEventLoop — the tests phpcs
 * gate allows multiple classes). Records ONLY what SyncPlayBridgeListener
 * actually touches; nothing here ever runs a real event loop.
 */
final class RecordingBridgeEventLoop implements \Workerman\Events\EventInterface
{
    public int $repeatCalls = 0;
    public int $offRepeatCalls = 0;

    /** @var float|null interval of the last armed repeat */
    public ?float $repeatInterval = null;

    /** @var callable|null the armed sweep callback */
    public $repeatCallback = null;

    public int $lastArmedTimerId = -1;

    /** @var list<int> ids cancelled via offRepeat */
    public array $offRepeatIds = [];

    #[\Override]
    public function delay(float $delay, callable $func, array $args = []): int
    {
        return 0;
    }

    #[\Override]
    public function offDelay(int $timerId): bool
    {
        return true;
    }

    #[\Override]
    public function repeat(float $interval, callable $func, array $args = []): int
    {
        $this->repeatCalls++;
        $this->repeatInterval = $interval;
        $this->repeatCallback = $func;
        // Mirror Workerman's Events\Event: first id is 0, so any sentinel
        // arithmetic in code under test is exercised honestly.
        $this->lastArmedTimerId = $this->repeatCalls - 1;

        return $this->lastArmedTimerId;
    }

    #[\Override]
    public function offRepeat(int $timerId): bool
    {
        $this->offRepeatCalls++;
        $this->offRepeatIds[] = $timerId;
        $this->repeatCallback = null;

        return true;
    }

    #[\Override]
    public function onReadable($stream, callable $func): void
    {
    }

    #[\Override]
    public function offReadable($stream): bool
    {
        return true;
    }

    #[\Override]
    public function onWritable($stream, callable $func): void
    {
    }

    #[\Override]
    public function offWritable($stream): bool
    {
        return true;
    }

    #[\Override]
    public function onSignal(int $signal, callable $func): void
    {
    }

    #[\Override]
    public function offSignal(int $signal): bool
    {
        return true;
    }

    #[\Override]
    public function deleteAllTimer(): void
    {
    }

    #[\Override]
    public function run(): void
    {
    }

    #[\Override]
    public function stop(): void
    {
    }

    #[\Override]
    public function getTimerCount(): int
    {
        return 0;
    }

    #[\Override]
    public function setErrorHandler(callable $errorHandler): void
    {
    }
}
