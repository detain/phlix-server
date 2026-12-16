<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Metadata\Writer;

use Phlix\Admin\SettingsRepository;
use Phlix\Media\Library\MediaItem;
use Phlix\Media\Metadata\EmbeddedWritePolicy;
use Phlix\Media\Metadata\MetadataOverwritePolicy;
use Phlix\Media\Metadata\Writer\EmbeddedMetadataWriter;
use Phlix\Media\Metadata\Writer\ExecExternalCommandRunner;
use Phlix\Media\Metadata\Writer\ExternalCommandRunnerInterface;
use PHPUnit\Framework\TestCase;

/**
 * S89 — the exec seam runs REAL processes. Hand-written exit codes would
 * certify only the fake's shape (S345 rule 2), so every arm here invokes the
 * actual /bin/sh: success, failure, stderr separation, and the temp-file
 * hygiene the ZeroResidueCensus will enforce suite-wide.
 */
final class ExternalCommandRunnerTest extends TestCase
{
    private ExecExternalCommandRunner $runner;

    #[\Override]
    protected function setUp(): void
    {
        $this->runner = new ExecExternalCommandRunner();
    }

    public function test_it_is_the_interface_implementation(): void
    {
        $this->assertInstanceOf(ExternalCommandRunnerInterface::class, $this->runner);
    }

    public function test_a_successful_command_reports_zero_and_captures_stdout(): void
    {
        $result = $this->runner->run('/bin/echo runner-probe');

        $this->assertSame(0, $result['exitCode']);
        $this->assertSame('runner-probe', trim($result['stdout']));
    }

    public function test_a_failing_command_reports_its_real_exit_code(): void
    {
        // Negative control for the whole seam: an implementation that always
        // reported 0 would make every interrupted-remux assertion downstream
        // vacuous. /bin/false exits 1 for real.
        $result = $this->runner->run('/bin/false');

        $this->assertNotSame(0, $result['exitCode']);
        $this->assertSame(1, $result['exitCode']);
    }

    public function test_stderr_is_captured_on_its_own_channel_not_merged_into_stdout(): void
    {
        // The remux failure diagnostics the writer surfaces come from stderr;
        // a `2>&1` merge would garble them, a dropped redirect would lose them.
        $result = $this->runner->run("/bin/sh -c 'echo to-err 1>&2; echo to-out'");

        $this->assertSame(0, $result['exitCode']);
        $this->assertStringContainsString('to-err', $result['stderr']);
        $this->assertStringContainsString('to-out', $result['stdout']);
        $this->assertStringNotContainsString('to-err', $result['stdout']);
    }

    public function test_a_killed_process_surfaces_the_shell_signal_exit_shape(): void
    {
        // 128+SIGTERM(15)=143: the exit-code half of "interrupted remux" as an
        // ACTUAL signal death of an ACTUAL binary (the write-side half —
        // partial temp, original intact — is pinned in EmbeddedMetadataWriterTest
        // and the real-tool suite; this seam cannot produce that alone).
        $result = $this->runner->run("/bin/sh -c 'kill -TERM \$\$'");

        $this->assertSame(143, $result['exitCode']);
    }

    public function test_the_runner_leaves_no_temp_redirect_files_behind(): void
    {
        // The metadata-012 deadline rewrite replaced the per-call stderr
        // redirect file with own pipes; the glob stays as the reintroduction
        // guard — no phlix_execcmd_* temp may ever appear around runner calls.
        // The /tmp/phlix_* residue census covers the suite run, but it would
        // PASS on a stale baseline entry — this is the runner's own control.
        $before = glob(sys_get_temp_dir() . '/phlix_execcmd_*') ?: [];
        $this->runner->run('/bin/echo hygiene');
        $this->runner->run('/bin/false');
        $after = glob(sys_get_temp_dir() . '/phlix_execcmd_*') ?: [];

        $this->assertSame($before, $after);
    }

    public function test_a_stuck_command_is_killed_at_its_deadline_and_classified_timedout(): void
    {
        // metadata-012 law: a wedged child (stuck remux) must die at its
        // deadline instead of blocking the single consumer fork forever.
        $start = microtime(true);
        $result = $this->runner->run("/bin/sh -c 'sleep 40'", 1.0);
        $elapsed = microtime(true) - $start;

        $this->assertLessThan(10.0, $elapsed, 'The deadline must bound the wall clock, not the child.');
        $this->assertSame(124, $result['exitCode'], 'timeout(1) reports the deadline with exit code 124.');
        $this->assertSame('timedout', $result['exitClass'] ?? null);
    }

    public function test_the_deadline_kill_takes_the_whole_process_group_with_it(): void
    {
        // Killing only the direct child would orphan a backgrounded leg of the
        // same command line — the wedge shape the finding describes. The
        // backgrounded sleep must be dead too when run() returns. (cmdline
        // probe instead of a liveness kill: a recycled PID must not flake it.)
        //
        // Review I-2: the wall clock is pinned FIRST, because the survivor
        // probe is only meaningful while it runs inside the bounded wait —
        // `timeout --foreground` (mutant M2) kills just the direct child, the
        // orphan holds the pipe write-ends, and an EOF-driven drain would
        // return ~41 s later having "proven" a kill that never happened.
        $marker = sys_get_temp_dir() . '/phlix_pgid_probe_' . bin2hex(random_bytes(6)) . '.pid';
        $command = "/bin/sh -c 'sleep 41 & echo $! > " . escapeshellarg($marker) . "; sleep 41'";

        $start = microtime(true);
        $result = $this->runner->run($command, 1.0);
        $elapsed = microtime(true) - $start;

        $bound = 1.0 + ExecExternalCommandRunner::KILL_GRACE_SECONDS
            + ExecExternalCommandRunner::DRAIN_STOP_MARGIN_SECONDS + 2.0;
        $this->assertLessThan(
            $bound,
            $elapsed,
            'The group kill must free the pipes inside the bounded wait, not the orphans lifetime.'
        );
        $this->assertSame(124, $result['exitCode']);
        $bgPid = (int) trim((string) @file_get_contents($marker));
        @unlink($marker);
        $this->assertGreaterThan(0, $bgPid, 'The fixture must have recorded its backgrounded child.');
        $this->assertStringNotContainsString(
            'sleep',
            (string) @file_get_contents('/proc/' . $bgPid . '/cmdline'),
            'The group kill must have destroyed the backgrounded grandchild.'
        );
    }

    public function test_an_escaped_daemon_holding_the_pipes_never_extends_the_deadline_wait(): void
    {
        // Review I-3 (drain-stop law): a command can daemonize OUTSIDE the
        // timeout group (`setsid`) and keep the inherited write-ends open
        // after the supervised command itself exits clean. That escaped daemon
        // survives the group kill BY DESIGN — what a deadline must still
        // guarantee is that the WAIT is bounded: the drain abandons at
        // deadline + kill grace + drain margin instead of inheriting the
        // survivor's lifetime. Removing the drain stop must redden THIS test
        // by name (the call would return only after the 20 s daemon sleeps).
        $command = "/bin/sh -c 'setsid sleep 20 & exit 0'";

        $start = microtime(true);
        $result = $this->runner->run($command, 1.0);
        $elapsed = microtime(true) - $start;

        $bound = 1.0 + ExecExternalCommandRunner::KILL_GRACE_SECONDS
            + ExecExternalCommandRunner::DRAIN_STOP_MARGIN_SECONDS + 2.0;
        $this->assertLessThan(
            $bound,
            $elapsed,
            'An escaped daemon may outlive the deadline, but it must never extend the wait for it.'
        );
        $this->assertSame(0, $result['exitCode'], 'The supervised command exited clean before the stop.');
        $this->assertSame('ok', $result['exitClass'] ?? null);
    }

    public function test_stdout_is_capped_and_a_flood_never_blocks_the_producer(): void
    {
        // Past the cap bytes are DISCARDED while the drain keeps reading:
        // the child must still run to normal completion, and the collected
        // buffer must never grow past the ceiling.
        $cap = ExecExternalCommandRunner::MAX_OUTPUT_BYTES;
        $result = $this->runner->run("/bin/sh -c 'head -c " . ($cap * 3) . " /dev/zero'", 15.0);

        $this->assertSame(0, $result['exitCode'], 'The producer must drain to EOF even past the cap.');
        $this->assertLessThanOrEqual($cap, strlen($result['stdout']));
    }

    public function test_exit_class_labels_the_ordinary_exit_shapes(): void
    {
        // The classification the worker requeue law reads: zero is ok, a
        // plain failure is failed, signal death (128+signum) is signaled.
        $this->assertSame('ok', ($this->runner->run('/bin/true'))['exitClass'] ?? null);
        $this->assertSame('failed', ($this->runner->run('/bin/false'))['exitClass'] ?? null);
        $this->assertSame('signaled', ($this->runner->run("/bin/sh -c 'kill -TERM \$\$'"))['exitClass'] ?? null);
    }

    public function test_the_embedded_writer_passes_its_remux_deadline_to_the_runner(): void
    {
        // metadata-012, client side: the production remux leg must hand the
        // runner a bounded deadline instead of running unbounded.
        $dir = sys_get_temp_dir() . '/phlix_remux_deadline_' . bin2hex(random_bytes(6));
        $this->assertTrue(mkdir($dir, 0755, true));
        $media = $dir . '/dune.mkv';
        $this->assertIsInt(file_put_contents($media, 'stub-video-bytes'));

        try {
            $settings = $this->createMock(SettingsRepository::class);
            $settings->method('getEffective')->willReturnCallback(
                static fn (string $key): mixed => $key === EmbeddedWritePolicy::SETTING_KEY ? 'true' : null,
            );

            $capture = new CaptureTimeoutRunner();
            $writer = new EmbeddedMetadataWriter(
                new EmbeddedWritePolicy($settings),
                new MetadataOverwritePolicy(),
                $capture,
            );
            $item = MediaItem::fromRow([
                'id' => 'item-wto',
                'name' => 'Dune',
                'type' => 'movie',
                'path' => $media,
                'metadata_json' => json_encode(['name' => 'Dune', 'year' => 2021]),
            ]);

            $writer->write($item, ['name' => 'Dune', 'year' => 2021], $dir);

            $this->assertCount(1, $capture->timeouts, 'Exactly the remux leg runs through the seam.');
            $this->assertSame(
                EmbeddedMetadataWriter::FFMPEG_REMUX_TIMEOUT_SECONDS,
                $capture->timeouts[0],
                'The remux leg must pass the writer deadline, never null.',
            );
        } finally {
            foreach ((array) glob($dir . '/*') as $leftover) {
                if (is_string($leftover)) {
                    @unlink($leftover);
                }
            }
            @rmdir($dir);
        }
    }
}

/**
 * Call-capturing runner double for the deadline-plumbing pin (metadata-012):
 * records the timeout each leg passes so the test can pin the writer's own
 * deadline at the seam without exec'ing anything real.
 */
final class CaptureTimeoutRunner implements ExternalCommandRunnerInterface
{
    /** @var list<string> */
    public array $calls = [];

    /** @var list<float|null> */
    public array $timeouts = [];

    #[\Override]
    public function run(string $commandLine, ?float $timeoutSeconds = null): array
    {
        $this->calls[] = $commandLine;
        $this->timeouts[] = $timeoutSeconds;

        // Simulate a COMPLETED tool run the way the S89 scripted fake does:
        // the staged sibling is the line's LAST single-quoted token (the
        // writer's createStage path), and publish demands non-empty bytes.
        if (preg_match("/'((?:[^']|'\\\\'')*)'\s*$/", $commandLine, $m)) {
            $token = str_replace("'\\''", "'", $m[1]);
            if (str_contains($token, '.phlix-embed.tmp.')) {
                file_put_contents($token, 'staged-remux-bytes');
            }
        }

        return ['exitCode' => 0, 'stdout' => '', 'stderr' => '', 'exitClass' => 'ok'];
    }
}
