<?php

/**
 * Phlix media server component: Catalog.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Plugins\Catalog;

use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Plugins\Exception\PluginInstallException;
use Phlix\Plugins\Installer\InstallExecutionSeat;
use Phlix\Plugins\PluginLoader;
use Throwable;
use Workerman\Timer;

/**
 * Periodically auto-updates installed plugins when the operator has opted in,
 * AND drains the `plugin_install_jobs` queue (S-server-plugins-06).
 *
 * On each auto-update tick, if {@see PluginCatalogService::autoUpdateEnabled()}
 * is true, it runs {@see PluginCatalogService::refresh()} first and then
 * {@see PluginUpdateService::updateAll()} — re-installing any
 * plugin a configured catalog reports a newer version for. When the toggle is
 * off the sweep tick is a cheap no-op (one settings read), so the worker can
 * poll on a slow cadence and respond to the toggle without a restart. The
 * refresh keeps the catalog cache fresh in THIS fork; HTTP forks serve their
 * own TTL cache and never fan out on the request path (S-server-plugins-09).
 *
 * Independently of the toggle, a fast 5-second queue timer claims admin-
 * requested install/update jobs and executes them HERE. This fork (config:
 * `plugin-auto-update`, count=1) is the ONLY seat that may run the blocking
 * install legs — download, extraction, Composer — which is the whole point of
 * the queue: a serving HTTP worker must never shell out to composer
 * (finding phlix-server-plugins-017). The legs self-enforce that posture via
 * {@see InstallExecutionSeat}; every execution path in this class marks the
 * seat before running work.
 *
 * **Resident-memory (Workerman) safety.** The loop uses {@see Timer::add()},
 * never a blocking `sleep()` — blocking is allowed INSIDE a drain leg because
 * this fork serves nothing but the drain. Holds no unbounded state — only its
 * injected dependencies. A failure in one job is logged, marked failed, and
 * the queue keeps draining; a failure in one sweep cycle is logged and
 * swallowed so the timer keeps ticking.
 *
 * @package Phlix\Plugins\Catalog
 * @since 0.39.0 (queue drain added 1.10)
 */
final class PluginAutoUpdateWorker
{
    /**
     * Delay (seconds) before the post-boot catch-up update check.
     *
     * Long enough to stay off the boot path, short enough that any install which
     * stays up a few minutes performs the check. {@see self::start()} explains
     * why a poll-only timer never fires on a box that gets deployed to.
     */
    private const BOOT_CATCHUP_DELAY = 300;

    /**
     * Queue drain cadence (seconds) — independent of the 24 h sweep poll.
     *
     * An admin pressed "Install" and is watching a spinner; five seconds to
     * first-claim is the same user-facing latency the maintenance queue uses
     * ({@see \Phlix\Admin\Maintenance\MaintenanceQueueWorker::POLL_SECONDS}).
     * The drain runs whether or not auto-update is enabled: a queued job is
     * an explicit operator request, not subject to the periodic toggle.
     */
    private const QUEUE_DRAIN_SECONDS = 5;

    /**
     * Upper bound on jobs claimed per drain tick, so a pathological backlog
     * cannot starve the sweep timers in one callback — the tick yields and the
     * next tick continues (queue rows survive; nothing is dropped).
     */
    private const MAX_JOBS_PER_DRAIN = 16;

    public function __construct(
        private readonly PluginCatalogService $catalog,
        private readonly PluginUpdateService $updates,
        private ?StructuredLogger $logger = null,
        private readonly ?PluginInstallJobRepository $jobs = null,
        private readonly ?PluginLoader $loader = null,
    ) {
    }

    /**
     * Run one auto-update cycle. No-op (other than a settings read) when the
     * auto-update toggle is off. Never throws — failures are logged.
     *
     * @return bool True when updates were applied this cycle, false otherwise.
     *
     * @since 0.39.0
     */
    public function runOnce(): bool
    {
        $startTime = hrtime(true);

        try {
            // S-server-plugins-10 (finding phlix-server-plugins-020): the gate
            // read and the catalog refresh sit INSIDE the try. A settings-store
            // throw at autoUpdateEnabled()/refresh() previously escaped
            // runOnce() — the exact promise this docblock makes ('Never
            // throws') was untrue on its earliest lines, and one escaped
            // Throwable from a timer callback takes the worker down.
            if (!$this->catalog->autoUpdateEnabled()) {
                // The disabled posture costs exactly one settings read — the
                // catalog refresh below sits behind the toggle.
                return false;
            }

            // Worker-owned freshness (S-server-plugins-09): the sweep starts by
            // forcing the catalog sources to revalidate (ETag/If-None-Match where
            // held), so the update legs run against current pins while HTTP
            // request paths never fan out — they read this process's cache.
            $this->catalog->refresh();

            $this->logger()->info('PluginAutoUpdateWorker::runOnce Starting update cycle');

            // The sweep is a blocking-seat execution path: updateAll() reaches
            // the installer legs, which refuse to run unmarked (S-plugins-06).
            $result = InstallExecutionSeat::runBlocking(fn(): array => $this->updates->updateAll());
            $durationMs = (hrtime(true) - $startTime) / 1_000_000.0;
            $this->logger()->info('PluginAutoUpdateWorker::runOnce Update cycle completed [duration='
                . round($durationMs, 2) . 'ms] [updated=' . count($result['updated']) . '] [failed='
                . count($result['failed']) . ']');
        } catch (Throwable $e) {
            $durationMs = (hrtime(true) - $startTime) / 1_000_000.0;
            $this->logger()->error('PluginAutoUpdateWorker::runOnce Update cycle FAILED [duration='
                . round($durationMs, 2) . 'ms] [error=' . $e->getMessage() . ']');
            return false;
        }

        if ($result['updated'] === [] && $result['failed'] === []) {
            return false;
        }

        $this->logger()->info('PluginAutoUpdateWorker: applied plugin updates', [
            'updated' => array_map(static fn (array $u): string => $u['name'], $result['updated']),
            'failed'  => array_map(static fn (array $f): string => $f['name'], $result['failed']),
        ]);
        return $result['updated'] !== [];
    }

    /**
     * Claim and execute queued install/update jobs, at most
     * {@see self::MAX_JOBS_PER_DRAIN} per call.
     *
     * Runs on its own fast timer, independent of `autoUpdateEnabled` — a job
     * row IS the operator's opt-in. Never throws: each job's failure is
     * recorded on its row (the status endpoint surfaces it) and the next tick
     * continues.
     *
     * @return int Jobs processed this call.
     *
     * @since 1.10
     */
    public function drainQueue(): int
    {
        if ($this->jobs === null) {
            return 0;
        }

        $processed = 0;
        for ($i = 0; $i < self::MAX_JOBS_PER_DRAIN; $i++) {
            try {
                $job = $this->jobs->claimNext();
            } catch (Throwable $e) {
                $this->logger()->error('PluginAutoUpdateWorker: job claim failed', [
                    'error' => $e->getMessage(),
                ]);
                break;
            }

            if ($job === null) {
                break;
            }

            $this->executeJob($job);
            $processed++;
        }

        return $processed;
    }

    /**
     * Start the polling loop on the Workerman event loop. Must be called from a
     * worker's `onWorkerStart` (Timer requires a running event loop).
     *
     * @param int $pollSeconds Poll interval in seconds.
     *
     * @since 0.39.0
     */
    public function start(int $pollSeconds): void
    {
        $this->logger()->info('PluginAutoUpdateWorker::start [poll_interval=' .
            $pollSeconds . ']');

        // Boot catch-up for the queue: a `running` row whose worker died is
        // never re-claimed, so it would poll `running` forever from the
        // admin's side. Same law as the maintenance worker's startup reap
        // ({@see \Phlix\Admin\Maintenance\MaintenanceQueueWorker::start()});
        // safe because this fork is the only drainer and the drain timers
        // arm below, after the reap.
        if ($this->jobs !== null) {
            try {
                $reaped = $this->jobs->reapRunning('Interrupted by a server restart');
                if ($reaped > 0) {
                    $this->logger()->info('PluginAutoUpdateWorker: reaped interrupted plugin jobs at startup', [
                        'reaped' => $reaped,
                    ]);
                }
            } catch (Throwable $e) {
                $this->logger()->error('PluginAutoUpdateWorker: startup job reap failed', [
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Queue drain — fast cadence, toggle-independent (see constant docblock).
        // Every timer body below runs failSafe()-wrapped (finding
        // phlix-server-plugins-020): an escaped Throwable from a Workerman
        // timer callback kills the worker process, so a tick must contain its
        // own failures and let the next one retry.
        if ($this->jobs !== null) {
            Timer::add(self::QUEUE_DRAIN_SECONDS, function (): void {
                $this->failSafe('queue drain tick', fn(): int => $this->drainQueue());
            });
        }

        // Steady-state poll.
        Timer::add($pollSeconds, function (): void {
            $this->failSafe('update poll tick', fn(): bool => $this->runOnce());
        });

        // Catch-up check shortly after boot.
        //
        // This is NOT belt-and-braces — without it the feature does not work on a
        // box that is deployed to, which is exactly what production looked like.
        // `config/process.php` polls every 86400 s, and a bare Timer::add(86400)
        // fires only after 24 h of UNINTERRUPTED uptime: every restart or reload
        // resets the countdown to zero. Production restarted SIX times on
        // 2026-07-21 alone, so the tick never arrived. The plugins log showed
        // `PluginAutoUpdateWorker::start` on every boot and `runOnce` never once,
        // while trakt sat at 1.2.1 against a catalog offering 1.3.0 (and anilist
        // 0.2.0 vs 0.3.0, musicbrainz 0.2.1 vs 0.3.0). Same defect, same shape,
        // and the same fix as the scheduled-backup timer.
        // {@see \Phlix\Server\Core\Application::registerBackupTimer()}
        //
        // Deciding at boot is safe because runOnce() is idempotent twice over: it
        // returns immediately unless the operator has opted in via
        // PluginCatalogService::autoUpdateEnabled(), and updateAll() re-installs
        // only plugins the catalog reports a NEWER version for, so restart churn
        // re-checks but cannot re-install. The delay only keeps catalog HTTP and
        // any install off the boot path — it is not a correctness guard.
        //
        // One-shot: Workerman's Timer::add repeats unless passed [], false.
        Timer::add(self::BOOT_CATCHUP_DELAY, function (): void {
            $this->failSafe('boot catch-up tick', fn(): bool => $this->runOnce());
        }, [], false);
    }

    /**
     * Contain a failure inside a timer callback (finding phlix-server-plugins-020).
     *
     * The estate doctrine for managed timers: the callback body catches
     * Throwable, reports through both channels (error_log belt + structured
     * log), and returns normally so the worker survives and the next tick
     * retries. Mirrors {@see \Phlix\Webhooks\WebhookService::failSafe()} and
     * {@see \Phlix\Webhooks\WebhookRetrySweeperWorker::failSafe()}.
     *
     * @param string   $context Callback label for the log line.
     * @param callable $work    The tick body.
     */
    private function failSafe(string $context, callable $work): void
    {
        try {
            $work();
        } catch (Throwable $e) {
            // census: S-server-once-26 allow-list — belt-before-logger containment
            // (mirrors WebhookService::failSafe()): stderr first so a logger failure
            // still leaves a trace.
            error_log(sprintf(
                'PluginAutoUpdateWorker: contained timer failure in %s: %s',
                $context,
                $e->getMessage(),
            ));
            try {
                $this->logger()->error('PluginAutoUpdateWorker: contained timer failure', [
                    'context' => $context,
                    'error'   => $e->getMessage(),
                ]);
            } catch (Throwable) {
                // The logger itself failed; the error_log belt already fired.
            }
        }
    }

    /**
     * Execute one already-claimed job and record its terminal state.
     *
     * @param array<string, mixed> $job A row from {@see PluginInstallJobRepository::claimNext()}.
     */
    private function executeJob(array $job): void
    {
        $jobId = is_string($job['id'] ?? null) ? $job['id'] : '';
        $kind = is_string($job['kind'] ?? null) ? $job['kind'] : '';
        /** @var array<string, mixed> $payload */
        $payload = is_array($job['payload'] ?? null) ? $job['payload'] : [];

        if ($jobId === '') {
            return;
        }

        try {
            $result = $this->runJob($kind, $payload);
            $this->jobs?->markDone($jobId, $result);
            $this->logger()->info('PluginAutoUpdateWorker: plugin job done', [
                'job_id' => $jobId,
                'kind'   => $kind,
            ]);
        } catch (Throwable $e) {
            $this->logger()->error('PluginAutoUpdateWorker: plugin job failed', [
                'job_id'  => $jobId,
                'kind'    => $kind,
                'error'   => $e->getMessage(),
            ]);
            try {
                $this->jobs?->markFailed(
                    $jobId,
                    // SH-003 containment at the seat (moved here from the
                    // controller with S-server-plugins-06): installer prose
                    // (staging paths, upstream text) is logged above, never
                    // surfaced on the job row.
                    $kind === PluginInstallJobRepository::KIND_INSTALL
                        ? 'Plugin installation failed'
                        : $e->getMessage(),
                );
            } catch (Throwable $markError) {
                $this->logger()->error('PluginAutoUpdateWorker: could not mark job failed', [
                    'job_id' => $jobId,
                    'error'  => $markError->getMessage(),
                ]);
            }
        }
    }

    /**
     * Dispatch one job kind, under a marked blocking seat.
     *
     * @param array<string, mixed> $payload
     *
     * @return array<string, mixed> The job's result payload (surfaced verbatim
     *                              by the status endpoint).
     *
     * @throws PluginInstallException On an unknown kind or an unwired seat dep.
     */
    private function runJob(string $kind, array $payload): array
    {
        return InstallExecutionSeat::runBlocking(function () use ($kind, $payload): array {
            switch ($kind) {
                case PluginInstallJobRepository::KIND_INSTALL:
                    if ($this->loader === null) {
                        throw new PluginInstallException(
                            'Plugin job queue is wired without a PluginLoader; install jobs cannot run.',
                        );
                    }
                    $url = $payload['url'] ?? null;
                    if (!is_string($url) || $url === '') {
                        throw new PluginInstallException('Install job payload is missing its "url".');
                    }
                    $sha = is_string($payload['sha'] ?? null) ? $payload['sha'] : null;
                    $ref = is_string($payload['ref'] ?? null) ? $payload['ref'] : null;
                    $manifest = $this->loader->install($url, $sha, $ref);
                    return ['plugin' => ['name' => $manifest->name, 'version' => $manifest->version]];

                case PluginInstallJobRepository::KIND_UPDATE:
                    $name = $payload['name'] ?? null;
                    if (!is_string($name) || $name === '') {
                        throw new PluginInstallException('Update job payload is missing its "name".');
                    }
                    // Operator intent = freshness: the queue leg revalidates
                    // the catalog here (worker seat) before resolving the
                    // repo/pin, so the update itself reads the cache instead
                    // of fanning out (S-server-plugins-09).
                    $this->catalog->refresh();
                    $manifest = $this->updates->update($name);
                    return ['plugin' => ['name' => $manifest->name, 'version' => $manifest->version]];

                case PluginInstallJobRepository::KIND_UPDATE_ALL:
                    $this->catalog->refresh();

                    return $this->updates->updateAll();

                default:
                    throw new PluginInstallException(sprintf('Unknown plugin job kind "%s".', $kind));
            }
        });
    }

    /**
     * Lazy-load the plugins-channel logger.
     */
    private function logger(): StructuredLogger
    {
        if ($this->logger === null) {
            $this->logger = LoggerFactory::get(LogChannels::PLUGINS);
        }
        return $this->logger;
    }
}
