<?php

/**
 * Phlix media server component: Common process primitives.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Common\Process;

/**
 * The estate's canonical DETACHED-spawn grammar (E-12).
 *
 * A detached spawn must survive five things a bare `cmd &` does not:
 *  - SIGHUP when the spawning PHP shell returns        -> `nohup`;
 *  - the caller needing the child's real PID           -> `& echo $!`
 *    (both child streams are redirected to the log so the line's ONLY
 *    stdout content is the pid);
 *  - a stuck capture/encode holding a tuner forever    -> the SV-4.2
 *    `timeout <transcode_timeout>` wrapper (0 disables the wrapper);
 *  - the wrapper ignoring its SIGTERM and swallowing
 *    the kill silently                        -> `timeout -k <grace> -s TERM`
 *    (TERM at expiry, KILL of the child group one grace window later);
 *  - a "successful" stop that only ever reached the wrapper while ffmpeg
 *    kept recording underneath it (phlix-server-stream-001: orphaned
 *    captures holding tuners after terminate)  -> `setsid`, so the
 *    recorded pid LEADS a process group and {@see isGroupLeader()}-gated
 *    group signals reach the whole tree.
 *
 * Two spawn sites built this grammar independently (E-12): FfmpegRunner's
 * detached HLS transcodes and Recorder's live capture, each carrying the
 * same SV-4.2 rationale prose. This class is now the single source of the
 * string shape; each site keeps its own POLICY (which timeout value, which
 * log path, whether sentinels are used) and delegates the grammar.
 *
 * SENTINELS ARE OPT-IN BY DESIGN. FfmpegRunner's transcodes publish
 * `.complete`/`.failed` marker files into the output directory for its
 * job-reaper; Recorder deliberately has NO sentinels — its dossier note is
 * explicit that the on-disk footprint of a capture is only the log file.
 * Passing `$sentinelOutDir = null` yields the Recorder shape verbatim;
 * passing a directory yields the FfmpegRunner if/then/else shape verbatim.
 * The E-12 adoption itself changed neither consumer's argv (behavior-
 * disclosure law: a refactor may not silently grow the on-disk footprint).
 * S-server-stream-01 THEN deliberately moved the emitted bytes: every
 * detached spawn now launches under `setsid` with a kill-after-grace
 * `timeout -k` wrapper — an intended behavior change (the orphaned-capture
 * cure), pinned in the same commit by SpawnSiteCorpusTest's re-derived
 * goldens rather than smuggled through silently.
 */
final class Detached
{
    /**
     * Grace (seconds) the `timeout` wrapper waits after its expiry SIGTERM
     * before escalating to SIGKILL of its child — the S-server-stream-01
     * kill-after window for every detached spawn. Mirrors the posture
     * FfmpegRunner's segment launcher already ships (its
     * TIMEOUT_KILL_GRACE_SECONDS, SV-4.2 finding #4) so whole-file and
     * recording spawns escalate identically.
     */
    public const TIMEOUT_KILL_GRACE_SECONDS = 10;

    /**
     * Build the `nohup setsid … > log 2>&1 & echo $!` launch line.
     *
     * @param string       $command        The fully-built command to run detached.
     * @param string       $logPath        Combined stdout/stderr log file path.
     * @param int          $timeoutSecs    SV-4.2 wrapper bound; 0 = no wrapper.
     * @param string|null  $sentinelOutDir Output dir for `.complete`/`.failed`
     *                                     sentinels; null = no sentinels and no
     *                                     if/then/else wrapper (Recorder shape).
     * @param array<mixed> $trailingCmds   Extra shell statements appended to the
     *                                     success branch (non-string and empty
     *                                     entries are dropped, matching the
     *                                     historical FfmpegRunner filter).
     *
     * @return string The complete launch line for one shell evaluation.
     *
     * @throws \InvalidArgumentException When trailing commands are passed
     *                                   without a sentinel directory — the
     *                                   trailing list only has a home inside
     *                                   the success branch; silently dropping
     *                                   it would be an invisible behavior loss.
     *
     * @since E-12 (SV-4.2 grammar consolidated)
     * @since S-server-stream-01 (setsid group ownership + kill-after grace)
     */
    public static function buildLaunch(
        string $command,
        string $logPath,
        int $timeoutSecs,
        ?string $sentinelOutDir = null,
        array $trailingCmds = []
    ): string {
        $inner = $command;

        if ($sentinelOutDir !== null) {
            $then = 'touch ' . escapeshellarg($sentinelOutDir . '/.complete');
            foreach ($trailingCmds as $trailing) {
                if (is_string($trailing) && $trailing !== '') {
                    $then .= '; ' . $trailing;
                }
            }
            $inner = 'if ' . $command . '; then ' . $then
                . '; else touch ' . escapeshellarg($sentinelOutDir . '/.failed') . '; fi';
        } elseif ($trailingCmds !== []) {
            throw new \InvalidArgumentException(
                'Detached::buildLaunch(): trailing commands require a sentinel directory — '
                . 'they only execute inside the success branch.'
            );
        }

        // SV-4.2: wrap in timeout to enforce transcode_timeout.
        // S-server-stream-01: `-k <grace> -s TERM` makes timeout escalate to
        // SIGKILL of its child after the grace window when the capture/encode
        // ignores the expiry TERM (finding #4 backstop, now estate-wide).
        if ($timeoutSecs > 0) {
            $inner = 'timeout -k ' . self::TIMEOUT_KILL_GRACE_SECONDS . ' -s TERM '
                . (int) $timeoutSecs . ' sh -c ' . escapeshellarg($inner);
        } else {
            $inner = 'sh -c ' . escapeshellarg($inner);
        }

        // S-server-stream-01 (phlix-server-stream-001): `setsid` puts the spawn
        // in its own process group led by the recorded pid, so a caller that
        // later signals `-<pid>` reaches the wrapper AND every process it left
        // behind. A plain pid-kill could stop only the wrapper and let ffmpeg
        // keep recording, orphaned (the "wrapper-only kill" defect).
        return sprintf(
            'nohup setsid %s > %s 2>&1 & echo $!',
            $inner,
            escapeshellarg($logPath)
        );
    }

    /**
     * Parse the PID printed by a launch line's `echo $!`.
     *
     * A non-string or blank result means the spawn never happened — the line
     * always echoes the forked child's PID, so no output means no child.
     *
     * @param mixed $output Raw capture of the launch line's stdout.
     *
     * @return int The child PID, or 0 when the launch failed.
     *
     * @since E-12
     */
    public static function pidFromLaunch(mixed $output): int
    {
        if (!is_string($output) || trim($output) === '') {
            return 0;
        }

        return (int) trim($output);
    }

    /**
     * Task states in /proc/<pid>/stat that prove the task has already exited.
     *
     * 'Z' is the exit that the historical probe could not see: the kernel
     * keeps the task entry until its parent reaps it, so signal-0 SUCCEEDS
     * on a corpse (phlix-server-platform-026). 'X'/'x' are the kernel's
     * transient dead marker.
     */
    private const DEAD_PROCESS_STATES = ['Z', 'X', 'x'];

    /**
     * Whether a detached PID is still alive — and still the SAME process.
     *
     * Three arms, in order of evidential strength:
     *
     *  1. /proc/<pid>/stat (Linux): a state in {@see DEAD_PROCESS_STATES}
     *     is reported DEAD even though signal-0 would answer "alive" — a
     *     zombie under a non-reaping supervisor is an exited job, and a
     *     tracker that believes it must never conclude death (the failure
     *     this closes: detached captures stuck "in flight" forever);
     *     a `$recordedStartTicks` that no longer matches the kernel's
     *     starttime (field 22) is PID REUSE — the number now belongs to an
     *     unrelated process, so the tracked job has died silently.
     *  2. signal-0 probe (`posix_kill($pid, 0)`) when ext-posix is loaded.
     *  3. `is_dir('/proc/<pid>')` otherwise.
     *
     * BLIND-SPOT LAW: when the stat entry cannot be read or parsed (non-Linux,
     * hidepid mounts, a race against reap) the probe FALLS THROUGH to arms
     * 2/3 and the recorded-start check cannot run — a missing reading is
     * never evidence of death (fail-open on the blind spot, fail-closed on a
     * positive zombie/reuse sighting).
     *
     * Callers that want reuse detection record the stamp at spawn:
     * `Detached::startTimeTicks($pid)` immediately after `pidFromLaunch()`,
     * persist it beside the pid, and pass it back here on every later probe.
     * {@see FfmpegRunner::isProcessRunning()} delegates here unchanged, so
     * the zombie arm upgrades it for free; threading the recorded stamp
     * through its job bookkeeping is separate wiring.
     *
     * starttime is in clock ticks since boot. The absolute unit never
     * matters here — the check is pure equality against the recorded value.
     *
     * @param int      $pid                 Process id to check.
     * @param int|null $recordedStartTicks  starttime captured at spawn via
     *                                      {@see startTimeTicks()}; null
     *                                      disables the reuse check.
     * @param string   $procBase            /proc root; a seam for stat-file
     *                                      doubles in tests.
     *
     * @since E-12 (ported verbatim from FfmpegRunner::isProcessRunning)
     * @since S-server-platform-17 (zombie + PID-reuse arms)
     */
    public static function isAlive(int $pid, ?int $recordedStartTicks = null, string $procBase = '/proc'): bool
    {
        if ($pid <= 0) {
            return false;
        }

        $stat = self::readStat($pid, $procBase);

        if ($stat !== null) {
            if (in_array($stat['state'], self::DEAD_PROCESS_STATES, true)) {
                return false;
            }

            if ($recordedStartTicks !== null && $stat['starttime'] !== $recordedStartTicks) {
                return false;
            }

            return true;
        }

        if (function_exists('posix_kill')) {
            return posix_kill($pid, 0);
        }

        return is_dir('/proc/' . $pid);
    }

    /**
     * The kernel's starttime (field 22 of /proc/<pid>/stat, clock ticks
     * since boot) for a pid — the value to record beside the pid at spawn
     * and hand back to {@see isAlive()} as `$recordedStartTicks`.
     *
     * @return int|null null whenever the stat entry is absent or untrusted;
     *                  callers must treat that as "no reuse protection on
     *                  this pid", never as evidence the process is dead.
     *
     * @since S-server-platform-17
     */
    public static function startTimeTicks(int $pid, string $procBase = '/proc'): ?int
    {
        if ($pid <= 0) {
            return null;
        }

        $stat = self::readStat($pid, $procBase);

        return $stat === null ? null : $stat['starttime'];
    }

    /**
     * Parse the fields of a /proc/<pid>/stat line this class depends on.
     *
     * Field 2 (comm) may contain spaces and parentheses, so the split point
     * is the LAST ')' on the line; state is field 3, pgrp field 5 and
     * starttime field 22, i.e. indexes 0, 2 and 19 of the remainder.
     *
     * @return array{state: string, pgrp: int, starttime: int}|null null for
     *         ANY untrusted content — callers must fall back, never infer
     *         death from a line they could not parse (blind-spot law).
     *
     * @since S-server-platform-17
     * @since S-server-stream-01 (pgrp field for the group-signal gate)
     */
    public static function parseProcStat(string $contents): ?array
    {
        $close = strrpos($contents, ')');
        if ($close === false || $close + 2 >= strlen($contents) || $contents[$close + 1] !== ' ') {
            return null;
        }

        $fields = explode(' ', substr($contents, $close + 2));
        if (count($fields) < 20) {
            return null;
        }

        $state = $fields[0];
        $pgrp = $fields[2];
        $starttime = $fields[19];
        if (
            strlen($state) !== 1
            || !ctype_alpha($state)
            || !ctype_digit($pgrp)
            || !ctype_digit($starttime)
        ) {
            return null;
        }

        return ['state' => $state, 'pgrp' => (int) $pgrp, 'starttime' => (int) $starttime];
    }

    /**
     * Whether the pid LEADS its own process group (pgrp == pid).
     *
     * The identity gate for group signalling (S-server-stream-01): spawns
     * through {@see buildLaunch()} run under `setsid`, so the pid echoed by
     * `echo $!` leads a group containing exactly the wrapper and every
     * process it left behind — signalling `-<pid>` is then bounded to the
     * tracked job. A pid that is NOT a group leader (a legacy row spawned
     * before setsid, or a reused number held by an unrelated group member)
     * must never be group-signalled: the blast would hit processes the
     * tracker does not own (the same identity law SegmentProcessRegistry
     * carries for segment cancels).
     *
     * Blind-spot law: an unreadable or unparseable stat entry answers
     * false — the caller falls back to the direct-pid signal, the
     * pre-stream-01 posture. A missing reading is never evidence the group
     * is safe to kill.
     *
     * @param int    $pid      Process id to probe.
     * @param string $procBase /proc root; a seam for stat-file doubles in tests.
     *
     * @since S-server-stream-01
     */
    public static function isGroupLeader(int $pid, string $procBase = '/proc'): bool
    {
        if ($pid <= 0) {
            return false;
        }

        $stat = self::readStat($pid, $procBase);

        return $stat !== null && $stat['pgrp'] === $pid;
    }

    /**
     * Read and parse the stat entry for a pid under a /proc root.
     *
     * @return array{state: string, pgrp: int, starttime: int}|null
     */
    private static function readStat(int $pid, string $procBase): ?array
    {
        $path = rtrim($procBase, '/') . '/' . $pid . '/stat';
        $contents = @file_get_contents($path);
        if ($contents === false) {
            return null;
        }

        return self::parseProcStat($contents);
    }
}
