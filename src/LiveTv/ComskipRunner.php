<?php

/**
 * Phlix media server component: LiveTv.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\LiveTv;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Comskip binary detection and execution.
 *
 * Comskip is a third-party C application for detecting commercial breaks
 * in video recordings. This class detects whether comskip is available
 * on the system and executes it against recorded files.
 *
 * @since 0.12.0
 */
class ComskipRunner
{
    /** @var string Path to the comskip binary */
    private string $comskipPath;

    /** @var LoggerInterface Logger instance */
    private LoggerInterface $logger;

    /** @var int Default timeout for comskip execution in seconds */
    private const TIMEOUT_SECONDS = 300;

    /**
     * @var int Grace, in seconds, for the EDL file to appear after a clean exit.
     *          The wait is bounded on the monotonic clock (see run()); counting
     *          ticks instead made this promise a tenth of itself.
     */
    private const EDL_WAIT_SECONDS = 5;

    /** @var float Interval, in seconds, between EDL-grace polls */
    private const EDL_WAIT_TICK_SECONDS = 0.1;

    /**
     * @var int Chunk reads allowed *per pipe* before the rest of that pipe's
     *          output is dropped. At 8 KB a read, that caps a pipe at ~1.6 MB —
     *          but only as an upper bound, since a short read costs a whole chunk
     *          of the budget. Charged per pipe rather than pooled, so a flood on
     *          stdout cannot spend the budget stderr needs: stderr is the text
     *          quoted back in the failure a non-zero exit throws.
     */
    protected const MAX_CHUNKS_PER_PIPE = 200;

    /** @var int Effective timeout for comskip execution in seconds (per-instance) */
    private int $timeoutSeconds;

    /**
     * Create a new ComskipRunner.
     *
     * @param string $comskipPath Path to the comskip binary (e.g., '/usr/bin/comskip')
     * @param LoggerInterface|null $logger Optional PSR logger, defaults to NullLogger
     * @param int|null $timeoutSeconds Optional execution timeout override in seconds
     *                                (default {@see self::TIMEOUT_SECONDS} when null
     *                                or non-positive). Kept configurable so the wedged
     *                                -process timeout path (SV-4.3) is testable without
     *                                a real 300s wait.
     *
     * @since 0.12.0
     */
    public function __construct(
        string $comskipPath,
        ?LoggerInterface $logger = null,
        ?int $timeoutSeconds = null
    ) {
        $this->comskipPath = $comskipPath;
        $this->logger = $logger ?? new NullLogger();
        $this->timeoutSeconds = ($timeoutSeconds !== null && $timeoutSeconds > 0)
            ? $timeoutSeconds
            : self::TIMEOUT_SECONDS;
    }

    /**
     * Check if the comskip binary is available on the system.
     *
     * @return bool True if comskip exists and is executable, false otherwise
     *
     * @since 0.12.0
     */
    public function isAvailable(): bool
    {
        if (!file_exists($this->comskipPath)) {
            $this->logger->debug('Comskip binary not found', ['path' => $this->comskipPath]);
            return false;
        }

        if (!is_executable($this->comskipPath)) {
            $this->logger->debug('Comskip binary not executable', ['path' => $this->comskipPath]);
            return false;
        }

        $this->logger->debug('Comskip binary available', ['path' => $this->comskipPath]);
        return true;
    }

    /**
     * Run comskip on a recording file.
     *
     * Executes comskip with the --quiet flag and waits for completion.
     * Returns the path to the generated .edl file (same basename as the input
     * with .edl extension).
     *
     * @param string $recordingPath Absolute path to the recorded video file
     *
     * @return string Absolute path to the generated .edl file
     *
     * @throws \RuntimeException If comskip is not available or execution fails
     *
     * @since 0.12.0
     */
    public function run(string $recordingPath): string
    {
        if (!$this->isAvailable()) {
            throw new \RuntimeException(
                "Comskip is not available at path: {$this->comskipPath}"
            );
        }

        if (!file_exists($recordingPath)) {
            throw new \RuntimeException("Recording file not found: {$recordingPath}");
        }

        $edlPath = $this->resolveEdlPath($recordingPath);

        $this->logger->info('Running comskip on recording', [
            'recording' => $recordingPath,
            'edl_output' => $edlPath,
        ]);

        // Freshness (S-stream-033): drop any .edl left by a previous run BEFORE
        // the process starts. The post-run success check is a bare file_exists(),
        // so a stale — or partial — artifact from an earlier run was mistaken for
        // this run's output and returned as success. Unlinking here means any .edl
        // present after this point was written by this run. The is_file() guard
        // keeps the common no-artifact case a true no-op: unlink of an absent file
        // still routes its (here suppressed) ENOENT warning through the error
        // handler, which PHPUnit's event system cannot attribute to a test from
        // inside a Swoole coroutine — and this class is exercised under one
        // (ComskipRunnerCoroutineForkTest). The result is checked for the other
        // half of that story: an unlink that FAILS (read-only mount, immutable
        // bit, EACCES on the containing directory) is exactly what is_file()
        // cannot see, and with the artifact still on disk the post-run
        // file_exists() reads it as this run's output again — the stale-success
        // this block exists to kill, restored quietly behind the @. Refusing to
        // spawn over it costs nothing here: nothing has been thrown yet, so the
        // throw replaces no other error. The file_exists() re-check after the
        // failed unlink keeps an external delete inside that window a success —
        // the promise is "no .edl this run did not write", and a file that is
        // gone after all keeps it.
        if (is_file($edlPath)) {
            if (@unlink($edlPath) === false && file_exists($edlPath)) {
                throw new \RuntimeException(
                    "Could not remove stale Comskip EDL file before spawning comskip: {$edlPath}"
                );
            }
        }

        $runSucceeded = false;
        try {
            $edlPath = $this->executeAndAwaitEdl($recordingPath, $edlPath);
            $runSucceeded = true;

            return $edlPath;
        } finally {
            // Same is_file() guard as the freshness unlink above: the absent case
            // must not raise (even a suppressed) warning from inside a coroutine.
            if (!$runSucceeded && is_file($edlPath)) {
                // A failed run — timeout, non-zero exit or a throw from anywhere
                // below — leaves no .edl behind: a comskip SIGKILLed or crashed
                // mid-write can leave a partial file, and the next run must not
                // read it as a complete result. A FAILED unlink here is reported,
                // not thrown: this arm is already unwinding an exception (the
                // timeout or non-zero exit), and throwing from a finally would
                // REPLACE it — the operator loses the real cause to a cleanup
                // diagnostic. The next run's pre-spawn freshness check is the
                // place that can refuse to proceed, and it now does.
                if (@unlink($edlPath) === false && file_exists($edlPath)) {
                    $this->logger->warning('Could not remove partial Comskip EDL file after a failed run', [
                        'edl' => $edlPath,
                    ]);
                }
            }
        }
    }

    /**
     * Spawn comskip, pump its output and await the EDL file it must produce.
     *
     * The whole process lifecycle of {@see self::run()}, extracted so run() can
     * wrap it in a try/finally: every exit from here that is not the clean
     * return — a timeout throw, a non-zero exit, any failure at all — unwinds
     * through run()'s finally, which removes any partial .edl this attempt
     * left on disk. Reads no state beyond its arguments; returns the same
     * $edlPath it was handed, once the file exists.
     *
     * @param string $recordingPath Absolute path to the recorded video file
     * @param string $edlPath Expected EDL path (already unlinked by run())
     *
     * @return string Absolute path to the freshly generated .edl file
     *
     * @throws \RuntimeException If the process fails, times out or produces no EDL
     *
     * @since S-stream-033
     */
    private function executeAndAwaitEdl(string $recordingPath, string $edlPath): string
    {
        // The binary path is quoted as a single shell argument. escapeshellcmd()
        // escapes metacharacters but leaves spaces intact, so a path containing
        // whitespace was handed to the shell as several words — the first
        // fragment ran as the command and the rest became arguments (or, on an
        // unbalanced quote, anything after it did). escapeshellarg is the tool
        // for a whole argv element; the two directory/path arguments above
        // already used it.
        $command = sprintf(
            '%s --quiet --output-dir %s %s 2>&1',
            escapeshellarg($this->comskipPath),
            escapeshellarg(dirname($edlPath)),
            escapeshellarg($recordingPath)
        );

        $output = [];
        // Exit status of the comskip process. Stays null until it has actually
        // been observed — see the resolution step after the poll loop. Seeding
        // this with 0 made an unobserved status read as a successful run.
        $returnCode = null;

        $descriptorSpec = [
            1 => ['pipe', 'w'], // stdout
            2 => ['pipe', 'w'], // stderr
        ];

        $process = proc_open($command, $descriptorSpec, $pipes);

        if (!is_resource($process)) {
            throw new \RuntimeException('Failed to start comskip process');
        }

        // SV-4.3: Set pipes to non-blocking mode for bounded reads in poll loop.
        // stream_set_timeout alone does NOT enforce timeout on stream_get_contents
        // (it only affects select-based operations). We must use non-blocking I/O.
        $startTime = hrtime(true);
        $timeoutNanos = $this->timeoutSeconds * 1_000_000_000;

        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                stream_set_blocking($pipe, false);
            }
        }

        // Read output buffers — bounded reads in poll loop.
        // Using non-blocking reads with bounded chunk size so timeout is reachable.
        $stdout = '';
        $stderr = '';
        // Chunk reads charged to each pipe, keyed by descriptor index. One shared
        // counter made the cap a combined budget instead of the per-pipe one its
        // name promised, so a chatty stdout could close stderr with nothing read.
        $readChunks = [];
        $chunkSize = 8192;

        $pipesByIdx = [];
        if (is_resource($pipes[1])) {
            $pipesByIdx[1] = $pipes[1];
        }
        if (is_resource($pipes[2])) {
            $pipesByIdx[2] = $pipes[2];
        }

        // Poll loop: interleave bounded reads from stdout and stderr.
        // Uses stream_select() to efficiently wait for data with timeout.
        while (!empty($pipesByIdx)) {
            // Check timeout using monotonic clock
            $elapsedNanos = hrtime(true) - $startTime;
            if ($elapsedNanos >= $timeoutNanos) {
                foreach ($pipesByIdx as $p) {
                    if (is_resource($p)) {
                        fclose($p);
                    }
                }
                proc_terminate($process, SIGKILL);
                // Reap it. Without this the SIGKILLed child stays a zombie for the
                // life of the process, and this class runs in long-lived Workerman
                // workers — one leaked per comskip timeout. Safe to block on: the
                // pipes are closed just above and the child has been SIGKILLed, so
                // waitpid() returns at once, and it waits only on the direct child,
                // never on a grandchild the kill orphaned.
                proc_close($process);
                throw new \RuntimeException(
                    "Comskip timed out after " . $this->timeoutSeconds . " seconds"
                );
            }

            $readable = $pipesByIdx;
            $write = null;
            $except = null;
            $sec = 0;
            $usec = 100_000; // 100ms per select call
            if (@stream_select($readable, $write, $except, $sec, $usec) === false) {
                // Interrupted or error — treat as still running, retry
                $this->nonBlockingSleep(0.05);
                continue;
            }

            foreach ($readable as $idx => $pipe) {
                $readChunks[$idx] = ($readChunks[$idx] ?? 0) + 1;
                if ($readChunks[$idx] > static::MAX_CHUNKS_PER_PIPE) {
                    // Safety limit: something is flooding us. Say so — everything
                    // this pipe still had to give is dropped here, and for stderr
                    // that is the text quoted back in the failure this run throws.
                    $this->logger->warning('Comskip output truncated at the read cap', [
                        'pipe' => $idx === 1 ? 'stdout' : 'stderr',
                        'max_chunks_per_pipe' => static::MAX_CHUNKS_PER_PIPE,
                        'chunk_bytes' => $chunkSize,
                    ]);
                    if (is_resource($pipe)) {
                        fclose($pipe);
                    }
                    unset($pipesByIdx[$idx]);
                    continue;
                }

                $chunk = fread($pipe, $chunkSize);
                if ($chunk === false || $chunk === '') {
                    // EOF or error — close pipe
                    if (is_resource($pipe)) {
                        fclose($pipe);
                    }
                    unset($pipesByIdx[$idx]);
                    continue;
                }

                // Accumulate into correct buffer
                if ($idx === 1) {
                    $stdout .= $chunk;
                } elseif ($idx === 2) {
                    $stderr .= $chunk;
                }
            }

            // Check if process exited
            $status = $this->processStatus($process);
            if (!$status['running']) {
                // Process finished — drain any remaining buffered data
                $this->drainRemainingPipes($pipesByIdx, $stdout, $stderr);
                $returnCode = $status['exitcode'];
                break;
            }
        }

        // Close any remaining pipes
        foreach ($pipesByIdx as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }

        // The poll loop has a second way out: every pipe drained, so the `while`
        // condition went false without the status check ever seeing the process
        // exit. That ordering is routine, not exotic — the kernel closes a dying
        // child's descriptors before it makes the child reapable, so EOF can
        // reach us a scheduler slice ahead of proc_get_status() reporting it, and
        // the chunk-cap above force-closes pipes on its own. Falling through with
        // an assumed 0 reported a *failed* comskip as a success, which then
        // surfaced as a misleading "EDL file not found". Resolve the real status
        // instead. (proc_close() also returns it, but it blocks with no deadline,
        // which would give up the bounded-timeout guarantee below.)
        if ($returnCode === null) {
            $returnCode = $this->awaitExitCode($process, $startTime, $timeoutNanos);
        }

        proc_close($process);

        if ($returnCode !== 0) {
            $this->logger->error('Comskip execution failed', [
                'return_code' => $returnCode,
                'stderr' => $stderr,
                'stdout' => $stdout,
            ]);
            throw new \RuntimeException(
                "Comskip failed with exit code {$returnCode}: {$stderr}"
            );
        }

        // Wait for the EDL file to be written, bounded on the monotonic clock.
        // The old loop counted five iterations of a 0.1s tick: five tenths of a
        // second of grace wearing a five-second name, which lost any comskip
        // that flushes its output slightly late. The deadline makes the wait the
        // five seconds the constant promises; nonBlockingSleep() keeps the tick
        // coroutine-yielding exactly as the inline arm it replaces did.
        $graceDeadlineNanos = $this->monotonicNanos() + (self::EDL_WAIT_SECONDS * 1_000_000_000);
        while (!file_exists($edlPath) && $this->monotonicNanos() < $graceDeadlineNanos) {
            $this->nonBlockingSleep(self::EDL_WAIT_TICK_SECONDS);
        }

        if (!file_exists($edlPath)) {
            $this->logger->warning('Comskip completed but EDL file not found', [
                'expected_edl' => $edlPath,
            ]);
            throw new \RuntimeException("Comskip completed but EDL file not found: {$edlPath}");
        }

        $this->logger->info('Comskip completed successfully', [
            'recording' => $recordingPath,
            'edl_path' => $edlPath,
        ]);

        return $edlPath;
    }

    /**
     * Read the current status of the comskip process.
     *
     * Wraps {@see proc_get_status()} as an overridable seam so tests can
     * reproduce the pipes-drained-before-the-process-is-reapable ordering
     * deterministically rather than racing the kernel for it.
     *
     * Narrowed to the two fields this class actually reads, and built explicitly
     * rather than returned through: Psalm treats array shapes as sealed, so
     * handing back the full proc_get_status() shape under this signature is an
     * InvalidReturnType there even though PHPStan accepts the wider array.
     *
     * @param resource $process Process handle from {@see proc_open()}
     *
     * @return array{running: bool, exitcode: int} Subset of proc_get_status() this class reads
     *
     * @since 0.12.0
     */
    protected function processStatus($process): array
    {
        $status = proc_get_status($process);

        return [
            'running' => $status['running'],
            'exitcode' => $status['exitcode'],
        ];
    }

    /**
     * Wait for a process whose pipes have closed to report its exit status.
     *
     * Polls until the process is no longer running, honouring the same monotonic
     * deadline as the read loop so a process that closes its output but never
     * exits still cannot wedge the caller.
     *
     * @param resource $process Process handle from {@see proc_open()}
     * @param float $startTime Monotonic start timestamp in nanoseconds
     * @param float $timeoutNanos Timeout budget in nanoseconds
     *
     * @return int Exit code reported by the process
     *
     * @throws \RuntimeException If the process outlives the timeout budget
     *
     * @since 0.12.0
     */
    private function awaitExitCode($process, float $startTime, float $timeoutNanos): int
    {
        while (true) {
            $status = $this->processStatus($process);
            if (!$status['running']) {
                return $status['exitcode'];
            }

            if ((hrtime(true) - $startTime) >= $timeoutNanos) {
                proc_terminate($process, SIGKILL);
                proc_close($process);
                throw new \RuntimeException(
                    "Comskip timed out after " . $this->timeoutSeconds . " seconds"
                );
            }

            $this->nonBlockingSleep(0.01);
        }
    }

    /**
     * Drain any remaining data from pipes before closing.
     *
     * @param array<int, resource> $pipesByIdx Pipes to drain (modified in-place)
     * @param string &$stdout Accumulated stdout
     * @param string &$stderr Accumulated stderr
     *
     * @since SV-4.3
     */
    private function drainRemainingPipes(array &$pipesByIdx, string &$stdout, string &$stderr): void
    {
        $chunkSize = 8192;

        // Quick drain with non-blocking reads - don't loop forever
        foreach ($pipesByIdx as $idx => $pipe) {
            if (!is_resource($pipe)) {
                unset($pipesByIdx[$idx]);
                continue;
            }

            // Use stream_set_blocking just for this drain
            stream_set_blocking($pipe, false);
            $drained = false;

            while (!$drained) {
                $chunk = @fread($pipe, $chunkSize);
                if ($chunk === false || $chunk === '') {
                    fclose($pipe);
                    unset($pipesByIdx[$idx]);
                    $drained = true;
                    continue;
                }

                if ($idx === 1) {
                    $stdout .= $chunk;
                } elseif ($idx === 2) {
                    $stderr .= $chunk;
                }

                // Safety: limit drain iterations
                break;
            }
        }
    }

    /**
     * Read the monotonic clock, in nanoseconds.
     *
     * A seam so the EDL-grace deadline can be driven by a fake clock in tests
     * instead of real wall time — the same reason {@see self::processStatus()}
     * exists for the reap ordering. Production reads {@see hrtime()}, the
     * monotonic clock every interval in this class is measured on.
     *
     * @return int Monotonic nanoseconds
     *
     * @since S-server-stream-29
     */
    protected function monotonicNanos(): int
    {
        return hrtime(true);
    }

    /**
     * Yield to event loop with non-blocking sleep.
     *
     * Protected so a test double can intercept the EDL-grace tick and advance a
     * fake clock instead of burning wall time; {@see self::monotonicNanos()} is
     * the matching reading side of that seam.
     *
     * @param float $seconds Sleep duration in seconds
     *
     * @since SV-4.3
     */
    protected function nonBlockingSleep(float $seconds): void
    {
        if (class_exists(\Swoole\Coroutine::class) && \Swoole\Coroutine::getCid() > 0) {
            \Swoole\Coroutine::sleep($seconds);
        } else {
            usleep((int) ($seconds * 1_000_000));
        }
    }

    /**
     * Resolve the expected EDL file path for a recording.
     *
     * @param string $recordingPath Path to the recording file
     *
     * @return string Path to the expected EDL file
     *
     * @since 0.12.0
     */
    private function resolveEdlPath(string $recordingPath): string
    {
        $dir = dirname($recordingPath);
        $basename = pathinfo($recordingPath, PATHINFO_FILENAME);

        return $dir . DIRECTORY_SEPARATOR . $basename . '.edl';
    }
}
