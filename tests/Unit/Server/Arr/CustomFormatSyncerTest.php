<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Arr;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Phlix\Server\Arr\CustomFormatSyncer;
use Phlix\Shared\Arr\RadarrClient;
use Phlix\Shared\Arr\SyncResult;
use Phlix\Shared\Arr\TrashGuidesProvider;
use RuntimeException;
use Workerman\MySQL\Connection;
use DateTimeImmutable;

/**
 * Unit tests for CustomFormatSyncer.
 *
 * @package Phlix\Tests\Unit\Arr
 * @since 0.12.0
 */
class CustomFormatSyncerTest extends TestCase
{
    private CustomFormatSyncerTestRadarrClient $radarr;
    private MockableTrashGuidesProvider $provider;
    private Connection&MockObject $db;
    private CustomFormatSyncer $syncer;

    #[\Override]
    protected function setUp(): void
    {
        $this->radarr = new CustomFormatSyncerTestRadarrClient('http://localhost:7878', 'test-api-key');
        $this->provider = new MockableTrashGuidesProvider();
        $this->db = $this->createMock(Connection::class);

        $this->syncer = new CustomFormatSyncer(
            $this->radarr,
            $this->provider,
            $this->db,
            null
        );
    }

    /**
     * Record every database statement the syncer issues; SELECTs against the
     * preload table return the given rows (simulating stored sync state).
     *
     * @param array<int, array{sql: string, params: array<int, mixed>}> $statements
     * @param array<int, array<string, mixed>> $preloadRows
     */
    private function recordStatements(array &$statements, array $preloadRows = []): void
    {
        $this->db->method('query')->willReturnCallback(
            function (string $sql, $params = null) use (&$statements, $preloadRows): array {
                $statements[] = ['sql' => $sql, 'params' => is_array($params) ? $params : []];

                if (str_starts_with($sql, 'SELECT') && str_contains($sql, 'custom_format_sync')) {
                    return $preloadRows;
                }

                return [];
            }
        );
    }

    /**
     * @param array<int, array{sql: string, params: array<int, mixed>}> $statements
     * @return array<int, array{sql: string, params: array<int, mixed>}>
     */
    private function statementsMatching(array $statements, string $needle): array
    {
        return array_values(array_filter(
            $statements,
            static fn (array $statement): bool => str_contains($statement['sql'], $needle)
        ));
    }

    public function testSyncCustomFormatsCreatesNew(): void
    {
        // Data must be in nested format as TRaSH-Guides provides it
        $this->provider->setCustomFormats([
            'formats' => [
                [
                    'name' => 'BR-Dish',
                    'includeCustomFormatWhenRenaming' => true,
                    'Specifications' => [],
                ],
            ],
        ]);
        $this->provider->setVersion('abc123');

        $this->radarr->setMockCustomFormats([]);
        $this->radarr->setMockCreateCustomFormatId(42);

        $this->db->method('query')->willReturn([]);

        $count = $this->syncer->syncCustomFormats();

        $this->assertEquals(1, $count);
        $this->assertEquals('create_custom_format', $this->radarr->getLastMethodCalled());
    }

    public function testSyncCustomFormatsUpdatesExisting(): void
    {
        // Data must be in nested format as TRaSH-Guides provides it
        $this->provider->setCustomFormats([
            'formats' => [
                [
                    'name' => 'BR-Dish',
                    'includeCustomFormatWhenRenaming' => true,
                    'Specifications' => [],
                ],
            ],
        ]);
        $this->provider->setVersion('abc123');

        $this->radarr->setMockCustomFormats([
            ['id' => 10, 'name' => 'BR-Dish'],
        ]);
        $this->radarr->setMockUpdateCustomFormatId(10);

        $this->db->method('query')->willReturn([]);

        $count = $this->syncer->syncCustomFormats();

        $this->assertEquals(1, $count);
        $this->assertEquals('update_custom_format', $this->radarr->getLastMethodCalled());
    }

    public function testSyncAllReturnsSyncResult(): void
    {
        $this->provider->setCustomFormats([
            'formats' => [
                ['name' => 'BR-Dish', 'includeCustomFormatWhenRenaming' => true, 'Specifications' => []],
            ],
        ]);
        $this->provider->setQualityProfiles([
            'collections' => [
                ['name' => 'HD-720p', 'items' => []],
            ],
        ]);
        $this->provider->setVersion('abc123');

        $this->radarr->setMockCustomFormats([]);
        $this->radarr->setMockQualityProfiles([]);
        $this->radarr->setMockCreateCustomFormatId(1);
        $this->radarr->setMockCreateQualityProfileId(1);

        $this->db->method('query')->willReturn([]);

        $result = $this->syncer->syncAll();

        $this->assertInstanceOf(SyncResult::class, $result);
        $this->assertEquals('abc123', $result->version);
        $this->assertEquals(1, $result->customFormatsAdded);
        $this->assertEquals(1, $result->qualityProfilesAdded);
    }

    public function testGetLastSyncTime(): void
    {
        // After syncing, it should return a timestamp
        $this->provider->setCustomFormats(['formats' => []]);
        $this->provider->setQualityProfiles(['collections' => []]);
        $this->provider->setVersion('abc123');

        $this->radarr->setMockCustomFormats([]);
        $this->radarr->setMockQualityProfiles([]);

        $this->db->method('query')->willReturn([]);

        $this->syncer->syncAll();

        $this->assertIsInt($this->syncer->getLastSyncTime());
    }

    public function testSyncIsIdempotentForSameVersion(): void
    {
        $version = 'same-version-123';

        $this->provider->setCustomFormats([
            'formats' => [
                ['name' => 'BR-Dish', 'includeCustomFormatWhenRenaming' => true, 'Specifications' => []],
            ],
        ]);
        $this->provider->setVersion($version);

        $this->radarr->setMockCustomFormats([
            ['id' => 10, 'name' => 'BR-Dish'],
        ]);

        // The batch preload SELECT returns the stored row for BR-Dish (keyed by
        // remote_id = crc32(name)) with the same version, simulating an already
        // synced entry.
        $this->db->method('query')
            ->willReturnCallback(function (string $sql) use ($version) {
                if (str_contains($sql, 'SELECT') && str_contains($sql, 'custom_format_sync')) {
                    return [['remote_id' => crc32('BR-Dish'), 'trash_version' => $version]];
                }

                return [];
            });

        $count = $this->syncer->syncCustomFormats();

        // Should not call create or update since already synced
        $this->assertEquals(0, $count);
    }

    public function testSetEnabledFalseSkipsSync(): void
    {
        $this->syncer->setEnabled(false);

        $this->provider->setCustomFormats([
            'formats' => [['name' => 'BR-Dish', 'Specifications' => []]],
        ]);
        $this->provider->setQualityProfiles([
            'collections' => [['name' => 'HD-720p', 'items' => []]],
        ]);
        $this->provider->setVersion('abc123');

        $result = $this->syncer->syncAll();

        $this->assertEquals(0, $result->customFormatsAdded);
        $this->assertEquals(0, $result->qualityProfilesAdded);
    }

    public function testSetEnabledTrueAllowsSync(): void
    {
        $this->syncer->setEnabled(false);
        $this->syncer->setEnabled(true);

        $this->provider->setCustomFormats(['formats' => []]);
        $this->provider->setQualityProfiles(['collections' => []]);
        $this->provider->setVersion('abc123');

        $this->radarr->setMockCustomFormats([]);
        $this->radarr->setMockQualityProfiles([]);

        $this->db->method('query')->willReturn([]);

        $result = $this->syncer->syncAll();

        // Should return result with 0 counts (empty data) but not blocked by enabled=false
        $this->assertInstanceOf(SyncResult::class, $result);
    }

    public function testSyncResultToArray(): void
    {
        $syncedAt = new DateTimeImmutable('2024-01-15 12:00:00');
        $result = new SyncResult(
            customFormatsAdded: 5,
            customFormatsUpdated: 2,
            qualityProfilesAdded: 1,
            qualityProfilesUpdated: 3,
            version: 'abc123',
            syncedAt: $syncedAt
        );

        $array = $result->toArray();

        $this->assertEquals(5, $array['custom_formats_added']);
        $this->assertEquals(2, $array['custom_formats_updated']);
        $this->assertEquals(1, $array['quality_profiles_added']);
        $this->assertEquals(3, $array['quality_profiles_updated']);
        $this->assertEquals('abc123', $array['version']);
        $this->assertEquals(11, $array['total_changes']);
    }

    public function testSyncResultIsEmpty(): void
    {
        $result = new SyncResult(
            customFormatsAdded: 0,
            customFormatsUpdated: 0,
            qualityProfilesAdded: 0,
            qualityProfilesUpdated: 0,
            version: 'abc123',
            syncedAt: new DateTimeImmutable()
        );

        $this->assertTrue($result->isEmpty());

        $resultWithChanges = new SyncResult(
            customFormatsAdded: 1,
            customFormatsUpdated: 0,
            qualityProfilesAdded: 0,
            qualityProfilesUpdated: 0,
            version: 'abc123',
            syncedAt: new DateTimeImmutable()
        );

        $this->assertFalse($resultWithChanges->isEmpty());
    }

    public function testSyncCustomFormatsHandlesMultiple(): void
    {
        $this->provider->setCustomFormats([
            'formats' => [
                ['name' => 'BR-Dish', 'Specifications' => []],
                ['name' => 'HD-Audio', 'Specifications' => []],
                ['name' => 'EAC3', 'Specifications' => []],
            ],
        ]);
        $this->provider->setVersion('abc123');

        $this->radarr->setMockCustomFormats([]);
        $this->radarr->setMockCreateCustomFormatId(1);

        $this->db->method('query')->willReturn([]);

        $count = $this->syncer->syncCustomFormats();

        $this->assertEquals(3, $count);
    }

    public function testSyncCustomFormatsPreloadsInSingleSelectAndBatchUpserts(): void
    {
        $this->provider->setCustomFormats([
            'formats' => [
                ['name' => 'BR-Dish', 'Specifications' => []],
                ['name' => 'HD-Audio', 'Specifications' => []],
                ['name' => 'EAC3', 'Specifications' => []],
            ],
        ]);
        $this->provider->setVersion('abc123');

        $this->radarr->setMockCustomFormats([]);
        $this->radarr->setMockCreateCustomFormatId(1);

        // EAC3 is already synced at the current version: the batched preload
        // SELECT must surface that row instead of a per-item point query.
        $statements = [];
        $this->recordStatements($statements, [
            ['remote_id' => crc32('EAC3'), 'trash_version' => 'abc123', 'sync_type' => 'custom_format'],
        ]);

        $count = $this->syncer->syncCustomFormats();

        $this->assertEquals(2, $count);

        $selects = $this->statementsMatching($statements, 'SELECT * FROM custom_format_sync');
        $this->assertCount(1, $selects, 'phase must preload its state with a single SELECT');
        $this->assertEquals(
            ['custom_format', crc32('BR-Dish'), crc32('HD-Audio'), crc32('EAC3')],
            $selects[0]['params']
        );

        $inserts = $this->statementsMatching($statements, 'INSERT INTO custom_format_sync');
        $this->assertCount(1, $inserts, 'recorded rows must go out in one batched upsert');
        $this->assertEquals(
            2,
            substr_count((string) $inserts[0]['sql'], '(?, ?, ?, ?, ?, NOW())'),
            'one VALUES tuple per synced item'
        );

        // Values parity: the flat params carry exactly the tuples the old
        // per-row path would have written, in candidate order.
        $this->assertCount(10, $inserts[0]['params']);
        $expectedRows = [
            ['BR-Dish', crc32('BR-Dish')],
            ['HD-Audio', crc32('HD-Audio')],
        ];
        foreach ($expectedRows as $offset => $expected) {
            [$name, $hash] = $expected;
            $base = $offset * 5;
            $this->assertMatchesRegularExpression('/^[0-9a-f-]{36}$/', (string) $inserts[0]['params'][$base]);
            $this->assertEquals('custom_format', $inserts[0]['params'][$base + 1]);
            $this->assertEquals($hash, $inserts[0]['params'][$base + 2]);
            $this->assertEquals($name, $inserts[0]['params'][$base + 3]);
            $this->assertEquals('abc123', $inserts[0]['params'][$base + 4]);
        }

        // The upsert must only refresh the columns the per-row path updated;
        // the (sync_type, remote_id) identity keys stay untouched.
        $updateClause = substr((string) $inserts[0]['sql'], (int) strpos((string) $inserts[0]['sql'], 'ON DUPLIC'));
        $this->assertStringContainsString('remote_name =', $updateClause);
        $this->assertStringContainsString('trash_version =', $updateClause);
        $this->assertStringContainsString('synced_at = NOW()', $updateClause);
        $this->assertStringNotContainsString('sync_type =', $updateClause);
        $this->assertStringNotContainsString('remote_id =', $updateClause);
    }

    public function testSyncCustomFormatsChunksUpsertsToCeilNOverBatch(): void
    {
        $formats = [];
        for ($i = 0; $i < 201; $i++) {
            $formats[] = ['name' => sprintf('F%03d', $i), 'Specifications' => []];
        }
        $this->provider->setCustomFormats(['formats' => $formats]);
        $this->provider->setVersion('chunked');

        $this->radarr->setMockCustomFormats([]);
        $this->radarr->setMockCreateCustomFormatId(1);

        $statements = [];
        $this->recordStatements($statements);

        $count = $this->syncer->syncCustomFormats();

        $this->assertEquals(201, $count);
        $this->assertEquals(201, $this->radarr->createCustomFormatCallCount);

        $this->assertCount(1, $this->statementsMatching($statements, 'SELECT * FROM custom_format_sync'));

        $inserts = $this->statementsMatching($statements, 'INSERT INTO custom_format_sync');
        $this->assertCount(3, $inserts, '201 rows must chunk to ceil(201 / 100) statements');
        $tuples = 0;
        $params = 0;
        foreach ($inserts as $insert) {
            $tuples += substr_count((string) $insert['sql'], '(?, ?, ?, ?, ?, NOW())');
            $params += count($insert['params']);
        }
        $this->assertEquals(201, $tuples);
        $this->assertEquals(201 * 5, $params);
    }

    public function testEmptyPhaseIssuesNoStatements(): void
    {
        $this->provider->setCustomFormats(['formats' => []]);
        $this->provider->setVersion('abc123');

        $this->radarr->setMockCustomFormats([]);

        $statements = [];
        $this->recordStatements($statements);

        $count = $this->syncer->syncCustomFormats();

        $this->assertEquals(0, $count);
        $this->assertSame([], $statements, 'an empty phase must not touch the database at all');
    }

    public function testDuplicateNameSyncedOncePerRun(): void
    {
        $this->provider->setCustomFormats([
            'formats' => [
                ['name' => 'BR-Dish', 'Specifications' => []],
                ['name' => 'BR-Dish', 'Specifications' => []],
            ],
        ]);
        $this->provider->setVersion('abc123');

        $this->radarr->setMockCustomFormats([]);
        $this->radarr->setMockCreateCustomFormatId(7);

        $statements = [];
        $this->recordStatements($statements);

        $count = $this->syncer->syncCustomFormats();

        // The old per-row path re-read the entry it had just written, so a
        // duplicate name / hash collision recorded exactly once per run; the
        // preload map write-back must match that behavior.
        $this->assertEquals(1, $count);
        $this->assertEquals(1, $this->radarr->createCustomFormatCallCount);

        $inserts = $this->statementsMatching($statements, 'INSERT INTO custom_format_sync');
        $this->assertCount(1, $inserts);
        $this->assertEquals(1, substr_count((string) $inserts[0]['sql'], '(?, ?, ?, ?, ?, NOW())'));
        $this->assertCount(5, $inserts[0]['params']);
    }

    public function testSyncQualityProfilesBatchesSymmetrically(): void
    {
        $this->provider->setQualityProfiles([
            'collections' => [
                ['name' => 'HD-720p', 'items' => []],
                ['name' => 'HD-1080p', 'items' => []],
            ],
        ]);
        $this->provider->setVersion('abc123');

        $this->radarr->setMockQualityProfiles([]);
        $this->radarr->setMockCreateQualityProfileId(1);

        $statements = [];
        $this->recordStatements($statements);

        $count = $this->syncer->syncQualityProfiles();

        $this->assertEquals(2, $count);
        $this->assertEquals(2, $this->radarr->createQualityProfileCallCount);

        $selects = $this->statementsMatching($statements, 'SELECT * FROM custom_format_sync');
        $this->assertCount(1, $selects);
        $this->assertEquals('quality_profile', $selects[0]['params'][0]);

        $inserts = $this->statementsMatching($statements, 'INSERT INTO custom_format_sync');
        $this->assertCount(1, $inserts);
        $this->assertEquals(2, substr_count((string) $inserts[0]['sql'], '(?, ?, ?, ?, ?, NOW())'));
        foreach ([0, 1] as $row) {
            $this->assertEquals('quality_profile', $inserts[0]['params'][$row * 5 + 1]);
        }
    }

    public function testSyncAllPrunesRetentionAfterRun(): void
    {
        $this->provider->setCustomFormats(['formats' => []]);
        $this->provider->setQualityProfiles(['collections' => []]);
        $this->provider->setVersion('abc123');

        $this->radarr->setMockCustomFormats([]);
        $this->radarr->setMockQualityProfiles([]);

        $statements = [];
        $this->recordStatements($statements);

        $this->syncer->syncAll();

        $prunes = $this->statementsMatching($statements, 'DELETE FROM trash_guides_sync_log');
        $this->assertCount(1, $prunes, 'every completed run must prune expired log rows exactly once');
        $this->assertStringContainsString('INTERVAL 90 DAY', (string) $prunes[0]['sql']);
        // Comparator pin: the predicate must select only rows OLDER than the
        // window. Flipping `synced_at <` to `>` (or dropping the WHERE) is a
        // retention-semantics regression (metadata-032) caught right here.
        $this->assertStringContainsString(
            'WHERE synced_at < NOW() - INTERVAL 90 DAY',
            (string) $prunes[0]['sql'],
            'retention predicate must prune only rows older than the window'
        );

        $logIndex = -1;
        $pruneIndex = count($statements);
        foreach ($statements as $index => $statement) {
            if (str_contains($statement['sql'], 'INSERT INTO trash_guides_sync_log')) {
                $logIndex = max($logIndex, $index);
            }

            if (str_starts_with($statement['sql'], 'DELETE FROM trash_guides_sync_log')) {
                $pruneIndex = min($pruneIndex, $index);
            }
        }

        $this->assertGreaterThan($logIndex, $pruneIndex, 'pruning must run after the run is recorded');
    }

    public function testSyncLogPruneFailureDoesNotFailSync(): void
    {
        $this->provider->setCustomFormats(['formats' => []]);
        $this->provider->setQualityProfiles(['collections' => []]);
        $this->provider->setVersion('abc123');

        $this->radarr->setMockCustomFormats([]);
        $this->radarr->setMockQualityProfiles([]);

        // Pruning is best-effort: a failing DELETE only logs, never breaks a
        // sync that already completed.
        $this->db->method('query')->willReturnCallback(function (string $sql): array {
            if (str_starts_with($sql, 'DELETE')) {
                throw new RuntimeException('simulated prune failure');
            }

            return [];
        });

        $result = $this->syncer->syncAll();

        $this->assertInstanceOf(SyncResult::class, $result);
    }
}

/**
 * Mockable TrashGuidesProvider for testing.
 *
 * @internal For testing only
 */
class MockableTrashGuidesProvider extends TrashGuidesProvider
{
    /** @var array<string, mixed> */
    private array $customFormats = [];

    /** @var array<string, mixed> */
    private array $qualityProfiles = [];

    private string $version = 'test-version-123';

    /**
     * @param array<string, mixed> $formats
     */
    public function setCustomFormats(array $formats): void
    {
        $this->customFormats = $formats;
    }

    /**
     * @param array<string, mixed> $profiles
     */
    public function setQualityProfiles(array $profiles): void
    {
        $this->qualityProfiles = $profiles;
    }

    public function setVersion(string $version): void
    {
        $this->version = $version;
    }

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    public function getCustomFormats(): array
    {
        return $this->customFormats;
    }

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    public function getQualityProfiles(): array
    {
        return $this->qualityProfiles;
    }

    #[\Override]
    public function getVersion(): string
    {
        return $this->version;
    }
}

/**
 * Mockable RadarrClient for testing CustomFormatSyncer.
 *
 * @internal For testing only
 */
class CustomFormatSyncerTestRadarrClient extends RadarrClient
{
    /** @var array<int, array<string, mixed>> */
    private array $customFormats = [];

    /** @var array<int, array<string, mixed>> */
    private array $qualityProfiles = [];

    private ?string $lastMethodCalled = null;
    private ?int $createCustomFormatId = null;
    private ?int $updateCustomFormatId = null;
    private ?int $createQualityProfileId = null;
    private ?int $updateQualityProfileId = null;

    public int $createCustomFormatCallCount = 0;
    public int $updateCustomFormatCallCount = 0;
    public int $createQualityProfileCallCount = 0;
    public int $updateQualityProfileCallCount = 0;

    /**
     * @param array<int, array<string, mixed>> $formats
     */
    public function setMockCustomFormats(array $formats): void
    {
        $this->customFormats = $formats;
    }

    /**
     * @param array<int, array<string, mixed>> $profiles
     */
    public function setMockQualityProfiles(array $profiles): void
    {
        $this->qualityProfiles = $profiles;
    }

    public function setMockCreateCustomFormatId(int $id): void
    {
        $this->createCustomFormatId = $id;
    }

    public function setMockUpdateCustomFormatId(int $id): void
    {
        $this->updateCustomFormatId = $id;
    }

    public function setMockCreateQualityProfileId(int $id): void
    {
        $this->createQualityProfileId = $id;
    }

    public function setMockUpdateQualityProfileId(int $id): void
    {
        $this->updateQualityProfileId = $id;
    }

    public function getLastMethodCalled(): ?string
    {
        return $this->lastMethodCalled;
    }

    public function getUpdateCustomFormatId(): ?int
    {
        return $this->updateCustomFormatId;
    }

    public function getUpdateQualityProfileId(): ?int
    {
        return $this->updateQualityProfileId;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    #[\Override]
    public function getCustomFormats(): array
    {
        return $this->customFormats;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    #[\Override]
    public function getQualityProfiles(): array
    {
        return $this->qualityProfiles;
    }

    #[\Override]
    public function createCustomFormat(array $payload): int
    {
        $this->createCustomFormatCallCount++;
        $this->lastMethodCalled = 'create_custom_format';
        return $this->createCustomFormatId ?? 0;
    }

    #[\Override]
    public function updateCustomFormat(int $id, array $payload): bool
    {
        $this->updateCustomFormatCallCount++;
        $this->lastMethodCalled = 'update_custom_format';
        $this->updateCustomFormatId = $id;
        return true;
    }

    #[\Override]
    public function createQualityProfile(array $payload): int
    {
        $this->createQualityProfileCallCount++;
        $this->lastMethodCalled = 'create_quality_profile';
        return $this->createQualityProfileId ?? 0;
    }

    #[\Override]
    public function updateQualityProfile(int $id, array $payload): bool
    {
        $this->updateQualityProfileCallCount++;
        $this->lastMethodCalled = 'update_quality_profile';
        $this->updateQualityProfileId = $id;
        return true;
    }
}
