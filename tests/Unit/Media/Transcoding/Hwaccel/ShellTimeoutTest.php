<?php

/**
 * Phlix media server component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Transcoding\Hwaccel;

use Phlix\Media\Transcoding\Hwaccel\ShellTimeout;
use PHPUnit\Framework\TestCase;

/**
 * S-server-stream-20: pins for the guarded shell-exec wrapper every hardware
 * probe already routes through (S-stream-17's cure, landed at 89655344).
 *
 * These run REAL `timeout`-wrapped commands on the test host (coreutils
 * `timeout` is part of the CI ubuntu image and of every dev box this suite
 * has ever passed on; the wrapper degrades to the shell's own failure
 * semantics without it, which the null-return pins below would observe as a
 * hung test, never a false green). Budget: one arm sleeps 1 wall-second under
 * a clamped timeout; the rest are instant echoes.
 *
 * What is load-bearing here:
 *  - stdout passes through verbatim;
 *  - the timeout actually engages (a long sleep is cut far short of its own
 *    duration — delete the `timeout` wrap and this pin hangs the suite red,
 *    which is the loudest possible tooth);
 *  - a command that produces no output — because it timed out, failed, or
 *    printed nothing — returns null (the probes' own "no answer" signal),
 *    matching the venue-confirmed shell_exec semantics (empty output is
 *    null on this PHP);
 *  - ffmpegProbe/gpuTool differ only in their deadline, never in plumbing.
 *
 * @see ShellTimeout
 */
final class ShellTimeoutTest extends TestCase
{
    public function test_exec_passes_stdout_through_verbatim(): void
    {
        $this->assertSame("hi\n", ShellTimeout::exec('echo hi'));
    }

    public function test_exec_clamps_a_runaway_command_to_the_requested_deadline(): void
    {
        $started = hrtime(true);
        $output = ShellTimeout::exec('sleep 5', 1);
        $elapsedNs = hrtime(true) - $started;

        $this->assertNull($output, 'a killed command produced no output; null is the probes\' no-answer signal.');
        $this->assertLessThan(
            4_000_000_000,
            $elapsedNs,
            'the 1s deadline must cut a 5s sleep — the timeout wrap is load-bearing, not decorative.',
        );
    }

    public function test_exec_of_a_missing_binary_degrades_to_the_null_no_answer(): void
    {
        // stderr is dropped by the wrapper's 2>/dev/null and nothing reaches
        // stdout, so the documented fail-closed signal is exactly the same
        // null a timeout or an empty producer yields. Callers already branch
        // on it (the probe layer treats null as "not available").
        $this->assertNull(ShellTimeout::exec('definitely-not-a-command-xyz'));
    }

    public function test_probe_helpers_delegate_to_the_same_wrapper(): void
    {
        // The deadline difference between the two helpers is a constant
        // (FFMPEG_TIMEOUT 10 vs GPU_TOOL_TIMEOUT 5 — asserted indirectly by
        // the explicit-deadline clamp test above, which pins that whatever
        // int exec() is handed is what wraps the command). What is pinned
        // here is that neither helper re-implements or bypasses the wrap:
        // they return the same shaped answer as exec() for the same command.
        $this->assertSame("f\n", ShellTimeout::ffmpegProbe('echo f'));
        $this->assertSame("g\n", ShellTimeout::gpuTool('echo g'));
        $this->assertNull(ShellTimeout::ffmpegProbe('definitely-not-a-command-xyz'));
        $this->assertNull(ShellTimeout::gpuTool('definitely-not-a-command-xyz'));
    }
}
