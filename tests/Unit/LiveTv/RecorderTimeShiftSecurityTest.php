<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\LiveTv;

use Phlix\Common\Logger\StructuredLogger;
use Phlix\LiveTv\LiveTvManager;
use Phlix\LiveTv\Recorder;
use Phlix\LiveTv\TimeShift\DbTimeShiftSessionStore;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Workerman\MySQL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * SV-3.1 f security regression tests for the time-shift buffer writer.
 *
 * Two guards are proven load-bearing here:
 *  1. Command-injection: the REAL {@see Recorder::spawnTimeShiftBuffer()} command
 *     builder must `escapeshellarg`-quote EVERY interpolated value (tuner URL,
 *     segment pattern, playlist path, ffmpeg binary). The detached launch is
 *     captured — never executed — via a protected {@see Recorder::launchDetached()}
 *     override, so a hostile URL/path is asserted against, not run.
 *  2. Path-jail: {@see Recorder::removeBufferDir()} must REFUSE to delete anything
 *     outside the `<storage_path>/timeshift/` subtree (traversal / out-of-jail).
 *
 *
 * @since SV-3.1 f (fix pass)
 */
final class RecorderTimeShiftSecurityTest extends TestCase
{
    /** @return Connection&MockObject */
    private function mockDb(): Connection
    {
        /** @var Connection&MockObject $db */
        $db = $this->createMock(Connection::class);
        return $db;
    }

    /**
     * Hostile tuner URL + buffer-dir pairs that would break out of the ffmpeg
     * command line if any value reached the shell unquoted.
     *
     * @return array<string, array{0:string, 1:string}>
     */
    public static function hostileInputs(): array
    {
        return [
            'semicolon + touch'  => ['http://x/;touch /tmp/pwn', '/var/rec/timeshift/a;rm -rf ~'],
            'command substitution' => ['http://x/$(id)', '/var/rec/timeshift/$(reboot)'],
            'spaces + pipe + amp' => ['http://x/ a | b & c', '/var/rec/timeshift/d e;f'],
            'backticks + quotes' => ['http://x/`id`', "/var/rec/timeshift/g'h\"i"],
        ];
    }

    /**
     * The REAL command builder escapes EVERY interpolated value. Reverting any
     * `escapeshellarg(...)` to a raw interpolation drops the quoted form from the
     * emitted command string, flipping the matching assertion RED.
     */
    #[DataProvider('hostileInputs')]
    public function testSpawnTimeShiftBufferEscapesEveryInterpolatedValue(
        string $hostileUrl,
        string $hostileDir
    ): void {
        $ffmpegPath = '/usr/bin/ffmpeg';
        $recorder = new class (
            $this->mockDb(),
            new DbTimeShiftSessionStore($this->mockDb()),
            '/var/rec',
            0,
            $this->createMock(StructuredLogger::class),
            null,
            $ffmpegPath
        ) extends Recorder {
            public string $capturedCommand = '';

            #[\Override]
            protected function launchDetached(string $ffmpegCmd, string $logFile, ?int $wrapperTimeoutSeconds = null): int
            {
                // Capture the fully-built command WITHOUT executing a shell.
                $this->capturedCommand = $ffmpegCmd;
                return 4242;
            }

            /** Expose the protected builder for the test. */
            public function buildAndCapture(string $streamUrl, string $bufferDir): int
            {
                return $this->spawnTimeShiftBuffer($streamUrl, $bufferDir);
            }
        };

        $pid = $recorder->buildAndCapture($hostileUrl, $hostileDir);
        $this->assertSame(4242, $pid);

        $cmd = $recorder->capturedCommand;
        $this->assertNotSame('', $cmd, 'the command builder ran');

        // Every interpolated value appears ONLY in its escapeshellarg-quoted form.
        $this->assertStringContainsString(
            escapeshellarg($ffmpegPath),
            $cmd,
            'ffmpeg binary path must be shell-quoted'
        );
        $this->assertStringContainsString(
            escapeshellarg($hostileUrl),
            $cmd,
            'tuner stream URL must be shell-quoted (revert escapeshellarg($streamUrl) -> RED)'
        );
        $this->assertStringContainsString(
            escapeshellarg($hostileDir . '/seg_%05d.ts'),
            $cmd,
            'segment pattern (derived from buffer dir) must be shell-quoted'
        );
        $this->assertStringContainsString(
            escapeshellarg($hostileDir . '/' . Recorder::TIMESHIFT_PLAYLIST_NAME),
            $cmd,
            'playlist path (derived from buffer dir) must be shell-quoted'
        );

        // Belt-and-braces: the raw, UNQUOTED "-i <hostileUrl>" must never appear —
        // that is exactly the shape a reverted escapeshellarg would emit.
        $this->assertStringNotContainsString(
            ' -i ' . $hostileUrl . ' ',
            $cmd,
            'the raw unquoted tuner URL must not reach the command line'
        );
    }

    public function testRemoveBufferDirRefusesToDeleteOutsideTheJail(): void
    {
        $storage = sys_get_temp_dir() . '/phlix-jail-' . uniqid('', true);
        $root = $storage . '/timeshift';
        $victim = $storage . '/victim';
        $secret = $victim . '/secret.txt';

        @mkdir($root, 0755, true);
        @mkdir($victim, 0755, true);
        file_put_contents($secret, 'do-not-delete');
        $this->assertFileExists($secret);

        $recorder = new Recorder(
            $this->mockDb(),
            new DbTimeShiftSessionStore($this->mockDb()),
            $storage,
            0,
            $this->createMock(StructuredLogger::class)
        );

        $remove = new ReflectionMethod(Recorder::class, 'removeBufferDir');

        // Case A — a plain out-of-jail absolute path (caught by the string-prefix
        // guard: it does not start with "<storage>/timeshift/").
        $remove->invoke($recorder, $victim);
        $this->assertFileExists($secret, 'out-of-jail path must delete nothing');

        // Case B — a traversal path that string-prefixes the jail root but resolves
        // OUTSIDE it (caught by the realpath guard). This is the case that flips RED
        // if the jail is reverted to a no-op — removeBufferDir would then scandir the
        // resolved <storage>/victim and unlink secret.txt.
        $remove->invoke($recorder, $root . '/../victim');
        $this->assertFileExists($secret, 'traversal out of the jail must delete nothing');

        // A legitimate in-jail buffer dir IS removed (proves the guard is not a
        // blanket refuse-everything no-op).
        $legit = $root . '/sess-legit';
        @mkdir($legit, 0755, true);
        file_put_contents($legit . '/seg_00001.ts', 'x');
        $remove->invoke($recorder, $legit);
        $this->assertDirectoryDoesNotExist($legit, 'a real in-jail buffer dir is removed');

        // Cleanup.
        @unlink($secret);
        @rmdir($victim);
        @rmdir($root);
        @rmdir($storage);
    }

    /* =====================================================================
     * phlix-server-stream-016 (S-server-stream-04) — the time-shift spawn
     * re-vets the stream URL at the moment of use, mirroring the recording
     * path law (minors M-SERVER-81, RecorderStartGuardTest). Before the cure,
     * startTimeShift() handed resolveTunerStreamUrl()'s result straight to
     * ffmpeg: a validate-at-parse/tune-then-late-spawn window in which a
     * rebinding hostname or a persisted `file://`/metadata endpoint would be
     * dialed by the time-shift capture (the SSRF TOCTOU, second door). The
     * refusal keeps the recording path's honesty shape adapted to the
     * time-shift store (which has no FAILED status): nothing launches, no pid
     * is ever recorded, and the just-claimed row + buffer dir are REAPED, so
     * getTimeShift() resolves the session as absent instead of ACTIVE-but-
     * dead. refusalReason never throws — zero new throw sites, no wire moves.
     * ===================================================================== */

    /**
     * DB fake that round-trips one claimed time-shift row (the
     * RecorderTimeShiftBufferTest idiom, extended with the reap): the claim
     * INSERT params are echoed back by SELECTs until a DELETE lands, the
     * two-phase pid UPDATE is reflected, and no real DB is touched.
     *
     * @param array{insert: ?array<int,mixed>, pid_update: mixed, deleted: bool} $state By-ref state bag
     *
     * @return Connection&MockObject
     */
    private function roundTripDb(array &$state): Connection
    {
        /** @var array{insert: list<mixed>|null, pid_update: mixed, deleted: bool} $state */
        $state = ['insert' => null, 'pid_update' => null, 'deleted' => false];

        /** @var Connection&MockObject $db */
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /** @param list<mixed> $params */
            function (string $sql, array $params = []) use (&$state) {
                if (stripos($sql, 'INSERT') === 0) {
                    /** @var list<mixed> $params */
                    $state['insert'] = $params;
                    return null;
                }
                if (stripos($sql, 'UPDATE') === 0 && stripos($sql, 'pid') !== false) {
                    $state['pid_update'] = $params[0];
                    return 1;
                }
                if (stripos($sql, 'SELECT') === 0) {
                    if ($state['insert'] === null || $state['deleted']) {
                        return [];
                    }
                    $p = $state['insert'];
                    return [[
                        'id'              => $p[0],
                        'session_id'      => $p[1],
                        'channel_id'      => $p[2],
                        'buffer_dir'      => $p[3],
                        'pid'             => $state['pid_update'] ?? $p[4],
                        'buffer_start_at' => $p[5],
                        'buffer_end_at'   => $p[6],
                        'window_seconds'  => $p[7],
                        'cursor_position' => $p[8],
                        'status'          => $p[9],
                    ]];
                }
                if (stripos($sql, 'DELETE') === 0) {
                    $state['deleted'] = true;
                    return 1;
                }
                return null;
            }
        );

        return $db;
    }

    /**
     * Recorder whose time-shift spawn seam is a capture sink (no real ffmpeg,
     * ever), tuned to return $spawnPid when reached. Every OTHER method runs
     * its real implementation, so the guard + claim + reap logic under test is
     * the production code.
     *
     * @param Connection&MockObject $db
     * @param list<array{url:string, dir:string}> $spawnCalls Captured spawn args (by ref)
     * @param list<string> $warnings Captured warning copies (by ref)
     * @param array{insert: ?array<int,mixed>, pid_update: mixed, deleted: bool} $state
     *
     * @return Recorder&MockObject
     */
    private function startGuardRecorder(
        string $storage,
        bool $strict,
        string $tunerUrl,
        Connection $db,
        int $spawnPid,
        array &$spawnCalls,
        array &$warnings,
        array &$state
    ): Recorder {
        /** @var StructuredLogger&MockObject $logger */
        $logger = $this->createMock(StructuredLogger::class);
        $logger->method('warning')->willReturnCallback(
            /** @param array<string,mixed> $context */
            function (string $message, array $context = []) use (&$warnings): void {
                $warnings[] = $message;
            }
        );

        /** @var DbTimeShiftSessionStore $store */
        $store = new DbTimeShiftSessionStore($db);

        /** @var LiveTvManager&MockObject $manager */
        $manager = $this->createMock(LiveTvManager::class);
        $manager->method('buildStreamUrlForChannel')->willReturn($tunerUrl);

        /** @var Recorder&MockObject $recorder */
        $recorder = $this->getMockBuilder(Recorder::class)
            ->setConstructorArgs([$db, $store, $storage, 0, $logger, null, '/usr/bin/ffmpeg', $manager, $strict])
            ->onlyMethods(['spawnTimeShiftBuffer'])
            ->getMock();

        $recorder->method('spawnTimeShiftBuffer')->willReturnCallback(
            /** @return int */
            function (string $url, string $dir) use (&$spawnCalls, $spawnPid) {
                $spawnCalls[] = ['url' => $url, 'dir' => $dir];
                return $spawnPid;
            }
        );

        return $recorder;
    }

    /** @return array<string, array{0:string}> */
    public static function untunableTunerUrls(): array
    {
        return [
            // Same hostile shapes as RecorderStartGuardTest, arriving via the
            // tuner resolve path this time: a rebinding hostname that lands on
            // the metadata endpoint, a loopback literal, a scheme-jail victim.
            'metadata endpoint' => ['http://169.254.169.254/latest/meta-data'],
            'loopback literal'  => ['http://127.0.0.1:8080/x.ts'],
            'file scheme'       => ['file:///etc/passwd'],
        ];
    }

    /**
     * The always-on jail refuses at time-shift start in BOTH postures (these
     * URLs are non-tunable even leniently) — reverting the guard leg in
     * startTimeShift() drops a spawn into the sink and flips the counts RED.
     */
    #[DataProvider('untunableTunerUrls')]
    public function testNonTunableTunerUrlRefusesTimeShiftStart(string $tunerUrl): void
    {
        $storage = sys_get_temp_dir() . '/phlix-s04-' . uniqid('', true);
        /** @var list<array{url:string, dir:string}> $spawnCalls */
        $spawnCalls = [];
        /** @var list<string> $warnings */
        $warnings = [];
        /** @var array{insert: ?array<int,mixed>, pid_update: mixed, deleted: bool} $state */
        /** @var array{insert: list<mixed>|null, pid_update: mixed, deleted: bool} $state */
        $state = ['insert' => null, 'pid_update' => null, 'deleted' => false];
        $db = $this->roundTripDb($state);
        $recorder = $this->startGuardRecorder(
            $storage,
            false,
            $tunerUrl,
            $db,
            4242,
            $spawnCalls,
            $warnings,
            $state
        );

        $result = $recorder->startTimeShift('sess-s04', 'ch-1');

        $this->assertRefusedTimeShiftStart($recorder, 'sess-s04', $spawnCalls, $warnings, $state);
        // The response keeps the existing 4-key shape (no wire movement); after
        // the reap it resolves through the session-absent fallback.
        $this->assertSame(
            ['time_shift_id', 'stream_url', 'buffer_start', 'buffer_end'],
            array_keys($result)
        );
        $this->cleanupStorage($storage);
    }

    /**
     * Strict posture refuses the RFC1918 literal the lenient default tolerates
     * — proves the shipped strict policy (S-server-stream-06) threads through
     * to the time-shift spawn, not just the recording one.
     */
    public function testStrictPolicyRefusesPrivateLiteralAtTimeShiftStart(): void
    {
        $storage = sys_get_temp_dir() . '/phlix-s04-' . uniqid('', true);
        /** @var list<array{url:string, dir:string}> $spawnCalls */
        $spawnCalls = [];
        /** @var list<string> $warnings */
        $warnings = [];
        /** @var array{insert: ?array<int,mixed>, pid_update: mixed, deleted: bool} $state */
        /** @var array{insert: list<mixed>|null, pid_update: mixed, deleted: bool} $state */
        $state = ['insert' => null, 'pid_update' => null, 'deleted' => false];
        $db = $this->roundTripDb($state);
        $recorder = $this->startGuardRecorder(
            $storage,
            true,
            'http://10.5.8.9:8080/x.ts',
            $db,
            4242,
            $spawnCalls,
            $warnings,
            $state
        );

        $recorder->startTimeShift('sess-s04-strict', 'ch-1');

        $this->assertRefusedTimeShiftStart($recorder, 'sess-s04-strict', $spawnCalls, $warnings, $state);
        $this->cleanupStorage($storage);
    }

    /**
     * Positive control (mirrors testPrivateLiteralStillSpawnsUnderTheRelaxed
     * Default on the recording side): the guard must not refuse what the
     * posture allows — the spawn seam is reached and the session survives.
     */
    public function testTunableUrlStillSpawnsUnderTheRelaxedDefault(): void
    {
        $storage = sys_get_temp_dir() . '/phlix-s04-' . uniqid('', true);
        /** @var list<array{url:string, dir:string}> $spawnCalls */
        $spawnCalls = [];
        /** @var list<string> $warnings */
        $warnings = [];
        /** @var array{insert: ?array<int,mixed>, pid_update: mixed, deleted: bool} $state */
        /** @var array{insert: list<mixed>|null, pid_update: mixed, deleted: bool} $state */
        $state = ['insert' => null, 'pid_update' => null, 'deleted' => false];
        $db = $this->roundTripDb($state);
        $recorder = $this->startGuardRecorder(
            $storage,
            false,
            'http://10.5.8.9:8080/x.ts',
            $db,
            4242,
            $spawnCalls,
            $warnings,
            $state
        );

        $recorder->startTimeShift('sess-s04-ok', 'ch-1');

        $this->assertCount(1, $spawnCalls, 'the relaxed posture tolerates RFC1918 literals (guard law)');
        $this->assertSame('http://10.5.8.9:8080/x.ts', $spawnCalls[0]['url']);
        $this->assertSame(4242, $state['pid_update'], 'the real capture pid lands on the row');
        $this->assertFalse($state['deleted'], 'a started session is not reaped');
        $live = $recorder->getTimeShift('sess-s04-ok');
        $this->assertIsArray($live, 'a started session resolves as live');
        $this->assertNotContains('Stream URL refused at time-shift start', $warnings);
        $recorder->stopTimeShift('sess-s04-ok');
        $this->cleanupStorage($storage);
    }

    /**
     * @param list<array{url:string, dir:string}> $spawnCalls
     * @param list<string> $warnings
     * @param array{insert: ?array<int,mixed>, pid_update: mixed, deleted: bool} $state
     */
    private function assertRefusedTimeShiftStart(
        Recorder $recorder,
        string $sessionId,
        array $spawnCalls,
        array $warnings,
        array $state
    ): void {
        $this->assertCount(0, $spawnCalls, 'a refused tuner URL must NEVER reach the capture spawn');
        $this->assertNull($state['pid_update'], 'no capture pid may ever be recorded for a refused start');
        $this->assertTrue($state['deleted'], 'the just-claimed row must be reaped (no ACTIVE-but-dead session)');
        $this->assertNull(
            $recorder->getTimeShift($sessionId),
            'a refused session must not resolve as live on this worker or via the store'
        );
        $this->assertContains(
            'Stream URL refused at time-shift start',
            $warnings,
            'the refusal copy is logged (mirrors the recording-path refusal)'
        );
    }

    private function cleanupStorage(string $storage): void
    {
        foreach ((array) glob($storage . '/timeshift/*') as $dir) {
            if (is_string($dir) && is_dir($dir)) {
                foreach ((array) glob($dir . '/*') as $f) {
                    if (is_string($f)) {
                        @unlink($f);
                    }
                }
                @rmdir($dir);
            }
        }
        @rmdir($storage . '/timeshift');
        @rmdir($storage);
    }
}
