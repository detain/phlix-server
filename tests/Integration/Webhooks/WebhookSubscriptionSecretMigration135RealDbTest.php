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
 * S-server-plugins-15 (acceptance 3) — the REAL-MySQL guard for migration 135:
 * the `secret` column on webhook_subscriptions, its minted-value backfill, and
 * the legacy webhooks.is_active index.
 *
 * The scratch database is built from the production migration files in the
 * order a live instance would have seen them (018, 066, 133, 134 in setUp;
 * 135 per test), so BOTH shapes are proven: the migrated path (pre-existing
 * subscription rows with no secret column at all) and the replay path (the
 * file running again over an already-migrated schema — the estate idempotency
 * law the 134 header documents). Mirrors the S-server-plugins-10 batch-id
 * guard's runner-over-fixDir pattern deliberately.
 */
final class WebhookSubscriptionSecretMigration135RealDbTest extends TestCase
{
    use UsesScratchDatabase;

    private const MIGRATION_018 = '018_webhooks.sql';
    private const MIGRATION_066 = '066_webhook_events.sql';
    private const MIGRATION_133 = '133_webhook_next_retry_default.sql';
    private const MIGRATION_134 = '134_webhook_logs_fk.sql';
    private const MIGRATION_135 = '135_webhook_subscription_secret.sql';

    /**
     * Fix-dir label uniquifier for in-test migration calls (per-test instance).
     */
    private int $migrationRuns = 0;

    /**
     * @var list<array{
     *     applied: list<string>,
     *     notes: list<array{message: string, statement: string|null}>,
     *     errors: list<string>,
     *     skipped_count: int
     *}>
     */
    private array $migrationResults = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->openScratchDatabase(
            'skipping the webhook subscription-secret migration proof. Runs in CI.',
            'sp15'
        );

        // The chain a live server would have accumulated BEFORE 135 lands.
        $this->migrationResults[] = $this->runMigrationFile(self::MIGRATION_018);
        $this->migrationResults[] = $this->runMigrationFile(self::MIGRATION_066);
        $this->migrationResults[] = $this->runMigrationFile(self::MIGRATION_133);
        $this->migrationResults[] = $this->runMigrationFile(self::MIGRATION_134);
        foreach ($this->migrationResults as $result) {
            $this->assertSame([], $result['errors'], 'the pre-135 migration chain must apply cleanly');
        }
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->cleanupScratchDatabase();

        parent::tearDown();
    }

    public function testMigrationAddsTheNullableVarchar255SecretColumn(): void
    {
        $this->assertSame([], $this->runMigrationFile(self::MIGRATION_135)['errors']);

        $columns = $this->requireDb()->query("SHOW COLUMNS FROM webhook_subscriptions LIKE 'secret'");
        $this->assertIsArray($columns);
        $this->assertCount(1, $columns, 'exactly one secret column after apply');
        $this->assertStringContainsString('varchar(255)', strtolower((string) $columns[0]['Type']));
        $this->assertSame(
            'YES',
            strtoupper((string) $columns[0]['Null']),
            'the column starts nullable — backfill then fills it'
        );
    }

    public function testBackfillMintsUniqueHexSecretsForPreExistingSubscriptions(): void
    {
        $db = $this->requireDb();
        // Seeded BEFORE 135: the pre-column schema had no `secret` at all,
        // which is exactly the state the backfill must repair.
        $this->seedSubscription($db, 'http://192.0.2.15/hook-a');
        $this->seedSubscription($db, 'http://192.0.2.15/hook-b');
        $this->seedSubscription($db, 'http://192.0.2.15/hook-c');

        $this->assertSame([], $this->runMigrationFile(self::MIGRATION_135)['errors']);

        $rows = $db->query(
            'SELECT url, secret, is_active FROM webhook_subscriptions ORDER BY id ASC'
        );
        $this->assertIsArray($rows);
        $this->assertCount(3, $rows);

        $secrets = [];
        foreach ($rows as $row) {
            $secret = (string) $row['secret'];
            $this->assertMatchesRegularExpression(
                '/^[0-9a-f]{64}$/',
                $secret,
                'every pre-existing subscription leaves the migration with a minted 64-hex secret — ' .
                'no row may remain NULL or the service would refuse it as unsigned'
            );
            $secrets[] = $secret;
            $this->assertTrue((bool) $row['is_active'], 'the backfill must not disturb subscription state');
        }
        $this->assertCount(3, array_unique($secrets), 'minted secrets are row-unique, not one shared value');
    }

    public function testExistingSecretsSurviveAndReplayStaysIdempotent(): void
    {
        $db = $this->requireDb();
        $this->seedSubscription($db, 'http://192.0.2.16/hook');

        $this->assertSame([], $this->runMigrationFile(self::MIGRATION_135)['errors']);

        $before = $db->query('SELECT id, secret FROM webhook_subscriptions ORDER BY id ASC');
        $this->assertIsArray($before);
        $minted = (string) $before[0]['secret'];

        // Replay the whole file twice more — the guarded legs must no-op and
        // the backfill must not rotate already-minted secrets. (assertCount
        // over the errors list: identical to assertSame([]) in strictness,
        // but it does not chain phpstan's expression narrowing across the
        // repeated runner calls.)
        $replayFirst = $this->runMigrationFile(self::MIGRATION_135);
        $this->assertCount(0, $replayFirst['errors'], 'first replay must complete without errors');
        $replaySecond = $this->runMigrationFile(self::MIGRATION_135);
        $this->assertCount(0, $replaySecond['errors'], 'second replay must complete without errors');

        $after = $db->query('SELECT secret FROM webhook_subscriptions ORDER BY id ASC');
        $this->assertIsArray($after);
        $this->assertSame(
            $minted,
            (string) $after[0]['secret'],
            'replay never re-mints an existing secret — rotating signing keys on every deploy ' .
            'would silently break every receiver mid-flight'
        );

        $dupes = $db->query(
            'SELECT COUNT(*) AS c FROM information_schema.COLUMNS ' .
            "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'webhook_subscriptions' AND COLUMN_NAME = 'secret'"
        );
        $this->assertIsArray($dupes);
        $this->assertSame(1, (int) $dupes[0]['c'], 'the guarded ALTER must not double-add the column');
    }

    public function testLegacyWebhooksTableGetsTheIsActiveIndex(): void
    {
        $this->assertSame([], $this->runMigrationFile(self::MIGRATION_135)['errors']);

        $stats = $this->requireDb()->query(
            'SELECT COUNT(*) AS c FROM information_schema.STATISTICS ' .
            "WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'webhooks' AND INDEX_NAME = 'idx_webhooks_active'"
        );
        $this->assertIsArray($stats);
        $this->assertSame(
            1,
            (int) $stats[0]['c'],
            'the surviving legacy webhooks table gets its is_active scan index (finding -033 carry-over)'
        );

        // Replay must not attempt a duplicate index (MySQL would raise 1061
        // unguarded — the INFORMATION_SCHEMA guard is load-bearing).
        $replay = $this->runMigrationFile(self::MIGRATION_135);
        $this->assertCount(0, $replay['errors'], 'replay must not raise a duplicate-index error');
    }

    public function testServiceStillReadsTheColumnThisMigrationCreates(): void
    {
        $source = file_get_contents(dirname(__DIR__, 3) . '/src/Webhooks/WebhookService.php');
        $this->assertIsString($source, 'the service source must be readable for the shape pin');

        $this->assertStringContainsString(
            'SELECT secret FROM webhook_subscriptions',
            $source,
            'the service-path secret lookup changed shape — update this migration proof with it (deliberate pin)'
        );
        $this->assertStringContainsString(
            'INSERT INTO webhook_subscriptions (url, events, secret, is_active, created_at, updated_at) ',
            $source,
            'createSubscription changed its column list — the 135 column it depends on must stay in sync'
        );
    }

    private function seedSubscription(Connection $db, string $url): void
    {
        $db->query(
            'INSERT INTO webhook_subscriptions (url, events, is_active) VALUES (?, ?, TRUE)',
            [$url, '["media.*"]']
        );
    }

    private function requireDb(): Connection
    {
        $this->assertNotNull($this->db, 'scratch database must be open');

        return $this->db;
    }

    /**
     * Run ONE real migration file through the production runner over a
     * single-file fixDir (mirrors the plugins-10 batch-id guard).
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
