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
 * [S-server-stream-22] Regression pins for the Monotonic Time law on the
 * Recorder: measured intervals (stop duration, terminate-grace deadline) run
 * on hrtime(), never wall time(). A backward NTP/DST/clock-step used to make
 * a live recording report a negative duration, and could skip the SIGKILL
 * escalation or fire it early.
 *
 * The DB end_time column KEEPS wall-clock time() on purpose — that is stored
 * schedule posture, not a measured interval — pinned below.
 *
 * @since S-server-stream-22
 */
final class RecorderMonotonicClockTest extends TestCase
{
    /**
     * Build a fake query-result object compatible with the Recorder's RowQuery
     * cursor contract (num_rows + fetch()).
     *
     * @param array<int, array<string, mixed>> $rows
     */
    private function fakeResult(array $rows): ResultSet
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
     * Build a recording row matching the livetv_recordings schema.
     *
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
     * Seed the Recorder's private in-memory active recording with an explicit
     * monotonic age (seconds), bypassing startRecording()'s spawn.
     *
     * @param array<string, mixed> $overrides
     */
    private function seedActiveRecording(Recorder $recorder, string $id, array $overrides = []): void
    {
        $active = new \ReflectionProperty(Recorder::class, 'activeRecordings');
        $active->setValue($recorder, [
            $id => array_merge([
                'id'            => $id,
                'started_at'    => time(),
                'started_at_ns' => hrtime(true),
                'channel_id'    => 'ch-1',
                'stream_url'    => '',
                'pid'           => 0,
            ], $overrides),
        ]);
    }

    /**
     * A backward wall-clock step mid-recording must not surface a negative
     * duration: the stop payload measures elapsed time on hrtime(), where the
     * recording is honestly 60 seconds old, while the (stepped-back-then
     * re-stamped-in-the-future) wall started_at would have computed -7200.
     */
    public function testDurationIsMeasuredOnTheMonotonicClockAcrossABackwardWallStep(): void
    {
        /** @var array<int, mixed>|null $updateParams */
        $updateParams = null;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, array $params = []) use (&$updateParams) {
                if (str_starts_with(ltrim($sql), 'UPDATE')) {
                    $updateParams = $params;
                }
                return str_starts_with(ltrim($sql), 'SELECT')
                    ? $this->fakeResult([$this->recordingRow(['recording_id' => 'rec-step'])])
                    : 1;
            }
        );

        /** @var array<string, mixed>|null $stoppedPayload */
        $stoppedPayload = null;
        /** @var array<int, mixed>|null $updateParams */
        $updateParams = null;
        $logger = $this->createMock(StructuredLogger::class);
        $logger->method('info')->willReturnCallback(
            function (string $message, array $context = []) use (&$stoppedPayload): void {
                if ($message === 'Recording stopped') {
                    $stoppedPayload = $context;
                }
            }
        );

        $recorder = new Recorder(
            $db,
            new DbTimeShiftSessionStore($db),
            '/tmp/phlix-nonexistent-recordings',
            0,
            $logger
        );

        // Wall started_at sits 2h in the FUTURE — the shape a backward NTP
        // step leaves behind. Monotonic clock says the recording is 60s old.
        $this->seedActiveRecording($recorder, 'rec-step', [
            'id'            => 'rec-step',
            'started_at'    => time() + 7200,
            'started_at_ns' => hrtime(true) - 60_000_000_000,
            'pid'           => 0,
        ]);

        $this->assertTrue($recorder->stopRecording('rec-step'));

        $this->assertIsArray($stoppedPayload, 'stopRecording logs the Recording stopped payload');
        $this->assertSame(
            60,
            $stoppedPayload['duration'],
            'Duration comes from hrtime(), immune to the wall-clock step (old code: -7200)'
        );

        // DB end_time stays wall-clock: the completion UPDATE carries a
        // wall timestamp, not the monotonic stamp ([S-server-stream-22]
        // deliberate posture).
        $this->assertIsArray($updateParams, 'completion UPDATE was issued');
        $this->assertIsInt($updateParams[1]);
        $this->assertGreaterThanOrEqual(time() - 5, $updateParams[1], 'end_time is wall-clock now');
        $this->assertLessThanOrEqual(time() + 5, $updateParams[1], 'end_time is wall-clock now');
    }

    /**
     * The terminate-grace deadline must consume ONLY the monotonic clock: a
     * stuck process is escalated SIGTERM -> SIGKILL after exactly the scripted
     * hrtime() reads, regardless of what time() is doing.
     */
    public function testTerminateGraceDeadlineIsMeasuredOnTheMonotonicClock(): void
    {
        $db = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);

        $recorder = new class (
            $db,
            new DbTimeShiftSessionStore($db),
            '/tmp/phlix-nonexistent-recordings',
            0,
            $logger
        ) extends Recorder {
            /** @var list<int> Monotonic reads the script still owes */
            public array $scriptClock = [];

            /** @var list<int> Monotonic values actually handed out */
            public array $clockReads = [];

            /** @var list<array{pid:int, signal:int}> */
            public array $signals = [];

            #[\Override]
            protected function monotonicNanos(): int
            {
                if ($this->scriptClock === []) {
                    throw new \LogicException('grace exceeded the scripted monotonic clock reads');
                }
                $value = array_shift($this->scriptClock);
                $this->clockReads[] = $value;
                return $value;
            }

            #[\Override]
            protected function isPidAlive(int $pid): bool
            {
                return true; // stuck process — force the grace window to run out
            }

            #[\Override]
            protected function signalRecording(int $pid, int $signal, string $shellKill): void
            {
                $this->signals[] = ['pid' => $pid, 'signal' => $signal];
            }
        };

        // Base of 1_000_000_000 (not zero) keeps the seam honest: with a zero
        // base the loop entry `$this->monotonicNanos() < $deadline` would pass
        // at read 0 by arithmetic accident on a wall-clock implementation too.
        $recorder->scriptClock = [
            1_000_000_000,           // read 1: computes deadline = +5s grace
            2_000_000_000,           // reads 2..5: inside the window (4 ticks)
            3_000_000_000,
            4_000_000_000,
            5_000_000_000,
            6_000_000_000,           // read 6: past the window -> escalate
        ];

        $terminate = new \ReflectionMethod(Recorder::class, 'terminateRecording');
        $terminate->invoke($recorder, 12345);

        $this->assertSame(
            [1_000_000_000, 2_000_000_000, 3_000_000_000, 4_000_000_000, 5_000_000_000, 6_000_000_000],
            $recorder->clockReads,
            'The grace window read the monotonic clock exactly once per deadline computation + per loop test'
        );
        $this->assertSame(
            [['pid' => 12345, 'signal' => SIGTERM], ['pid' => 12345, 'signal' => SIGKILL]],
            $recorder->signals,
            'Grace ran out on the monotonic script: SIGTERM then SIGKILL, in order'
        );
    }

    /**
     * Source guard: terminateRecording() must never consult wall time().
     * The functional tests above could, in principle, be re-passed by a
     * hybrid; this pins the law itself.
     */
    public function testTerminateRecordingSourceNeverReadsWallClock(): void
    {
        $method = new \ReflectionMethod(Recorder::class, 'terminateRecording');
        $lines = file($method->getFileName());
        $this->assertIsArray($lines);
        $body = implode('', array_slice(
            $lines,
            $method->getStartLine() - 1,
            $method->getEndLine() - $method->getStartLine() + 1
        ));

        $this->assertStringNotContainsString('time()', $body, 'terminate grace must not call wall time()');
        $this->assertStringContainsString('monotonicNanos()', $body, 'grace must measure monotonically');
        $this->assertStringContainsString('TERMINATE_GRACE_SECONDS', $body, 'the grace window is the named constant');
    }
}
