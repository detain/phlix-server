<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Common\Process;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Phlix\Common\Process\Detached;

/**
 * E-12 substrate semantics for the canonical detached-spawn grammar.
 *
 * The byte-identity of the two MIGRATED sites is pinned elsewhere
 * ({@see SpawnSiteCorpusTest} vs the pristine capture). What lives here is
 * the grammar's own contract: sentinel opt-in separation, the trailing-list
 * filter, the timeout arms, pid parsing, and the liveness probe.
 *
 * Since S-server-stream-01 the grammar arms pin `setsid` + the
 * `timeout -k <grace> -s TERM` wrapper (kill-after grace), and the stat
 * parser carries the pgrp field behind {@see Detached::isGroupLeader()}.
 */
final class DetachedTest extends TestCase
{
    /**
     * /proc-base stand-ins minted by this test class; every one owns a
     * teardown per the S439 zero-residue law (enforced by the census).
     *
     * @var list<string>
     */
    private array $procBases = [];

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->procBases as $base) {
            foreach (glob($base . '/*') ?: [] as $entry) {
                if (is_dir($entry)) {
                    foreach (glob($entry . '/*') ?: [] as $inner) {
                        @unlink($inner);
                    }
                    @rmdir($entry);
                } else {
                    @unlink($entry);
                }
            }
            @rmdir($base);
        }
        $this->procBases = [];

        parent::tearDown();
    }

    public function testSentinellessGrammarIsTheRecorderShape(): void
    {
        $line = Detached::buildLaunch('ffmpeg -i in.ts rec.mp4', '/logs/rec.log', 0, null);

        self::assertSame(
            "nohup setsid sh -c 'ffmpeg -i in.ts rec.mp4' > '/logs/rec.log' 2>&1 & echo $!",
            $line
        );
        self::assertStringNotContainsString('.complete', $line);
        self::assertStringNotContainsString('.failed', $line);
        self::assertStringNotContainsString('if ', $line);
    }

    public function testSentinelGrammarIsTheFfmpegShape(): void
    {
        $line = Detached::buildLaunch('ffmpeg -y out.ts', '/jobs/o/ffmpeg.log', 0, '/jobs/o');

        self::assertSame(
            'nohup setsid sh -c '
            . "'if ffmpeg -y out.ts; then touch '\\''/jobs/o/.complete'\\''; "
            . "else touch '\\''/jobs/o/.failed'\\''; fi' "
            . "> '/jobs/o/ffmpeg.log' 2>&1 & echo $!",
            $line
        );
    }

    public function testTimeoutArmWrapsBeforeNohup(): void
    {
        $withTimeout = Detached::buildLaunch('cmd', '/log', 7200, null);
        $without = Detached::buildLaunch('cmd', '/log', 0, null);

        // S-server-stream-01: kill-after grace + explicit expiry signal, then
        // setsid so the wrapper's own -k escalation reaches the whole group.
        self::assertStringContainsString('timeout -k 10 -s TERM 7200 sh -c ', $withTimeout);
        self::assertStringNotContainsString('timeout ', $without);
        self::assertStringStartsWith('nohup setsid timeout -k 10 -s TERM 7200 sh -c ', $withTimeout);
    }

    public function testNegativeTimeoutEmitsNoWrapper(): void
    {
        self::assertSame(
            Detached::buildLaunch('cmd', '/log', 0, null),
            Detached::buildLaunch('cmd', '/log', -5, null)
        );
    }

    public function testTrailingCommandsAreFilteredLikeTheHistoricalSite(): void
    {
        $line = Detached::buildLaunch('cmd', '/jobs/x', 0, '/jobs/x', ['a; b', '', null, 42, 'c']);

        // Only non-empty strings ride; empty/null/int entries are dropped.
        self::assertStringContainsString("; a; b; c; else touch", $line);
    }

    public function testTrailingCommandsRequireASentinelDirectory(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Detached::buildLaunch('cmd', '/log', 0, null, ['touch /tmp/late']);
    }

    public function testLogPathAndSentinelDirAreIndependent(): void
    {
        $line = Detached::buildLaunch('cmd', '/other/place.log', 0, '/jobs/x');

        self::assertStringEndsWith("> '/other/place.log' 2>&1 & echo $!", $line);
        self::assertStringContainsString('/jobs/x/.complete', $line);
    }

    #[DataProvider('launchOutputProvider')]
    public function testPidFromLaunchTruthTable(mixed $output, int $expected): void
    {
        self::assertSame($expected, Detached::pidFromLaunch($output));
    }

    /**
     * @return array<string, array{0: mixed, 1: int}>
     */
    public static function launchOutputProvider(): array
    {
        return [
            'plain' => ["4242\n", 4242],
            'padded' => [' 4242 ', 4242],
            'no newline' => ['4242', 4242],
            'garbage leading digits' => ['42abc', 42],
            'empty' => ['', 0],
            'whitespace' => [" \n", 0],
            'null' => [null, 0],
            'int' => [123, 0],
            'bool' => [true, 0],
        ];
    }

    public function testIsAliveRejectsNonPositivePidsWithoutSyscalls(): void
    {
        self::assertFalse(Detached::isAlive(0));
        self::assertFalse(Detached::isAlive(-7));
    }

    public function testIsAliveSeesTheCurrentProcess(): void
    {
        self::assertTrue(Detached::isAlive(getmypid()));
    }

    public function testIsAliveRejectsImplausiblePid(): void
    {
        // pid_max is at most 2^22 on Linux; 999999 < that, but is never taken
        // by this test's process lifetime — the historical probe semantics are
        // "no such process" regardless of which arm (posix /proc) answers.
        self::assertFalse(Detached::isAlive(999999));
    }

    // -----------------------------------------------------------------------
    // S-server-platform-17 liveness arms: zombie state, PID-reuse starttime
    // compare, the /proc-stat double, and the blind-spot fallback.
    // -----------------------------------------------------------------------

    public function testParseProcStatReadsStateAndStarttime(): void
    {
        $parsed = Detached::parseProcStat(self::statLine(1234, 'ffmpeg', 'S', 9876543));

        self::assertNotNull($parsed);
        self::assertSame('S', $parsed['state']);
        self::assertSame(9876543, $parsed['starttime']);
        // field 5 placeholder: the pgrp arm the stream-01 identity gate reads.
        self::assertSame(5, $parsed['pgrp']);
    }

    public function testParseProcStatReadsAnExplicitPgrp(): void
    {
        $parsed = Detached::parseProcStat(self::statLine(1234, 'ffmpeg', 'S', 9876543, 1234));

        self::assertNotNull($parsed);
        self::assertSame(1234, $parsed['pgrp'], 'a setsid leader reports pgrp == pid');
    }

    public function testParseProcStatSplitsAfterTheLastParenthesisInComm(): void
    {
        // comm is "weird) prog" — the parse point must be the CLOSING paren
        // of the field, never an embedded one.
        $parsed = Detached::parseProcStat(self::statLine(4321, 'weird) prog', 'Z', 55555));

        self::assertNotNull($parsed);
        self::assertSame('Z', $parsed['state']);
        self::assertSame(55555, $parsed['starttime']);
    }

    #[DataProvider('malformedStatProvider')]
    public function testParseProcStatRefusesUntrustedContent(string $line, string $why): void
    {
        self::assertNull(Detached::parseProcStat($line), $why);
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function malformedStatProvider(): array
    {
        return [
            'empty' => ['', 'no fields at all'],
            'no parenthesis' => ['1234 ffmpeg S 1 1', 'unterminated comm'],
            'ends at the parenthesis' => ['1234 (ffmpeg)', 'nothing after comm'],
            'missing space after comm' => ['1234 (ffmpeg)S 1 1 1 0 -1 0 0 0 0 0 0 0 0 0 0 20 0 1 0 5', 'delimiter lost'],
            'truncated before field 22' => [
                '1234 (p) ' . implode(' ', array_merge(['S'], array_fill(0, 17, '0'))),
                'starttime field absent',
            ],
            'non-alpha state' => [self::statLine(1234, 'p', '?', 5), 'state char untrusted'],
            'non-numeric starttime' => [self::statLine(1234, 'p', 'S', 'x'), 'starttime unparseable'],
            'non-numeric pgrp' => [self::statLine(1234, 'p', 'S', 5, 'x'), 'pgrp unparseable'],
        ];
    }

    public function testIsAliveReportsAStatDoubleZombieAsDeadEvenForOurOwnPid(): void
    {
        // The double sits on OUR pid with state 'Z': the kernel and the
        // historical signal-0 probe both say "alive" — only the new
        // dead-state arm can answer false. This is the pin for the
        // platform-026 zombie defect.
        $base = $this->makeProcBase();
        $this->writeStatDouble($base, getmypid(), 'Z', 111);

        self::assertTrue(posix_kill(getmypid(), 0), 'sanity: signal-0 still answers alive for a fake zombie');
        self::assertFalse(Detached::isAlive(getmypid(), null, $base));
    }

    public function testIsAliveAcceptsAStatDoubleAliveStateWithoutConsultingTheKernel(): void
    {
        // pid 999999 cannot exist for this process's lifetime, yet a readable
        // 'S' double under the seam must decide "alive" — the stat path wins
        // over the fallback arms when it can speak.
        $base = $this->makeProcBase();
        $this->writeStatDouble($base, 999999, 'S', 222);

        self::assertTrue(Detached::isAlive(999999, null, $base));
    }

    public function testIsAliveReportsAStatDoubleStoppedProcessAsAlive(): void
    {
        // 'T' (job-control stop) is a pause, not an exit — a capture frozen
        // with SIGSTOP must never be declared dead by the state arm.
        $base = $this->makeProcBase();
        $this->writeStatDouble($base, 999999, 'T', 333);

        self::assertTrue(Detached::isAlive(999999, null, $base));
    }

    public function testIsAliveRejectsAReusedPidByStarttimeCompare(): void
    {
        // Same pid, different starttime: the tracked job died and some new
        // process inherited the number. The double lives on our own pid so
        // the mismatch is the ONLY thing that can convict — every other arm
        // would (correctly, for the stranger) say alive.
        $base = $this->makeProcBase();
        $this->writeStatDouble($base, getmypid(), 'S', 777777);

        self::assertTrue(Detached::isAlive(getmypid(), 777777, $base), 'matching stamp must stay alive');
        self::assertFalse(Detached::isAlive(getmypid(), 777778, $base), 'off-by-one stamp is PID reuse');
        self::assertFalse(Detached::isAlive(getmypid(), 0, $base), 'a never-matching stamp convicts reuse');
        self::assertTrue(Detached::isAlive(getmypid(), null, $base), 'null stamp keeps the check off');
    }

    public function testIsAliveFallsBackToLegacyProbeWhenTheStatDoubleIsAbsent(): void
    {
        // Empty proc base: no stat entry anywhere, so the blind-spot law
        // routes to the historical arms — and those are the pre-17 answers.
        $base = $this->makeProcBase();

        self::assertTrue(Detached::isAlive(getmypid(), null, $base));
        self::assertFalse(Detached::isAlive(999999, null, $base));
        // Fallback cannot see starttime: the recorded stamp must not turn a
        // blind spot into a false death claim.
        self::assertTrue(Detached::isAlive(getmypid(), 12345, $base));
    }

    public function testIsAliveRejectsNonPositivePidsEvenWithARecordedStamp(): void
    {
        self::assertFalse(Detached::isAlive(0, 5));
        self::assertFalse(Detached::isAlive(-7, 5));
    }

    public function testStartTimeTicksReadsTheDoubleAndRefusesBlindSpots(): void
    {
        $base = $this->makeProcBase();
        $this->writeStatDouble($base, 4242, 'S', 987654321);

        self::assertSame(987654321, Detached::startTimeTicks(4242, $base));
        self::assertNull(Detached::startTimeTicks(4243, $base), 'absent entry is "no stamp", not death');
        self::assertNull(Detached::startTimeTicks(0, $base));
        self::assertNull(Detached::startTimeTicks(-1, $base));
    }

    // -----------------------------------------------------------------------
    // S-server-stream-01: the group-leadership identity gate behind
    // Recorder's group-signal termination (pgrp == pid).
    // -----------------------------------------------------------------------

    public function testIsGroupLeaderAcceptsALeaderDouble(): void
    {
        $base = $this->makeProcBase();
        $this->writeStatDouble($base, 999999, 'S', 123, 999999);

        self::assertTrue(Detached::isGroupLeader(999999, $base), 'pgrp == pid is the setsid leader shape');
    }

    public function testIsGroupLeaderRejectsANonLeaderDouble(): void
    {
        $base = $this->makeProcBase();
        // Default placeholder pgrp ('5') — a member of someone else's group.
        $this->writeStatDouble($base, 999999, 'S', 123);

        self::assertFalse(Detached::isGroupLeader(999999, $base), 'a non-leader must never be group-signalled');
    }

    public function testIsGroupLeaderRefusesBlindSpotsAndNonPositivePids(): void
    {
        $base = $this->makeProcBase();
        // No stat entry: the blind-spot law answers false (direct-signal fallback).
        self::assertFalse(Detached::isGroupLeader(999999, $base));
        self::assertFalse(Detached::isGroupLeader(0, $base));
        self::assertFalse(Detached::isGroupLeader(-7, $base));
    }

    public function testIsGroupLeaderReadsTheRealProcForOurOwnPid(): void
    {
        if (!is_dir('/proc/1')) {
            $this->markTestSkipped('the harness reads real /proc entries.');
        }

        // PHP's CLI process is a group leader in the test runner (its own
        // session/group under phpunit's proc spawn) is NOT guaranteed — so
        // only demand self-consistency: whatever the answer, it must equal
        // the raw pgrp-vs-pid comparison from the kernel's own line.
        $contents = @file_get_contents('/proc/' . getmypid() . '/stat');
        if ($contents === false) {
            $this->markTestSkipped('own stat entry is unreadable (hidepid?).');
        }
        $parsed = Detached::parseProcStat($contents);
        self::assertNotNull($parsed);

        self::assertSame($parsed['pgrp'] === getmypid(), Detached::isGroupLeader(getmypid()));
    }

    /**
     * S-server-stream-01 ACCEPTANCE PIN: the emitted launch line carries
     * `setsid timeout -k <grace>` — the group-ownership grammar with the
     * kill-after escalation welded to it (phlix-server-stream-001).
     */
    public function testEmittedLaunchLineCarriesTheSetsidKillAfterGrammar(): void
    {
        $launch = Detached::buildLaunch('ffmpeg -i in.ts rec.mp4', '/logs/rec.log', 7200);

        self::assertStringStartsWith(
            'nohup setsid timeout -k ' . Detached::TIMEOUT_KILL_GRACE_SECONDS . ' -s TERM 7200 sh -c ',
            $launch
        );
    }

    public function testOwnPidPassesTheRealStarttimeCompare(): void
    {
        $start = Detached::startTimeTicks(getmypid());

        self::assertNotNull($start, 'own /proc stat must expose starttime on Linux');
        self::assertTrue(Detached::isAlive(getmypid(), $start));
        self::assertFalse(
            Detached::isAlive(getmypid(), $start + 1),
            'a recorded stamp that no longer matches convicts PID reuse against the real proc'
        );
    }

    public function testRealZombieIsReportedDead(): void
    {
        if (!function_exists('pcntl_fork') || !function_exists('posix_kill')) {
            $this->markTestSkipped('pcntl/posix are required for the real-zombie harness.');
        }
        if (!is_dir('/proc/1')) {
            $this->markTestSkipped('the harness reads real /proc entries.');
        }

        $pid = pcntl_fork();
        if ($pid === 0) {
            // Child: die immediately. Nobody reaps it until the finally —
            // the exact non-reaping-supervisor shape the finding names.
            posix_kill(posix_getpid(), SIGKILL);
        }
        self::assertGreaterThan(0, $pid, 'pcntl_fork failed');

        try {
            $state = null;
            for ($attempt = 0; $attempt < 200; $attempt++) {
                $contents = @file_get_contents('/proc/' . $pid . '/stat');
                if ($contents === false) {
                    $state = null; // already fully gone (kernel reaped it)
                    break;
                }
                $parsed = Detached::parseProcStat($contents);
                $state = $parsed === null ? null : $parsed['state'];
                if ($state === 'Z') {
                    break;
                }
                usleep(10000);
            }

            self::assertFalse(
                Detached::isAlive($pid),
                'an exited child must never report alive — neither as a zombie (state arm) nor after reap (probe arms)'
            );

            if ($state === 'Z') {
                // Conviction attribution: with a real zombie on the table,
                // the HISTORICAL probe is the one that gets it wrong — the
                // false answer above can only come from the new dead-state arm.
                self::assertTrue(
                    posix_kill($pid, 0),
                    'signal-0 succeeds on an unreaped task; that blindness is exactly phlix-server-platform-026'
                );
            }
        } finally {
            $status = 0;
            pcntl_waitpid($pid, $status);
        }
    }

    /**
     * A field-correct /proc/<pid>/stat line: state at field 3, pgrp at field 5,
     * starttime at field 22, with fields 4-21 filled by their positional
     * placeholders (so the default pgrp is the literal '5', a NON-leader).
     */
    private static function statLine(
        int $pid,
        string $comm,
        string $state,
        int|string $starttime,
        int|string|null $pgrp = null
    ): string {
        $afterComm = [$state];
        for ($field = 4; $field <= 21; $field++) {
            $afterComm[] = (string) $field;
        }
        if ($pgrp !== null) {
            // field 5 sits at index 2 of the post-comm remainder (index 0 = field 3).
            $afterComm[2] = (string) $pgrp;
        }
        $afterComm[] = (string) $starttime;

        return $pid . ' (' . $comm . ') ' . implode(' ', $afterComm) . ' 0 0 0';
    }

    /**
     * Fresh empty /proc-root stand-in for stat-file doubles.
     */
    private function makeProcBase(): string
    {
        $base = sys_get_temp_dir() . '/phlix_detached_proc_' . bin2hex(random_bytes(6));
        self::assertTrue(mkdir($base, 0700, true));
        $this->procBases[] = $base;

        return $base;
    }

    /**
     * Write a stat-file double under the seam base for one pid.
     */
    private function writeStatDouble(string $base, int $pid, string $state, int $starttime, ?int $pgrp = null): void
    {
        $dir = $base . '/' . $pid;
        self::assertTrue(is_dir($dir) || mkdir($dir, 0700, true));

        self::assertNotFalse(file_put_contents($dir . '/stat', self::statLine($pid, 'detached test (double)', $state, $starttime, $pgrp)));
    }
}
