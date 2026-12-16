<?php

/**
 * S-server-stream-01 — group-termination law for Recorder spawns
 * (phlix-server-stream-001 [HIGH], phlix-server-stream-020 [MEDIUM]).
 *
 * Detached launches now run under `setsid`, so every fresh recording
 * (capture or transcode-wrapper) is a PROCESS GROUP LEADER: the pid in
 * recording_pids / TimeShiftSession->pid is the group id. terminateRecording
 * must therefore signal the WHOLE GROUP (negative pid): a recording pipeline
 * (ffmpeg plus its children) dies as one tree — signalling only the leader
 * could leave children holding the tuner / appending to the log.
 *
 * LEGACY ROWS predate setsid: their pids are NOT group leaders, and killing
 * their (unknown, possibly-wide) group would be collateral damage. The cure
 * gates on IDENTITY: Detached::isGroupLeader($pid) must hold from /proc at
 * the signal moment before any negative target is used; otherwise the
 * historical direct-pid signal is preserved. A blind spot (unreadable stat)
 * fails CLOSED to the direct path — the pre-stream-01 posture, never a
 * speculative group kill.
 *
 * These pins run the REAL launch path (no shell_exec stub in this harness —
 * the corpus pin in tests/Unit/Common/Process/SpawnSiteCorpusTest.php owns
 * that) and observe the raw posix_kill targets through the namespace-
 * shadowed posix_kill below, which records every call (signal-0 liveness
 * probes included) before delegating to the true function.
 */

declare(strict_types=1);

namespace Phlix\LiveTv {
    function posix_kill(int $pid, int $signal): bool
    {
        if (isset($GLOBALS['SRVSTREAM01_KILLS'])) {
            $GLOBALS['SRVSTREAM01_KILLS'][] = ['pid' => $pid, 'signal' => $signal];
        }

        return \posix_kill($pid, $signal);
    }
}

namespace Phlix\Tests\Unit\LiveTv {

    use Phlix\Common\Process\Detached;
    use Phlix\LiveTv\Recorder;
    use Phlix\LiveTv\TimeShift\DbTimeShiftSessionStore;
    use PHPUnit\Framework\TestCase;
    use Workerman\MySQL\Connection;

    final class RecorderGroupTerminateTest extends TestCase
    {
        private string $tmpDir;

        #[\Override]
        protected function setUp(): void
        {
            $this->tmpDir = \sys_get_temp_dir() . '/srvstream01-' . \bin2hex(\random_bytes(6));
            \mkdir($this->tmpDir, 0700);
        }

        #[\Override]
        protected function tearDown(): void
        {
            unset($GLOBALS['SRVSTREAM01_KILLS']);
            $log = $this->tmpDir . '/grp.log';
            if (\is_file($log)) {
                @\unlink($log);
            }
            @\rmdir($this->tmpDir);
        }

        private function makeRecorder(): Recorder
        {
            $db = $this->createMock(Connection::class);

            return new Recorder($db, new DbTimeShiftSessionStore($db), $this->tmpDir, 0);
        }

        /** @return list<array{pid:int,signal:int}> non-probe signals only */
        private function recordedSignals(): array
        {
            return \array_values(\array_filter(
                $GLOBALS['SRVSTREAM01_KILLS'] ?? [],
                static fn (array $call): bool => $call['signal'] !== 0
            ));
        }

        /**
         * Live members of the group led by $pid (via /proc pgrp; zombies
         * excluded — they hold no tuner and reap whenever their reaper
         * notices).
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

        public function testTerminateRecordingSignalsProcessGroupOfSetsidSpawn(): void
        {
            if (!\function_exists('posix_kill') || !\is_dir('/proc/1')) {
                $this->markTestSkipped('group termination requires posix_kill + /proc.');
            }

            $recorder = $this->makeRecorder();

            // Real launch through the real grammar: a long sleep stands in
            // for the capture/encode tree.
            $launch = new \ReflectionMethod(Recorder::class, 'launchDetached');
            $launch->setAccessible(true);
            $pid = (int) $launch->invoke($recorder, 'sleep 137', $this->tmpDir . '/grp.log');
            $this->assertGreaterThan(0, $pid, 'launchDetached must return a live pid');

            try {
                // Proven leadership first: the fresh setsid spawn IS its own
                // group leader — the identity gate must therefore take the
                // GROUP path (this is the acceptance requirement).
                $deadline = \microtime(true) + 5.0;
                while (!Detached::isGroupLeader($pid) && \microtime(true) < $deadline) {
                    \usleep(100000);
                }
                $this->assertTrue(
                    Detached::isGroupLeader($pid),
                    'a detached launch must run as its own process-group leader (setsid)'
                );

                $GLOBALS['SRVSTREAM01_KILLS'] = [];
                $terminate = new \ReflectionMethod(Recorder::class, 'terminateRecording');
                $terminate->setAccessible(true);
                $terminate->invoke($recorder, $pid);

                $signals = $this->recordedSignals();

                $this->assertContains(
                    ['pid' => -$pid, 'signal' => SIGTERM],
                    $signals,
                    'terminateRecording must SIGTERM the process GROUP (negative pid) of a setsid leader — phlix-server-stream-001'
                );
                $this->assertNotContains(
                    ['pid' => $pid, 'signal' => SIGTERM],
                    $signals,
                    'a proven group leader is signalled group-wide, never leader-only'
                );
                foreach ($signals as $call) {
                    if ($call['signal'] === SIGKILL) {
                        $this->assertSame(-$pid, $call['pid'], 'escalation follows the same identity gate');
                    }
                }

                // The whole tree dies, not just the leader: poll for group
                // evacuation (the sleep is the only child of timeout+sh).
                $evacuated = false;
                $deadline = \microtime(true) + 5.0;
                while (\microtime(true) < $deadline) {
                    if ($this->liveGroupMembers($pid) === []) {
                        $evacuated = true;
                        break;
                    }
                    \usleep(100000);
                }
                $this->assertTrue($evacuated, 'group termination must evacuate every live member of the recording tree');
            } finally {
                @\posix_kill(-$pid, SIGKILL);
                @\posix_kill($pid, SIGKILL);
            }
        }

        public function testTerminateRecordingSignalsNonLeaderDirectly(): void
        {
            if (!\function_exists('posix_kill') || !\is_dir('/proc/1')) {
                $this->markTestSkipped('group termination requires posix_kill + /proc.');
            }

            // A plain backgrounded child of a shell is NOT a group leader —
            // the exact shape of a legacy recording_pids row written before
            // the setsid grammar landed. Here the child sleeps inside a
            // non-self shell: its pgrp is the sh, never its own pid.
            $pid = 0;
            $out = \shell_exec('sh -c ' . \escapeshellarg('sleep 137 & echo $!'));
            $pid = (int) \trim((string) $out);
            $this->assertGreaterThan(0, $pid, 'the harness child must be spawnable');

            $this->assertFalse(
                Detached::isGroupLeader($pid),
                'the harness child must be a non-leader to model a legacy row'
            );

            try {
                $recorder = $this->makeRecorder();
                $GLOBALS['SRVSTREAM01_KILLS'] = [];
                $terminate = new \ReflectionMethod(Recorder::class, 'terminateRecording');
                $terminate->setAccessible(true);
                $terminate->invoke($recorder, $pid);

                $signals = $this->recordedSignals();

                $this->assertContains(
                    ['pid' => $pid, 'signal' => SIGTERM],
                    $signals,
                    'a non-leader (legacy row) keeps the historical DIRECT signal — group-killing an unknown tree would be collateral'
                );
                foreach ($signals as $call) {
                    $this->assertGreaterThan(0, $call['pid'], 'a non-leader is never signalled as a group — phlix-server-stream-020');
                }
            } finally {
                @\posix_kill($pid, SIGKILL);
            }
        }
    }
}
