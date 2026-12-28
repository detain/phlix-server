<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Transcoding;

use Phlix\Media\Transcoding\FfmpegRunner;
use Phlix\Media\Transcoding\SegmentProcessRegistry;
use Phlix\Media\Transcoding\TranscodeManager;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use ReflectionProperty;
use Workerman\MySQL\Connection;

/**
 * Finding 3. A failed Workerman `Timer::add()` must not latch the watchdog. The timer id stays
 * null, so the next `watchdogTick()` (run on every launch decision) tries again. The old code set
 * the id to 0 and never retried.
 *
 * Outside a Workerman runtime `Timer::add()` throws, which is the failure this test exercises.
 */
final class TranscodeManagerWatchdogArmTest extends TestCase
{
    private string $segmentDir;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->segmentDir = sys_get_temp_dir() . '/phlix_tmwarm_' . uniqid('', true);
        mkdir($this->segmentDir, 0o755, true);
    }

    #[\Override]
    protected function tearDown(): void
    {
        @rmdir($this->segmentDir);
        parent::tearDown();
    }

    private function manager(): TranscodeManager
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);
        $ffmpeg = $this->createMock(FfmpegRunner::class);
        $ffmpeg->method('getTranscodeTimeout')->willReturn(7200);

        return new TranscodeManager(
            $db,
            $ffmpeg,
            $this->segmentDir,
            null,
            6,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
            null,
        );
    }

    public function testAFailedTimerArmIsNotLatchedSoTheNextTickRetries(): void
    {
        $manager = $this->manager();
        $manager->setSegmentProcessRegistry(new SegmentProcessRegistry());

        $tick = new ReflectionMethod(TranscodeManager::class, 'watchdogTick');
        $timerId = new ReflectionProperty(TranscodeManager::class, 'watchdogTimerId');

        // The premise "outside a Workerman runtime" is not guaranteed by the
        // randomised order: a sibling test that leaves Timer::$event armed or a
        // Worker registered makes Timer::add() SUCCEED here (observed
        // 2026-12-28, PHP 8.5 wave full legs: "Failed asserting that 95 is
        // null" — and 277 on the 8.3 leg), so the failed-arm contract never
        // runs. Snapshot-and-zero the two statics for the duration, restore in
        // finally — the same RokuEcpClientDeferredPlayTest cure. [PHP 8.5 wave]
        $eventProp = new ReflectionProperty(\Workerman\Timer::class, 'event');
        $workersProp = new ReflectionProperty(\Workerman\Worker::class, 'workers');
        $savedEvent = $eventProp->getValue();
        $savedWorkers = $workersProp->getValue();
        $eventProp->setValue(null, null);
        $workersProp->setValue(null, []);

        try {
            $tick->invoke($manager);
            self::assertNull($timerId->getValue($manager), 'a failed arm must not latch the 0 sentinel');

            $tick->invoke($manager);
            self::assertNull($timerId->getValue($manager), 'the next tick retries, and still fails outside Workerman');
        } finally {
            $eventProp->setValue(null, $savedEvent);
            $workersProp->setValue(null, $savedWorkers);
        }
    }

    /**
     * Finding 4(b). The success path, through the timer-add seam. A successful add stores the id,
     * and the next tick arms no second timer.
     */
    public function testASuccessfulTimerArmStoresTheIdAndNeverArmsASecondTimer(): void
    {
        $manager = $this->manager();
        $manager->setSegmentProcessRegistry(new SegmentProcessRegistry());
        $armed = [];
        $manager->setWatchdogTimerAdd(static function (float $seconds, callable $callback) use (&$armed): int {
            $armed[] = $seconds;

            return 4242;
        });

        $tick = new ReflectionMethod(TranscodeManager::class, 'watchdogTick');
        $timerId = new ReflectionProperty(TranscodeManager::class, 'watchdogTimerId');

        $tick->invoke($manager);
        self::assertSame(4242, $timerId->getValue($manager), 'a successful arm stores the timer id');
        self::assertCount(1, $armed, 'one timer is armed');

        $tick->invoke($manager);
        self::assertSame(4242, $timerId->getValue($manager), 'the stored id is kept');
        self::assertCount(1, $armed, 'the next tick arms no second timer');
    }
}
