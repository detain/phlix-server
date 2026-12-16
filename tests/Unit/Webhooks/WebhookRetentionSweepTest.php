<?php

/**
 * Phlix media server test: Webhooks.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Webhooks;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Phlix\Config\EffectiveConfig;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Webhooks\WebhookRetentionSweep;
use RuntimeException;
use Workerman\MySQL\Connection;

/**
 * S-server-plugins-14 (finding phlix-server-plugins-009) — the webhook
 * history sweep had NO lifecycle: webhook_events and webhook_logs only ever
 * grew, with PII (user id / email / IP / UA) embedded in the stored payloads.
 *
 * The window is server-side NOW() arithmetic, so the fake clock here is the
 * SQL predicate itself: the SELECT pins below assert the sweep prunes exactly
 * `INTERVAL ? DAY` with the configured days bound, table by table, in the
 * documented order (events first — webhook_deliveries drains behind that FK
 * cascade, so it never needs — and must never get — its own predicate).
 */
class WebhookRetentionSweepTest extends TestCase
{
    /** @var list<string> */
    private array $tempConfigDirs = [];

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->tempConfigDirs as $dir) {
            @unlink($dir . '/webhooks.php');
            @rmdir($dir);
        }
        $this->tempConfigDirs = [];
        EffectiveConfig::reset();
        parent::tearDown();
    }

    public function testSweepPrunesEventsThenLogsOnTheConfiguredWindow(): void
    {
        /** @var list<array{sql: string, params: mixed}> $seen */
        $seen = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /** @param list<mixed> $params */
            function (string $sql, array $params = []) use (&$seen): mixed {
                $seen[] = ['sql' => $sql, 'params' => $params];
                if (str_contains($sql, 'FROM webhook_events')) {
                    return str_starts_with($sql, 'SELECT') ? [['id' => 1], ['id' => 2]] : 2;
                }
                if (str_contains($sql, 'FROM webhook_logs')) {
                    return str_starts_with($sql, 'SELECT') ? [['id' => 7]] : 1;
                }
                return [];
            }
        );

        $sweep = new WebhookRetentionSweep($db, $this->createMock(StructuredLogger::class));

        $this->assertSame(3, $sweep->sweepExpired(), '2 events rows + 1 log row pruned');

        $this->assertCount(4, $seen, 'one SELECT+DELETE pair per swept table, events first');

        // The retention law is DATE_SUB(NOW(), INTERVAL ? DAY) with the days
        // value BOUND (never interpolated) and the batch inline (LIMIT takes
        // no placeholder in this driver) — RetentionPrune's shape, pinned.
        $this->assertSame(
            'SELECT id FROM webhook_events WHERE created_at < DATE_SUB(NOW(), INTERVAL ? DAY) ORDER BY id LIMIT 1000',
            $seen[0]['sql'],
        );
        $this->assertSame([90], $seen[0]['params'], 'default window is 90 days (config absent)');
        $this->assertSame('DELETE FROM webhook_events WHERE id IN (?,?)', $seen[1]['sql']);
        $this->assertSame([1, 2], $seen[1]['params']);

        $this->assertSame(
            'SELECT id FROM webhook_logs WHERE triggered_at < DATE_SUB(NOW(), INTERVAL ? DAY) ORDER BY id LIMIT 1000',
            $seen[2]['sql'],
        );
        $this->assertSame([90], $seen[2]['params']);
        $this->assertSame('DELETE FROM webhook_logs WHERE id IN (?)', $seen[3]['sql']);
        $this->assertSame([7], $seen[3]['params']);

        foreach ($seen as $entry) {
            $this->assertStringNotContainsString(
                'webhook_deliveries',
                $entry['sql'],
                'deliveries drain via the 066 FK cascade behind the event rows — a direct predicate would double-sweep',
            );
            $this->assertStringNotContainsString(
                'webhook_subscriptions',
                $entry['sql'],
                'subscriptions are operator config, not history — never pruned',
            );
            $this->assertStringNotContainsString(
                'DELETE FROM webhooks',
                $entry['sql'],
                'the registry itself is never retention-pruned',
            );
        }
    }

    public function testSweepConvergesAtThePerTableBatchCap(): void
    {
        /** @var list<array{sql: string, params: mixed}> $seen */
        $seen = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /** @param list<mixed> $params */
            function (string $sql, array $params = []) use (&$seen): mixed {
                $seen[] = ['sql' => $sql, 'params' => $params];
                if (str_starts_with($sql, 'SELECT')) {
                    // A table that never empties: every page is a FULL batch,
                    // so only the max-batches bound can stop the loop.
                    return array_map(
                        static fn (int $i): array => ['id' => $i],
                        range(1, 1000),
                    );
                }
                return 1000;
            }
        );

        $sweep = new WebhookRetentionSweep($db, $this->createMock(StructuredLogger::class));
        $deleted = $sweep->sweepExpired();

        // 20 rounds × (SELECT + DELETE) × 2 tables — one sweep can never
        // out-run its bound no matter how bloated the table became.
        $this->assertCount(80, $seen);
        $this->assertSame(40_000, $deleted, 'one sweep drains at most cap×batch×tables rows');
    }

    public function testSweepFailurePropagatesToTheSeatsFailSafe(): void
    {
        // HARD posture (mirrors the stats exemplar): the sweep itself never
        // swallows — containment lives at WebhookRetrySweeperWorker's failSafe
        // catch, which keeps this class's return count honest on the happy
        // path and lets the next hourly tick retry after a hiccup.
        $db = $this->createMock(Connection::class);
        $db->method('query')->willThrowException(new RuntimeException('db down mid-sweep'));

        $sweep = new WebhookRetentionSweep($db, $this->createMock(StructuredLogger::class));

        $this->expectException(RuntimeException::class);
        $sweep->sweepExpired();
    }

    /**
     * The fail-safe coercion table: a config typo can NEVER become
     * mass-deletion — anything unreadable, sub-1 or absent lands on the
     * default, and absurd windows are clamped rather than trusted.
     */
    public function testRetentionDaysCoercionTable(): void
    {
        $cases = [
            'absent' => [null, WebhookRetentionSweep::DEFAULT_RETENTION_DAYS],
            'string numeric' => ['45', 45],
            'int' => [45, 45],
            'zero means never-delete (rejected)' => [0, WebhookRetentionSweep::DEFAULT_RETENTION_DAYS],
            'negative means delete-everything (rejected)' => [-5, WebhookRetentionSweep::DEFAULT_RETENTION_DAYS],
            'garbage falls back' => ['abc', WebhookRetentionSweep::DEFAULT_RETENTION_DAYS],
            'absurd clamp' => [999999, 36500],
        ];

        foreach ($cases as $label => [$value, $expected]) {
            $config = $value === null ? [] : ['retention_days' => $value];
            $this->bootstrapWebhooksConfig($config);
            $this->assertSame(
                $expected,
                WebhookRetentionSweep::retentionDays(),
                'coercion case: ' . $label,
            );
            EffectiveConfig::reset();
        }
    }

    /**
     * @param array<string, mixed> $config
     */
    private function bootstrapWebhooksConfig(array $config): void
    {
        $dir = sys_get_temp_dir() . '/phlix-webhooks-cfg-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        file_put_contents($dir . '/webhooks.php', "<?php\n\nreturn " . var_export($config, true) . ";\n");
        $this->tempConfigDirs[] = $dir;

        /** @var MockObject&Connection $cfgDb */
        $cfgDb = $this->createMock(Connection::class);
        $cfgDb->method('query')->willReturn([]);
        EffectiveConfig::bootstrap($cfgDb, null, $dir);
    }
}
