<?php

/**
 * Phlix media server component: Metrics.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Stats\Metrics;

use Phlix\Shared\Database\UpsertSyntax;
use Workerman\MySQL\Connection;

/**
 * Persists a worker's {@see MetricsRegistry} state to MySQL.
 *
 * Invoked from a per-worker `Workerman\Timer` (wired in step S2). Each worker
 * only ever writes rows keyed by its own `worker_id`, so the UPSERTs
 * (`INSERT ... ON DUPLICATE KEY UPDATE col = <table>.col + new_row.col`) never contend
 * across workers and no locking is required. Rates for the live-connection panel
 * are derived from the delta between successive flushes divided by the flush
 * interval (previous cumulative byte counts are tracked here per connection).
 *
 * DB-clock law (S-metadata-11): every DATETIME column is written from the
 * server's own clock, never the PHP process clock. Bucket and connection
 * timestamps travel as epoch seconds bound into `FROM_UNIXTIME(?)`, and prune
 * cutoffs are computed server-side with `DATE_SUB(NOW(), INTERVAL ? SECOND)` /
 * `DATE_SUB(NOW(), INTERVAL ? DAY)`. Readers filter these columns with `NOW()`,
 * so stamping them with a divergent PHP timezone would silently shift or strand
 * buckets — the process clock is not consulted for any persisted value.
 *
 * Batch law: each flush phase writes its rows in multi-`VALUES` statements
 * chunked at {@see self::FLUSH_BATCH_ROWS} — one statement per chunk per phase
 * per tick, never a per-row round trip. Within one phase the drained set is
 * already unique on its primary key (the registry keys buckets by timestamp,
 * routes by bucket+method+route, connections by id; worker_id is constant per
 * tick), so batching changes no row's outcome. All three upsert shapes use the
 * shared row-alias grammar behind {@see UpsertSyntax::adapt()}; the legacy
 * `VALUES(col)` form (MySQL 8.0.20+ deprecation warning 1287) is never emitted.
 *
 * All writes use positional `?` placeholders.
 *
 * @package Phlix\Stats\Metrics
 * @since S1
 */
final class MetricsFlushService
{
    /**
     * Maximum rows carried by one multi-`VALUES` flush statement. The registry
     * bounds a drain to at most 720 overall buckets and 200 routes per bucket,
     * so a tick never exceeds a handful of chunks per phase.
     */
    private const FLUSH_BATCH_ROWS = 100;

    /** @var Connection MySQL connection (positional binding). */
    private Connection $db;

    /** @var MetricsCollector Owns the registry this service drains. */
    private MetricsCollector $collector;

    /** @var int Days of rollup history to retain before pruning. */
    private int $retentionDays;

    /** @var int Seconds of connection inactivity before a row is pruned. */
    private int $connectionTtlSeconds;

    /** @var int Flush cadence in seconds (rate denominator). */
    private int $flushIntervalSeconds;

    /**
     * Previous cumulative byte counts per connection id, for rate computation.
     *
     * @var array<string, array{in: int, out: int}>
     */
    private array $previousBytes = [];

    /** @var int Flush counter used to throttle pruning to ~once/minute. */
    private int $flushTick = 0;

    /**
     * @param Connection       $db        MySQL connection.
     * @param MetricsCollector $collector Provides the registry to drain.
     * @param array<string, mixed> $config config/metrics.php array (reads
     *        retention_days, connection_ttl_seconds, flush_interval_seconds).
     */
    public function __construct(Connection $db, MetricsCollector $collector, array $config)
    {
        $this->db                   = $db;
        $this->collector            = $collector;
        $this->retentionDays        = $this->cfgInt($config, 'retention_days', 7);
        $this->connectionTtlSeconds = $this->cfgInt($config, 'connection_ttl_seconds', 15);
        $this->flushIntervalSeconds = max(1, $this->cfgInt($config, 'flush_interval_seconds', 5));
    }

    /**
     * Drain the registry and persist rollups + live connections for one worker.
     *
     * Upserts overall + per-route rollups (accumulating the incoming rows into
     * existing rows) and the active-connection snapshot (computing per-connection
     * byte rates from the delta since the previous flush). Pruning is invoked but
     * internally throttled so old rows are cleaned up without a DELETE on every
     * 5s tick.
     *
     * @param int $workerId The forked worker's id (SMALLINT).
     * @param int $nowTs     Unix timestamp of the flush.
     *
     * @return void
     */
    public function flush(int $workerId, int $nowTs): void
    {
        if (!$this->collector->isEnabled()) {
            return;
        }

        $registry = $this->collector->registry();
        $drained  = $registry->drainRollups($nowTs);

        // Write-then-drain: the registry was reset by drainRollups(), so any row
        // that fails to persist is merged back (see restoreRollups) and retried
        // on the next tick rather than silently lost. The failure is rethrown so
        // the timer barrier in start.php logs it. A chunk is consumed from the
        // working set only after its statement returns, so the remainder handed
        // to restoreRollups() is exactly the undelivered tail.
        $overall = array_values($drained['overall']);
        $routes  = $drained['routes'];
        try {
            $this->flushOverall($workerId, $overall);
        } catch (\Throwable $e) {
            $registry->restoreRollups($overall, $routes);
            throw $e;
        }
        try {
            $this->flushRoutes($workerId, $routes);
        } catch (\Throwable $e) {
            $registry->restoreRollups([], $routes);
            throw $e;
        }
        $this->flushConnections($workerId, $registry->snapshotConnections(), $nowTs);

        // Prune roughly once per minute rather than every flush. Evict stale rows
        // from BOTH the persisted tables and the in-RAM connection map (the latter
        // now that the WS close hook records a final touch instead of an immediate
        // delete — see MetricsRegistry::pruneStaleConnections()).
        $this->flushTick++;
        $ticksPerMinute = max(1, (int) round(60 / $this->flushIntervalSeconds));
        if ($this->flushTick % $ticksPerMinute === 0) {
            $this->prune($nowTs);
            $registry->pruneStaleConnections($nowTs - $this->connectionTtlSeconds);
        }
    }

    /**
     * Delete stale connection rows and rollups older than the retention window.
     *
     * Cutoffs are computed by the database clock (`DATE_SUB(NOW(), ...)`) so the
     * DELETE window matches the `FROM_UNIXTIME()` stamps the writers lay down,
     * whatever timezone the PHP process runs in. `$nowTs` remains part of the
     * caller-visible signature (the timer passes the flush instant); it no longer
     * feeds the SQL.
     *
     * @param int $nowTs Unix timestamp of the calling flush (unused by the SQL).
     *
     * @return void
     */
    public function prune(int $nowTs): void
    {
        $this->db->query(
            'DELETE FROM metrics_connections WHERE last_seen_at < DATE_SUB(NOW(), INTERVAL ? SECOND)',
            [$this->connectionTtlSeconds]
        );
        $this->db->query(
            'DELETE FROM metrics_rollup WHERE bucket_started_at < DATE_SUB(NOW(), INTERVAL ? DAY)',
            [$this->retentionDays]
        );
        $this->db->query(
            'DELETE FROM metrics_route_rollup WHERE bucket_started_at < DATE_SUB(NOW(), INTERVAL ? DAY)',
            [$this->retentionDays]
        );
    }

    /**
     * Upsert the drained overall buckets in batched multi-`VALUES` statements.
     *
     * @param int $workerId Worker id.
     * @param array<int, array{
     *     bucket_started_at: int,
     *     request_count: int,
     *     error_count: int,
     *     duration_ms_sum: int,
     *     duration_ms_max: int,
     *     bytes_in: int,
     *     bytes_out: int,
     *     histogram: array<int, int>
     * }> $buckets Consumed by reference: written rows are removed so a failure leaves only the undelivered remainder.
     *
     * @return void
     */
    private function flushOverall(int $workerId, array &$buckets): void
    {
        while ($buckets !== []) {
            $chunk = array_slice($buckets, 0, self::FLUSH_BATCH_ROWS);

            $rowPlaceholders = [];
            $params          = [];
            foreach ($chunk as $b) {
                $h           = $b['histogram'];
                $rowPlaceholders[] = '(FROM_UNIXTIME(?), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)';
                array_push(
                    $params,
                    $b['bucket_started_at'],
                    $workerId,
                    $b['request_count'],
                    $b['error_count'],
                    $b['duration_ms_sum'],
                    $b['duration_ms_max'],
                    $b['bytes_in'],
                    $b['bytes_out'],
                    $h[10] ?? 0,
                    $h[50] ?? 0,
                    $h[100] ?? 0,
                    $h[250] ?? 0,
                    $h[500] ?? 0,
                    $h[1000] ?? 0,
                    $h[2500] ?? 0,
                    $h[5000] ?? 0,
                    $h[-1] ?? 0
                );
            }

            $this->db->query(
                UpsertSyntax::adapt("INSERT INTO metrics_rollup
                 (bucket_started_at, worker_id, request_count, error_count,
                  duration_ms_sum, duration_ms_max, bytes_in, bytes_out,
                  h_le_10, h_le_50, h_le_100, h_le_250, h_le_500,
                  h_le_1000, h_le_2500, h_le_5000, h_gt_5000)
                 VALUES " . implode(', ', $rowPlaceholders) . "
                  AS new_row
                 ON DUPLICATE KEY UPDATE
                     request_count   = metrics_rollup.request_count + new_row.request_count,
                     error_count     = metrics_rollup.error_count + new_row.error_count,
                     duration_ms_sum = metrics_rollup.duration_ms_sum + new_row.duration_ms_sum,
                     duration_ms_max = GREATEST(metrics_rollup.duration_ms_max, new_row.duration_ms_max),
                     bytes_in        = metrics_rollup.bytes_in + new_row.bytes_in,
                     bytes_out       = metrics_rollup.bytes_out + new_row.bytes_out,
                     h_le_10         = metrics_rollup.h_le_10 + new_row.h_le_10,
                     h_le_50         = metrics_rollup.h_le_50 + new_row.h_le_50,
                     h_le_100        = metrics_rollup.h_le_100 + new_row.h_le_100,
                     h_le_250        = metrics_rollup.h_le_250 + new_row.h_le_250,
                     h_le_500        = metrics_rollup.h_le_500 + new_row.h_le_500,
                     h_le_1000       = metrics_rollup.h_le_1000 + new_row.h_le_1000,
                     h_le_2500       = metrics_rollup.h_le_2500 + new_row.h_le_2500,
                     h_le_5000       = metrics_rollup.h_le_5000 + new_row.h_le_5000,
                     h_gt_5000       = metrics_rollup.h_gt_5000 + new_row.h_gt_5000"),
                $params
            );

            // Consume only after the statement returned: a throw leaves this
            // chunk in $buckets for the restoreRollups() redelivery path.
            array_splice($buckets, 0, self::FLUSH_BATCH_ROWS);
        }
    }

    /**
     * Upsert the drained per-route buckets in batched multi-`VALUES` statements.
     *
     * @param int $workerId Worker id.
     * @param array<int, array{
     *     bucket_started_at: int,
     *     method: string,
     *     route: string,
     *     request_count: int,
     *     error_count: int,
     *     duration_ms_sum: int,
     *     duration_ms_max: int
     * }> $routes Consumed by reference (written rows removed).
     *
     * @return void
     */
    private function flushRoutes(int $workerId, array &$routes): void
    {
        while ($routes !== []) {
            $chunk = array_slice($routes, 0, self::FLUSH_BATCH_ROWS);

            $rowPlaceholders = [];
            $params          = [];
            foreach ($chunk as $r) {
                $rowPlaceholders[] = '(FROM_UNIXTIME(?), ?, ?, ?, ?, ?, ?, ?)';
                array_push(
                    $params,
                    $r['bucket_started_at'],
                    $workerId,
                    $r['method'],
                    $r['route'],
                    $r['request_count'],
                    $r['error_count'],
                    $r['duration_ms_sum'],
                    $r['duration_ms_max']
                );
            }

            $this->db->query(
                UpsertSyntax::adapt("INSERT INTO metrics_route_rollup
                 (bucket_started_at, worker_id, method, route,
                  request_count, error_count, duration_ms_sum, duration_ms_max)
                 VALUES " . implode(', ', $rowPlaceholders) . "
                  AS new_row
                 ON DUPLICATE KEY UPDATE
                     request_count   = metrics_route_rollup.request_count + new_row.request_count,
                     error_count     = metrics_route_rollup.error_count + new_row.error_count,
                     duration_ms_sum = metrics_route_rollup.duration_ms_sum + new_row.duration_ms_sum,
                     duration_ms_max = GREATEST(metrics_route_rollup.duration_ms_max, new_row.duration_ms_max)"),
                $params
            );

            array_splice($routes, 0, self::FLUSH_BATCH_ROWS);
        }
    }

    /**
     * Upsert the active-connection snapshot with computed byte rates, in batched
     * multi-`VALUES` statements.
     *
     * @param int $workerId Worker id.
     * @param array<string, array{
     *     kind: string,
     *     user_id: ?string,
     *     remote_ip: ?string,
     *     session_id: ?string,
     *     media_item_id: ?string,
     *     bytes_in: int,
     *     bytes_out: int,
     *     opened_at: int,
     *     last_seen_at: int
     * }> $connections
     * @param int $nowTs Unix timestamp of the flush.
     *
     * @return void
     */
    private function flushConnections(int $workerId, array $connections, int $nowTs): void
    {
        $rowPlaceholders = [];
        $params          = [];
        foreach ($connections as $id => $c) {
            $prev = $this->previousBytes[$id] ?? ['in' => $c['bytes_in'], 'out' => $c['bytes_out']];
            $inRate  = (int) max(0, intdiv($c['bytes_in'] - $prev['in'], $this->flushIntervalSeconds));
            $outRate = (int) max(0, intdiv($c['bytes_out'] - $prev['out'], $this->flushIntervalSeconds));
            $this->previousBytes[$id] = ['in' => $c['bytes_in'], 'out' => $c['bytes_out']];

            $rowPlaceholders[] = '(?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, FROM_UNIXTIME(?), FROM_UNIXTIME(?))';
            array_push(
                $params,
                $id,
                $workerId,
                $c['kind'],
                $c['user_id'],
                $c['remote_ip'],
                $c['session_id'],
                $c['media_item_id'],
                $c['bytes_in'],
                $c['bytes_out'],
                $inRate,
                $outRate,
                $c['opened_at'],
                $c['last_seen_at']
            );
        }

        if ($rowPlaceholders !== []) {
            $this->db->query(
                UpsertSyntax::adapt("INSERT INTO metrics_connections
                 (connection_id, worker_id, kind, user_id, remote_ip, session_id,
                  media_item_id, bytes_in, bytes_out, bytes_in_rate, bytes_out_rate,
                  opened_at, last_seen_at)
                 VALUES " . implode(', ', $rowPlaceholders) . "
                  AS new_row
                 ON DUPLICATE KEY UPDATE
                     kind           = new_row.kind,
                     user_id        = new_row.user_id,
                     remote_ip      = new_row.remote_ip,
                     session_id     = new_row.session_id,
                     media_item_id  = new_row.media_item_id,
                     bytes_in       = new_row.bytes_in,
                     bytes_out      = new_row.bytes_out,
                     bytes_in_rate  = new_row.bytes_in_rate,
                     bytes_out_rate = new_row.bytes_out_rate,
                     last_seen_at   = new_row.last_seen_at"),
                $params
            );
        }

        // Forget rate-tracking state for connections that have gone away so the
        // map cannot grow without bound in a resident worker.
        foreach (array_keys($this->previousBytes) as $trackedId) {
            if (!isset($connections[$trackedId])) {
                unset($this->previousBytes[$trackedId]);
            }
        }
    }

    /**
     * Read an int config value with a default.
     *
     * @param array<string, mixed> $config
     * @param string               $key
     * @param int                  $default
     *
     * @return int
     */
    private function cfgInt(array $config, string $key, int $default): int
    {
        $v = $config[$key] ?? null;
        if (is_int($v)) {
            return $v;
        }
        if (is_string($v) && is_numeric($v)) {
            return (int) $v;
        }
        return $default;
    }
}
