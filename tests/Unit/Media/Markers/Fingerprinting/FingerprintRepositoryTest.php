<?php

namespace Phlix\Tests\Unit\Media\Markers\Fingerprinting;

use PHPUnit\Framework\TestCase;
use Phlix\Media\Library\ItemRepository;
use Phlix\Media\Markers\Fingerprinting\FingerprintRepository;
use Workerman\MySQL\Connection;

class FingerprintRepositoryTest extends TestCase
{
    public function testStoreAndRetrieveFingerprint(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnOnConsecutiveCalls(
            // storeFingerprint: findById
            [
                [
                    'id' => 'media-1',
                    'name' => 'Episode 1',
                    'type' => 'episode',
                    'library_id' => 'lib-1',
                    'path' => '/shows/test/s01e01.mkv',
                    'metadata_json' => '{}',
                ]
            ],
            // storeFingerprint: update (UPDATE returns void, so [])
            [],
            // storeFingerprint: update() also re-syncs the media_item_genres
            // join table (migration 051) since metadata_json is present — this
            // item's metadata carries no genres, so syncGenreRows() only issues
            // the DELETE (no INSERT); its return value is discarded ([]).
            [],
            // storeFingerprint: update() then re-syncs the derived
            // media_item_people cast index (migration 141, S-server-once-34)
            // on the same metadata_json trigger — the fingerprint payload
            // carries no cast list, so syncCastRows() only issues the
            // DELETE-clear (no INSERT); its return value is discarded ([]).
            [],
            // getFingerprint: findById
            [
                [
                    'id' => 'media-1',
                    'name' => 'Episode 1',
                    'type' => 'episode',
                    'library_id' => 'lib-1',
                    'path' => '/shows/test/s01e01.mkv',
                    'metadata_json' => '{"fingerprint": "fingerprint-data-123"}',
                ]
            ],
        );

        $itemRepo = new ItemRepository($db);
        $repo = new FingerprintRepository($itemRepo);

        $repo->storeFingerprint('media-1', 'fingerprint-data-123');

        $fingerprint = $repo->getFingerprint('media-1');
        $this->assertEquals('fingerprint-data-123', $fingerprint);
    }

    public function testGetReturnsEmptyStringWhenMissing(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);

        $itemRepo = new ItemRepository($db);
        $repo = new FingerprintRepository($itemRepo);

        $fingerprint = $repo->getFingerprint('nonexistent-id');

        $this->assertEquals('', $fingerprint);
    }

    public function testGetFingerprintedIdsForShow(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([
            [
                'id' => 'ep-1',
                'name' => 'Episode 1',
                'type' => 'episode',
                'library_id' => 'lib-1',
                'parent_id' => 'show-1',
                'path' => '/shows/test/s01e01.mkv',
                'metadata_json' => '{"fingerprint": "fp1"}',
            ],
            [
                'id' => 'ep-2',
                'name' => 'Episode 2',
                'type' => 'episode',
                'library_id' => 'lib-1',
                'parent_id' => 'show-1',
                'path' => '/shows/test/s01e02.mkv',
                'metadata_json' => '{}',
            ],
            [
                'id' => 'ep-3',
                'name' => 'Episode 3',
                'type' => 'episode',
                'library_id' => 'lib-1',
                'parent_id' => 'show-1',
                'path' => '/shows/test/s01e03.mkv',
                'metadata_json' => '{"fingerprint": "fp3"}',
            ],
        ]);

        $itemRepo = new ItemRepository($db);
        $repo = new FingerprintRepository($itemRepo);

        $result = $repo->getFingerprintedIdsForShow('show-1');

        $this->assertCount(2, $result);
        $this->assertContains('ep-1', $result);
        $this->assertContains('ep-3', $result);
        $this->assertNotContains('ep-2', $result);
    }

    public function testStoreFingerprintThrowsOnNonexistentItem(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);

        $itemRepo = new ItemRepository($db);
        $repo = new FingerprintRepository($itemRepo);

        $this->expectException(\InvalidArgumentException::class);
        $repo->storeFingerprint('nonexistent-id', 'fingerprint');
    }

    /**
     * phlix-server-library-033: one batched IN-list pass hydrates the
     * whole set — a duplicate input collapses, found-but-unfingerprinted
     * ids map to '', and ids absent from the rows are not in the map.
     */
    public function testGetFingerprintsForIdsUsesOneBatchedQuery(): void
    {
        $db = $this->createMock(Connection::class);
        // findByIds: exactly one SELECT for the whole (deduplicated) set.
        $db->expects($this->once())
            ->method('query')
            ->willReturn([
                [
                    'id' => 'ep-1',
                    'name' => 'Episode 1',
                    'type' => 'episode',
                    'library_id' => 'lib-1',
                    'parent_id' => 'show-1',
                    'path' => '/shows/test/s01e01.mkv',
                    'metadata_json' => '{"fingerprint": "fp1"}',
                ],
                [
                    'id' => 'ep-2',
                    'name' => 'Episode 2',
                    'type' => 'episode',
                    'library_id' => 'lib-1',
                    'parent_id' => 'show-1',
                    'path' => '/shows/test/s01e02.mkv',
                    'metadata_json' => '{}',
                ],
            ]);

        $itemRepo = new ItemRepository($db);
        $repo = new FingerprintRepository($itemRepo);

        $map = $repo->getFingerprintsForIds(['ep-1', 'ep-2', 'ep-1', 'ep-missing']);

        $this->assertSame(['ep-1' => 'fp1', 'ep-2' => ''], $map);
        $this->assertArrayNotHasKey('ep-missing', $map);
    }

    public function testGetFingerprintsForIdsChunksLargeIdLists(): void
    {
        $db = $this->createMock(Connection::class);
        // 501 unique ids over the 500-row chunk bound = exactly two queries.
        $db->expects($this->exactly(2))->method('query')->willReturn([]);

        $itemRepo = new ItemRepository($db);
        $repo = new FingerprintRepository($itemRepo);

        $ids = [];
        for ($i = 0; $i < 501; $i++) {
            $ids[] = 'ep-' . $i;
        }

        $this->assertSame([], $repo->getFingerprintsForIds($ids));
    }

    public function testGetFingerprintsForIdsEmptyListCostsNoQuery(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->never())->method('query');

        $itemRepo = new ItemRepository($db);
        $repo = new FingerprintRepository($itemRepo);

        $this->assertSame([], $repo->getFingerprintsForIds([]));
    }

    public function testStoreFingerprintUpdatesMetadata(): void
    {
        $db = $this->createMock(Connection::class);

        // findById, the UPDATE, then update()'s media_item_genres re-sync
        // (migration 051) and media_item_people cast re-sync (migration 141,
        // S-server-once-34) — this item's metadata carries neither genres nor
        // a cast list, so each sync only issues its DELETE (no INSERT).
        $db->expects($this->exactly(4))
            ->method('query')
            ->willReturnOnConsecutiveCalls(
                [
                    [
                        'id' => 'media-1',
                        'name' => 'Test Episode',
                        'type' => 'episode',
                        'library_id' => 'lib-1',
                        'parent_id' => 'show-1',
                        'path' => '/shows/test/s01e01.mkv',
                        'metadata_json' => '{"existing_key": "existing_value"}',
                    ]
                ],
                [],
                [],
                []
            );

        $itemRepo = new ItemRepository($db);
        $repo = new FingerprintRepository($itemRepo);

        // The DB interaction (findById + UPDATE + genre re-sync + cast
        // re-sync) is asserted by the exactly(4) query expectation
        // configured above.
        $repo->storeFingerprint('media-1', 'new-fingerprint');
    }
}
