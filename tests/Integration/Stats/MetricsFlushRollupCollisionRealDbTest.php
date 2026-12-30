<?php

/**
 * Phlix media server component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Integration\Stats;

use Phlix\Common\Database\MigrationRunner;
use Phlix\Stats\Metrics\MetricsCollector;
use Phlix\Stats\Metrics\MetricsFlushService;
use Phlix\Stats\Metrics\MetricsRegistry;
use Phlix\Tests\Support\Database\UsesScratchDatabase;
use PHPUnit\Framework\TestCase;
use Throwable;
use Workerman\MySQL\Connection;

/**
 * EXEC-1052 — real-MySQL proof for the live production bug: metrics flush died
 * on every duplicate-key collision with
 * `SQLSTATE[23000]: Integrity constraint violation: 1052 Column 'request_count'
 * in field list is ambiguous`.
 *
 * ## Why the mocked suite stayed green and production burned
 *
 * The rollup UPSERTs wrote their existing-row side UNQUALIFIED
 * (`request_count = request_count + new_row.request_count`). Under the row
 * alias `AS new_row`, the bare name matches both the target column and the
 * new-row column, and MySQL 8 rejects it with 1052 at name resolution. The
 * mocked unit suite never parses SQL, and no real-DB metrics test executed the
 * flush WRITE path before deploy, so the clause that carried the bug never met
 * a server until hub.phlix ran the flush timer. This file forces the
 * statement onto a real server: the production flush code path run twice
 * against the same (bucket_started_at, worker_id), plus a grammar witness of
 * the rejected parent shape.
 *
 * ## Proof branches
 *
 *   | statement shape                     | real MySQL 8 outcome               |
 *   |-------------------------------------|------------------------------------|
 *   | bare existing-row ref (parent shape)| 1052 at name resolution — on EVERY execution, empty table included |
 *   | table-qualified ref (cured shape)   | INSERT, then accumulation (sum, GREATEST max) on collision |
 *
 * ⚠ Mechanism correction against the original triage note: the 1052 is NOT
 * limited to the duplicate-key branch — MySQL 8 resolves the UPDATE-side
 * column references at analyze time, so the parent statement threw on the very
 * FIRST flush tick after deploy (matching the repeating production log). CI
 * and dev stayed green because nothing there ever EXECUTED the flush UPSERTs
 * against a real server: the unit suite mocks the Connection and the only
 * real-DB metrics test (MetricsReadQueriesTest) exercises reads, not writes.
 *
 * All destructive proofs run in a throwaway `phlix_exec1052_*` database built
 * from the REAL migration 046 file (UsesScratchDatabase idiom), dropped in
 * tearDown.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */
final class MetricsFlushRollupCollisionRealDbTest extends TestCase
{
    use UsesScratchDatabase;

    /** Lane survival token (EXEC-1052). Code-resident by design; never prose. */
    public const string SURVIVAL_TOKEN = 'EXEC1052METRICSQ9K4';

    private const MIGRATION_046 = '046_metrics_schema.sql';

    /** Collision worker id, high SMALLINT so it never aliases a real worker (0..N). */
    private const WORKER = 30001;

    /** Worker id owned exclusively by the bare-shape witness statement. */
    private const WITNESS_WORKER = 30002;

    /** Fixed epoch second: bucketFor(1000) with bucketSeconds=10 is 1000 exactly. */
    private const BUCKET_TS = 1000;

    /**
     * The parent-shape metrics_rollup UPSERT, byte-for-byte as it stood in
     * src/Stats/Metrics/MetricsFlushService.php before the EXEC-1052 cure
     * (single-row materialisation of the multi-`VALUES` template). This is a
     * HISTORICAL WITNESS constant: it must keep its AMBIGUOUS bare
     * existing-row references so the test proves real MySQL 8 rejects them.
     * Do not "fix" this string — the source already carries the cure; a
     * qualified copy here would make the witness vacuous.
     */
    private const PARENT_BARE_SHAPE = <<<'SQL'
INSERT INTO metrics_rollup
 (bucket_started_at, worker_id, request_count, error_count,
  duration_ms_sum, duration_ms_max, bytes_in, bytes_out,
  h_le_10, h_le_50, h_le_100, h_le_250, h_le_500,
  h_le_1000, h_le_2500, h_le_5000, h_gt_5000)
 VALUES (FROM_UNIXTIME(?), ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
  AS new_row
 ON DUPLICATE KEY UPDATE
     request_count   = request_count + new_row.request_count,
     error_count     = error_count + new_row.error_count,
     duration_ms_sum = duration_ms_sum + new_row.duration_ms_sum,
     duration_ms_max = GREATEST(duration_ms_max, new_row.duration_ms_max)
SQL;

    /** The live scratch connection opened by setUp via UsesScratchDatabase. */
    private function db(): Connection
    {
        if ($this->db === null) {
            $this->fail('scratch database is not open');
        }

        return $this->db;
    }

    /** @return array<int, array<string, mixed>> */
    private function rows(string $sql, array $params = []): array
    {
        $result = $this->db()->query($sql, $params);
        $this->assertIsArray($result, 'expected a row set from: ' . $sql);

        return $result;
    }

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $scratch = $this->openScratchDatabase(
            'skipping the metrics-flush 1052 collision proof. Runs in CI.',
            'exec1052'
        );

        $dir = $this->scratchFixDir('fix', [self::MIGRATION_046]);
        $runner = new MigrationRunner(static fn(): Connection => $scratch, $dir);

        /**
         * @var array{
         *     applied: list<string>,
         *     notes: list<array{message: string, statement: string|null}>,
         *     errors: list<string>,
         *     skipped_count: int
         *} $result
         */
        $result = $runner->run();

        $this->assertSame([], $result['errors'], 'migration 046 must apply clean into the scratch db');
        $this->assertSame(MigrationRunner::EXIT_SUCCESS, MigrationRunner::exitCodeFor($result));
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->cleanupScratchDatabase();

        parent::tearDown();
    }

    /**
     * Drive one worker tick through the production flush path for a registry.
     */
    private function flushTick(MetricsRegistry $registry): void
    {
        $collector = new MetricsCollector($registry, true);
        $service = new MetricsFlushService($this->db(), $collector, [
            'retention_days'         => 7,
            'connection_ttl_seconds' => 15,
            'flush_interval_seconds' => 5,
        ]);

        $service->flush(self::WORKER, self::BUCKET_TS);
    }

    /**
     * The regression this file exists for: two production flushes landing on
     * the same (bucket, worker) must ACCUMULATE, not die with 1052. At the
     * parent shape the second flushTick() throws exactly the production error.
     */
    public function testRepeatedFlushOnSameBucketAndWorkerAccumulatesOverallRollup(): void
    {
        $first = new MetricsRegistry(10);
        $first->recordRequest('GET', '/a', 200, 5.0, 100, 900, self::BUCKET_TS);
        $first->recordRequest('GET', '/a', 500, 600.0, 50, 50, self::BUCKET_TS);
        $this->flushTick($first);

        $second = new MetricsRegistry(10);
        $second->recordRequest('GET', '/b', 200, 60.0, 10, 5, self::BUCKET_TS);
        $this->flushTick($second);

        $rows = $this->rows(
            'SELECT request_count, error_count, duration_ms_sum, duration_ms_max,
                    bytes_in, bytes_out, h_le_10, h_le_50, h_le_100, h_le_1000
             FROM metrics_rollup
             WHERE bucket_started_at = FROM_UNIXTIME(?) AND worker_id = ?',
            [self::BUCKET_TS, self::WORKER]
        );

        $this->assertCount(1, $rows, 'both ticks must land in the ONE bucket row');
        $row = $rows[0];

        // Accumulation law: additive columns sum; the max rides GREATEST and
        // must keep 600 (the earlier, larger value), never clobber with 60.
        $this->assertSame(3, (int) $row['request_count']);
        $this->assertSame(1, (int) $row['error_count']);
        $this->assertSame(665, (int) $row['duration_ms_sum']);
        $this->assertSame(600, (int) $row['duration_ms_max']);
        $this->assertSame(160, (int) $row['bytes_in']);
        $this->assertSame(955, (int) $row['bytes_out']);
        $this->assertSame(1, (int) $row['h_le_10']);
        $this->assertSame(0, (int) $row['h_le_50']);
        $this->assertSame(1, (int) $row['h_le_100']);
        $this->assertSame(1, (int) $row['h_le_1000']);
    }

    /**
     * Same proof for the per-route table: its PK is
     * (bucket, worker, method, route), so a repeat route tick is the
     * production collision path for metrics_route_rollup's UPSERT too.
     */
    public function testRepeatedFlushOnSameBucketWorkerAndRouteAccumulatesRouteRollup(): void
    {
        $first = new MetricsRegistry(10);
        $first->recordRequest('GET', '/a', 200, 5.0, 100, 900, self::BUCKET_TS);
        $first->recordRequest('GET', '/a', 500, 600.0, 50, 50, self::BUCKET_TS);
        $this->flushTick($first);

        $second = new MetricsRegistry(10);
        $second->recordRequest('GET', '/a', 200, 60.0, 10, 5, self::BUCKET_TS);
        $this->flushTick($second);

        $rows = $this->rows(
            'SELECT request_count, error_count, duration_ms_sum, duration_ms_max
             FROM metrics_route_rollup
             WHERE bucket_started_at = FROM_UNIXTIME(?) AND worker_id = ?
               AND method = ? AND route = ?',
            [self::BUCKET_TS, self::WORKER, 'GET', '/a']
        );

        $this->assertCount(1, $rows, 'both ticks must land in the ONE route row');
        $row = $rows[0];

        $this->assertSame(3, (int) $row['request_count']);
        $this->assertSame(1, (int) $row['error_count']);
        $this->assertSame(665, (int) $row['duration_ms_sum']);
        $this->assertSame(600, (int) $row['duration_ms_max']);
    }

    /**
     * Root-cause witness (green before AND after the cure): the parent-shape
     * statement with BARE existing-row references is rejected by real MySQL 8
     * at NAME RESOLUTION — on an empty table, no collision needed — and the
     * refusal writes nothing. The qualified copy of the same grammar (the
     * other two tests in this file drive it through the production path) is
     * what the source must, and now does, emit.
     */
    public function testUnqualifiedExistingRowReferenceIsRejectedAtNameResolution(): void
    {
        $params = [self::BUCKET_TS, self::WITNESS_WORKER, 1, 0, 10, 10, 1, 1, 1, 0, 0, 0, 0, 0, 0, 0, 0];

        $failure = null;
        try {
            $this->db()->query(self::PARENT_BARE_SHAPE, $params);
        } catch (Throwable $e) {
            $failure = $e->getMessage();
        }

        $this->assertNotNull(
            $failure,
            'the bare parent shape MUST be rejected by real MySQL 8 — even against an empty table'
        );
        $this->assertStringContainsString('1052', $failure);
        $this->assertStringContainsString('request_count', $failure);
        $this->assertStringContainsString('ambiguous', $failure);

        // The refusal is total: the analyze-time error wrote no row at all —
        // this is why production logged a repeating failure with every flush
        // silently losing its tick's rollups (rethrown through restoreRollups).
        $counts = $this->rows(
            'SELECT request_count FROM metrics_rollup
             WHERE bucket_started_at = FROM_UNIXTIME(?) AND worker_id = ?',
            [self::BUCKET_TS, self::WITNESS_WORKER]
        );
        $this->assertSame([], $counts, 'a name-resolution refusal must leave no row behind');
    }
}
