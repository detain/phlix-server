<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Common\Process;

use PHPUnit\Framework\TestCase;
use Phlix\Common\Process\Bounded;
use Phlix\Common\Process\BoundedResult;
use ReflectionClass;

/**
 * E-12 substrate semantics for the canonical bounded-spawn grammar.
 *
 * The kill ladder is proven with REAL children: a task that traps-and-exits
 * on SIGTERM must die before the grace window ends (SIGTERM-first); a task
 * that IGNORES SIGTERM must be SIGKILLed within timeout + grace + slack
 * (escalation), never left running. Output caps keep exact byte prefixes.
 * The bounded capture deadline (platform-007) and the group reach of the
 * ladder (platform-027 — a grandchild must not outlive its parent) are
 * proven against REAL trees, with /proc confirming the kill.
 *
 * The MYSQL_PWD law (BackupManager feeds the DB password through the child
 * environment ONLY) is pinned from three directions: no leak through the
 * result values, no serialisable command/env fields on BoundedResult, and a
 * zero-logging seam census on the substrate source itself.
 */
final class BoundedTest extends TestCase
{
    private const SECRET = 'sup3rs3cr3t-MYSQL-PWD-never-log-me';

    public function testCaptureReadsStdoutAndStderrAndSurfacesExitCode(): void
    {
        $result = Bounded::capture(['/bin/sh', '-c', 'echo out-here; echo err-here >&2; exit 7']);

        self::assertInstanceOf(BoundedResult::class, $result);
        self::assertSame(7, $result->exitCode);
        self::assertSame("out-here\n", $result->stdout);
        self::assertSame("err-here\n", $result->stderr);
        self::assertFalse($result->timedOut);
    }

    public function testCaptureReturnsNullWhenSpawnFails(): void
    {
        [$result, $warnings] = $this->capturingWarnings(
            static fn (): ?BoundedResult => Bounded::capture(['/definitely/not/a/real/binary', 'x'])
        );

        self::assertNull($result);
        // The proc_open() failure warning is part of the historical site shape
        // (the raw sites emitted it too); capture() must return null WITHOUT
        // swallowing or rewriting it into an exception of its own.
        self::assertNotEmpty($warnings, 'proc_open failure must still surface its PHP warning');
        self::assertStringContainsString('proc_open', $warnings[0]);
    }

    public function testCaptureRedirectsFileStreamsWithoutReadingThem(): void
    {
        $dir = sys_get_temp_dir() . '/phlix-bounded-capture-' . bin2hex(random_bytes(6));
        self::assertNotFalse(mkdir($dir, 0700, true));
        $out = $dir . '/stdout.bin';

        try {
            $result = Bounded::capture(
                ['/bin/sh', '-c', 'echo to-file; echo to-pipe >&2'],
                null,
                '/dev/null',
                $out,
                Bounded::PIPE
            );

            self::assertInstanceOf(BoundedResult::class, $result);
            self::assertSame('', $result->stdout);
            self::assertSame("to-pipe\n", $result->stderr);
            self::assertSame("to-file\n", file_get_contents($out));
        } finally {
            @unlink($out);
            @rmdir($dir);
        }
    }

    public function testCaptureStdinFileFeedsTheChild(): void
    {
        $dir = sys_get_temp_dir() . '/phlix-bounded-stdin-' . bin2hex(random_bytes(6));
        self::assertNotFalse(mkdir($dir, 0700, true));
        $in = $dir . '/input.txt';
        file_put_contents($in, 'from-file');

        try {
            $result = Bounded::capture(['/bin/cat'], null, $in, Bounded::PIPE, Bounded::PIPE);

            self::assertInstanceOf(BoundedResult::class, $result);
            self::assertSame('from-file', $result->stdout);
        } finally {
            @unlink($in);
            @rmdir($dir);
        }
    }

    public function testCaptureStdinPipeStartsClosedLikeTheHistoricalSite(): void
    {
        // ChromaPrint passes a stdin pipe and never writes to it; cat must
        // therefore see EOF, not hang.
        $result = Bounded::capture(['/bin/cat'], null, Bounded::PIPE, Bounded::PIPE, Bounded::PIPE, 60);

        self::assertInstanceOf(BoundedResult::class, $result);
        self::assertSame('', $result->stdout);
        self::assertSame(0, $result->exitCode);
    }

    public function testCaptureNeverSurfacesEnvSecrets(): void
    {
        $result = Bounded::capture(
            ['/bin/sh', '-c', 'exit 0'],
            ['MYSQL_PWD' => self::SECRET, 'PATH' => '/usr/bin:/bin']
        );

        self::assertInstanceOf(BoundedResult::class, $result);
        self::assertSame(0, $result->exitCode);
        self::assertStringNotContainsString(self::SECRET, $result->stdout);
        self::assertStringNotContainsString(self::SECRET, $result->stderr);
    }

    public function testCaptureDeadlineBoundsStderrFloodThatWouldDeadlockTheHistoricalShape(): void
    {
        // 300 KB to stderr (> pipe buffer) while stdout holds its final line:
        // the historical stdout-before-stderr blocking read wedges here the
        // moment stderr fills (platform-007). Bounded mode drains both.
        $script = 'head -c 300000 /dev/zero | tr "\\0" "e" >&2; echo out-at-the-end; exec sleep 30';
        $start = hrtime(true);
        $result = Bounded::capture(
            ['/bin/sh', '-c', $script],
            null,
            Bounded::PIPE,
            Bounded::PIPE,
            Bounded::PIPE,
            0,
            2,
            1
        );
        $elapsedSec = (hrtime(true) - $start) / 1_000_000_000;

        self::assertNotNull($result);
        self::assertTrue($result->timedOut, 'a wedged child must report timeout, never hang the caller');
        self::assertSame("out-at-the-end\n", $result->stdout);
        self::assertSame(300000, strlen($result->stderr));
        self::assertLessThan(8.0, $elapsedSec, 'capture must return at deadline+grace, not wait out sleep 30');
    }

    public function testCaptureDeadlineBoundsMysqldumpShapeWithFileStdout(): void
    {
        // BackupManager's real shape: dump into a FILE, noise into a captured
        // pipe, wedged child. The deadline must still fire, the partial dump
        // must survive on disk, and the buffered stderr must come back whole.
        $dir = sys_get_temp_dir() . '/bounded-capture-' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($dir, 0700, true));
        $out = $dir . '/dump.sql';

        try {
            $script = 'echo "-- partial dump"; head -c 300000 /dev/zero | tr "\\0" "e" >&2; exec sleep 30';
            $start = hrtime(true);
            $result = Bounded::capture(
                ['/bin/sh', '-c', $script],
                null,
                '/dev/null',
                $out,
                Bounded::PIPE,
                0,
                2,
                1
            );
            $elapsedSec = (hrtime(true) - $start) / 1_000_000_000;

            self::assertNotNull($result);
            self::assertTrue($result->timedOut);
            self::assertSame('', $result->stdout, 'file-redirected stdout is never captured in-band');
            $dump = file_get_contents($out);
            self::assertIsString($dump);
            self::assertStringStartsWith("-- partial dump\n", $dump);
            self::assertStringStartsWith('eeee', $result->stderr);
            self::assertLessThan(8.0, $elapsedSec);
        } finally {
            @unlink($out);
            @rmdir($dir);
        }
    }

    public function testRunHappyPathPumpsBothStreamsConcurrently(): void
    {
        $result = Bounded::run(
            ['/bin/sh', '-c', 'echo hi; echo bad >&2; exit 9'],
            null,
            10
        );

        self::assertInstanceOf(BoundedResult::class, $result);
        self::assertSame(9, $result->exitCode);
        self::assertSame("hi\n", $result->stdout);
        self::assertSame("bad\n", $result->stderr);
        self::assertFalse($result->timedOut);
    }

    public function testRunStdinIsNullDevice(): void
    {
        $result = Bounded::run(['/bin/cat'], null, 10);

        self::assertInstanceOf(BoundedResult::class, $result);
        self::assertSame('', $result->stdout);
        self::assertSame(0, $result->exitCode);
    }

    public function testRunNeverDeadlocksOnStderrFloodWhileStdoutUnread(): void
    {
        // The historical blocking-read order would deadlock past the pipe
        // buffer (~64 KiB) here; the pump must not. Keep it short-capped so
        // the child cannot stall on a full stdout pipe forever: it floods
        // stderr, and the parent must still reap it.
        $result = Bounded::run(
            ['/bin/sh', '-c', 'head -c 300000 /dev/zero | tr "\\0" "e" >&2; head -c 300000 /dev/zero | tr "\\0" "o"'],
            null,
            20,
            2,
            64,
            128
        );

        self::assertInstanceOf(BoundedResult::class, $result);
        self::assertSame(64, strlen($result->stdout));
        self::assertSame(128, strlen($result->stderr));
    }

    public function testRunCapsCaptureAtExactBytePrefix(): void
    {
        $result = Bounded::run(['/bin/sh', '-c', 'printf "x%.0s" 1 2 3 4 5 6 7 8 9 10; echo'], null, 20);

        self::assertInstanceOf(BoundedResult::class, $result);
        self::assertStringStartsWith('xxxxxxxxxx', $result->stdout);
        self::assertLessThanOrEqual(Bounded::DEFAULT_CAP_BYTES, strlen($result->stdout));

        $tiny = Bounded::run(['/bin/sh', '-c', 'printf abcdefghij'], null, 20, 2, 4, 4);
        self::assertInstanceOf(BoundedResult::class, $tiny);
        self::assertSame('abcd', $tiny->stdout);
    }

    /**
     * r1b MAJOR: both pumps closing via cap-overflow must NOT silently defeat
     * the advertised deadline. The flood-then-sleep child outlives the timeout
     * with no readable streams left; the reaping path must bounded-poll to the
     * deadline and then escalate through the kill ladder — pre-cure, the
     * blocking proc_close waited out the 30s sleep with timedOut=false.
     */
    public function testRunDeadlineSurvivesBothPumpsCappedByOverflow(): void
    {
        $floodThenSleep = 'head -c 5000 /dev/zero | tr "\\0" "o"; '
            . 'head -c 5000 /dev/zero | tr "\\0" "e" >&2; exec sleep 30';

        $started  = hrtime(true);
        $result   = Bounded::run(['/bin/sh', '-c', $floodThenSleep], null, 2, 1, 64, 64);
        $elapsedSec = (hrtime(true) - $started) / 1_000_000_000;

        self::assertInstanceOf(BoundedResult::class, $result);
        self::assertTrue($result->timedOut, 'the deadline must fire even when both pumps closed on cap');
        self::assertSame(64, strlen($result->stdout));
        self::assertSame(64, strlen($result->stderr));
        self::assertLessThan(
            6.0,
            $elapsedSec,
            'run() must return within timeout+grace+slack, never wait out the child'
        );
    }

    public function testRunDeadlineKillReapsTheWholeProcessGroupTree(): void
    {
        if (!is_executable('/usr/bin/setsid') && !is_executable('/bin/setsid')) {
            self::markTestSkipped('the group-kill grammar requires util-linux setsid(1)');
        }

        // A backgrounded grandchild (sleep 40 &), a stderr flood, and a wedged
        // foreground exec: without group reach the ladder stops only the
        // direct child and the grandchild outlives the run (platform-027).
        // The grandchild reports its pid on stdout; /proc proves its death.
        $script = 'sleep 40 & echo grand=$!; ' . 'head -c 200000 /dev/zero | tr "\\0" "e" >&2; exec sleep 40';
        $start = hrtime(true);
        $result = Bounded::run(
            ['/bin/sh', '-c', $script],
            null,
            2,
            1
        );
        $elapsedSec = (hrtime(true) - $start) / 1_000_000_000;

        self::assertNotNull($result);
        self::assertTrue($result->timedOut);
        self::assertLessThan(8.0, $elapsedSec);
        self::assertSame(200000, strlen($result->stderr));
        self::assertSame(1, preg_match('/grand=(\d+)/', $result->stdout, $matches));
        $this->assertPidTreeGone((int)$matches[1]);
    }

    /**
     * The wrap itself, observed: a BARE argv[0] that the child's PATH
     * resolves must become a process-group leader (proc pid == pgid).
     * STRIP CONVICTION (r2 MAJOR): with the pre-r2 is_executable-only gate,
     * 'php' never "resolves" (is_executable does not PATH-search), the
     * launch stays unwrapped, the child inherits the runner's group, and
     * the pid/pgid equality below reddens.
     */
    public function testRunWrapsBarePathResolvedArgv0IntoItsOwnProcessGroup(): void
    {
        if (!is_executable('/usr/bin/setsid') && !is_executable('/bin/setsid')) {
            self::markTestSkipped('the group-kill grammar requires util-linux setsid(1)');
        }

        $result = Bounded::run(
            ['php', '-r', 'echo posix_getpid() . " " . posix_getpgid(posix_getpid());'],
            null,
            5,
            1
        );

        self::assertNotNull($result);
        self::assertFalse($result->timedOut);
        self::assertSame(0, $result->exitCode);
        self::assertSame(1, preg_match('/^(\d+) (\d+)$/', $result->stdout, $matches));

        self::assertSame(
            (int)$matches[1],
            (int)$matches[2],
            'a PATH-resolved bare command must be wrapped into its own process group'
        );
    }

    /**
     * The r2 MAJOR at production shape: bare-argv launches (the real
     * ['du', '-sb', $dir] kind) must reach the group grammar, so a deadline
     * kill reaps a backgrounded grandchild. STRIP CONVICTION: pre-r2 gate
     * leaves 'sh' unwrapped, the direct TERM stops only the exec'd leader,
     * and the /proc assertion on the grandchild reddens.
     */
    public function testRunDeadlineKillReapsTheWholeGroupForBareArgvCommand(): void
    {
        if (!is_executable('/usr/bin/setsid') && !is_executable('/bin/setsid')) {
            self::markTestSkipped('the group-kill grammar requires util-linux setsid(1)');
        }

        $script = 'sleep 40 & echo grand=$!; exec sleep 40';
        $start = hrtime(true);
        $result = Bounded::run(['sh', '-c', $script], null, 2, 1);
        $elapsedSec = (hrtime(true) - $start) / 1_000_000_000;

        self::assertNotNull($result);
        self::assertTrue($result->timedOut);
        self::assertLessThan(8.0, $elapsedSec);
        self::assertSame(1, preg_match('/grand=(\d+)/', $result->stdout, $matches));
        $this->assertPidTreeGone((int)$matches[1]);
    }

    /**
     * Assert the pid is gone from /proc within a bounded grace — a tree kill
     * is confirmed against the live kernel view, never assumed.
     */
    private function assertPidTreeGone(int $pid): void
    {
        self::assertGreaterThan(0, $pid, 'the grandchild pid must have been parsed');

        $budgetNs = hrtime(true) + 2_000_000_000;
        do {
            if (!file_exists('/proc/' . $pid)) {
                self::addToAssertionCount(1);

                return;
            }

            usleep(20_000);
        } while (hrtime(true) < $budgetNs);

        self::fail('pid ' . $pid . ' outlived the process-group kill');
    }

    public function testRunKillLadderPrefersSigtermWhenTheChildHonorsIt(): void
    {
        $started = hrtime(true);
        $result = Bounded::run(
            ['/bin/sh', '-c', 'trap "exit 42" TERM; while :; do sleep 0.05; done'],
            null,
            1,
            5
        );
        $elapsedSec = (hrtime(true) - $started) / 1_000_000_000;

        self::assertInstanceOf(BoundedResult::class, $result);
        self::assertTrue($result->timedOut);
        self::assertSame(42, $result->exitCode);
        // The trap exit must land inside the grace window, nowhere near 6s.
        self::assertGreaterThan(0.9, $elapsedSec);
        self::assertLessThan(3.0, $elapsedSec);
    }

    public function testRunKillLadderEscalatesToSigkillWhenSigtermIsIgnored(): void
    {
        $started = hrtime(true);
        $result = Bounded::run(
            // IGNORES SIGTERM entirely and has no children — a child that
            // survives the first signal; only escalation can end this.
            ['/bin/sh', '-c', 'trap "" TERM; while :; do :; done'],
            null,
            1,
            1
        );
        $elapsedSec = (hrtime(true) - $started) / 1_000_000_000;

        self::assertInstanceOf(BoundedResult::class, $result);
        self::assertTrue($result->timedOut);
        // timeout(1) + grace(1) + scheduling slack; 30 would be the
        // non-escalating alternative (never killed), so < 4s PROVES SIGKILL.
        self::assertGreaterThan(0.9, $elapsedSec);
        self::assertLessThan(4.0, $elapsedSec);
    }

    public function testRunDeadlineZeroMeansNoKill(): void
    {
        $result = Bounded::run(['/bin/sh', '-c', 'sleep 0.2; echo done'], null, 0);

        self::assertInstanceOf(BoundedResult::class, $result);
        self::assertFalse($result->timedOut);
        self::assertSame("done\n", $result->stdout);
    }

    public function testRunReturnsNullWhenSpawnFails(): void
    {
        [$result, $warnings] = $this->capturingWarnings(
            static fn (): ?BoundedResult => Bounded::run(['/definitely/not/a/real/binary'], null, 5)
        );

        self::assertNull($result);
        self::assertNotEmpty($warnings, 'proc_open failure must still surface its PHP warning');
        self::assertStringContainsString('proc_open', $warnings[0]);
    }

    /**
     * Run a callable with an E_WARNING capture installed (repo idiom: see
     * PhlixMySQLConnectionTest) and hand back [result, warning messages].
     *
     * @param callable():mixed $callable
     *
     * @return array{0:mixed,1:list<string>}
     */
    private function capturingWarnings(callable $callable): array
    {
        $warnings = [];
        set_error_handler(static function (int $errno, string $message) use (&$warnings): bool {
            if (($errno & E_WARNING) !== 0) {
                $warnings[] = $message;
            }

            return true;
        }, E_WARNING);

        try {
            $result = $callable();
        } finally {
            restore_error_handler();
        }

        return [$result, $warnings];
    }

    public function testTerminateStopsALiveChildWithSigtermByDefault(): void
    {
        $descriptors = [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
        $pipes = [];
        $process = proc_open(['/bin/sleep', '30'], $descriptors, $pipes);
        self::assertTrue(is_resource($process));

        $started = hrtime(true);
        Bounded::terminate($process);
        $elapsedSec = (hrtime(true) - $started) / 1_000_000_000;

        self::assertLessThan(2.0, $elapsedSec, 'terminate must not wait out the 30s sleep');
    }

    public function testTerminateSignalsTheWholeGroupWhenTheChildLeadsIt(): void
    {
        if (!is_executable('/usr/bin/setsid') && !is_executable('/bin/setsid')) {
            self::markTestSkipped('the group-kill grammar requires util-linux setsid(1)');
        }

        $setsid = is_executable('/usr/bin/setsid') ? '/usr/bin/setsid' : '/bin/setsid';
        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $pipes = [];
        $process = proc_open(
            [$setsid, '/bin/sh', '-c', 'sleep 40 & echo $!; trap "" TERM; wait'],
            $descriptors,
            $pipes
        );
        self::assertIsResource($process);

        $line = fgets($pipes[1]);
        self::assertIsString($line);
        self::assertSame(1, preg_match('/^(\d+)$/', trim($line), $matches));
        $grandchildPid = (int)$matches[1];

        // The sleep is forked with DEFAULT dispositions, then the leader
        // shrugs off SIGTERM: a direct proc_terminate would be ignored and
        // proc_close would run out the full 40s wait. The group signal
        // reaches the sleep itself, wait returns, and the tree is gone.
        $start = hrtime(true);
        Bounded::terminate($process);
        $elapsedSec = (hrtime(true) - $start) / 1_000_000_000;

        self::assertLessThan(6.0, $elapsedSec, 'terminate must signal the group, not just the leader');
        $this->assertPidTreeGone($grandchildPid);

        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }
    }

    public function testBoundedResultCarriesNoCommandOrEnvFields(): void
    {
        $actual = [];
        foreach ((new ReflectionClass(BoundedResult::class))->getProperties() as $property) {
            $actual[] = $property->getName();
        }
        sort($actual);

        self::assertSame(['exitCode', 'stderr', 'stdout', 'timedOut'], $actual);
    }

    public function testSubstrateSourceHasNoLoggingSeams(): void
    {
        // The MYSQL_PWD posture requires that NOTHING in this substrate can
        // emit the environment or command it handled: no output, no log, no
        // capture to disk. (Docblock words describing the law are exempt by
        // construction: the pinned tokens are functions, not prose.)
        $source = (string) file_get_contents(dirname(__DIR__, 4) . '/src/Common/Process/Bounded.php');

        foreach (
            [
            'error_log', 'var_dump', 'print_r', 'file_put_contents', 'fputs(', 'fwrite(',
            ] as $forbidden
        ) {
            self::assertStringNotContainsString($forbidden, $source);
        }
    }
}
