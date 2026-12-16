<?php

namespace Phlix\Tests\Unit\Collections;

use PHPUnit\Framework\TestCase;
use Phlix\Collections\Collection;
use Phlix\Collections\CollectionItemRepository;
use Phlix\Collections\CollectionManager;
use Phlix\Collections\CollectionRepository;
use Phlix\Collections\CollectionWithItems;
use Phlix\Media\Library\ItemRepository;
use Phlix\Playlists\SmartPlaylistEngine;
use Phlix\Playlists\SmartPlaylistRepository;
use Workerman\MySQL\Connection;

class CollectionManagerTest extends TestCase
{
    public function testCanCreateCollectionManager(): void
    {
        $db = $this->createMock(Connection::class);
        $collectionRepo = new CollectionRepository($db);
        $itemRepo = new CollectionItemRepository($db);
        $itemRepository = $this->createMock(ItemRepository::class);
        $engine = new SmartPlaylistEngine($itemRepository);
        $playlistRepo = new SmartPlaylistRepository($db); // Real instance with mock db
        $mediaItemRepo = $this->createMock(ItemRepository::class);

        $manager = new CollectionManager(
            $collectionRepo,
            $itemRepo,
            $engine,
            $playlistRepo,
            $mediaItemRepo,
            $db
        );

        $this->assertInstanceOf(CollectionManager::class, $manager);
    }

    public function testAddItemInsertsToRepository(): void
    {
        $db = $this->createMock(Connection::class);
        $collectionRepo = new CollectionRepository($db);
        $itemRepo = $this->createMock(CollectionItemRepository::class);
        $itemRepository = $this->createMock(ItemRepository::class);
        $engine = new SmartPlaylistEngine($itemRepository);
        $playlistRepo = new SmartPlaylistRepository($db);
        $mediaItemRepo = $this->createMock(ItemRepository::class);

        $itemRepo->expects($this->once())
            ->method('getMaxSortOrder')
            ->with('col-1')
            ->willReturn(5);

        $itemRepo->expects($this->once())
            ->method('insert')
            ->with('col-1', 'media-1', 6);

        $manager = new CollectionManager(
            $collectionRepo,
            $itemRepo,
            $engine,
            $playlistRepo,
            $mediaItemRepo,
            $db
        );

        $manager->addItem('col-1', 'media-1');
    }

    public function testRemoveItemDeletesFromRepository(): void
    {
        $db = $this->createMock(Connection::class);
        $collectionRepo = new CollectionRepository($db);
        $itemRepo = $this->createMock(CollectionItemRepository::class);
        $itemRepository = $this->createMock(ItemRepository::class);
        $engine = new SmartPlaylistEngine($itemRepository);
        $playlistRepo = new SmartPlaylistRepository($db);
        $mediaItemRepo = $this->createMock(ItemRepository::class);

        $itemRepo->expects($this->once())
            ->method('delete')
            ->with('col-1', 'media-1');

        $manager = new CollectionManager(
            $collectionRepo,
            $itemRepo,
            $engine,
            $playlistRepo,
            $mediaItemRepo,
            $db
        );

        $manager->removeItem('col-1', 'media-1');
    }

    public function testBulkAddFromSearchCallsRepoMultipleTimes(): void
    {
        $db = $this->createMock(Connection::class);
        $collectionRepo = new CollectionRepository($db);
        $itemRepo = $this->createMock(CollectionItemRepository::class);
        $itemRepository = $this->createMock(ItemRepository::class);
        $engine = new SmartPlaylistEngine($itemRepository);
        $playlistRepo = new SmartPlaylistRepository($db);
        $mediaItemRepo = $this->createMock(ItemRepository::class);

        $itemRepo->expects($this->once())
            ->method('getMaxSortOrder')
            ->with('col-1')
            ->willReturn(0);

        // Batch check for existing items (single query instead of N)
        $itemRepo->expects($this->once())
            ->method('findExistingInCollection')
            ->with('col-1', ['media-1', 'media-2', 'media-3'])
            ->willReturn([]);  // None exist

        // Batch insert (single query instead of N)
        $itemRepo->expects($this->once())
            ->method('batchInsert')
            ->with('col-1', [
                ['mediaItemId' => 'media-1', 'sortOrder' => 1],
                ['mediaItemId' => 'media-2', 'sortOrder' => 2],
                ['mediaItemId' => 'media-3', 'sortOrder' => 3],
            ]);

        $manager = new CollectionManager(
            $collectionRepo,
            $itemRepo,
            $engine,
            $playlistRepo,
            $mediaItemRepo,
            $db
        );

        $manager->bulkAddFromSearch('col-1', ['media-1', 'media-2', 'media-3']);
    }

    public function testBulkAddFromSearchSkipsExistingItems(): void
    {
        $db = $this->createMock(Connection::class);
        $collectionRepo = new CollectionRepository($db);
        $itemRepo = $this->createMock(CollectionItemRepository::class);
        $itemRepository = $this->createMock(ItemRepository::class);
        $engine = new SmartPlaylistEngine($itemRepository);
        $playlistRepo = new SmartPlaylistRepository($db);
        $mediaItemRepo = $this->createMock(ItemRepository::class);

        $itemRepo->expects($this->once())
            ->method('getMaxSortOrder')
            ->willReturn(0);

        // Batch check: media-1 and media-2 already exist, media-3 doesn't
        $itemRepo->expects($this->once())
            ->method('findExistingInCollection')
            ->willReturn(['media-1' => true, 'media-2' => true]);

        // Only insert media-3 (media-1 and media-2 are skipped as existing)
        $itemRepo->expects($this->once())
            ->method('batchInsert')
            ->with('col-1', [
                ['mediaItemId' => 'media-3', 'sortOrder' => 1],
            ]);

        $manager = new CollectionManager(
            $collectionRepo,
            $itemRepo,
            $engine,
            $playlistRepo,
            $mediaItemRepo,
            $db
        );

        $manager->bulkAddFromSearch('col-1', ['media-1', 'media-2', 'media-3']);
    }

    public function testGetCollectionWithItemsHydratesItems(): void
    {
        $db = $this->createMock(Connection::class);
        $collectionRepo = $this->createMock(CollectionRepository::class);
        $itemRepo = $this->createMock(CollectionItemRepository::class);
        $itemRepository = $this->createMock(ItemRepository::class);
        $engine = new SmartPlaylistEngine($itemRepository);
        $playlistRepo = new SmartPlaylistRepository($db);
        $mediaItemRepo = $this->createMock(ItemRepository::class);

        $collection = new Collection(
            id: 'col-1',
            name: 'My Collection',
            libraryId: 'lib-1',
            smartPlaylistId: null,
            parentId: null,
        );

        $collectionRepo->method('findById')
            ->with('col-1')
            ->willReturn($collection);

        $itemRepo->method('findMediaItemIdsForCollection')
            ->with('col-1')
            ->willReturn(['media-1', 'media-2']);

        // Use batch findByIds instead of individual findById calls
        $mediaItemRepo->expects($this->once())
            ->method('findByIds')
            ->with(['media-1', 'media-2'])
            ->willReturn([
                ['id' => 'media-1', 'name' => 'Item 1'],
                ['id' => 'media-2', 'name' => 'Item 2'],
            ]);

        $manager = new CollectionManager(
            $collectionRepo,
            $itemRepo,
            $engine,
            $playlistRepo,
            $mediaItemRepo,
            $db
        );

        $result = $manager->getCollectionWithItems('col-1');

        $this->assertInstanceOf(CollectionWithItems::class, $result);
        $this->assertEquals('col-1', $result->collection->id);
        $this->assertCount(2, $result->items);
        $this->assertEquals(2, $result->total);
        $this->assertFalse($result->truncated);
    }

    public function testGetCollectionWithItemsCapsAtCeilingChunksAndFlagsTruncation(): void
    {
        $db = $this->createMock(Connection::class);
        $collectionRepo = $this->createMock(CollectionRepository::class);
        $itemRepo = $this->createMock(CollectionItemRepository::class);
        $engine = new SmartPlaylistEngine($this->createMock(ItemRepository::class));
        $playlistRepo = new SmartPlaylistRepository($db);
        $mediaItemRepo = $this->createMock(ItemRepository::class);

        $ceiling = CollectionItemRepository::DETAIL_ROW_CEILING;
        $collectionRepo->method('findById')->willReturn(new Collection(
            id: 'col-big',
            name: 'Big',
            libraryId: 'lib-1',
            smartPlaylistId: null,
            parentId: null,
        ));

        // Repo hands back ceiling + 1 ids (the over-fetch probe) -> truncated.
        $ids = [];
        for ($i = 0; $i <= $ceiling; $i++) {
            $ids[] = 'm' . $i;
        }
        $itemRepo->expects($this->once())
            ->method('findMediaItemIdsForCollection')
            ->with('col-big', $ceiling + 1)
            ->willReturn($ids);
        $itemRepo->method('countForCollection')->willReturn(25000);

        $maxChunk = 0;
        $hydrated = 0;
        $mediaItemRepo->method('findByIds')->willReturnCallback(
            function (array $chunk) use (&$maxChunk, &$hydrated): array {
                $maxChunk = max($maxChunk, count($chunk));
                $hydrated += count($chunk);
                return array_map(static fn (string $id): array => ['id' => $id], $chunk);
            }
        );

        $manager = new CollectionManager($collectionRepo, $itemRepo, $engine, $playlistRepo, $mediaItemRepo, $db);
        $result = $manager->getCollectionWithItems('col-big');

        $this->assertNotNull($result);
        $this->assertTrue($result->truncated);
        $this->assertSame(25000, $result->total);
        $this->assertCount($ceiling, $result->items);
        $this->assertSame($ceiling, $hydrated);
        $this->assertLessThanOrEqual(CollectionItemRepository::HYDRATE_CHUNK, $maxChunk);
        $this->assertSame('m0', $result->items[0]['id']);
        $this->assertSame('m' . ($ceiling - 1), $result->items[$ceiling - 1]['id']);
        $this->assertTrue($result->toArray()['truncated']);
    }

    public function testGetCollectionWithItemsReturnsNullWhenNotFound(): void
    {
        $db = $this->createMock(Connection::class);
        $collectionRepo = $this->createMock(CollectionRepository::class);
        $itemRepo = $this->createMock(CollectionItemRepository::class);
        $itemRepository = $this->createMock(ItemRepository::class);
        $engine = new SmartPlaylistEngine($itemRepository);
        $playlistRepo = new SmartPlaylistRepository($db);
        $mediaItemRepo = $this->createMock(ItemRepository::class);

        $collectionRepo->method('findById')
            ->with('non-existent')
            ->willReturn(null);

        $manager = new CollectionManager(
            $collectionRepo,
            $itemRepo,
            $engine,
            $playlistRepo,
            $mediaItemRepo,
            $db
        );

        $result = $manager->getCollectionWithItems('non-existent');

        $this->assertNull($result);
    }

    public function testRefreshSmartCollectionDoesNothingForManualCollection(): void
    {
        $db = $this->createMock(Connection::class);
        $collectionRepo = $this->createMock(CollectionRepository::class);
        $itemRepo = $this->createMock(CollectionItemRepository::class);
        $itemRepository = $this->createMock(ItemRepository::class);
        $engine = new SmartPlaylistEngine($itemRepository);
        $playlistRepo = new SmartPlaylistRepository($db);
        $mediaItemRepo = $this->createMock(ItemRepository::class);

        $collection = new Collection(
            id: 'col-1',
            name: 'Manual Collection',
            libraryId: 'lib-1',
            smartPlaylistId: null, // Manual, not smart
            parentId: null,
        );

        $collectionRepo->method('findById')
            ->with('col-1')
            ->willReturn($collection);

        $manager = new CollectionManager(
            $collectionRepo,
            $itemRepo,
            $engine,
            $playlistRepo,
            $mediaItemRepo,
            $db
        );

        // 2026-12-16 (PHPUnit 12.5.50): expectNotToPerformAssertions() now clashes
        // with the mock's ->with('col-1') parameter rule, which PHPUnit 12 counts
        // as a performed assertion (risky: 'performed 1'). Pin the real contract
        // instead — strictly stronger: the early exit is observed (null return)
        // and the item repository is proven untouched.
        $itemRepo->expects(self::never())->method('findMediaItemIdsForCollection');

        // Should not throw, just return without doing anything
        $this->assertNull(
            $manager->refreshSmartCollection('col-1'),
            'a manual collection has no smart playlist to refresh — early exit'
        );
    }

    /**
     * L5: a smart refresh must hand the repository ONE diff to apply as a
     * single transaction — adds in evaluation order offset from max+1, and
     * removals of everything that stopped matching — and must NOT loop
     * insert()/delete() itself.
     */
    public function testRefreshSmartCollectionAppliesDiffAsOneTransaction(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([[
            'id' => 'sp-1',
            'name' => 'Recently added',
            'library_id' => 'lib-1',
            'rules_json' => '{}',
            'limit' => 0,
            'sort_by' => 'addedAt',
            'sort_desc' => true,
        ]]);

        $collectionRepo = $this->createMock(CollectionRepository::class);
        $collectionRepo->method('findById')->with('col-1')->willReturn(new Collection(
            id: 'col-1',
            name: 'Smart Collection',
            libraryId: 'lib-1',
            smartPlaylistId: 'sp-1',
            parentId: null,
        ));

        $engine = $this->createMock(SmartPlaylistEngine::class);
        $engine->method('evaluateOnScan')->willReturn([
            ['id' => 'media-2'],
            ['id' => 'media-1'],
        ]);

        $playlistRepo = new SmartPlaylistRepository($db);
        $mediaItemRepo = $this->createMock(ItemRepository::class);

        $itemRepo = $this->createMock(CollectionItemRepository::class);
        $itemRepo->method('findMediaItemIdsForCollection')
            ->with('col-1')
            ->willReturn(['media-1', 'media-old']);
        $itemRepo->method('getMaxSortOrder')->with('col-1')->willReturn(5);

        // media-2 is new, media-old stopped matching, media-1 is untouched.
        $itemRepo->expects($this->once())
            ->method('applyMemberDiff')
            ->with('col-1', ['media-2'], ['media-old'], 6);
        // The untransacted per-row path must be gone from the manager.
        $itemRepo->expects($this->never())->method('insert');
        $itemRepo->expects($this->never())->method('delete');

        $manager = new CollectionManager(
            $collectionRepo,
            $itemRepo,
            $engine,
            $playlistRepo,
            $mediaItemRepo,
            $db
        );

        $manager->refreshSmartCollection('col-1');
    }

    public function testFindAllReturnsCollections(): void
    {
        $db = $this->createMock(Connection::class);
        $collectionRepo = $this->createMock(CollectionRepository::class);
        $itemRepo = $this->createMock(CollectionItemRepository::class);
        $itemRepository = $this->createMock(ItemRepository::class);
        $engine = new SmartPlaylistEngine($itemRepository);
        $playlistRepo = new SmartPlaylistRepository($db);
        $mediaItemRepo = $this->createMock(ItemRepository::class);

        $collections = [
            new Collection(
                id: 'col-1',
                name: 'Collection 1',
                libraryId: 'lib-1',
                smartPlaylistId: null,
                parentId: null,
            ),
            new Collection(
                id: 'col-2',
                name: 'Collection 2',
                libraryId: 'lib-1',
                smartPlaylistId: null,
                parentId: null,
            ),
        ];

        $collectionRepo->method('findAll')
            ->willReturn($collections);

        $manager = new CollectionManager(
            $collectionRepo,
            $itemRepo,
            $engine,
            $playlistRepo,
            $mediaItemRepo,
            $db
        );

        $result = $manager->findAll();

        $this->assertCount(2, $result);
        $this->assertEquals('col-1', $result[0]->id);
    }

    public function testGetCollectionsForLibrary(): void
    {
        $db = $this->createMock(Connection::class);
        $collectionRepo = $this->createMock(CollectionRepository::class);
        $itemRepo = $this->createMock(CollectionItemRepository::class);
        $itemRepository = $this->createMock(ItemRepository::class);
        $engine = new SmartPlaylistEngine($itemRepository);
        $playlistRepo = new SmartPlaylistRepository($db);
        $mediaItemRepo = $this->createMock(ItemRepository::class);

        $collections = [
            new Collection(
                id: 'col-1',
                name: 'Collection 1',
                libraryId: 'lib-1',
                smartPlaylistId: null,
                parentId: null,
            ),
        ];

        $collectionRepo->method('findByLibraryId')
            ->with('lib-1')
            ->willReturn($collections);

        $manager = new CollectionManager(
            $collectionRepo,
            $itemRepo,
            $engine,
            $playlistRepo,
            $mediaItemRepo,
            $db
        );

        $result = $manager->getCollectionsForLibrary('lib-1');

        $this->assertCount(1, $result);
        $this->assertEquals('col-1', $result[0]->id);
    }

    public function testCreateInsertsCollection(): void
    {
        $db = $this->createMock(Connection::class);
        $collectionRepo = $this->createMock(CollectionRepository::class);
        $itemRepo = $this->createMock(CollectionItemRepository::class);
        $itemRepository = $this->createMock(ItemRepository::class);
        $engine = new SmartPlaylistEngine($itemRepository);
        $playlistRepo = new SmartPlaylistRepository($db);
        $mediaItemRepo = $this->createMock(ItemRepository::class);

        $collectionRepo->expects($this->once())
            ->method('insert');

        $manager = new CollectionManager(
            $collectionRepo,
            $itemRepo,
            $engine,
            $playlistRepo,
            $mediaItemRepo,
            $db
        );

        $collection = new Collection(
            id: 'col-new',
            name: 'New Collection',
            libraryId: 'lib-1',
            smartPlaylistId: null,
            parentId: null,
        );

        $manager->create($collection);
    }

    public function testUpdateCallsRepoUpdate(): void
    {
        $db = $this->createMock(Connection::class);
        $collectionRepo = $this->createMock(CollectionRepository::class);
        $itemRepo = $this->createMock(CollectionItemRepository::class);
        $itemRepository = $this->createMock(ItemRepository::class);
        $engine = new SmartPlaylistEngine($itemRepository);
        $playlistRepo = new SmartPlaylistRepository($db);
        $mediaItemRepo = $this->createMock(ItemRepository::class);

        $collectionRepo->expects($this->once())
            ->method('update');

        $manager = new CollectionManager(
            $collectionRepo,
            $itemRepo,
            $engine,
            $playlistRepo,
            $mediaItemRepo,
            $db
        );

        $collection = new Collection(
            id: 'col-1',
            name: 'Updated',
            libraryId: 'lib-1',
            smartPlaylistId: null,
            parentId: null,
        );

        $manager->update($collection);
    }

    public function testDeleteRemovesItemsAndCollection(): void
    {
        $db = $this->createMock(Connection::class);
        $collectionRepo = $this->createMock(CollectionRepository::class);
        $itemRepo = $this->createMock(CollectionItemRepository::class);
        $itemRepository = $this->createMock(ItemRepository::class);
        $engine = new SmartPlaylistEngine($itemRepository);
        $playlistRepo = new SmartPlaylistRepository($db);
        $mediaItemRepo = $this->createMock(ItemRepository::class);

        $itemRepo->expects($this->once())
            ->method('deleteAllForCollection')
            ->with('col-1');

        $collectionRepo->expects($this->once())
            ->method('delete')
            ->with('col-1');

        $manager = new CollectionManager(
            $collectionRepo,
            $itemRepo,
            $engine,
            $playlistRepo,
            $mediaItemRepo,
            $db
        );

        $manager->delete('col-1');
    }

    /**
     * minors M-SERVER-19 (W-min108): the two delete legs are ONE transaction
     * — order pinned: BEGIN -> items -> collection -> COMMIT.
     */
    public function testDeleteWrapsBothLegsInOneTransactionInOrder(): void
    {
        $db = $this->createMock(Connection::class);
        $collectionRepo = $this->createMock(CollectionRepository::class);
        $itemRepo = $this->createMock(CollectionItemRepository::class);
        $engine = new SmartPlaylistEngine($this->createMock(ItemRepository::class));
        $playlistRepo = new SmartPlaylistRepository($db);

        $calls = [];
        $db->method('beginTrans')->willReturnCallback(function () use (&$calls): void {
            $calls[] = 'BEGIN';
        });
        $db->method('commitTrans')->willReturnCallback(function () use (&$calls): void {
            $calls[] = 'COMMIT';
        });
        $db->method('rollBackTrans')->willReturnCallback(function () use (&$calls): void {
            $calls[] = 'ROLLBACK';
        });
        $itemRepo->method('deleteAllForCollection')->willReturnCallback(
            function () use (&$calls): void {
                $calls[] = 'DELETE-ITEMS';
            }
        );
        $collectionRepo->method('delete')->willReturnCallback(
            function () use (&$calls): void {
                $calls[] = 'DELETE-COLLECTION';
            }
        );

        $manager = new CollectionManager(
            $collectionRepo,
            $itemRepo,
            $engine,
            $playlistRepo,
            $this->createMock(ItemRepository::class),
            $db
        );

        $manager->delete('col-1');

        self::assertSame(
            ['BEGIN', 'DELETE-ITEMS', 'DELETE-COLLECTION', 'COMMIT'],
            $calls
        );
    }

    /**
     * minors M-SERVER-19 (W-min108): a failing second leg ROLLS BACK the pair
     * and re-raises the original failure unchanged — never a half-deleted
     * collection, never a swallowed error.
     */
    public function testDeleteRollsBackAndRethrowsWhenCollectionLegFails(): void
    {
        $db = $this->createMock(Connection::class);
        $collectionRepo = $this->createMock(CollectionRepository::class);
        $itemRepo = $this->createMock(CollectionItemRepository::class);
        $engine = new SmartPlaylistEngine($this->createMock(ItemRepository::class));
        $playlistRepo = new SmartPlaylistRepository($db);

        $calls = [];
        $db->method('beginTrans')->willReturnCallback(function () use (&$calls): void {
            $calls[] = 'BEGIN';
        });
        $db->method('commitTrans')->willReturnCallback(function () use (&$calls): void {
            $calls[] = 'COMMIT';
        });
        $db->method('rollBackTrans')->willReturnCallback(function () use (&$calls): void {
            $calls[] = 'ROLLBACK';
        });
        $itemRepo->method('deleteAllForCollection')->willReturnCallback(
            function () use (&$calls): void {
                $calls[] = 'DELETE-ITEMS';
            }
        );
        $collectionRepo->method('delete')->willThrowException(
            new \RuntimeException('delete-leg-failed')
        );

        $manager = new CollectionManager(
            $collectionRepo,
            $itemRepo,
            $engine,
            $playlistRepo,
            $this->createMock(ItemRepository::class),
            $db
        );

        try {
            $manager->delete('col-1');
            self::fail('the original failure must propagate unchanged');
        } catch (\RuntimeException $e) {
            self::assertSame('delete-leg-failed', $e->getMessage());
        }

        self::assertSame(['BEGIN', 'DELETE-ITEMS', 'ROLLBACK'], $calls);
    }

    public function testFindByIdReturnsCollection(): void
    {
        $db = $this->createMock(Connection::class);
        $collectionRepo = $this->createMock(CollectionRepository::class);
        $itemRepo = $this->createMock(CollectionItemRepository::class);
        $itemRepository = $this->createMock(ItemRepository::class);
        $engine = new SmartPlaylistEngine($itemRepository);
        $playlistRepo = new SmartPlaylistRepository($db);
        $mediaItemRepo = $this->createMock(ItemRepository::class);

        $collection = new Collection(
            id: 'col-1',
            name: 'My Collection',
            libraryId: 'lib-1',
            smartPlaylistId: null,
            parentId: null,
        );

        $collectionRepo->method('findById')
            ->with('col-1')
            ->willReturn($collection);

        $manager = new CollectionManager(
            $collectionRepo,
            $itemRepo,
            $engine,
            $playlistRepo,
            $mediaItemRepo,
            $db
        );

        $result = $manager->findById('col-1');

        $this->assertInstanceOf(Collection::class, $result);
        $this->assertEquals('col-1', $result->id);
    }
}
