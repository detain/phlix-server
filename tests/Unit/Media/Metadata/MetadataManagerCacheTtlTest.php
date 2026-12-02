<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Metadata;

use PHPUnit\Framework\TestCase;
use Phlix\Admin\SettingsRepository;
use Phlix\Media\Library\ItemRepository;
use Phlix\Media\Metadata\MetadataCachePolicy;
use Phlix\Media\Metadata\MetadataManager;
use Phlix\Media\Metadata\MetadataProviderInterface;

/**
 * W3 + S-015 — the `metadata.cache_ttl_hours` effective read AT THE MANAGER,
 * on a single freshness ledger.
 *
 * The per-provider skip window in {@see MetadataManager::hasRecentMetadata()}
 * was a hardcoded `< 86400`; it now delegates the timestamp comparison to
 * {@see MetadataCachePolicy}. These tests pin the CONSEQUENCE (does
 * `search()` run or not) across the default, shortened and lengthened windows
 * — not just the policy plumbing.
 *
 * S-015: the freshness stamp read here is the item row's
 * `metadata_refreshed_at` DB COLUMN — the single ledger shared with
 * {@see LibraryMetadataMatcher} (both writers stamp it, so an enrichment from
 * either side suppresses redundant provider HTTP on the other). The
 * `metadata_json` key of the same name is payload-only; the demotion tests
 * below convict any future that reads the payload key again.
 *
 * Boundary MARGIN note: the exact ttl±1s edges are pinned at the policy level
 * with an INJECTED clock (MetadataCachePolicyTest — no wall-clock race). Here
 * the manager reads real `time()` internally, so ages use ±100s margins —
 * still squarely inside/outside every window under test.
 */
final class MetadataManagerCacheTtlTest extends TestCase
{
    /**
     * Format an age in seconds as an EXPLICIT-UTC `metadata_refreshed_at`
     * string (the '+0000' suffix keeps strtotime() from re-reading the wall
     * time through the runtime TZ, same reason as in MetadataCachePolicyTest).
     */
    private function ageStamp(int $ageSeconds): string
    {
        return gmdate('Y-m-d H:i:s', time() - $ageSeconds) . ' +0000';
    }

    /**
     * @return array{MetadataManager, MetadataProviderInterface&\PHPUnit\Framework\MockObject\MockObject}
     */
    private function managerWithStoredTmdb(
        array $metadataPayload,
        ?MetadataCachePolicy $policy = null,
        ?string $ledgerColumnStamp = null,
    ): array {
        $items = $this->createMock(ItemRepository::class);
        $items->method('findById')->willReturn([
            'id' => 'm1',
            'library_id' => 'lib-1',
            'type' => 'movie',
            'name' => 'The Matrix',
            'metadata_json' => json_encode($metadataPayload),
            // THE single freshness ledger: the DB column, not the payload key.
            'metadata_refreshed_at' => $ledgerColumnStamp,
        ]);

        $provider = $this->createMock(MetadataProviderInterface::class);

        $manager = new MetadataManager($items, null, null, null, $policy);
        $manager->registerProvider('tmdb', $provider, ['movie']);

        return [$manager, $provider];
    }

    /** A policy fixed to one TTL, built over a mocked store as the DI does. */
    private function ttlPolicy(int $hours): MetadataCachePolicy
    {
        $settings = $this->createMock(SettingsRepository::class);
        $settings->method('getEffective')
            ->with(MetadataCachePolicy::SETTING_KEY)
            ->willReturn($hours);

        return new MetadataCachePolicy($settings);
    }

    // ------------------------------------------------------------------
    // Behaviour preservation at the shipped default
    // ------------------------------------------------------------------

    public function test_legacy_construction_skips_search_inside_the_historical_24h_window(): void
    {
        // THE behavior-preservation pin: with NO policy injected (legacy call
        // sites, store-less DI), an item refreshed 23h58m ago still SKIPS the
        // re-fetch exactly as the old hardcoded 86400 did.
        [$manager, $provider] = $this->managerWithStoredTmdb(
            ['details' => ['tmdb' => ['id' => '603']]],
            null,
            $this->ageStamp(85_000),
        );

        $provider->expects($this->never())->method('search');
        $this->assertTrue($manager->refreshItemMetadata('m1'));
    }

    public function test_legacy_construction_refetches_outside_the_historical_24h_window(): void
    {
        [$manager, $provider] = $this->managerWithStoredTmdb(
            ['details' => ['tmdb' => ['id' => '603']]],
            null,
            $this->ageStamp(87_800),
        );

        $provider->expects($this->once())->method('search')->willReturn([]);
        $this->assertFalse($manager->refreshItemMetadata('m1'));
    }

    public function test_no_stored_details_for_the_provider_always_refetches(): void
    {
        // Pre-existing semantics pinned: the freshness window only matters to
        // items that HAVE per-provider details stored. A fresh column set by
        // some other writer does NOT excuse fetching a provider whose payload
        // is absent — the payload guard stays provider-specific by design.
        [$manager, $provider] = $this->managerWithStoredTmdb(
            ['details' => ['fanart' => []]],
            null,
            $this->ageStamp(10),
        );

        $provider->expects($this->once())->method('search')->willReturn([]);
        $this->assertFalse($manager->refreshItemMetadata('m1'));
    }

    public function test_missing_or_unparseable_ledger_column_never_counts_fresh(): void
    {
        // Null column (never enriched) → fetch.
        [$manager, $provider] = $this->managerWithStoredTmdb(
            ['details' => ['tmdb' => ['id' => '603']]],
        );
        $provider->expects($this->once())->method('search')->willReturn([]);
        $this->assertFalse($manager->refreshItemMetadata('m1'));

        // Unparseable column (corrupt/legacy junk) → fetch.
        [$manager2, $provider2] = $this->managerWithStoredTmdb(
            ['details' => ['tmdb' => ['id' => '603']]],
            null,
            'not-a-date',
        );
        $provider2->expects($this->once())->method('search')->willReturn([]);
        $this->assertFalse($manager2->refreshItemMetadata('m1'));
    }

    public function test_force_bypasses_the_window_regardless_of_ttl(): void
    {
        [$manager, $provider] = $this->managerWithStoredTmdb(
            ['details' => ['tmdb' => ['id' => '603']]],
            $this->ttlPolicy(8760),
            $this->ageStamp(5),
        );

        $provider->expects($this->once())->method('search')->willReturn([]);
        $this->assertFalse($manager->refreshItemMetadata('m1', true));
    }

    // ------------------------------------------------------------------
    // Live overrides — shorter and longer than the historical window
    // ------------------------------------------------------------------

    public function test_a_shortened_ttl_takes_effect_on_the_very_next_check(): void
    {
        // 2h TTL: 24h01m-old data (which the OLD code would still have skipped)
        // must now be REFRESHED — the consequence-side proof of the live read.
        [$manager, $provider] = $this->managerWithStoredTmdb(
            ['details' => ['tmdb' => ['id' => '603']]],
            $this->ttlPolicy(2),
            $this->ageStamp(87_800),
        );

        $provider->expects($this->once())->method('search')->willReturn([]);
        $this->assertFalse($manager->refreshItemMetadata('m1'));
    }

    public function test_a_shortened_ttl_still_skips_inside_its_own_window(): void
    {
        [$manager, $provider] = $this->managerWithStoredTmdb(
            ['details' => ['tmdb' => ['id' => '603']]],
            $this->ttlPolicy(2),
            $this->ageStamp(7_100),
        );

        $provider->expects($this->never())->method('search');
        $this->assertTrue($manager->refreshItemMetadata('m1'));
    }

    public function test_a_lengthened_ttl_suppresses_the_refetch_the_old_code_would_have_done(): void
    {
        // 48h TTL: 24h01m-old data (STALE under the old constant) is now fresh.
        [$manager, $provider] = $this->managerWithStoredTmdb(
            ['details' => ['tmdb' => ['id' => '603']]],
            $this->ttlPolicy(48),
            $this->ageStamp(87_800),
        );

        $provider->expects($this->never())->method('search');
        $this->assertTrue($manager->refreshItemMetadata('m1'));
    }

    public function test_the_ttl_is_consulted_at_every_refresh_never_frozen(): void
    {
        // Resident-process law at the CONSUMER: two refreshes must read the
        // store twice, and a flip between them must change the outcome.
        $reads = 0;
        $settings = $this->createMock(SettingsRepository::class);
        $settings->method('getEffective')
            ->willReturnCallback(function (string $key) use (&$reads): int {
                $reads++;

                return $reads === 1 ? 48 : 1;
            });
        $policy = new MetadataCachePolicy($settings);

        [$manager, $provider] = $this->managerWithStoredTmdb(
            ['details' => ['tmdb' => ['id' => '603']]],
            $policy,
            $this->ageStamp(87_800),
        );
        $provider->method('search')->willReturn([]);

        $this->assertTrue($manager->refreshItemMetadata('m1'), 'first check: 48h window → fresh');
        $this->assertFalse($manager->refreshItemMetadata('m1'), 'second check: flipped to 1h → stale');
        $this->assertSame(2, $reads);
    }

    // ------------------------------------------------------------------
    // S-015 — the DB column is THE freshness ledger; the JSON key is payload
    // ------------------------------------------------------------------

    public function test_payload_key_is_demoted_fresh_json_stamp_with_null_column_refetches(): void
    {
        // Split-brain conviction: a fresh ISO-8601 `metadata_refreshed_at`
        // INSIDE metadata_json means nothing any more — the ledger is the
        // column, and a NULL column sends the manager back to the provider.
        [$manager, $provider] = $this->managerWithStoredTmdb([
            'details' => ['tmdb' => ['id' => '603']],
            'metadata_refreshed_at' => date('c'),
        ]);

        $provider->expects($this->once())->method('search')->willReturn([]);
        $this->assertFalse($manager->refreshItemMetadata('m1'));
    }

    public function test_column_ledger_wins_even_when_the_payload_key_is_stale(): void
    {
        // The other half of single-sourcing: a fresh column skips the re-fetch
        // even while the mirrored payload key is ancient (the matcher never
        // rewrites the mirror; the column is what every reader consults).
        [$manager, $provider] = $this->managerWithStoredTmdb(
            [
                'details' => ['tmdb' => ['id' => '603']],
                'metadata_refreshed_at' => $this->ageStamp(400_000),
            ],
            null,
            $this->ageStamp(10),
        );

        $provider->expects($this->never())->method('search');
        $this->assertTrue($manager->refreshItemMetadata('m1'));
    }

    public function test_matcher_style_stamp_makes_hasRecentMetadata_fresh(): void
    {
        // Acceptance bridge (matcher → manager): LibraryMetadataMatcher's
        // persistMetadata stamps `date('Y-m-d H:i:s')` — a naive PHP-clock
        // string (LibraryMetadataMatcherTest pins the string shape). That exact
        // format must count fresh here, so matcher enrichment suppresses
        // redundant manager HTTP on the same ledger.
        [$manager, $provider] = $this->managerWithStoredTmdb(
            ['details' => ['tmdb' => ['id' => '603']]],
            null,
            date('Y-m-d H:i:s', time() - 10),
        );

        $provider->expects($this->never())->method('search');
        $this->assertTrue($manager->refreshItemMetadata('m1'));
    }

    public function test_manager_refresh_stamps_the_ledger_column_in_matcher_format(): void
    {
        // Acceptance bridge (manager → matcher): a successful provider refresh
        // stamps the COLUMN with exactly the naive format the matcher's skip
        // predicates consume (they test `metadata_refreshed_at IS NOT NULL` /
        // !== null on the row), and the payload mirror carries the SAME string
        // — one stamp, one format, both writers.
        $items = $this->createMock(ItemRepository::class);
        $items->method('findById')->willReturn([
            'id' => 'm1',
            'library_id' => 'lib-1',
            'type' => 'movie',
            'name' => 'The Matrix',
            'metadata_json' => '{}',
            // Never enriched — the refresh under test will stamp the ledger.
            'metadata_refreshed_at' => null,
        ]);

        $provider = $this->createMock(MetadataProviderInterface::class);
        $provider->method('search')->willReturn([['id' => '603', 'title' => 'The Matrix']]);
        $provider->method('getDetails')->willReturn(['name' => 'The Matrix']);
        $provider->method('getImages')->willReturn([]);

        $captured = null;
        $items->method('update')->willReturnCallback(
            static function (string $id, array $data) use (&$captured): void {
                $captured = $data;
            }
        );

        $manager = new MetadataManager($items);
        $manager->registerProvider('tmdb', $provider, ['movie']);

        $this->assertTrue($manager->refreshItemMetadata('m1'));

        $this->assertIsArray($captured);
        $stamp = $captured['metadata_refreshed_at'] ?? null;
        $this->assertIsString($stamp, 'The ledger COLUMN is stamped by a manager refresh');
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
            $stamp,
            'Exactly the matcher persistMetadata format — one ledger format',
        );

        $payload = json_decode((string) $captured['metadata_json'], true);
        $this->assertIsArray($payload);
        $this->assertSame(
            $stamp,
            $payload['metadata_refreshed_at'] ?? null,
            'The payload mirror carries the same stamp string (payload-only, one clock)',
        );

        // Round-trip conviction: the stamp the manager writes is exactly what
        // the shared policy deems fresh at once — so the next read skips.
        $this->assertTrue($this->ttlPolicy(24)->isFresh($stamp, time()));
    }
}
