<?php

/**
 * Phlix media server component: Metadata.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Media\Metadata\Writer;

/**
 * Production {@see ExternalCommandRunnerInterface}: one already-escaped
 * command line supervised through `proc_open()` under a coreutils
 * `timeout` wrapper (S89, deadline per metadata-012).
 *
 * The wrapper grammar mirrors {@see \Phlix\Common\Process\Detached} (SV-4.2):
 * `exec timeout -k <grace>s <deadline>s sh -c <quoted caller line>`, with
 * `0` meaning no deadline — the same blocking-to-completion behavior the
 * pre-metadata-012 `exec()` implementation had, and the interface default.
 * When a deadline is set, `timeout` SIGTERMs the child's whole process group
 * at the deadline, waits the grace window, then SIGKILLs survivors: a hung
 * remux — or any sleeper it backgrounded — is destroyed, not orphaned, so one
 * stuck binary can never wedge the single metadata-write fork forever.
 *
 * stdout/stderr are drained off non-blocking pipes until EOF, each capped at
 * {@see self::MAX_OUTPUT_BYTES}: the cap discards bytes but keeps draining, so
 * a chatty child never blocks on a full pipe while the deadline stays armed.
 * Signal death still surfaces as `128 + signum` through both wrapper shapes
 * (measured — the existing 143 pin proves it), and the final `exitClass` label
 * distinguishes the deadline kill (`timedout`, coreutils status 124/137 past
 * the deadline) from an ordinary refusal (`failed`).
 *
 * Blocking remains deliberate and documented: the only caller is
 * {@see EmbeddedMetadataWriter}, which only ever runs inside the managed
 * `metadata-write` fork where blocking filesystem and process I/O is the
 * established contract (S87 AC 2, {@see MetadataWriteWorker} class docblock) —
 * never on the scan path or an HTTP worker. The difference since metadata-012
 * is that blocking is now BOUNDED whenever the caller passes a deadline.
 *
 * A command that daemonizes its own children (e.g. via `setsid`) escapes the
 * timeout group's kill and can keep the pipe write-ends open after the
 * supervised command itself is gone; such an escaped daemon SURVIVES. What a
 * deadline still guarantees is that the WAIT is bounded: the drain gives up at
 * deadline + kill grace + {@see self::DRAIN_STOP_MARGIN_SECONDS} and classifies
 * what it collected, so even that shape cannot wedge the fork indefinitely.
 * Production commands (ffmpeg remux) never do it.
 *
 * @since S89
 */
final class ExecExternalCommandRunner implements ExternalCommandRunnerInterface
{
    /** Hard cap on bytes RETAINED from each output channel; extra bytes drain and discard. */
    public const MAX_OUTPUT_BYTES = 1048576;

    /** Grace window `timeout` grants between group SIGTERM and group SIGKILL. */
    public const KILL_GRACE_SECONDS = 5;

    /**
     * Slack past deadline + kill grace after which the pipe drain stops waiting
     * for EOF: a child that daemonized outside the timeout group survives the
     * kill, and the drain must not inherit an unbounded wait from it.
     */
    public const DRAIN_STOP_MARGIN_SECONDS = 2.0;

    /**
     * Nanoseconds in one second — the only scale this class crosses. `hrtime(true)`
     * stamps instants in integer nanoseconds on the monotonic axis (AGENTS.md
     * "Monotonic Time"), while every quantity the deadline logic reasons about is
     * SECONDS: the caller's `$timeoutSeconds`, {@see self::KILL_GRACE_SECONDS},
     * {@see self::DRAIN_STOP_MARGIN_SECONDS}, the elapsed value handed to
     * classify() and the stream_select() budget. Every crossing is an explicit
     * multiply or divide by this constant, so no comparison in the file mixes axes.
     */
    private const NANOS_PER_SECOND = 1_000_000_000.0;

    /** coreutils `timeout` status when the command was terminated at its deadline. */
    private const EXIT_TIMEDOUT = 124;

    /** Same event when the grace window expired and the KILL landed first. */
    private const EXIT_KILLED_AFTER_GRACE = 137;

    /**
     * @return array{exitCode: int, stdout: string, stderr: string, exitClass: string}
     */
    #[\Override]
    public function run(string $commandLine, ?float $timeoutSeconds = null): array
    {
        $deadlineSeconds = $timeoutSeconds !== null && $timeoutSeconds > 0.0 ? (int) ceil($timeoutSeconds) : 0;

        // The outer sh is exec-replaced by timeout, so the tracked child IS
        // timeout; `timeout` then owns an isolated process group for the
        // caller's line and group-kills it. Only the wrapper tokens are
        // quoted here — what the caller escaped is exactly what runs.
        $supervised = sprintf(
            'exec timeout -k %ds %ds sh -c %s',
            self::KILL_GRACE_SECONDS,
            $deadlineSeconds,
            escapeshellarg($commandLine),
        );

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $pipes = [];
        // Monotonic instant in integer nanoseconds: an NTP step taken mid-remux
        // must not move the deadline this call is bounded by.
        $startedAtNs = hrtime(true);
        $process = @proc_open($supervised, $descriptors, $pipes, null, null, ['blocking_pipes' => false]);
        if (!is_resource($process)) {
            // No child at all; a negative synthetic code is the documented
            // runner-failure shape (fail-loud, the pre-012 tempnam arm).
            return [
                'exitCode' => -1,
                'stdout' => '',
                'stderr' => 'proc_open() failed to spawn the external command',
                'exitClass' => 'failed',
            ];
        }

        // The caller's line carries `-nostdin` in production; closing our end
        // regardless guarantees nothing downstream can block reading it.
        fclose($pipes[0]);
        stream_set_blocking($pipes[1], false);
        stream_set_blocking($pipes[2], false);

        // With a deadline armed, the wait is bounded even against a child that
        // daemonized outside the timeout group and kept the write-ends open:
        // past the grace window the group is dead, so a still-open pipe can
        // only be held by an escaped survivor — abandon the drain, never it.
        // The budget is summed in SECONDS (all three terms are seconds) and scaled
        // once into nanoseconds, so $stopAtNs stays on $startedAtNs's axis.
        $stopAtNs = $deadlineSeconds > 0
            ? $startedAtNs + (int) round(
                ($deadlineSeconds + self::KILL_GRACE_SECONDS + self::DRAIN_STOP_MARGIN_SECONDS)
                * self::NANOS_PER_SECOND
            )
            : 0;

        [$stdout, $stderr] = $this->drainCapped($pipes[1], $pipes[2], $stopAtNs);
        $exitCode = proc_close($process);
        // Converted back to SECONDS on the way out, because that is the domain
        // classify() reads: it compares $elapsed against $deadlineSeconds.
        $elapsed = (hrtime(true) - $startedAtNs) / self::NANOS_PER_SECOND;

        return [
            'exitCode' => $exitCode,
            'stdout' => $stdout,
            'stderr' => $stderr,
            'exitClass' => $this->classify($exitCode, $elapsed, $deadlineSeconds),
        ];
    }

    /**
     * Read both pipes to EOF without ever blocking the child; bytes past the
     * per-channel cap are consumed and discarded so a loud command finishes
     * instead of stalling on a full pipe buffer.
     *
     * When a deadline was armed, `$stopAtNs` is the monotonic instant past which
     * the drain abandons waiting for EOF — an `hrtime(true)` stamp in integer
     * nanoseconds, on the same axis as the instant it is compared with. The only
     * shape that can keep EOF from arriving after the group kill is an escaped
     * daemon holding the write-ends, and waiting it forever is exactly the wedge
     * the deadline exists to prevent. `$stopAtNs = 0` means "no deadline, drain
     * to EOF" (the documented no-deadline shape).
     *
     * @param resource $stdoutPipe
     * @param resource $stderrPipe
     *
     * @return array{0: string, 1: string}
     */
    private function drainCapped($stdoutPipe, $stderrPipe, int $stopAtNs = 0): array
    {
        $stdout = '';
        $stderr = '';
        $readers = [$stdoutPipe, $stderrPipe];

        while ($readers !== []) {
            if ($stopAtNs > 0 && hrtime(true) >= $stopAtNs) {
                // EOF never arrived because an escaped daemon (outside the
                // timeout group) still holds the write-ends; the supervised
                // command's own fate is already sealed. Stop waiting, close
                // our ends, and let the caller classify what was collected.
                foreach ($readers as $reader) {
                    fclose($reader);
                }

                break;
            }

            $ready = $readers;
            $writing = $except = null;
            $selectSeconds = 5;
            $selectMicros = 0;
            if ($stopAtNs > 0) {
                // Nanoseconds → SECONDS: $remaining keeps the seconds meaning it
                // always had, so the whole-second / microsecond split below is
                // untouched — its 1000000 is the seconds→µs step stream_select()
                // asks for, not a clock-scale conversion.
                $remaining = ($stopAtNs - hrtime(true)) / self::NANOS_PER_SECOND;
                if ($remaining < $selectSeconds) {
                    $selectSeconds = max(0, (int) floor($remaining));
                    $selectMicros = (int) ((min($remaining, $selectSeconds + 1.0) - $selectSeconds) * 1000000);
                }
            }

            if (@stream_select($ready, $writing, $except, $selectSeconds, $selectMicros) === false) {
                break;
            }

            foreach ($ready as $stream) {
                $chunk = fread($stream, 65536);
                if ($chunk === false || $chunk === '') {
                    if (feof($stream)) {
                        fclose($stream);
                        $readers = array_values(array_filter($readers, static fn ($reader) => $reader !== $stream));
                    }

                    continue;
                }

                if ($stream === $stdoutPipe) {
                    $stdout .= substr($chunk, 0, max(0, self::MAX_OUTPUT_BYTES - strlen($stdout)));
                } else {
                    $stderr .= substr($chunk, 0, max(0, self::MAX_OUTPUT_BYTES - strlen($stderr)));
                }
            }
        }

        return [$stdout, $stderr];
    }

    /**
     * Label the final exit. A 124/137 seen only AT/AFTER the armed deadline is
     * the supervised kill; the same codes before it came from the command
     * itself (an internal script can legitimately exit 124 — the distinction
     * is message-only: any non-zero exit already fails the write upstream).
     */
    private function classify(int $exitCode, float $elapsedSeconds, int $deadlineSeconds): string
    {
        if ($exitCode === 0) {
            return 'ok';
        }

        if (
            $deadlineSeconds > 0
            && ($exitCode === self::EXIT_TIMEDOUT || $exitCode === self::EXIT_KILLED_AFTER_GRACE)
            && $elapsedSeconds >= $deadlineSeconds - 0.25
        ) {
            return 'timedout';
        }

        // Signal death of the supervised shell (128 + signum, including the
        // -signum negative shape from injected runners).
        return $exitCode >= 128 || $exitCode < 0 ? 'signaled' : 'failed';
    }
}
