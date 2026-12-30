<?php

/**
 * Phlix media server component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Integration\Webhooks;

use Phlix\Common\Database\MigrationRunner;
use Phlix\Tests\Support\Database\UsesScratchDatabase;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

/**
 * S-server-plugins-10 r1 (MAJOR-1) — the REAL-MySQL guard for the id-derivation
 * claim in {@see \Phlix\Webhooks\WebhookService::insertDeliveryBatch()}.
 *
 * Round-0 cited a phantom test name for this claim; the round-1 review
 * convicted it (estate law: a cited-but-nonexistent guard is worse than none).
 * This file IS the guard: a throwaway scratch database is built from the
 * production migration files (066 creates the webhook tables, 133 applies the
 * durability widening), then the exact batch statement shape the service
 * executes — one multi-VALUES INSERT with N known-count rows — runs against
 * real MySQL, and the allocated ids must be lastInsertId()..+N-1 with no
 * gaps. The unit suite only pins the statement shape; this proves the
 * allocation doctrine the offset arithmetic rests on.
 *
 * Secondary legs carried here because the scratch DB is already built:
 * - migration 133's DEFAULT CURRENT_TIMESTAMP(6) lands on real MySQL, so a
 *   batch INSERT that omits `next_retry_at` is due-at-birth (finding -007);
 * - the status ENUM carries the 'processing' member after the MODIFY
 *   (finding -008's claim state must exist before the code that writes it);
 * - the service source still contains the statement shape this test copies,
 *   so a future SQL edit reddens this file instead of silently stranding the
 *   proof on a dead shape (the copy is deliberate: running the real private
 *   method would drag HTTP delivery into the schema proof).
 */
final class WebhookDeliveryBatchIdSequenceRealDbTest extends TestCase
{
    use UsesScratchDatabase;

    private const MIGRATION_066 = '066_webhook_events.sql';

    private const MIGRATION_133 = '133_webhook_next_retry_default.sql';

    /**
     * The batch statement shape, copied from WebhookService::insertDeliveryBatch().
     * The copy is pinned against the service source in
     * {@see testServiceStillEmitsTheStatementShapeThisTestCopies()}.
     */
    private const BATCH_INSERT_PREFIX
        = 'INSERT INTO webhook_deliveries (event_id, webhook_url, attempt, status, created_at) VALUES ';

    private const BATCH_INSERT_GROUP = "(?, ?, 1, 'pending', NOW(6))";

    /**
     * Documentation-address targets (RFC 5737 TEST-NET): never contacted —
     * this proof stops at the table, HTTP is out of scope by design.
     *
     * @var list<string>
     */
    private const URLS = [
        'http://192.0.2.11/hook',
        'http://192.0.2.12/hook',
        'http://192.0.2.13/hook',
    ];

    /**
     * Fix-dir label uniquifier for in-test migration calls (per-test instance).
     */
    private int $migrationRuns = 0;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->openScratchDatabase(
            'skipping the webhook batch-id sequence proof. Runs in CI.',
            'sp10r1'
        );

        $this->assertSame([], $this->runMigrationFile(self::MIGRATION_066)['errors']);
        $this->assertSame([], $this->runMigrationFile(self::MIGRATION_133)['errors']);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->cleanupScratchDatabase();

        parent::tearDown();
    }

    public function testThreeRowBatchAllocatesConsecutiveDeliveryIds(): void
    {
        $db = $this->requireDb();
        $eventId = $this->seedEvent($db, 'test.batch_ids_three');

        $params = [];
        foreach (self::URLS as $url) {
            $params[] = $eventId;
            $params[] = $url;
        }
        $db->query(
            self::BATCH_INSERT_PREFIX . implode(', ', array_fill(0, count(self::URLS), self::BATCH_INSERT_GROUP)),
            $params
        );

        $baseId = (int) $db->lastInsertId();
        $this->assertGreaterThan(0, $baseId, 'a real INSERT must allocate a real first id');

        $rows = $db->query(
            'SELECT id, next_retry_at FROM webhook_deliveries WHERE event_id = ? ORDER BY id ASC',
            [$eventId]
        );
        $this->assertIsArray($rows);
        $this->assertCount(3, $rows);

        $ids = array_map(static fn (array $row): int => (int) $row['id'], $rows);
        $this->assertSame(
            [$baseId, $baseId + 1, $baseId + 2],
            $ids,
            'InnoDB must allocate consecutive ids within one known-count multi-row INSERT —'
            . ' the exact assumption insertDeliveryBatch()\'s lastInsertId()+offset arithmetic makes'
        );

        foreach ($rows as $row) {
            $this->assertNotNull(
                $row['next_retry_at'],
                'migration 133: next_retry_at must default to CURRENT_TIMESTAMP(6) at insert time'
                . ' (due-at-birth), never NULL, for the batch insert that omits the column'
            );
        }

        $columns = $db->query("SHOW COLUMNS FROM webhook_deliveries LIKE 'status'");
        $this->assertIsArray($columns);
        $this->assertNotEmpty($columns);
        $this->assertStringContainsString(
            'processing',
            (string) $columns[0]['Type'],
            "migration 133 must widen the status ENUM with the 'processing' claim member"
        );
    }

    public function testSingleRowBatchAllocatesItsOwnFirstId(): void
    {
        $db = $this->requireDb();
        $eventId = $this->seedEvent($db, 'test.batch_ids_single');

        $db->query(self::BATCH_INSERT_PREFIX . self::BATCH_INSERT_GROUP, [$eventId, self::URLS[0]]);

        $baseId = (int) $db->lastInsertId();
        $rows = $db->query('SELECT id FROM webhook_deliveries WHERE event_id = ?', [$eventId]);
        $this->assertIsArray($rows);
        $this->assertCount(1, $rows);
        $this->assertSame($baseId, (int) $rows[0]['id'], 'the N=1 batch (dispatchToSubscription shape) must match too');
    }

    public function testServiceStillEmitsTheStatementShapeThisTestCopies(): void
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/src/Webhooks/WebhookService.php');
        $this->assertIsString($source, 'the service source must be readable for the shape pin');

        $this->assertStringContainsString(
            '"' . self::BATCH_INSERT_PREFIX . '"',
            $source,
            'insertDeliveryBatch changed its column list — update this test copy with it (deliberate pin)'
        );
        $this->assertStringContainsString(
            '"(?, ?, 1, \'" . WebhookDeliveryRecord::STATUS_PENDING . "\', NOW(6))"',
            $source,
            'insertDeliveryBatch changed its VALUES group — update this test copy with it (deliberate pin)'
        );
    }

    private function seedEvent(Connection $db, string $eventType): int
    {
        $db->query(
            'INSERT INTO webhook_events (event_type, payload, created_at) VALUES (?, ?, NOW(6))',
            [$eventType, '{}']
        );

        return (int) $db->lastInsertId();
    }

    private function requireDb(): Connection
    {
        $this->assertNotNull($this->db, 'scratch database must be open');

        return $this->db;
    }

    /**
     * Run ONE real migration file through the production runner over a
     * single-file fixDir (mirrors the collections S345-era scratch pattern).
     *
     * @return array{
     *     applied: list<string>,
     *     notes: list<array{message: string, statement: string|null}>,
     *     errors: list<string>,
     *     skipped_count: int
     *}
     */
    private function runMigrationFile(string $basename): array
    {
        $this->migrationRuns++;
        $fixDir = $this->scratchFixDir('fix-' . $basename . '-' . $this->migrationRuns, [$basename]);

        $db = $this->requireDb();
        $runner = new MigrationRunner(static fn (): Connection => $db, $fixDir);

        return $runner->run();
    }
}
