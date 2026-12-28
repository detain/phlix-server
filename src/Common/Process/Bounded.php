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
 * The estate's canonical BOUNDED-spawn grammar (E-12).
 *
 * "Bounded" is the proc_open family: the parent keeps the child's streams,
 * waits for it inside the request/worker tick, and guarantees the wait ends —
 * either the child finishes on its own, or a deadline escalates
 * SIGTERM → grace → SIGKILL. List-argv launches run under setsid(1) whenever
 * the grammar is available, so the ladder signals the child's WHOLE process
 * group and no grandchild outlives the wait (platform-027). ComskipRunner,
 * FfmpegRunner's probe wrappers,
 * DvbtSignalEngine, BackupManager and ChromaPrintShelled each re-implemented
 * a slice of this family (E-12 register); this class is the single source of
 * the grammar going forward. Sites whose exact observable behavior cannot
 * migrate without a change are REGISTERED IN THE LANE REPORT, not silently
 * bent — {@see capture()} exists precisely so a site can adopt the shared
 * shape while reproducing its historical blocking-read order verbatim.
 *
 * Secrets travel through $env ONLY — the MYSQL_PWD law (BackupManager):
 * never in argv, never in the result, never logged here.
 * {@see BoundedResult} carries no command/env fields for exactly that reason.
 */
final class Bounded
{
    /**
     * Descriptor mode meaning "give the child a stream the parent captures".
     */
    public const PIPE = 'pipe';

    /**
     * Default per-stream capture cap for run() (bytes of prefix kept).
     */
    public const DEFAULT_CAP_BYTES = 1_048_576;

    /**
     * Pump read chunk size for run().
     */
    private const PUMP_CHUNK_BYTES = 8192;

    /**
     * stream_select slice per pump iteration (100 ms): bounds deadline
     * granularity while keeping syscall pressure negligible.
     */
    private const PUMP_SLICE_MICRO = 100_000;

    /**
     * Post-SIGKILL reap poll bound (SIGKILL is uncatchable; this only
     * tolerates kernel scheduling latency).
     */
    private const KILL_REAP_BOUND_SEC = 5;

    /** Poll slice while waiting for a capped-run child to exit on its own. */
    private const AWAIT_SLICE_MICRO = 20_000;

    /**
     * Fallback setsid(1) locations after a PATH scan; when none is executable
     * the group grammar degrades to the historical direct-signal shape.
     */
    private const SETSID_CANDIDATES = ['/usr/bin/setsid', '/bin/setsid'];

    /**
     * Memoized setsid(1) probe. Null = group grammar unavailable here;
     * $setsidProbed distinguishes "not probed yet" from "probed, absent".
     */
    private static ?string $setsidBinary = null;

    private static bool $setsidProbed = false;

    /**
     * Run to completion while blocking on captured streams (site-shape mode).
     *
     * ChromaPrintShelled and BackupManager historically did proc_open +
     * blocking stream_get_contents + proc_close. This mode reproduces that
     * shape EXACTLY — including the stdout-before-stderr read order and the
     * vacuous stream_set_timeout() relic (SV-4.3 doctrine: the timeout does
     * not interrupt stream_get_contents; it is carried so migrated sites stay
     * behavior-identical). Passing $timeoutSecs > 0 opts into the canonical
     * grammar instead: both captured streams are drained CONCURRENTLY — a
     * stderr flood can no longer deadlock the unread stdout pipe — and at the
     * deadline the child tree goes through the SAME kill ladder run() uses
     * (platform-007: a wedged mysqldump on an admin HTTP route must never
     * park a Workerman worker; timedOut then reports honestly).
     *
     * Today's migrated sites have NOT opted in yet: BackupManager's dumps
     * still call with the default $timeoutSecs = 0 and keep the historical
     * shape verbatim, so platform-007 stays an OPEN production item until a
     * later step wires their deadlines (that wiring must pass timeoutSecs
     * AND relies on the bare-name wrap resolution in groupWrapped below).
     *
     * @param string|list<string> $command              argv array or shell line.
     * @param array<string,string>|null $env            FULL child environment when
     *                                                  non-null (null = inherit).
     *                                                  MYSQL_PWD-class secrets go
     *                                                  here, nowhere else.
     * @param string $stdin  'pipe' — handed to the child ALREADY CLOSED (the
     *                       parent never writes, so a stdin-reading child sees
     *                       EOF instead of deadlocking the reads) — or a file
     *                       path ('/dev/null' discards input).
     * @param string $stdout 'pipe' to capture, or a file path to redirect.
     * @param string $stderr 'pipe' to capture, or a file path to redirect.
     * @param int    $readTimeoutStdout Historical stream_set_timeout() seconds
     *                                  on the stdout pipe; 0 = none. Bounded
     *                                  mode ignores the relic — the pump and
     *                                  deadline arbitrate reads there.
     * @param int    $timeoutSecs       0 (default) = the historical blocking
     *                                  shape verbatim. > 0 = bounded mode:
     *                                  concurrent drain, wall-clock deadline,
     *                                  kill ladder on expiry.
     * @param int    $killGraceSecs     SIGTERM grace before SIGKILL (bounded
     *                                  mode only).
     *
     * @return BoundedResult|null null when proc_open failed — the CALLER throws
     *                            its own site-specific message; each site's
     *                            exception type and text are observable behavior.
     *
     * @since E-12
     */
    public static function capture(
        string|array $command,
        ?array $env = null,
        string $stdin = self::PIPE,
        string $stdout = self::PIPE,
        string $stderr = self::PIPE,
        int $readTimeoutStdout = 0,
        int $timeoutSecs = 0,
        int $killGraceSecs = 5
    ): ?BoundedResult {
        $descriptors = [
            0 => self::descriptor($stdin, 'r'),
            1 => self::descriptor($stdout, 'w'),
            2 => self::descriptor($stderr, 'w'),
        ];

        $pipes = [];
        $launch = $timeoutSecs > 0 ? self::groupWrapped($command, $env) : $command;
        $process = proc_open($launch, $descriptors, $pipes, null, $env);
        if (!is_resource($process)) {
            return null;
        }

        // A PIPE stdin is handed to the child already closed: capture() never
        // writes, and leaving the parent write-end open while blocking-read
        // below would deadlock any child that reads stdin (the latent hazard
        // in the historical site shape — the sites got away with it only
        // because fpcalc/mysql never read input). No migrated site observes
        // a difference: fpcalc never reads stdin, BackupManager passes a file.
        if (isset($pipes[0]) && is_resource($pipes[0])) {
            fclose($pipes[0]);
            unset($pipes[0]);
        }

        if ($timeoutSecs > 0) {
            return self::captureBounded($process, $pipes, $timeoutSecs, $killGraceSecs);
        }

        $stdoutText = '';
        if ($stdout === self::PIPE && isset($pipes[1]) && is_resource($pipes[1])) {
            if ($readTimeoutStdout > 0) {
                stream_set_timeout($pipes[1], $readTimeoutStdout);
            }
            $text = stream_get_contents($pipes[1]);
            $stdoutText = is_string($text) ? $text : '';
        }

        $stderrText = '';
        if ($stderr === self::PIPE && isset($pipes[2]) && is_resource($pipes[2])) {
            $text = stream_get_contents($pipes[2]);
            $stderrText = is_string($text) ? $text : '';
        }

        self::closePipes($pipes);

        // The historical shape advertises NO deadline, so none can expire:
        // false here is honest, not hardcoded (platform-007).
        return new BoundedResult(proc_close($process), $stdoutText, $stderrText, false);
    }

    /**
     * Bounded capture(): deadline + concurrent drain + the shared kill ladder.
     *
     * File-redirected streams carry no parent handle, so the pump drains
     * exactly the PIPE modes that exist; a child that closes both streams and
     * keeps running still faces the deadline through {@see awaitChildExit()}
     * — the same r1b law run() applies. Null caps keep the WHOLE output, the
     * contract every capture() site has always had.
     *
     * @param resource          $process A live proc_open handle.
     * @param array<mixed>      $pipes   proc_open pipe set (stdin read end pre-closed).
     */
    private static function captureBounded(
        $process,
        array &$pipes,
        int $timeoutSecs,
        int $killGraceSecs
    ): BoundedResult {
        $deadlineNs = hrtime(true) + $timeoutSecs * 1_000_000_000;
        [$stdoutText, $stderrText, $timedOut] = self::pumpPipes($pipes, $deadlineNs, null, null);

        if (!$timedOut && !self::awaitChildExit($process, $deadlineNs)) {
            $timedOut = true;
        }

        if ($timedOut) {
            $exitCode = self::killLadder($process, $killGraceSecs);
            $stdoutText = self::drainTail($pipes[1] ?? null, $stdoutText, null);
            $stderrText = self::drainTail($pipes[2] ?? null, $stderrText, null);
        } else {
            $exitCode = proc_close($process);
        }
        self::closePipes($pipes);

        return new BoundedResult($exitCode, $stdoutText, $stderrText, $timedOut);
    }

    /**
     * Run to completion under a wall-clock deadline with a kill ladder.
     *
     * The canonical bounded-execution grammar: at the deadline the child gets
     * SIGTERM; after $killGraceSecs it gets SIGKILL. Both captured streams are
     * pumped concurrently (non-blocking, select slices), so a child that
     * floods stderr while stdout sits unread cannot deadlock the parent — the
     * hazard {@see capture()}'s historical shape inherited from its migrated
     * sites BY DESIGN for behavior identity (capture() itself joins the
     * bounded grammar on request, $timeoutSecs > 0). On cap overflow the exact
     * byte prefix is kept and the parent's read end is closed. List-argv
     * launches run under setsid(1) when available, so the ladder signals the
     * child's whole process group (platform-027).
     *
     * $timeoutSecs = 0 means NO deadline: run() then inherits proc_close()'s
     * unboundedness, exactly like the historical sites it generalises.
     *
     * @param string|list<string> $command argv array or shell line.
     * @param array<string,string>|null $env    FULL child environment (null =
     *                                          inherit); never in the result.
     * @param int $timeoutSecs                  Deadline seconds; 0 = none.
     * @param int $killGraceSecs                SIGTERM grace before SIGKILL.
     *
     * @return BoundedResult|null null when proc_open failed (caller owns the
     *                            failure message and its exception type).
     *
     * @since E-12
     */
    public static function run(
        string|array $command,
        ?array $env = null,
        int $timeoutSecs = 0,
        int $killGraceSecs = 5,
        int $maxStdoutBytes = self::DEFAULT_CAP_BYTES,
        int $maxStderrBytes = self::DEFAULT_CAP_BYTES
    ): ?BoundedResult {
        $descriptors = [
            0 => ['file', '/dev/null', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $pipes = [];
        $process = proc_open(self::groupWrapped($command, $env), $descriptors, $pipes, null, $env);
        if (!is_resource($process)) {
            return null;
        }
        if (!isset($pipes[1], $pipes[2]) || !is_resource($pipes[1]) || !is_resource($pipes[2])) {
            self::closePipes($pipes);
            proc_close($process);
            throw new \RuntimeException('Bounded::run(): proc_open succeeded without output pipes.');
        }

        $deadlineNs = $timeoutSecs > 0 ? hrtime(true) + $timeoutSecs * 1_000_000_000 : 0;
        [$stdout, $stderr, $timedOut] = self::pumpPipes($pipes, $deadlineNs, $maxStdoutBytes, $maxStderrBytes);

        if (!$timedOut && $deadlineNs > 0 && !self::awaitChildExit($process, $deadlineNs)) {
            // r1b MAJOR: both pumps may have closed via cap-overflow (or early
            // EOF) while the child lives on. The deadline promise survives by
            // bounded-polling the exit status here; expiry arms the SAME kill
            // ladder the mid-pump timeout path uses.
            $timedOut = true;
        }

        if ($timedOut) {
            $exitCode = self::killLadder($process, $killGraceSecs);
            $stdout = self::drainTail($pipes[1] ?? null, $stdout, $maxStdoutBytes);
            $stderr = self::drainTail($pipes[2] ?? null, $stderr, $maxStderrBytes);
        } else {
            $exitCode = proc_close($process);
        }
        self::closePipes($pipes);

        return new BoundedResult($exitCode, $stdout, $stderr, $timedOut);
    }

    /**
     * Terminate a live child and reap it (SIGTERM by default, no escalation).
     *
     * The shape DvbtSignalEngine's stop leg has always used: terminate the
     * process whose output was streamed, close it, move on. When the child
     * provably LEADS its own process group (a setsid-wrapped launch) the
     * signal goes to the whole group — the tree's own death is what a stop
     * leg means (platform-027); otherwise this is exactly proc_terminate.
     *
     * @param resource $process A live proc_open handle (pre-8.5 Proc) — terminate
     *                          and reap it.
     *
     * @since E-12
     */
    public static function terminate($process, int $signal = SIGTERM): void
    {
        $status = proc_get_status($process);
        if (!self::signalGroup($status, $signal)) {
            proc_terminate($process, $signal);
        }

        proc_close($process);
    }

    /**
     * Poll the child's exit status until its deadline budget runs out.
     *
     * True the moment the process is observed not running — the caller's
     * plain proc_close then reaps it with the ordinary exit status, so the
     * happy path stays byte-identical. False ONLY when the deadline expired
     * with the child still alive, which sends the caller through killLadder().
     *
     * @param resource  $process    A live proc_open handle.
     * @param int|float $deadlineNs Monotonic hrtime nanosecond budget end (the
     *                              run() deadline arithmetic promotes to float
     *                              only for absurd timeouts; comparisons hold).
     */
    private static function awaitChildExit($process, int|float $deadlineNs): bool
    {
        do {
            $status = proc_get_status($process);
            if (!$status['running']) {
                return true;
            }
            usleep(self::AWAIT_SLICE_MICRO);
        } while (hrtime(true) < $deadlineNs);

        $status = proc_get_status($process);

        return !$status['running'];
    }

    /**
     * Interleaved non-blocking drain of both child pipes until EOF, cap, or
     * deadline (0 = none). ONE pump shared by run() and bounded capture():
     * a stderr flood can no longer starve an unread stdout pipe. On cap
     * overflow the exact byte prefix is kept and the parent's read end is
     * closed; null caps drain everything.
     *
     * @param array<mixed>        $pipes          proc_open pipe set (1/2 read ends)
     * @param int|float         $deadlineNs     absolute hrtime deadline; 0 = none
     * @param int|null          $maxStdoutBytes stdout byte cap, null = unbounded
     * @param int|null          $maxStderrBytes stderr byte cap, null = unbounded
     *
     * @return array{0: string, 1: string, 2: bool} captured stdout, stderr, timedOut
     */
    private static function pumpPipes(
        array &$pipes,
        int|float $deadlineNs,
        ?int $maxStdoutBytes,
        ?int $maxStderrBytes
    ): array {
        $stdout = '';
        $stderr = '';
        $rawOut = $pipes[1] ?? null;
        $rawErr = $pipes[2] ?? null;
        $out = is_resource($rawOut) ? $rawOut : null;
        $err = is_resource($rawErr) ? $rawErr : null;
        $timedOut = false;

        if ($out !== null) {
            stream_set_blocking($out, false);
        }

        if ($err !== null) {
            stream_set_blocking($err, false);
        }

        while ($out !== null || $err !== null) {
            if ($deadlineNs > 0 && hrtime(true) >= $deadlineNs) {
                $timedOut = true;
                break;
            }

            $read = [];
            if ($out !== null) {
                $read[] = $out;
            }

            if ($err !== null) {
                $read[] = $err;
            }

            $write = null;
            $except = null;
            // A signal landing inside select() makes stream_select() return
            // false AND raises an EINTR diagnostic. The false branch below is
            // the designed retry for exactly that condition, so the pairing is
            // handled noise — but under PHPUnit's failOnWarning gate a raised
            // warning reddens the suite even when the pump behaved as written
            // (observed 2026-12-27, PHP 8.5 wave: swoole's 8.5 build delivers
            // its scheduler signal during the blocking-arm window of
            // ChapterMarkerServiceCoroutineForkTest; Bounded retried correctly,
            // the suite failed on the notice). A call-scoped handler swallows
            // ONLY the EINTR message, ONLY for this call, and forwards every
            // other diagnostic to the handler that was in force, so a genuine
            // stream_select failure still surfaces.
            $outerHandler = set_error_handler(
                static function (
                    int $no,
                    string $str,
                    string $file = '',
                    int $line = 0,
                    array $context = []
                ) use (&$outerHandler): bool {
                    if ($no === E_WARNING && str_contains($str, 'Interrupted system call')) {
                        return true;
                    }

                    if (!is_callable($outerHandler)) {
                        return false;
                    }

                    return (bool) $outerHandler($no, $str, $file, $line, $context);
                }
            );
            try {
                $ready = stream_select($read, $write, $except, 0, self::PUMP_SLICE_MICRO);
            } finally {
                restore_error_handler();
            }
            if ($ready === false) {
                // Interrupted by a signal: an empty slice, retry the deadline.
                continue;
            }

            foreach ($read as $stream) {
                $isStdout = $out !== null && $stream === $out;
                $chunk = fread($stream, self::PUMP_CHUNK_BYTES);
                if ($chunk === false || $chunk === '') {
                    if ($chunk === false || feof($stream)) {
                        if ($isStdout) {
                            $out = null;
                        } else {
                            $err = null;
                        }
                    }

                    continue;
                }

                if ($isStdout) {
                    $stdout .= $chunk;
                    if ($maxStdoutBytes !== null && strlen($stdout) >= $maxStdoutBytes) {
                        $stdout = substr($stdout, 0, $maxStdoutBytes);
                        $out = null;
                        fclose($stream);
                        unset($pipes[1]);
                    }
                } else {
                    $stderr .= $chunk;
                    if ($maxStderrBytes !== null && strlen($stderr) >= $maxStderrBytes) {
                        $stderr = substr($stderr, 0, $maxStderrBytes);
                        $err = null;
                        fclose($stream);
                        unset($pipes[2]);
                    }
                }
            }
        }

        return [$stdout, $stderr, $timedOut];
    }

    /**
     * Memoized setsid(1) probe: PATH scan first, then the conventional
     * locations. Null when the group grammar is unavailable (Windows, a
     * missing posix extension, or no executable anywhere).
     */
    private static function setsidBinary(): ?string
    {
        if (self::$setsidProbed) {
            return self::$setsidBinary;
        }

        self::$setsidProbed = true;

        $groupGrammarPossible = PHP_OS_FAMILY !== 'Windows'
            && function_exists('posix_kill')
            && function_exists('posix_getpgid');
        if (!$groupGrammarPossible) {
            return null;
        }

        self::$setsidBinary = self::resolveInPath('setsid', null);
        if (self::$setsidBinary !== null) {
            return self::$setsidBinary;
        }

        foreach (self::SETSID_CANDIDATES as $candidate) {
            if (is_executable($candidate)) {
                self::$setsidBinary = $candidate;
                return self::$setsidBinary;
            }
        }

        return null;
    }

    /**
     * execvp-style probe: where will THIS program resolve for the child?
     * Bare names search the PATH the child itself would consult — the
     * caller-supplied environment when one is passed (proc_open replaces the
     * environment wholesale), else our own. PATH is deliberately the ONLY
     * search path: the kernel would fall back to a default, but we never
     * wrap on a guess. Answers the resolution as an executable path or null
     * for "cannot run", the same question groupWrapped must ask before
     * committing a launch to the group grammar.
     *
     * @param array<string,string>|null $env FULL child environment (null = inherit)
     */
    private static function resolveInPath(string $program, ?array $env): ?string
    {
        if ($env !== null) {
            $path = $env['PATH'] ?? '';
        } else {
            $inherited = getenv('PATH');
            $path = is_string($inherited) ? $inherited : '';
        }

        if ($path === '') {
            return null;
        }

        foreach (explode(PATH_SEPARATOR, $path) as $dir) {
            $candidate = rtrim($dir, '/') . '/' . $program;
            if (is_executable($candidate)) {
                return $candidate;
            }
        }

        return null;
    }

    /**
     * Launch grammar for list-argv commands: prepend setsid(1), which execs
     * the real program IN PLACE (no fork) as a fresh process-group leader —
     * the proc pid IS the new pgid, and every grandchild the command spawns
     * shares it, so the ladder's group signals reach the whole tree.
     *
     * resolvability is judged execvp-faithfully: an argv[0] containing a
     * slash must be an executable path, and a bare name must resolve on the
     * PATH the CHILD will consult (the passed $env's PATH, else our own) —
     * the same search proc_open performs when spawning. An unresolvable
     * argv[0] is NOT wrapped so a failed spawn stays observable as null (the
     * caller contract) instead of setsid's 127.
     *
     * Shell strings are NOT wrapped: that is a deliberate scope call, not a
     * mechanical limit. Routing a string through the group grammar would
     * mean restructuring it into a setsid-suffixed -c payload — different
     * argv, potentially different quoting semantics — for today's string
     * callers (single-exec trees: ffmpeg, fpcalc), where no grandchild
     * hazard has been observed. Widening the grammar to strings is an
     * S03/owner design row; they keep the historical direct-signal shape.
     *
     * @param string|list<string>         $command
     * @param array<string,string>|null   $env FULL child environment (null = inherit)
     *
     * @return string|list<string>
     */
    private static function groupWrapped(string|array $command, ?array $env = null): string|array
    {
        if (!is_array($command)) {
            return $command;
        }

        $program = $command[0] ?? null;
        if (!is_string($program)) {
            return $command;
        }

        if (str_contains($program, '/')) {
            $resolvable = is_executable($program);
        } else {
            $resolvable = self::resolveInPath($program, $env) !== null;
        }

        if (!$resolvable) {
            // An unresolvable argv[0] stays UNWRAPPED: proc_open's own spawn
            // failure must remain observable as null for the caller, not be
            // masked behind setsid's 127 report.
            return $command;
        }

        $setsid = self::setsidBinary();
        if ($setsid === null) {
            return $command;
        }

        return [$setsid, ...$command];
    }

    /**
     * Signal the child's whole process group — but ONLY when the child
     * provably leads it: posix_getpgid(pid) === pid is the signature of a
     * setsid(1)-wrapped launch. Any other child inherited OUR group, so the
     * check fails and the caller falls back to the historical direct signal;
     * we never broadcast into the worker's own group.
     *
     * @param array<string, mixed> $status proc_get_status() snapshot
     */
    private static function signalGroup(array $status, int $signal): bool
    {
        $pid = $status['pid'] ?? -1;
        if (!is_int($pid) || $pid <= 0) {
            return false;
        }

        if (!function_exists('posix_kill') || !function_exists('posix_getpgid')) {
            return false;
        }

        $pgid = @posix_getpgid($pid);
        if ($pgid !== $pid) {
            // Not our group to signal (child inherited ours, or already
            // exited): the direct proc_terminate fallback still applies.
            return false;
        }

        return @posix_kill(-$pid, $signal);
    }

    /**
     * SIGTERM, poll the grace window, SIGKILL uncatchable holdouts; reaps the
     * child and returns its exit status. Group-wrapped children are signalled
     * as a whole process group, so grandchildren die with them (platform-027).
     *
     * @param resource $process A live proc_open handle.
     */
    private static function killLadder($process, int $killGraceSecs): int
    {
        $status = proc_get_status($process);
        if (!self::signalGroup($status, SIGTERM)) {
            proc_terminate($process, SIGTERM);
        }

        $graceNs = hrtime(true) + max($killGraceSecs, 0) * 1_000_000_000;
        $status = proc_get_status($process);
        while ($status['running'] && hrtime(true) < $graceNs) {
            usleep(50_000);
            $status = proc_get_status($process);
        }

        if ($status['running']) {
            if (!self::signalGroup($status, SIGKILL)) {
                proc_terminate($process, SIGKILL);
            }

            $reapNs = hrtime(true) + self::KILL_REAP_BOUND_SEC * 1_000_000_000;
            do {
                usleep(20_000);
                $status = proc_get_status($process);
            } while ($status['running'] && hrtime(true) < $reapNs);
        }

        $exitCode = $status['exitcode'];
        proc_close($process);

        return $exitCode;
    }

    /**
     * Best-effort tail read after a kill (the pipe is already non-blocking;
     * whatever the dead child buffered is still readable). A null cap keeps
     * everything (uncapped bounded capture); an int cap keeps the exact prefix.
     */
    private static function drainTail(mixed $pipe, string $existing, ?int $cap): string
    {
        if ($cap !== null && ($cap <= 0 || strlen($existing) >= $cap)) {
            return $existing;
        }
        if (!is_resource($pipe)) {
            return $existing;
        }
        $tail = stream_get_contents($pipe);
        if (!is_string($tail) || $tail === '') {
            return $existing;
        }

        return substr($existing . $tail, 0, $cap);
    }

    /**
     * Child-stream descriptor for a mode: PIPE means a parent-captured pipe,
     * anything else is a literal file path ('/dev/null' discards).
     *
     * @return list<string> A proc_open descriptor: ['pipe', dir] or ['file', path, dir].
     */
    private static function descriptor(string $mode, string $direction): array
    {
        if ($mode === self::PIPE) {
            return ['pipe', $direction];
        }

        return ['file', $mode, $direction];
    }

    /**
     * Close every still-open captured pipe and forget it (proc_close refuses
     * to reap while read handles remain, so this MUST run before it).
     *
     * @param array<array-key, mixed> $pipes
     */
    private static function closePipes(array &$pipes): void
    {
        foreach ($pipes as $key => $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
            unset($pipes[$key]);
        }
    }
}
