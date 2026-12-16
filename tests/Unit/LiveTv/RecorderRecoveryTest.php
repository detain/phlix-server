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
 * Tests for {@see Recorder::resumeActiveRecordings()}.
 *
 * Exercises the three branches of the recovery loop:
 *   - status=recording + dead pid → marked failed, callbacks fire
 *   - status=recording + live pid → re-attached in memory
 *   - status=scheduled + start_time in past → re-armed via startRecording()
 *
 *
 * @since Wave 2 (post-O.7)
 */
final class RecorderRecoveryTest extends TestCase
{
    /**
     * Build a fake query-result object compatible with the
     * Workerman\MySQL\Connection result interface used by Recorder.
     *
     * @param array<int, array<string, mixed>> $rows Sequence of rows the
     *        fake should hand out via fetch(). Callers can pre-load a
     *        recording row and then an empty row to terminate the loop.
     */
    private function fakeResult(array $rows): ResultSet
    {
        return new class ($rows) extends ResultSet {
            /** @var array<int, array<string, mixed>> */
            private array $rows;

            /**
             * @param array<int, array<string, mixed>> $rows
             */
            public function __construct(array $rows)
            {
                $this->rows     = array_values($rows);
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
     * @param array<string, mixed> $overrides Field overrides.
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
            'start_time'           => time() - 60,
            'end_time'             => time() + 3600,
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

    public function testStaleRecordingWithDeadPidIsMarkedFailedAndFiresCallbacks(): void
    {
        $db     = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);
        $recorder = new Recorder($db, new DbTimeShiftSessionStore($db), '/tmp/recordings', 0, $logger);

        // A pid we are confident does not exist on this host.
        $deadPid = 2_000_000_001;
        $row     = $this->recordingRow(['pid' => $deadPid]);

        // 1st call: SELECT status='recording' (one stale row, then end).
        // 2nd call: UPDATE status=failed.
        // 3rd call: SELECT status='scheduled' AND start_time <= NOW() (empty).
        $db->method('query')->willReturnOnConsecutiveCalls(
            $this->fakeResult([$row]),
            null, // UPDATE result is unused
            $this->fakeResult([]),
        );

        $fired = [];
        $recorder->onComplete(function (string $id, string $path) use (&$fired): void {
            $fired[] = [$id, $path];
        });

        $stats = $recorder->resumeActiveRecordings();

        $this->assertSame(1, $stats['failed']);
        $this->assertSame(0, $stats['resumed']);
        $this->assertSame(0, $stats['rearmed']);
        $this->assertCount(1, $fired, 'onComplete callback must fire for failed recovery');
        $this->assertSame('rec-1', $fired[0][0]);
    }

    /**
     * SV-3.1a: a due scheduled recording that cannot resolve a tuner stream URL
     * (no LiveTvManager wired) must NOT be fabricated as an active recording.
     * startRecording() returns false, so recovery counts it as skipped (not
     * re-armed) and the row is marked failed rather than "recording" with a fake
     * getmypid() PID.
     */
    public function testScheduledDueRecordingWithNoTunerIsSkippedNotRearmed(): void
    {
        $db     = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);
        // No LiveTvManager => resolveTunerStreamUrl() returns null.
        $recorder = new Recorder($db, new DbTimeShiftSessionStore($db), '/tmp/recordings', 0, $logger);

        $row = $this->recordingRow([
            'recording_id' => 'rec-due',
            'status'       => Recorder::STATUS_SCHEDULED,
            'start_time'   => time() - 30,
            'end_time'     => time() + 1800,
        ]);

        // Calls in order:
        //   1. SELECT status='recording'   (empty)
        //   2. SELECT status='scheduled' AND start_time <= NOW()  (one row)
        //   3. startRecording -> getRecording -> SELECT WHERE recording_id=?  (one row, sched)
        //   4. startRecording -> UPDATE livetv_recordings SET status='failed' (no tuner)
        $db->method('query')->willReturnOnConsecutiveCalls(
            $this->fakeResult([]),
            $this->fakeResult([$row]),
            $this->fakeResult([$row]),
            null,
        );

        $stats = $recorder->resumeActiveRecordings();

        $this->assertSame(0, $stats['rearmed'], 'no tuner => not re-armed');
        $this->assertSame(1, $stats['scheduled_skipped'], 'no tuner => skipped');
        $this->assertSame(0, $stats['resumed']);
    }

    /**
     * S-server-stream-03: re-attach now demands an identity witness — the
     * fake /proc cmdline must still name THIS capture's output file
     * (<id>.ts), exactly like the real spawn grammar embeds it in argv.
     */
    public function testLiveProcessPidPreservesRecording(): void
    {
        $db     = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);
        $recorder = new class ($db, new DbTimeShiftSessionStore($db), '/tmp/recordings', 0, $logger) extends Recorder {
            public ?string $fakeCmdline = null;

            #[\Override]
            protected function readProcessCmdline(int $pid): ?string
            {
                return $this->fakeCmdline;
            }
        };
        $recorder->fakeCmdline = implode("\0", [
            'timeout', '-k', '10', '-s', 'TERM', '7200',
            'sh', '-c',
            '/usr/bin/ffmpeg -y -i http://tuner/live -c copy -f mpegts /tmp/recordings/rec-1.ts',
            '',
        ]);

        // The current PHP pid is guaranteed alive.
        $livePid = getmypid();
        $this->assertIsInt($livePid);

        $row = $this->recordingRow(['pid' => $livePid]);

        // Calls in order:
        //   1. SELECT status='recording'  (one live row)
        //   2. SELECT status='scheduled' AND start_time <= NOW()  (empty)
        $db->method('query')->willReturnOnConsecutiveCalls(
            $this->fakeResult([$row]),
            $this->fakeResult([]),
        );

        // The recording must NOT be marked failed and callbacks must NOT fire.
        $fired = [];
        $recorder->onComplete(function (string $id, string $path) use (&$fired): void {
            $fired[] = $id;
        });

        $stats = $recorder->resumeActiveRecordings();

        $this->assertSame(1, $stats['resumed']);
        $this->assertSame(0, $stats['failed']);
        $this->assertSame(1, $recorder->getActiveRecordingCount());
        $this->assertEmpty($fired, 'onComplete must not fire for a live recording');
    }

    /**
     * SV-3.1a: startRecording() with no resolvable tuner stream URL must mark
     * the recording FAILED with a NULL pid and create NO active recording —
     * never fabricate a phantom "recording" row with a fake getmypid() PID.
     */
    public function testStartRecordingWithNoTunerMarksFailedWithNoFakePid(): void
    {
        $db     = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);
        // No LiveTvManager => resolveTunerStreamUrl() returns null.
        // maxStorageBytes=0 => hasStorageSpace() uses disk_free_space only (no DB,
        // fail-open when the dir is absent), so the only DB writes are the ones we
        // assert on.
        $recorder = new Recorder(
            $db,
            new DbTimeShiftSessionStore($db),
            '/tmp/phlix-nonexistent-recordings',
            0,
            $logger
        );

        $scheduledRow = $this->recordingRow([
            'recording_id' => 'rec-no-tuner',
            'status'       => Recorder::STATUS_SCHEDULED,
            'start_time'   => time() - 10,
            'end_time'     => time() + 1800,
            'pid'          => null,
        ]);

        /** @var list<array{sql:string,params:array<int,mixed>}> $calls */
        $calls = [];
        $db->method('query')->willReturnCallback(
            function (string $sql, array $params = []) use (&$calls, $scheduledRow) {
                $calls[] = ['sql' => $sql, 'params' => $params];
                // The first call is getRecording()'s SELECT.
                if (stripos($sql, 'SELECT') === 0) {
                    return $this->fakeResult([$scheduledRow]);
                }
                return null;
            }
        );

        $result = $recorder->startRecording('rec-no-tuner');

        $this->assertFalse($result, 'no tuner => startRecording returns false');
        $this->assertSame(0, $recorder->getActiveRecordingCount(), 'no phantom active recording');

        // Exactly one UPDATE must run and it must set status=failed. No UPDATE may
        // set status=recording (the old fake-PID path), and no query may carry a
        // getmypid()-style live PID as a bound param.
        $updates = array_values(array_filter(
            $calls,
            static fn (array $c): bool => stripos($c['sql'], 'UPDATE') === 0
        ));
        $this->assertCount(1, $updates, 'exactly one UPDATE (the FAILED status write)');
        $this->assertContains(
            Recorder::STATUS_FAILED,
            $updates[0]['params'],
            'the recording is marked failed'
        );
        $this->assertNotContains(
            Recorder::STATUS_RECORDING,
            $updates[0]['params'],
            'must never mark a tuner-less recording as recording'
        );
        $this->assertNotContains(
            getmypid(),
            $updates[0]['params'],
            'must never persist a fake getmypid() PID'
        );
    }

    /**
     * phlix-server-stream-022 acceptance: after a reboot/pid wrap the stored
     * number may belong to an unrelated process. A live pid whose /proc
     * cmdline does NOT name this capture's output file must NEVER be
     * re-attached — the row is failed instead (and nothing is signalled).
     */
    public function testReattachRefusedWhenStoredPidIdentityMismatched(): void
    {
        $db     = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);
        $recorder = new class ($db, new DbTimeShiftSessionStore($db), '/tmp/recordings', 0, $logger) extends Recorder {
            #[\Override]
            protected function readProcessCmdline(int $pid): string
            {
                // A recycled number held by a foreign daemon.
                return implode("\0", ['/usr/sbin/sshd', '-D', '']);
            }
        };

        // A definitely-alive pid (this very process) wearing a foreign cmdline.
        $livePid = getmypid();
        $this->assertIsInt($livePid);

        $row = $this->recordingRow(['pid' => $livePid]);

        $updates = [];
        $db->method('query')->willReturnCallback(
            /** @param list<mixed> $params */
            function (string $sql, array $params = []) use (&$updates, $row) {
                if (stripos($sql, 'UPDATE') === 0) {
                    $updates[] = $params;
                    return null;
                }
                if (stripos($sql, 'status = ? AND start_time') !== false) {
                    return $this->fakeResult([]); // scheduled re-arm scan: empty
                }
                return $this->fakeResult([$row]); // status='recording' scan
            }
        );

        $fired = [];
        $recorder->onComplete(function (string $id, string $path) use (&$fired): void {
            $fired[] = $id;
        });

        $stats = $recorder->resumeActiveRecordings();

        $this->assertSame(0, $stats['resumed'], 'a foreign pid must never be re-attached');
        $this->assertSame(1, $stats['failed']);
        $this->assertSame(0, $recorder->getActiveRecordingCount());
        $this->assertCount(1, $fired, 'failed recovery still fires onComplete');
        $this->assertNotEmpty($updates, 'row must be flipped to failed');
        $this->assertContains('pid identity mismatch', $updates[0], 'honest failure reason');
    }

    /**
     * S-server-stream-03 blind-spot law (mirrors SegmentProcessRegistry):
     * when /proc cannot be consulted at all there is NO evidence of a
     * foreign process, so the legacy "alive => re-attach" posture stands.
     */
    public function testReattachAllowedWhenProcUnreadable(): void
    {
        $db     = $this->createMock(Connection::class);
        $logger = $this->createMock(StructuredLogger::class);
        $recorder = new class ($db, new DbTimeShiftSessionStore($db), '/tmp/recordings', 0, $logger) extends Recorder {
            #[\Override]
            protected function readProcessCmdline(int $pid): ?string
            {
                return null; // unreadable /proc
            }
        };

        $livePid = getmypid();
        $this->assertIsInt($livePid);
        $row = $this->recordingRow(['pid' => $livePid]);

        $db->method('query')->willReturnOnConsecutiveCalls(
            $this->fakeResult([$row]),
            $this->fakeResult([]),
        );

        $stats = $recorder->resumeActiveRecordings();

        $this->assertSame(1, $stats['resumed'], 'blind spot falls back to legacy re-attach');
        $this->assertSame(0, $stats['failed']);
        $this->assertSame(1, $recorder->getActiveRecordingCount());
    }
}
