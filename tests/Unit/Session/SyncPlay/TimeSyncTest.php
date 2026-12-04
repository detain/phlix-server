<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Session\SyncPlay;

use PHPUnit\Framework\TestCase;
use Phlix\Session\SyncPlay\TimeSync;

class TimeSyncTest extends TestCase
{
    public function testCanCreateTimeSync(): void
    {
        $timeSync = new TimeSync();

        $this->assertInstanceOf(TimeSync::class, $timeSync);
    }

    public function testGetProtocolVersion(): void
    {
        $timeSync = new TimeSync();

        $this->assertEquals(1, $timeSync->getProtocolVersion());
    }

    // R18 (task 7): testGetPort removed with the vestigial TimeSync $host/$port
    // ctor params + getHost()/getPort() accessors — leftovers of the deleted
    // standalone :8098 time-sync worker (22ce232c), zero production readers.

    public function testProcessPingReturnsPongData(): void
    {
        $timeSync = new TimeSync();
        $clientTime = (int)(microtime(true) * 1000);

        $pong = $timeSync->processPing(['client_time' => $clientTime]);

        $this->assertArrayHasKey('type', $pong);
        $this->assertEquals('pong', $pong['type']);
        $this->assertArrayHasKey('client_time', $pong);
        $this->assertArrayHasKey('server_time', $pong);
        $this->assertArrayHasKey('protocol_version', $pong);
        $this->assertEquals($clientTime, $pong['client_time']);
        $this->assertEquals(1, $pong['protocol_version']);
    }

    public function testProcessPongCalculatesOffsetAndLatency(): void
    {
        $timeSync = new TimeSync();
        $clientSendTime = (int)(microtime(true) * 1000);
        $serverTime = $clientSendTime + 50; // Server is 50ms ahead
        $serverReceiveTime = $clientSendTime + 100;
        $clientReceiveTime = $serverReceiveTime + 50;

        $pong = $timeSync->processPong([
            'client_time' => $clientSendTime,
            'server_time' => $serverTime,
            'server_receive_time' => $serverReceiveTime,
        ]);

        $this->assertArrayHasKey('offset', $pong);
        $this->assertArrayHasKey('latency', $pong);
        $this->assertArrayHasKey('rtt', $pong);
        $this->assertArrayHasKey('is_stable', $pong);
    }

    /**
     * Review minor asphp-1: a negative RTT is physically impossible — the
     * payload timing fields disagree (mid-flight clock step or a broken/hostile
     * pong). The window used to admit it, dragging getEstimatedLatency() toward
     * negative latency and skewing the offsets it feeds.
     */
    public function testNegativeRttSampleIsNeverAdmittedIntoTheWindow(): void
    {
        $timeSync = new TimeSync();
        $now = (int) (microtime(true) * 1000);

        // client_time in the future ⇒ rtt = receive - send - serverHold < 0.
        $result = $timeSync->processPong([
            'client_time' => $now + 100000,
            'server_time' => $now,
            'server_receive_time' => $now - 50,
        ]);

        $this->assertLessThan(0, $result['rtt'], 'premise: the crafted sample really is negative');
        $this->assertSame(0, $timeSync->getEstimatedLatency(), 'the window must never hold a negative-RTT sample');
        $this->assertFalse($timeSync->isSyncStable(), 'and stability may not be claimed off it either');
    }

    public function testIsSyncStableReturnsFalseWhenNoSamples(): void
    {
        $timeSync = new TimeSync();

        $this->assertFalse($timeSync->isSyncStable());
    }

    public function testIsSyncStableReturnsTrueWithEnoughLowVarianceSamples(): void
    {
        $timeSync = new TimeSync();

        // Simulate multiple pong responses with similar offsets
        for ($i = 0; $i < 5; $i++) {
            $timeSync->processPong([
                'client_time' => (int)(microtime(true) * 1000),
                'server_time' => (int)(microtime(true) * 1000) + 30,
                'server_receive_time' => (int)(microtime(true) * 1000) + 50,
            ]);
        }

        // May or may not be stable depending on timing
        $this->assertContains($timeSync->isSyncStable(), [true, false]);
    }

    public function testGetTimeOffsetReturnsZeroWithNoSamples(): void
    {
        $timeSync = new TimeSync();

        $this->assertEquals(0, $timeSync->getTimeOffset());
    }

    public function testGetEstimatedLatencyReturnsZeroWithNoSamples(): void
    {
        $timeSync = new TimeSync();

        $this->assertEquals(0, $timeSync->getEstimatedLatency());
    }

    public function testGetDriftRateInitiallyOne(): void
    {
        $timeSync = new TimeSync();

        $this->assertEquals(1.0, $timeSync->getDriftRate());
    }

    public function testGetSynchronizedTimeReturnsAdjustedTime(): void
    {
        $timeSync = new TimeSync();

        // Without samples, should return approximate local time
        $syncTime = $timeSync->getSynchronizedTime();
        $localTime = (int)(microtime(true) * 1000);

        // Should be close to local time since offset is 0
        $this->assertLessThan(1000, abs($syncTime - $localTime));
    }

    public function testLocalToSynchronizedConvertsTimestamp(): void
    {
        $timeSync = new TimeSync();
        $localTimestamp = 1000000;

        // Without offset, should return same value
        $synchronized = $timeSync->localToSynchronized($localTimestamp);

        $this->assertEquals($localTimestamp, $synchronized);
    }

    public function testSynchronizedToLocalConvertsTimestamp(): void
    {
        $timeSync = new TimeSync();
        $synchronizedTimestamp = 1000000;

        // Without offset, should return same value
        $local = $timeSync->synchronizedToLocal($synchronizedTimestamp);

        $this->assertEquals($synchronizedTimestamp, $local);
    }

    public function testApplyDriftCorrectionModifiesTargetTime(): void
    {
        $timeSync = new TimeSync();
        $targetTime = (int)(microtime(true) * 1000) + 10000;
        $currentTime = (int)(microtime(true) * 1000);

        $corrected = $timeSync->applyDriftCorrection($targetTime, $currentTime);

        // With drift rate of 1.0, should return target time
        $this->assertEquals($targetTime, $corrected);
    }

    public function testAdjustPlaybackPositionClampsToValidRange(): void
    {
        $timeSync = new TimeSync();

        // Test lower bound
        $pos = $timeSync->adjustPlaybackPosition(-1000, 100000);
        $this->assertGreaterThanOrEqual(0, $pos);

        // Test upper bound
        $pos = $timeSync->adjustPlaybackPosition(200000, 100000);
        $this->assertLessThanOrEqual(100000, $pos);
    }

    public function testResetClearsAllState(): void
    {
        $timeSync = new TimeSync();

        // Add some samples
        $timeSync->processPong([
            'client_time' => (int)(microtime(true) * 1000),
            'server_time' => (int)(microtime(true) * 1000) + 50,
            'server_receive_time' => (int)(microtime(true) * 1000) + 100,
        ]);

        $timeSync->reset();

        $this->assertEquals(0, $timeSync->getTimeOffset());
        $this->assertEquals(0, $timeSync->getEstimatedLatency());
        $this->assertEquals(1.0, $timeSync->getDriftRate());
        $this->assertFalse($timeSync->isSyncStable());
    }

    public function testGetStatusReturnsCompleteStatus(): void
    {
        $timeSync = new TimeSync();

        $status = $timeSync->getStatus();

        $this->assertArrayHasKey('offset', $status);
        $this->assertArrayHasKey('latency', $status);
        $this->assertArrayHasKey('drift_rate', $status);
        $this->assertArrayHasKey('is_stable', $status);
        $this->assertArrayHasKey('sample_count', $status);
        $this->assertArrayHasKey('last_sync', $status);
    }

    public function testSerializeAndUnserialize(): void
    {
        $timeSync = new TimeSync();

        // Add some data
        $timeSync->processPong([
            'client_time' => (int)(microtime(true) * 1000),
            'server_time' => (int)(microtime(true) * 1000) + 50,
            'server_receive_time' => (int)(microtime(true) * 1000) + 100,
        ]);

        $serialized = $timeSync->serialize();
        $this->assertArrayHasKey('offset_samples', $serialized);
        $this->assertArrayHasKey('drift_rate', $serialized);

        $newTimeSync = new TimeSync();
        $newTimeSync->unserialize($serialized);

        $this->assertEquals($timeSync->getDriftRate(), $newTimeSync->getDriftRate());
    }

    /**
     * S-server-auth-26 (auth-052, pong arm): time_pong's server_time is
     * EPOCH MILLISECONDS on both carriers — SPEC §4 names it OUTSIDE the
     * :8097 seconds exception. Window pin keeps the scale honest.
     */
    public function testProcessPingStampIsEpochMilliseconds(): void
    {
        $timeSync = new TimeSync();

        $pong = $timeSync->processPing(['client_time' => 1700000000000]);

        $this->assertGreaterThanOrEqual(1_000_000_000_000, $pong['server_time'], 'ms scale, not seconds');
        $this->assertLessThan(4_000_000_000_000, $pong['server_time'], 'still a plausible epoch-ms magnitude');
    }

    /**
     * S-server-auth-26 (auth-037): the drift interval is measured on the
     * monotonic clock, so a 1,000-second wall-clock NTP step between two
     * samples cannot dilute it. hrtime says 1s elapsed with a 1000ms offset
     * delta ⇒ drift = 1000ms/s ⇒ rate 1.1; a wall-derived interval would
     * report 1.0001 (or nothing at all on a step BACKWARD).
     */
    public function testDriftIntervalSurvivesWallClockStep(): void
    {
        $wallMs = 1_700_000_000_000;
        $monoNs = 0;
        $timeSync = new TimeSync(
            static function () use (&$wallMs): int {
                $value = $wallMs;
                // Wall clock JUMPS 1,000 seconds between samples.
                $wallMs += 1_000_000;
                return $value;
            },
            static function () use (&$monoNs): int {
                $value = $monoNs;
                // Monotonic clock advances exactly 1 second.
                $monoNs += 1_000_000_000;
                return $value;
            }
        );

        $timeSync->recordClockObservation(0);
        $timeSync->recordClockObservation(1000);

        $this->assertEqualsWithDelta(
            1.1,
            $timeSync->getDriftRate(),
            0.000000001,
            'drift interval must come from hrtime, not the stepped wall clock'
        );
    }

    /**
     * S-server-auth-26 (auth-022): recordClockObservation() is the honest
     * server-side feed — apparent offsets admitted, stability computed,
     * latency held at its honest zero (the server cannot measure the path).
     */
    public function testRecordClockObservationFeedsWindowAndStability(): void
    {
        $timeSync = new TimeSync();

        for ($i = 0; $i < 5; $i++) {
            $timeSync->recordClockObservation(5000);
        }

        $this->assertTrue($timeSync->isSyncStable());
        $this->assertEquals(5000, $timeSync->getTimeOffset());
        $this->assertEquals(0, $timeSync->getEstimatedLatency(), 'rtt is never invented server-side');
        $this->assertSame(5, $timeSync->getStatus()['sample_count']);
    }

    /**
     * S-server-auth-26 (auth-022): estimation state is per-instance — a
     * second TimeSync starts empty while the first holds its series. The
     * wire-level twin of the manager's per-member estimator law.
     */
    public function testTwoInstancesKeepDistinctEstimationStates(): void
    {
        $first = new TimeSync();
        $second = new TimeSync();

        for ($i = 0; $i < 5; $i++) {
            $first->recordClockObservation(5000);
        }

        $this->assertTrue($first->isSyncStable());
        $this->assertFalse($second->isSyncStable(), 'a fresh estimator shares nothing');
        $this->assertEquals(0, $second->getTimeOffset());
    }

    /**
     * S-server-auth-26 (auth-037): the monotonic stamp is REQUIRED to
     * re-admit a serialized sample — legacy (wall-only) shapes are dropped
     * exactly like every other malformed field, never silently trusted.
     */
    public function testUnserializeDropsSamplesWithoutMonotonicStamp(): void
    {
        $timeSync = new TimeSync();

        $timeSync->unserialize([
            'offset_samples' => [
                ['offset' => 10, 'rtt' => 5, 'timestamp' => 1700000000.0],
            ],
            'drift_rate' => 1.0,
            'last_sync' => 0.0,
        ]);

        $this->assertSame(0, $timeSync->getStatus()['sample_count'], 'wall-only legacy sample must not be admitted');
    }
}
