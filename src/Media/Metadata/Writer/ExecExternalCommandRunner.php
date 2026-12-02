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
 * A command that daemonizes its own children outside the timeout group while
 * still holding the pipes can extend the wait past a child that exited;
 * production commands (ffmpeg remux) never do, and a deadline bounds even
 * that shape.
 *
 * @since S89
 */
final class ExecExternalCommandRunner implements ExternalCommandRunnerInterface
{
    /** Hard cap on bytes RETAINED from each output channel; extra bytes drain and discard. */
    public const MAX_OUTPUT_BYTES = 1048576;

    /** Grace window `timeout` grants between group SIGTERM and group SIGKILL. */
    public const KILL_GRACE_SECONDS = 5;

    /** coreutils `timeout` status when the command was terminated at its deadline. */
    private const EXIT_TIMEDOUT = 124;

    /** Same event when the grace window expired and the KILL landed first. */
    private const EXIT_KILLED_AFTER_GRACE = 137;

    /**
     * @return array{exitCode: int, stdout: string, stderr: string, exitClass: string}
     */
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
        $startedAt = microtime(true);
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

        [$stdout, $stderr] = $this->drainCapped($pipes[1], $pipes[2]);
        $exitCode = proc_close($process);
        $elapsed = microtime(true) - $startedAt;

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
     * @param resource $stdoutPipe
     * @param resource $stderrPipe
     *
     * @return array{0: string, 1: string}
     */
    private function drainCapped($stdoutPipe, $stderrPipe): array
    {
        $stdout = '';
        $stderr = '';
        $readers = [$stdoutPipe, $stderrPipe];

        while ($readers !== []) {
            $ready = $readers;
            $writing = $except = null;
            if (@stream_select($ready, $writing, $except, 5) === false) {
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
