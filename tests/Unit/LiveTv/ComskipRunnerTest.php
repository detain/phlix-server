<?php

namespace Phlix\Tests\Unit\LiveTv;

use PHPUnit\Framework\TestCase;
use Phlix\LiveTv\ComskipRunner;

/**
 * @since 0.12.0
 */
class ComskipRunnerTest extends TestCase
{
    /** @var string Test-owned scratch directory holding every fixture this class writes */
    private string $tempDir;

    /** @var string Path to the fake comskip binary used by the isAvailable() tests */
    private string $fakeComskipPath;

    /**
     * @var string|null Why fixture scripts cannot be executed here, or null if they can.
     *                  Probed once per process — see {@see self::requireExecutableFixtures()}.
     */
    private static ?string $execFailure = null;

    /** @var bool Whether the exec probe has run yet in this process */
    private static bool $execProbed = false;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        // Fixtures live in a directory this class owns, not directly in the shared
        // temp root: unique per test, removed in tearDown, and never colliding with
        // a sibling test's leftovers.
        $this->tempDir = sys_get_temp_dir()
            . DIRECTORY_SEPARATOR
            . 'phlix_comskip_test_'
            . bin2hex(random_bytes(8));

        if (!mkdir($this->tempDir, 0700) && !is_dir($this->tempDir)) {
            $this->fail("Unable to create test temp dir: {$this->tempDir}");
        }

        $this->fakeComskipPath = $this->tempDir . DIRECTORY_SEPARATOR . 'fake_comskip';
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->removeTempDir();
        parent::tearDown();
    }

    /**
     * Delete the test-owned temp dir and everything in it.
     */
    private function removeTempDir(): void
    {
        if (!is_dir($this->tempDir)) {
            return;
        }

        // The failed-unlink pins below make the directory unwritable to provoke
        // EACCES; restore writability first so a mid-test failure cannot leak a
        // directory this class can no longer empty.
        @chmod($this->tempDir, 0700);

        $entries = scandir($this->tempDir);
        foreach ($entries === false ? [] : $entries as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            @unlink($this->tempDir . DIRECTORY_SEPARATOR . $entry);
        }

        @rmdir($this->tempDir);
    }

    /**
     * Write an executable fake comskip script into the test-owned temp dir.
     *
     * @param string $name Base name for the script
     * @param string $body Full script contents, shebang included
     *
     * @return string Absolute path to the script
     */
    private function writeScript(string $name, string $body): string
    {
        $path = $this->tempDir . DIRECTORY_SEPARATOR . $name . '.sh';
        file_put_contents($path, $body);
        chmod($path, 0755);

        return $path;
    }

    /**
     * Create an empty recording file inside the test-owned temp dir.
     *
     * ComskipRunner derives the EDL path from the recording path, so keeping the
     * recording here keeps the EDL here too.
     *
     * @return string Absolute path to the recording
     */
    private function makeRecording(): string
    {
        $path = $this->tempDir . DIRECTORY_SEPARATOR . 'recording.ts';
        touch($path);

        return $path;
    }

    /**
     * Skip the calling test unless fixture scripts can actually be executed.
     *
     * The run() tests only mean anything if the fake comskip really runs, which
     * needs an exec-capable temp filesystem and a working /bin/bash. Where either
     * is missing (a noexec mount, a stripped container) the honest outcome is a
     * skip naming the cause, not a failure that looks like a ComskipRunner bug.
     */
    private function requireExecutableFixtures(): void
    {
        if (!self::$execProbed) {
            self::$execProbed = true;
            self::$execFailure = $this->probeExec();
        }

        if (self::$execFailure !== null) {
            $this->markTestSkipped(self::$execFailure);
        }
    }

    /**
     * Run a throwaway script the same way ComskipRunner does and report why it
     * could not run, if it could not.
     *
     * @return string|null Reason fixtures are not executable, or null if they are
     */
    private function probeExec(): ?string
    {
        $probe = $this->writeScript('exec_probe', "#!/bin/bash\nexit 7\n");

        $process = proc_open(
            escapeshellcmd($probe) . ' 2>&1',
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes
        );

        if (!is_resource($process)) {
            return 'Cannot start subprocesses in this environment (proc_open failed).';
        }

        $output = '';
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                $output .= (string) stream_get_contents($pipe);
                fclose($pipe);
            }
        }

        $exitCode = proc_close($process);

        if ($exitCode === 7) {
            return null;
        }

        // 126 = found but not executable (typically a noexec mount);
        // 127 = interpreter missing (no /bin/bash).
        return sprintf(
            'Cannot execute fixture scripts from %s (exit code %d: %s). '
            . 'Needs an exec-capable temp filesystem and /bin/bash.',
            $this->tempDir,
            $exitCode,
            trim($output) === '' ? 'no output' : trim($output)
        );
    }

    public function testIsAvailableTrueWhenBinaryExists(): void
    {
        // Create a fake executable comskip
        file_put_contents($this->fakeComskipPath, '#!/bin/bash');
        chmod($this->fakeComskipPath, 0755);

        $runner = new ComskipRunner($this->fakeComskipPath);

        $this->assertTrue($runner->isAvailable());
    }

    public function testIsAvailableFalseWhenBinaryMissing(): void
    {
        $runner = new ComskipRunner('/nonexistent/comskip');

        $this->assertFalse($runner->isAvailable());
    }

    public function testIsAvailableFalseWhenBinaryNotExecutable(): void
    {
        // Create a file that is not executable
        file_put_contents($this->fakeComskipPath, '#!/bin/bash');
        chmod($this->fakeComskipPath, 0644);

        $runner = new ComskipRunner($this->fakeComskipPath);

        $this->assertFalse($runner->isAvailable());
    }

    public function testRunExecutesComskipAndReturnsEdlPath(): void
    {
        $this->requireExecutableFixtures();

        // Create a mock comskip that creates an EDL file with the correct name
        // The EDL file has same basename as recording but .edl extension
        $tempScript = $this->writeScript('comskip_mock', <<<'SCRIPT'
#!/bin/bash
# Get the recording path (last argument)
recording_path="${@: -1}"
# Derive EDL path: same directory, same basename, .edl extension
basename=$(basename "$recording_path" .ts)
edl_dir=$(dirname "$recording_path")
touch "$edl_dir/${basename}.edl"
exit 0
SCRIPT);

        $runner = new ComskipRunner($tempScript);
        $recordingPath = $this->makeRecording();

        $edlPath = $runner->run($recordingPath);

        $expectedEdlPath = substr($recordingPath, 0, -3) . '.edl';
        $this->assertEquals($expectedEdlPath, $edlPath);
        $this->assertFileExists($edlPath);
    }

    public function testRunThrowsWhenComskipFails(): void
    {
        $this->requireExecutableFixtures();

        $tempScript = $this->writeScript('comskip_fail', "#!/bin/bash\nexit 1\n");

        $runner = new ComskipRunner($tempScript);
        $recordingPath = $this->makeRecording();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Comskip failed with exit code 1');
        $runner->run($recordingPath);
    }

    /**
     * A failing comskip must be reported as a failure even when the read loop
     * ends by draining every pipe rather than by observing the exit.
     *
     * This is the ordering behind a long-running CI flake. The kernel closes a
     * dying child's descriptors before it makes the child reapable, so EOF can
     * arrive a scheduler slice ahead of proc_get_status() reporting the exit —
     * and the chunk-cap in the read loop force-closes pipes on its own. The loop
     * then falls out with no status ever observed. Assuming success there turned
     * "comskip exited 1" into the unrelated "EDL file not found" message.
     *
     * The window is a few microseconds wide, so it is forced here through the
     * processStatus() seam instead of being raced for: the status reads as still
     * running for long enough that the read loop cannot exit by observing it.
     */
    public function testRunReportsFailureWhenPipesDrainBeforeProcessIsReapable(): void
    {
        $this->requireExecutableFixtures();

        $tempScript = $this->writeScript('comskip_fail_drained', "#!/bin/bash\nexit 1\n");

        // The read loop needs only a couple of status checks for a process that
        // exits immediately, so a budget of 50 guarantees it never breaks on the
        // status and must leave through the drained-pipes path. The remaining
        // budget is then consumed by the post-loop wait at 10ms a poll — well
        // inside the 10s timeout, which stays generous so a slow CI box cannot
        // turn this into a timeout assertion.
        $runner = new StatusSeamComskipRunner($tempScript, 50, 10);
        $recordingPath = $this->makeRecording();

        try {
            $runner->run($recordingPath);
            $this->fail('Expected a RuntimeException: the fake comskip exited 1.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Comskip failed with exit code 1', $e->getMessage());
        }

        // Guard the test's own premise. Consuming more status reads than the
        // forced budget can only happen in the post-loop wait, which only runs
        // when the loop ended with its pipes drained and no status observed —
        // exactly the ordering under test. Without this the test could quietly
        // degrade into re-testing the ordinary path and still pass.
        $this->assertGreaterThan(
            50,
            $runner->statusReads(),
            'Expected the run to leave the read loop via the drained-pipes path.'
        );
    }

    /**
     * The post-loop wait for an exit status is itself bounded: a process that
     * closes its pipes but never reports an exit must hit the timeout rather
     * than spin forever.
     */
    public function testRunTimesOutWhenExitStatusNeverArrivesAfterPipesClose(): void
    {
        $this->requireExecutableFixtures();

        $tempScript = $this->writeScript('comskip_never_reaped', "#!/bin/bash\nexit 0\n");

        // Negative budget = the status always reads as running, so the exit is
        // never observable and only the deadline can end the run.
        $runner = new StatusSeamComskipRunner($tempScript, -1, 1);
        $recordingPath = $this->makeRecording();

        $start = hrtime(true);
        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Comskip timed out after 1 seconds');
            $runner->run($recordingPath);
        } finally {
            $elapsedSeconds = (hrtime(true) - $start) / 1_000_000_000.0;
            $this->assertLessThan(10.0, $elapsedSeconds);
        }
    }

    public function testRunThrowsWhenRecordingNotFound(): void
    {
        // Use a valid comskip path (executable) but with a non-existent recording
        $tempScript = $this->writeScript('comskip_valid', "#!/bin/bash\nexit 0\n");

        $runner = new ComskipRunner($tempScript);
        $nonExistentPath = $this->tempDir . DIRECTORY_SEPARATOR . 'nonexistent_recording.ts';

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Recording file not found');
        $runner->run($nonExistentPath);
    }

    public function testRunThrowsWhenComskipNotAvailable(): void
    {
        $runner = new ComskipRunner('/nonexistent/comskip');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Comskip is not available');
        $runner->run($this->tempDir . DIRECTORY_SEPARATOR . 'test.ts');
    }

    /**
     * SV-4.3 / SV-3.1d-comskip: a wedged comskip that never exits is SIGKILLed
     * at the configured timeout, and the run reports a bounded timeout error
     * rather than blocking forever. Uses a 1-second timeout override so the test
     * does not have to wait the production 300s.
     */
    public function testRunTimesOutAndKillsWedgedProcess(): void
    {
        $this->requireExecutableFixtures();

        // A fake comskip that sleeps far longer than the timeout, holding its
        // stdout/stderr pipes open with no output — the classic wedged process.
        $tempScript = $this->writeScript('comskip_wedged', "#!/bin/bash\nsleep 30\n");

        // 1-second timeout so the poll loop reaches its deadline quickly.
        $runner = new ComskipRunner($tempScript, null, 1);
        $recordingPath = $this->makeRecording();

        $start = hrtime(true);
        try {
            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Comskip timed out after 1 seconds');
            $runner->run($recordingPath);
        } finally {
            $elapsedSeconds = (hrtime(true) - $start) / 1_000_000_000.0;
            // Must give up promptly (well under the wedged process's 30s sleep),
            // proving the timeout is reachable and the process was terminated.
            $this->assertLessThan(10.0, $elapsedSeconds);
        }
    }

    /**
     * The process SIGKILLed on the read loop's timeout must also be reaped.
     *
     * proc_terminate() alone leaves the killed child a zombie until the PHP
     * process exits, and ComskipRunner runs inside long-lived Workerman workers
     * — so an unreaped child is one zombie per comskip timeout, forever.
     *
     * Asserted by asking the kernel: with the child reaped, this process has no
     * children left to wait on, so waitpid(-1) reports ECHILD (-1). An unreaped
     * zombie is returned by that same call instead. The wedged fixture's `sleep`
     * grandchild is orphaned by the kill, not inherited, so it is never a
     * candidate here — which is also why proc_close() does not block on it.
     */
    public function testRunReapsTheProcessItKillsOnTimeout(): void
    {
        $this->requireExecutableFixtures();

        if (!function_exists('pcntl_waitpid')) {
            $this->markTestSkipped('Needs ext-pcntl to observe unreaped child processes.');
        }

        $tempScript = $this->writeScript('comskip_wedged_reap', "#!/bin/bash\nsleep 30\n");

        $runner = new ComskipRunner($tempScript, null, 1);
        $recordingPath = $this->makeRecording();

        try {
            $runner->run($recordingPath);
            $this->fail('Expected a RuntimeException: the fake comskip never exits.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Comskip timed out after 1 seconds', $e->getMessage());
        }

        // A zombie appears as soon as the kernel delivers the SIGKILL, but give
        // it a bounded grace period rather than racing the scheduler for it.
        $deadline = hrtime(true) + 500_000_000;
        $leaked = -1;
        do {
            $status = 0;
            $leaked = pcntl_waitpid(-1, $status, WNOHANG);
            if ($leaked > 0) {
                break;
            }
            usleep(10_000);
        } while (hrtime(true) < $deadline);

        $this->assertLessThanOrEqual(
            0,
            $leaked,
            'The timed-out comskip was killed but never reaped — it is left a zombie.'
        );
    }

    /**
     * The chunk cap is charged per pipe, so a flood on one stream cannot spend
     * the budget the other needs.
     *
     * A single shared counter made the "per pipe" cap a combined one: reads on
     * stdout were billed to stderr as well, and once the total tripped, whichever
     * pipe came up next was force-closed and the rest of its output dropped.
     * stderr is the text quoted back in the exception this run throws, so losing
     * it is what turns a real comskip failure into an unexplained one.
     *
     * Driven with a cap of one chunk per pipe and a stdout that keeps flooding,
     * which pins the two semantics apart however stream_select happens to order
     * the pipes: under a shared counter, stdout's read either force-closes stderr
     * (a second truncation warning) or is itself force-closed before reading a
     * byte (an empty stdout). Per pipe, neither can happen.
     */
    public function testChunkCapIsChargedPerPipeNotSharedBetweenThem(): void
    {
        $this->requireExecutableFixtures();

        $tempScript = $this->writeScript('comskip_flood', <<<'SCRIPT'
#!/bin/bash
# ~320 KB on stdout: far past a one-chunk cap, and still flowing when it trips.
for _ in {1..40}; do
    printf '%08192d' 0
done
exit 1
SCRIPT);

        $logger = new RecordingComskipLogger();
        // 10s rather than the production 300s: if the run ever fails to converge,
        // this should fail as a test, not hang as one.
        $runner = new OneChunkPerPipeComskipRunner($tempScript, $logger, 10);
        $recordingPath = $this->makeRecording();

        try {
            $runner->run($recordingPath);
            $this->fail('Expected a RuntimeException: the fake comskip exits non-zero.');
        } catch (\RuntimeException $e) {
            // Exit code is left unasserted: the flood is force-closed mid-write,
            // so comskip may exit 1 or die of the resulting SIGPIPE.
            $this->assertStringContainsString('Comskip failed with exit code', $e->getMessage());
        }

        // stdout spent its own chunk, and nothing else's...
        $failures = $logger->matching('Comskip execution failed');
        $this->assertCount(1, $failures);
        $this->assertNotSame(
            '',
            $failures[0]['context']['stdout'],
            'stdout was force-closed before a single read — its budget went to the other pipe.'
        );

        // ...and stderr was never closed on stdout's account.
        $truncations = $logger->matching('Comskip output truncated');
        $this->assertCount(
            1,
            $truncations,
            'Only the flooded pipe should hit the cap; stderr closed at EOF with a budget of its own.'
        );
        $this->assertSame('stdout', $truncations[0]['context']['pipe']);
    }

    /**
     * The executable path must reach the shell as one quoted argument.
     *
     * escapeshellcmd() does not neutralise spaces inside a path, so a binary
     * named with a space and a shell separator was word-split: the shell ran
     * a truncated path (exit 127) and handed the remainder to itself as
     * syntax. escapeshellarg() quotes the whole path, the script runs under
     * its real hostile name, and the embedded redirect never executes.
     */
    public function testRunQuotesTheBinaryPathAsASingleShellArgument(): void
    {
        $this->requireExecutableFixtures();

        $body = str_replace(
            '__RAN__',
            $this->tempDir . '/ran.txt',
            <<<'SCRIPT'
#!/bin/bash
printf 'RAN' > '__RAN__'
recording_path="${@: -1}"
basename=$(basename "$recording_path" .ts)
edl_dir=$(dirname "$recording_path")
touch "$edl_dir/${basename}.edl"
exit 0
SCRIPT
        );
        // A space and a command separator in one file name (a single path
        // segment — file names cannot contain slashes): both classes of
        // breakage the previous quoting left open.
        $hostileBinary = $this->tempDir . '/com skip;echo pwned >pwned.txt';
        file_put_contents($hostileBinary, $body);
        chmod($hostileBinary, 0755);

        $runner = new ComskipRunner($hostileBinary, null, 10);
        $recordingPath = $this->makeRecording();

        $edlPath = $runner->run($recordingPath);

        $this->assertFileExists($edlPath);
        $this->assertSame('RAN', file_get_contents($this->tempDir . '/ran.txt'));
        // The embedded redirect would land next to the runner's cwd if the
        // shell ever interpreted it — it must not.
        $this->assertFileDoesNotExist(getcwd() . '/pwned.txt');
    }

    /**
     * The post-exit EDL grace must last the full 5 seconds the constant
     * promises, bounded by the monotonic deadline — not a tick count that
     * collapses to half a second of real waiting.
     *
     * The fake clock intercepts only the grace-loop's 0.1s tick, so the test
     * observes the whole deadline without burning wall time. A loop that
     * counts ticks instead of consulting the deadline never advances the fake
     * clock and registers zero ticks — the old behavior this convicts.
     */
    public function testEdlWaitGraceIsBoundedByTheMonotonicDeadline(): void
    {
        $this->requireExecutableFixtures();

        // Exits clean and never writes an EDL: the grace loop must run its
        // deadline out before reporting the missing file.
        $tempScript = $this->writeScript('comskip_no_edl', "#!/bin/bash\nexit 0\n");

        $runner = new FakeClockComskipRunner($tempScript, null, 10);
        $recordingPath = $this->makeRecording();

        try {
            $runner->run($recordingPath);
            $this->fail('Expected a RuntimeException: no EDL file was produced.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Comskip completed but EDL file not found', $e->getMessage());
        }

        // 5 seconds at a 0.1s tick is exactly 50 ticks with the fake clock.
        $this->assertGreaterThanOrEqual(50, $runner->graceTicks());
    }

    /**
     * S-stream-033 / finding phlix-server-stream-035 (freshness): a stale .edl
     * left by a PREVIOUS run must never be mistaken for this run's output.
     *
     * The success check after the process exits is a bare file_exists(), so a
     * pre-seeded sentinel .edl turned a comskip that wrote nothing into a
     * "successful" run returning the stale file. The cure is an @unlink of the
     * .edl immediately before the process starts, so any file present after it
     * is genuinely this run's.
     *
     * The stub checks at its own start whether the sentinel still exists and
     * drops a marker if it does, so an unlink that ran MATERIALLY late — one
     * that leaves the sentinel on disk long enough for the child process to
     * observe it (e.g. moved into the EDL-grace wait) — or never ran at all is
     * convicted by the marker. What the marker CANNOT convict is an unlink
     * moved to the statement immediately after proc_open(): the parent's next
     * statement always wins the fork race against the child exec'ing bash and
     * evaluating its own `[ -f ]`, so the child never sees the sentinel there
     * either way. That exact placement is pinned against the source text by
     * {@see self::testFreshnessUnlinkSitsStrictlyBeforeTheProcOpenCall()}.
     */
    public function testStaleSentinelEdlIsUnlinkedBeforeComskipStartsAndRunFails(): void
    {
        $this->requireExecutableFixtures();

        $recordingPath = $this->makeRecording();
        $edlPath = substr($recordingPath, 0, -3) . '.edl';
        $markerPath = $this->tempDir . '/sentinel_seen_at_start';

        // The artifact from a hypothetical earlier run.
        file_put_contents($edlPath, "999.0\t1000.0\t3\n");

        // A comskip that writes NOTHING and exits clean: the only .edl around is
        // the stale sentinel, and this run must not return it.
        $script = str_replace(
            ['__EDL__', '__MARKER__'],
            [$edlPath, $markerPath],
            <<<'SCRIPT'
#!/bin/bash
if [ -f '__EDL__' ]; then
    touch '__MARKER__'
fi
exit 0
SCRIPT
        );
        $tempScript = $this->writeScript('comskip_noop_stale_sentinel', $script);

        // Fake clock so the 5s EDL-grace loop runs in ticks, not wall time —
        // same seam the deadline test above uses.
        $runner = new FakeClockComskipRunner($tempScript, null, 10);

        try {
            $returned = $runner->run($recordingPath);
            $this->fail(
                'Expected a RuntimeException: a stale sentinel .edl must not be '
                . 'read as this run\'s output, but run() returned ' . $returned
            );
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Comskip completed but EDL file not found', $e->getMessage());
        }

        // The sentinel is gone by the time the (no-op) run finishes...
        $this->assertFileDoesNotExist($edlPath, 'the pre-existing stale .edl must be unlinked');
        // ...and the stub never saw it while it was still around — which
        // convicts an unlink late enough for the child to observe it (see the
        // docblock: the immediately-after-proc_open slide is out of this
        // arm's sight and is pinned structurally instead).
        $this->assertFileDoesNotExist($markerPath, 'comskip observed the stale .edl still on disk at its start');
    }

    /**
     * S-stream-033: a comskip SIGKILLed at the timeout must leave no .edl on disk.
     *
     * The killed process had already written its partial output; without the
     * failure-path cleanup the next run's freshness check would read that
     * half-written file as a complete result. Driven with a 1-second timeout
     * override, exactly like the wedge test above — no real 300s wait.
     */
    public function testTimeoutKillLeavesNoEdlOnDisk(): void
    {
        $this->requireExecutableFixtures();

        $recordingPath = $this->makeRecording();
        $edlPath = substr($recordingPath, 0, -3) . '.edl';

        // Writes a partial .edl, then wedges holding its pipes open past the timeout.
        $script = str_replace('__EDL__', $edlPath, <<<'SCRIPT'
#!/bin/bash
printf '0.0\t10.0\t3\n' > '__EDL__'
sleep 30
SCRIPT
        );
        $tempScript = $this->writeScript('comskip_partial_wedged', $script);

        $runner = new ComskipRunner($tempScript, null, 1);

        $start = hrtime(true);
        try {
            $runner->run($recordingPath);
            $this->fail('Expected a RuntimeException: the fake comskip never exits.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Comskip timed out after 1 seconds', $e->getMessage());
        } finally {
            $this->assertLessThan(10.0, (hrtime(true) - $start) / 1_000_000_000.0);
        }

        $this->assertFileDoesNotExist($edlPath, 'the SIGKILLed run left its partial .edl behind');
    }

    /**
     * S-stream-033: the throw path must clean up too — an exception after a
     * partial write leaves no .edl on disk.
     *
     * A comskip that writes half its output and exits non-zero throws from
     * inside the run; if the cleanup sat on the normal return path (or in a
     * catch arm for one exception class only), this throw would skip it and
     * the partial file would survive to poison the next run's freshness
     * check. The finally arm in run() is what this pins.
     */
    public function testNonZeroExitThrowAfterPartialWriteLeavesNoEdl(): void
    {
        $this->requireExecutableFixtures();

        $recordingPath = $this->makeRecording();
        $edlPath = substr($recordingPath, 0, -3) . '.edl';

        $script = str_replace('__EDL__', $edlPath, <<<'SCRIPT'
#!/bin/bash
printf '0.0\t10.0\t3\n' > '__EDL__'
echo 'fatal: decode error' >&2
exit 1
SCRIPT
        );
        $tempScript = $this->writeScript('comskip_partial_fail', $script);

        $runner = new ComskipRunner($tempScript, null, 10);

        try {
            $runner->run($recordingPath);
            $this->fail('Expected a RuntimeException: the fake comskip exits 1.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Comskip failed with exit code 1', $e->getMessage());
        }

        $this->assertFileDoesNotExist($edlPath, 'the throwing run left its partial .edl behind');
    }

    /**
     * S-stream-033 fix round (r1 major): the unlink-before-proc_open ORDER is
     * pinned against the source text, deliberately.
     *
     * Why this arm is source-structural rather than behavioral: no stub can
     * observe the distinction between "unlink immediately before proc_open"
     * and "unlink immediately after it". The parent's statement following
     * proc_open() runs at about the same instant the child is forked, and the
     * child must exec bash and evaluate its own `[ -f ]` before it can drop
     * the sentinel marker — the parent wins that fork race every time, so the
     * behavioral marker above goes green for both placements. The seat's
     * third bullet ("@unlink immediately before proc_open") is therefore
     * pinned here, against the offsets in the file itself, and this comment —
     * not a pretend behavioral claim — is the record of why.
     *
     * Mutation law: deleting the pre-spawn block and re-inserting it directly
     * after the proc_open() call (the exact mutation the r1 verdict executed
     * as M2, under which the whole behavioral scope stayed green) reddens
     * this pin by name.
     */
    public function testFreshnessUnlinkSitsStrictlyBeforeTheProcOpenCall(): void
    {
        $source = (string) file_get_contents(
            dirname(__DIR__, 3) . '/src/LiveTv/ComskipRunner.php'
        );

        // Anchors are the statements themselves, not prose: each is the first
        // occurrence of its needle, so a slide of the pre-spawn block past the
        // spawn makes the FIRST @unlink the finally's (which is legitimately
        // after the spawn) and the guard's first occurrence likewise, either
        // of which reddens. An anchor that stops matching says so by name
        // instead of silently going blind.
        $guard = strpos($source, 'if (is_file($edlPath)) {');
        $unlink = strpos($source, '@unlink($edlPath)');
        $spawn = strpos($source, '$process = proc_open($command');

        $this->assertIsInt($guard, 'the pre-spawn freshness guard moved or changed shape — re-anchor this pin');
        $this->assertIsInt($unlink, 'the freshness @unlink statement moved or changed shape — re-anchor this pin');
        $this->assertIsInt($spawn, 'the proc_open() call site moved or changed shape — re-anchor this pin');

        $this->assertLessThan(
            $spawn,
            $guard,
            'the freshness guard must sit strictly before the proc_open() call — '
            . 'unlinking after the spawn lets comskip write its .edl inside the window'
        );
        $this->assertLessThan(
            $spawn,
            $unlink,
            'the FIRST @unlink($edlPath) must be the pre-spawn freshness one, not the finally\'s'
        );
    }

    /**
     * S-stream-033 fix round (r1 info): a stale .edl that CANNOT be unlinked
     * (read-only directory, immutable bit) must refuse the spawn, not silently
     * proceed and read the surviving artifact back as this run's output — the
     * exact stale-success the step exists to kill, which the discarded @unlink
     * return used to restore quietly.
     */
    public function testStaleEdlThatCannotBeUnlinkedRefusesTheSpawn(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped(
                'root bypasses directory write permissions, so a failed unlink cannot be provoked here'
            );
        }

        $recordingPath = $this->makeRecording();
        $edlPath = substr($recordingPath, 0, -3) . '.edl';
        file_put_contents($edlPath, "999.0\t1000.0\t3\n");

        // A comskip that would succeed if it ever spawned: the ONLY reason this
        // run must fail is the un-removable sentinel in front of it.
        $tempScript = $this->writeScript('comskip_never_reached', "#!/bin/bash\nexit 0\n");

        // Strip write permission from the containing directory: unlink(2)
        // needs it, so the freshness unlink must fail with EACCES.
        chmod($this->tempDir, 0500);

        $runner = new ComskipRunner($tempScript, null, 10);

        try {
            $returned = $runner->run($recordingPath);
            $this->fail(
                'Expected a RuntimeException: a stale .edl that survives the unlink must not be '
                . 'spawned over, but run() returned ' . $returned
            );
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Could not remove stale Comskip EDL file', $e->getMessage());
        } finally {
            chmod($this->tempDir, 0700);
        }

        // And nothing was returned as success while the artifact still sits there.
        $this->assertFileExists($edlPath, 'the provably-undeleted sentinel should still be on disk');
    }

    /**
     * S-stream-033 fix round (r1 info): a FAILED cleanup unlink on the
     * failure path is LOGGED, never thrown — the finally must not replace the
     * run's real error (timeout / non-zero exit) with a cleanup diagnostic.
     *
     * The fake comskip writes its partial .edl, then strips write permission
     * from the containing directory and exits 1: the parent's finally finds
     * the file, its @unlink fails, and the original exit-code exception must
     * still be what reaches the caller, with a warning naming the path.
     */
    public function testFailedPartialEdlCleanupIsLoggedAndNeverMasksTheRunError(): void
    {
        $this->requireExecutableFixtures();

        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            $this->markTestSkipped(
                'root bypasses directory write permissions, so a failed unlink cannot be provoked here'
            );
        }

        $recordingPath = $this->makeRecording();
        $edlPath = substr($recordingPath, 0, -3) . '.edl';

        $script = str_replace(
            ['__EDL__', '__DIR__'],
            [$edlPath, $this->tempDir],
            <<<'SCRIPT'
#!/bin/bash
printf '0.0\t10.0\t3\n' > '__EDL__'
chmod 0500 '__DIR__'
echo 'fatal: decode error' >&2
exit 1
SCRIPT
        );
        $tempScript = $this->writeScript('comskip_partial_then_lockdir', $script);

        $logger = new RecordingComskipLogger();
        $runner = new ComskipRunner($tempScript, $logger, 10);

        try {
            $runner->run($recordingPath);
            $this->fail('Expected a RuntimeException: the fake comskip exits 1.');
        } catch (\RuntimeException $e) {
            // The REAL error survives — this is the no-masking half.
            $this->assertStringContainsString('Comskip failed with exit code 1', $e->getMessage());
        } finally {
            chmod($this->tempDir, 0700);
        }

        $warnings = $logger->matching('Could not remove partial Comskip EDL file');
        $this->assertCount(1, $warnings, 'the failed cleanup unlink must be reported exactly once');
        $this->assertSame('warning', $warnings[0]['level']);
        $this->assertSame($edlPath, $warnings[0]['context']['edl']);
        $this->assertFileExists(
            $edlPath,
            'the cleanup failed by construction; the file it could not remove should still be there'
        );
    }
}

/**
 * ComskipRunner with a one-chunk-per-pipe read cap.
 *
 * Lets the cap be reached in a couple of reads instead of the 1.6 MB per pipe
 * the production value asks for.
 *
 * @since 0.12.0
 */
class OneChunkPerPipeComskipRunner extends ComskipRunner
{
    /** @var int One chunk per pipe, so the cap trips on a flooded pipe's second read */
    protected const MAX_CHUNKS_PER_PIPE = 1;
}

/**
 * Captures log records so what the runner reported can be asserted.
 *
 * @since 0.12.0
 */
class RecordingComskipLogger extends \Psr\Log\AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<string, mixed>}> Every record logged */
    public array $records = [];

    /**
     * @param mixed $level Log level
     * @param string|\Stringable $message Log message
     * @param array<array-key, mixed> $context Log context
     */
    #[\Override]
    public function log($level, string|\Stringable $message, array $context = []): void
    {
        $this->records[] = [
            'level' => is_scalar($level) ? (string) $level : '?',
            'message' => (string) $message,
            'context' => $context,
        ];
    }

    /**
     * Records whose message contains the given substring.
     *
     * @param string $needle Message substring to match
     *
     * @return list<array{level: string, message: string, context: array<string, mixed>}> Matching records
     */
    public function matching(string $needle): array
    {
        return array_values(array_filter(
            $this->records,
            static fn (array $record): bool => str_contains($record['message'], $needle)
        ));
    }
}

/**
 * ComskipRunner with the process-status read under test control.
 *
 * Lets a test hold the status at "still running" for a chosen number of reads,
 * which reproduces the pipes-drained-before-the-process-is-reapable ordering
 * exactly instead of hammering the real thing and hoping the kernel obliges.
 *
 * @since 0.12.0
 */
class StatusSeamComskipRunner extends ComskipRunner
{
    /** @var int Status reads to report as running; negative means always */
    private int $forcedRunningReads;

    /** @var int Status reads made so far */
    private int $reads = 0;

    /**
     * @param string $comskipPath Path to the fake comskip binary
     * @param int $forcedRunningReads Number of status reads to force to "running",
     *                                or a negative value to force every read
     * @param int|null $timeoutSeconds Execution timeout override in seconds
     */
    public function __construct(string $comskipPath, int $forcedRunningReads, ?int $timeoutSeconds = null)
    {
        parent::__construct($comskipPath, null, $timeoutSeconds);
        $this->forcedRunningReads = $forcedRunningReads;
    }

    /**
     * Number of status reads made so far.
     *
     * Lets a test assert which way the run left the read loop.
     */
    public function statusReads(): int
    {
        return $this->reads;
    }

    /**
     * @param resource $process Process handle from proc_open()
     *
     * @return array{running: bool, exitcode: int} Status array, possibly forced to "running"
     */
    #[\Override]
    protected function processStatus($process): array
    {
        $status = parent::processStatus($process);
        $this->reads++;

        if ($this->forcedRunningReads < 0 || $this->reads <= $this->forcedRunningReads) {
            // Union keeps the left-hand overrides and fills the rest from the real status.
            return ['running' => true, 'exitcode' => -1] + $status;
        }

        return $status;
    }
}

/**
 * ComskipRunner with a fake monotonic clock over the EDL grace window.
 *
 * The grace loop's 0.1s tick advances the fake clock and is counted instead of
 * slept; every other sleep width (poll loop, exit-code wait) falls through to
 * real time, so the rest of the run behaves normally. A wait loop that stops
 * consulting monotonicNanos() never advances the fake clock and records zero
 * ticks — which is exactly how the old tick-counted, half-second-effective
 * loop is convicted without the test itself waiting five seconds.
 *
 * @since S-server-stream-29
 */
class FakeClockComskipRunner extends ComskipRunner
{
    /** @var int Fake monotonic clock in nanoseconds */
    private int $fakeNanos = 0;

    /** @var int Number of intercepted 0.1s grace ticks */
    private int $graceTicks = 0;

    /**
     * Number of grace ticks the wait loop asked for.
     */
    public function graceTicks(): int
    {
        return $this->graceTicks;
    }

    #[\Override]
    protected function monotonicNanos(): int
    {
        return $this->fakeNanos;
    }

    #[\Override]
    protected function nonBlockingSleep(float $seconds): void
    {
        if (abs($seconds - 0.1) < 0.000_001) {
            $this->graceTicks++;
            $this->fakeNanos += (int) ($seconds * 1_000_000_000);

            return;
        }

        usleep((int) ($seconds * 1_000_000));
    }
}
