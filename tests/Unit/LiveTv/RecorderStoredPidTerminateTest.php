<?php

/**
 * S-server-stream-03 — kill-before-delete + identity-gated stored pids
 * (phlix-server-stream-021 [MEDIUM], phlix-server-stream-022 [MEDIUM]).
 *
 * deleteRecording()/cancelRecording()/endRecording() run against a row whose
 * pid was persisted by ANOTHER worker (post-restart, foreign worker) must
 * terminate that capture BEFORE unlinking the output file / deleting the row:
 * unlinking under a live ffmpeg left an orphan appending to an unlinked
 * inode and pinning its tuner forever.
 *
 * But a stored pid is only ours to signal while /proc still names this
 * capture: the spawn grammar embeds <recording_id>.ts in argv, so the leader
 * (nohup→setsid→sh -c "... <id>.ts") is identity-checkable live. A recycled
 * pid after a reboot/wrap must never be signalled.
 *
 * These pins run the REAL launch path (long `sleep` stands in for the
 * capture tree, exactly like RecorderGroupTerminateTest). Signals are
 * observed through the protected signalRecording seam (no namespace shadow:
 * two shadows of posix_kill cannot coexist in one PHPUnit process) and SQL
 * plus signals append to ONE shared ops ledger so the kill-before-delete
 * ORDERING is directly assertable.
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\LiveTv;

use Phlix\Common\Process\Detached;
use Phlix\LiveTv\Dto\ResultSet;
use Phlix\LiveTv\Recorder;
use Phlix\LiveTv\TimeShift\DbTimeShiftSessionStore;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

final class RecorderStoredPidTerminateTest extends TestCase
{
    private string $tmpDir;

    #[\Override]
    protected function setUp(): void
    {
        $this->tmpDir = \sys_get_temp_dir() . '/srvstream03-' . \bin2hex(\random_bytes(6));
        \mkdir($this->tmpDir, 0700);
        $GLOBALS['SRVSTREAM03_OPS'] = [];
    }

    #[\Override]
    protected function tearDown(): void
    {
        unset($GLOBALS['SRVSTREAM03_OPS']);
        foreach ((array) \glob($this->tmpDir . '/*') as $leftover) {
            @\unlink($leftover);
        }
        @\rmdir($this->tmpDir);
    }

    private function requireProcHarness(): void
    {
        if (!\function_exists('posix_kill') || !\is_dir('/proc/1')) {
            $this->markTestSkipped('stored-pid termination pins require posix_kill + /proc.');
        }
    }

    /**
     * Recorder whose signalling passes through the protected seam — every
     * real signal still fires, and lands in the shared ops ledger first.
     */
    private function makeObservedRecorder(Connection $db): Recorder
    {
        return new class ($db, new DbTimeShiftSessionStore($db), $this->tmpDir, 0) extends Recorder {
            #[\Override]
            protected function signalRecording(int $pid, int $signal, string $shellKill): void
            {
                $GLOBALS['SRVSTREAM03_OPS'][] = ['type' => 'kill', 'pid' => $pid, 'signal' => $signal];
                parent::signalRecording($pid, $signal, $shellKill);
            }
        };
    }

    /**
     * Recorder-shaped mock connection: logs every statement into the shared
     * ops ledger, answers the row SELECT, shrugs at writes.
     *
     * @param Connection&\PHPUnit\Framework\MockObject\MockObject $db
     * @param array<string, mixed> $row
     */
    private function wireDb(Connection $db, array $row): void
    {
        $db->method('query')->willReturnCallback(
            /** @param list<mixed> $params */
            function (string $sql, array $params = []) use ($row) {
                $GLOBALS['SRVSTREAM03_OPS'][] = ['type' => 'sql', 'sql' => $sql];
                if (stripos($sql, 'SELECT') === 0) {
                    return $this->fakeResult([$row]);
                }

                return null;
            }
        );
    }

    /** @param array<int, array<string, mixed>> $rows */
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

    /** @param array<string, mixed> $overrides */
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

    /**
     * Real detached spawn via the production grammar. The compound
     * `sleep …; #` shape keeps `sh -c` as the group leader WITHOUT exec
     * optimisation, so the leader's /proc cmdline retains the recording
     * output path needle (the honest model of a real ffmpeg capture).
     */
    private function launchCaptureStandIn(Recorder $recorder, string $cmd): int
    {
        $launch = new \ReflectionMethod(Recorder::class, 'launchDetached');
        $launch->setAccessible(true);
        $pid = (int) $launch->invoke($recorder, $cmd, $this->tmpDir . '/launch.log');
        $this->assertGreaterThan(0, $pid, 'launchDetached must return a live pid');

        $deadline = \microtime(true) + 5.0;
        while (!Detached::isGroupLeader($pid) && \microtime(true) < $deadline) {
            \usleep(100000);
        }
        $this->assertTrue(
            Detached::isGroupLeader($pid),
            'a detached launch must run as its own process-group leader (setsid)'
        );

        return $pid;
    }

    /** @return list<array{type:string,pid?:int,signal?:int,sql?:string}> */
    private function killOps(): array
    {
        return \array_values(\array_filter(
            $GLOBALS['SRVSTREAM03_OPS'] ?? [],
            static fn (array $entry): bool => $entry['type'] === 'kill'
        ));
    }

    /**
     * Index of the first ops entry matching, or -1.
     *
     * @param callable(array<string,mixed>):bool $predicate
     */
    private function firstOpsIndex(callable $predicate): int
    {
        foreach ($GLOBALS['SRVSTREAM03_OPS'] ?? [] as $index => $entry) {
            if ($predicate($entry)) {
                return (int) $index;
            }
        }

        return -1;
    }

    /**
     * Live members of the group led by $pid (zombies excluded — same oracle
     * as RecorderGroupTerminateTest).
     *
     * @return list<int>
     */
    private function liveGroupMembers(int $pid): array
    {
        $members = [];
        foreach ((array) \glob('/proc/[0-9]*') as $entry) {
            $stat = @\file_get_contents($entry . '/stat');
            if ($stat === false) {
                continue;
            }
            $parsed = Detached::parseProcStat($stat);
            if ($parsed === null || $parsed['pgrp'] !== $pid) {
                continue;
            }
            if ($parsed['state'] === 'Z' || $parsed['state'] === 'X' || $parsed['state'] === 'x') {
                continue;
            }
            $members[] = (int) \basename($entry);
        }

        return $members;
    }

    public function testDeleteOfNonActiveRecordingKillsLiveStoredPidBeforeRemovingRowAndFile(): void
    {
        $this->requireProcHarness();

        $db = $this->createMock(Connection::class);
        $recorder = $this->makeObservedRecorder($db);

        // A capture tree running under a pid THIS Recorder never launched
        // (models the post-restart row): its cmdline carries rec-9's path.
        $pid = $this->launchCaptureStandIn($recorder, 'sleep 137; # ' . $this->tmpDir . '/rec-9.ts');

        $file = $this->tmpDir . '/rec-9.ts';
        \file_put_contents($file, 'video');

        $row = $this->recordingRow([
            'recording_id' => 'rec-9',
            'pid'          => $pid,
            'storage_path' => $file,
        ]);

        try {
            $this->wireDb($db, $row);

            $this->assertTrue($recorder->deleteRecording('rec-9'));

            $termIdx = $this->firstOpsIndex(
                static fn (array $e): bool => $e['type'] === 'kill' && $e['pid'] === $pid && $e['signal'] === SIGTERM
            );
            $deleteIdx = $this->firstOpsIndex(
                static fn (array $e): bool => $e['type'] === 'sql' && \str_contains($e['sql'], 'DELETE FROM')
            );

            $this->assertGreaterThanOrEqual(
                0,
                $termIdx,
                'the stored pid must be SIGTERMed — phlix-server-stream-021'
            );
            $this->assertGreaterThanOrEqual(0, $deleteIdx, 'the row must still be deleted');
            $this->assertLessThan(
                $deleteIdx,
                $termIdx,
                'kill must precede the row deletion (and precedes unlink by code order)'
            );

            $this->assertFileDoesNotExist($file, 'the output file must be removed');

            $evacuated = false;
            $deadline = \microtime(true) + 5.0;
            while (\microtime(true) < $deadline) {
                if ($this->liveGroupMembers($pid) === []) {
                    $evacuated = true;
                    break;
                }
                \usleep(100000);
            }
            $this->assertTrue($evacuated, 'the whole capture tree must be dead — no orphan may outlive the delete');
        } finally {
            @\posix_kill(-$pid, SIGKILL);
            @\posix_kill($pid, SIGKILL);
        }
    }

    public function testDeleteRefusesToSignalForeignPidButStillRemovesRowAndFile(): void
    {
        $this->requireProcHarness();

        $db = $this->createMock(Connection::class);
        $recorder = $this->makeObservedRecorder($db);

        // A LIVE process whose cmdline carries NO rec-9 needle: exactly a
        // recycled pid after reboot/wrap (phlix-server-stream-022).
        $pid = $this->launchCaptureStandIn($recorder, 'sleep 137');

        $file = $this->tmpDir . '/rec-9.ts';
        \file_put_contents($file, 'video');

        $row = $this->recordingRow([
            'recording_id' => 'rec-9',
            'pid'          => $pid,
            'storage_path' => $file,
        ]);

        try {
            $this->wireDb($db, $row);

            $this->assertTrue($recorder->deleteRecording('rec-9'));

            foreach ($this->killOps() as $call) {
                $this->assertNotSame(
                    $pid,
                    \abs($call['pid']),
                    'a foreign pid must NEVER be signalled, even while the row is torn down'
                );
            }
            $this->assertEmpty($this->killOps(), 'no signal of any kind may be issued for a mismatched pid');

            $this->assertNotEmpty(
                $this->liveGroupMembers($pid),
                'the refusal must be real: our stand-in tree is untouched'
            );
            $this->assertFileDoesNotExist($file, 'the row delete still proceeds (the foreign pid simply is not ours)');
            $this->assertGreaterThanOrEqual(
                0,
                $this->firstOpsIndex(
                    static fn (array $e): bool => $e['type'] === 'sql' && \str_contains($e['sql'], 'DELETE FROM')
                )
            );
        } finally {
            @\posix_kill(-$pid, SIGKILL);
            @\posix_kill($pid, SIGKILL);
        }
    }

    public function testCancelOfNonActiveRecordingKillsVerifiedStoredPidBeforeStatusFlip(): void
    {
        $this->requireProcHarness();

        $db = $this->createMock(Connection::class);
        $recorder = $this->makeObservedRecorder($db);

        $pid = $this->launchCaptureStandIn($recorder, 'sleep 137; # ' . $this->tmpDir . '/rec-3.ts');

        $row = $this->recordingRow([
            'recording_id' => 'rec-3',
            'pid'          => $pid,
            'storage_path' => $this->tmpDir . '/rec-3.ts',
        ]);

        try {
            $this->wireDb($db, $row);

            $this->assertTrue($recorder->cancelRecording('rec-3'));

            $termIdx = $this->firstOpsIndex(
                static fn (array $e): bool => $e['type'] === 'kill' && $e['pid'] === $pid && $e['signal'] === SIGTERM
            );
            $updateIdx = $this->firstOpsIndex(
                static fn (array $e): bool => $e['type'] === 'sql' && \str_contains($e['sql'], 'UPDATE')
            );

            $this->assertGreaterThanOrEqual(
                0,
                $termIdx,
                'cancel must also reap a stored capture — phlix-server-stream-021 class'
            );
            $this->assertGreaterThanOrEqual(0, $updateIdx, 'the row must still flip to cancelled');
            $this->assertLessThan($updateIdx, $termIdx, 'kill precedes the cancelled status write');
        } finally {
            @\posix_kill(-$pid, SIGKILL);
            @\posix_kill($pid, SIGKILL);
        }
    }
}
