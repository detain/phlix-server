<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Support;

use PHPUnit\Framework\TestCase;

use function shell_exec;

/**
 * S266 — the leak guard the skip-determinism fix needs its own tripwire for.
 *
 * ## WHAT THIS PINS
 *
 * f35d994b deleted six `isTimerAvailable()` probe-gates from the
 * tests/Unit/LiveTv/Relay/ classes and instead made their outcome
 * deterministic: the WorkermanTimerFixture (SURVIVAL_TOKEN
 * S266SKIPDETERMX9B3) installed and restored `Workerman\Timer::$event`,
 * and the four historical `Workerman\Worker::$workers` leakers
 * (WebhookService, StreamSessionService, RecordingScheduler,
 * WebSocketServer) now snapshot and restore the registry. The acceptance
 * property is about the CHILD PROCESS, not this one: after a phpunit
 * process has actually RAN the classes under measurement,
 * `Worker::$workers` must be [] and `Timer::$event` must be back at its
 * process-start value (null). A re-introduced bare `new Worker()` with no
 * restore breaks determinism for every future random seed while still
 * passing in isolation — the exact order-dependence class S266 exists to
 * end.
 *
 * ## S-server-stream-10 (2026-12-04) — fixture side retired
 *
 * The LiveTv relay island was deleted (the dead-code branch of that
 * decision step), so HlsRelayManagerTest/HlsSegmentPrefetcherTest and the
 * shared WorkermanTimerFixture they installed no longer exist. The
 * six-class combined gate retired with them; the guard keeps its two live
 * legs: the positive control (the probe mechanism must SEE a bare-Worker
 * leak — a future probe regression reddens there first) and the four
 * ex-leakers measured alone (a future restore regression in any of them
 * reddens here). The fixture-side history above stays verbatim because it
 * explains why the four restore harnesses exist.
 *
 * ## HOW IT MEASURES (and why not in-process)
 *
 * Statics are process-global; this process's end-state says nothing about a
 * child's. So each assertion shells out a real `vendor/bin/phpunit` child
 * with `--bootstrap tests/Support/Workerman/StaticProbeBootstrap.php`, which
 * dumps the two statics as JSON at child shutdown; the parent parses the
 * dump AND the child's `Tests:` summary line. Non-vacuity is enforced from
 * BOTH sides: a `--filter` that matches nothing would leave the statics
 * trivially pristine, so the child must report >= MIN_TESTS and 0 skipped;
 * and the positive control — the very same dump mechanism fed a bare
 * `new Worker()` with no restore — must report a leak. If the probe can
 * ever stop detecting, the control reddens first.
 *
 * Both gates share one acceptance shape: exit 0, tests run, zero skips,
 * workers 0, event null.
 *
 * Runtime: one discovery-wide filtered child (~15-20 s) + one inline
 * child (<1 s). Do not add children here; the ~90 s budget is spent.
 */
final class WorkermanStaticStateLeakGuardTest extends TestCase
{
    /** Four Worker::$workers ex-leakers — the registry side still in the tree. */
    private const EX_LEAKERS_FILTER =
        '(WebhookServiceTest|StreamSessionServiceTest|RecordingSchedulerTest|WebSocketServerTest)';

    /**
     * 4 ex-leaker classes hold 37 test methods; the floor is margin, not
     * aspiration — it exists to catch a --filter that silently matched
     * nothing (the same non-vacuity role MIN_TESTS_ALL_SIX played before the
     * relay fixture side retired with S-server-stream-10).
     */
    private const MIN_TESTS_EX_LEAKERS = 30;

    /** @var list<string> temp files (child scripts, static dumps) to unlink in tearDown */
    private array $tempPaths = [];

    /**
     * Positive control: a bare `new Worker()` with no restore — the exact
     * original defect shape — must be DETECTED by the same shutdown dump the
     * pristine gate relies on. Guards the guard against a probe that
     * silently stopped measuring.
     */
    public function testProbeDetectsABareWorkerLeak(): void
    {
        $root = $this->repoRoot();
        $dumpPath = $this->freshDumpPath();
        $scriptPath = $this->probeControlScript($root);

        $output = (string) shell_exec(
            'PHLIX_S266_STATIC_DUMP=' . escapeshellarg($dumpPath)
            . ' ' . escapeshellarg(PHP_BINARY)
            . ' ' . escapeshellarg($scriptPath) . ' 2>&1; echo "__PHLIX_S266_EXIT=$?"'
        );
        $exit = $this->childExit($output);
        $dump = $this->readDump($dumpPath);

        $this->assertSame(
            0,
            $exit,
            "S266: positive-control child exited $exit.\n--- output ---\n$output"
        );
        $this->assertSame(
            1,
            $dump['workers'],
            'S266: the probe mechanism must SEE a leaked bare Worker (this is the exact'
            . " S266 defect shape). Seeing it here proves the dump is live.\n--- output ---\n$output"
        );
        $this->assertTrue(
            $dump['timerEventNull'],
            "S266: a bare Worker must not be misread as a Timer::\$event writer.\n--- output ---\n$output"
        );
    }

    /**
     * The four Worker::$workers restore harnesses measured alone — a leaked
     * registry reddens here even if every other leg of the guard passes.
     * (The old "no relay fixture in the run" framing retired with
     * S-server-stream-10: the fixture and its two relay test classes are
     * gone from the tree.)
     */
    public function testFourExLeakersAloneLeaveNoStaticResidue(): void
    {
        $probe = $this->runProbeChild(self::EX_LEAKERS_FILTER);

        $this->assertSame(0, $probe['exit'], "S266: probe child exited {$probe['exit']}.\n" . $probe['output']);
        $this->assertGreaterThanOrEqual(
            self::MIN_TESTS_EX_LEAKERS,
            $probe['tests'],
            "S266: filter matched only {$probe['tests']} tests; statics from a no-op run prove nothing."
        );
        $this->assertSame(
            0,
            $probe['skipped'],
            "S266: an ex-leaker skipped — investigate the gate.\n" . $probe['output']
        );
        $this->assertStaticResidue($probe['dump']);
    }

    /**
     * Shared acceptance: registry empty, event back at process-start null.
     *
     * @param array<string, mixed> $dump
     */
    private function assertStaticResidue(array $dump): void
    {
        $this->assertSame(
            0,
            $dump['workers'],
            'S266: Worker::$workers is not [] at child process end — a class left a bare '
            . 'Worker registered, re-arming the Timer::add() order-dependence that made '
            . 'the six LiveTv/Relay skips seed-random. Fix the leaker (snapshot/restore '
            . 'the registry in setUp/tearDown), do not re-pin this.'
        );
        $this->assertTrue(
            $dump['timerEventNull'],
            'S266: Timer::$event is still set at child process end (class: '
            . (isset($dump['timerEventClass']) ? (string) $dump['timerEventClass'] : '?')
            . ') — whoever installed it must restore it, exactly as the Ssdp/Trakt'
            . ' loops and the retired S266 relay fixture did.'
        );
    }

    /**
     * @return array{exit: int, output: string, tests: int|null, skipped: int, dump: array<string, mixed>}
     */
    private function runProbeChild(string $filter): array
    {
        $root = $this->repoRoot();
        $dumpPath = $this->freshDumpPath();

        $output = (string) shell_exec(
            'cd ' . escapeshellarg($root)
            . ' && PHLIX_S266_STATIC_DUMP=' . escapeshellarg($dumpPath)
            . ' ' . escapeshellarg(PHP_BINARY) . ' vendor/bin/phpunit --no-coverage --colors=never'
            . ' --testsuite Unit'
            . ' --bootstrap tests/Support/Workerman/StaticProbeBootstrap.php'
            . ' --filter ' . escapeshellarg($filter)
            . ' 2>&1; echo "__PHLIX_S266_EXIT=$?"'
        );

        // Belt and braces with --colors=never: scripts/skipped-test-names.sh
        // records that colorized runs wrap the summary lines in ANSI, which
        // would defeat these parses and silently read a regrown self-skip as
        // skipped=0. Strip first, then REQUIRE a terminating summary — a child
        // whose output cannot be assessed must fail the guard, never default
        // past it (repo doctrine: a guard that cannot measure must not pass).
        $clean = (string) preg_replace('/\x1B\[[0-9;]*[A-Za-z]/', '', $output);
        $this->assertMatchesRegularExpression(
            '/^(Tests:|OK \(|FAILURES!|ERRORS!)/m',
            $clean,
            "S266: the probe child emitted no PHPUnit summary line — skipped count is "
            . "unassessable and the guard refuses to assume 0.\n--- output ---\n$output"
        );
        $tests = null;
        if (preg_match('/^Tests:\s*(\d+)/m', $clean, $m) === 1) {
            $tests = (int) $m[1];
        } elseif (preg_match('/OK \((\d+) tests?,/', $clean, $m) === 1) {
            $tests = (int) $m[1];
        }
        $this->assertNotNull(
            $tests,
            "S266: a summary line was present but the test count unparsable — not a pass.\n"
            . "--- output ---\n$output"
        );
        // PHPUnit 10 lists `Skipped:` only when it is non-zero ("OK (N tests, …)"
        // means zero by construction), so absence from ASSESSED output is truly
        // zero — the fail-open this guards against is the colorized-parse miss.
        $skipped = preg_match('/Skipped:\s*(\d+)/m', $clean, $m) === 1 ? (int) $m[1] : 0;

        return [
            'exit' => $this->childExit($output),
            'output' => $output,
            'tests' => $tests,
            'skipped' => $skipped,
            'dump' => $this->readDump($dumpPath),
        ];
    }

    /**
     * The mutation child: the SAME StaticProbeBootstrap shutdown hook, fed a
     * bare `new Workerman\Worker()` and nothing else. Lives outside the repo
     * (TMPDIR) so the census never sees it.
     */
    private function probeControlScript(string $root): string
    {
        $bootstrap = var_export($root . '/tests/Support/Workerman/StaticProbeBootstrap.php', true);
        $path = $this->freshTempPath('s266-probe-control-', '.php');
        $php = <<<PHP
        <?php

        declare(strict_types=1);

        require {$bootstrap};

        new \Workerman\Worker();
        PHP;

        file_put_contents($path, $php . "\n");

        return $path;
    }

    private function freshDumpPath(): string
    {
        return $this->freshTempPath('s266-static-dump-', '.json');
    }

    private function freshTempPath(string $prefix, string $suffix): string
    {
        $path = sys_get_temp_dir() . '/' . uniqid($prefix, true) . $suffix;
        $this->tempPaths[] = $path;

        return $path;
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->tempPaths as $tempPath) {
            @unlink($tempPath);
        }
        $this->tempPaths = [];

        parent::tearDown();
    }

    private function childExit(string $output): int
    {
        if (preg_match('/__PHLIX_S266_EXIT=(\d+)\s*$/', $output, $m) === 1) {
            return (int) $m[1];
        }

        return -1;
    }

    /**
     * @return array<string, mixed>
     */
    private function readDump(string $dumpPath): array
    {
        $json = is_readable($dumpPath) ? file_get_contents($dumpPath) : false;
        $this->assertIsString(
            $json,
            'S266: no static dump was written — the child died before shutdown '
            . '(exit 142 / SIGALRM class of failure) or the probe bootstrap never loaded.'
        );
        $decoded = json_decode((string) $json, true);
        $this->assertIsArray(
            $decoded,
            'S266: static dump at ' . $dumpPath . ' is not valid JSON: ' . $json
        );

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    private function repoRoot(): string
    {
        $root = realpath(__DIR__ . '/../../..');
        $this->assertIsString(
            $root,
            'S266: guard cannot locate the repo root from its own file.'
        );
        $this->assertFileExists(
            $root . '/tests/Support/Workerman/StaticProbeBootstrap.php',
            'S266: the probe bootstrap is missing — the guard mechanism is broken.'
        );

        return $root;
    }
}
