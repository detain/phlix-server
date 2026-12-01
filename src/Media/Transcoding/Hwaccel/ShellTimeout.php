<?php

/**
 * Phlix media server component: Hwaccel Shell Timeout Utility.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Media\Transcoding\Hwaccel;

/**
 * Runs shell commands with timeouts to prevent coroutine deadlock during shutdown.
 *
 * Uses the `timeout` utility (coreutils), which is available on all Linux
 * systems. Every command is wrapped unconditionally — there is no unwrapped
 * fallback path: if the `timeout` binary itself is unavailable the shell
 * cannot start the command at all, so exec() yields no output and callers
 * degrade as they already do for any failed probe (fail-closed, the safe
 * direction for hardware capability probing).
 *
 * On expiry `timeout` sends SIGTERM at DURATION seconds; if the command is
 * still alive KILL_GRACE_SECONDS later it escalates to SIGKILL via the `-k`
 * flag, so a command that traps or ignores SIGTERM cannot pin a worker.
 *
 * @since 0.11.0
 */
final class ShellTimeout
{
    /** Timeout for ffmpeg probe commands (encoders/decoders/help) in seconds */
    private const FFMPEG_TIMEOUT = 10;

    /** Timeout for GPU system tools in seconds */
    private const GPU_TOOL_TIMEOUT = 5;

    /** SIGTERM-to-SIGKILL escalation grace passed to `timeout -k`, in seconds */
    private const KILL_GRACE_SECONDS = 5;

    /**
     * Runs a shell command with a timeout using the `timeout` utility.
     *
     * @param string $command The shell command to run
     * @param int    $timeoutSeconds Maximum seconds before SIGTERM is sent;
     *                               SIGKILL follows KILL_GRACE_SECONDS later
     *
     * @return string|null The command's stdout as a string, or null when the
     *                     wrapped command produced no output (timed out and
     *                     killed, failed, or simply printed nothing); callers
     *                     that need the killed/failed case distinguish it from
     *                     empty-signal output by content, never by null-ness
     */
    public static function exec(string $command, int $timeoutSeconds = self::FFMPEG_TIMEOUT): ?string
    {
        // timeout -k <grace> <duration>: SIGTERM at <duration>, then SIGKILL
        // <grace> seconds later if the process ignored the first signal.
        $wrappedCommand = sprintf(
            'timeout -k %d %d %s 2>/dev/null',
            self::KILL_GRACE_SECONDS,
            $timeoutSeconds,
            $command
        );

        $output = shell_exec($wrappedCommand);

        return is_string($output) ? $output : null;
    }

    /**
     * Runs an ffmpeg probe command with the standard ffmpeg timeout.
     * Use for: -encoders, -decoders, -hwaccels, -formats, -protocols, -filters, -help
     */
    public static function ffmpegProbe(string $command): ?string
    {
        return self::exec($command, self::FFMPEG_TIMEOUT);
    }

    /**
     * Runs a GPU system tool command (nvidia-smi, vainfo, v4l2-ctl, etc.) with a short timeout.
     */
    public static function gpuTool(string $command): ?string
    {
        return self::exec($command, self::GPU_TOOL_TIMEOUT);
    }
}
