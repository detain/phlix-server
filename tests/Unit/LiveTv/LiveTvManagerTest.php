<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\LiveTv;

use PHPUnit\Framework\TestCase;
use Phlix\LiveTv\ChannelManager;
use Phlix\LiveTv\GuideManager;
use Phlix\LiveTv\LiveTvManager;
use Phlix\LiveTv\Recorder;
use Phlix\LiveTv\Tuners\HdHomeRun\HdHomeRunDiscovery;
use Phlix\LiveTv\Tuners\HdHomeRun\HdHomeRunApiClient;
use Phlix\LiveTv\Tuners\HdHomeRun\HdHomeRunTunerDriver;
use Phlix\LiveTv\Tuners\HdHomeRun\HdHomeRunDevice;
use Phlix\LiveTv\Tuners\TunerDriverInterface;
use Phlix\Common\Logger\StructuredLogger;
use PHPUnit\Framework\MockObject\MockObject;
use Workerman\MySQL\Connection;

class LiveTvManagerTest extends TestCase
{
    private LiveTvManager $manager;
    /** @var Connection&MockObject */
    private $mockDb;
    /** @var ChannelManager&MockObject */
    private $mockChannelManager;
    /** @var GuideManager&MockObject */
    private $mockGuideManager;
    /** @var Recorder&MockObject */
    private $mockRecorder;
    /** @var StructuredLogger&MockObject */
    private $mockLogger;
    private TunerDriverInterface $tunerDriver;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->mockDb = $this->createMock(\Workerman\MySQL\Connection::class);
        $this->mockChannelManager = $this->createMock(ChannelManager::class);
        $this->mockGuideManager = $this->createMock(GuideManager::class);
        $this->mockRecorder = $this->createMock(Recorder::class);
        $this->mockLogger = $this->createMock(StructuredLogger::class);

        // Create real HDHomeRun driver for testing
        $discovery = new HdHomeRunDiscovery(null, 1);
        $apiClient = new HdHomeRunApiClient('http://127.0.0.1');
        $this->tunerDriver = new HdHomeRunTunerDriver($discovery, $apiClient, null);

        $this->manager = new LiveTvManager(
            $this->mockDb,
            $this->mockChannelManager,
            $this->mockGuideManager,
            $this->mockRecorder,
            $this->tunerDriver,
            $this->mockLogger
        );
    }

    public function testCanCreateLiveTvManager(): void
    {
        $this->assertInstanceOf(LiveTvManager::class, $this->manager);
    }

    public function testGetTunerReturnsNullForNonexistent(): void
    {
        $tuner = $this->manager->getTuner('nonexistent_tuner');
        $this->assertNull($tuner);
    }

    public function testGetTunersReturnsArray(): void
    {
        $tuners = $this->manager->getTuners();
        $this->assertEmpty($tuners);
    }

    public function testTuneToChannelThrowsOnNonexistentChannel(): void
    {
        $this->mockChannelManager->method('getChannel')
            ->willReturn(null);

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Channel not found');

        $this->manager->tuneToChannel('nonexistent_channel');
    }

    public function testTuneToChannelThrowsWhenNoTunerAvailable(): void
    {
        $this->mockChannelManager->method('getChannel')
            ->willReturn(['id' => 'channel_1', 'name' => 'Test Channel']);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No available tuner');

        $this->manager->tuneToChannel('channel_1');
    }

    public function testGetTuneRequestReturnsNullForNonexistent(): void
    {
        $request = $this->manager->getTuneRequest('nonexistent_request');
        $this->assertNull($request);
    }

    public function testGetActiveTuneRequestsReturnsArray(): void
    {
        $requests = $this->manager->getActiveTuneRequests();
        $this->assertEmpty($requests);
    }

    public function testStopTuningDoesNotThrow(): void
    {
        // Should not throw even for non-existent tune request
        $this->manager->stopTuning('nonexistent_request');
        $this->assertEmpty($this->manager->getActiveTuneRequests());
    }

    public function testGetChannelManagerReturnsChannelManager(): void
    {
        $channelManager = $this->manager->getChannelManager();
        $this->assertSame($this->mockChannelManager, $channelManager);
    }

    public function testGetGuideManagerReturnsGuideManager(): void
    {
        $guideManager = $this->manager->getGuideManager();
        $this->assertSame($this->mockGuideManager, $guideManager);
    }

    public function testGetRecorderReturnsRecorder(): void
    {
        $recorder = $this->manager->getRecorder();
        $this->assertSame($this->mockRecorder, $recorder);
    }

    public function testTunerStatusConstants(): void
    {
        $this->assertEquals('idle', LiveTvManager::TUNER_STATUS_IDLE);
        $this->assertEquals('scanning', LiveTvManager::TUNER_STATUS_SCANNING);
        $this->assertEquals('tuning', LiveTvManager::TUNER_STATUS_TUNING);
        $this->assertEquals('streaming', LiveTvManager::TUNER_STATUS_STREAMING);
        $this->assertEquals('error', LiveTvManager::TUNER_STATUS_ERROR);
    }

    public function testTunerTypeConstants(): void
    {
        $this->assertEquals('dvb_t', LiveTvManager::TUNER_TYPE_DVB_T);
        $this->assertEquals('dvb_s', LiveTvManager::TUNER_TYPE_DVB_S);
        $this->assertEquals('dvb_c', LiveTvManager::TUNER_TYPE_DVB_C);
        $this->assertEquals('atsc', LiveTvManager::TUNER_TYPE_ATSC);
        $this->assertEquals('hdhomerun', LiveTvManager::TUNER_TYPE_HDHOMERUN);
    }

    /**
     * Seed the private tuner cache with one entry and return it.
     *
     * @param array<string, mixed> $entry
     */
    private function seedTunerCache(array $entry): void
    {
        // Declaring-class form: the object-form constructor does not resolve
        // a parent's private property for fake-clock subclasses.
        $cache = new \ReflectionProperty(LiveTvManager::class, 'tuners');
        $cache->setValue($this->manager, [$entry['id'] => $entry]);
    }

    public function testUpdateTunerWritesAllowedColumnsAndSyncsCacheName(): void
    {
        // M11 (srphp major 5): the tuner-table mutation semantics live in the
        // manager — this is the domain test the inline-controller SQL made
        // impossible. One UPDATE over the allow-list, cache re-flavoured for
        // the re-read, and NO shape change to the cached tuner object.
        $this->seedTunerCache([
            'id' => 'hdhr_1',
            'name' => 'HDHomeRun (1234)',
            'type' => 'hdhomerun',
            'status' => 'idle',
        ]);

        $this->mockDb->expects($this->once())
            ->method('query')
            ->with(
                $this->stringContains(
                    'UPDATE livetv_tuners SET name = ?, enabled = ?, '
                    . 'updated_at = NOW() WHERE tuner_id = ?'
                ),
                $this->equalTo(['Living Room', 1, 'hdhr_1'])
            )
            ->willReturn(1);

        // @psalm-suppress InvalidArgument: the extra 'evil' key is DELIBERATE —
        // this probe proves the historical allow-list ignores unknown fields.
        // The strict param shape is exactly what makes the literal a shape
        // violation; the suppression documents that the mismatch is the test
        // (same pattern as AuthMethodPolicyTest's malformed-union pin).
        /** @psalm-suppress InvalidArgument */
        $this->assertTrue($this->manager->updateTuner('hdhr_1', [
            'name' => 'Living Room',
            'enabled' => true,
            'evil' => 'DROP TABLE',
        ]));

        $tuner = $this->manager->getTuner('hdhr_1');
        $this->assertIsArray($tuner);
        $this->assertSame('Living Room', $tuner['name']);
        // The served tuner object must not gain keys the endpoint never had.
        $this->assertArrayNotHasKey('enabled', $tuner);
    }

    public function testUpdateTunerWithNothingWritableSkipsTheQuery(): void
    {
        // Historical allow-list kept exactly: a mistyped name and an explicit
        // null enabled (isset semantics) write nothing — and issue no query.
        $this->seedTunerCache(['id' => 'hdhr_1', 'name' => 'Old', 'type' => 'hdhomerun']);

        $this->mockDb->expects($this->never())->method('query');

        $this->assertFalse($this->manager->updateTuner('hdhr_1', [
            'name' => 12345,
            'enabled' => null,
        ]));
        $this->assertFalse($this->manager->updateTuner('hdhr_1', []));

        $tuner = $this->manager->getTuner('hdhr_1');
        $this->assertIsArray($tuner);
        $this->assertSame('Old', $tuner['name']);
    }

    public function testDeleteTunerRemovesRowAndCacheEntry(): void
    {
        $this->seedTunerCache(['id' => 'iptv_x', 'name' => 'IPTV', 'type' => 'iptv']);

        $this->mockDb->expects($this->once())
            ->method('query')
            ->with(
                $this->stringContains('DELETE FROM livetv_tuners WHERE tuner_id = ?'),
                $this->equalTo(['iptv_x'])
            )
            ->willReturn(1);

        $this->manager->deleteTuner('iptv_x');

        $this->assertNull($this->manager->getTuner('iptv_x'));
    }

    /**
     * phlix-server-stream-037: the 'Tuned to channel' line must log the scrubbed
     * provider URL (query tokens redacted) while the player-facing tune payload
     * keeps the working, unscrubbed URL — the scrub is log-only by contract.
     */
    public function testTuneToChannelLogsScrubbedStreamUrlButReturnsRawPayload(): void
    {
        $device = new HdHomeRunDevice('dev1', '10.0.0.1', 1, 'http://10.0.0.1/lineup.json');
        $driver = $this->createMock(HdHomeRunTunerDriver::class);
        $driver->method('getStreamUrl')
            ->willReturn('http://provider.example/live/1.ts?token=SUPERSECRETTOKEN');

        $this->manager = new LiveTvManager(
            $this->mockDb,
            $this->mockChannelManager,
            $this->mockGuideManager,
            $this->mockRecorder,
            $driver,
            $this->mockLogger
        );

        $this->mockChannelManager->method('getChannel')
            ->willReturn(['id' => 'ch1', 'name' => 'One', 'number' => '7']);

        $this->seedTunerCache([
            'id' => 'hdhr_t1',
            'name' => 'HDHomeRun (dev1)',
            'type' => 'hdhomerun',
            'status' => 'idle',
            'tunerDevice' => $device,
        ]);

        /** @var list<array<string, mixed>> $logged */
        $logged = [];
        $this->mockLogger->method('info')
            ->willReturnCallback(
                /** @param array<string, mixed> $context */
                static function (string|\Stringable $message, array $context = []) use (&$logged): void {
                    $logged[] = $context;
                }
            );

        $result = $this->manager->tuneToChannel('ch1');

        self::assertCount(1, $logged, 'tuneToChannel logs exactly one info line');
        self::assertSame(
            'http://provider.example/live/1.ts?token=[redacted]',
            $logged[0]['stream_url'],
            'the logged URL must have its provider token redacted'
        );
        self::assertStringNotContainsString(
            'SUPERSECRETTOKEN',
            json_encode($logged[0], JSON_THROW_ON_ERROR)
        );
        self::assertSame(
            'http://provider.example/live/1.ts?token=SUPERSECRETTOKEN',
            $result['stream_url'],
            'the player-facing tune payload keeps the working URL'
        );
    }

    // ------------------------------------------------------------------
    // phlix-server-stream-015 — probe auto-release.
    //
    // The admin test-tune (streamChannel) is the sole tune producer and has
    // no later stopTuning() caller since the relay island was deleted
    // (S-server-stream-10), so an untimed probe used to pin its tuner
    // 'streaming' for the life of the worker. tuneToChannel can now arm a
    // deadline; these pins drive the unixTime() seam with a fake clock
    // (ComskipRunner::monotonicNanos precedent).
    // ------------------------------------------------------------------

    /**
     * Fake-clock manager on the shared mocks: one idle HDHomeRun tuner seeded,
     * channel 'ch1' resolvable, clock starting at 1000.
     */
    private function makeFakeClockManager(): FakeClockLiveTvManager
    {
        $device = new HdHomeRunDevice('dev1', '10.0.0.1', 1, 'http://10.0.0.1/lineup.json');
        $driver = $this->createMock(HdHomeRunTunerDriver::class);
        $driver->method('getStreamUrl')
            ->willReturn('http://provider.example/live/1.ts');

        $manager = new FakeClockLiveTvManager(
            $this->mockDb,
            $this->mockChannelManager,
            $this->mockGuideManager,
            $this->mockRecorder,
            $driver,
            $this->mockLogger
        );
        $manager->now = 1000;

        // Re-point the shared helpers (seedTunerCache) at this manager.
        $this->manager = $manager;

        $this->mockChannelManager->method('getChannel')
            ->willReturn(['id' => 'ch1', 'name' => 'One', 'number' => '7']);

        $this->seedTunerCache([
            'id' => 'hdhr_t1',
            'name' => 'HDHomeRun (dev1)',
            'type' => 'hdhomerun',
            'status' => 'idle',
            'tunerDevice' => $device,
        ]);

        return $manager;
    }

    /**
     * Record every tuner-table write issued through the mocked connection.
     *
     * @param list<array{0:string,1:mixed}> $writes
     */
    private function captureDbWrites(array &$writes): void
    {
        $writes = [];
        $this->mockDb->method('query')
            ->willReturnCallback(
                static function ($sql = '', $params = null) use (&$writes) {
                    $writes[] = [(string) $sql, $params];

                    return 1;
                }
            );
    }

    public function testArmedProbeTuneAutoReleasesAfterDeadlineAndReturnsTunerToIdle(): void
    {
        /** @var list<array{0:string,1:mixed}> $writes */
        $writes = [];
        $this->captureDbWrites($writes);

        /** @var list<string> $logged */
        $logged = [];
        $this->mockLogger->method('info')
            ->willReturnCallback(
                static function (string|\Stringable $message, array $context = []) use (&$logged): void {
                    $logged[] = (string) $message;
                }
            );

        $manager = $this->makeFakeClockManager();
        $result = $manager->tuneToChannel('ch1', null, LiveTvManager::PROBE_TUNE_TTL_SECONDS);

        self::assertSame(1000, $result['started_at']);
        self::assertSame(
            1000 + LiveTvManager::PROBE_TUNE_TTL_SECONDS,
            $result['expires_at'],
            'the probe arms its auto-release deadline'
        );

        $tuner = $manager->getTuner('hdhr_t1');
        self::assertIsArray($tuner);
        self::assertSame('streaming', $tuner['status'], 'the probe holds the tuner inside its window');

        $manager->now = 1059;
        self::assertSame(0, $manager->releaseExpiredTunes(), 'not yet due — nothing releases');
        self::assertCount(1, $manager->getActiveTuneRequests());

        $manager->now = 1060;
        self::assertSame(1, $manager->releaseExpiredTunes(), 'at the deadline the probe is released');
        self::assertSame(0, $manager->releaseExpiredTunes(), 'release is idempotent');

        $last = end($writes);
        self::assertIsArray($last);
        self::assertStringContainsString('UPDATE livetv_tuners SET status = ?', $last[0]);
        self::assertSame(['idle', 'hdhr_t1'], $last[1], 'the DB row is written back to idle');

        $tuner = $manager->getTuner('hdhr_t1');
        self::assertIsArray($tuner);
        self::assertSame('idle', $tuner['status'], 'the worker cache agrees with the DB row');
        self::assertNull($manager->getTuneRequest($result['id']));
        self::assertSame(
            ['Tuned to channel', 'Stopped tuning'],
            $logged,
            'auto-release runs through stopTuning — same release path and log line as the manual one'
        );
    }

    public function testUnarmedTuneIsNeverAutoReleased(): void
    {
        $manager = $this->makeFakeClockManager();
        $result = $manager->tuneToChannel('ch1');

        self::assertNull($result['expires_at'], 'a tune without a deadline stays unarmed');

        $manager->now = 1000 + LiveTvManager::PROBE_TUNE_TTL_SECONDS * 100;
        self::assertSame(0, $manager->releaseExpiredTunes());
        self::assertNotNull($manager->getTuneRequest($result['id']));

        $tuner = $manager->getTuner('hdhr_t1');
        self::assertIsArray($tuner);
        self::assertSame('streaming', $tuner['status']);
    }

    public function testExpiredProbeIsSweptOnEntrySoTheNextProbeReclaimsTheTuner(): void
    {
        $manager = $this->makeFakeClockManager();
        $first = $manager->tuneToChannel('ch1', null, LiveTvManager::PROBE_TUNE_TTL_SECONDS);

        $manager->now = 1060;
        $second = $manager->tuneToChannel('ch1', null, LiveTvManager::PROBE_TUNE_TTL_SECONDS);

        self::assertNotSame($first['id'], $second['id']);
        self::assertCount(
            1,
            $manager->getActiveTuneRequests(),
            'the entry sweep retired the expired probe; only the fresh one remains'
        );
        self::assertNull($manager->getTuneRequest($first['id']));

        $tuner = $manager->getTuner('hdhr_t1');
        self::assertIsArray($tuner);
        self::assertSame('streaming', $tuner['status'], 'the reclaimed tuner serves the new probe');
    }

    public function testInWindowProbeTuneStillHoldsTheTunerAgainstASecondProbe(): void
    {
        $manager = $this->makeFakeClockManager();
        $manager->tuneToChannel('ch1', null, LiveTvManager::PROBE_TUNE_TTL_SECONDS);

        $manager->now = 1059;
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No available tuner');

        $manager->tuneToChannel('ch1', null, LiveTvManager::PROBE_TUNE_TTL_SECONDS);
    }
}
