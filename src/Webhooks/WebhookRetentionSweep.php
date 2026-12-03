<?php

/**
 * Phlix media server component: Webhooks.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Webhooks;

use Phlix\Common\Database\PruneDeadline;
use Phlix\Common\Database\RetentionPrune;
use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Logger\StructuredLogger;
use Workerman\MySQL\Connection;

/**
 * Bounded retention sweep for the webhook history tables
 * (S-server-plugins-14, finding phlix-server-plugins-009).
 *
 * WHY: webhook_events and webhook_logs only ever grew. Event payloads embed
 * user id / email / IP / user-agent, and webhook_logs keeps a row per
 * dispatch attempt — PII accumulating at rest with no expiry, on a subsystem
 * whose whole payload surface is "notify someone something happened". The
 * stats sweeper ({@see \Phlix\Stats\StatsCollector::sweepRetention()}) is the
 * estate exemplar; this class is its webhook analogue on the same engine
 * ({@see RetentionPrune::sweepByIds()}, two-phase harvest-then-delete with
 * batch and per-tick caps).
 *
 * COVERAGE LAW (which tables this sweep touches, and why the ones it does
 * NOT touch still drain):
 *  - webhook_events: swept on `created_at`. Its child rows
 *    (webhook_deliveries) drain through migration 066's
 *    `fk_deliveries_event ... ON DELETE CASCADE` — a delivery is created
 *    within the same emit transaction as its event, so
 *    `delivery.created_at >= event.created_at` always holds: any delivery
 *    older than the window belongs to an event older than the window, and
 *    pruning the parent converges the child with ONE predicate. Sweeping
 *    `webhook_deliveries` separately could never delete MORE than the
 *    cascade already did, and deleting a child while its parent survives
 *    would silently destroy retry state for a still-live event.
 *  - webhook_logs: swept on its own `triggered_at` (its parent edge is the
 *    webhooks row, migration 134 — which is config, not history, and is
 *    deleted explicitly by unregister(), never by expiry). Log rows have a
 *    lifetime independent of the webhook's own existence, so the child needs
 *    its own time predicate.
 *  - webhook_subscriptions: NOT swept — it is configuration with an operator
 *    lifecycle (create/delete/toggle), not accumulating history.
 *
 * POSTURE: HARD, mirrored from the stats exemplar — a failing sweep
 * propagates to the caller's timer catch (the count=1 webhook-retry-sweep
 * worker's failSafe), which logs and lets the next tick retry. This is
 * maintenance, not a request path; there is no "silently keep growing" arm.
 *
 * SEAT: hourly tick on the WebhookRetrySweeperWorker (already a managed
 * count=1 process; retention is not latency-critical, so the tick rides the
 * existing seat instead of minting a second worker).
 */
class WebhookRetentionSweep
{
    private ?StructuredLogger $logger;

    /**
     * Default retention window in days for webhook history.
     *
     * Mirrors {@see \Phlix\Stats\StatsCollector::DEFAULT_RETENTION_DAYS}:
     * long enough for operator debugging ("why did this webhook stop
     * firing last month?"), short enough that leaked PII in payloads and
     * response bodies has a bounded at-rest lifetime.
     *
     * Overridable via `config/webhooks.php` `'retention_days'`; the override
     * is fail-safe coerced in {@see retentionDays()} — a missing/non-numeric/
     * sub-1-day value falls back to this default, never to "delete everything"
     * and never to "never delete".
     */
    public const DEFAULT_RETENTION_DAYS = 90;

    /** Absolute ceiling on the configured window (100 years) — a fat-fingered config cannot mean "keep history for a millennium". */
    private const MAX_RETENTION_DAYS = 36500;

    /** Rows deleted per DELETE statement in the sweeper (batched, lock-friendly). */
    private const SWEEP_BATCH_SIZE = 1000;

    /** Upper bound on batches per table per tick, so one tick cannot hog the loop. */
    private const SWEEP_MAX_BATCHES_PER_TABLE = 20;

    /** Deadlock retry attempts for a sweeper batch (matches the stats/hub reaper idiom). */
    private const SWEEP_MAX_RETRIES = 3;

    public function __construct(
        private readonly Connection $db,
        ?StructuredLogger $logger = null,
    ) {
        $this->logger = $logger;
    }

    /**
     * Resolved retention window in days for the webhook sweeper.
     *
     * Reads `config/webhooks.php` `'retention_days'` through the memoised
     * {@see \Phlix\Config\EffectiveConfig::file()} loader. Fail-safe coercion
     * table (the stats law verbatim):
     *   - missing / null / non-numeric      → DEFAULT_RETENTION_DAYS (90)
     *   - numeric < 1 (0, -5)               → DEFAULT_RETENTION_DAYS (90)
     *   - numeric > 36500 (100 years)       → clamped to 36500
     *   - anything else numeric             → int value
     * A typo in the config can therefore never turn into mass-deletion.
     */
    public static function retentionDays(): int
    {
        $raw = \Phlix\Config\EffectiveConfig::file('webhooks')['retention_days'] ?? null;

        if (!is_numeric($raw)) {
            return self::DEFAULT_RETENTION_DAYS;
        }

        $days = (int) $raw;
        if ($days < 1) {
            return self::DEFAULT_RETENTION_DAYS;
        }

        return min($days, self::MAX_RETENTION_DAYS);
    }

    /**
     * Bounded retention sweep over both history tables (see COVERAGE LAW).
     *
     * Deletes rows older than {@see retentionDays()} from webhook_events
     * (keyed on `created_at`; deliveries drain behind it via the 066 FK
     * cascade) and webhook_logs (keyed on `triggered_at`), in batches of
     * SWEEP_BATCH_SIZE with a hard per-table batch cap, on the two-phase
     * harvest-then-delete law — never a DELETE with an unbounded range
     * predicate, which would hold gap locks across the whole expired window.
     *
     * Cutoffs use the DB clock (`DATE_SUB(NOW(), ...)`) on both sides, so a
     * host/DB timezone split cannot skew the window (R19-03 law).
     *
     * @return int Total rows deleted across both tables this tick.
     */
    public function sweepExpired(): int
    {
        $retentionDays = self::retentionDays();

        $deleted = $this->sweepTable('webhook_events', 'created_at', $retentionDays);
        $deleted += $this->sweepTable('webhook_logs', 'triggered_at', $retentionDays);

        if ($deleted > 0) {
            $this->logger()->info(
                'Webhook retention sweep deleted expired rows',
                ['deleted' => $deleted, 'retention_days' => $retentionDays]
            );
        }

        return $deleted;
    }

    /**
     * Drains up to SWEEP_MAX_BATCHES_PER_TABLE expired batches from one
     * table through the estate prune engine, HARD posture: a throwing batch
     * propagates (the worker seat's failSafe logs it; next tick retries).
     *
     * @param string $table  Qualified only by this class's two call sites.
     * @param string $column Time column of that table.
     */
    private function sweepTable(string $table, string $column, int $days): int
    {
        return RetentionPrune::sweepByIds(
            $this->db,
            $table,
            $column,
            PruneDeadline::beforeDateSubNowDays($days),
            self::SWEEP_BATCH_SIZE,
            self::SWEEP_MAX_BATCHES_PER_TABLE,
            self::SWEEP_MAX_RETRIES,
            failLoud: true
        );
    }

    private function logger(): StructuredLogger
    {
        if ($this->logger === null) {
            $this->logger = LoggerFactory::get(LogChannels::PLUGINS);
        }

        return $this->logger;
    }
}
