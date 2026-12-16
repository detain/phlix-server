<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\LiveTv;

use PHPUnit\Framework\TestCase;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\LiveTv\Dto\ResultSet;
use Phlix\LiveTv\Recorder;
use Phlix\LiveTv\TimeShift\DbTimeShiftSessionStore;
use Workerman\MySQL\Connection;

/**
 * S-server-stream-02 tests for the two halves of the truncated-capture fix:
 *
 *   - A capture whose process is already DEAD at stop time is finalised
 *     INTERRUPTED with an error message, never silently COMPLETED (live
 *     stopRecording path and the orphan-reconcile safety-net path).
 *   - The `timeout` wrapper window around a scheduled capture is derived
 *     from the capture's own programme slot (end + post-padding + margin),
 *     so multi-hour recordings outlive the old flat 7200 s ceiling; spawns
 *     without a scheduled window keep the config backstop byte-for-byte.
 *
 * All signal paths run through protected test seams (isPidAlive /
 * signalRecording / readProcessCmdline / launchDetached) — no real process
 * is ever inspected beyond provably-dead pids, and none is ever signalled.
 *
 * @since S-server-stream-02
 */
final class RecorderInterruptedCaptureTest extends TestCase
{
    /**
     * @param array<int, array<string, mixed>> $rows
     */
    private static function fakeResult(array $rows): ResultSet
    {
        return new class ($rows) extends ResultSet {
            /** @var array<int, array<string, mixed>> */
            private array $rows;

            /** @param array<int, array<string, mixed>> $rows */
            public function __construct(array $rows)
            {
                $this->rows = array_values($rows);
                $this->num_rows = count($rows);
            }

            /** @return array<string, mixed>|false */
            #[\Override]
            public function fetch(): array|false
            {
                if (empty($this->rows)) {
                    return false;
                }
                return array_shift($this->rows);
            }
        };
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function recordingRow(array $overrides = []): array
    {
        return array_merge([
            'recording_id'         => 'rec-1',
            'channel_id'           => 'ch-1',
            'program_id'           => null,
            'user_id'              => null,
            'title'                => 'Test Show',
            'description'          => null,
            'start_time'           => time() - 3600,
            'end_time'             => time() - 1800,
            'priority'             => Recorder::PRIORITY_NORMAL,
            'quality'              => 'default',
            'storage_path'         => '/tmp/recordings/rec-1.ts',
            'storage_size'         => 0,
            'status'               => Recorder::STATUS_RECORDING,
            'pid'                  => null,
            'error_message'        => null,
            'series_rule_id'       => null,
            'duplicate_group'      => null,
            'pre_padding_seconds'  => 60,
            'post_padding_seconds' => 60,
            'created_at'           => '2024-01-01 00:00:00',
            'updated_at'           => '2024-01-01 00:00:00',
        ], $overrides);
    }

    /**
     * Recorder double: scripted liveness answers, sinked signals, captured
     * launches. Never touches a real process group.
     *
     * @param list<bool> $livenessSequence answers consumed in call order;
     *                                     exhausted => false (dead)
     */
    private function doubleRecorder(
        Connection $db,
        StructuredLogger $logger,
        array $livenessSequence,
        array &$launchCalls = [],
        ?string $cmdline = null,
    ): Recorder {
        return new class ($db, new DbTimeShiftSessionStore($db), '/tmp/phlix-nonexistent-recordings', 0, $logger, $livenessSequence, $launchCalls, $cmdline) extends Recorder {
            /** @param list<bool> $livenessSequence */
            public function __construct(
                Connection $db,
                DbTimeShiftSessionStore $store,
                string $storagePath,
                int $maxBytes,
                StructuredLogger $logger,
                private array $livenessSequence,
                private array &$launchCalls,
                private ?string $cmdline,
            ) {
                parent::__construct($db, $store, $storagePath, $maxBytes, $logger);
            }

            #[\Override]
            protected function isPidAlive(int $pid): bool
            {
                return array_shift($this->livenessSequence) ?? false;
            }

            #[\Override]
            protected function signalRecording(int $pid, int $signal, string $shellKill): void
            {
                // Sink: unit tests must never signal anything real.
            }

            #[\Override]
            protected function readProcessCmdline(int $pid): ?string
            {
                return $this->cmdline;
            }

            #[\Override]
            protected function launchDetached(string $ffmpegCmd, string $logFile, ?int $wrapperTimeoutSeconds = null): int
            {
                $this->launchCalls = [...$this->launchCalls, [$ffmpegCmd, $logFile, $wrapperTimeoutSeconds]];
                return 424_242;
            }
        };
    }

    /**
     * Seed an in-memory active capture with the given pid (mirrors what
     * startRecording leaves behind).
     */
    private function seedActive(Recorder $recorder, string $recordingId, int $pid): void
    {
        $active = new \ReflectionProperty(Recorder::class, 'activeRecordings');
        $active->setValue($recorder, [
            $recordingId => [
                'id'            => $recordingId,
                'started_at'    => time(),
                'started_at_ns' => hrtime(true),
                'channel_id'    => 'ch-1',
                'stream_url'    => '',
                'pid'           => $pid,
            ],
        ]);
    }

    /**
     * @param \PHPUnit\Framework\MockObject\MockObject&Connection $db
     * @param list<array{sql:string,params:array<int,mixed>}>    $calls
     */
    private function captureUpdates($db, array $row, array &$calls): void
    {
        $db->method('query')->willReturnCallback(
            static function (string $sql, array $params = []) use (&$calls, $row) {
                $calls[] = ['sql' => $sql, 'params' => $params];
                if (stripos($sql, 'SELECT') === 0) {
                    return RecorderInterruptedCaptureTest::fakeResult([$row]);
                }
                return 1;
            }
        );
    }

    /**
     * LIVE stop path: capture process already gone (wrapper kill / crash) ⇒
     * INTERRUPTED with an error message, still firing the housekeeping
     * callbacks exactly like the FAILED precedent.
     */
    public function testStopRecordingWithDeadProcessMarksInterrupted(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);
        $launchCalls = [];
        $recorder = $this->doubleRecorder($db, $logger, [false], $launchCalls);

        $calls = [];
        $this->captureUpdates(
            $db,
            $this->recordingRow(['recording_id' => 'rec-dead', 'pid' => 2_000_000_001]),
            $calls
        );
        $this->seedActive($recorder, 'rec-dead', 2_000_000_001);

        $stopped = [];
        $completed = [];
        $recorder->onStop(function (string $id) use (&$stopped): void {
            $stopped[] = $id;
        });
        $recorder->onComplete(function (string $id, string $path) use (&$completed): void {
            $completed[] = $id;
        });

        $this->assertTrue($recorder->stopRecording('rec-dead'));

        $updates = array_values(array_filter($calls, static fn (array $c): bool => stripos($c['sql'], 'UPDATE') === 0));
        $this->assertCount(1, $updates);
        $this->assertContains(
            Recorder::STATUS_INTERRUPTED,
            $updates[0]['params'],
            'a capture that died before its stop is finalised INTERRUPTED, not COMPLETED'
        );
        $this->assertNotContains(
            Recorder::STATUS_COMPLETED,
            $updates[0]['params'],
            'the silent-success flip is gone'
        );
        $this->assertContains(
            'Capture process exited before the scheduled stop',
            $updates[0]['params'],
            'the truncation reason is persisted in error_message'
        );
        $this->assertSame(['rec-dead'], $stopped, 'onStop still fires (housekeeping)');
        $this->assertSame(['rec-dead'], $completed, 'onComplete still fires (FAILED precedent)');
    }

    /**
     * LIVE stop path, healthy capture: pid alive at the pre-terminate probe ⇒
     * legacy COMPLETED flip, error_message explicitly cleared to NULL.
     */
    public function testStopRecordingWithLiveProcessStillCompletes(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);
        // probe (alive) → terminate-grace exit (dead after our own TERM).
        $launchCalls = [];
        $recorder = $this->doubleRecorder($db, $logger, [true, false], $launchCalls);

        $calls = [];
        $this->captureUpdates(
            $db,
            $this->recordingRow(['recording_id' => 'rec-alive', 'pid' => 2_000_000_003]),
            $calls
        );
        $this->seedActive($recorder, 'rec-alive', 2_000_000_003);

        $this->assertTrue($recorder->stopRecording('rec-alive'));

        $updates = array_values(array_filter($calls, static fn (array $c): bool => stripos($c['sql'], 'UPDATE') === 0));
        $this->assertCount(1, $updates);
        $this->assertContains(
            Recorder::STATUS_COMPLETED,
            $updates[0]['params'],
            'a normally-stopped capture keeps the completed flip'
        );
        $this->assertSame(
            null,
            $updates[0]['params'][3],
            'error_message stays NULL for a clean completion'
        );
    }

    /**
     * SAFETY-NET reconcile, orphan whose pid is verifiably ours and alive ⇒
     * COMPLETED (probe-before-terminate sees life; identity gate unchanged).
     */
    public function testReconcileWithAliveProcessCompletes(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);
        $launchCalls = [];
        $recorder = $this->doubleRecorder(
            $db,
            $logger,
            // completion probe T → terminateStoredRecordingProcess liveness T
            // → our own TERM sink leaves it dead for the grace loop F.
            [true, true, false],
            $launchCalls,
            "/usr/bin/ffmpeg\0-i\0src\0-rec-alive.ts\0"
        );

        $calls = [];
        $this->captureUpdates(
            $db,
            $this->recordingRow([
                'recording_id' => 'rec-alive',
                'status'       => Recorder::STATUS_RECORDING,
                'end_time'     => time() - 3600,
                'pid'          => 2_000_000_003,
            ]),
            $calls
        );

        $this->assertTrue($recorder->endRecording('rec-alive'));

        $updates = array_values(array_filter($calls, static fn (array $c): bool => stripos($c['sql'], 'UPDATE') === 0));
        $this->assertCount(1, $updates, 'exactly one UPDATE (the completion CAS)');
        $this->assertContains(
            Recorder::STATUS_COMPLETED,
            $updates[0]['params'],
            'alive reconciled capture completes'
        );
    }

    /**
     * SCHEDULE-DERIVED WRAPPER: a 3-hour programme (padding included) gets a
     * timeout window of at least its own length plus margin — comfortably
     * beyond the old flat 7200 s ceiling that SIGTERM'd it mid-flight.
     */
    public function testLaunchWrapperWindowDerivesFromSchedule(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);
        $launchCalls = [];
        $recorder = $this->doubleRecorder($db, $logger, [true], $launchCalls);

        $start = time() + 1;
        $row = $this->recordingRow([
            'recording_id'         => 'rec-long',
            'status'               => Recorder::STATUS_SCHEDULED,
            'start_time'           => $start,
            'end_time'             => $start + 10_800, // three hours
            'pre_padding_seconds'  => 120,
            'post_padding_seconds' => 180,
        ]);
        $db->method('query')->willReturnCallback(
            function (string $sql, array $params = []) use ($row) {
                if (stripos($sql, 'SELECT') === 0) {
                    return $this->fakeResult([$row]);
                }
                return 1;
            }
        );

        $this->assertTrue($recorder->startRecording('rec-long', 'http://203.0.113.9:8080/s.ts'));
        $this->assertCount(1, $launchCalls, 'exactly one launch for this capture');

        $window = $launchCalls[0][2];
        $this->assertIsInt($window);
        // program length + post padding + 300 s margin, less a second of drift.
        $this->assertGreaterThanOrEqual(
            10_800 + 180 + 300 - 2,
            $window,
            'the wrapper window is derived from the programme slot, never shorter than it'
        );
        $this->assertGreaterThan(
            7_200,
            $window,
            'a three-hour capture is no longer killed by the old flat ceiling'
        );
    }

    /**
     * WINDOWLESS SPAWN (end_time = 0): the legacy posture is untouched — the
     * wrapper seconds are exactly the effective config backstop.
     */
    public function testWindowlessSpawnKeepsConfigBackstop(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);
        $launchCalls = [];
        $recorder = $this->doubleRecorder($db, $logger, [true], $launchCalls);

        $row = $this->recordingRow([
            'recording_id' => 'rec-open',
            'status'       => Recorder::STATUS_SCHEDULED,
            'end_time'     => 0,
        ]);
        $db->method('query')->willReturnCallback(
            function (string $sql, array $params = []) use ($row) {
                if (stripos($sql, 'SELECT') === 0) {
                    return $this->fakeResult([$row]);
                }
                return 1;
            }
        );

        $this->assertTrue($recorder->startRecording('rec-open', 'http://203.0.113.9:8080/s.ts'));
        $this->assertCount(1, $launchCalls);

        $configBackstop = \Phlix\Config\EffectiveConfig::file('ffmpeg')['transcode_timeout'] ?? null;
        $expected = is_int($configBackstop)
            ? $configBackstop
            : (is_string($configBackstop) && is_numeric($configBackstop) ? (int) $configBackstop : 0);

        $this->assertSame(
            $expected,
            $launchCalls[0][2],
            'spawns with no scheduled window keep the config transcode_timeout backstop'
        );
    }
}
