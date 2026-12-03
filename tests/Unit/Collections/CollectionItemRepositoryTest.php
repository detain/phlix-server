<?php

namespace Phlix\Tests\Unit\Collections;

use PHPUnit\Framework\TestCase;
use Phlix\Collections\CollectionItemRepository;
use Workerman\MySQL\Connection;

class CollectionItemRepositoryTest extends TestCase
{
    public function testCanCreateCollectionItemRepository(): void
    {
        $db = $this->createMock(Connection::class);
        $repo = new CollectionItemRepository($db);

        $this->assertInstanceOf(CollectionItemRepository::class, $repo);
    }

    public function testInsertThenFindMediaIdsReturnsSame(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->stringContains('INSERT INTO collection_items'),
                $this->callback(function ($params) {
                    return count($params) === 4
                        && $params[0] === 'col-1'
                        && $params[1] === 'media-1'
                        && $params[2] === 0;
                })
            );

        $db->method('query')->willReturn([]);

        $repo = new CollectionItemRepository($db);
        $repo->insert('col-1', 'media-1', 0);
    }

    public function testDeleteRemovesRow(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->stringContains('DELETE FROM collection_items WHERE collection_id'),
                $this->callback(function ($params) {
                    return count($params) === 2
                        && $params[0] === 'col-1'
                        && $params[1] === 'media-1';
                })
            );

        $db->method('query')->willReturn([]);

        $repo = new CollectionItemRepository($db);
        $repo->delete('col-1', 'media-1');
    }

    public function testDeleteAllForCollection(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->stringContains('DELETE FROM collection_items WHERE collection_id'),
                $this->callback(function ($params) {
                    return count($params) === 1 && $params[0] === 'col-1';
                })
            );

        $db->method('query')->willReturn([]);

        $repo = new CollectionItemRepository($db);
        $repo->deleteAllForCollection('col-1');
    }

    public function testCountForCollection(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([
            ['cnt' => 5],
        ]);

        $repo = new CollectionItemRepository($db);
        $result = $repo->countForCollection('col-1');

        $this->assertEquals(5, $result);
    }

    public function testCountForCollectionReturnsZeroWhenEmpty(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);

        $repo = new CollectionItemRepository($db);
        $result = $repo->countForCollection('col-1');

        $this->assertEquals(0, $result);
    }

    public function testFindMediaItemIdsForCollection(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([
            ['media_item_id' => 'media-1'],
            ['media_item_id' => 'media-2'],
            ['media_item_id' => 'media-3'],
        ]);

        $repo = new CollectionItemRepository($db);
        $result = $repo->findMediaItemIdsForCollection('col-1');

        $this->assertCount(3, $result);
        $this->assertEquals('media-1', $result[0]);
        $this->assertEquals('media-2', $result[1]);
        $this->assertEquals('media-3', $result[2]);
    }

    public function testFindMediaItemIdsForCollectionAppliesClampedLimit(): void
    {
        $captured = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /** @param list<mixed> $params */
            function (string $sql, array $params) use (&$captured): array {
                $captured[] = [$sql, $params];
                return [];
            }
        );

        $repo = new CollectionItemRepository($db);
        $repo->findMediaItemIdsForCollection('c', 99999999);
        $repo->findMediaItemIdsForCollection('c', 0);
        $repo->findMediaItemIdsForCollection('c');

        // phlix-server-library-051: the clamped cap rides a bound LIMIT ?
        // placeholder (estate parameterized-query law, precedent: LIMIT ? in
        // WatchHistoryService/DashboardService), never string concatenation.
        $this->assertStringContainsString('LIMIT ?', $captured[0][0]);
        $this->assertStringNotContainsString(
            'LIMIT ' . (CollectionItemRepository::DETAIL_ROW_CEILING + 1),
            $captured[0][0]
        );
        $this->assertSame(CollectionItemRepository::DETAIL_ROW_CEILING + 1, $captured[0][1][1]);
        $this->assertStringContainsString('LIMIT ?', $captured[1][0]);
        $this->assertStringNotContainsString('LIMIT 1', $captured[1][0]);
        $this->assertSame(1, $captured[1][1][1]);
        $this->assertStringNotContainsString('LIMIT', $captured[2][0]);
        $this->assertCount(1, $captured[2][1], 'null limit stays unbounded with no extra placeholder');
    }

    public function testFindMediaItemIdsForCollectionReturnsEmptyWhenNoItems(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);

        $repo = new CollectionItemRepository($db);
        $result = $repo->findMediaItemIdsForCollection('col-1');

        $this->assertCount(0, $result);
    }

    public function testExistsInCollectionReturnsTrue(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([['1' => 1]]);

        $repo = new CollectionItemRepository($db);
        $result = $repo->existsInCollection('col-1', 'media-1');

        $this->assertTrue($result);
    }

    public function testExistsInCollectionReturnsFalse(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);

        $repo = new CollectionItemRepository($db);
        $result = $repo->existsInCollection('col-1', 'media-1');

        $this->assertFalse($result);
    }

    public function testGetMaxSortOrder(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([
            ['max_order' => 10],
        ]);

        $repo = new CollectionItemRepository($db);
        $result = $repo->getMaxSortOrder('col-1');

        $this->assertEquals(10, $result);
    }

    // ---- L5 + batching: applyMemberDiff transactional semantics -------------

    public function testApplyMemberDiffWrapsAddsAndRemovesInOneTransaction(): void
    {
        $log = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /** @param list<mixed> $params */
            function (string $sql, array $params) use (&$log): array {
                $log[] = [str_starts_with(trim($sql), 'INSERT') ? 'INSERT' : 'DELETE', $params, $sql];
                return [];
            }
        );
        $db->expects($this->once())->method('beginTrans');
        $db->expects($this->once())->method('commitTrans');
        $db->expects($this->never())->method('rollBackTrans');

        $repo = new CollectionItemRepository($db);
        $repo->applyMemberDiff('col-1', ['media-2', 'media-3'], ['media-1'], 5);

        // phlix-server-library-027: the diff rides batch statements — one
        // multi-row INSERT plus one IN-list DELETE — inside the SAME single
        // transaction that L5 atomicity always required.
        $this->assertCount(2, $log, 'one batch insert + one batch delete, not a round-trip per row');
        $this->assertSame('INSERT', $log[0][0]);
        $this->assertSame('DELETE', $log[1][0]);
        $this->assertSame(2, substr_count($log[0][2], '(?, ?, ?, ?)'), 'both adds ride one multi-row statement');
        // sort_order offsets from startSortOrder in add order
        $this->assertSame('media-2', $log[0][1][1]);
        $this->assertSame(5, $log[0][1][2]);
        $this->assertSame('media-3', $log[0][1][5]);
        $this->assertSame(6, $log[0][1][6]);
        // the delete carries the collection first, then the removed ids as IN params
        $this->assertSame('col-1', $log[1][1][0]);
        $this->assertSame('media-1', $log[1][1][1]);
    }

    public function testApplyMemberDiffHundredMemberDiffUsesBatchRoundTrips(): void
    {
        $log = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /** @param list<mixed> $params */
            function (string $sql, array $params) use (&$log): array {
                $log[] = [str_starts_with(trim($sql), 'INSERT') ? 'INSERT' : 'DELETE', $params, $sql];
                return [];
            }
        );

        $toAdd = [];
        $toRemove = [];
        for ($i = 0; $i < 100; $i++) {
            $toAdd[] = "add-$i";
            $toRemove[] = "rem-$i";
        }

        $repo = new CollectionItemRepository($db);
        $repo->applyMemberDiff('col-1', $toAdd, $toRemove, 1);

        // Acceptance (-027): a 100-member diff is one multi-row insert +
        // chunked deletes — 2 round-trips, never 200.
        $this->assertCount(2, $log);
        $this->assertSame(['INSERT', 'DELETE'], array_column($log, 0));
        $this->assertSame(100, substr_count($log[0][2], '(?, ?, ?, ?)'));
        $this->assertCount(400, $log[0][1], '4 bindings per added row');
        // add order and the sort_order sequence survive batching
        foreach ([0, 42, 99] as $i) {
            $this->assertSame("add-$i", $log[0][1][4 * $i + 1]);
            $this->assertSame(1 + $i, $log[0][1][4 * $i + 2]);
        }
        $this->assertSame(101, substr_count($log[1][2], '?'), 'collection_id + 100 IN placeholders');
        $this->assertCount(101, $log[1][1]);
        $this->assertSame('rem-0', $log[1][1][1]);
        $this->assertSame('rem-99', $log[1][1][100]);
    }

    public function testApplyMemberDiffChunksRoundTheMemberDiffChunkSize(): void
    {
        $log = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /** @param list<mixed> $params */
            function (string $sql, array $params) use (&$log): array {
                $log[] = [str_starts_with(trim($sql), 'INSERT') ? 'INSERT' : 'DELETE', $params, $sql];
                return [];
            }
        );

        // 500 members per statement is the estate chunk precedent
        // (HYDRATE_CHUNK); the member-diff chunk mirrors it. 600 members
        // therefore split into full chunk + remainder on each side.
        $toAdd = [];
        $toRemove = [];
        for ($i = 0; $i < 600; $i++) {
            $toAdd[] = "add-$i";
            $toRemove[] = "rem-$i";
        }

        $repo = new CollectionItemRepository($db);
        $repo->applyMemberDiff('col-1', $toAdd, $toRemove, 1);

        $this->assertCount(4, $log);
        $this->assertSame(['INSERT', 'INSERT', 'DELETE', 'DELETE'], array_column($log, 0));
        $this->assertSame(500, substr_count($log[0][2], '(?, ?, ?, ?)'));
        $this->assertSame(100, substr_count($log[1][2], '(?, ?, ?, ?)'));
        // sort order continues across the chunk boundary
        $this->assertSame('add-500', $log[1][1][1]);
        $this->assertSame(501, $log[1][1][2], 'first row of the second chunk continues at start+500');
        $this->assertSame(501, substr_count($log[2][2], '?'), 'collection_id + 500 IN placeholders');
        $this->assertSame(101, substr_count($log[3][2], '?'));
        $this->assertSame('rem-500', $log[3][1][1]);
    }

    public function testApplyMemberDiffOneSidedDiffIssuesOnlyItsOwnStatement(): void
    {
        $log = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /** @param list<mixed> $params */
            function (string $sql, array $params) use (&$log): array {
                $log[] = [str_starts_with(trim($sql), 'INSERT') ? 'INSERT' : 'DELETE', $params, $sql];
                return [];
            }
        );
        $db->expects($this->exactly(2))->method('beginTrans');
        $db->expects($this->exactly(2))->method('commitTrans');
        $db->expects($this->never())->method('rollBackTrans');

        $repo = new CollectionItemRepository($db);
        $repo->applyMemberDiff('col-1', ['media-2'], [], 1);
        $repo->applyMemberDiff('col-1', [], ['media-1'], 1);

        // Shape guard: an empty side must never emit a degenerate empty
        // batchInsert or an `IN ()` statement.
        $this->assertSame(['INSERT', 'DELETE'], array_column($log, 0));
    }

    public function testApplyMemberDiffRollsBackAndRethrowsOnStatementFailure(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, array $params): array {
                // The item id lives in the bound params, not the SQL text.
                if (($params[1] ?? null) === 'media-bad') {
                    throw new \RuntimeException('simulated statement failure');
                }
                return [];
            }
        );
        $db->expects($this->once())->method('beginTrans');
        $db->expects($this->never())->method('commitTrans');
        $db->expects($this->once())->method('rollBackTrans');

        $repo = new CollectionItemRepository($db);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('simulated statement failure');

        $repo->applyMemberDiff('col-1', ['media-bad'], ['media-1'], 1);
    }

    public function testApplyMemberDiffNoOpOnEmptyDiffOpensNoTransaction(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->never())->method('query');
        $db->expects($this->never())->method('beginTrans');

        $repo = new CollectionItemRepository($db);
        $repo->applyMemberDiff('col-1', [], [], 1);
    }

    /**
     * M-SERVER-07 shape pin: insert() must carry the ON DUPLICATE KEY UPDATE
     * no-op arm. On the parent commit the plain INSERT made a re-add raise
     * MySQL 1062 → HTTP 500; the self-assignment survivor clause (estate
     * idiom per WatchHistory::record()) makes the duplicate structurally
     * impossible. Red on the parent because the statement has no ODKU arm.
     */
    public function testInsertStatementCarriesTheOnDuplicateKeyNoOpArm(): void
    {
        $statements = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, array $params) use (&$statements): array {
                $statements[] = $sql;
                return [];
            }
        );

        $repo = new CollectionItemRepository($db);
        $repo->insert('col-1', 'media-1', 7);

        $this->assertCount(1, $statements);
        $this->assertStringContainsString('INSERT INTO collection_items', $statements[0]);
        $this->assertStringContainsString('ON DUPLICATE KEY UPDATE', $statements[0]);
        $this->assertStringContainsString(
            'media_item_id = new_row.media_item_id',
            $statements[0],
            'the survivor clause must be the self-assignment no-op — re-adding must not re-order or re-stamp the row (W2-UPSERT: the unit thread renders the row-alias arm; UpsertSyntax::adapt() restores this exact legacy leg text on MariaDB)'
        );
    }

    /**
     * M-SERVER-07 shape pin: batchInsert() carries the same no-op arm, so one
     * duplicate tuple can never fail the whole multi-row statement (on the
     * parent the entire bulk add died on 1062 and even fresh items were lost).
     */
    public function testBatchInsertStatementCarriesTheOnDuplicateKeyNoOpArm(): void
    {
        $statements = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, array $params) use (&$statements): array {
                $statements[] = $sql;
                return [];
            }
        );

        $repo = new CollectionItemRepository($db);
        $repo->batchInsert('col-1', [
            ['mediaItemId' => 'media-1', 'sortOrder' => 1],
            ['mediaItemId' => 'media-2', 'sortOrder' => 2],
        ]);

        $this->assertCount(1, $statements, 'batch insert must stay a single multi-row statement');
        $this->assertStringContainsString('INSERT INTO collection_items', $statements[0]);
        $this->assertStringContainsString('ON DUPLICATE KEY UPDATE', $statements[0]);
        $this->assertStringContainsString(
            'media_item_id = new_row.media_item_id',
            $statements[0],
            'the survivor clause must be the self-assignment no-op — duplicates must not re-order or re-stamp rows (row-alias arm; the MariaDB arm via adapt() is byte-identical to the retired VALUES() leg)'
        );
    }

    /**
     * M-SERVER-07 bind-shape pin: the ODKU arm adds NO extra placeholder —
     * still exactly 4 params per row (collection_id, media_item_id,
     * sort_order, added_at). Guards against "fixing" the no-op with a bound
     * literal that would change the binding contract every caller relies on.
     */
    public function testDuplicateSafeInsertAddsNoExtraBoundParams(): void
    {
        $params = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, array $bound) use (&$params): array {
                $params[] = $bound;
                return [];
            }
        );

        $repo = new CollectionItemRepository($db);
        $repo->insert('col-1', 'media-1', 7);

        $this->assertCount(1, $params);
        $this->assertCount(
            4,
            $params[0],
            'self-assignment survivor must reuse the already-bound value, no new placeholder'
        );
    }
}
