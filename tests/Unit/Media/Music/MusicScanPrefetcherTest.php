<?php

/**
 * Phlix media server test: Media\Music.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

/**
 * S122(b) — the read-ahead pool: the CAP, the measurement behind it, and the
 * never-block / never-influence-the-index guarantees.
 *
 * The cap tests are the point of this file. The whole justification for the pool is a
 * measurement (1.73x at 4 readers, **0.59x at 8** — worse than serial), and a
 * measurement that lives only in a comment gets "optimised" away by the next person who
 * assumes more parallelism is better. So the number is asserted, and so is the presence
 * of its citation in the source.
 *
 * S-library-053 (finding phlix-server-library-070) adds the three pins on the
 * opened-but-pipeless guard branch at the bottom of the class, and with them the
 * namespaced `proc_open()` shadow below: that branch is the half-succeeded spawn, and no
 * argument a test can pass reaches it, so the seam is declared the way this repo already
 * declares its other spawn seams (tests/Unit/LiveTv/RecorderGroupTerminateTest.php,
 * tests/Unit/Common/Process/SpawnSiteCorpusTest.php). The file therefore carries BOTH
 * namespaces in bracketed form — the production one to hold the shadow, the test one to
 * hold the class.
 *
 * @internal
 */

namespace Phlix\Media\Music {

    use Phlix\Tests\Unit\Media\Music\MusicScanPrefetcherTest;

    /**
     * Shadows the global `proc_open()` for `MusicScanPrefetcher::open()` ONLY.
     *
     * PHP resolves an unqualified call inside a namespace to a namespaced function when
     * one exists, and `MusicScanPrefetcher` lives in this namespace — where it holds the
     * only `proc_open()` call site in all of `Phlix\Media\Music` (verified by grep, and
     * pinned by the hits assertion in every test that arms this). While unarmed the call
     * delegates to the real `proc_open()` with its arguments untouched, so the pool's
     * normal tests keep spawning real children exactly as they always did; the shadow is
     * inert, not a stub.
     *
     * Armed, it manufactures the one spawn state the guard was written for and no real
     * fork can be coaxed into on demand:
     *
     *  - `SEAM_PIPELESS_CHILD` — a REAL child that outlives the call, with an EMPTY pipes
     *    array handed to the class. The seam closes its own copy of the write end, so the
     *    only thing left alive afterwards is the child — which is precisely the orphan the
     *    guard owes a `proc_terminate()` + `proc_close()`.
     *  - `SEAM_FALSE_WITH_LIVE_PIPE` — no process at all, but a live fd handed back. The
     *    seam keeps a second reference to that fd, which is what makes the assertion
     *    non-vacuous: PHP releases an unclosed stream at scope end, so without the extra
     *    reference a leaked fd would close itself and a green run would prove nothing.
     *    Held by the seam, the fd stays open unless the guard itself closes it.
     *
     * @param array<array-key, mixed>    $descriptors   The class' descriptor spec.
     * @param array<array-key, mixed>    $pipes         Pipes handed back to the class.
     * @param string|null                $cwd           Forwarded verbatim when delegating.
     * @param array<array-key, mixed>|null $env         Forwarded verbatim when delegating.
     * @param array<array-key, mixed>    $other_options Forwarded verbatim when delegating.
     *
     * @return mixed A real process resource or false, per the armed mode — or exactly what
     *               the global `proc_open()` would have returned while unarmed.
     */
    function proc_open(
        array|string $command,
        array $descriptors,
        array &$pipes,
        ?string $cwd = null,
        ?array $env = null,
        array $other_options = []
    ): mixed {
        $mode = $GLOBALS['SLIB053_MODE'] ?? null;

        if (!is_string($mode)) {
            return \proc_open($command, $descriptors, $pipes, $cwd, $env, $other_options);
        }

        $GLOBALS['SLIB053_HITS'] = (int) ($GLOBALS['SLIB053_HITS'] ?? 0) + 1;

        if ($mode === MusicScanPrefetcherTest::SEAM_PIPELESS_CHILD) {
            $realPipes = [];
            $proc = \proc_open($command, $descriptors, $realPipes, $cwd, $env, $other_options);
            $pipes = [];

            if (is_resource($proc)) {
                $status = \proc_get_status($proc);
                $pids = (array) ($GLOBALS['SLIB053_PIDS'] ?? []);
                $pids[] = (int) $status['pid'];
                $GLOBALS['SLIB053_PIDS'] = $pids;

                if (isset($realPipes[0]) && is_resource($realPipes[0])) {
                    fclose($realPipes[0]);
                }
            }

            return $proc;
        }

        // SEAM_FALSE_WITH_LIVE_PIPE: no child, but an fd the class now owns.
        $pipes = [];
        $stray = fopen('/dev/null', 'rb');

        if (is_resource($stray)) {
            $GLOBALS['SLIB053_STRAY'] = $stray;
            $pipes[0] = $stray;
        }

        return false;
    }
}

namespace Phlix\Tests\Unit\Media\Music {

    use Phlix\Media\Music\MusicScanPrefetcher;
    use PHPUnit\Framework\TestCase;
    use Psr\Log\NullLogger;

    /**
     * @internal
     */
    final class MusicScanPrefetcherTest extends TestCase
    {
        /** Readers-in-flight target the S-library-053 pins arm the pool with. */
        public const POOLED_READERS = MusicScanPrefetcher::MAX_READERS;

        /** Children `open()` tries to spawn at {@see self::POOLED_READERS}. */
        public const EXPECTED_SPAWNS = MusicScanPrefetcher::MAX_READERS - 1;

        /** See the shadow above: a real child, no pipes. */
        public const SEAM_PIPELESS_CHILD = 'pipeless_child';

        /** See the shadow above: no child, a live fd. */
        public const SEAM_FALSE_WITH_LIVE_PIPE = 'false_with_live_pipe';

        /** @var list<string> Paths to clean up. */
        private array $paths = [];

        #[\Override]
        protected function tearDown(): void
        {
            // A pre-cure run leaves real orphans and a live fd behind BY DESIGN — that is
            // what the red-first capture is. Never let one test's red stack children onto
            // the next one's counts.
            unset($GLOBALS['SLIB053_MODE']);

            foreach ((array) ($GLOBALS['SLIB053_PIDS'] ?? []) as $pid) {
                $pid = (int) $pid;
                if ($pid <= 0) {
                    continue;
                }

                if (function_exists('posix_kill') && defined('SIGKILL')) {
                    @posix_kill($pid, SIGKILL);
                }

                if (function_exists('pcntl_waitpid') && defined('WNOHANG')) {
                    $status = 0;
                    @pcntl_waitpid($pid, $status, WNOHANG);
                }
            }

            $stray = $GLOBALS['SLIB053_STRAY'] ?? null;
            if (is_resource($stray)) {
                @fclose($stray);
            }

            unset(
                $GLOBALS['SLIB053_PIDS'],
                $GLOBALS['SLIB053_STRAY'],
                $GLOBALS['SLIB053_HITS']
            );

            foreach ($this->paths as $path) {
                if (is_file($path) || file_exists($path)) {
                    @unlink($path);
                }
            }
            $this->paths = [];

            parent::tearDown();
        }

        /**
         * AC 3 — concurrency is bounded at 4, and the bound is not a guess.
         *
         * Every value at or above the cap clamps DOWN to 4 and every value at or below 1
         * clamps UP to 1 (1 = the pre-S122 scanner, which is always one reader).
         */
        public function testTheConcurrencyCapIsFourAndEverythingAboveItClampsDown(): void
        {
            self::assertSame(4, MusicScanPrefetcher::MAX_READERS, 'the cap is 4 — measured, see below');

            self::assertSame(1, MusicScanPrefetcher::clampReaders(-99));
            self::assertSame(1, MusicScanPrefetcher::clampReaders(0));
            self::assertSame(1, MusicScanPrefetcher::clampReaders(1));
            self::assertSame(2, MusicScanPrefetcher::clampReaders(2));
            self::assertSame(3, MusicScanPrefetcher::clampReaders(3));
            self::assertSame(4, MusicScanPrefetcher::clampReaders(4));
            self::assertSame(4, MusicScanPrefetcher::clampReaders(5), '5 must clamp to 4');
            self::assertSame(4, MusicScanPrefetcher::clampReaders(8), '8 measured 0.59x — WORSE than serial');
            self::assertSame(4, MusicScanPrefetcher::clampReaders(16));
            self::assertSame(4, MusicScanPrefetcher::clampReaders(PHP_INT_MAX));
        }

        /**
         * AC 3 — the measurement is CITED IN THE CODE, not just honoured by it.
         *
         * A bare `min(4, …)` is indistinguishable from a magic number, and a magic number is
         * what gets raised. This asserts that the class carries the figures that justify the
         * cap — the 1.73x, the 0.59x collapse at 8, and the reason (a single latency-bound
         * spindle) — so that raising `MAX_READERS` requires deleting an explicit,
         * falsifiable claim rather than editing a lone integer.
         */
        public function testTheCapCitesTheMeasurementThatJustifiesIt(): void
        {
            $source = file_get_contents((new \ReflectionClass(MusicScanPrefetcher::class))->getFileName() ?: '');
            self::assertIsString($source);

            foreach (['1.73x', '0.59x', '117.0', '67.7', '197.8'] as $figure) {
                self::assertStringContainsString(
                    $figure,
                    $source,
                    'MusicScanPrefetcher must cite the measured figure ' . $figure . '. If the cap is '
                    . 'ever changed, replace these numbers with the NEW measurement — do not delete them.'
                );
            }

            self::assertStringContainsString(
                'rotational',
                $source,
                'the WHY (a single rotational spindle, latency-bound at queue depth 0.14) has to '
                . 'travel with the numbers, or a future reader will assume the cap was arbitrary'
            );
        }

        /**
         * `config/scanner.php` can LOWER the concurrency but never raise it above the cap.
         */
        public function testConfigCanLowerTheConcurrencyButNeverRaiseItPastTheCap(): void
        {
            self::assertSame(4, MusicScanPrefetcher::configuredReaders([]), 'absent key means the default');
            self::assertSame(1, MusicScanPrefetcher::configuredReaders(['music_read_concurrency' => 1]));
            self::assertSame(3, MusicScanPrefetcher::configuredReaders(['music_read_concurrency' => 3]));
            self::assertSame(
                4,
                MusicScanPrefetcher::configuredReaders(['music_read_concurrency' => 32]),
                'a config file must not be able to raise the cap'
            );
            self::assertSame(
                4,
                MusicScanPrefetcher::configuredReaders(['music_read_concurrency' => 'nonsense']),
                'a non-numeric value degrades to the default, never to 0 or to an unbounded value'
            );
            self::assertSame(2, MusicScanPrefetcher::configuredReaders(['music_read_concurrency' => '2']));
        }

        /**
         * The shipped `config/scanner.php` default is the measured optimum, and the file
         * carries the measurement too — the config file is where an operator looks first.
         */
        public function testTheShippedConfigDefaultIsTheMeasuredOptimum(): void
        {
            $config = require dirname(__DIR__, 4) . '/config/scanner.php';
            self::assertIsArray($config);
            self::assertSame(4, $config['music_read_concurrency'] ?? null);

            $source = file_get_contents(dirname(__DIR__, 4) . '/config/scanner.php');
            self::assertIsString($source);
            self::assertStringContainsString('1.73x', $source);
            self::assertStringContainsString('0.59x', $source);
        }

        /**
         * A concurrency of 1 means NO POOL AT ALL — byte-for-byte the pre-S122 scanner, and
         * the kill switch for a mount where the page cache is defeated (`direct_io`).
         */
        public function testAConcurrencyOfOneSpawnsNothingAndSubmitIsInert(): void
        {
            $prefetcher = new MusicScanPrefetcher(new NullLogger(), 1);
            $prefetcher->open();

            self::assertSame(0, $prefetcher->poolSize(), 'no children');
            self::assertSame(1, $prefetcher->readersInFlight(), 'the scanner itself is the one reader');

            $prefetcher->submit(__FILE__);
            $prefetcher->drain();

            self::assertSame(
                ['submitted' => 0, 'dropped' => 0, 'readers_in_flight' => 1],
                $prefetcher->stats(),
                'with no pool there is nothing to submit to and nothing to drop'
            );

            $prefetcher->close();
        }

        /**
         * The pool is `readers - 1` children, because the scanner is the other reader.
         */
        public function testThePoolIsOneSmallerThanTheReadersInFlightTarget(): void
        {
            foreach ([2 => 1, 3 => 2, 4 => 3] as $readers => $expectedPool) {
                $prefetcher = new MusicScanPrefetcher(new NullLogger(), $readers);
                $prefetcher->open();

                self::assertSame($expectedPool, $prefetcher->poolSize(), 'readers=' . $readers);
                self::assertSame($readers, $prefetcher->readersInFlight(), 'readers=' . $readers);

                $prefetcher->close();
                self::assertSame(0, $prefetcher->poolSize(), 'close() must reap every child');
            }
        }

        /**
         * A path is handed to a child and counted; a path that cannot be a filesystem path
         * is refused without reaching one.
         *
         * The NUL check matters because the wire protocol IS NUL-delimited: a path
         * containing NUL would desynchronise the child's stream and make it warm garbage.
         */
        public function testSubmitCountsRealPathsAndRefusesImpossibleOnes(): void
        {
            $prefetcher = new MusicScanPrefetcher(new NullLogger(), 2);
            $prefetcher->open();
            self::assertSame(1, $prefetcher->poolSize());

            $prefetcher->submit(__FILE__);
            $prefetcher->submit('');
            $prefetcher->submit("/tmp/has\0nul.mp3");
            $prefetcher->drain();

            $stats = $prefetcher->stats();
            self::assertSame(1, $stats['submitted'], 'only the real path is submitted');
            self::assertSame(0, $stats['dropped']);

            $prefetcher->close();
        }

        /**
         * ⚠ THE SAFETY PROPERTY: `submit()` NEVER BLOCKS, even when a child is wedged on a
         * read that will never return.
         *
         * A reader stuck on a FIFO with no writer stops draining its stdin; the pipe fills at
         * the kernel buffer size; every further submit is then DROPPED rather than blocking
         * the scanner. A dropped prefetch is invisible — the scanner reads that file itself —
         * whereas a blocked submit would freeze the whole scan behind a warmer that has no
         * business being on the critical path.
         */
        public function testSubmitDropsWorkRatherThanBlockingWhenAReaderIsWedged(): void
        {
            if (!function_exists('posix_mkfifo')) {
                self::markTestSkipped('posix_mkfifo() is required to wedge a reader deterministically');
            }

            $fifo = sys_get_temp_dir() . '/phlix_s122_fifo_' . bin2hex(random_bytes(6));
            self::assertTrue(posix_mkfifo($fifo, 0o600), 'the fixture needs a FIFO');
            $this->paths[] = $fifo;

            $prefetcher = new MusicScanPrefetcher(new NullLogger(), 2);
            $prefetcher->open();
            self::assertSame(1, $prefetcher->poolSize());

            // The child blocks inside fopen() on the FIFO and stops reading its stdin.
            $prefetcher->submit($fifo);

            // Now overrun the pipe. Each path is ~100 bytes and a pipe buffer is 64 KiB, so
            // well under 2,000 submits must start dropping. If submit() blocked, this test
            // would hang instead of failing — which is itself the signal.
            $filler = sys_get_temp_dir() . '/phlix_s122_' . str_repeat('x', 80) . '.mp3';
            $start = hrtime(true);
            for ($i = 0; $i < 2000; $i++) {
                $prefetcher->submit($filler);
            }
            $elapsedMs = (hrtime(true) - $start) / 1_000_000.0;

            $stats = $prefetcher->stats();
            self::assertGreaterThan(0, $stats['dropped'], 'a wedged reader must cause DROPS, not blocking');
            self::assertLessThan(
                5_000.0,
                $elapsedMs,
                '2,000 submits against a wedged reader must still return promptly (measured well under 1 s)'
            );

            $prefetcher->close();
        }

        /**
         * A BUSY child is skipped in favour of a free one, rather than the work being
         * dropped.
         *
         * That is the difference between a pool and a queue: with one reader wedged on a
         * FIFO and one free, every submit must still land. It exercises the round-robin's
         * "this child's buffer is not empty, try the next" arm, which a single-child pool
         * cannot reach.
         */
        public function testABusyReaderIsSkippedInFavourOfAFreeOne(): void
        {
            if (!function_exists('posix_mkfifo')) {
                self::markTestSkipped('posix_mkfifo() is required to wedge a reader deterministically');
            }

            $fifo = sys_get_temp_dir() . '/phlix_s122_fifo2_' . bin2hex(random_bytes(6));
            self::assertTrue(posix_mkfifo($fifo, 0o600));
            $this->paths[] = $fifo;

            $prefetcher = new MusicScanPrefetcher(new NullLogger(), 3);
            $prefetcher->open();
            self::assertSame(2, $prefetcher->poolSize(), 'two children, so one can wedge and one stay free');

            // Wedge one child inside fopen() on the FIFO.
            $prefetcher->submit($fifo);

            // Now hand out real work. The free child drains it, so nothing may be dropped
            // even though one child never takes another path again.
            for ($i = 0; $i < 200; $i++) {
                $prefetcher->submit(__FILE__);
                $prefetcher->drain();
            }

            $stats = $prefetcher->stats();
            self::assertSame(
                0,
                $stats['dropped'],
                'a wedged child must be SKIPPED, not cause drops, while another child is free'
            );
            self::assertSame(201, $stats['submitted']);

            $prefetcher->close();
        }

        /**
         * A child that has exited is retired from the pool instead of being written to
         * forever.
         *
         * Driven with a reader program that exits immediately: the first writes succeed into
         * the pipe buffer, then the kernel tears the pipe down and `fwrite()` reports
         * failure, at which point the pool must drop that child. Without the retirement the
         * pool would keep a dead handle and every later submit would fail silently.
         */
        public function testAReaderThatExitsImmediatelyIsRetiredFromThePool(): void
        {
            $script = sys_get_temp_dir() . '/phlix_s122_exit_' . bin2hex(random_bytes(6)) . '.php';
            file_put_contents($script, "<?php\nexit(0);\n");
            $this->paths[] = $script;

            $prefetcher = new MusicScanPrefetcher(new NullLogger(), 2, $script);
            $prefetcher->open();
            self::assertSame(1, $prefetcher->poolSize());

            // Keep writing until the pool notices the child is gone. A pipe buffer is 64 KiB,
            // so this converges quickly; the bound keeps a hang from looking like a pass.
            $deadline = hrtime(true) + 10_000_000_000;
            while ($prefetcher->poolSize() > 0 && hrtime(true) < $deadline) {
                $prefetcher->submit(__FILE__);
                $prefetcher->drain();
            }

            self::assertSame(
                0,
                $prefetcher->poolSize(),
                'a dead child must be retired, not written to for the rest of the scan'
            );
            self::assertSame(
                1,
                $prefetcher->readersInFlight(),
                'with the pool emptied, the scanner is the only reader left — exactly the pre-S122 shape'
            );

            // And the pool stays inert rather than throwing.
            $prefetcher->submit(__FILE__);
            $prefetcher->drain();
            $prefetcher->close();
        }

        /**
         * The reader program really does read the file it is given — verified from the
         * kernel's own counters (`/proc/<pid>/io` `rchar`), not from the program's word.
         *
         * This is the one assertion that proves the pool does anything at all. It exercises
         * `scripts/prefetch-audio-headers.php` end to end over its real NUL-delimited
         * protocol.
         */
        public function testTheReaderProgramActuallyReadsTheFileItIsGiven(): void
        {
            $script = MusicScanPrefetcher::readerScript();
            self::assertFileExists($script, 'the reader program must ship with the pool');

            $fixture = sys_get_temp_dir() . '/phlix_s122_read_' . bin2hex(random_bytes(6)) . '.mp3';
            // An ID3v2.3 header declaring a 200 KB tag, then 200 KB of body: enough that a
            // read is unmistakable in the counters.
            $declared = 200 * 1024;
            $header = 'ID3' . "\x03\x00" . "\x00"
                . chr(($declared >> 21) & 0x7F) . chr(($declared >> 14) & 0x7F)
                . chr(($declared >> 7) & 0x7F) . chr($declared & 0x7F);
            file_put_contents($fixture, $header . str_repeat("\x00", $declared + 4096));
            $this->paths[] = $fixture;

            $pipes = [];
            $proc = proc_open(
                [PHP_BINARY, $script],
                [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
                $pipes
            );
            self::assertIsResource($proc);

            $status = proc_get_status($proc);
            $pid = (int) $status['pid'];
            self::assertGreaterThan(0, $pid);

            $ioFile = '/proc/' . $pid . '/io';
            if (!is_readable($ioFile)) {
                fclose($pipes[0]);
                proc_terminate($proc);
                proc_close($proc);
                self::markTestSkipped('/proc/<pid>/io is unavailable, so the read cannot be measured');
            }

            $before = $this->rchar($ioFile);
            fwrite($pipes[0], $fixture . "\0");
            fflush($pipes[0]);

            $after = $before;
            $deadline = hrtime(true) + 10_000_000_000;
            while (hrtime(true) < $deadline) {
                $after = $this->rchar($ioFile);
                if ($after - $before >= $declared) {
                    break;
                }
                usleep(5000);
            }

            fclose($pipes[0]);
            proc_terminate($proc);
            proc_close($proc);

            self::assertGreaterThanOrEqual(
                $declared,
                $after - $before,
                'the reader must actually read the declared ID3v2 tag region — it decodes the length '
                . 'from the file header rather than guessing, so a fixed-size read would fail here'
            );
        }

        /**
         * A missing reader program disables the pool instead of failing the scan.
         */
        public function testAMissingReaderProgramDisablesThePoolWithoutThrowing(): void
        {
            $prefetcher = new MusicScanPrefetcher(
                new NullLogger(),
                4,
                '/nonexistent/phlix/prefetch-audio-headers.php'
            );

            $prefetcher->open();

            self::assertSame(0, $prefetcher->poolSize());
            self::assertSame(1, $prefetcher->readersInFlight());

            $prefetcher->submit(__FILE__);
            self::assertSame(0, $prefetcher->stats()['submitted']);

            $prefetcher->close();
        }

        /**
         * The reader program is where the pool says it is.
         */
        public function testTheReaderScriptPathResolvesInsideTheRepository(): void
        {
            self::assertSame(
                dirname(__DIR__, 4) . '/scripts/prefetch-audio-headers.php',
                MusicScanPrefetcher::readerScript()
            );
        }

        // ─────────────────────────────────────────────────────────────────────────────
        // S-library-053 — finding phlix-server-library-070.
        //
        // `open()`'s guard refused a half-succeeded spawn and then WALKED AWAY FROM IT:
        //
        //     if (!is_resource($proc) || !isset($pipes[0]) || !is_resource($pipes[0])) {
        //         $this->logger->warning(…);
        //         continue;                      // ← child, zombie and fd all still live
        //     }
        //
        // Refusing the child is correct; forgetting it is not. The pool is opened once per
        // `scanDirectory()` call by a RESIDENT scan worker, so every hit is an orphan that
        // outlives the scan, a zombie that nobody will ever reap, and — in the fd case — a
        // handle that never returns to the table. Nothing here is recovered by `close()`,
        // which walks `$this->procs`: the refused spawn was deliberately never added to it.
        //
        // These three pins are the first to reach the branch at all (the finding's own note
        // about the pre-existing tests at :376-397). Each one asserts the SEAM HIT COUNT
        // before it asserts anything about the leak, because a pin that silently failed to
        // arm would pass for the wrong reason — the S-shell-017/033/038 review law.
        // ─────────────────────────────────────────────────────────────────────────────

        /**
         * The opened-but-pipeless child must be terminated AND reaped before `continue`.
         *
         * The seam hands `open()` a real process and an empty pipes array, and the child it
         * spawns ignores stdin entirely (`sleep`), so it cannot exit on its own: the ONLY
         * route from "spawned" to "gone" is the guard's own `proc_terminate()` +
         * `proc_close()`. Asserting the pid has left `/proc` therefore measures the cure
         * rather than the child's manners, and it fails on the pre-cure branch, where the
         * orphan is still running under this very worker.
         */
        public function testTheOpenedButPipelessGuardTerminatesAndReapsItsChild(): void
        {
            $this->requireProcTable();

            $childrenBefore = $this->ourLiveChildren();
            $fdsBefore = $this->openFdCount();

            $prefetcher = new MusicScanPrefetcher(new NullLogger(), self::POOLED_READERS, $this->sleeperScript());

            $this->armSeam(self::SEAM_PIPELESS_CHILD);
            try {
                $prefetcher->open();
            } finally {
                $this->disarmSeam();
            }

            self::assertSame(
                self::EXPECTED_SPAWNS,
                $this->seamHits(),
                'the seam must intercept every spawn in the pool — a pin that never reaches the '
                . 'guard branch cannot describe it'
            );
            self::assertSame(
                self::EXPECTED_SPAWNS,
                count($this->seamPids()),
                'every refused spawn must have been a REAL child, not a spawn that failed outright'
            );
            self::assertSame(
                0,
                $prefetcher->poolSize(),
                'a pipeless child is still refused: the cure reaps it, it does not start pooling it'
            );

            foreach ($this->seamPids() as $pid) {
                self::assertFalse(
                    $this->childStillOurs($pid),
                    'child ' . $pid . ' outlived the guard branch. open() refused it for want of a '
                    . 'pipe and left the process — and its zombie, once it dies — owned by nobody in '
                    . 'a worker that runs this once per scan: phlix-server-library-070.'
                );
            }

            self::assertSame(
                $childrenBefore,
                $this->ourLiveChildren(),
                'the worker must be left holding exactly the children it had before the refused spawns'
            );
            self::assertSame(
                $fdsBefore,
                $this->openFdCount(),
                'and exactly the open descriptors it had before them'
            );

            $prefetcher->close();
        }

        /**
         * The other half of the same guard: a spawn that produced NO process but DID hand
         * back a live fd must have that fd closed before `continue`.
         *
         * The seam keeps its own reference to the fd for exactly this reason. PHP frees an
         * unclosed stream when the last reference to it goes, and the guard's `$pipes` is a
         * local — so on the pre-cure branch the fd would quietly close itself at `open()`'s
         * return and this pin would be green without the guard ever touching it. Held twice,
         * `is_resource()` after the call reports the guard's action and nothing else.
         */
        public function testTheGuardClosesALivePipeHandedBackByAFailedSpawn(): void
        {
            $this->requireProcTable();

            $fdsBefore = $this->openFdCount();

            $prefetcher = new MusicScanPrefetcher(new NullLogger(), self::POOLED_READERS, $this->sleeperScript());

            $this->armSeam(self::SEAM_FALSE_WITH_LIVE_PIPE);
            try {
                $prefetcher->open();
            } finally {
                $this->disarmSeam();
            }

            self::assertSame(
                self::EXPECTED_SPAWNS,
                $this->seamHits(),
                'the seam must have been reached once per pool slot, or the fd below was never the guard\'s to close'
            );

            $stray = $this->seamStrayPipe();
            self::assertIsResource(
                $stray,
                'the fixture must hand the guard a LIVE fd — an already-dead one makes this pin vacuous'
            );
            self::assertSame(
                0,
                $prefetcher->poolSize(),
                'no process came back, so nothing may have been pooled'
            );

            $fdsAfter = $this->openFdCount();

            // The guard owns the fd it was handed. If it closed it, the seam's surviving
            // reference reports a closed stream; if it did not, the fd is still in the table.
            self::assertFalse(
                is_resource($stray),
                'the guard took a descriptor from a failed spawn and continued without closing it: '
                . 'the fd is still open in the seam\'s reference, which is the leak '
                . 'phlix-server-library-070 describes'
            );
            self::assertSame(
                $fdsBefore,
                $fdsAfter,
                'and the descriptor table must be back to where it started'
            );

            $prefetcher->close();
        }

        /**
         * The finding's actual blast radius: this is a resident worker, so the cost is per
         * HIT, not per process. Six refused pool opens must leave the worker exactly as it
         * was found.
         *
         * Pre-cure this grows by {@see self::EXPECTED_SPAWNS} orphans every round and never
         * stops; the assertion is inside the loop so the round that first moves the count is
         * the round that fails.
         */
        public function testRepeatedPipelessHitsDoNotGrowTheWorkersChildOrFdCount(): void
        {
            $this->requireProcTable();

            $script = $this->sleeperScript();
            $childrenBefore = $this->ourLiveChildren();
            $fdsBefore = $this->openFdCount();

            for ($round = 0; $round < 6; $round++) {
                $prefetcher = new MusicScanPrefetcher(new NullLogger(), self::POOLED_READERS, $script);

                $this->armSeam(self::SEAM_PIPELESS_CHILD);
                try {
                    $prefetcher->open();
                } finally {
                    $this->disarmSeam();
                }

                self::assertSame(
                    self::EXPECTED_SPAWNS,
                    $this->seamHits(),
                    'round ' . $round . ' must really have hit the guard branch'
                );

                $prefetcher->close();

                self::assertSame(
                    $childrenBefore,
                    $this->ourLiveChildren(),
                    'round ' . $round . ' grew the worker\'s child table: ' . count($this->seamPids())
                    . ' refused spawns were left behind. One scan is invisible; a thousand of them '
                    . 'in a resident worker is the fd and pid ceiling, not a slow leak.'
                );
                self::assertLessThanOrEqual(
                    $fdsBefore,
                    $this->openFdCount(),
                    'round ' . $round . ' left descriptors behind'
                );
            }
        }

        /**
         * The branch must still be a REFUSAL. Reaping is cleanup, not a change of policy:
         * a pipeless spawn never enters the pool, so `submit()` stays inert and the scan
         * degrades to the pre-S122 single reader rather than writing to a child it does not
         * hold. Pinned so the cure cannot quietly become "pool it anyway".
         */
        public function testTheReapedSpawnStillLeavesThePoolRefusingWorkRatherThanWritingToIt(): void
        {
            $this->requireProcTable();

            $prefetcher = new MusicScanPrefetcher(new NullLogger(), self::POOLED_READERS, $this->sleeperScript());

            $this->armSeam(self::SEAM_PIPELESS_CHILD);
            try {
                $prefetcher->open();
            } finally {
                $this->disarmSeam();
            }

            self::assertSame(self::EXPECTED_SPAWNS, $this->seamHits(), 'the guard branch must have been reached');
            self::assertSame(0, $prefetcher->poolSize());
            self::assertSame(1, $prefetcher->readersInFlight(), 'the scanner alone, exactly as pre-S122');

            $prefetcher->submit(__FILE__);
            $prefetcher->drain();

            self::assertSame(
                ['submitted' => 0, 'dropped' => 0, 'readers_in_flight' => 1],
                $prefetcher->stats(),
                'a pool that reaped every refused child is a pool that does not exist'
            );

            $prefetcher->close();
        }

        /**
         * Arm the namespaced `proc_open()` shadow. Unarmed it delegates to the real
         * function, so arming is scoped to a single `open()` call by the caller's
         * try/finally and never outlives the test that set it.
         */
        private function armSeam(string $mode): void
        {
            $GLOBALS['SLIB053_MODE'] = $mode;
            $GLOBALS['SLIB053_HITS'] = 0;
            $GLOBALS['SLIB053_PIDS'] = [];
            unset($GLOBALS['SLIB053_STRAY']);
        }

        private function disarmSeam(): void
        {
            unset($GLOBALS['SLIB053_MODE']);
        }

        private function seamHits(): int
        {
            return (int) ($GLOBALS['SLIB053_HITS'] ?? 0);
        }

        /** @return list<int> PIDs of the real children the armed shadow actually spawned. */
        private function seamPids(): array
        {
            return array_values(array_map('intval', (array) ($GLOBALS['SLIB053_PIDS'] ?? [])));
        }

        private function seamStrayPipe(): mixed
        {
            return $GLOBALS['SLIB053_STRAY'] ?? null;
        }

        /**
         * A reader program that stays alive and never touches stdin.
         *
         * Deliberately not the shipped warmer: a child that exits on EOF could account for
         * its own disappearance, and then the reap assertion would be measuring the fixture
         * instead of the guard.
         */
        private function sleeperScript(): string
        {
            $script = sys_get_temp_dir() . '/phlix_slib053_sleep_' . bin2hex(random_bytes(6)) . '.php';
            self::assertNotFalse(file_put_contents($script, "<?php\nsleep(120);\n"));
            $this->paths[] = $script;

            return $script;
        }

        private function requireProcTable(): void
        {
            if (!is_dir('/proc/1') || !is_dir('/proc/self/fd')) {
                self::markTestSkipped('these pins read the child table and the descriptor table from /proc');
            }
        }

        /**
         * PIDs of every process this worker is the parent of, read from `/proc` — including
         * zombies, which are exactly what an unreaped child becomes.
         *
         * @return list<int>
         */
        private function ourLiveChildren(): array
        {
            $self = getmypid();
            $children = [];

            foreach ((array) glob('/proc/[0-9]*') as $entry) {
                $stat = @file_get_contents($entry . '/stat');
                $parsed = $this->parseProcStat(is_string($stat) ? $stat : '');

                if ($parsed !== null && $parsed['ppid'] === $self) {
                    $children[] = $parsed['pid'];
                }
            }

            sort($children);

            return $children;
        }

        /**
         * Is $pid still OURS — running, sleeping or a zombie awaiting a reap that is not
         * coming? A pid recycled by another parent does not count, so a green run cannot be
         * an accident of the pid table.
         */
        private function childStillOurs(int $pid): bool
        {
            $stat = @file_get_contents('/proc/' . $pid . '/stat');
            $parsed = $this->parseProcStat(is_string($stat) ? $stat : '');

            return $parsed !== null && $parsed['ppid'] === getmypid();
        }

        /**
         * @return array{pid: int, state: string, ppid: int}|null
         */
        private function parseProcStat(string $stat): ?array
        {
            // `pid (comm) state ppid …` — comm may hold spaces and parens, so split on
            // everything AFTER the last ')'.
            $close = strrpos($stat, ')');
            if ($close === false) {
                return null;
            }

            $fields = preg_split('/\s+/', trim(substr($stat, $close + 1)));
            if (!is_array($fields) || count($fields) < 2) {
                return null;
            }

            $pid = (int) trim(substr($stat, 0, strpos($stat, ' ') ?: 0));
            if ($pid <= 0) {
                return null;
            }

            return ['pid' => $pid, 'state' => $fields[0], 'ppid' => (int) $fields[1]];
        }

        /** How many descriptors this process holds open, from the kernel's own table. */
        private function openFdCount(): int
        {
            $fds = @scandir('/proc/self/fd');
            self::assertIsArray($fds, '/proc/self/fd must be readable to count descriptors');

            $count = 0;
            foreach ($fds as $entry) {
                if (ctype_digit((string) $entry)) {
                    $count++;
                }
            }

            return $count;
        }

        /**
         * Reads `rchar` (bytes this process obtained from read-like syscalls) from
         * `/proc/<pid>/io`.
         *
         * @param string $ioFile Path to the proc file.
         * @return int
         */
        private function rchar(string $ioFile): int
        {
            $raw = @file_get_contents($ioFile);
            if (!is_string($raw) || preg_match('/^rchar:\s+(\d+)/m', $raw, $m) !== 1) {
                return 0;
            }

            return (int) $m[1];
        }
    }
}
