<?php

/**
 * Phlix media server component: Webhooks.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Webhooks;

use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Logger\StructuredLogger;
use Throwable;
use Workerman\Timer;

/**
 * Periodic recovery sweeper for the webhook delivery backlog.
 *
 * Webhook retries used to live ONLY as in-process one-shot Workerman timers
 * armed by the process that failed an attempt (finding
 * phlix-server-plugins-007): a restart between attempts orphaned every row
 * mid-backoff, and a crash before a row's FIRST tick — with next_retry_at
 * NULL — left it invisible to the recovery query, which required NOT NULL.
 * Pending webhook rows were, in short, a memory-resident queue wearing a
 * table's clothes.
 *
 * This worker is the durable picker-upper: on every poll it runs
 * {@see WebhookService::sweepDueDeliveries()}, which claims due pending
 * rows, lease-expired 'processing' rows (executors that died mid-attempt),
 * and externally-reset failed rows — atomically, one claim UPDATE per row —
 * so exactly one executor POSTs per attempt no matter how many processes or
 * timers are alive. The in-process timers stay armed as a latency
 * optimization: they deliver retries promptly while the process lives, and
 * this sweeper is what makes correctness NOT depend on that liveness.
 *
 * Spawned config-driven like every other managed worker
 * (config/managed_workers.php key `webhook-retry-sweep`); the class contract
 * is `start(int $pollSeconds): void` (SV-2.9 law). count=1 per
 * config/process.php, but the claim gate makes an accidental second drainer
 * safe rather than merely tolerated.
 *
 * **Resident-memory (Workerman) safety.** Every timer callback body runs
 * inside a try/catch ({@see self::failSafe()}, finding -020): an
 * uncontained throw inside a Timer callback propagates out of the event
 * loop and kills the worker. runOnce() itself never throws — a DB failure
 * mid-sweep is logged and the next tick retries.
 *
 * **Retention seat (S-server-plugins-14, finding phlix-server-plugins-009).**
 * When a {@see WebhookRetentionSweep} is wired, start() additionally arms an
 * hourly persistent tick for it on this same count=1 seat — the sweep is a
 * bounded maintenance job, the failSafe containment law already covers its
 * callbacks, and minting a second managed worker for an hourly prune of two
 * tables would be ceremony. Without the sweep wired the seat is exactly the
 * pre-134 poll + boot catch-up it always was (zero new timers).
 *
 * @package Phlix\Webhooks
 * @since 1.11
 */
final class WebhookRetrySweeperWorker
{
    /**
     * Delay (seconds) before the post-boot catch-up sweep.
     *
     * Short on purpose: the class exists to close the restart-orphan window,
     * and boot is precisely when the backlog is largest. One sweep a few
     * seconds after the fork starts costs a single indexed SELECT when
     * there is nothing to do (idx_status_retry, migration 133's moment of
     * usefulness) and re-dispatches a stranded queue within seconds
     * otherwise. The steady-state poll then covers long-lived processes.
     */
    private const BOOT_CATCHUP_DELAY = 10;

    /**
     * Interval (seconds) for the webhook-history retention tick
     * (S-server-plugins-14).
     *
     * Retention pruning is not latency-critical — an hour of extra history
     * after the window closes is invisible — so it rides an hourly tick on
     * the seat that is already alive every few seconds, mirroring how the
     * stats sweeper gets its hourly arm in Application. One tick per hour
     * with the batch caps inside WebhookRetentionSweep converges ordinary
     * backlog without ever letting maintenance hog the poll loop that the
     * delivery sweeps depend on.
     */
    private const RETENTION_TICK_SECONDS = 3600;

    public function __construct(
        private readonly WebhookService $service,
        private ?WebhookRetentionSweep $retention = null,
        private ?StructuredLogger $logger = null,
    ) {
    }

    /**
     * Run one sweep. Never throws — failures are logged, the timer keeps ticking.
     *
     * @return int Rows claimed and attempted this pass (0 on any failure).
     */
    public function runOnce(): int
    {
        try {
            $attempted = $this->service->sweepDueDeliveries();
            if ($attempted > 0) {
                $this->logger()->info('WebhookRetrySweeperWorker: recovered stranded webhook deliveries', [
                    'attempted' => $attempted,
                ]);
            }
            return $attempted;
        } catch (Throwable $e) {
            $this->logger()->error('WebhookRetrySweeperWorker: sweep failed', [
                'error' => $e->getMessage(),
            ]);
            return 0;
        }
    }

    /**
     * Start the polling loop on the Workerman event loop. Must be called from a
     * worker's `onWorkerStart` (Timer requires a running event loop).
     *
     * @param int $pollSeconds Poll interval in seconds.
     */
    public function start(int $pollSeconds): void
    {
        $this->logger()->info('WebhookRetrySweeperWorker::start [poll_interval=' .
            $pollSeconds . ']');

        // Steady-state poll — every callback body fails-safe (-020).
        Timer::add($pollSeconds, function (): void {
            $this->failSafe('sweep poll', function (): void {
                $this->runOnce();
            });
        });

        // Boot catch-up: restarts (deploys, reloads, crashes) are the exact
        // moments this worker's reason to exist materialises, so the first
        // sweep waits seconds, not one full poll interval.
        // One-shot: Workerman's Timer::add repeats unless passed [], false.
        Timer::add(self::BOOT_CATCHUP_DELAY, function (): void {
            $this->failSafe('boot catch-up sweep', function (): void {
                $this->runOnce();
            });
        }, [], false);

        // Retention tick (S-server-plugins-14): armed only when the sweep is
        // wired, so the pre-existing two-timer contract of an unwired seat
        // stays byte-identical (pinned by the existing start() test). The
        // sweep itself is HARD posture — a failure reaches failSafe, is
        // contained + logged, and the next hourly tick retries.
        if ($this->retention !== null) {
            Timer::add(self::RETENTION_TICK_SECONDS, function (): void {
                $this->failSafe('retention sweep', function (): void {
                    $this->retention?->sweepExpired();
                });
            });
        }
    }

    /**
     * Contain any throw from a timer callback body (finding -020): an
     * uncaught Throwable inside a Workerman Timer callback kills the whole
     * worker process — the death is logged (error_log first, so even a
     * failing logger leaves a trace) and swallowed.
     *
     * @param callable(): void $work
     */
    private function failSafe(string $context, callable $work): void
    {
        try {
            $work();
        } catch (Throwable $e) {
            // census: S-server-once-26 allow-list — belt-before-logger containment
            // (finding plugins-020): stderr first so a logger failure still leaves a trace.
            error_log('WebhookRetrySweeperWorker: contained timer failure in ' . $context . ': ' . $e->getMessage());
            try {
                $this->logger()->error('WebhookRetrySweeperWorker: contained timer failure', [
                    'context' => $context,
                    'error' => $e->getMessage(),
                ]);
            } catch (Throwable) {
                // The logger itself threw — error_log above already recorded.
            }
        }
    }

    /**
     * Lazy-load the plugins-channel logger (delivery retries are plugin-
     * adjacent background work; same channel as the auto-update worker).
     */
    private function logger(): StructuredLogger
    {
        if ($this->logger === null) {
            $this->logger = LoggerFactory::get(LogChannels::PLUGINS);
        }
        return $this->logger;
    }
}
