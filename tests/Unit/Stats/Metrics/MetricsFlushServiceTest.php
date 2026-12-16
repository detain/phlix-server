<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Stats\Metrics;

use Phlix\Stats\Metrics\MetricsCollector;
use Phlix\Stats\Metrics\MetricsFlushService;
use Phlix\Stats\Metrics\MetricsRegistry;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

/**
 * Unit tests for {@see MetricsFlushService}, which drains a worker's registry
 * into MySQL.
 *
 * The Workerman MySQL {@see Connection} is mocked and every `query()` call is
 * captured (SQL + bindings) so we can assert the UPSERT / DELETE SQL fragments,
 * the exact bound parameters (worker id, counts, epoch seconds bound through
 * FROM_UNIXTIME / DATE_SUB so every stamp rides the DB clock — S-metadata-11),
 * the one-statement-per-phase batching law, and — across two flushes — the
 * per-connection byte-rate computation.
 */
final class MetricsFlushServiceTest extends TestCase
{
    /**
     * @var array<int, array{sql: string, params: array<int, mixed>}>
     */
    private array $queries = [];

    /**
     * Build a mocked Connection that records every query() call into
     * $this->queries and returns an empty result set.
     */
    private function mockConnection(): Connection
    {
        $mock = $this->createMock(Connection::class);
        $mock->method('query')->willReturnCallback(
            function (string $sql, array $bindings = []): array {
                $this->queries[] = ['sql' => $sql, 'params' => $bindings];
                return [];
            }
        );
        return $mock;
    }

    /**
     * @param array<string, mixed> $configOverrides
     */
    private function service(Connection $db, MetricsCollector $collector, array $configOverrides = []): MetricsFlushService
    {
        $config = array_merge([
            'retention_days'         => 7,
            'connection_ttl_seconds' => 15,
            'flush_interval_seconds' => 5,
        ], $configOverrides);

        return new MetricsFlushService($db, $collector, $config);
    }

    /**
     * @return array<int, array{sql: string, params: array<int, mixed>}>
     */
    private function queriesMatching(string $needle): array
    {
        return array_values(array_filter(
            $this->queries,
            static fn (array $q): bool => str_contains($q['sql'], $needle)
        ));
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->queries = [];
    }

    public function test_flush_noops_when_collector_disabled(): void
    {
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, false);
        $db        = $this->mockConnection();

        $registry->recordRequest('GET', '/a', 200, 5.0, 0, 0, 1000);

        $this->service($db, $collector)->flush(3, 1000);

        $this->assertSame([], $this->queries);
    }

    public function test_flush_upserts_overall_rollup_with_histogram_columns(): void
    {
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);
        $db        = $this->mockConnection();

        // Two requests in the same bucket: one 5ms (h_le_10), one 600ms (h_le_1000).
        $registry->recordRequest('GET', '/a', 200, 5.0, 100, 900, 1000);
        $registry->recordRequest('GET', '/a', 500, 600.0, 50, 50, 1000);

        $this->service($db, $collector)->flush(7, 1000);

        $overall = $this->queriesMatching('INSERT INTO metrics_rollup');
        $this->assertCount(1, $overall);

        $q = $overall[0];
        $this->assertStringContainsString('ON DUPLICATE KEY UPDATE', $q['sql']);
        $this->assertStringContainsString('AS new_row', $q['sql']);
        $this->assertStringContainsString(
            'request_count   = metrics_rollup.request_count + new_row.request_count',
            $q['sql']
        );
        $this->assertStringContainsString(
            'duration_ms_max = GREATEST(metrics_rollup.duration_ms_max, new_row.duration_ms_max)',
            $q['sql']
        );
        // DB-clock law (S-metadata-11): the bucket stamp rides FROM_UNIXTIME of a
        // bound epoch second, never a process-TZ formatted string, and the
        // warning-1287 VALUES() form is gone from the modern arm.
        $this->assertStringContainsString('bucket_started_at', $q['sql']);
        $this->assertStringContainsString('FROM_UNIXTIME(?)', $q['sql']);
        $this->assertStringNotContainsString('VALUES(', $q['sql']);

        // Bindings: bucket epoch second, worker_id, counts, byte totals, histogram cols.
        $p = $q['params'];
        $this->assertSame(1000, $p[0]);                      // bucket_started_at (epoch seconds)
        $this->assertSame(7, $p[1]);                          // worker_id
        $this->assertSame(2, $p[2]);                          // request_count
        $this->assertSame(1, $p[3]);                          // error_count
        $this->assertSame(605, $p[4]);                        // duration_ms_sum (5 + 600)
        $this->assertSame(600, $p[5]);                        // duration_ms_max
        $this->assertSame(150, $p[6]);                        // bytes_in (100 + 50)
        $this->assertSame(950, $p[7]);                        // bytes_out (900 + 50)
        // Histogram columns h_le_10 .. h_gt_5000 (indices 8..16).
        $this->assertSame(1, $p[8]);   // h_le_10  (the 5ms request)
        $this->assertSame(1, $p[13]);  // h_le_1000 (the 600ms request)
        $this->assertSame(0, $p[16]);  // h_gt_5000 overflow
    }

    public function test_flush_upserts_route_rollup(): void
    {
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);
        $db        = $this->mockConnection();

        $registry->recordRequest('POST', '/api/v1/media', 201, 12.0, 0, 0, 1000);

        $this->service($db, $collector)->flush(2, 1000);

        $routes = $this->queriesMatching('INSERT INTO metrics_route_rollup');
        $this->assertCount(1, $routes);

        $this->assertStringContainsString('AS new_row', $routes[0]['sql']);
        $this->assertStringContainsString('FROM_UNIXTIME(?)', $routes[0]['sql']);
        $this->assertStringNotContainsString('VALUES(', $routes[0]['sql']);

        $p = $routes[0]['params'];
        $this->assertSame(1000, $p[0]);        // bucket epoch seconds (DB clock via FROM_UNIXTIME)
        $this->assertSame(2, $p[1]);             // worker_id
        $this->assertSame('POST', $p[2]);        // method
        $this->assertSame('/api/v1/media', $p[3]); // route
        $this->assertSame(1, $p[4]);             // request_count
    }

    public function test_flush_batches_rows_into_chunked_statements(): void
    {
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);
        $db        = $this->mockConnection();

        // 110 distinct 10s buckets, one request each -> the overall phase must
        // ride 100-row chunks (2 statements: 100 rows + 10 rows), and the route
        // phase independently (2 statements: 100 rows + 10 rows) — one statement
        // per phase per chunk, never one per row (S-metadata-11).
        for ($i = 0; $i < 110; $i++) {
            $registry->recordRequest('GET', '/a', 200, 5.0, 10, 20, 1000 + $i * 10);
        }

        $this->service($db, $collector)->flush(7, 3000);

        $overall = $this->queriesMatching('INSERT INTO metrics_rollup');
        $this->assertCount(2, $overall, '110 overall rows chunk at FLUSH_BATCH_ROWS=100.');
        $this->assertSame(100 * 17, count($overall[0]['params']));
        $this->assertSame(10 * 17, count($overall[1]['params']));
        $this->assertSame(100, substr_count($overall[0]['sql'], 'FROM_UNIXTIME(?)'));
        $this->assertSame(10, substr_count($overall[1]['sql'], 'FROM_UNIXTIME(?)'));

        $routes = $this->queriesMatching('INSERT INTO metrics_route_rollup');
        $this->assertCount(2, $routes);
        $this->assertSame(100 * 8, count($routes[0]['params']));
        $this->assertSame(10 * 8, count($routes[1]['params']));

        // The whole tick carries zero warning-1287 emissions.
        foreach ($this->queries as $q) {
            $this->assertStringNotContainsString('VALUES(', $q['sql']);
        }
    }

    public function test_connection_rate_is_zero_on_first_flush_and_delta_on_second(): void
    {
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);
        $db        = $this->mockConnection();
        $service   = $this->service($db, $collector, ['flush_interval_seconds' => 5]);

        // First flush: connection has cumulative 1000 in / 5000 out.
        $registry->openConnection('0-1', 'stream', 'user-1', '9.9.9.9', null, 'media-1', 1000);
        $registry->touchConnection('0-1', 1000, 5000, 1004);
        $service->flush(1, 1005);

        $first = $this->queriesMatching('INSERT INTO metrics_connections');
        $this->assertCount(1, $first);
        // bytes_in_rate (index 9) and bytes_out_rate (index 10) are 0 on the
        // first flush because there is no previous sample to diff against.
        $this->assertSame(0, $first[0]['params'][9]);
        $this->assertSame(0, $first[0]['params'][10]);
        // Timestamps are epoch seconds through FROM_UNIXTIME, not process strings.
        $this->assertStringContainsString('FROM_UNIXTIME(?), FROM_UNIXTIME(?))', $first[0]['sql']);
        $this->assertSame(1000, $first[0]['params'][11]); // opened_at
        $this->assertSame(1004, $first[0]['params'][12]); // last_seen_at

        // Second flush 5s later: cumulative grew by 2500 in / 10000 out.
        $this->queries = [];
        $registry->touchConnection('0-1', 3500, 15000, 1009);
        $service->flush(1, 1010);

        $second = $this->queriesMatching('INSERT INTO metrics_connections');
        $this->assertCount(1, $second);
        // rate = delta / flush_interval = 2500/5 = 500 in, 10000/5 = 2000 out.
        $this->assertSame(500, $second[0]['params'][9]);
        $this->assertSame(2000, $second[0]['params'][10]);
        // Cumulative totals themselves are the latest values.
        $this->assertSame(3500, $second[0]['params'][7]); // bytes_in
        $this->assertSame(15000, $second[0]['params'][8]); // bytes_out
    }

    public function test_multiple_live_connections_ride_one_batched_statement(): void
    {
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);
        $db        = $this->mockConnection();
        $service   = $this->service($db, $collector);

        $registry->openConnection('0-1', 'http', null, null, null, null, 1000);
        $registry->touchConnection('0-1', 1000, 5000, 1004);
        $registry->openConnection('0-2', 'websocket', null, null, null, null, 1001);
        $registry->touchConnection('0-2', 10, 20, 1004);
        $service->flush(1, 1005);

        $conn = $this->queriesMatching('INSERT INTO metrics_connections');
        $this->assertCount(1, $conn, 'Two live connections must share ONE upsert per tick.');
        $this->assertCount(26, $conn[0]['params']); // 13 columns x 2 rows
        $this->assertSame('0-1', $conn[0]['params'][0]);
        $this->assertSame('0-2', $conn[0]['params'][13]);
        // Fresh baselines for both rows.
        $this->assertSame(0, $conn[0]['params'][9]);
        $this->assertSame(0, $conn[0]['params'][10]);
        $this->assertSame(0, $conn[0]['params'][22]);
        $this->assertSame(0, $conn[0]['params'][23]);

        // Next tick: both rows update through the same statement with deltas.
        $this->queries = [];
        $registry->touchConnection('0-1', 3500, 15000, 1009);
        $registry->touchConnection('0-2', 1010, 20, 1009);
        $service->flush(1, 1010);

        $conn = $this->queriesMatching('INSERT INTO metrics_connections');
        $this->assertCount(1, $conn);
        $this->assertCount(26, $conn[0]['params']);
        $this->assertSame(500, $conn[0]['params'][9]);    // (3500-1000)/5
        $this->assertSame(2000, $conn[0]['params'][10]);  // (15000-5000)/5
        $this->assertSame(200, $conn[0]['params'][22]);   // (1010-10)/5
        $this->assertSame(0, $conn[0]['params'][23]);     // out unchanged
    }

    public function test_connection_rate_never_negative(): void
    {
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);
        $db        = $this->mockConnection();
        $service   = $this->service($db, $collector);

        $registry->openConnection('0-1', 'http', null, null, null, null, 1000);
        $registry->touchConnection('0-1', 5000, 5000, 1004);
        $service->flush(1, 1005);

        // A counter reset (lower cumulative) must clamp the rate to >= 0.
        $this->queries = [];
        $registry->touchConnection('0-1', 10, 10, 1009);
        $service->flush(1, 1010);

        $conn = $this->queriesMatching('INSERT INTO metrics_connections');
        $this->assertGreaterThanOrEqual(0, $conn[0]['params'][9]);
        $this->assertGreaterThanOrEqual(0, $conn[0]['params'][10]);
    }

    public function test_prune_emits_three_deletes_with_db_clock_cutoffs(): void
    {
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);
        $db        = $this->mockConnection();
        $service   = $this->service($db, $collector, [
            'retention_days'         => 7,
            'connection_ttl_seconds' => 15,
        ]);

        $now = 1_000_000;
        $service->prune($now);

        $connDeletes = $this->queriesMatching('DELETE FROM metrics_connections');
        $rollupDeletes = $this->queriesMatching('DELETE FROM metrics_rollup');
        $routeDeletes = $this->queriesMatching('DELETE FROM metrics_route_rollup');

        $this->assertCount(1, $connDeletes);
        $this->assertCount(1, $rollupDeletes);
        $this->assertCount(1, $routeDeletes);

        // DB-clock law (S-metadata-11): cutoffs are DATE_SUB(NOW(), ...) with the
        // interval bound as a number of seconds/days — never a process-TZ string.
        $this->assertStringContainsString('DATE_SUB(NOW(), INTERVAL ? SECOND)', $connDeletes[0]['sql']);
        $this->assertStringContainsString('DATE_SUB(NOW(), INTERVAL ? DAY)', $rollupDeletes[0]['sql']);
        $this->assertStringContainsString('DATE_SUB(NOW(), INTERVAL ? DAY)', $routeDeletes[0]['sql']);
        $this->assertSame(15, $connDeletes[0]['params'][0]);
        $this->assertSame(7, $rollupDeletes[0]['params'][0]);
        $this->assertSame(7, $routeDeletes[0]['params'][0]);
    }

    public function test_prune_is_throttled_across_flushes(): void
    {
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);
        $db        = $this->mockConnection();
        // flush_interval 5 => ticksPerMinute = round(60/5) = 12: prune fires on
        // the 12th flush, not before.
        $service   = $this->service($db, $collector, ['flush_interval_seconds' => 5]);

        for ($i = 1; $i <= 11; $i++) {
            $service->flush(1, 1000 + $i);
        }
        $this->assertCount(0, $this->queriesMatching('DELETE FROM metrics_rollup'));

        $service->flush(1, 1012); // 12th flush
        $this->assertCount(1, $this->queriesMatching('DELETE FROM metrics_rollup'));
    }

    public function test_flush_forgets_rate_state_for_departed_connections(): void
    {
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);
        $db        = $this->mockConnection();
        $service   = $this->service($db, $collector);

        $registry->openConnection('0-1', 'http', null, null, null, null, 1000);
        $registry->touchConnection('0-1', 100, 100, 1004);
        $service->flush(1, 1005);

        // Connection closes -> next flush snapshots no connections, so the
        // batched metrics_connections upsert is skipped entirely and the tracked
        // rate state is pruned (no unbounded growth in the resident worker).
        $registry->closeConnection('0-1');
        $this->queries = [];
        $service->flush(1, 1010);

        $this->assertCount(0, $this->queriesMatching('INSERT INTO metrics_connections'));

        // Re-opening the SAME id starts a fresh rate baseline (rate 0 again),
        // proving the previous-bytes entry was forgotten.
        $registry->openConnection('0-1', 'http', null, null, null, null, 1015);
        $registry->touchConnection('0-1', 100, 100, 1016);
        $this->queries = [];
        $service->flush(1, 1017);

        $conn = $this->queriesMatching('INSERT INTO metrics_connections');
        $this->assertCount(1, $conn);
        $this->assertSame(0, $conn[0]['params'][9]);
        $this->assertSame(0, $conn[0]['params'][10]);
    }

    public function test_flush_prunes_stale_in_memory_connections_on_prune_tick(): void
    {
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);
        $service   = $this->service($this->mockConnection(), $collector); // ttl 15, flush 5

        // 'idle' last touched at 1000; 'live' touched at 1990.
        $registry->openConnection('idle', 'websocket', null, null, null, null, 1000);
        $registry->touchConnection('idle', 500, 500, 1000);
        $registry->openConnection('live', 'websocket', null, null, null, null, 1990);
        $registry->touchConnection('live', 500, 500, 1990);

        // flush_interval 5 => prune fires on the 12th flush. now=2000 => cutoff 1985.
        // 'idle' (last_seen 1000 < 1985) is evicted from the in-RAM map; 'live'
        // (last_seen 1990) survives — this is what bounds worker memory now that the
        // WS close hook leaves a final touch instead of an immediate delete.
        for ($i = 0; $i < 12; $i++) {
            $service->flush(10000, 2000);
        }

        $snap = $registry->snapshotConnections();
        $this->assertArrayNotHasKey('idle', $snap, 'Idle connection past TTL is pruned from the registry.');
        $this->assertArrayHasKey('live', $snap, 'A recently-touched connection is retained.');
    }

    public function test_failed_write_restores_drained_rollups_for_retry(): void
    {
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);
        $registry->recordRequest('GET', '/a', 200, 5.0, 10, 20, 1000);
        $registry->recordRequest('GET', '/a', 500, 600.0, 1, 2, 1000);

        $state = new \stdClass();
        $state->fail = true;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, array $bindings = []) use ($state): array {
                if ($state->fail) {
                    throw new \RuntimeException('db down');
                }
                $this->queries[] = ['sql' => $sql, 'params' => $bindings];
                return [];
            }
        );
        $svc = $this->service($db, $collector);

        try {
            $svc->flush(3, 1000);
            $this->fail('flush must rethrow so the timer barrier can log');
        } catch (\RuntimeException $e) {
            $this->assertSame('db down', $e->getMessage());
        }

        $state->fail = false;
        $svc->flush(3, 1005);

        $overall = $this->queriesMatching('INSERT INTO metrics_rollup');
        $this->assertCount(1, $overall);
        $this->assertSame(2, $overall[0]['params'][2]);   // request_count survived
        $this->assertSame(1, $overall[0]['params'][3]);   // error_count
        $this->assertSame(605, $overall[0]['params'][4]);
        $this->assertSame(600, $overall[0]['params'][5]);
        $this->assertSame(1, $overall[0]['params'][8]);   // h_le_10
        $this->assertCount(1, $this->queriesMatching('INSERT INTO metrics_route_rollup'));
    }

    public function test_route_failure_does_not_redeliver_written_overall_rows(): void
    {
        $registry  = new MetricsRegistry(10);
        $collector = new MetricsCollector($registry, true);
        $registry->recordRequest('GET', '/a', 200, 5.0, 0, 0, 1000);

        $state = new \stdClass();
        $state->failRoutes = true;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, array $bindings = []) use ($state): array {
                if ($state->failRoutes && str_contains($sql, 'metrics_route_rollup')) {
                    throw new \RuntimeException('route write failed');
                }
                $this->queries[] = ['sql' => $sql, 'params' => $bindings];
                return [];
            }
        );
        $svc = $this->service($db, $collector);

        try {
            $svc->flush(3, 1000);
            $this->fail('expected rethrow');
        } catch (\RuntimeException) {
        }
        $state->failRoutes = false;
        $svc->flush(3, 1005);

        $this->assertCount(1, $this->queriesMatching('INSERT INTO metrics_rollup'));
        $this->assertCount(1, $this->queriesMatching('INSERT INTO metrics_route_rollup'));
    }

    /**
     * Drift law for the production SQL text: under the `AS new_row` upsert
     * protocol every existing-row reference in the ON DUPLICATE KEY UPDATE
     * section must be qualified with the target table name. Bare names are
     * ambiguous to MySQL (SQLSTATE[23000] 1052 "Column 'request_count' in
     * field list is ambiguous") - the live production failure this cure
     * removed. Pinned per statement so neither the SQL nor the docblock law
     * can regress to the broken shape unnoticed.
     */
    public function test_on_duplicate_key_update_existing_row_references_are_table_qualified(): void
    {
        $src = \file_get_contents(\dirname(__DIR__, 4) . '/src/Stats/Metrics/MetricsFlushService.php');
        $this->assertIsString($src);

        // The class docblock must state the qualified law, never the broken form.
        $this->assertStringContainsString('col = <table>.col + new_row.col', $src);
        $this->assertStringNotContainsString('ON DUPLICATE KEY UPDATE col = col + new_row.col', $src);

        $rollup = $this->onDuplicateRegion($src, 'metrics_rollup');
        $this->assertStringContainsString(
            'GREATEST(metrics_rollup.duration_ms_max, new_row.duration_ms_max)',
            $rollup
        );
        $this->assertStringNotContainsString('GREATEST(duration_ms_max,', $rollup);

        $routes = $this->onDuplicateRegion($src, 'metrics_route_rollup');
        $this->assertStringContainsString(
            'GREATEST(metrics_route_rollup.duration_ms_max, new_row.duration_ms_max)',
            $routes
        );
        $this->assertStringNotContainsString('GREATEST(duration_ms_max,', $routes);

        foreach (['request_count', 'error_count', 'duration_ms_sum'] as $column) {
            $this->assertQualified($rollup, 'metrics_rollup', $column);
            $this->assertQualified($routes, 'metrics_route_rollup', $column);
        }
        $accumulatorColumns = [
            'bytes_in', 'bytes_out', 'h_le_10', 'h_le_50', 'h_le_100', 'h_le_250',
            'h_le_500', 'h_le_1000', 'h_le_2500', 'h_le_5000', 'h_gt_5000',
        ];
        foreach ($accumulatorColumns as $column) {
            $this->assertQualified($rollup, 'metrics_rollup', $column);
        }

        // The connections upsert is pure assignment (col = new_row.col): it has
        // no existing-row reference at all, so it needs no qualification - and
        // must not silently grow accumulation semantics (would re-open 1052).
        $connections = $this->onDuplicateRegion($src, 'metrics_connections');
        $this->assertStringNotContainsString(' + new_row.', $connections);
    }

    /**
     * The column may only be incremented through its table-qualified name.
     */
    private function assertQualified(string $region, string $table, string $column): void
    {
        $this->assertStringContainsString(
            $table . '.' . $column . ' + new_row.' . $column,
            $region,
            'existing-row accumulation for ' . $column . ' must name ' . $table . ' explicitly'
        );
        $this->assertStringNotContainsString(
            '= ' . $column . ' + new_row.' . $column,
            $region,
            'bare (ambiguous) existing-row reference for ' . $column . ' must not return'
        );
    }

    /**
     * Extract the ON DUPLICATE KEY UPDATE section of one upsert statement,
     * from its anchor to the closing quote of the SQL literal.
     */
    private function onDuplicateRegion(string $src, string $table): string
    {
        $insert = \strpos($src, 'INSERT INTO ' . $table);
        if (!\is_int($insert)) {
            $this->fail('missing INSERT anchor for ' . $table);
        }
        $update = \strpos($src, 'ON DUPLICATE KEY UPDATE', $insert);
        if (!\is_int($update)) {
            $this->fail('missing ON DUPLICATE KEY UPDATE section for ' . $table);
        }
        $end = \strpos($src, '"),', $update);
        if (!\is_int($end)) {
            $this->fail('unterminated SQL literal for ' . $table);
        }

        return \substr($src, $update, $end - $update);
    }
}
