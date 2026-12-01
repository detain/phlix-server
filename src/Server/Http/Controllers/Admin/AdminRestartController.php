<?php

/**
 * Phlix media server component: Admin.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Server\Http\Controllers\Admin;

use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\Response;
use Throwable;
use Workerman\Timer;

/**
 * Graceful worker reload — `POST /api/v1/admin/restart`.
 *
 * Reads the master PID from the configured pid file (`config/server.php`'s
 * `worker.pid_file`, env `PHLIX_PID_FILE`, which
 * {@see \Phlix\Server\Runtime\PidFile::apply()} assigns to `Worker::$pidFile`
 * in `start.php`; the DI factory hands this class
 * {@see \Phlix\Server\Runtime\PidFile::effectivePath()}, which follows a
 * degraded boot onto Workerman's default path, so the reader and the writer
 * agree either way) and signals the master to cycle its workers.
 *
 * **Signal choice — SIGUSR2, not SIGUSR1.** In Workerman
 * (`Worker::reload()`: `$sig = static::getGracefulStop() ? SIGUSR2 : SIGUSR1;`)
 * **SIGUSR2 is the GRACEFUL reload and SIGUSR1 is the NON-graceful one.**
 * SIGUSR1 tells children to stop immediately and arms a `SIGKILL` after
 * `stopTimeout`; SIGUSR2 lets them drain in-flight requests first. Earlier
 * revisions of this controller sent SIGUSR1 while asserting the inverse in
 * this docblock — that was backwards and is fixed.
 *
 * **Ordering.** The signal is NOT sent inline. `restart()` pre-flights the
 * target with `posix_kill($pid, 0)` (an existence/permission probe that sends
 * no signal) so it can still report a bad PID as a 500, then schedules the real
 * SIGUSR2 on a Workerman one-shot timer and returns immediately. The JSON ack
 * is therefore written to the socket *before* the master cycles the worker
 * handling this very request — per plan §3.35, "return a JSON ack, then reload
 * *after* the response flushes (never mid-request)". Signalling inline risked
 * the caller seeing a connection reset instead of the ack, which the SPA
 * renders as "Failed to restart server" for a restart that did happen.
 *
 * **What a reload does and does NOT re-read — read this before promising a
 * user that a setting will take effect.** A reload re-forks the workers from
 * the existing master, so each child re-runs `onWorkerStart` and rebuilds its
 * DI container. `start.php` still `include`s `config/server.php` ONCE in the
 * master and closes over the resulting `$config` array — but each child's
 * `onWorkerStart` now calls
 * {@see \Phlix\Config\EffectiveConfig::bootstrapAndOverlay()} on that array
 * BEFORE `ContainerFactory::create()`, so the `server_settings` overrides ARE
 * merged in per worker start and a reload genuinely applies them. ALL FIFTEEN
 * of the schema's `restart: true` keys now take effect through this endpoint,
 * with one documented asymmetry: `process.<worker>.enabled` (five keys) — a
 * reload can stop a worker's poll timer, but it cannot spawn a Worker group
 * that the master never forked, so re-enabling a worker that
 * `config/process.php` disables ON DISK needs a full service restart rather
 * than this endpoint. That limitation is stated in the keys' admin-facing
 * `helpText`, not just in developer docs.
 *
 * (The sixteenth key, `hwaccel.probe_timeout`, was DELETED in phlix-shared
 * v0.26.0 rather than wired: it had no consumer, and the real probe timeouts
 * are hardcoded `ShellTimeout` constants behind seven static-calling
 * `VendorProbe` classes.)
 *
 * See `docs/dev/settings-restart-gap.md` for the per-key table, and consult it
 * before telling a user a specific setting applies on restart.
 *
 * Route is gated by {@see \Phlix\Server\Http\Middleware\AdminMiddleware}
 * (registered in {@see \Phlix\Server\Http\Routes\AdminRoutes}).
 *
 * Resident-memory rules: no `exit`/`die`, no blocking `sleep()` — the deferral
 * is a Workerman event-loop timer, not a sleep — and no request state parked in
 * `static`/`global`.
 *
 * @package Phlix\Server\Http\Controllers\Admin
 * @since   Phase 8
 */
class AdminRestartController
{
    /**
     * SH-003 (M-SERVER-05 idiom): the operator-facing `message` carried by the
     * defensive 500 envelope of {@see restart()}. The curated arms ("PID file
     * not found", "Signal send failed") keep their operator-actionable copy;
     * an UNEXPECTED throw out of the signalling path is system copy, so it is
     * logged server-side ({@see logFailure()}) and the wire carries this
     * constant. Envelope SHAPE unchanged, no wire error codes added — contract law.
     */
    // Concatenated to keep the PSR-12 warning-strict src gate happy; the
    // runtime value is one flat string (pinned verbatim by the law test).
    private const GENERIC_FAILURE_MESSAGE = 'An internal error occurred while requesting the '
        . 'server restart. The details were logged server-side.';

    /**
     * Seconds to wait after responding before signalling the master.
     *
     * Long enough for the ack to be flushed to the client socket, short enough
     * that the operator sees the restart happen promptly.
     */
    protected const SIGNAL_DELAY_SECONDS = 1.0;

    /** @var string Absolute path to the PID file, sourced from config. */
    private string $pidFile;

    /**
     * @param string $pidFile Absolute path to the PID file (from config/server.php).
     *
     * @since Phase 8
     */
    public function __construct(string $pidFile)
    {
        $this->pidFile = $pidFile;
    }

    /**
     * SH-003: full exception detail goes to the HTTP log channel, never to the
     * wire. Mirrors AdminSettingsController::logFailure() (M-SERVER-05).
     *
     * @param string    $event Log event label (the per-arm copy).
     * @param Throwable $e     The caught failure.
     */
    private static function logFailure(string $event, Throwable $e): void
    {
        LoggerFactory::get(LogChannels::HTTP)->error($event, [
            'exception' => $e::class,
            'message'   => $e->getMessage(),
            'file'      => $e->getFile(),
            'line'      => $e->getLine(),
        ]);
    }

    /**
     * Schedule a graceful reload of the server's workers.
     *
     * POST /api/v1/admin/restart
     *
     * @param Request              $request The HTTP request (unused).
     * @param array<string, string> $params  Path parameters (unused).
     *
     * @return Response JSON `{ success: bool, message?: string, error?: string }`.
     *
     * @since Phase 8
     */
    public function restart(Request $request, array $params): Response
    {
        try {
            if (!is_file($this->pidFile)) {
                return (new Response())->status(500)->json([
                    'success' => false,
                    'error'   => 'PID file not found',
                    // SH-042 (CW10): name the knob an operator can actually check.
                    'message' => 'The server may not be running, or the pid-file path is wrong'
                        . ' (config/server.php: worker.pid_file, env PHLIX_PID_FILE).',
                ]);
            }

            $raw = file_get_contents($this->pidFile);
            if ($raw === false) {
                return (new Response())->status(500)->json([
                    'success' => false,
                    'error'   => 'Failed to read PID file',
                    'message' => 'The server may not be running, or the PID file is unreadable.',
                ]);
            }

            $pid = trim($raw);
            if ($pid === '' || !is_numeric($pid)) {
                return (new Response())->status(500)->json([
                    'success' => false,
                    'error'   => 'Invalid PID in file',
                    'message' => 'The PID file contains an invalid value.',
                ]);
            }

            $masterPid = (int) $pid;

            // Signal 0 sends nothing — it only probes that the process exists
            // and that we may signal it. Doing this synchronously keeps a stale
            // or unsignalable PID a real 500, even though the actual reload
            // signal is deferred until after this response flushes.
            if ($this->sendSignal($masterPid, 0) === false) {
                return (new Response())->status(500)->json([
                    'success' => false,
                    'error'   => 'Signal send failed',
                    'message' => sprintf('Process %d is not signalable from this worker', $masterPid),
                ]);
            }

            if ($this->scheduleSignal($masterPid, SIGUSR2) === false) {
                return (new Response())->status(500)->json([
                    'success' => false,
                    'error'   => 'Signal send failed',
                    'message' => sprintf('Failed to schedule SIGUSR2 for process %d', $masterPid),
                ]);
            }

            return (new Response())->json([
                'success' => true,
                'message' => 'Restart signal sent.',
            ]);
        } catch (Throwable $e) {
            self::logFailure('Restart failed', $e);
            return (new Response())->status(500)->json([
                'success' => false,
                'error'   => 'Restart failed',
                'message' => self::GENERIC_FAILURE_MESSAGE,
            ]);
        }
    }

    /**
     * Schedule a graceful worker reload, returning a plain success boolean.
     *
     * This is the reusable core of {@see self::restart()} for callers that
     * only need "reload the workers" without the HTTP error taxonomy — e.g.
     * {@see \Phlix\Server\Http\Controllers\Dlna\AdminDlnaServerController}
     * applying a just-persisted `dlna.cds_enabled` change so every worker
     * re-reads it at the next `onWorkerStart`. Returns false (rather than a
     * Response) for every failure mode: missing/invalid PID file, an
     * unsignalable master, or a schedule failure.
     *
     * Like `restart()`, the SIGUSR2 (graceful) reload is DEFERRED onto the
     * Workerman event loop so the caller's own JSON ack flushes first; only a
     * no-op `posix_kill($pid, 0)` probe runs inline.
     *
     * @return bool True when a graceful reload was scheduled (or sent by the
     *              no-event-loop fallback); false when it could not be.
     */
    public function scheduleGracefulReload(): bool
    {
        if (!is_file($this->pidFile)) {
            return false;
        }

        $raw = file_get_contents($this->pidFile);
        if ($raw === false) {
            return false;
        }

        $pid = trim($raw);
        if ($pid === '' || !is_numeric($pid)) {
            return false;
        }

        $masterPid = (int) $pid;

        // Probe-only (signal 0): confirm the master exists and is signalable
        // before deferring the real reload signal.
        if ($this->sendSignal($masterPid, 0) === false) {
            return false;
        }

        return $this->scheduleSignal($masterPid, SIGUSR2);
    }

    /**
     * Defer the reload signal until after this response has been flushed.
     *
     * Uses a Workerman ONE-SHOT timer (`Timer::add(..., [], false)` — the 4th
     * argument must be `false`, since `Timer::add()` repeats by default). Never
     * a blocking `sleep()`: this is a resident event-loop process.
     *
     * Falls back to signalling immediately when there is no Workerman event
     * loop to schedule on (`Timer::add()` throws "Timer can only be used in
     * workerman running environment"), e.g. a test harness that constructs this
     * controller without a loop — better a slightly early signal than a restart
     * that never happens.
     *
     * Extracted to a protected method so tests can observe it.
     *
     * @param int $pid    Process ID of the master.
     * @param int $signal Signal constant to deliver.
     *
     * @return bool True when the signal was scheduled (or sent by fallback).
     */
    protected function scheduleSignal(int $pid, int $signal): bool
    {
        try {
            Timer::add(
                static::SIGNAL_DELAY_SECONDS,
                function () use ($pid, $signal): void {
                    $this->sendSignal($pid, $signal);
                },
                [],
                false,
            );

            return true;
        } catch (Throwable) {
            return $this->sendSignal($pid, $signal);
        }
    }

    /**
     * Send a signal to a process.
     *
     * Extracted to a protected method so tests can mock it.
     *
     * @param int $pid    Process ID.
     * @param int $signal Signal constant (e.g. SIGUSR2, or 0 to probe only).
     *
     * @return bool True when posix_kill() returned true; false otherwise.
     */
    protected function sendSignal(int $pid, int $signal): bool
    {
        return posix_kill($pid, $signal);
    }
}
