<?php

namespace Phlix\Tests\Unit\Media\Library;

use PHPUnit\Framework\TestCase;
use Phlix\Media\Library\ItemRepository;
use Phlix\Media\MediaAsset\MediaAssetArtifactPruner;
use Phlix\Server\Http\RequestContext;
use Phlix\Stats\StatsCollector;
use Workerman\MySQL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

class ItemRepositoryTest extends TestCase
{
    /** @var list<string> Temp roots created by artifact-pruner tests. */
    private array $tempRoots = [];

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->tempRoots as $root) {
            $this->removeDirectory($root);
        }

        $this->tempRoots = [];
    }

    private function removeDirectory(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (array_diff(scandir($dir) ?: [], ['.', '..']) as $entry) {
            $path = $dir . '/' . $entry;
            is_dir($path) ? $this->removeDirectory($path) : unlink($path);
        }
        rmdir($dir);
    }

    private function makeTempRoot(): string
    {
        $root = sys_get_temp_dir() . '/item_repo_prune_' . uniqid('', true);
        $this->tempRoots[] = $root;
        mkdir($root . '/chapters', 0755, true);
        mkdir($root . '/trickplay', 0755, true);

        return $root;
    }

    public function testCanCreateItemRepository(): void
    {
        $db = $this->createMock(Connection::class);
        $repo = new ItemRepository($db);

        $this->assertInstanceOf(ItemRepository::class, $repo);
    }

    public function testCreateScrubsInvalidUtf8InNameAndPath(): void
    {
        // Regression: a name/path with invalid UTF-8 bytes must be scrubbed to
        // valid UTF-8 before the INSERT, else MySQL rejects it with error 1366
        // ("Incorrect string value") on the utf8mb4 column.
        //
        // create() also syncs the media_item_genres join table (migration 051)
        // after the main INSERT — captured here only, so this test still
        // isolates the main INSERT's params regardless of that extra call.
        $captured = null;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql, $params = []) use (&$captured) {
            if (str_starts_with(trim($sql), 'INSERT INTO media_items')) {
                $captured = $params;
            }
            return [];
        });

        $repo = new ItemRepository($db);
        $repo->create([
            'id'         => 'item-1',
            'library_id' => 'lib-1',
            'name'       => "\x9CGallavich!",         // lone continuation byte
            'type'       => 'episode',
            'path'       => "/m/\x9CGallavich!.mkv",
        ]);

        $this->assertIsArray($captured);
        $this->assertTrue(mb_check_encoding($captured[3], 'UTF-8'), 'name must be valid UTF-8');
        $this->assertTrue(mb_check_encoding($captured[5], 'UTF-8'), 'path must be valid UTF-8');
        $this->assertSame('Gallavich!', $captured[3]);
        $this->assertSame('/m/Gallavich!.mkv', $captured[5]);
    }

    public function testCreatePreservesValidUtf8NameUntouched(): void
    {
        $captured = null;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql, $params = []) use (&$captured) {
            if (str_starts_with(trim($sql), 'INSERT INTO media_items')) {
                $captured = $params;
            }
            return [];
        });

        $repo = new ItemRepository($db);
        $valid = "\u{201C}Gallavich!\u{201D}"; // curly quotes — valid UTF-8
        $repo->create([
            'id'         => 'item-1',
            'library_id' => 'lib-1',
            'name'       => $valid,
            'type'       => 'episode',
            'path'       => '/m/x.mkv',
        ]);

        $this->assertIsArray($captured);
        $this->assertSame($valid, $captured[3], 'valid UTF-8 must pass through unchanged');
    }

    public function testCreateRecordsItemAddedChangeWhenCollectorWired(): void
    {
        $db = $this->createMock(Connection::class);
        $stats = $this->createMock(StatsCollector::class);
        $stats->expects($this->once())
            ->method('recordLibraryChange')
            ->with('item_added', 'item-7', 'lib-1');

        $repo = new ItemRepository($db, $stats);
        $id = $repo->create([
            'id' => 'item-7',
            'library_id' => 'lib-1',
            'name' => 'Test',
            'type' => 'movie',
            'path' => '/m/t.mkv',
        ]);

        $this->assertSame('item-7', $id);
    }

    public function testDeleteRecordsItemRemovedChangeWithLibraryId(): void
    {
        $db = $this->createMock(Connection::class);
        // The pre-delete SELECT resolves the owning library.
        $db->method('query')->willReturn([['library_id' => 'lib-9']]);

        $stats = $this->createMock(StatsCollector::class);
        $stats->expects($this->once())
            ->method('recordLibraryChange')
            ->with('item_removed', 'item-9', 'lib-9');

        (new ItemRepository($db, $stats))->delete('item-9');
    }

    public function testDeleteByLibraryRecordsSingleAggregateChange(): void
    {
        $db = $this->createMock(Connection::class);
        $stats = $this->createMock(StatsCollector::class);
        $stats->expects($this->once())
            ->method('recordLibraryChange')
            ->with('library_cleared', null, 'lib-3');

        (new ItemRepository($db, $stats))->deleteByLibrary('lib-3');
    }

    public function testDeletePrunesDerivedMediaAssetDirectories(): void
    {
        $root = $this->makeTempRoot();
        mkdir($root . '/chapters/item-9', 0755, true);
        mkdir($root . '/trickplay/item-9', 0755, true);
        file_put_contents($root . '/chapters/item-9/0.jpg', 'stale');
        file_put_contents($root . '/trickplay/item-9/sprite.jpg', 'stale');

        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([['library_id' => 'lib-1']]);

        (new ItemRepository($db, null, new MediaAssetArtifactPruner($root)))->delete('item-9');

        $this->assertDirectoryDoesNotExist($root . '/chapters/item-9', 'finding library-018: item delete removes the chapter thumb subtree');
        $this->assertDirectoryDoesNotExist($root . '/trickplay/item-9', 'finding library-018: item delete removes the trickplay subtree');
    }

    public function testDeleteByLibraryPrunesEveryBatchId(): void
    {
        $root = $this->makeTempRoot();
        foreach (['item-9001', 'item-9002', 'item-other'] as $id) {
            mkdir($root . '/chapters/' . $id, 0755, true);
            mkdir($root . '/trickplay/' . $id, 0755, true);
            file_put_contents($root . '/chapters/' . $id . '/0.jpg', 'stale');
            file_put_contents($root . '/trickplay/' . $id . '/sprite.jpg', 'stale');
        }

        $db = $this->createMock(Connection::class);
        $selected = 0;
        $db->method('query')->willReturnCallback(
            static function () use (&$selected) {
                $selected++;

                return $selected === 1
                    ? [['id' => 'item-9001'], ['id' => 'item-9002']]
                    : [];
            },
        );

        (new ItemRepository($db, null, new MediaAssetArtifactPruner($root)))->deleteByLibrary('lib-3');

        foreach (['item-9001', 'item-9002'] as $id) {
            $this->assertDirectoryDoesNotExist($root . '/chapters/' . $id);
            $this->assertDirectoryDoesNotExist($root . '/trickplay/' . $id);
        }

        $this->assertDirectoryExists($root . '/chapters/item-other', 'only the cleared library\'s rows are walked — a foreign item subtree survives');
    }

    public function testCreateWithoutCollectorDoesNotThrow(): void
    {
        $db = $this->createMock(Connection::class);
        $repo = new ItemRepository($db); // no collector — recording is a no-op

        $this->assertSame(
            'item-1',
            $repo->create([
                'id' => 'item-1',
                'library_id' => 'lib-1',
                'name' => 'Test',
                'type' => 'movie',
                'path' => '/m/t.mkv',
            ]),
        );
    }

    public function testFindByIdReturnsNullWhenNotFound(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);

        $repo = new ItemRepository($db);
        $result = $repo->findById('non-existent-id');

        $this->assertNull($result);
    }

    public function testFindByIdReturnsItemWhenFound(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([
            [
                'id' => 'test-id',
                'name' => 'Test Movie',
                'type' => 'movie',
                'library_id' => 'lib-1',
                'path' => '/movies/test.mkv',
                'metadata_json' => '{}',
            ]
        ]);

        $repo = new ItemRepository($db);
        $result = $repo->findById('test-id');

        $this->assertIsArray($result);
        $this->assertEquals('test-id', $result['id']);
        $this->assertEquals('Test Movie', $result['name']);
    }

    public function testFindByPathReturnsNullWhenNotFound(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);

        $repo = new ItemRepository($db);
        $result = $repo->findByPath('/non/existent/path');

        $this->assertNull($result);
    }

    public function testFindByPathReturnsItemWhenFound(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([
            [
                'id' => 'test-id',
                'name' => 'Test Movie',
                'type' => 'movie',
                'library_id' => 'lib-1',
                'path' => '/movies/test.mkv',
                'metadata_json' => '{"year": 2020}',
            ]
        ]);

        $repo = new ItemRepository($db);
        $result = $repo->findByPath('/movies/test.mkv');

        $this->assertIsArray($result);
        $this->assertEquals('/movies/test.mkv', $result['path']);
        $this->assertEquals(['year' => 2020], $result['metadata']);
    }

    /**
     * SV-0.8: the single-row {@see ItemRepository::findByPath()} must issue an
     * index-friendly `library_id = ? AND path_hash = ? AND path = ?` query when
     * a libraryId is supplied — leading with library_id so the composite
     * `(library_id, path_hash)` unique index is usable, and keeping the raw
     * `path` as a collision tiebreak. The SHA1 of the path is bound, not the
     * raw path, for the hash column.
     */
    public function testFindByPathUsesLibraryScopedPathHashIndexQuery(): void
    {
        $capturedSql = '';
        $capturedParams = null;

        $db = $this->createMock(Connection::class);
        // Return a matching row from the fast path_hash pass so the raw-path
        // fallback pass is skipped and exactly ONE query is issued on a hit.
        $db->expects($this->once())
            ->method('query')
            ->willReturnCallback(function (string $sql, $params = []) use (&$capturedSql, &$capturedParams) {
                $capturedSql = $sql;
                $capturedParams = $params;
                return [[
                    'id' => 'movie-1',
                    'path' => '/movies/test.mkv',
                    'type' => 'movie',
                    'library_id' => 'lib-1',
                    'metadata_json' => '{}',
                ]];
            });

        $repo = new ItemRepository($db);
        $repo->findByPath('/movies/test.mkv', 'lib-1');

        $this->assertStringContainsString(
            'WHERE library_id = ? AND path_hash = ? AND path = ?',
            $capturedSql,
            'library-scoped findByPath must lead with library_id so the composite index is usable'
        );
        $this->assertSame(
            ['lib-1', sha1('/movies/test.mkv'), '/movies/test.mkv'],
            $capturedParams,
            'binds library id, then SHA1(path), then the raw path tiebreak'
        );
    }

    /**
     * SV-0.8 HIGH-finding regression: a NON-deduped type (series/season/image/
     * audiobook/track) has a NULL generated `path_hash`, so `path_hash = SHA1(?)`
     * NEVER matches it (`NULL = <hash>` is never true in SQL). findByPath MUST
     * fall back to a raw `path = ?` lookup so those rows are still found — before
     * this fix the fast pass silently missed them and the scanner forked a fresh
     * DUPLICATE container/item on every rescan (no unique constraint catches a
     * NULL-hash path, since NULLs never collide in a unique index).
     */
    public function testFindByPathFallsBackToRawPathForNullHashRow(): void
    {
        $queries = [];

        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql, $params = []) use (&$queries) {
            $queries[] = ['sql' => $sql, 'params' => $params];
            // Fast path_hash pass finds nothing — a NULL-hash row is invisible to it.
            if (str_contains($sql, 'path_hash')) {
                return [];
            }
            // Raw-path fallback pass resolves the season container by exact path.
            return [[
                'id' => 'season-1',
                'path' => 'season:lib-1:some-show:1',
                'type' => 'season',
                'library_id' => 'lib-1',
                'parent_id' => 'series-1',
                'metadata_json' => '{"season": 1}',
            ]];
        });

        $repo = new ItemRepository($db);
        $result = $repo->findByPath('season:lib-1:some-show:1', 'lib-1');

        $this->assertIsArray($result, 'a NULL-path_hash row must be resolved via the raw-path fallback');
        $this->assertSame('season-1', $result['id']);
        $this->assertCount(2, $queries, 'fast path_hash pass, then the raw-path fallback pass');
        $this->assertStringContainsString('path_hash = ?', $queries[0]['sql'], 'pass 1 is the indexed hash lookup');
        $this->assertStringNotContainsString('path_hash', $queries[1]['sql'], 'pass 2 is a raw-path lookup');
        $this->assertStringContainsString(
            'WHERE library_id = ? AND path = ?',
            $queries[1]['sql'],
            'the fallback stays scoped to library_id (an index range, not a full scan)'
        );
        $this->assertSame(['lib-1', 'season:lib-1:some-show:1'], $queries[1]['params']);
    }

    /**
     * SV-0.8: the fast pass short-circuits — when the indexed `path_hash` lookup
     * resolves the row (a deduped type), the raw-path fallback pass must NOT run,
     * so the common case stays a single indexed query.
     */
    public function testFindByPathSkipsFallbackWhenFastPassResolves(): void
    {
        $queryCount = 0;

        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql) use (&$queryCount) {
            $queryCount++;
            return [[
                'id' => 'movie-1',
                'path' => '/movies/test.mkv',
                'type' => 'movie',
                'library_id' => 'lib-1',
                'metadata_json' => '{}',
            ]];
        });

        $repo = new ItemRepository($db);
        $repo->findByPath('/movies/test.mkv', 'lib-1');

        $this->assertSame(1, $queryCount, 'a deduped-type hit must issue exactly one (indexed) query');
    }

    /**
     * S8: an empty path list must never reach the database — a malformed
     * `IN ()` clause would otherwise be sent to MySQL.
     */
    public function testFindPathsMapReturnsEmptyArrayWithoutQueryingForEmptyInput(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->never())->method('query');

        $repo = new ItemRepository($db);

        $this->assertSame([], $repo->findPathsMap([]));
    }

    /**
     * S8: findPathsMap() issues exactly ONE query for N paths (not N queries)
     * — the batch/N+1-prevention contract — with correctly-ordered
     * placeholders and the paths bound positionally in the given order.
     */
    public function testFindPathsMapIssuesExactlyOneQueryWithCorrectPlaceholdersAndBindings(): void
    {
        $capturedSql = '';
        $capturedParams = null;
        $callCount = 0;

        $db = $this->createMock(Connection::class);
        // Resolve every path in the fast path_hash pass so the raw-path fallback
        // pass never runs — the batch stays a single query for N deduped paths.
        $db->expects($this->once())
            ->method('query')
            ->willReturnCallback(function (string $sql, $params = []) use (&$capturedSql, &$capturedParams, &$callCount) {
                $callCount++;
                $capturedSql = $sql;
                $capturedParams = $params;
                return [
                    ['id' => 'a', 'path' => '/a.mkv', 'type' => 'movie', 'metadata_json' => '{}'],
                    ['id' => 'b', 'path' => '/b.mkv', 'type' => 'movie', 'metadata_json' => '{}'],
                    ['id' => 'c', 'path' => '/c.mkv', 'type' => 'movie', 'metadata_json' => '{}'],
                ];
            });

        $repo = new ItemRepository($db);
        $repo->findPathsMap(['/a.mkv', '/b.mkv', '/c.mkv']);

        $this->assertSame(1, $callCount, 'exactly one query for N paths, not N queries');
        $this->assertStringContainsString('WHERE path_hash IN (?,?,?)', $capturedSql);
        $this->assertSame([sha1('/a.mkv'), sha1('/b.mkv'), sha1('/c.mkv')], $capturedParams);
    }

    /**
     * SV-0.8: when a libraryId is supplied the predicate must lead with
     * `library_id = ?` so the composite `(library_id, path_hash)` unique index
     * (migration 072) is used left-prefix-first — an index scan, not a full
     * table scan. The library id is bound FIRST, ahead of the SHA1 hashes, in
     * the repo's positional-parameter convention.
     */
    public function testFindPathsMapScopesToLibraryAndUsesPathHashIndex(): void
    {
        $capturedSql = '';
        $capturedParams = null;

        $db = $this->createMock(Connection::class);
        // Resolve both paths in the fast pass so the fallback pass is skipped and
        // exactly one (library-scoped, indexed) query is issued.
        $db->expects($this->once())
            ->method('query')
            ->willReturnCallback(function (string $sql, $params = []) use (&$capturedSql, &$capturedParams) {
                $capturedSql = $sql;
                $capturedParams = $params;
                return [
                    ['id' => 'a', 'path' => '/a.mkv', 'type' => 'movie', 'metadata_json' => '{}'],
                    ['id' => 'b', 'path' => '/b.mkv', 'type' => 'movie', 'metadata_json' => '{}'],
                ];
            });

        $repo = new ItemRepository($db);
        $repo->findPathsMap(['/a.mkv', '/b.mkv'], 'lib-1');

        // library_id leads the predicate, path_hash IN (...) follows.
        $this->assertStringContainsString(
            'WHERE library_id = ? AND path_hash IN (?,?)',
            $capturedSql,
            'library-scoped lookup must lead with library_id so the composite index is usable'
        );
        $this->assertSame(
            ['lib-1', sha1('/a.mkv'), sha1('/b.mkv')],
            $capturedParams,
            'library id binds first, then one SHA1 per path, positionally'
        );
    }

    /**
     * SV-0.8: the raw-path equality tiebreak. A row returned by the hash
     * predicate whose actual `path` is NOT in the requested input list (the
     * astronomically rare SHA1 collision, or a scoping artifact) must be
     * excluded from the map — hash membership alone is not trusted.
     */
    public function testFindPathsMapExcludesRowsWhoseRawPathIsNotRequested(): void
    {
        $db = $this->createMock(Connection::class);
        // The DB (hypothetically) returns a row for a path we did NOT ask for.
        $db->method('query')->willReturn([
            [
                'id' => 'collision',
                'path' => '/some/other/path.mkv',
                'type' => 'movie',
                'metadata_json' => '{}',
            ],
        ]);

        $repo = new ItemRepository($db);
        $map = $repo->findPathsMap(['/a.mkv', '/b.mkv'], 'lib-1');

        $this->assertSame([], $map, 'a row whose raw path was not requested must be dropped');
    }

    /**
     * SV-0.8 HIGH-finding regression (batch path): findPathsMap must resolve
     * NON-deduped rows (NULL `path_hash`) via a second raw-path pass over the
     * paths the hash pass did not resolve — otherwise a photo/audiobook/music
     * library gets a FULL DUPLICATE item set on every rescan (the batch reports
     * every existing NULL-hash row as "absent" and the scanner re-creates it).
     */
    public function testFindPathsMapFallsBackToRawPathForNullHashRows(): void
    {
        $queries = [];

        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql, $params = []) use (&$queries) {
            $queries[] = ['sql' => $sql, 'params' => $params];
            // Fast path_hash IN pass sees nothing — photo rows hash to NULL.
            if (str_contains($sql, 'path_hash')) {
                return [];
            }
            // Raw-path fallback resolves the existing photo rows by exact path.
            return [
                ['id' => 'img-a', 'path' => '/photos/a.jpg', 'type' => 'photo', 'metadata_json' => '{}'],
                ['id' => 'img-b', 'path' => '/photos/b.jpg', 'type' => 'photo', 'metadata_json' => '{}'],
            ];
        });

        $repo = new ItemRepository($db);
        $map = $repo->findPathsMap(['/photos/a.jpg', '/photos/b.jpg'], 'lib-img');

        $this->assertCount(2, $map, 'both NULL-hash rows resolved via the raw-path fallback pass');
        $this->assertArrayHasKey('/photos/a.jpg', $map);
        $this->assertArrayHasKey('/photos/b.jpg', $map);
        $this->assertCount(2, $queries, 'fast path_hash pass, then the raw-path fallback pass');
        $this->assertStringContainsString(
            'WHERE library_id = ? AND path IN (?,?)',
            $queries[1]['sql'],
            'the fallback re-probes only unresolved paths, scoped to the library'
        );
        $this->assertSame(['lib-img', '/photos/a.jpg', '/photos/b.jpg'], $queries[1]['params']);
    }

    /**
     * SV-0.8: the fallback pass must re-probe ONLY the paths the hash pass left
     * unresolved (a mixed batch of a deduped movie + a NULL-hash photo) — the
     * deduped row is already in the map, so the second query is bounded to the
     * remainder and never re-fetches an already-resolved path.
     */
    public function testFindPathsMapFallbackReProbesOnlyUnresolvedPaths(): void
    {
        $queries = [];

        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql, $params = []) use (&$queries) {
            $queries[] = ['sql' => $sql, 'params' => $params];
            if (str_contains($sql, 'path_hash')) {
                // The deduped movie resolves in the fast pass.
                return [['id' => 'mov', 'path' => '/movies/m.mkv', 'type' => 'movie', 'metadata_json' => '{}']];
            }
            // Only the NULL-hash photo is left for the fallback pass.
            return [['id' => 'img', 'path' => '/photos/p.jpg', 'type' => 'photo', 'metadata_json' => '{}']];
        });

        $repo = new ItemRepository($db);
        $map = $repo->findPathsMap(['/movies/m.mkv', '/photos/p.jpg'], 'lib-1');

        $this->assertCount(2, $map);
        $this->assertArrayHasKey('/movies/m.mkv', $map);
        $this->assertArrayHasKey('/photos/p.jpg', $map);
        // The fallback pass binds ONLY the unresolved image path, not the movie.
        $this->assertSame(['lib-1', '/photos/p.jpg'], $queries[1]['params']);
        $this->assertStringContainsString('path IN (?)', $queries[1]['sql']);
    }

    /**
     * S8: the returned map is keyed by the row's `path` column (not by input
     * order/index), hydrated exactly like {@see ItemRepository::findByPath()}
     * (both `metadata_json` and decoded `metadata` present), and a path with
     * no matching row is simply ABSENT from the map (never a null entry).
     */
    public function testFindPathsMapKeysResultsByPathAndOmitsMissingPaths(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([
            [
                'id' => 'id-b',
                'path' => '/b.mkv',
                'type' => 'movie',
                'metadata_json' => '{"year": 2021}',
            ],
        ]);

        $repo = new ItemRepository($db);
        $map = $repo->findPathsMap(['/a.mkv', '/b.mkv', '/c.mkv']);

        $this->assertCount(1, $map);
        $this->assertArrayNotHasKey('/a.mkv', $map);
        $this->assertArrayNotHasKey('/c.mkv', $map);
        $this->assertArrayHasKey('/b.mkv', $map);
        $this->assertSame('id-b', $map['/b.mkv']['id']);
        $this->assertSame(['year' => 2021], $map['/b.mkv']['metadata']);
    }

    public function testFindTopLevelByCanonicalReturnsNullForEmptyKeyWithoutQuerying(): void
    {
        // An empty canonical key is never a meaningful match, so the method must
        // short-circuit and NOT hit the database at all (avoids collapsing every
        // unkeyable row together).
        $db = $this->createMock(Connection::class);
        $db->expects($this->never())->method('query');

        $repo = new ItemRepository($db);
        $this->assertNull($repo->findTopLevelByCanonical('lib-1', 'series', ''));
    }

    public function testFindTopLevelByCanonicalScopesQueryToLibraryTypeParentNullAndKey(): void
    {
        $capturedSql = null;
        $capturedParams = null;
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->callback(function ($sql) use (&$capturedSql): bool {
                    $capturedSql = $sql;
                    return true;
                }),
                $this->callback(function ($params) use (&$capturedParams): bool {
                    $capturedParams = $params;
                    return true;
                })
            )
            ->willReturn([
                [
                    'id' => 'series-1',
                    'name' => 'Hunter x Hunter',
                    'type' => 'series',
                    'library_id' => 'lib-1',
                    'parent_id' => null,
                    'path' => 'series:lib-1:hunter-x-hunter',
                    'metadata_json' => '{"canonical_key": "hunterxhunter"}',
                ],
            ]);

        $repo = new ItemRepository($db);
        $result = $repo->findTopLevelByCanonical('lib-1', 'series', 'hunterxhunter');

        $this->assertIsArray($result);
        $this->assertSame('series-1', $result['id']);
        $this->assertSame(['canonical_key' => 'hunterxhunter'], $result['metadata']);

        // Scoped correctly + parameterised with colon-free positional placeholders.
        // Since migration 043 the match reads the INDEXED `canonical_key` column
        // (the source of truth) directly — NOT a JSON_EXTRACT predicate (which
        // could never use the (library_id, type, canonical_key) index).
        $this->assertIsString($capturedSql);
        $this->assertStringContainsString('parent_id IS NULL', $capturedSql);
        $this->assertStringContainsString('library_id = ?', $capturedSql);
        $this->assertStringContainsString('type = ?', $capturedSql);
        $this->assertStringContainsString('canonical_key = ?', $capturedSql);
        $this->assertStringNotContainsString(
            'JSON_EXTRACT(metadata_json',
            $capturedSql,
            'must match the indexed column, not the JSON blob',
        );
        $this->assertStringNotContainsString(':', $capturedSql, 'placeholders must be colon-free');
        $this->assertSame(['lib-1', 'series', 'hunterxhunter'], $capturedParams);
    }

    public function testFindTopLevelByCanonicalReturnsNullWhenNoMatch(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);

        $repo = new ItemRepository($db);
        $this->assertNull($repo->findTopLevelByCanonical('lib-1', 'movie', 'nomatch:2020'));
    }

    public function testGetTopLevelByLibraryPagesParentlessRowsScopedAndOrdered(): void
    {
        // Real getTopLevelByLibrary() body: scoped to library + parent_id IS NULL,
        // stable id-ASC order (so paging never skips/repeats), colon-free
        // positional placeholders, LIMIT ? OFFSET ?, hydrated rows.
        $capturedSql = null;
        $capturedParams = null;
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->callback(function ($sql) use (&$capturedSql): bool {
                    $capturedSql = $sql;
                    return true;
                }),
                $this->callback(function ($params) use (&$capturedParams): bool {
                    $capturedParams = $params;
                    return true;
                })
            )
            ->willReturn([
                [
                    'id' => 'series-a',
                    'name' => 'Alpha',
                    'type' => 'series',
                    'library_id' => 'lib-1',
                    'parent_id' => null,
                    'metadata_json' => '{"canonical_key": "alpha"}',
                ],
                [
                    'id' => 'series-b',
                    'name' => 'Bravo',
                    'type' => 'series',
                    'library_id' => 'lib-1',
                    'parent_id' => null,
                    'metadata_json' => '{"year": 2011}',
                ],
            ]);

        $repo = new ItemRepository($db);
        $rows = $repo->getTopLevelByLibrary('lib-1', 2, 4);

        // Hydrated: each row carries a decoded 'metadata' array.
        $this->assertCount(2, $rows);
        $this->assertSame('series-a', $rows[0]['id']);
        $this->assertSame(['canonical_key' => 'alpha'], $rows[0]['metadata']);
        $this->assertSame(['year' => 2011], $rows[1]['metadata']);

        // SQL contract: scoped, ordered, paged, colon-free positional placeholders.
        $this->assertIsString($capturedSql);
        $this->assertStringContainsString('library_id = ?', $capturedSql);
        $this->assertStringContainsString('parent_id IS NULL', $capturedSql);
        $this->assertStringContainsString('ORDER BY id ASC', $capturedSql);
        $this->assertStringContainsString('LIMIT ? OFFSET ?', $capturedSql);
        $this->assertStringNotContainsString(':', $capturedSql, 'placeholders must be colon-free');
        $this->assertSame(['lib-1', 2, 4], $capturedParams);
    }

    public function testOffsetBeyondThePageableCeilingIsClamped(): void
    {
        // M16 (dba2 major M1) law: an absurd offset never reaches MySQL as an
        // O(offset) scan-and-discard order — normalizeOffset clamps it to the
        // documented pageable ceiling (the same silent-clamp tolerance an
        // out-of-range limit gets), and negative junk keeps its old zero-floor
        // behaviour while in-range offsets pass through untouched.
        $capturedParams = null;
        $db = $this->createMock(Connection::class);
        $db->method('query')
            ->with(
                $this->anything(),
                $this->callback(function ($params) use (&$capturedParams): bool {
                    $capturedParams = $params;
                    return true;
                })
            )
            ->willReturn([]);

        $repo = new ItemRepository($db);
        $repo->getTopLevelByLibrary('lib-1', 2, 999999999);
        $this->assertSame(100000, $capturedParams[2]);

        $repo->getTopLevelByLibrary('lib-1', 2, -50);
        $this->assertSame(0, $capturedParams[2]);

        $repo->getTopLevelByLibrary('lib-1', 2, 4);
        $this->assertSame(4, $capturedParams[2], 'in-range offsets pass through untouched');
    }

    public function testGetTopLevelByLibraryReturnsEmptyPastTheEnd(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);

        $repo = new ItemRepository($db);
        $this->assertSame([], $repo->getTopLevelByLibrary('lib-1', 500, 1000));
    }

    public function testCountDescendantsUsesRecursiveCteScopedToTheSubtree(): void
    {
        // Real countDescendants() body: a single WITH RECURSIVE walk over
        // parent_id (anchor = direct children of $itemId, recursive = deeper
        // levels), counted in one query, colon-free positional placeholder.
        $capturedSql = null;
        $capturedParams = null;
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->callback(function ($sql) use (&$capturedSql): bool {
                    $capturedSql = $sql;
                    return true;
                }),
                $this->callback(function ($params) use (&$capturedParams): bool {
                    $capturedParams = $params;
                    return true;
                })
            )
            ->willReturn([['count' => 100]]);

        $repo = new ItemRepository($db);
        $count = $repo->countDescendants('series-big');

        $this->assertSame(100, $count);

        $this->assertIsString($capturedSql);

        // OUTAGE GUARD: the statement MUST start with `SELECT`, NOT `WITH`. The
        // workerman/mysql driver decides whether to FETCH a result set from the
        // leading keyword; a `WITH RECURSIVE ...` statement is not recognised as
        // row-returning so `query()` returned NULL → countDescendants() reported
        // 0 for every item against a live DB. Wrapping the CTE in an outer SELECT
        // makes the driver fetch the rows. Pin the leading keyword so it can't
        // regress (CI has no live MySQL to catch it otherwise).
        $trimmedSql = ltrim($capturedSql);
        $this->assertStringStartsWith('SELECT', $trimmedSql, 'statement must start with SELECT so the driver fetches rows');
        $this->assertStringStartsNotWith('WITH', $trimmedSql, 'a leading WITH is not recognised as row-returning by the driver');

        // Still the same arbitrary-depth recursive walk, just wrapped: the CTE
        // body, anchor, recursion join and count column must all survive.
        $this->assertStringContainsString('WITH RECURSIVE descendants AS', $capturedSql);
        $this->assertStringContainsString('SELECT id FROM media_items WHERE parent_id = ?', $capturedSql);
        $this->assertStringContainsString('UNION ALL', $capturedSql);
        $this->assertStringContainsString('JOIN descendants d ON mi.parent_id = d.id', $capturedSql);
        $this->assertStringContainsString('SELECT COUNT(*) AS count FROM (', $capturedSql);

        // Exactly one colon-free positional placeholder.
        $this->assertStringNotContainsString(':', $capturedSql, 'placeholders must be colon-free');
        $this->assertSame(1, substr_count($capturedSql, '?'), 'exactly one positional placeholder');
        $this->assertSame(['series-big'], $capturedParams);
    }

    public function testCountDescendantsReturnsZeroForALeaf(): void
    {
        // A movie/leaf has no children → the CTE yields a 0 count (and a
        // numeric-string count from the driver is tolerated as int 0).
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([['count' => '0']]);

        $repo = new ItemRepository($db);
        $this->assertSame(0, $repo->countDescendants('movie-1'));
    }

    public function testFindByParentReturnsChildren(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([
            [
                'id' => 'child-1',
                'name' => 'Child 1',
                'type' => 'folder',
                'library_id' => 'lib-1',
                'parent_id' => 'parent-1',
                'path' => '/parent/child1',
                'metadata_json' => '{}',
            ],
            [
                'id' => 'child-2',
                'name' => 'Child 2',
                'type' => 'movie',
                'library_id' => 'lib-1',
                'parent_id' => 'parent-1',
                'path' => '/parent/child2',
                'metadata_json' => '{}',
            ],
        ]);

        $repo = new ItemRepository($db);
        $result = $repo->findByParent('parent-1');

        $this->assertCount(2, $result);
        $this->assertEquals('child-1', $result[0]['id']);
        $this->assertEquals('child-2', $result[1]['id']);
    }

    public function testGetByLibraryReturnsItems(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([
            [
                'id' => 'item-1',
                'name' => 'Item 1',
                'type' => 'movie',
                'library_id' => 'lib-1',
                'path' => '/movies/item1.mkv',
                'metadata_json' => '{}',
            ],
        ]);

        $repo = new ItemRepository($db);
        $result = $repo->getByLibrary('lib-1');

        $this->assertCount(1, $result);
        $this->assertEquals('item-1', $result[0]['id']);
    }

    public function testGetByTypeReturnsFilteredItems(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([
            [
                'id' => 'movie-1',
                'name' => 'Movie 1',
                'type' => 'movie',
                'library_id' => 'lib-1',
                'path' => '/movies/movie1.mkv',
                'metadata_json' => '{}',
            ],
        ]);

        $repo = new ItemRepository($db);
        $result = $repo->getByType('lib-1', 'movie');

        $this->assertCount(1, $result);
        $this->assertEquals('movie', $result[0]['type']);
    }

    public function testCreateWrapsItemAndGenreWritesInOneTransaction(): void
    {
        // M-SERVER-21 law: the media_items INSERT and the genre join INSERT run
        // inside ONE transaction; the stats record (and facet invalidation)
        // happen only after the commit.
        $calls = [];
        $db = $this->createMock(Connection::class);
        $db->method('beginTrans')->willReturnCallback(function () use (&$calls) {
            $calls[] = 'BEGIN';
            return true;
        });
        $db->method('commitTrans')->willReturnCallback(function () use (&$calls) {
            $calls[] = 'COMMIT';
            return true;
        });
        $db->method('rollBackTrans')->willReturnCallback(function () use (&$calls) {
            $calls[] = 'ROLLBACK';
            return true;
        });
        $db->method('query')->willReturnCallback(function (string $sql) use (&$calls) {
            if (str_starts_with(trim($sql), 'INSERT INTO media_items')) {
                $calls[] = 'INSERT-ITEM';
            } elseif (str_starts_with(trim($sql), 'INSERT IGNORE INTO media_item_genres')) {
                $calls[] = 'INSERT-GENRES';
            }
            return [];
        });

        $repo = new ItemRepository($db);
        $repo->create([
            'library_id'    => 'lib-1',
            'name'          => 'Movie',
            'type'          => 'movie',
            'path'          => '/m/movie.mkv',
            'metadata_json' => ['genres' => ['Drama']],
        ]);

        $this->assertSame(['BEGIN', 'INSERT-ITEM', 'INSERT-GENRES', 'COMMIT'], $calls);
    }

    public function testCreateRollsBackAndSkipsCommitWhenGenreLegFails(): void
    {
        // A failure on the SECOND leg rolls the first back and propagates —
        // no half-created item (row without its genre set) can survive, and no
        // COMMIT is ever attempted.
        $calls = [];
        $db = $this->createMock(Connection::class);
        $db->method('beginTrans')->willReturnCallback(function () use (&$calls) {
            $calls[] = 'BEGIN';
            return true;
        });
        $db->method('commitTrans')->willReturnCallback(function () use (&$calls) {
            $calls[] = 'COMMIT';
            return true;
        });
        $db->method('rollBackTrans')->willReturnCallback(function () use (&$calls) {
            $calls[] = 'ROLLBACK';
            return true;
        });
        $db->method('query')->willReturnCallback(function (string $sql) use (&$calls) {
            if (str_starts_with(trim($sql), 'INSERT INTO media_items')) {
                $calls[] = 'INSERT-ITEM';
                return 1;
            }
            if (str_starts_with(trim($sql), 'INSERT IGNORE INTO media_item_genres')) {
                $calls[] = 'INSERT-GENRES';
                throw new \RuntimeException('socket closed mid-write');
            }
            return [];
        });

        $repo = new ItemRepository($db);

        try {
            $repo->create([
                'library_id'    => 'lib-1',
                'name'          => 'Movie',
                'type'          => 'movie',
                'path'          => '/m/movie.mkv',
                'metadata_json' => ['genres' => ['Drama']],
            ]);
            $this->fail('the genre-leg failure must propagate');
        } catch (\RuntimeException $e) {
            $this->assertSame('socket closed mid-write', $e->getMessage());
        }

        $this->assertSame(['BEGIN', 'INSERT-ITEM', 'INSERT-GENRES', 'ROLLBACK'], $calls);
    }

    public function testCreateGeneratesUuidAndInsertsItem(): void
    {
        $captured = null;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql, $params = []) use (&$captured) {
            if (str_starts_with(trim($sql), 'INSERT INTO media_items')) {
                $captured = $params;
            }
            return [];
        });

        $repo = new ItemRepository($db);
        $id = $repo->create([
            'library_id' => 'lib-1',
            'name' => 'Test Movie',
            'type' => 'movie',
            'path' => '/movies/test.mkv',
        ]);

        $this->assertNotEmpty($id);
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{4}[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}[0-9a-f]{4}[0-9a-f]{4}$/',
            $id
        );

        // id, library_id, parent_id, name, type, path, canonical_key,
        // version_group, sort_title, content_rating, metadata_json (S-once-36)
        $this->assertIsArray($captured);
        $this->assertCount(11, $captured);
        $this->assertSame('lib-1', $captured[1]);
        $this->assertSame('Test Movie', $captured[3]);
        $this->assertSame('movie', $captured[4]);
        $this->assertSame('/movies/test.mkv', $captured[5]);
        $this->assertNull($captured[6]);            // no canonical_key in metadata → column NULL
        $this->assertNull($captured[7]);            // no twin → version_group NULL (S-once-36)
        $this->assertSame('Test Movie', $captured[8]); // sort_title (no leading article)
        $this->assertNull($captured[9]);            // no rating in metadata → column NULL
    }

    public function testCreateWritesCanonicalKeyColumnFromMetadataArray(): void
    {
        // Migration 043: the scanner stamps metadata_json.canonical_key (Step 1.2);
        // create() must COPY it into the indexed `canonical_key` column (source of
        // truth) without disturbing the blob.
        $capturedSql = null;
        $capturedParams = null;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql, $params = []) use (&$capturedSql, &$capturedParams) {
            if (str_starts_with(trim($sql), 'INSERT INTO media_items')) {
                $capturedSql = $sql;
                $capturedParams = $params;
            }
            return [];
        });

        $repo = new ItemRepository($db);
        $repo->create([
            'library_id' => 'lib-1',
            'name' => 'Hunter x Hunter',
            'type' => 'series',
            'path' => 'series:lib-1:hunter-x-hunter',
            'metadata_json' => ['canonical_key' => 'hunterxhunter', 'name' => 'Hunter x Hunter'],
        ]);

        $this->assertIsString($capturedSql);
        $this->assertStringContainsString('canonical_key', $capturedSql);
        $this->assertIsArray($capturedParams);
        // Bound order (migration 050 + S-once-36): id, library_id, parent_id,
        // name, type, path, canonical_key(6), version_group(7), sort_title(8),
        // content_rating(9), blob(10).
        $this->assertSame('hunterxhunter', $capturedParams[6]);
        $this->assertNull($capturedParams[7]);                    // first copy → ungrouped
        $this->assertSame('Hunter x Hunter', $capturedParams[8]); // sort_title (no leading article)
        $this->assertIsString($capturedParams[10]);
        $this->assertStringContainsString('hunterxhunter', $capturedParams[10]); // blob still carries it
    }

    public function testCreateDerivesCanonicalKeyColumnFromRawJsonStringMetadata(): void
    {
        // metadata_json may arrive as a pre-encoded JSON string (legacy callers).
        $capturedParams = null;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql, $params = []) use (&$capturedParams) {
            if (str_starts_with(trim($sql), 'INSERT INTO media_items')) {
                $capturedParams = $params;
            }
            return [];
        });

        $repo = new ItemRepository($db);
        $repo->create([
            'library_id' => 'lib-1',
            'name' => 'Mad Max Fury Road',
            'type' => 'movie',
            'path' => '/movies/madmax.mkv',
            'metadata_json' => '{"canonical_key":"madmaxfuryroad:2015","year":2015}',
        ]);

        $this->assertIsArray($capturedParams);
        $this->assertSame('madmaxfuryroad:2015', $capturedParams[6]);
    }

    public function testCreateLeavesCanonicalKeyColumnNullForBlankOrMissingKey(): void
    {
        $capturedParams = null;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql, $params = []) use (&$capturedParams) {
            if (str_starts_with(trim($sql), 'INSERT INTO media_items')) {
                $capturedParams = $params;
            }
            return [];
        });

        $repo = new ItemRepository($db);
        $repo->create([
            'library_id' => 'lib-1',
            'name' => 'No Key',
            'type' => 'movie',
            'path' => '/movies/nokey.mkv',
            'metadata_json' => ['canonical_key' => '   ', 'year' => 2000],
        ]);

        $this->assertIsArray($capturedParams);
        $this->assertNull($capturedParams[6]);
    }

    public function testUpdateModifiesItem(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->stringContains('UPDATE media_items SET'),
                $this->callback(function ($params) {
                    // A name update also materializes sort_title (migration 050):
                    // SET sort_title = ?, name = ? WHERE id = ?
                    return $params[0] === 'New Name' // sort_title (no leading article)
                        && $params[1] === 'New Name' // name
                        && $params[2] === 'test-id';
                })
            );

        $repo = new ItemRepository($db);
        $repo->update('test-id', ['name' => 'New Name']);
    }

    public function testUpdateSyncsCanonicalKeyColumnWhenMetadataJsonChanges(): void
    {
        // A metadata_json (re)write must keep the indexed canonical_key column in
        // lockstep so findTopLevelByCanonical() never sees a stale column.
        $capturedSql = null;
        $capturedParams = null;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql, $params = []) use (&$capturedSql, &$capturedParams) {
            if (str_starts_with(trim($sql), 'UPDATE media_items')) {
                $capturedSql = $sql;
                $capturedParams = $params;
            }
            return [];
        });

        $repo = new ItemRepository($db);
        $repo->update('series-1', [
            'metadata_json' => ['canonical_key' => 'hunterxhunter:2011', 'year' => 2011],
        ]);

        $this->assertIsString($capturedSql);
        $this->assertStringContainsString('canonical_key = ?', $capturedSql);
        $this->assertStringContainsString('content_rating = ?', $capturedSql);
        $this->assertStringContainsString('metadata_json = ?', $capturedSql);
        $this->assertIsArray($capturedParams);
        // A metadata_json rewrite also syncs content_rating (migration 050):
        // SET canonical_key = ?, content_rating = ?, metadata_json = ? WHERE id = ?
        $this->assertSame('hunterxhunter:2011', $capturedParams[0]);
        $this->assertNull($capturedParams[1]); // no rating in this metadata
        $this->assertIsString($capturedParams[2]);
        $this->assertSame('series-1', $capturedParams[3]);
    }

    public function testUpdateSyncsCanonicalKeyColumnFromRawJsonStringMetadata(): void
    {
        // metadata_json may arrive as a pre-encoded JSON STRING (the create()
        // path already pins this; pin the update() lockstep too): the indexed
        // column is derived from the decoded string while the string blob is
        // passed through to `metadata_json = ?` verbatim (not double-encoded).
        $capturedSql = null;
        $capturedParams = null;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql, $params = []) use (&$capturedSql, &$capturedParams) {
            if (str_starts_with(trim($sql), 'UPDATE media_items')) {
                $capturedSql = $sql;
                $capturedParams = $params;
            }
            return [];
        });

        $repo = new ItemRepository($db);
        $repo->update('movie-1', [
            'metadata_json' => '{"canonical_key":"madmaxfuryroad:2015","year":2015}',
        ]);

        $this->assertIsString($capturedSql);
        $this->assertStringContainsString('canonical_key = ?', $capturedSql);
        $this->assertStringContainsString('content_rating = ?', $capturedSql);
        $this->assertStringContainsString('metadata_json = ?', $capturedSql);
        $this->assertIsArray($capturedParams);
        // SET canonical_key = ?, content_rating = ?, metadata_json = ? WHERE id = ?
        $this->assertSame('madmaxfuryroad:2015', $capturedParams[0]);
        $this->assertNull($capturedParams[1]); // no rating in this metadata
        // The raw string blob is passed through unchanged (not array-encoded).
        $this->assertSame('{"canonical_key":"madmaxfuryroad:2015","year":2015}', $capturedParams[2]);
        $this->assertSame('movie-1', $capturedParams[3]);
    }

    public function testUpdateClearsCanonicalKeyColumnWhenMetadataLosesKey(): void
    {
        $capturedParams = null;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql, $params = []) use (&$capturedParams) {
            if (str_starts_with(trim($sql), 'UPDATE media_items')) {
                $capturedParams = $params;
            }
            return [];
        });

        $repo = new ItemRepository($db);
        $repo->update('series-1', [
            'metadata_json' => ['year' => 2011], // no canonical_key → column NULLed
        ]);

        // SET canonical_key = ?, content_rating = ?, metadata_json = ? WHERE id = ?
        $this->assertIsArray($capturedParams);
        $this->assertNull($capturedParams[0]);          // canonical_key nulled
        $this->assertNull($capturedParams[1]);          // content_rating nulled (no rating)
        $this->assertSame('series-1', $capturedParams[3]);
    }

    public function testCreateMaterializesStrippedSortTitleAndContentRating(): void
    {
        // The headline S7 write-path behavior: create() must persist the
        // ARTICLE-STRIPPED sort key (not the raw display name) into the indexed
        // sort_title column, and the extracted rating into content_rating — while
        // leaving the DISPLAY name intact. The other create() tests use
        // article-free, rating-free inputs where SortTitle::from() is the identity
        // and extractContentRating() is null, so neither transform is actually
        // proven on the write path without this case (a regression that dropped
        // the transform — writing $scrubbedName / null — would pass them all).
        $capturedParams = null;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql, $params = []) use (&$capturedParams) {
            if (str_starts_with(trim($sql), 'INSERT INTO media_items')) {
                $capturedParams = $params;
            }
            return [];
        });

        $repo = new ItemRepository($db);
        $repo->create([
            'library_id' => 'lib-1',
            'name' => 'The Matrix',
            'type' => 'movie',
            'path' => '/movies/the-matrix.mkv',
            'metadata_json' => ['rating' => 'R', 'year' => 1999],
        ]);

        $this->assertIsArray($capturedParams);
        // Bound order: id, library_id, parent_id, name(3), type, path,
        // canonical_key(6), version_group(7), sort_title(8), content_rating(9), blob(10).
        $this->assertSame('The Matrix', $capturedParams[3]); // display name preserved
        $this->assertNull($capturedParams[7]);               // first copy → ungrouped
        $this->assertSame('Matrix', $capturedParams[8]);     // sort_title = article-STRIPPED
        $this->assertSame('R', $capturedParams[9]);          // content_rating materialized
    }

    public function testUpdateMaterializesStrippedSortTitleOnArticleLeadingNameChange(): void
    {
        // A name change to an article-leading title must persist the STRIPPED key
        // into sort_title while the display name keeps its article. Guards against
        // a regression that wrote the raw name into sort_title (the existing
        // name-change test uses "New Name", where SortTitle::from() is identity).
        $capturedParams = null;
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->stringContains('UPDATE media_items SET'),
                $this->callback(function ($params) use (&$capturedParams): bool {
                    $capturedParams = $params;
                    return true;
                })
            );

        $repo = new ItemRepository($db);
        $repo->update('movie-1', ['name' => 'The Godfather']);

        // SET sort_title = ?, name = ? WHERE id = ?
        $this->assertIsArray($capturedParams);
        $this->assertSame('Godfather', $capturedParams[0]);    // sort_title = STRIPPED
        $this->assertSame('The Godfather', $capturedParams[1]); // display name preserved
        $this->assertSame('movie-1', $capturedParams[2]);
    }

    public function testUpdateMaterializesContentRatingFromMetadataRating(): void
    {
        // A metadata_json rewrite carrying a real rating must populate the indexed
        // content_rating column with that value. The other update tests only cover
        // rating-less metadata (content_rating → NULL), so a regression that always
        // wrote NULL to content_rating would pass them; this proves the live value.
        $capturedParams = null;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql, $params = []) use (&$capturedParams) {
            if (str_starts_with(trim($sql), 'UPDATE media_items')) {
                $capturedParams = $params;
            }
            return [];
        });

        $repo = new ItemRepository($db);
        $repo->update('movie-1', [
            'metadata_json' => ['rating' => 'PG-13', 'year' => 1994],
        ]);

        // SET canonical_key = ?, content_rating = ?, metadata_json = ? WHERE id = ?
        $this->assertIsArray($capturedParams);
        $this->assertNull($capturedParams[0]);          // no canonical_key in metadata
        $this->assertSame('PG-13', $capturedParams[1]); // content_rating materialized
        $this->assertSame('movie-1', $capturedParams[3]);
    }

    // -----------------------------------------------------------------------
    // media_item_genres join table (migration 051) write path — extractGenres()
    // (private, exercised only indirectly through create()/update()),
    // insertGenreRows() (create(), INSERT-only), syncGenreRows() (update(),
    // DELETE-then-INSERT). The pre-existing genre-facet-cache-invalidation
    // tests exercise this path with metadata but never assert on the resulting
    // media_item_genres SQL/bindings — these tests close that gap.
    // -----------------------------------------------------------------------

    public function testCreateInsertsDedupedNonEmptyGenreRowsWithNoPrecedingDelete(): void
    {
        // Duplicate + blank-string genres must be deduped/dropped before the
        // INSERT (the table's PRIMARY KEY is (media_item_id, genre); a
        // duplicate would otherwise throw against real MySQL).
        $calls = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql, $params = []) use (&$calls) {
            $calls[] = ['sql' => $sql, 'params' => $params];
            return [];
        });

        $repo = new ItemRepository($db);
        $id = $repo->create([
            'library_id' => 'lib-1',
            'name' => 'Genre Movie',
            'type' => 'movie',
            'path' => '/movies/genre-movie.mkv',
            // Includes leading/trailing-space variants of "Action": the PK
            // `genre` (utf8mb4_bin, PAD SPACE) treats "Action" and "Action " as
            // the same key, so they must be trimmed + deduped to a single row.
            'metadata_json' => ['genres' => ['Action', 'Action ', '', 'Drama', ' Action', 'Action']],
        ]);

        $deleteCalls = array_values(array_filter(
            $calls,
            static fn (array $c): bool => str_starts_with(trim($c['sql']), 'DELETE FROM media_item_genres')
        ));
        $insertCalls = array_values(array_filter(
            $calls,
            static fn (array $c): bool => str_starts_with(trim($c['sql']), 'INSERT IGNORE INTO media_item_genres')
        ));

        // create() must NEVER delete from media_item_genres — a freshly
        // generated id can never have pre-existing rows (insertGenreRows(),
        // not syncGenreRows()).
        $this->assertCount(0, $deleteCalls);
        $this->assertCount(1, $insertCalls);

        $insertSql = $insertCalls[0]['sql'];
        $insertParams = $insertCalls[0]['params'];

        // Exactly 2 unique, trimmed, non-empty genres survive → exactly 2 (?, ?)
        // groups; INSERT IGNORE makes a concurrent re-sync a no-op, not a fatal.
        $this->assertStringContainsString(
            'INSERT IGNORE INTO media_item_genres (media_item_id, genre) VALUES (?, ?),(?, ?)',
            $insertSql
        );
        $this->assertSame([$id, 'Action', $id, 'Drama'], $insertParams);
    }

    public function testCreateWithNoGenresKeyIssuesNoMediaItemGenresQueryAtAll(): void
    {
        // No metadata_json.genres at all → extractGenres() → [] →
        // insertGenreRows() no-ops (issues NO query, not even an empty INSERT).
        $calls = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql, $params = []) use (&$calls) {
            $calls[] = $sql;
            return [];
        });

        $repo = new ItemRepository($db);
        $repo->create([
            'library_id' => 'lib-1',
            'name' => 'No Genres',
            'type' => 'movie',
            'path' => '/movies/no-genres.mkv',
            'metadata_json' => ['year' => 2000],
        ]);

        $genreCalls = array_filter($calls, static fn (string $sql): bool => str_contains($sql, 'media_item_genres'));
        $this->assertCount(0, $genreCalls);
    }

    public function testCreateWithNonArrayGenresValueIssuesNoMediaItemGenresQuery(): void
    {
        // metadata_json.genres present but NOT an array (e.g. a raw string) —
        // extractGenres() must yield [] rather than attempting to iterate a
        // scalar, so no INSERT is issued.
        $calls = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql, $params = []) use (&$calls) {
            $calls[] = $sql;
            return [];
        });

        $repo = new ItemRepository($db);
        $repo->create([
            'library_id' => 'lib-1',
            'name' => 'Malformed Genres',
            'type' => 'movie',
            'path' => '/movies/malformed-genres.mkv',
            'metadata_json' => ['genres' => 'Action'],
        ]);

        $genreCalls = array_filter($calls, static fn (string $sql): bool => str_contains($sql, 'media_item_genres'));
        $this->assertCount(0, $genreCalls);
    }

    public function testUpdateSyncsGenreRowsWithDeleteThenInsertInThatOrder(): void
    {
        $calls = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql, $params = []) use (&$calls) {
            $calls[] = ['sql' => $sql, 'params' => $params];
            return [];
        });

        $repo = new ItemRepository($db);
        $repo->update('item-1', ['metadata_json' => ['genres' => ['Sci-Fi', 'Sci-Fi', 'Drama']]]);

        $genreCalls = array_values(array_filter(
            $calls,
            static fn (array $c): bool => str_contains($c['sql'], 'media_item_genres')
        ));

        $this->assertCount(2, $genreCalls);
        $this->assertStringStartsWith('DELETE FROM media_item_genres', trim($genreCalls[0]['sql']));
        $this->assertSame(['item-1'], $genreCalls[0]['params']);
        $this->assertStringStartsWith('INSERT IGNORE INTO media_item_genres', trim($genreCalls[1]['sql']));
        $this->assertStringContainsString(
            'INSERT IGNORE INTO media_item_genres (media_item_id, genre) VALUES (?, ?),(?, ?)',
            $genreCalls[1]['sql']
        );
        $this->assertSame(['item-1', 'Sci-Fi', 'item-1', 'Drama'], $genreCalls[1]['params']);
    }

    public function testUpdateClearsGenreRowsWithDeleteOnlyWhenNewGenreListIsEmpty(): void
    {
        // metadata_json IS present (so the sync path runs) but carries no
        // genres key → extractGenres() → [] → syncGenreRows() DELETEs the
        // item's prior rows, then insertGenreRows() no-ops (must NOT issue an
        // empty/degenerate INSERT).
        $calls = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql, $params = []) use (&$calls) {
            $calls[] = ['sql' => $sql, 'params' => $params];
            return [];
        });

        $repo = new ItemRepository($db);
        $repo->update('item-1', ['metadata_json' => ['year' => 2000]]);

        $genreCalls = array_values(array_filter(
            $calls,
            static fn (array $c): bool => str_contains($c['sql'], 'media_item_genres')
        ));

        $this->assertCount(1, $genreCalls);
        $this->assertStringStartsWith('DELETE FROM media_item_genres', trim($genreCalls[0]['sql']));
        $this->assertSame(['item-1'], $genreCalls[0]['params']);
    }

    public function testUpdateWithoutMetadataJsonNeverTouchesGenreTable(): void
    {
        // No metadata_json key in $data at all → genresToSync stays null →
        // syncGenreRows() must never be called (distinct from the previous
        // test, where metadata_json IS present but genre-less).
        $calls = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql, $params = []) use (&$calls) {
            $calls[] = $sql;
            return [];
        });

        $repo = new ItemRepository($db);
        $repo->update('item-1', ['name' => 'Renamed Only']);

        $genreCalls = array_filter($calls, static fn (string $sql): bool => str_contains($sql, 'media_item_genres'));
        $this->assertCount(0, $genreCalls);
    }

    // -----------------------------------------------------------------------
    // media_item_people derived cast index (migration 141, S-server-once-34)
    // write path — extractCastPeople() (private, exercised only indirectly
    // through create()/update()), insertCastRows() (create(), INSERT-only),
    // syncCastRows() (update(), DELETE-then-INSERT). Same mock-Connection
    // posture as the genre block above: the mock answers no active
    // transaction and a null beginTrans, so the syncs own nothing and the
    // recorded SQL/bindings carry the whole proof.
    // -----------------------------------------------------------------------

    public function testCreateInsertsDerivedCastRowsWithPersonKeyGrammarAndNoPrecedingDelete(): void
    {
        $calls = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql, $params = []) use (&$calls) {
            $calls[] = ['sql' => $sql, 'params' => $params];
            return [];
        });

        $repo = new ItemRepository($db);
        $id = $repo->create([
            'library_id' => 'lib-1',
            'name' => 'Cast Movie',
            'type' => 'movie',
            'path' => '/movies/cast-movie.mkv',
            'metadata_json' => ['cast' => [
                // TMDB digit id → key verbatim.
                ['name' => 'Alice', 'id' => 228],
                // Same key again under a later spelling → first occurrence wins.
                ['name' => 'Alice Duplicate', 'id' => '228'],
                // No id, profile_path → sha1 of the raw path.
                ['name' => 'Bob', 'profile_path' => '/m/xyz.jpg'],
                // No id, no path → salted name hash; trailing space trims.
                ['name' => 'Carol '],
                // 13-digit id fails the <=12-digit gate → profile branch.
                ['name' => 'Dee', 'id' => 1234567890123, 'profile_path' => '/m/dee.jpg'],
                // Malformed entries: blank name, nameless, scalar — all skipped.
                ['name' => '   '],
                ['profile_path' => '/p.jpg'],
                'not-an-array',
            ]],
        ]);

        $deleteCalls = array_values(array_filter(
            $calls,
            static fn (array $c): bool => str_starts_with(trim($c['sql']), 'DELETE FROM media_item_people')
        ));
        $insertCalls = array_values(array_filter(
            $calls,
            static fn (array $c): bool => str_starts_with(trim($c['sql']), 'INSERT IGNORE INTO media_item_people')
        ));

        // create() must NEVER delete from media_item_people — freshly-created
        // ids can't have rows (insertCastRows(), not syncCastRows()).
        $this->assertCount(0, $deleteCalls);
        $this->assertCount(1, $insertCalls);

        $this->assertStringContainsString(
            'INSERT IGNORE INTO media_item_people (media_item_id, person_key, name) VALUES (?,?,?),(?,?,?),(?,?,?),(?,?,?)',
            $insertCalls[0]['sql']
        );
        $this->assertSame([
            $id, '228', 'Alice',
            $id, sha1('/m/xyz.jpg'), 'Bob',
            $id, sha1('name:Carol'), 'Carol',
            $id, sha1('/m/dee.jpg'), 'Dee',
        ], $insertCalls[0]['params']);
    }

    public function testCreateWithCrewOnlyOrCastLessMetadataIssuesNoMediaItemPeopleQuery(): void
    {
        // crew is deliberately NOT indexed (documented scope of finding
        // phlix-server-once-008); a non-array cast mirrors the genre malformed
        // leg: extract → [] → insertCastRows issues NO query at all.
        foreach (['crew-only', 'cast-scalar'] as $case) {
            $calls = [];
            $db = $this->createMock(Connection::class);
            $db->method('query')->willReturnCallback(function (string $sql, $params = []) use (&$calls) {
                $calls[] = $sql;
                return [];
            });

            $metadata = $case === 'crew-only'
                ? ['crew' => [['name' => 'Zed', 'job' => 'Director']]]
                : ['cast' => 'Alice'];

            (new ItemRepository($db))->create([
                'library_id' => 'lib-1',
                'name' => "People-less {$case}",
                'type' => 'movie',
                'path' => "/movies/{$case}.mkv",
                'metadata_json' => $metadata,
            ]);

            $peopleCalls = array_filter($calls, static fn (string $sql): bool => str_contains($sql, 'media_item_people'));
            $this->assertCount(0, $peopleCalls, "{$case} metadata must not touch media_item_people");
        }
    }

    public function testUpdateSyncsCastRowsWithDeleteThenInsertInThatOrder(): void
    {
        $calls = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql, $params = []) use (&$calls) {
            $calls[] = ['sql' => $sql, 'params' => $params];
            return [];
        });

        $repo = new ItemRepository($db);
        $repo->update('item-1', ['metadata_json' => ['cast' => [
            ['name' => 'Alice', 'id' => 228],
            ['name' => 'Bob', 'profile_path' => '/m/xyz.jpg'],
        ]]]);

        $peopleCalls = array_values(array_filter(
            $calls,
            static fn (array $c): bool => str_contains($c['sql'], 'media_item_people')
        ));

        $this->assertCount(2, $peopleCalls);
        $this->assertStringStartsWith('DELETE FROM media_item_people', trim($peopleCalls[0]['sql']));
        $this->assertSame(['item-1'], $peopleCalls[0]['params']);
        $this->assertStringStartsWith('INSERT IGNORE INTO media_item_people', trim($peopleCalls[1]['sql']));
        $this->assertSame(
            ['item-1', '228', 'Alice', 'item-1', sha1('/m/xyz.jpg'), 'Bob'],
            $peopleCalls[1]['params']
        );
    }

    public function testUpdateClearsCastRowsWithDeleteOnlyWhenNewCastListIsEmpty(): void
    {
        // metadata_json present but cast-less → [] is a LEGITIMATE clear:
        // DELETE runs, insertCastRows no-ops (never a degenerate INSERT).
        $calls = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql, $params = []) use (&$calls) {
            $calls[] = ['sql' => $sql, 'params' => $params];
            return [];
        });

        $repo = new ItemRepository($db);
        $repo->update('item-1', ['metadata_json' => ['year' => 2000]]);

        $peopleCalls = array_values(array_filter(
            $calls,
            static fn (array $c): bool => str_contains($c['sql'], 'media_item_people')
        ));

        $this->assertCount(1, $peopleCalls);
        $this->assertStringStartsWith('DELETE FROM media_item_people', trim($peopleCalls[0]['sql']));
        $this->assertSame(['item-1'], $peopleCalls[0]['params']);
    }

    public function testUpdateWithoutMetadataJsonNeverTouchesPeopleTable(): void
    {
        $calls = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql, $params = []) use (&$calls) {
            $calls[] = $sql;
            return [];
        });

        $repo = new ItemRepository($db);
        $repo->update('item-1', ['name' => 'Renamed Only']);

        $peopleCalls = array_filter($calls, static fn (string $sql): bool => str_contains($sql, 'media_item_people'));
        $this->assertCount(0, $peopleCalls);
    }

    // -----------------------------------------------------------------------
    // extractContentRating() — the shared helper that materializes the indexed
    // content_rating column from metadata_json (migration 050). Must exactly
    // reproduce the old `JSON_UNQUOTE(JSON_EXTRACT(metadata_json,'$.rating'))`
    // read: a STRING rating when present, NULL for every other shape, whether
    // the blob arrives already-decoded (scanner path) or as a raw JSON string
    // (CLI/backfill path). No mock needed — it is a pure static function.
    // -----------------------------------------------------------------------

    public function testExtractContentRatingReturnsStringRatingFromArray(): void
    {
        $this->assertSame('R', ItemRepository::extractContentRating(['rating' => 'R', 'year' => 1999]));
    }

    public function testExtractContentRatingNormalizesToCanonicalEnum(): void
    {
        // Phase C: the materialized column is normalized to a canonical rating
        // (see ContentRating) rather than passed through verbatim, so the
        // RATING_ORDER-driven parental filter always recognizes the value.
        $this->assertSame('NC-17', ItemRepository::extractContentRating(['rating' => 'NC-17']));
        // TV ratings surface now that they are canonical values.
        $this->assertSame('TV-14', ItemRepository::extractContentRating(['rating' => 'TV-14']));
        // FfV-programming suffix collapses to the base TV rating.
        $this->assertSame('TV-Y7', ItemRepository::extractContentRating(['rating' => 'TV-Y7-FV']));
        // NR is an alias of UNRATED.
        $this->assertSame('UNRATED', ItemRepository::extractContentRating(['rating' => 'NR']));
        // Present-but-unrecognized labels must NOT widen the column: they are
        // stored as the most-restrictive UNRATED (never NULL), so a restrictive
        // parental cap hides them instead of leaking them to every profile.
        $this->assertSame('UNRATED', ItemRepository::extractContentRating(['rating' => 'GP']));
        $this->assertSame('UNRATED', ItemRepository::extractContentRating(['rating' => 'M']));
        $this->assertSame('UNRATED', ItemRepository::extractContentRating(['rating' => 'FSK 16']));
        $this->assertSame('UNRATED', ItemRepository::extractContentRating(['official_rating' => 'Approved']));
    }

    public function testExtractContentRatingDistinguishesUnratedFromAbsent(): void
    {
        // FINDING 1: a genuinely absent/empty cert stays NULL ("truly no
        // rating"), while a present-but-unrecognized cert becomes 'UNRATED'
        // (most restrictive). NULL and 'UNRATED' are deliberately different so
        // the NULL-inclusive rating filter can be gated by allow_unrated.
        $this->assertNull(ItemRepository::extractContentRating(['year' => 2020]));           // absent
        $this->assertNull(ItemRepository::extractContentRating(['rating' => '']));            // empty
        $this->assertNull(ItemRepository::extractContentRating(['rating' => '   ']));         // blank
        $this->assertSame('UNRATED', ItemRepository::extractContentRating(['rating' => 'GP'])); // unknown
    }

    public function testExtractContentRatingPrefersOfficialRatingOverRating(): void
    {
        // The resolver stores the content cert under `official_rating`; it wins
        // over any legacy `rating` key so a resolved cert reaches the column.
        $this->assertSame(
            'TV-MA',
            ItemRepository::extractContentRating(['official_rating' => 'TV-MA', 'rating' => 'PG'])
        );
        // Falls back to `rating` when `official_rating` is absent.
        $this->assertSame('PG-13', ItemRepository::extractContentRating(['rating' => 'PG-13']));
    }

    public function testExtractContentRatingReturnsNullWhenRatingKeyAbsent(): void
    {
        $this->assertNull(ItemRepository::extractContentRating(['year' => 2020, 'genres' => ['Drama']]));
    }

    /**
     * Capture the allowed-rating list getByMaxRating() feeds getByAllowedRatings()
     * for a given cap. The SELECT binds [libraryId, ...allowedRatings, limit, offset],
     * so the allowed ratings are the params between the first and the last two.
     *
     * @return list<string>
     */
    private function captureAllowedRatingsForMax(string $maxRating): array
    {
        $captured = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql, $params = []) use (&$captured) {
            if (str_starts_with(trim($sql), 'SELECT * FROM media_items')) {
                // Drop libraryId (first) and limit+offset (last two).
                $captured = array_slice($params, 1, count($params) - 3);
            }
            return [];
        });

        (new ItemRepository($db))->getByMaxRating('lib-1', $maxRating);

        /** @var list<string> $captured */
        return $captured;
    }

    public function testGetByMaxRatingIncludesTvRatingsAtOrBelowPg13(): void
    {
        // A PG-13 cap (rank 3) must allow TV-14 (rank 3) and everything below,
        // and exclude R/TV-MA and above.
        $allowed = $this->captureAllowedRatingsForMax('PG-13');

        foreach (['G', 'TV-Y', 'TV-G', 'TV-Y7', 'PG', 'TV-PG', 'PG-13', 'TV-14'] as $rating) {
            $this->assertContains($rating, $allowed, "{$rating} should be allowed under a PG-13 cap");
        }
        foreach (['R', 'TV-MA', 'NC-17', 'X', 'UNRATED'] as $rating) {
            $this->assertNotContains($rating, $allowed, "{$rating} must be excluded under a PG-13 cap");
        }
    }

    public function testGetByMaxRatingIncludesTvMaAtRCap(): void
    {
        // An R cap (rank 4) allows TV-MA (rank 4) but not NC-17/X/UNRATED.
        $allowed = $this->captureAllowedRatingsForMax('R');

        $this->assertContains('R', $allowed);
        $this->assertContains('TV-MA', $allowed);
        $this->assertContains('TV-14', $allowed);
        $this->assertNotContains('NC-17', $allowed);
        $this->assertNotContains('X', $allowed);
        $this->assertNotContains('UNRATED', $allowed);
    }

    /**
     * Capture the SELECT SQL getByAllowedRatings() runs, so we can assert
     * whether the `content_rating IS NULL` clause is present.
     */
    private function captureAllowedRatingsSql(bool $allowUnrated): string
    {
        $capturedSql = '';
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql, $params = []) use (&$capturedSql) {
            if (str_starts_with(trim($sql), 'SELECT * FROM media_items')) {
                $capturedSql = $sql;
            }
            return [];
        });

        (new ItemRepository($db))->getByAllowedRatings('lib-1', ['G', 'PG'], 100, 0, $allowUnrated);

        return $capturedSql;
    }

    public function testGetByAllowedRatingsIncludesNullWhenUnratedAllowed(): void
    {
        // FINDING 3: default (allowUnrated=true) preserves the historical
        // behavior — genuinely-unrated (NULL) items are included.
        $sql = $this->captureAllowedRatingsSql(true);
        $this->assertStringContainsString('content_rating IS NULL', $sql);
    }

    public function testGetByAllowedRatingsExcludesNullWhenUnratedDisallowed(): void
    {
        // FINDING 3: with allow_unrated=false the NULL inclusion is dropped, so
        // truly-unrated items do not leak to a profile that forbids them.
        $sql = $this->captureAllowedRatingsSql(false);
        $this->assertStringNotContainsString('content_rating IS NULL', $sql);
        $this->assertStringContainsString('content_rating IN', $sql);
    }

    public function testGetByMaxRatingThreadsAllowUnratedFlag(): void
    {
        // getByMaxRating must forward allowUnrated to getByAllowedRatings.
        $capturedSql = '';
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql, $params = []) use (&$capturedSql) {
            if (str_starts_with(trim($sql), 'SELECT * FROM media_items')) {
                $capturedSql = $sql;
            }
            return [];
        });

        (new ItemRepository($db))->getByMaxRating('lib-1', 'PG-13', 100, 0, false);

        $this->assertStringNotContainsString('content_rating IS NULL', $capturedSql);
    }

    /**
     * Run query() against a mock DB, capturing every SQL string + bindings pair.
     * query() issues a COUNT(*) then a SELECT, so the parental cap must appear in
     * BOTH for counts/pagination to stay consistent with the filtered page.
     *
     * @param array<string, mixed> $params
     * @return list<array{sql: string, params: array<int, mixed>}>
     */
    private function captureQueryCalls(array $params): array
    {
        $calls = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql, $p = []) use (&$calls) {
            $calls[] = ['sql' => $sql, 'params' => is_array($p) ? $p : []];
            return str_contains($sql, 'COUNT(*)') ? [['count' => 0]] : [];
        });

        (new ItemRepository($db))->query($params);

        return $calls;
    }

    public function testQueryThreadsParentalCapIntoCountAndSelect(): void
    {
        // A PG-13-shaped allow-list must appear in BOTH the COUNT(*) and the
        // SELECT so the total, pagination and the page all reflect the cap.
        $allowed = ['G', 'TV-Y', 'TV-G', 'TV-Y7', 'PG', 'TV-PG', 'PG-13', 'TV-14'];
        $calls = $this->captureQueryCalls([
            'limit' => 50,
            'offset' => 0,
            'allowedRatings' => $allowed,
            'allowUnrated' => true,
        ]);

        $this->assertCount(2, $calls);
        foreach ($calls as $call) {
            $this->assertStringContainsString('content_rating IN', $call['sql']);
            $this->assertStringContainsString('content_rating IS NULL', $call['sql']);
            foreach ($allowed as $rating) {
                $this->assertContains($rating, $call['params']);
            }
            // R / NC-17 / X / UNRATED must never be bound as allowed values.
            $this->assertNotContains('R', $call['params']);
            $this->assertNotContains('TV-MA', $call['params']);
            $this->assertNotContains('UNRATED', $call['params']);
        }
    }

    public function testQueryParentalCapExcludesNullWhenUnratedDisallowed(): void
    {
        $calls = $this->captureQueryCalls([
            'allowedRatings' => ['G', 'PG'],
            'allowUnrated' => false,
        ]);

        foreach ($calls as $call) {
            $this->assertStringContainsString('content_rating IN', $call['sql']);
            $this->assertStringNotContainsString('content_rating IS NULL', $call['sql']);
        }
    }

    public function testQueryWithoutParentalCapAppliesNoRatingFilter(): void
    {
        // Regression guard: the owner / no-profile / no-cap path must produce the
        // exact same unfiltered query as before — no content_rating clause at all.
        $calls = $this->captureQueryCalls(['limit' => 50, 'offset' => 0]);

        foreach ($calls as $call) {
            $this->assertStringNotContainsString('content_rating IN', $call['sql']);
            $this->assertStringNotContainsString('content_rating IS NULL', $call['sql']);
        }
    }

    public function testQueryParentalCapWithEmptyAllowListAppliesNoFilter(): void
    {
        // An empty allow-list must NOT hide everything — it degrades to no cap.
        $calls = $this->captureQueryCalls(['allowedRatings' => []]);

        foreach ($calls as $call) {
            $this->assertStringNotContainsString('content_rating IN', $call['sql']);
        }
    }

    /**
     * Capture the SELECT SQL + bindings getByType() runs.
     *
     * @param array<int|string, mixed>|null $allowedRatings
     * @return array{sql: string, params: array<int, mixed>}
     */
    private function captureGetByTypeCall(?array $allowedRatings, bool $allowUnrated = true): array
    {
        $captured = ['sql' => '', 'params' => []];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql, $p = []) use (&$captured) {
            $captured = ['sql' => $sql, 'params' => is_array($p) ? $p : []];
            return [];
        });

        (new ItemRepository($db))->getByType('lib-1', 'movie', 100, 0, $allowedRatings, $allowUnrated);

        return $captured;
    }

    /**
     * SECURITY (S99): the bound `LIMIT ?` must be capped in the repository too, not
     * only at the request boundary — an absurd caller-supplied page size reaching
     * this query can OOM the resident Workerman worker that is serving every other
     * user, and the hub relay's browse-scope gate never inspects the query string.
     *
     * The ceiling must NOT be PageLimit::MAX: PhotoController's slideshow
     * legitimately asks for 10,000 rows, so clamping to 100 here would silently
     * truncate it.
     */
    #[DataProvider('getByTypeLimitProvider')]
    public function testGetByTypeClampsTheBoundRowLimit(int $requested, int $expected): void
    {
        $captured = ['sql' => '', 'params' => []];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql, $p = []) use (&$captured) {
            $captured = ['sql' => $sql, 'params' => is_array($p) ? $p : []];
            return [];
        });

        (new ItemRepository($db))->getByType('lib-1', 'movie', $requested, -5);

        // Bindings are [libraryId, type, limit, offset].
        $this->assertSame($expected, $captured['params'][2] ?? null);
        // A negative offset can never reach the query either.
        $this->assertSame(0, $captured['params'][3] ?? null);
    }

    /**
     * @return array<string, array{0: int, 1: int}>
     */
    public static function getByTypeLimitProvider(): array
    {
        return [
            'normal page passes through' => [100, 100],
            'photo slideshow page is preserved' => [10000, 10000],
            'absurd limit is capped' => [5000000, 10000],
            'PHP_INT_MAX is capped' => [PHP_INT_MAX, 10000],
            'zero becomes one' => [0, 1],
            'negative becomes one' => [-42, 1],
        ];
    }

    public function testGetByTypeWithoutCapIsUnfiltered(): void
    {
        // Default call (no cap) preserves today's behaviour exactly.
        $call = $this->captureGetByTypeCall(null);

        $this->assertStringContainsString('type = ?', $call['sql']);
        $this->assertStringNotContainsString('content_rating IN', $call['sql']);
        $this->assertStringNotContainsString('content_rating IS NULL', $call['sql']);
    }

    public function testGetByTypeWithCapFiltersRatingsAndHonorsAllowUnrated(): void
    {
        $call = $this->captureGetByTypeCall(['G', 'PG'], true);
        $this->assertStringContainsString('content_rating IN', $call['sql']);
        $this->assertStringContainsString('content_rating IS NULL', $call['sql']);
        $this->assertContains('G', $call['params']);
        $this->assertContains('PG', $call['params']);

        $callNoUnrated = $this->captureGetByTypeCall(['G', 'PG'], false);
        $this->assertStringContainsString('content_rating IN', $callNoUnrated['sql']);
        $this->assertStringNotContainsString('content_rating IS NULL', $callNoUnrated['sql']);
    }

    public function testGetByTypeWithEmptyCapAppliesNoFilter(): void
    {
        $call = $this->captureGetByTypeCall([]);
        $this->assertStringNotContainsString('content_rating IN', $call['sql']);
    }

    public function testExtractContentRatingReturnsNullForEmptyArray(): void
    {
        $this->assertNull(ItemRepository::extractContentRating([]));
    }

    public function testExtractContentRatingReturnsNullWhenRatingIsExplicitNull(): void
    {
        $this->assertNull(ItemRepository::extractContentRating(['rating' => null]));
    }

    /**
     * A non-string rating (array/int/float/bool) is NOT materialized — the
     * column stays NULL, exactly as JSON_UNQUOTE(JSON_EXTRACT()) yielded no
     * usable scalar string for these shapes.
     */
    #[DataProvider('malformedRatingShapes')]
    public function testExtractContentRatingReturnsNullForMalformedRatingShapes(mixed $rating): void
    {
        $this->assertNull(ItemRepository::extractContentRating(['rating' => $rating]));
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function malformedRatingShapes(): array
    {
        return [
            'array rating'  => [['R', 'PG']],
            'object rating' => [['label' => 'R']],
            'int rating'    => [13],
            'float rating'  => [1.5],
            'bool rating'   => [true],
        ];
    }

    public function testExtractContentRatingDecodesRawJsonStringBlob(): void
    {
        // The CLI/backfill path can hand it the raw JSON string.
        $this->assertSame('PG-13', ItemRepository::extractContentRating('{"rating":"PG-13","year":2012}'));
    }

    public function testExtractContentRatingReturnsNullForJsonStringWithoutRating(): void
    {
        $this->assertNull(ItemRepository::extractContentRating('{"year":2012}'));
    }

    public function testExtractContentRatingReturnsNullForInvalidJsonString(): void
    {
        $this->assertNull(ItemRepository::extractContentRating('not-json-at-all'));
        $this->assertNull(ItemRepository::extractContentRating('{"rating":'));
    }

    public function testExtractContentRatingReturnsNullForNonArrayNonStringInput(): void
    {
        $this->assertNull(ItemRepository::extractContentRating(null));
        $this->assertNull(ItemRepository::extractContentRating(42));
        $this->assertNull(ItemRepository::extractContentRating(true));
    }

    public function testExtractContentRatingReturnsNullWhenJsonStringDecodesToScalar(): void
    {
        // A JSON string that decodes to a non-array (e.g. a bare string/number)
        // is not a metadata blob → NULL.
        $this->assertNull(ItemRepository::extractContentRating('"R"'));
        $this->assertNull(ItemRepository::extractContentRating('123'));
    }

    public function testUpdateDoesNotTouchCanonicalKeyColumnWhenMetadataJsonAbsent(): void
    {
        // A non-metadata update (e.g. re-parenting) must NOT clobber the column.
        $capturedSql = null;
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->callback(function ($sql) use (&$capturedSql): bool {
                    $capturedSql = $sql;
                    return true;
                }),
                $this->anything()
            );

        $repo = new ItemRepository($db);
        $repo->update('episode-1', ['parent_id' => 'season-1']);

        $this->assertIsString($capturedSql);
        $this->assertStringNotContainsString('canonical_key', $capturedSql);
    }

    public function testUpdateHonorsExplicitCanonicalKeyOverDerivedMetadataValue(): void
    {
        // If a caller passes canonical_key explicitly AND a metadata_json, the
        // explicit column value must win (no double-set of the column).
        //
        // update() also syncs the media_item_genres join table (migration 051)
        // after the main UPDATE when metadata_json is present — captured here
        // only, so this test still isolates the main UPDATE's SQL/params.
        $capturedSql = null;
        $capturedParams = null;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql, $params = []) use (&$capturedSql, &$capturedParams) {
            if (str_starts_with(trim($sql), 'UPDATE media_items')) {
                $capturedSql = $sql;
                $capturedParams = $params;
            }
            return [];
        });

        $repo = new ItemRepository($db);
        $repo->update('series-1', [
            'metadata_json' => ['canonical_key' => 'from-blob'],
            'canonical_key' => 'explicit-wins',
        ]);

        $this->assertIsString($capturedSql);
        // canonical_key set exactly once (the explicit one), not duplicated.
        $this->assertSame(1, substr_count($capturedSql, 'canonical_key = ?'));
        $this->assertIsArray($capturedParams);
        $this->assertContains('explicit-wins', $capturedParams);
        $this->assertNotContains('from-blob', $capturedParams);
    }

    public function testDeleteRemovesItem(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->stringContains('DELETE FROM media_items WHERE id = ?'),
                ['test-id']
            );

        $repo = new ItemRepository($db);
        $repo->delete('test-id');
    }

    public function testSearchFuzzyReturnsMatchingItems(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([
            [
                'id' => 'movie-1',
                'name' => 'Test Movie',
                'type' => 'movie',
                'library_id' => 'lib-1',
                'path' => '/movies/test.mkv',
                'metadata_json' => '{}',
            ],
        ]);

        $repo = new ItemRepository($db);
        $result = $repo->searchFuzzy('test%_special');

        $this->assertCount(1, $result);
        $this->assertEquals('Test Movie', $result[0]['name']);
    }

    public function testSearchReturnsFullTextMatches(): void
    {
        $db = $this->createMock(Connection::class);
        // S97: search() now issues THREE statements — the FULLTEXT match over
        // non-music `media_items` rows, plus one music-container lookup per
        // `music_*` table. Only the first returns anything here.
        $db->method('query')->willReturnCallback(function (string $sql): array {
            if (str_contains($sql, 'MATCH(name) AGAINST(? IN BOOLEAN MODE)')) {
                return [
                    [
                        'id' => 'movie-1',
                        'name' => 'Test Movie',
                        'type' => 'movie',
                        'library_id' => 'lib-1',
                        'path' => '/movies/test.mkv',
                        'metadata_json' => '{}',
                    ],
                ];
            }

            return [];
        });

        $repo = new ItemRepository($db);
        $result = $repo->search('Test');

        $this->assertCount(1, $result);
        $this->assertEquals('Test Movie', $result[0]['name']);
    }

    public function testSearchFallsBackToLikeWhenFullTextErrors(): void
    {
        $db = $this->createMock(Connection::class);
        // A malformed BOOLEAN MODE query (e.g. an operator-only string) makes
        // MySQL throw; search() must degrade to the LIKE-based scan rather
        // than letting the exception bubble up and crash the request.
        $db->method('query')->willReturnCallback(function (string $sql) {
            if (str_contains($sql, 'IN BOOLEAN MODE')) {
                throw new \RuntimeException('syntax error in fulltext search expression');
            }
            return [
                [
                    'id' => 'movie-2',
                    'name' => 'Fallback Movie',
                    'type' => 'movie',
                    'library_id' => 'lib-1',
                    'path' => '/movies/fallback.mkv',
                    'metadata_json' => '{}',
                ],
            ];
        });

        $repo = new ItemRepository($db);
        $result = $repo->search('@@@');

        $this->assertCount(1, $result);
        $this->assertEquals('Fallback Movie', $result[0]['name']);
    }

    /**
     * S97 — artists and albums are matched on the AUTHORITATIVE music columns
     * (`music_artists.name` / `music_albums.title`), not on the
     * `media_items.name` mirror.
     *
     * ⚠ The premise this change was briefed on ("only track filenames are
     * searchable") is FALSE and was measured to be false on production: the
     * scanner stamps artist names and album titles straight into
     * `media_items.name`, and `MATCH(name) AGAINST('Eminem')` returned 135
     * `artist` + 74 `album` + 37 `track` rows. What was wrong is that the match
     * ran against a mirror column that nothing keeps in step with `music_*`, and
     * that orphaned mirror rows were served as results (see the test below).
     */
    public function testSearchMatchesArtistsAndAlbumsOnTheirMusicTableNames(): void
    {
        $db = $this->createMock(Connection::class);
        $seen = [];
        $db->method('query')->willReturnCallback(function (string $sql) use (&$seen): array {
            if (str_contains($sql, 'IN BOOLEAN MODE')) {
                $seen[] = 'media_items';
                // The non-music half finds nothing: this artist/album is only
                // reachable through the music tables.
                return [];
            }
            if (str_contains($sql, 'JOIN music_artists ar ON ar.media_item_id = mi.id')) {
                $seen[] = 'music_artists';
                return [[
                    'id' => 'artist-1', 'name' => 'Eminem', 'type' => 'artist',
                    'library_id' => 'lib-1', 'path' => '', 'metadata_json' => '{}',
                ]];
            }
            if (str_contains($sql, 'JOIN music_albums al ON al.media_item_id = mi.id')) {
                $seen[] = 'music_albums';
                return [[
                    'id' => 'album-1', 'name' => 'The Slim Shady LP', 'type' => 'album',
                    'library_id' => 'lib-1', 'path' => '', 'metadata_json' => '{}',
                ]];
            }
            return [];
        });

        $repo = new ItemRepository($db);
        $result = $repo->search('Eminem');

        $this->assertSame(['media_items', 'music_artists', 'music_albums'], $seen);
        $this->assertSame(['artist-1', 'album-1'], array_column($result, 'id'));
    }

    /**
     * S97 — the `media_items` half of a search must NOT return `artist`/`album`
     * rows on its own, or an orphaned mirror row (one that no `music_*` row
     * points at, i.e. adoption residue) comes back as a search hit that leads
     * nowhere. The type exclusion is what makes the music tables authoritative
     * for these two types.
     */
    public function testSearchExcludesArtistAndAlbumFromTheMediaItemsHalf(): void
    {
        $db = $this->createMock(Connection::class);
        $statements = [];
        $db->method('query')->willReturnCallback(function (string $sql) use (&$statements): array {
            $statements[] = $sql;
            return [];
        });

        $repo = new ItemRepository($db);
        $repo->searchFuzzy('Greatest Hits');

        $this->assertStringContainsString("type NOT IN ('artist', 'album')", $statements[0]);
    }

    /**
     * A database without the `music_*` tables (or any other failure in the music
     * half) must degrade to "no music hits", never to a 500 on the whole search.
     */
    public function testSearchStillReturnsNonMusicHitsWhenTheMusicTablesAreUnavailable(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql): array {
            if (str_contains($sql, 'music_artists') || str_contains($sql, 'music_albums')) {
                throw new \RuntimeException("Table 'phlix.music_artists' doesn't exist");
            }
            return [[
                'id' => 'movie-1', 'name' => 'Greatest Hits', 'type' => 'movie',
                'library_id' => 'lib-1', 'path' => '/movies/gh.mkv', 'metadata_json' => '{}',
            ]];
        });

        $repo = new ItemRepository($db);
        $result = $repo->searchFuzzy('Greatest Hits');

        $this->assertSame(['movie-1'], array_column($result, 'id'));
    }

    /**
     * S97 r1 — a FULL non-music half must not starve music out of the page.
     *
     * The merge used to concatenate (`media_items` half, then the music half) and
     * cut the combined list at `$limit`. So the moment the non-music half filled
     * the page — the default page is 50 and a broad query fills it easily — the
     * search returned ZERO artists and ZERO albums however well they matched.
     * Master's single `MATCH` over `media_items` could at least surface an artist
     * row in that case, so the concatenating version was a regression for exactly
     * the searches music matters most for.
     *
     * Anti-tautology: against the pre-fix `mergeSearchResults()` this fails —
     * the four movies consume the whole page and `artist-1` never appears.
     */
    public function testMusicHitsSurviveANonMusicHalfThatFillsThePage(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql): array {
            if (str_contains($sql, 'IN BOOLEAN MODE')) {
                $rows = [];
                for ($i = 1; $i <= 4; $i++) {
                    $rows[] = [
                        'id' => 'movie-' . $i, 'name' => 'Eminem Documentary ' . $i, 'type' => 'movie',
                        'library_id' => 'lib-1', 'path' => '/movies/' . $i . '.mkv', 'metadata_json' => '{}',
                    ];
                }
                return $rows;
            }
            if (str_contains($sql, 'JOIN music_artists ar ON ar.media_item_id = mi.id')) {
                return [[
                    'id' => 'artist-1', 'name' => 'Eminem', 'type' => 'artist',
                    'library_id' => 'lib-1', 'path' => '', 'metadata_json' => '{}',
                ]];
            }
            return [];
        });

        $repo = new ItemRepository($db);
        $result = $repo->search('Eminem', 4);

        $ids = array_column($result, 'id');

        $this->assertContains('artist-1', $ids, 'the artist must be reachable even with a full non-music half');
        $this->assertCount(4, $result, 'the caller-supplied limit is still respected');
        // The reservation is a floor for music, not a re-ranking: the best
        // non-music hits still lead the page.
        $this->assertSame(['movie-1', 'movie-2', 'movie-3', 'artist-1'], $ids);
    }

    /**
     * The reservation must not cost the non-music half anything when there are no
     * music hits to put in it — a floor for music, never a tax on everything else.
     */
    public function testAFullNonMusicHalfKeepsTheWholePageWhenThereAreNoMusicHits(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql): array {
            if (str_contains($sql, 'IN BOOLEAN MODE')) {
                $rows = [];
                for ($i = 1; $i <= 4; $i++) {
                    $rows[] = [
                        'id' => 'movie-' . $i, 'name' => 'Movie ' . $i, 'type' => 'movie',
                        'library_id' => 'lib-1', 'path' => '/movies/' . $i . '.mkv', 'metadata_json' => '{}',
                    ];
                }
                return $rows;
            }
            return [];
        });

        $repo = new ItemRepository($db);

        $this->assertSame(
            ['movie-1', 'movie-2', 'movie-3', 'movie-4'],
            array_column($repo->search('Movie', 4), 'id')
        );
    }

    /**
     * R-SERVER-20 (M-SERVER-08 minor-2) — the merge slice must obey the class's
     * OWN `ABSOLUTE_ROW_CEILING`, the same backstop every caller-fed SQL
     * `LIMIT ?` of the search trio already applies. Both halves arrive capped at
     * the ceiling, but the helper used to cut the combined list at the RAW caller
     * `$limit`, so a caller asking for more than the ceiling could be handed past
     * it — breaking the documented `[1, ABSOLUTE_ROW_CEILING]` page contract for
     * oversized requests while every legitimate page stayed unaffected.
     *
     * The two halves together hold exactly one row more than the ceiling — just
     * enough to prove the clamp bites and nothing more.
     *
     * Anti-tautology: against the pre-fix `mergeSearchResults()` this fails — the
     * oversized request hands back one row over the ceiling.
     */
    public function testTheMergeSliceIsClampedAtTheAbsoluteRowCeiling(): void
    {
        $ceilingConst = (new \ReflectionClassConstant(
            ItemRepository::class,
            'ABSOLUTE_ROW_CEILING'
        ))->getValue();
        $ceiling = is_int($ceilingConst) ? $ceilingConst : 0;
        $this->assertGreaterThan(0, $ceiling);

        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql) use ($ceiling): array {
            if (str_contains($sql, 'IN BOOLEAN MODE')) {
                $rows = [];
                for ($i = 1; $i <= intdiv($ceiling, 2) + 1; $i++) {
                    $rows[] = [
                        'id' => 'movie-' . $i, 'name' => 'Eminem Documentary ' . $i, 'type' => 'movie',
                        'library_id' => 'lib-1', 'path' => '/movies/' . $i . '.mkv', 'metadata_json' => '{}',
                    ];
                }
                return $rows;
            }
            if (str_contains($sql, 'JOIN music_artists ar ON ar.media_item_id = mi.id')) {
                $rows = [];
                for ($i = 1; $i <= intdiv($ceiling, 2); $i++) {
                    $rows[] = [
                        'id' => 'artist-' . $i, 'name' => 'Eminem Variant ' . $i, 'type' => 'artist',
                        'library_id' => 'lib-1', 'path' => '', 'metadata_json' => '{}',
                    ];
                }
                return $rows;
            }
            return [];
        });

        $repo = new ItemRepository($db);
        $result = $repo->search('Eminem', $ceiling + 1);

        $this->assertLessThanOrEqual(
            $ceiling,
            count($result),
            'a merged search response must never exceed the absolute row ceiling'
        );
    }

    public function testCountByTypeReturnsCorrectCount(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([['count' => 5]]);

        $repo = new ItemRepository($db);
        $result = $repo->countByType('lib-1', 'movie');

        $this->assertEquals(5, $result);
    }

    public function testCountInLibraryBareBrowseCountsTheWholeLibrary(): void
    {
        $capturedSql = '';
        $capturedParams = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')
            ->willReturnCallback(function (string $sql, $params = []) use (&$capturedSql, &$capturedParams) {
                $capturedSql = $sql;
                $capturedParams = $params;

                return [['count' => 128]];
            });

        $repo = new ItemRepository($db);
        $this->assertSame(128, $repo->countInLibrary('lib-1'));
        $this->assertSame(
            'SELECT COUNT(*) as count FROM media_items WHERE library_id = ?',
            $capturedSql
        );
        $this->assertSame(['lib-1'], $capturedParams);
        // A total counts the FILTERED SET, never just the page: no LIMIT clause.
        $this->assertStringNotContainsString('LIMIT', $capturedSql);
    }

    public function testCountInLibraryThreadsTypeAndRatingCapIntoTheWhere(): void
    {
        $capturedSql = '';
        $capturedParams = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')
            ->willReturnCallback(function (string $sql, $params = []) use (&$capturedSql, &$capturedParams) {
                $capturedSql = $sql;
                $capturedParams = $params;

                return [['count' => 3]];
            });

        $repo = new ItemRepository($db);
        $this->assertSame(3, $repo->countInLibrary('lib-1', 'movie', ['G', 'PG'], true));
        $this->assertSame(
            'SELECT COUNT(*) as count FROM media_items'
                . ' WHERE library_id = ? AND type = ? AND (content_rating IN (?,?) OR content_rating IS NULL)',
            $capturedSql
        );
        $this->assertSame(['lib-1', 'movie', 'G', 'PG'], $capturedParams);
    }

    public function testCountInLibraryWithNoUnratedExcludesTheNullSide(): void
    {
        $capturedSql = '';
        $db = $this->createMock(Connection::class);
        $db->method('query')
            ->willReturnCallback(function (string $sql, $params = []) use (&$capturedSql) {
                $capturedSql = $sql;

                return [['count' => 0]];
            });

        $repo = new ItemRepository($db);
        $this->assertSame(0, $repo->countInLibrary('lib-1', null, ['G'], false));
        $this->assertStringNotContainsString('IS NULL', $capturedSql);
    }

    public function testGetRecentlyAddedReturnsItems(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([
            [
                'id' => 'movie-1',
                'name' => 'Recent Movie',
                'type' => 'movie',
                'library_id' => 'lib-1',
                'path' => '/movies/recent.mkv',
                'metadata_json' => '{}',
            ],
        ]);

        $repo = new ItemRepository($db);
        $result = $repo->getRecentlyAdded('lib-1', 20);

        $this->assertCount(1, $result);
    }

    public function testGetItemStreamsReturnsStreams(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([
            [
                'id' => 'stream-1',
                'media_item_id' => 'movie-1',
                'stream_index' => 0,
                'stream_type' => 'video',
                'codec' => 'h264',
                'language' => null,
                'bitrate' => 5000000,
                'width' => 1920,
                'height' => 1080,
            ],
        ]);

        $repo = new ItemRepository($db);
        $result = $repo->getItemStreams('movie-1');

        $this->assertCount(1, $result);
        $this->assertEquals('video', $result[0]['stream_type']);
    }

    /**
     * SV-1.1(a): the persisted media_streams color columns (migration 073) are
     * READ into an extractColorMetadata()-shaped array so the HDR tone-map
     * decision can be sourced from the scan instead of a live probe. DECIMAL
     * columns arrive from the driver as strings — assert they are cast to float.
     */
    public function testGetVideoStreamColorMetadataReturnsPersistedColorForVideoStream(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->logicalAnd(
                    $this->stringContains('FROM media_streams'),
                    $this->stringContains("stream_type = 'video'"),
                    $this->stringContains('color_transfer')
                ),
                ['movie-1']
            )
            ->willReturn([
                [
                    'color_space' => 'bt2020nc',
                    'color_transfer' => 'smpte2084',
                    'color_primaries' => 'bt2020',
                    'max_luminance' => '1000.00',
                    'avg_luminance' => '200.00',
                ],
            ]);

        $repo = new ItemRepository($db);

        $this->assertSame([
            'color_space' => 'bt2020nc',
            'color_transfer' => 'smpte2084',
            'color_primaries' => 'bt2020',
            'max_luminance' => 1000.0,
            'avg_luminance' => 200.0,
        ], $repo->getVideoStreamColorMetadata('movie-1'));
    }

    /**
     * SV-1.1(a) byte-identity: a populated row (color_transfer present) with
     * individually-NULL space/primaries/luminance must fill the SAME per-field
     * defaults FfmpegRunner::extractColorMetadata() applies, so the decision +
     * resolved tone-map filter are identical to the probe-derived path.
     */
    public function testGetVideoStreamColorMetadataDefaultsMissingColumnsLikeExtractColorMetadata(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([
            [
                'color_space' => null,
                'color_transfer' => 'arib-std-b67',
                'color_primaries' => null,
                'max_luminance' => null,
                'avg_luminance' => null,
            ],
        ]);

        $repo = new ItemRepository($db);

        $this->assertSame([
            'color_space' => 'bt2020nc',
            'color_transfer' => 'arib-std-b67',
            'color_primaries' => 'bt2020',
            'max_luminance' => 1000.0,
            'avg_luminance' => 200.0,
        ], $repo->getVideoStreamColorMetadata('movie-1'));
    }

    /**
     * SV-1.1(a): no video-stream row → null, so the caller falls back to a live
     * probe (unscanned item / audio-only media).
     */
    public function testGetVideoStreamColorMetadataReturnsNullWhenNoVideoStreamRow(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);

        $repo = new ItemRepository($db);

        $this->assertNull($repo->getVideoStreamColorMetadata('movie-1'));
    }

    /**
     * SV-1.1(a): a pre-073 / un-rescanned video-stream row whose color columns are
     * ALL NULL must return null (NOT misleading SDR-looking defaults) so the
     * caller falls back to the live probe — otherwise genuine HDR content whose
     * columns were never populated would be washed out.
     */
    public function testGetVideoStreamColorMetadataReturnsNullForPre073UnpopulatedRow(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([
            [
                'color_space' => null,
                'color_transfer' => null,
                'color_primaries' => null,
                'max_luminance' => null,
                'avg_luminance' => null,
            ],
        ]);

        $repo = new ItemRepository($db);

        $this->assertNull($repo->getVideoStreamColorMetadata('movie-1'));
    }

    /**
     * SV-1.1(a): a malformed result set whose first element is not an
     * associative row (defensive guard) resolves to null → the caller falls back
     * to the live probe rather than crashing on a non-array row.
     */
    public function testGetVideoStreamColorMetadataReturnsNullForNonArrayRow(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([42]);

        $repo = new ItemRepository($db);

        $this->assertNull($repo->getVideoStreamColorMetadata('movie-1'));
    }

    public function testAddStreamInsertsStream(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->stringContains('INSERT INTO media_streams'),
                $this->callback(function ($params) {
                    // 17 bindings: migration 071 added channels/title/is_default;
                    // migration 073 (SV-1.1) added color_space/color_transfer/
                    // color_primaries/max_luminance/avg_luminance.
                    return count($params) === 17
                        && $params[1] === 'movie-1'
                        && $params[2] === 0
                        && $params[3] === 'video'
                        && $params[4] === 'h264'
                        && $params[7] === null   // channels (video row)
                        && $params[10] === null  // title
                        && $params[11] === 0     // is_default defaults to 0
                        && $params[12] === null  // color_space (unset)
                        && $params[13] === null  // color_transfer (unset)
                        && $params[14] === null  // color_primaries (unset)
                        && $params[15] === null  // max_luminance (unset)
                        && $params[16] === null; // avg_luminance (unset)
                })
            );

        $repo = new ItemRepository($db);
        $id = $repo->addStream('movie-1', [
            'stream_index' => 0,
            'stream_type' => 'video',
            'codec' => 'h264',
        ]);

        $this->assertNotEmpty($id);
    }

    public function testAddStreamPersistsTrackMetadataColumns(): void
    {
        // Migration 071: channels/title/is_default flow through to the INSERT
        // so audio + subtitle track menus have real metadata to shape.
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->logicalAnd(
                    $this->stringContains('INSERT INTO media_streams'),
                    $this->stringContains('channels'),
                    $this->stringContains('title'),
                    $this->stringContains('is_default')
                ),
                $this->callback(function ($params) {
                    // 17 bindings after migration 073 (SV-1.1) color columns.
                    return count($params) === 17
                        && $params[3] === 'audio'
                        && $params[5] === 'eng'      // language
                        && $params[7] === 6          // channels
                        && $params[10] === 'Surround 5.1' // title
                        && $params[11] === 1;        // is_default
                })
            );

        $repo = new ItemRepository($db);
        $id = $repo->addStream('movie-1', [
            'stream_index' => 1,
            'stream_type' => 'audio',
            'codec' => 'ac3',
            'language' => 'eng',
            'bitrate' => 448000,
            'channels' => 6,
            'title' => 'Surround 5.1',
            'is_default' => 1,
        ]);

        $this->assertNotEmpty($id);
    }

    public function testAddStreamPersistsColorMetadataColumns(): void
    {
        // Migration 073 (SV-1.1): HDR color metadata flows through the INSERT so
        // the transcode/tone-map pipeline can read the source's color primaries
        // and mastering-display luminance. Luminance is is_numeric-guarded and
        // cast to float; a non-numeric value persists as NULL.
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->logicalAnd(
                    $this->stringContains('INSERT INTO media_streams'),
                    $this->stringContains('color_space'),
                    $this->stringContains('color_transfer'),
                    $this->stringContains('color_primaries'),
                    $this->stringContains('max_luminance'),
                    $this->stringContains('avg_luminance')
                ),
                $this->callback(function ($params) {
                    return count($params) === 17
                        && $params[12] === 'bt2020nc'   // color_space
                        && $params[13] === 'smpte2084'  // color_transfer
                        && $params[14] === 'bt2020'     // color_primaries
                        && $params[15] === 1000.0       // max_luminance: numeric → float
                        && $params[16] === null;        // avg_luminance: non-numeric → NULL
                })
            );

        $repo = new ItemRepository($db);
        $id = $repo->addStream('movie-1', [
            'stream_index' => 0,
            'stream_type' => 'video',
            'codec' => 'hevc',
            'color_space' => 'bt2020nc',
            'color_transfer' => 'smpte2084',
            'color_primaries' => 'bt2020',
            'max_luminance' => '1000',   // numeric string → (float) 1000.0
            'avg_luminance' => 'N/A',    // non-numeric → is_numeric guard → NULL
        ]);

        $this->assertNotEmpty($id);
    }

    public function testGetItemStreamsAliasesIsDefaultAsDisposition(): void
    {
        // StreamTrackShaper reads the ffprobe-shaped `disposition` key; the
        // repository surfaces the stored is_default column under that name.
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([
            [
                'id' => 'stream-2',
                'media_item_id' => 'movie-1',
                'stream_index' => 1,
                'stream_type' => 'audio',
                'codec' => 'ac3',
                'is_default' => 1,
            ],
        ]);

        $repo = new ItemRepository($db);
        $result = $repo->getItemStreams('movie-1');

        $this->assertSame(1, $result[0]['disposition']);
    }

    public function testMarkStreamsProbedStampsMediaItem(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->logicalAnd(
                    $this->stringContains('UPDATE media_items'),
                    $this->stringContains('streams_probed_at = NOW()')
                ),
                ['movie-1']
            );

        $repo = new ItemRepository($db);
        $repo->markStreamsProbed('movie-1');
    }

    public function testDeleteStreamsByItemDeletesAllStreamsForItem(): void
    {
        // Idempotent stream replace (step A1): the scanner clears an item's
        // existing media_streams rows before re-inserting a fresh probe so a
        // rescan never duplicates rows.
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->stringContains('DELETE FROM media_streams WHERE media_item_id = ?'),
                ['movie-1']
            );

        $repo = new ItemRepository($db);
        $repo->deleteStreamsByItem('movie-1');
    }

    public function testBatchCreateCreatesMultipleItems(): void
    {
        // Each create() also syncs the media_item_genres join table (migration
        // 051) after its INSERT, so `query()` is called more than once per
        // item overall — count only the media_items INSERTs specifically.
        $insertCount = 0;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql) use (&$insertCount) {
            if (str_starts_with(trim($sql), 'INSERT INTO media_items')) {
                $insertCount++;
            }
            return [];
        });

        $repo = new ItemRepository($db);
        $ids = $repo->batchCreate([
            [
                'library_id' => 'lib-1',
                'name' => 'Movie 1',
                'type' => 'movie',
                'path' => '/movies/movie1.mkv',
            ],
            [
                'library_id' => 'lib-1',
                'name' => 'Movie 2',
                'type' => 'movie',
                'path' => '/movies/movie2.mkv',
            ],
        ]);

        $this->assertCount(2, $ids);
        $this->assertSame(2, $insertCount);
    }

    public function testHydrateItemDecodesMetadata(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([
            [
                'id' => 'test-id',
                'name' => 'Test Movie',
                'type' => 'movie',
                'library_id' => 'lib-1',
                'path' => '/movies/test.mkv',
                'metadata_json' => '{"year": 2020, "director": "Test Director"}',
            ]
        ]);

        $repo = new ItemRepository($db);
        $result = $repo->findById('test-id');

        $this->assertEquals(['year' => 2020, 'director' => 'Test Director'], ($result ?? [])['metadata']);
    }

    public function testFindShowsWithUnfingerprintedEpisodesReturnsDistinctShowIds(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([
            ['show_id' => 'show-1'],
            ['show_id' => 'show-2'],
        ]);

        $repo = new ItemRepository($db);
        $result = $repo->findShowsWithUnfingerprintedEpisodes(20);

        $this->assertCount(2, $result);
        $this->assertEquals('show-1', $result[0]);
        $this->assertEquals('show-2', $result[1]);
    }

    public function testFindShowsWithUnfingerprintedEpisodesReturnsEmptyWhenNoUnfingerprintedEpisodes(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);

        $repo = new ItemRepository($db);
        $result = $repo->findShowsWithUnfingerprintedEpisodes(20);

        $this->assertEmpty($result);
    }

    public function testFindShowsWithUnfingerprintedEpisodesReturnsEmptyWhenDbReturnsNonArray(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn(null);

        $repo = new ItemRepository($db);
        $result = $repo->findShowsWithUnfingerprintedEpisodes(20);

        $this->assertEmpty($result);
    }

    public function testFindShowsWithUnfingerprintedEpisodesRespectsLimit(): void
    {
        $db = $this->createMock(Connection::class);
        // Verify the query uses the limit parameter
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->stringContains('LIMIT ?'),
                $this->callback(function ($params) {
                    return is_array($params) && ($params[0] ?? null) === 10;
                })
            )
            ->willReturn([]);

        $repo = new ItemRepository($db);
        $repo->findShowsWithUnfingerprintedEpisodes(10);
    }

    public function testQueryReturnsItemsAndPagination(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnOnConsecutiveCalls(
            [['count' => 2]],
            [
                [
                    'id' => 'movie-1',
                    'name' => 'Test Movie',
                    'type' => 'movie',
                    'library_id' => 'lib-1',
                    'path' => '/movies/test.mkv',
                    'metadata_json' => '{"year": 2020, "poster_url": "http://example.com/poster.jpg"}',
                ],
                [
                    'id' => 'movie-2',
                    'name' => 'Another Movie',
                    'type' => 'movie',
                    'library_id' => 'lib-1',
                    'path' => '/movies/another.mkv',
                    'metadata_json' => '{"year": 2021, "poster_url": "http://example.com/poster2.jpg"}',
                ],
            ]
        );

        $repo = new ItemRepository($db);
        $result = $repo->query(['limit' => 50, 'offset' => 0]);

        $this->assertArrayHasKey('items', $result);
        $this->assertArrayHasKey('total', $result);
        $this->assertArrayHasKey('limit', $result);
        $this->assertArrayHasKey('offset', $result);
        $this->assertEquals(2, $result['total']);
        $this->assertEquals(50, $result['limit']);
        $this->assertEquals(0, $result['offset']);
        $this->assertCount(2, $result['items']);
    }

    public function testQueryWithLibraryIdFiltersCorrectly(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->exactly(2))
            ->method('query')
            ->with(
                $this->stringContains('library_id = ?'),
                $this->callback(function ($params) {
                    return is_array($params) && in_array('lib-specific', $params, true);
                })
            )
            ->willReturnOnConsecutiveCalls([['count' => 0]], []);

        $repo = new ItemRepository($db);
        $repo->query(['limit' => 50], 'lib-specific');
    }

    public function testQueryWithParentIdScopesToChildren(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->exactly(2))
            ->method('query')
            ->with(
                $this->stringContains('parent_id = ?'),
                $this->callback(function ($params) {
                    return is_array($params) && in_array('series-7', $params, true);
                })
            )
            ->willReturnOnConsecutiveCalls([['count' => 0]], []);

        $repo = new ItemRepository($db);
        $repo->query(['parentId' => 'series-7']);
    }

    public function testQueryWithTopLevelExcludesChildren(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->exactly(2))
            ->method('query')
            ->with($this->stringContains('parent_id IS NULL'))
            ->willReturnOnConsecutiveCalls([['count' => 0]], []);

        $repo = new ItemRepository($db);
        $repo->query(['topLevel' => true]);
    }

    public function testQueryParentIdWinsOverTopLevel(): void
    {
        $db = $this->createMock(Connection::class);
        // parentId and topLevel are mutually exclusive — parentId wins, so the
        // WHERE must use `parent_id = ?` and NOT the top-level `IS NULL` clause.
        $db->expects($this->exactly(2))
            ->method('query')
            ->with($this->callback(function (string $sql): bool {
                return str_contains($sql, 'parent_id = ?') && !str_contains($sql, 'parent_id IS NULL');
            }))
            ->willReturnOnConsecutiveCalls([['count' => 0]], []);

        $repo = new ItemRepository($db);
        $repo->query(['parentId' => 'series-7', 'topLevel' => true]);
    }

    public function testQueryWithMatchedFiltersOnMetadataRefreshedNotNull(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->exactly(2))
            ->method('query')
            ->with($this->stringContains('metadata_refreshed_at IS NOT NULL'))
            ->willReturnOnConsecutiveCalls([['count' => 0]], []);

        $repo = new ItemRepository($db);
        $repo->query(['match' => 'matched']);
    }

    public function testQueryWithUnmatchedFiltersOnMetadataRefreshedIsNull(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->exactly(2))
            ->method('query')
            ->with($this->callback(function (string $sql): bool {
                return str_contains($sql, 'metadata_refreshed_at IS NULL')
                    && !str_contains($sql, 'metadata_refreshed_at IS NOT NULL');
            }))
            ->willReturnOnConsecutiveCalls([['count' => 0]], []);

        $repo = new ItemRepository($db);
        $repo->query(['match' => 'unmatched']);
    }

    public function testQueryWithCompaniesFiltersOnProductionCompaniesOrStudio(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->exactly(2))
            ->method('query')
            ->with(
                $this->callback(function (string $sql): bool {
                    // Matches the rich production_companies[*].name array OR the
                    // legacy single studio string.
                    return str_contains($sql, "'\$.production_companies[*].name'")
                        && str_contains($sql, "JSON_EXTRACT(metadata_json, '\$.studio')) = ?");
                }),
                $this->callback(function ($params): bool {
                    // LIKE wildcard binding for JSON_SEARCH + exact binding for the
                    // studio comparison, both for "Warner Bros.".
                    return is_array($params)
                        && in_array('%Warner Bros.%', $params, true)
                        && in_array('Warner Bros.', $params, true);
                }),
            )
            ->willReturnOnConsecutiveCalls([['count' => 0]], []);

        $repo = new ItemRepository($db);
        $repo->query(['companies' => ['Warner Bros.']]);
    }

    public function testQueryWithMultipleCompaniesCombinesAsOr(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->exactly(2))
            ->method('query')
            ->with($this->callback(function (string $sql): bool {
                // Two company clauses OR-ed together (any-match), each itself an
                // (array-name OR studio) pair.
                return substr_count($sql, "'\$.production_companies[*].name'") === 2;
            }))
            ->willReturnOnConsecutiveCalls([['count' => 0]], []);

        $repo = new ItemRepository($db);
        $repo->query(['companies' => ['Warner Bros.', 'FOX']]);
    }

    public function testLetterCountsGroupsByFirstLetterAndShapesRows(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with($this->callback(function (string $sql): bool {
                // Buckets by the first letter of the materialized sort key
                // column (so "The Plot" counts under P), not the raw first char.
                return str_contains($sql, 'UPPER(LEFT(sort_title, 1))')
                    && str_contains($sql, 'AS letter')
                    && str_contains($sql, 'GROUP BY letter');
            }))
            ->willReturn([
                ['letter' => 'A', 'n' => 12],
                ['letter' => 'B', 'n' => '5'], // numeric-string count tolerated
                ['letter' => '', 'n' => 3],    // empty sort key → folded to '#', not dropped
            ]);

        $repo = new ItemRepository($db);
        $this->assertSame(
            [
                ['letter' => 'A', 'count' => 12],
                ['letter' => 'B', 'count' => 5],
                ['letter' => '#', 'count' => 3],
            ],
            $repo->letterCounts(['topLevel' => true], 'lib-1'),
        );
    }

    public function testLetterCountsAppliesTheSameFiltersAsQuery(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with($this->callback(function (string $sql): bool {
                return str_contains($sql, 'library_id = ?')
                    && str_contains($sql, 'parent_id IS NULL')
                    && str_contains($sql, 'metadata_refreshed_at IS NULL');
            }))
            ->willReturn([]);

        $repo = new ItemRepository($db);
        $repo->letterCounts(['topLevel' => true, 'match' => 'unmatched'], 'lib-7');
    }

    public function testQueryDefaultNameSortIgnoresLeadingArticle(): void
    {
        $db = $this->createMock(Connection::class);
        // count() then the paged SELECT share the matcher; only the SELECT carries
        // ORDER BY. The default name sort files "The Plot" under P (article-stripped
        // key first) then falls back to the raw name as a stable tiebreak.
        $db->expects($this->exactly(2))
            ->method('query')
            ->with($this->callback(function (string $sql): bool {
                if (str_contains($sql, 'COUNT(*)')) {
                    return true; // the count query has no ORDER BY
                }
                // Materialized sort_title column first (files "The Plot" under P),
                // then the raw name as a stable tiebreak.
                return str_contains($sql, 'ORDER BY sort_title ASC, name ASC');
            }))
            ->willReturnOnConsecutiveCalls([['count' => 0]], []);

        $repo = new ItemRepository($db);
        $repo->query([]); // defaults: sort=name, order=asc
    }

    public function testQueryNameSortDescAppliesDescToBothKeys(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->exactly(2))
            ->method('query')
            ->with($this->callback(function (string $sql): bool {
                if (str_contains($sql, 'COUNT(*)')) {
                    return true;
                }
                return str_contains($sql, 'ORDER BY sort_title DESC, name DESC');
            }))
            ->willReturnOnConsecutiveCalls([['count' => 0]], []);

        $repo = new ItemRepository($db);
        $repo->query(['sort' => 'name', 'order' => 'desc']);
    }

    public function testQueryYearSortKeepsArticleInsensitiveTiebreak(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->exactly(2))
            ->method('query')
            ->with($this->callback(function (string $sql): bool {
                if (str_contains($sql, 'COUNT(*)')) {
                    return true;
                }
                // M-SERVER-18 (W-min100): year primary = the materialized,
                // indexed column (migration 121), then the materialized
                // sort_title as the tiebreak — never the per-row JSON CAST.
                return str_contains($sql, 'ORDER BY year_sort ASC')
                    && str_contains($sql, 'ASC, sort_title ASC, name ASC');
            }))
            ->willReturnOnConsecutiveCalls([['count' => 0]], []);

        $repo = new ItemRepository($db);
        $repo->query(['sort' => 'year']);
    }

    public function testQueryRatingSortOrdersByMaterializedContentRatingColumn(): void
    {
        // P1-S2: Browse "sort by rating" (?sort=rating → rating_sort) now uses the
        // denormalized `rating_score` column directly instead of CASE/WHEN on
        // `content_rating`. Items with no rating (rating_score IS NULL) sort to
        // the end via 'rating_score DESC' — NULLS LAST is implicit in DESC ordering.
        $db = $this->createMock(Connection::class);
        $db->expects($this->exactly(2))
            ->method('query')
            ->with($this->callback(function (string $sql): bool {
                if (str_contains($sql, 'COUNT(*)') || str_contains($sql, 'metadata_ratings')) {
                    return true;
                }
                // Rating sort uses the indexed rating_score column directly.
                // The old JSON extraction and CASE/WHEN content_rating approach
                // are both gone from the ORDER BY.
                return str_contains($sql, 'rating_score DESC')
                    && str_contains($sql, 'sort_title')
                    && str_contains($sql, 'name')
                    && !str_contains($sql, "WHEN content_rating = 'G' THEN")
                    && !str_contains($sql, "JSON_EXTRACT(metadata_json, '\$.rating')");
            }))
            ->willReturnOnConsecutiveCalls([['count' => 0]], []);

        $repo = new ItemRepository($db);
        $repo->query(['sort' => 'rating']);
    }

    public function testQueryDateAddedSortIsNotArticleStripped(): void
    {
        $db = $this->createMock(Connection::class);
        // `date_added` → created_at must keep its natural ordering: no
        // article-stripping CASE applied to a timestamp column.
        $db->expects($this->exactly(2))
            ->method('query')
            ->with($this->callback(function (string $sql): bool {
                if (str_contains($sql, 'COUNT(*)')) {
                    return true;
                }
                return str_contains($sql, 'ORDER BY created_at ASC')
                    && !str_contains($sql, 'TRIM(CASE');
            }))
            ->willReturnOnConsecutiveCalls([['count' => 0]], []);

        $repo = new ItemRepository($db);
        $repo->query(['sort' => 'date_added']);
    }

    public function testGetByLibraryOrdersByArticleStrippedTitle(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with($this->callback(function (string $sql): bool {
                return str_contains($sql, 'ORDER BY sort_title ASC, name ASC')
                    && str_contains($sql, 'LIMIT ? OFFSET ?');
            }))
            ->willReturn([]);

        $repo = new ItemRepository($db);
        $repo->getByLibrary('lib-1');
    }

    public function testQueryTopLevelIgnoredWhenSearching(): void
    {
        $db = $this->createMock(Connection::class);
        // An active search must span the whole library, so `topLevel` is dropped
        // (no `parent_id IS NULL` clause) when a search term is present.
        $db->expects($this->exactly(2))
            ->method('query')
            ->with($this->callback(function (string $sql): bool {
                return !str_contains($sql, 'parent_id IS NULL');
            }))
            ->willReturnOnConsecutiveCalls([['count' => 0]], []);

        $repo = new ItemRepository($db);
        $repo->query(['topLevel' => true, 'search' => 'batman']);
    }

    public function testQueryWithSearchAppliesFullTextOrLike(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->exactly(2))
            ->method('query')
            ->with(
                $this->stringContains('MATCH(name) AGAINST(? IN BOOLEAN MODE) OR name LIKE ?')
            )
            ->willReturnOnConsecutiveCalls([['count' => 1]], [['id' => 'movie-1', 'name' => 'Batman', 'type' => 'movie', 'library_id' => 'lib-1', 'path' => '/m/batman.mkv', 'metadata_json' => '{}']]);

        $repo = new ItemRepository($db);
        $result = $repo->query(['search' => 'batman']);

        $this->assertCount(1, $result['items']);
        $this->assertEquals('Batman', $result['items'][0]['name']);
    }

    public function testQueryWithYearRangeFiltersCorrectly(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->exactly(2))
            ->method('query')
            ->with(
                $this->stringContains('year_sort >= ?'),
                $this->callback(function ($params) {
                    return is_array($params) && in_array(2010, $params, true) && in_array(2020, $params, true);
                })
            )
            ->willReturnOnConsecutiveCalls([['count' => 0]], []);

        $repo = new ItemRepository($db);
        $repo->query(['yearFrom' => 2010, 'yearTo' => 2020]);
    }

    public function testQueryWithRatingsFilterAppliesCorrectly(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->exactly(2))
            ->method('query')
            ->willReturnOnConsecutiveCalls([['count' => 0]], []);

        $repo = new ItemRepository($db);
        $result = $repo->query(['ratings' => ['PG', 'R']]);

        $this->assertEquals(0, $result['total']);
    }

    public function testQueryWithGenresFilterAppliesCorrectly(): void
    {
        $db = $this->createMock(Connection::class);
        // Genre filtering is an EXISTS correlated subquery against the
        // media_item_genres join table (migration 051), which replaced the
        // migration 050 multi-valued functional index over
        // metadata_json.$.genres after that index reproducibly triggered real
        // InnoDB purge-thread errors under sustained churn.
        $db->expects($this->exactly(2))
            ->method('query')
            ->with(
                $this->stringContains('EXISTS (')
            )
            ->willReturnOnConsecutiveCalls([['count' => 0]], []);

        $repo = new ItemRepository($db);
        $repo->query(['genres' => ['Action', 'Drama']]);
    }

    public function testQueryGenresFilterBuildsExactExistsClauseAndBindingOrder(): void
    {
        // Strengthens testQueryWithGenresFilterAppliesCorrectly (which only
        // asserts stringContains('EXISTS (')) with the EXACT clause shape,
        // exact placeholder count, and exact binding order — a swapped
        // binding, a wrong placeholder count, or a dropped array_filter (that
        // would let '' or a non-string genre leak into the bindings) would
        // pass the weaker assertion but fails here.
        $calls = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql, $params = []) use (&$calls) {
            $calls[] = ['sql' => $sql, 'params' => $params];
            return str_starts_with(trim($sql), 'SELECT COUNT') ? [['count' => 0]] : [];
        });

        $repo = new ItemRepository($db);
        // '' and 123 (non-string) must be filtered out of both the SQL
        // placeholder count and the bound values.
        $repo->query(['genres' => ['Action', '', 123, 'Drama'], 'limit' => 10, 'offset' => 5], 'lib-1');

        $this->assertCount(2, $calls);
        [$countCall, $selectCall] = $calls;

        foreach ([$countCall, $selectCall] as $call) {
            $this->assertStringContainsString('library_id = ?', $call['sql']);
            $this->assertStringContainsString('EXISTS (', $call['sql']);
            $this->assertStringContainsString('FROM media_item_genres mig', $call['sql']);
            $this->assertStringContainsString('mig.media_item_id = media_items.id', $call['sql']);
            // Exactly 2 placeholders — proves the blank string and the
            // non-string 123 were filtered out, not just "some" of them.
            $this->assertStringContainsString('mig.genre IN (?,?)', $call['sql']);
        }

        $this->assertSame(['lib-1', 'Action', 'Drama'], $countCall['params']);
        $this->assertSame(['lib-1', 'Action', 'Drama', 10, 5], $selectCall['params']);
    }

    public function testGetByAllowedGenresWithEmptyArrayDelegatesToGetByLibrary(): void
    {
        // The empty-allow-list short circuit (line ~1383) must never build
        // the EXISTS/NOT EXISTS genre clause at all — it must be
        // byte-identical to a plain getByLibrary() call.
        $capturedSql = null;
        $capturedBindings = null;
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->callback(function (string $sql) use (&$capturedSql): bool {
                    $capturedSql = $sql;
                    return true;
                }),
                $this->callback(function (array $bindings) use (&$capturedBindings): bool {
                    $capturedBindings = $bindings;
                    return true;
                })
            )
            ->willReturn([]);

        $repo = new ItemRepository($db);
        $result = $repo->getByAllowedGenres('lib-1', [], 50, 10);

        $this->assertSame([], $result);
        $this->assertIsString($capturedSql);
        $this->assertStringNotContainsString('EXISTS', $capturedSql);
        $this->assertStringContainsString('WHERE library_id = ?', $capturedSql);
        $this->assertSame(['lib-1', 50, 10], $capturedBindings);
    }

    public function testGetByAllowedGenresBuildsExistsOrNotExistsQueryWithExactBindingOrder(): void
    {
        $capturedSql = null;
        $capturedBindings = null;
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->callback(function (string $sql) use (&$capturedSql): bool {
                    $capturedSql = $sql;
                    return true;
                }),
                $this->callback(function (array $bindings) use (&$capturedBindings): bool {
                    $capturedBindings = $bindings;
                    return true;
                })
            )
            ->willReturn([]);

        $repo = new ItemRepository($db);
        $repo->getByAllowedGenres('lib-1', ['Action', 'Drama'], 50, 10);

        $this->assertIsString($capturedSql);
        $this->assertStringContainsString('WHERE library_id = ?', $capturedSql);
        $this->assertStringContainsString('EXISTS (', $capturedSql);
        $this->assertStringContainsString('FROM media_item_genres mig', $capturedSql);
        $this->assertStringContainsString('mig.media_item_id = media_items.id', $capturedSql);
        // Exactly 2 placeholders for the 2 allowed genres.
        $this->assertStringContainsString('mig.genre IN (?,?)', $capturedSql);
        // The "or has no genres at all" fallback — a SEPARATE join-table
        // reference (mig2), never re-using mig's row scope.
        $this->assertStringContainsString('OR NOT EXISTS (', $capturedSql);
        $this->assertStringContainsString('FROM media_item_genres mig2', $capturedSql);
        $this->assertStringContainsString('mig2.media_item_id = media_items.id', $capturedSql);
        $this->assertStringContainsString('ORDER BY sort_title ASC, name ASC', $capturedSql);
        $this->assertStringContainsString('LIMIT ? OFFSET ?', $capturedSql);

        // Exact binding order: libraryId, then each allowed genre (in the
        // caller-supplied order), then limit, then offset.
        $this->assertSame(['lib-1', 'Action', 'Drama', 50, 10], $capturedBindings);
    }

    public function testQueryWithActorsFilterAppliesCorrectly(): void
    {
        $db = $this->createMock(Connection::class);
        // Actor matching uses JSON_SEARCH scoped to each '$.actors[*]' element so a LIKE
        // can't span the serialized "," boundary between two names.
        $db->expects($this->exactly(2))
            ->method('query')
            ->with(
                $this->stringContains("JSON_SEARCH(metadata_json, 'one', ?, NULL, '\$.actors[*]') IS NOT NULL")
            )
            ->willReturnOnConsecutiveCalls([['count' => 0]], []);

        $repo = new ItemRepository($db);
        $repo->query(['actors' => ['Tom Hanks', 'Morgan Freeman']]);
    }

    public function testQueryNormalizesLimit(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([['count' => 0]]);

        $repo = new ItemRepository($db);
        $result = $repo->query(['limit' => 200]);

        $this->assertEquals(100, $result['limit']);
    }

    public function testQueryNormalizesOffset(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([['count' => 0]]);

        $repo = new ItemRepository($db);
        $result = $repo->query(['offset' => -5]);

        $this->assertEquals(0, $result['offset']);
    }

    public function testQueryHydratesMetadata(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnOnConsecutiveCalls(
            [['count' => 1]],
            [[
                'id' => 'movie-1',
                'name' => 'Test Movie',
                'type' => 'movie',
                'library_id' => 'lib-1',
                'path' => '/movies/test.mkv',
                'metadata_json' => '{"year": 2020, "poster_url": "http://example.com/poster.jpg", "genres": ["Action"], "rating": "PG-13"}',
            ]]
        );

        $repo = new ItemRepository($db);
        $result = $repo->query(['limit' => 50]);

        $this->assertEquals(['year' => 2020, 'poster_url' => 'http://example.com/poster.jpg', 'genres' => ['Action'], 'rating' => 'PG-13'], $result['items'][0]['metadata']);
    }

    public function testDistinctGenresJoinsMediaItemGenresTableAndShapesRows(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->callback(function (string $sql): bool {
                    // Set-based read of the media_item_genres join table
                    // (migration 051) — no unbounded SELECT * scan into PHP —
                    // DISTINCT + ORDER done server-side, same as the pre-051
                    // JSON_TABLE unnest it replaced. `COLLATE utf8mb4_unicode_ci`
                    // is re-asserted on the selected genre value so this
                    // case-insensitive facet DISTINCT stays independent of the
                    // column's storage collation (utf8mb4_bin, adopted for the
                    // exact-match filter predicates — see the method's docblock).
                    return str_contains($sql, 'FROM media_item_genres mig')
                        && str_contains($sql, 'JOIN media_items mi')
                        && str_contains($sql, 'SELECT DISTINCT mig.genre COLLATE utf8mb4_unicode_ci')
                        && str_contains($sql, 'ORDER BY genre ASC')
                        && !str_contains($sql, 'SELECT *');
                }),
                $this->callback(fn (array $bindings): bool => $bindings === []),
            )
            ->willReturn([
                ['genre' => 'Action'],
                ['genre' => 'Drama'],
            ]);

        $repo = new ItemRepository($db);
        $this->assertSame(['Action', 'Drama'], $repo->distinctGenres());
    }

    public function testDistinctGenresScopesToLibraryWhenProvided(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->callback(fn (string $sql): bool => str_contains($sql, 'mi.library_id = ?')),
                $this->callback(fn (array $bindings): bool => $bindings === ['lib-A']),
            )
            ->willReturn([['genre' => 'Horror']]);

        $repo = new ItemRepository($db);
        $this->assertSame(['Horror'], $repo->distinctGenres('lib-A'));
    }

    public function testDistinctGenresReturnsEmptyArrayWhenNoGenres(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);

        $repo = new ItemRepository($db);
        $this->assertSame([], $repo->distinctGenres('lib-empty'));
    }

    public function testDistinctGenresDropsNonStringAndBlankRows(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([
            ['genre' => 'Comedy'],
            ['genre' => ''],     // blank → dropped
            ['genre' => null],   // null → dropped
            ['other' => 'x'],    // missing key → dropped
            ['genre' => 'Sci-Fi'],
        ]);

        $repo = new ItemRepository($db);
        $this->assertSame(['Comedy', 'Sci-Fi'], $repo->distinctGenres());
    }

    public function testDistinctGenresToleratesNonArrayDbResult(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn(false);

        $repo = new ItemRepository($db);
        $this->assertSame([], $repo->distinctGenres());
    }

    // -------------------------------------------------------------------------
    // distinctGenres() in-worker TTL cache + invalidation (S5)
    // -------------------------------------------------------------------------

    /**
     * A repeat lookup for the same scope within the TTL is served from the
     * in-worker cache — the media_item_genres join-table read (migration 051) runs exactly once.
     */
    public function testDistinctGenresServesRepeatCallsFromCache(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->willReturn([['genre' => 'Action'], ['genre' => 'Drama']]);

        $repo = new ItemRepository($db);

        $first = $repo->distinctGenres('lib-A');
        $second = $repo->distinctGenres('lib-A');
        $third = $repo->distinctGenres('lib-A');

        $this->assertSame(['Action', 'Drama'], $first);
        $this->assertSame($first, $second);
        $this->assertSame($first, $third);
    }

    /**
     * Each scope (per-library and the unscoped/global set) is cached
     * independently, so distinct scopes each recompute once.
     */
    public function testDistinctGenresCachesEachScopeIndependently(): void
    {
        $distinctGenresQueryCalls = 0;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, array $bindings = []) use (&$distinctGenresQueryCalls): array {
                if (str_contains($sql, 'FROM media_item_genres mig')) {
                    $distinctGenresQueryCalls++;
                    return $bindings === ['lib-B'] ? [['genre' => 'Horror']] : [['genre' => 'Action']];
                }
                return [];
            }
        );

        $repo = new ItemRepository($db);

        $this->assertSame(['Action'], $repo->distinctGenres('lib-A'));
        $this->assertSame(['Horror'], $repo->distinctGenres('lib-B'));
        $this->assertSame(['Action'], $repo->distinctGenres()); // global scope
        // Repeats — all cache hits.
        $repo->distinctGenres('lib-A');
        $repo->distinctGenres('lib-B');
        $repo->distinctGenres();

        $this->assertSame(3, $distinctGenresQueryCalls, 'one media_item_genres read per distinct scope, no repeats');
    }

    /**
     * The public invalidate hook drops the scope so the next call recomputes.
     */
    public function testInvalidateGenreFacetsForcesRecompute(): void
    {
        $distinctGenresQueryCalls = 0;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql) use (&$distinctGenresQueryCalls): array {
                if (str_contains($sql, 'FROM media_item_genres mig')) {
                    $distinctGenresQueryCalls++;
                }
                return [['genre' => 'Action']];
            }
        );

        $repo = new ItemRepository($db);

        $repo->distinctGenres('lib-A');            // compute #1
        $repo->distinctGenres('lib-A');            // cached
        $repo->invalidateGenreFacets('lib-A');     // drop scope
        $repo->distinctGenres('lib-A');            // compute #2

        $this->assertSame(2, $distinctGenresQueryCalls);
    }

    /**
     * Invalidating a library scope also drops the all-libraries (global) scope,
     * since that set spans the library.
     */
    public function testInvalidateLibraryScopeAlsoDropsGlobalScope(): void
    {
        $distinctGenresQueryCalls = 0;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql) use (&$distinctGenresQueryCalls): array {
                if (str_contains($sql, 'FROM media_item_genres mig')) {
                    $distinctGenresQueryCalls++;
                }
                return [['genre' => 'Action']];
            }
        );

        $repo = new ItemRepository($db);

        $repo->distinctGenres();                   // global compute #1
        $repo->distinctGenres();                   // cached
        $repo->invalidateGenreFacets('lib-A');     // library write → also flush global
        $repo->distinctGenres();                   // global compute #2

        $this->assertSame(2, $distinctGenresQueryCalls);
    }

    /**
     * A flush with no library (null) clears every cached scope.
     */
    public function testInvalidateGenreFacetsNullFlushesAllScopes(): void
    {
        $distinctGenresQueryCalls = 0;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql) use (&$distinctGenresQueryCalls): array {
                if (str_contains($sql, 'FROM media_item_genres mig')) {
                    $distinctGenresQueryCalls++;
                }
                return [['genre' => 'Action']];
            }
        );

        $repo = new ItemRepository($db);

        $repo->distinctGenres('lib-A');            // compute
        $repo->distinctGenres('lib-B');            // compute
        $repo->invalidateGenreFacets(null);        // flush everything
        $repo->distinctGenres('lib-A');            // recompute
        $repo->distinctGenres('lib-B');            // recompute

        $this->assertSame(4, $distinctGenresQueryCalls);
    }

    /**
     * create() invalidates the affected library's facets (a new item can add a
     * genre), so the next lookup recomputes.
     */
    public function testCreateInvalidatesGenreFacetsForItsLibrary(): void
    {
        $distinctGenresQueryCalls = 0;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql) use (&$distinctGenresQueryCalls): array {
                if (str_contains($sql, 'FROM media_item_genres mig')) {
                    $distinctGenresQueryCalls++;
                    return [['genre' => 'Action']];
                }
                return [];
            }
        );

        $repo = new ItemRepository($db);

        $repo->distinctGenres('lib-A');            // compute #1
        $repo->distinctGenres('lib-A');            // cached
        $repo->create([
            'library_id' => 'lib-A',
            'type' => 'movie',
            'name' => 'New Movie',
            'path' => '/media/new.mkv',
            'metadata_json' => ['genres' => ['Comedy']],
        ]);
        $repo->distinctGenres('lib-A');            // compute #2

        $this->assertSame(2, $distinctGenresQueryCalls);
    }

    /**
     * update() invalidates facets only when metadata_json (where genres live) is
     * written; a non-metadata update leaves the cache warm.
     */
    public function testUpdateInvalidatesGenreFacetsOnlyWhenMetadataChanges(): void
    {
        $distinctGenresQueryCalls = 0;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql) use (&$distinctGenresQueryCalls): array {
                if (str_contains($sql, 'FROM media_item_genres mig')) {
                    $distinctGenresQueryCalls++;
                }
                return [['genre' => 'Action']];
            }
        );

        $repo = new ItemRepository($db);

        // Non-metadata update does NOT invalidate.
        $repo->distinctGenres('lib-A');            // compute #1
        $repo->update('item-1', ['name' => 'Renamed']);
        $repo->distinctGenres('lib-A');            // still cached → no recompute
        $this->assertSame(1, $distinctGenresQueryCalls);

        // A metadata_json rewrite flushes all scopes.
        $repo->update('item-1', ['metadata_json' => ['genres' => ['Sci-Fi']]]);
        $repo->distinctGenres('lib-A');            // compute #2
        $this->assertSame(2, $distinctGenresQueryCalls);
    }

    /**
     * delete() with no StatsCollector cannot resolve the owning library, so it
     * flushes all scopes to stay correct.
     */
    public function testDeleteInvalidatesGenreFacets(): void
    {
        $distinctGenresQueryCalls = 0;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql) use (&$distinctGenresQueryCalls): array {
                if (str_contains($sql, 'FROM media_item_genres mig')) {
                    $distinctGenresQueryCalls++;
                }
                return [['genre' => 'Action']];
            }
        );

        $repo = new ItemRepository($db); // no StatsCollector

        $repo->distinctGenres('lib-A');            // compute #1
        $repo->distinctGenres('lib-A');            // cached
        $repo->delete('item-1');
        $repo->distinctGenres('lib-A');            // compute #2

        $this->assertSame(2, $distinctGenresQueryCalls);
    }

    /**
     * deleteByLibrary() empties a library's genre set, so its scope (and the
     * global scope) recompute afterward.
     */
    public function testDeleteByLibraryInvalidatesGenreFacets(): void
    {
        $distinctGenresQueryCalls = 0;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql) use (&$distinctGenresQueryCalls): array {
                if (str_contains($sql, 'FROM media_item_genres mig')) {
                    $distinctGenresQueryCalls++;
                }
                return [['genre' => 'Action']];
            }
        );

        $repo = new ItemRepository($db);

        $repo->distinctGenres('lib-A');            // compute #1
        $repo->distinctGenres('lib-A');            // cached
        $repo->deleteByLibrary('lib-A');
        $repo->distinctGenres('lib-A');            // compute #2

        $this->assertSame(2, $distinctGenresQueryCalls);
    }

    /**
     * Regression: a Reviewer finding on the recompute path (cache miss due to
     * TTL expiry, key still physically present) — plain value reassignment of an
     * ALREADY-PRESENT array key does NOT move it to the end in PHP; it stays at
     * its original position. Without the fix (unset() before reassigning), the
     * "MRU position" claim was false, and oldest-first (`array_key_first`)
     * eviction could drop a just-recomputed (freshest) scope before a genuinely
     * untouched one. This forces a scope stale WITHOUT going through
     * invalidateGenreFacets() (which already unsets and would mask the bug) and
     * asserts the recomputed key is physically repositioned to the last slot.
     */
    public function testStaleEntryRecomputeRepositionsToMruSlot(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([['genre' => 'Action']]);

        $repo = new ItemRepository($db);

        $repo->distinctGenres('lib-A'); // populated first
        $repo->distinctGenres('lib-B'); // populated second

        // Directly expire 'lib-A' in place (key stays present) — the exact
        // "stale but not invalidated" state the recompute path must handle.
        $cacheProp = new \ReflectionProperty(ItemRepository::class, 'genreFacetCache');
        $cache = $cacheProp->getValue($repo);
        $cache = is_array($cache) ? $cache : [];
        $entry = is_array($cache['lib-A'] ?? null) ? $cache['lib-A'] : [];
        $entry['expires_at'] = 0;
        $cache['lib-A'] = $entry;
        $cacheProp->setValue($repo, $cache);

        $repo->distinctGenres('lib-A'); // stale → recompute

        $after = $cacheProp->getValue($repo);
        $keysAfter = array_keys(is_array($after) ? $after : []);
        $this->assertSame(
            ['lib-B', 'lib-A'],
            $keysAfter,
            'a recomputed stale entry must move to the MRU (last) slot'
        );
    }

    /**
     * Security-critical bound (the CARDINAL rule this step exists for):
     * WebPortalRouter::getMediaFacets passes the raw, unvalidated caller-supplied
     * ?libraryId= straight into the cache scope key, and ItemRepository is a
     * resident per-worker singleton — so an authenticated attacker can churn
     * unbounded fake scopes. distinctGenres() must cap the map at
     * GENRE_FACET_CACHE_MAX with oldest-first (LRU) eviction. This drives the
     * cache PAST the bound to exercise the eviction branch (array_key_first() +
     * unset(), otherwise uncovered) and proves both the hard cap and that a
     * recently-touched (hot) scope survives while a genuinely-cold one is dropped.
     */
    public function testGenreFacetCacheEvictsOldestScopeBeyondBound(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([['genre' => 'Action']]);

        $repo = new ItemRepository($db);

        $maxConst = (new \ReflectionClassConstant(
            ItemRepository::class,
            'GENRE_FACET_CACHE_MAX'
        ))->getValue();
        $max = is_int($maxConst) ? $maxConst : 0;

        // Fill exactly to the bound (scopes lib-0 .. lib-(max-1)) — no eviction yet.
        for ($i = 0; $i < $max; $i++) {
            $repo->distinctGenres('lib-' . $i);
        }
        $cacheProp = new \ReflectionProperty(ItemRepository::class, 'genreFacetCache');
        $cacheNow = $cacheProp->getValue($repo);
        $this->assertCount($max, is_array($cacheNow) ? $cacheNow : [], 'at the bound, nothing evicted yet');

        // Touch the oldest scope so it becomes MRU (LRU-hot), making lib-1 the
        // new oldest.
        $repo->distinctGenres('lib-0');

        // One more distinct scope overflows the bound → the coldest scope (lib-1)
        // is evicted, not the just-touched lib-0.
        $repo->distinctGenres('lib-' . $max);

        $cacheKeys = $cacheProp->getValue($repo);
        $keys = array_keys(is_array($cacheKeys) ? $cacheKeys : []);
        $this->assertCount($max, $keys, 'the map stays hard-capped at the bound');
        $this->assertNotContains('lib-1', $keys, 'the coldest (untouched) scope was evicted first (LRU)');
        $this->assertContains('lib-0', $keys, 'a recently-touched hot scope survives eviction');
        $this->assertContains('lib-' . $max, $keys, 'the newest scope is retained');
    }

    // -------------------------------------------------------------------------
    // valueBuckets() tests
    // -------------------------------------------------------------------------

    public function testValueBucketsYearFieldParameterized(): void
    {
        $capturedSql = null;
        $capturedParams = null;
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->callback(function (string $sql) use (&$capturedSql): bool {
                    $capturedSql = $sql;
                    // M-SERVER-18 (W-min100): the RELEASE-year bucket rides the
                    // materialized, indexed column (migration 121) — the same
                    // value the old per-row CAST(JSON…) computed.
                    $e = 'year_sort';
                    return str_contains($sql, "{$e} AS bucket_value")
                        && str_contains($sql, "GROUP BY {$e}")
                        && str_contains($sql, "ORDER BY {$e} ASC");
                }),
                $this->callback(function (array $params) use (&$capturedParams): bool {
                    $capturedParams = $params;
                    // libraryId bound as positional placeholder (colon-free)
                    return in_array('lib-year-test', $params, true)
                        && !str_contains(print_r($params, true), ':');
                })
            )
            ->willReturn([
                ['bucket_value' => '2020', 'item_count' => 5],
                ['bucket_value' => '2021', 'item_count' => 3],
            ]);

        $repo = new ItemRepository($db);
        $result = $repo->valueBuckets('year', [], 'lib-year-test');

        $this->assertCount(2, $result);
        $this->assertSame(['value' => '2020', 'count' => 5], $result[0]);
        $this->assertSame(['value' => '2021', 'count' => 3], $result[1]);
    }

    public function testValueBucketsRatingFieldCanonicalExpression(): void
    {
        $capturedSql = null;
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->callback(function (string $sql) use (&$capturedSql): bool {
                    $capturedSql = $sql;
                    // Rating groups/orders by the materialized content_rating
                    // column (migration 050), not a per-row JSON extraction.
                    $e = 'content_rating';
                    return str_contains($sql, "{$e} AS bucket_value")
                        && str_contains($sql, "GROUP BY {$e}")
                        && str_contains($sql, "ORDER BY {$e} ASC");
                }),
                $this->anything()
            )
            ->willReturn([
                ['bucket_value' => 'PG', 'item_count' => 10],
                ['bucket_value' => 'R', 'item_count' => 7],
            ]);

        $repo = new ItemRepository($db);
        $result = $repo->valueBuckets('rating', []);

        $this->assertCount(2, $result);
        $this->assertSame(['value' => 'PG', 'count' => 10], $result[0]);
    }

    public function testValueBucketsNoSelectStar(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->callback(function (string $sql): bool {
                    return !str_contains($sql, 'SELECT *')
                        && str_contains($sql, 'AS bucket_value')
                        && str_contains($sql, 'COUNT(*) AS item_count');
                }),
                $this->anything()
            )
            ->willReturn([]);

        $repo = new ItemRepository($db);
        $repo->valueBuckets('year', []);
    }

    public function testValueBucketsOrderHonored(): void
    {
        $capturedSql = null;
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->callback(function (string $sql) use (&$capturedSql): bool {
                    $capturedSql = $sql;
                    // M-SERVER-18 (W-min100): desc order reflected on the
                    // materialized year column (migration 121); GROUP BY stays
                    // direction-free (MySQL allows expr DESC but the bare
                    // column is what the ORDER BY shares — no drift).
                    $e = 'year_sort';
                    return str_contains($sql, "ORDER BY {$e} DESC")
                        && str_contains($sql, "GROUP BY {$e}");
                }),
                $this->anything()
            )
            ->willReturn([
                ['bucket_value' => '2023', 'item_count' => 20],
                ['bucket_value' => '2020', 'item_count' => 8],
            ]);

        $repo = new ItemRepository($db);
        $result = $repo->valueBuckets('year', ['order' => 'desc'], 'lib-desc');

        $this->assertCount(2, $result);
        // Descending: 2023 first
        $this->assertSame(['value' => '2023', 'count' => 20], $result[0]);
    }

    public function testValueBucketsCountSum(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([
            ['bucket_value' => 'G',      'item_count' => 3],
            ['bucket_value' => 'PG',    'item_count' => 5],
            ['bucket_value' => 'PG-13', 'item_count' => 2],
            ['bucket_value' => 'R',     'item_count' => 10],
        ]);

        $repo = new ItemRepository($db);
        $result = $repo->valueBuckets('rating', []);

        $totalFromBuckets = array_sum(array_column($result, 'count'));
        $this->assertSame(20, $totalFromBuckets);
        $this->assertCount(4, $result);
    }

    public function testValueBucketsUnknownFieldDefaultsToName(): void
    {
        $capturedSql = null;
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->callback(function (string $sql) use (&$capturedSql): bool {
                    $capturedSql = $sql;
                    // Unknown field 'foobar' falls back to name bucketing (letter expression)
                    return str_contains($sql, 'UPPER(LEFT(')
                        && str_contains($sql, 'AS bucket_value')
                        && str_contains($sql, 'GROUP BY');
                }),
                $this->anything()
            )
            ->willReturn([]);

        $repo = new ItemRepository($db);
        $result = $repo->valueBuckets('foobar', []);

        $this->assertSame([], $result);
    }

    public function testValueBucketsRuntimeFieldUsesRuntimeSort(): void
    {
        $capturedSql = null;
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->callback(function (string $sql) use (&$capturedSql): bool {
                    $capturedSql = $sql;
                    $e = "CAST(JSON_UNQUOTE(JSON_EXTRACT(metadata_json, '\$.runtime')) AS SIGNED)";
                    return str_contains($sql, "{$e} AS bucket_value")
                        && str_contains($sql, "GROUP BY {$e}")
                        && str_contains($sql, "ORDER BY {$e} ASC");
                }),
                $this->anything()
            )
            ->willReturn([
                ['bucket_value' => '90', 'item_count' => 4],
            ]);

        $repo = new ItemRepository($db);
        $repo->valueBuckets('runtime', []);
    }

    public function testValueBucketsDateAddedFieldUsesDateCreatedAt(): void
    {
        $capturedSql = null;
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->callback(function (string $sql) use (&$capturedSql): bool {
                    $capturedSql = $sql;
                    // GROUP BY uses DATE(created_at) for bucketing; ORDER BY uses
                    // created_at (mirrors buildOrderClause's date_added → created_at mapping).
                    return str_contains($sql, 'DATE(created_at) AS bucket_value')
                        && str_contains($sql, 'GROUP BY DATE(created_at)')
                        && str_contains($sql, 'ORDER BY created_at ASC');
                }),
                $this->anything()
            )
            ->willReturn([
                ['bucket_value' => '2024-01-15', 'item_count' => 2],
            ]);

        $repo = new ItemRepository($db);
        $repo->valueBuckets('date_added', []);
    }

    public function testValueBucketsBoundedAt200Rows(): void
    {
        $capturedSql = null;
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->callback(function (string $sql) use (&$capturedSql): bool {
                    $capturedSql = $sql;
                    return str_contains($sql, 'LIMIT 200');
                }),
                $this->anything()
            )
            ->willReturn([]);

        $repo = new ItemRepository($db);
        $repo->valueBuckets('year', []);
    }

    public function testValueBucketsReusesBuildFiltersWithAllParams(): void
    {
        $capturedSql = null;
        $capturedParams = null;
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->callback(function (string $sql) use (&$capturedSql): bool {
                    $capturedSql = $sql;
                    // buildFilters(): libraryId → library_id = ?; search → MATCH/FULLTEXT.
                    // topLevel is dropped when search is non-empty (matches query() behaviour).
                    return str_contains($sql, 'library_id = ?')
                        && str_contains($sql, 'MATCH(name) AGAINST');
                }),
                $this->callback(function (array $params) use (&$capturedParams): bool {
                    $capturedParams = $params;
                    // libraryId + search term bound as positional placeholders
                    return in_array('lib-multi', $params, true)
                        && in_array('batman', $params, true);
                })
            )
            ->willReturn([]);

        $repo = new ItemRepository($db);
        $repo->valueBuckets('year', [
            'topLevel' => true,
            'search' => 'batman',
        ], 'lib-multi');
    }

    public function testUpsertByPathReturnsExistingIdWithoutInserting(): void
    {
        // When the path is already indexed, upsertByPath must return that row's
        // id and issue NO INSERT (no duplicate, no side effects).
        $insertSeen = false;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql) use (&$insertSeen) {
            if (str_starts_with(trim($sql), 'INSERT INTO media_items')) {
                $insertSeen = true;
            }
            // The query now uses path_hash = SHA1(?) AND path = ? for index optimization
            if (str_contains($sql, 'path_hash') && str_contains($sql, 'FROM media_items')) {
                return [['id' => 'existing-1', 'metadata_json' => '{}']];
            }
            return [];
        });

        $repo = new ItemRepository($db);
        $id = $repo->upsertByPath([
            'library_id' => 'lib-1',
            'name'       => 'Ep',
            'type'       => 'episode',
            'path'       => '/m/ep.mkv',
        ]);

        $this->assertSame('existing-1', $id);
        $this->assertFalse($insertSeen, 'no INSERT should be issued when the path already exists');
    }

    public function testUpsertByPathCreatesWhenAbsentAndReturnsNewId(): void
    {
        // Path not found → delegate to create(), which performs the INSERT and
        // returns the id. We supply an explicit id so the return is deterministic.
        $insertSeen = false;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql) use (&$insertSeen) {
            if (str_starts_with(trim($sql), 'INSERT INTO media_items')) {
                $insertSeen = true;
            }
            // Every SELECT (including the path pre-check) finds nothing.
            return [];
        });

        $repo = new ItemRepository($db);
        $id = $repo->upsertByPath([
            'id'         => 'new-1',
            'library_id' => 'lib-1',
            'name'       => 'Ep',
            'type'       => 'episode',
            'path'       => '/m/new.mkv',
        ]);

        $this->assertSame('new-1', $id);
        $this->assertTrue($insertSeen, 'a new path must be inserted via create()');
    }

    public function testUpsertByPathReusesRacedRowWhenInsertViolatesUnique(): void
    {
        // Pre-check finds nothing; a concurrent worker inserts the same path, so
        // create()'s INSERT raises a duplicate-key violation in the shape the
        // vendor ACTUALLY throws (re-wrapped PDOException: SQLSTATE code,
        // driver text in the message); the re-fetch then finds the winner's row
        // and upsertByPath returns its id (no exception).
        //
        // Note: with the path_hash optimization, the findByPath query now uses
        // "WHERE path_hash = ? AND path = ?" which the mock matches via path_hash.
        $pathSelects = 0;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql) use (&$pathSelects) {
            // The new query uses path_hash in the WHERE clause
            if (str_contains($sql, 'path_hash')) {
                $pathSelects++;
                // First call (pre-check) misses; second call (post-race) hits.
                return $pathSelects === 1 ? [] : [['id' => 'winner-1', 'metadata_json' => '{}']];
            }
            if (str_starts_with(trim($sql), 'INSERT INTO media_items')) {
                throw new \PDOException(
                    "SQL:INSERT INTO media_items ... Duplicate entry '/m/race.mkv' "
                    . "for key 'media_items.idx_media_items_library_path_hash'",
                    23000
                );
            }
            return [];
        });

        $repo = new ItemRepository($db);
        $id = $repo->upsertByPath([
            'library_id' => 'lib-1',
            'name'       => 'Ep',
            'type'       => 'episode',
            'path'       => '/m/race.mkv',
        ]);

        $this->assertSame('winner-1', $id);
        $this->assertSame(2, $pathSelects, 'pre-check + one post-race re-fetch');
    }

    public function testUpsertByPathReusesRacedRowOnRawDriverErrorInfoShape(): void
    {
        // The vendor's retry-after-disconnect path re-throws the raw
        // PDOException: errorInfo carries [SQLSTATE, 1062, message] and the
        // driver message may be anything. The detector must accept that shape
        // by DRIVER CODE, not only by message text.
        $db = $this->createMock(Connection::class);
        $selects = 0;
        $db->method('query')->willReturnCallback(function (string $sql) use (&$selects) {
            if (str_contains($sql, 'path_hash')) {
                $selects++;
                return $selects === 1 ? [] : [['id' => 'winner-2', 'metadata_json' => '{}']];
            }
            if (str_starts_with(trim($sql), 'INSERT INTO media_items')) {
                $e = new \PDOException('SQL:INSERT INTO media_items ... dup (driver-localised)', 23000);
                $e->errorInfo = ['23000', 1062, 'dup (driver-localised)'];
                throw $e;
            }
            return [];
        });

        $repo = new ItemRepository($db);
        $id = $repo->upsertByPath([
            'library_id' => 'lib-1',
            'name'       => 'Ep',
            'type'       => 'episode',
            'path'       => '/m/race2.mkv',
        ]);

        $this->assertSame('winner-2', $id);
    }

    public function testUpsertByPathRethrowsForeignKeyViolationEvenWhenRowExists(): void
    {
        // The W-min102 law: a NON-duplicate failure must surface even when a
        // row for the path exists. An FK rejection shares SQLSTATE 23000 with
        // 1062 — if the catch still swallowed anything, the existing row would
        // be returned and the half-failed create would read as success.
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql) {
            if (str_contains($sql, 'path_hash')) {
                // A row for this path exists (e.g. an earlier partial era).
                return [['id' => 'existing-1', 'metadata_json' => '{}']];
            }
            if (str_starts_with(trim($sql), 'INSERT INTO media_items')) {
                $e = new \PDOException(
                    "SQL:INSERT INTO media_items ... Cannot add or update a child row: "
                    . "a foreign key constraint fails",
                    23000
                );
                $e->errorInfo = ['23000', 1452, 'Cannot add or update a child row: a foreign key constraint fails'];
                throw $e;
            }
            return [];
        });

        $repo = new ItemRepository($db);

        $this->expectException(\PDOException::class);
        $this->expectExceptionMessage('foreign key constraint fails');
        $repo->upsertByPath([
            'library_id' => 'lib-ghost',
            'name'       => 'Ep',
            'type'       => 'episode',
            'path'       => '/m/partial.mkv',
        ], true);
    }

    public function testUpsertByPathRethrowsDuplicateOnOtherKeyWhenPathMissing(): void
    {
        // A genuine 1062 but NOT on this path's unique index (e.g. the
        // generated id colliding with PRIMARY): the post-race re-fetch finds
        // nothing, and the error must surface instead of being laundered.
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql) {
            if (str_contains($sql, 'path_hash')) {
                return [];
            }
            if (str_starts_with(trim($sql), 'INSERT INTO media_items')) {
                throw new \PDOException(
                    "SQL:INSERT INTO media_items ... Duplicate entry 'fixed-id' for key 'media_items.PRIMARY'",
                    23000
                );
            }
            return [];
        });

        $repo = new ItemRepository($db);

        $this->expectException(\PDOException::class);
        $this->expectExceptionMessage("for key 'media_items.PRIMARY'");
        $repo->upsertByPath([
            'id'         => 'fixed-id',
            'library_id' => 'lib-1',
            'name'       => 'Ep',
            'type'       => 'episode',
            'path'       => '/m/ghost.mkv',
        ], true);
    }

    public function testUpsertByPathRethrowsWhenInsertFailsAndRowStillMissing(): void
    {
        // INSERT fails for a non-race reason and no row appears on re-fetch, so
        // the original error must surface rather than be swallowed.
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql) {
            if (str_starts_with(trim($sql), 'INSERT INTO media_items')) {
                throw new \RuntimeException('Incorrect string value');
            }
            return [];
        });

        $repo = new ItemRepository($db);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Incorrect string value');
        $repo->upsertByPath([
            'library_id' => 'lib-1',
            'name'       => 'Ep',
            'type'       => 'episode',
            'path'       => '/m/broken.mkv',
        ]);
    }

    // ------------------------------------------------------------------
    // findByMetadataField() — Wave 2 host hook for plugin reverse-lookups
    // (anilist maps a MyAnimeList id in metadata_json back to a local row).
    // ------------------------------------------------------------------

    public function testFindByMetadataFieldMatchesTopLevelKeyAndHydrates(): void
    {
        // The anilist plugin stores `mal_id` at the TOP LEVEL of metadata_json,
        // so a bare-key lookup must resolve `$.mal_id` and return the hydrated
        // row (metadata_json decoded into the `metadata` key, like findById).
        $captured = null;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql, $params = []) use (&$captured) {
            if (str_contains($sql, 'JSON_EXTRACT(metadata_json')) {
                $captured = ['sql' => $sql, 'params' => $params];
                return [[
                    'id' => 'item-mal',
                    'name' => 'Cowboy Bebop',
                    'metadata_json' => json_encode(['mal_id' => 205, 'title_english' => 'Cowboy Bebop']),
                ]];
            }
            return [];
        });

        $repo = new ItemRepository($db);
        $item = $repo->findByMetadataField('mal_id', 205);

        $this->assertIsArray($item);
        $this->assertSame('item-mal', $item['id']);
        $this->assertSame(205, $item['metadata']['mal_id'], 'blob hydrated into metadata key');

        // The searched value is a bound parameter — never interpolated into SQL.
        $this->assertIsArray($captured);
        $this->assertStringContainsString('LIMIT 1', $captured['sql'], 'read is bounded to one row');
        $this->assertStringNotContainsString('205', $captured['sql'], 'value must not appear in the SQL text');
        $this->assertSame('$.mal_id', $captured['params'][0], 'bare key -> top-level JSON path');
        $this->assertSame('205', $captured['params'][1], 'value bound as a string parameter');
    }

    public function testFindByMetadataFieldMatchesNestedExternalIdsKey(): void
    {
        // A dotted key resolves a nested path — where the host resolver stamps
        // canonical ids (external_ids.<source>).
        /** @var ?array{params: array<int, mixed>} $captured */
        $captured = null;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql, $params = []) use (&$captured) {
            if (str_contains($sql, 'JSON_EXTRACT(metadata_json')) {
                $captured = ['params' => $params];
                return [[
                    'id' => 'item-imdb',
                    'metadata_json' => json_encode(['external_ids' => ['imdb' => 'tt0213338']]),
                ]];
            }
            return [];
        });

        $repo = new ItemRepository($db);
        $item = $repo->findByMetadataField('external_ids.imdb', 'tt0213338');

        $this->assertIsArray($item);
        $this->assertSame('item-imdb', $item['id']);
        $this->assertIsArray($captured);
        $this->assertSame('$.external_ids.imdb', $captured['params'][0], 'dotted key -> nested JSON path');
        $this->assertSame('tt0213338', $captured['params'][1]);
    }

    public function testFindByMetadataFieldReturnsNullWhenNoRowMatches(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]); // no matching row

        $repo = new ItemRepository($db);
        $this->assertNull($repo->findByMetadataField('mal_id', 999999));
    }

    public function testFindByMetadataFieldRejectsInvalidFieldWithoutQuerying(): void
    {
        // A malformed key (path wildcards, quotes, brackets, dots at the edges)
        // must be rejected up front — the DB is never touched.
        $db = $this->createMock(Connection::class);
        $db->expects($this->never())->method('query');

        $repo = new ItemRepository($db);
        foreach (["ids[*]", "mal_id'", '$.mal_id', 'external_ids.', '.mal', 'a..b', ''] as $bad) {
            $this->assertNull($repo->findByMetadataField($bad, 1), "must reject: {$bad}");
        }
    }

    public function testFindByMetadataFieldRejectsNonScalarValueWithoutQuerying(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->never())->method('query');

        $repo = new ItemRepository($db);
        $this->assertNull($repo->findByMetadataField('mal_id', null));
        $this->assertNull($repo->findByMetadataField('mal_id', ['array']));
    }

    // ------------------------------------------------------------------
    // findManyByMetadataField() — the set form of the host reverse-lookup
    // seam (S-anilist-036 / finding anilist-006). The anilist walk page asks
    // for up to 50 distinct mal_ids at once; before this method each one was
    // its own unindexed JSON_EXTRACT full-table scan.
    // ------------------------------------------------------------------

    public function testFindManyByMetadataFieldAnswersTheWholeSetInOneQuery(): void
    {
        /** @var list<array{sql: string, params: list<mixed>}> $queries */
        $queries = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql, $params = []) use (&$queries): array {
            if (str_contains($sql, 'JSON_EXTRACT(metadata_json')) {
                $queries[] = ['sql' => $sql, 'params' => $params];

                return [
                    ['id' => 'item-a', 'metadata_json' => json_encode(['mal_id' => 205])],
                    ['id' => 'item-b', 'metadata_json' => json_encode(['mal_id' => 47])],
                ];
            }

            return [];
        });

        $repo = new ItemRepository($db);
        $rows = $repo->findManyByMetadataField('mal_id', [205, 47, 999999]);

        // One walk page is ONE statement, not one per id.
        $this->assertCount(1, $queries, 'the whole set rides a single query');
        $this->assertStringContainsString('IN (?,?,?)', $queries[0]['sql']);
        // No LIMIT: the removal-convergence sweep's contract is the complete
        // stamped-row set, so a page cannot be truncated.
        $this->assertStringNotContainsString('LIMIT', $queries[0]['sql']);

        // Path and every value are bound — nothing is interpolated.
        $this->assertSame('$.mal_id', $queries[0]['params'][0]);
        $this->assertSame(['205', '47', '999999'], array_slice($queries[0]['params'], 1));
        $this->assertStringNotContainsString('205', $queries[0]['sql'], 'values never reach the SQL text');

        // Hydrated rows, same shape as the single-value form.
        $this->assertCount(2, $rows);
        $this->assertSame('item-a', $rows[0]['id']);
        $this->assertSame(205, $rows[0]['metadata']['mal_id'], 'blob decoded into the metadata key');
    }

    public function testFindManyByMetadataFieldMatchesANestedKeyAcrossTheSet(): void
    {
        /** @var ?list<mixed> $params */
        $params = null;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql, $bound = []) use (&$params): array {
            if (str_contains($sql, 'JSON_EXTRACT(metadata_json')) {
                $params = is_array($bound) ? $bound : [];

                return [['id' => 'item-imdb', 'metadata_json' => json_encode(['external_ids' => ['imdb' => 'tt0213338']])]];
            }

            return [];
        });

        $repo = new ItemRepository($db);
        $rows = $repo->findManyByMetadataField('external_ids.imdb', ['tt0084787', 'tt0213338']);

        $this->assertIsArray($params);
        $this->assertSame('$.external_ids.imdb', $params[0], 'dotted key -> nested JSON path');
        $this->assertCount(1, $rows);
        $this->assertSame('item-imdb', $rows[0]['id']);
    }

    public function testFindManyByMetadataFieldWithEmptyInputNeverQueries(): void
    {
        // A malformed `IN ()` would otherwise be sent to MySQL.
        $db = $this->createMock(Connection::class);
        $db->expects($this->never())->method('query');

        $repo = new ItemRepository($db);
        $this->assertSame([], $repo->findManyByMetadataField('mal_id', []));
    }

    public function testFindManyByMetadataFieldRejectsInvalidFieldWithoutQuerying(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->never())->method('query');

        $repo = new ItemRepository($db);
        foreach (["ids[*]", "mal_id'", '$.mal_id', 'external_ids.', '.mal', 'a..b', ''] as $bad) {
            $this->assertSame([], $repo->findManyByMetadataField($bad, [1]), "must reject: {$bad}");
        }
    }

    public function testFindManyByMetadataFieldDropsNonScalarsAndCollapsesDuplicates(): void
    {
        /** @var ?string $sql */
        $sql = null;
        /** @var ?list<mixed> $params */
        $params = null;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $statement, $bound = []) use (&$sql, &$params): array {
            if (str_contains($statement, 'JSON_EXTRACT(metadata_json')) {
                $sql = $statement;
                $params = is_array($bound) ? $bound : [];
            }

            return [];
        });

        $repo = new ItemRepository($db);
        $this->assertSame([], $repo->findManyByMetadataField('mal_id', [null, ['a'], 205, '205', 205]));

        // Only the scalar survives, and 205 / '205' collapse to one bind slot
        // (the same string comparison domain as the single-value form).
        $this->assertIsArray($params);
        $this->assertSame('$.mal_id', $params[0]);
        $this->assertSame(['205'], array_slice($params, 1));
        $this->assertIsString($sql);
        $this->assertStringContainsString('IN (?)', $sql, 'one collapsed value -> one placeholder');
    }

    public function testFindManyByMetadataFieldBoundsItsStatementByChunkingASet(): void
    {
        // 501 distinct ids must not mint one 501-placeholder statement: the
        // set is chunked at METADATA_SET_BATCH_SIZE (500).
        /** @var list<int> $counts */
        $counts = [];
        $values = range(1, 501);
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $sql, $params = []) use (&$counts): array {
            if (str_contains($sql, 'JSON_EXTRACT(metadata_json')) {
                $counts[] = substr_count($sql, '?');
            }

            return [];
        });

        $repo = new ItemRepository($db);
        $this->assertSame([], $repo->findManyByMetadataField('mal_id', $values));

        // Each statement also binds the JSON path, so the placeholder counts
        // are 1+500 and 1+1 — never one 502-placeholder statement.
        $this->assertSame([501, 2], $counts, '500 values in the first statement, 1 in the second');
    }

    public function testFindManyByMetadataFieldTreatsInjectionMetacharactersAsBoundValues(): void
    {
        /** @var ?string $sql */
        $sql = null;
        /** @var ?list<mixed> $params */
        $params = null;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(function (string $statement, $bound = []) use (&$sql, &$params): array {
            if (str_contains($statement, 'JSON_EXTRACT(metadata_json')) {
                $sql = $statement;
                $params = is_array($bound) ? $bound : [];
            }

            return [];
        });

        $payload = "205' OR '1'='1";
        $repo = new ItemRepository($db);
        $repo->findManyByMetadataField('mal_id', [$payload]);

        $this->assertIsString($sql);
        $this->assertStringNotContainsString("OR '1", $sql, 'a value is a parameter, never code');
        $this->assertIsArray($params);
        $this->assertSame([$payload], array_slice($params, 1));
    }

    /**
     * `findByIds()` runs the P5-S2 profile tag filter by default, and that
     * filter costs TWO `profile_tags` queries per call (blocked + allowed).
     * A caller that resolves one logical page in several batched calls — the
     * DLNA audio root does, 500 ids at a time — would pay those two queries per
     * batch for no change in the rows, so it can defer the filter and apply it
     * once itself via `filterItemsByTags()`.
     *
     * Pins both halves: the default STILL filters (a blocked row is dropped),
     * and the opt-out really skips the queries as well as the filtering.
     */
    public function testFindByIdsCanDeferTheProfileTagFilterForABatchedCaller(): void
    {
        $tagQueries = 0;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = []) use (&$tagQueries): array {
                if (str_contains($sql, 'FROM profile_tags')) {
                    $tagQueries++;
                    return ($params[1] ?? '') === 'blocked' ? [['tag' => 'adult']] : [];
                }

                return [[
                    'id'            => 'item-1',
                    'library_id'    => 'lib-1',
                    'name'          => 'Blocked Movie',
                    'type'          => 'movie',
                    'path'          => '/m/x.mkv',
                    'metadata_json' => '{"tags":["adult"]}',
                ]];
            }
        );

        RequestContext::setProfileId('profile-1');
        try {
            $repo = new ItemRepository($db);

            $deferred = $repo->findByIds(['item-1'], false);
            $deferredTagQueries = $tagQueries;
            $filtered = $repo->findByIds(['item-1']);
        } finally {
            RequestContext::setProfileId(null);
        }

        $this->assertSame(
            ['item-1'],
            array_column($deferred, 'id'),
            'the deferred call returns the row unfiltered — its caller filters the combined list'
        );
        $this->assertSame(0, $deferredTagQueries, 'deferring must skip the two profile_tags queries');
        $this->assertSame([], $filtered, 'the default must still drop a row carrying a blocked tag');
        $this->assertSame(2, $tagQueries, 'the default call pays exactly the two profile_tags queries');
    }

    /**
     * M-SERVER-18 (W-min100): the hot `sort=year` browse path must ORDER BY the
     * materialized, indexed `year_sort` column (migration 121) — never the
     * per-row CAST(JSON_EXTRACT(metadata_json,'$.year')) the old arm emitted.
     */
    public function testQueryYearSortRidesMaterializedColumnNotJsonExtraction(): void
    {
        $capturedSql = '';
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = []) use (&$capturedSql): array {
                if (str_contains($sql, 'SELECT * FROM media_items')) {
                    $capturedSql = $sql;
                }
                return str_starts_with(trim($sql), 'SELECT COUNT') ? [['total' => 0]] : [];
            }
        );

        $repo = new ItemRepository($db);
        $repo->query(['sort' => 'year', 'order' => 'desc']);

        $this->assertStringContainsString('ORDER BY year_sort DESC', $capturedSql);
        $this->assertStringNotContainsString(
            "JSON_EXTRACT(metadata_json, '$.year')",
            $capturedSql,
            'release-year sort must ride the materialized indexed column (migration 121), never the per-row JSON CAST'
        );
    }

    /**
     * M-SERVER-18 sibling law: the year index-bucket facets group AND order on
     * the same materialized column, so bucket values can never drift from the
     * browse ordering.
     */
    public function testValueBucketsYearGroupsByMaterializedColumn(): void
    {
        $capturedSql = '';
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = []) use (&$capturedSql): array {
                if (str_contains($sql, 'AS bucket_value')) {
                    $capturedSql = $sql;
                }
                return [];
            }
        );

        $repo = new ItemRepository($db);
        $repo->valueBuckets('year', []);

        $this->assertStringContainsString('SELECT year_sort AS bucket_value', $capturedSql);
        $this->assertStringContainsString('GROUP BY year_sort', $capturedSql);
        $this->assertStringContainsString('ORDER BY year_sort ASC', $capturedSql);
    }

    // -----------------------------------------------------------------
    // S-server-http-09 (http-012) — valueBuckets() short-TTL memo
    // -----------------------------------------------------------------

    /** Fake connection counting every query, always returning the given rows. */
    private function bucketCountingConnection(
        int &$queryCount,
        array $rows = [['bucket_value' => '2024', 'item_count' => 3]]
    ): Connection {
        $db = $this->createMock(Connection::class);
        $queryCount = 0;
        $db->method('query')->willReturnCallback(
            /** @param list<mixed> $params */
            function (string $sql, $params = []) use (&$queryCount, $rows): array {
                $queryCount++;
                return $rows;
            }
        );
        return $db;
    }

    /**
     * The memo conviction (http-012): the letter/year rails call valueBuckets()
     * on every page render; a second identical call within the TTL window must
     * issue ZERO additional GROUP BY queries and return the same buckets.
     */
    public function testValueBucketsIdenticalCallWithinTtlIssuesNoQuery(): void
    {
        $rows = [
            ['bucket_value' => '2023', 'item_count' => 5],
            ['bucket_value' => '2024', 'item_count' => 2],
        ];
        $queries = 0;
        $repo = new ItemRepository($this->bucketCountingConnection($queries, $rows));

        $first = $repo->valueBuckets('year', [], 'lib-memo');
        $second = $repo->valueBuckets('year', [], 'lib-memo');

        $this->assertSame(1, $queries, 'second identical call must be served from the memo');
        $this->assertSame($first, $second, 'memoized buckets must be identical to the computed ones');
    }

    /**
     * The memo key carries the bindings, not just the SQL shape: a different
     * library (or filter) must NOT be served another scope's buckets.
     */
    public function testValueBucketsDistinctScopeRequeries(): void
    {
        $queries = 0;
        $repo = new ItemRepository($this->bucketCountingConnection($queries));

        $repo->valueBuckets('year', [], 'lib-A');
        $repo->valueBuckets('year', [], 'lib-B');
        $repo->valueBuckets('year', [], 'lib-A');
        $repo->valueBuckets('year', ['order' => 'desc'], 'lib-A');

        $this->assertSame(3, $queries, 'per-scope/order SQL+binding pairs get their own memo entry');
    }

    /**
     * Expired entry: recomputed, re-queried, and repositioned to the MRU (last)
     * slot — the unset-before-assign genre-facet convention, mirrored here so
     * array_key_first() eviction can never drop the freshest scope. Memo keys
     * are content hashes, so the tests read them straight out of the cache in
     * insertion order instead of re-deriving them from internals.
     */
    public function testValueBucketsStaleEntryRecomputeRepositionsToMruSlot(): void
    {
        $queries = 0;
        $repo = new ItemRepository($this->bucketCountingConnection($queries));

        $repo->valueBuckets('year', [], 'lib-A'); // first-stored key
        $repo->valueBuckets('year', [], 'lib-B'); // second-stored key

        $cacheProp = new \ReflectionProperty(ItemRepository::class, 'valueBucketsCache');
        $cache = $cacheProp->getValue($repo);
        $keys = array_keys(is_array($cache) ? $cache : []);
        $this->assertCount(2, $keys, 'both scopes memoized');
        [$keyA, $keyB] = $keys;

        // Directly expire lib-A in place (key stays present) — the exact
        // "stale but not invalidated" state the recompute path must handle.
        $cache[$keyA]['expires_at'] = 0;
        $cacheProp->setValue($repo, $cache);

        $repo->valueBuckets('year', [], 'lib-A'); // stale → recompute

        $this->assertSame(3, $queries, 'a stale entry must be recomputed, not served');
        $after = $cacheProp->getValue($repo);
        $this->assertSame([$keyB, $keyA], array_keys(is_array($after) ? $after : []));
    }

    /**
     * In-worker memory bound: the cache must stay hard-capped at
     * VALUE_BUCKETS_CACHE_MAX with oldest-first eviction (a resident singleton
     * faced with a churn of distinct caller scopes). Mirrors the genre-facet
     * bound test; proves the coldest bucket query is dropped, a just-touched
     * one survives, and exactly one new key entered the map.
     */
    public function testValueBucketsCacheEvictsBeyondBound(): void
    {
        $queries = 0;
        $repo = new ItemRepository($this->bucketCountingConnection($queries));

        $maxConst = (new \ReflectionClassConstant(
            ItemRepository::class,
            'VALUE_BUCKETS_CACHE_MAX'
        ))->getValue();
        $max = is_int($maxConst) ? $maxConst : 0;
        $this->assertGreaterThan(2, $max, 'the bound must exist to be enforced');

        $cacheProp = new \ReflectionProperty(ItemRepository::class, 'valueBucketsCache');

        for ($i = 0; $i < $max; $i++) {
            $repo->valueBuckets('year', [], 'lib-' . $i);
        }
        $cache = $cacheProp->getValue($repo);
        $keys = array_keys(is_array($cache) ? $cache : []);
        $this->assertCount($max, $keys, 'at the bound, nothing evicted yet');
        $hotKey = $keys[0];   // lib-0, about to be touched
        $coldest = $keys[1];  // lib-1, becomes the oldest after the touch

        // Touch the oldest scope so it becomes MRU.
        $repo->valueBuckets('year', [], 'lib-0');

        // One more distinct scope overflows the bound → coldest dropped.
        $repo->valueBuckets('year', [], 'lib-' . $max);

        $finalKeys = array_keys((array) $cacheProp->getValue($repo));
        $this->assertCount($max, $finalKeys, 'the map stays hard-capped at the bound');
        $this->assertNotContains($coldest, $finalKeys, 'the coldest (untouched) entry was evicted first (LRU)');
        $this->assertContains($hotKey, $finalKeys, 'a recently-touched hot entry survives eviction');
        $this->assertCount(1, array_diff($finalKeys, $keys), 'the overflow entry is the one that entered');
    }

    // -----------------------------------------------------------------
    // S-server-http-09 (http-023) — countByLibraryAndType() batch primitive
    // -----------------------------------------------------------------

    /**
     * One GROUP BY answers N libraries: exactly one query carrying every id as a
     * positional binding, map keyed library id => type => int count. Also
     * proves the row-hygiene skips: a numeric-string count hydrates to int and
     * a malformed row (non-string library id) never enters the map.
     */
    public function testCountByLibraryAndTypeSingleGroupByQuery(): void
    {
        $capturedSql = '';
        $capturedParams = null;
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->callback(function (string $sql) use (&$capturedSql): bool {
                    $capturedSql = $sql;
                    return str_contains($sql, 'GROUP BY library_id, type')
                        && substr_count($sql, '?') === 2
                        && !str_contains($sql, 'SELECT *');
                }),
                $this->callback(function (array $params) use (&$capturedParams): bool {
                    $capturedParams = $params;
                    return $params === ['lib-1', 'lib-2'];
                })
            )
            ->willReturn([
                ['library_id' => 'lib-1', 'type' => 'video', 'item_count' => '42'],
                ['library_id' => 'lib-2', 'type' => 'music', 'item_count' => 7],
                ['library_id' => 99, 'type' => 'video', 'item_count' => 5],
            ]);

        $repo = new ItemRepository($db);
        $counts = $repo->countByLibraryAndType(['lib-1', 'lib-2']);

        $this->assertStringContainsString('library_id IN (?,?)', $capturedSql);
        $this->assertSame(['lib-1', 'lib-2'], $capturedParams);
        $this->assertSame(
            ['lib-1' => ['video' => 42], 'lib-2' => ['music' => 7]],
            $counts,
            'numeric-string counts hydrate to int; a non-string library id row is skipped'
        );
    }

    /** Duplicate ids collapse; the map carries each library once. */
    public function testCountByLibraryAndTypeDeduplicatesIds(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->callback(fn (string $sql): bool => substr_count($sql, '?') === 1),
                $this->callback(fn (array $params): bool => $params === ['lib-1'])
            )
            ->willReturn([['library_id' => 'lib-1', 'type' => 'video', 'item_count' => 3]]);

        $repo = new ItemRepository($db);
        $this->assertSame(['lib-1' => ['video' => 3]], $repo->countByLibraryAndType(['lib-1', 'lib-1']));
    }

    /** Empty id list = empty map with NO query (degenerate IN () is invalid SQL). */
    public function testCountByLibraryAndTypeEmptyListNeverQueries(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->never())->method('query');

        $repo = new ItemRepository($db);
        $this->assertSame([], $repo->countByLibraryAndType([]));
    }

    // -----------------------------------------------------------------
    // review xrepo__server-ui M2 — types[] IN-list + maxRating cap in query()
    // -----------------------------------------------------------------

    public function testQueryWithTypesAppliesInListToCountAndSelect(): void
    {
        $calls = $this->captureQueryCalls(['types' => ['movie', 'series']]);

        $this->assertCount(2, $calls);
        foreach ($calls as $call) {
            $this->assertStringContainsString('type IN (?,?)', $call['sql']);
            $this->assertContains('movie', $call['params']);
            $this->assertContains('series', $call['params']);
        }
    }

    public function testQueryWithoutTypesAppliesNoTypeClause(): void
    {
        // Byte-identity regression pin: the unfiltered browse path must not
        // grow any type predicate at all.
        $calls = $this->captureQueryCalls(['limit' => 50, 'offset' => 0]);

        foreach ($calls as $call) {
            $this->assertStringNotContainsString('type IN', $call['sql']);
        }
    }

    public function testQueryWithTypesDropsNonStringMembersDefensively(): void
    {
        // The repository guards its own boundary too (same law as genres):
        // non-strings never reach the bindings even if a caller skips the
        // router's vocabulary parse.
        $calls = $this->captureQueryCalls(['types' => ['movie', 42, '', 'photo']]);

        foreach ($calls as $call) {
            $this->assertStringContainsString('type IN (?,?)', $call['sql']);
            $this->assertContains('movie', $call['params']);
            $this->assertContains('photo', $call['params']);
            $this->assertNotContains(42, $call['params']);
            $this->assertNotContains('', $call['params']);
        }
    }

    public function testQueryWithMaxRatingCapsScoreAndKeepsUnrated(): void
    {
        $calls = $this->captureQueryCalls(['maxRating' => 8.5]);

        $this->assertCount(2, $calls);
        foreach ($calls as $call) {
            $this->assertStringContainsString('(rating_score IS NULL OR rating_score <= ?)', $call['sql']);
            $this->assertContains(8.5, $call['params']);
        }
    }

    public function testQueryWithoutMaxRatingHasNoRatingCap(): void
    {
        // Byte-identity regression pin: with no cap requested (and the default
        // name sort), no rating_score predicate may appear anywhere.
        $calls = $this->captureQueryCalls(['limit' => 50, 'offset' => 0]);

        foreach ($calls as $call) {
            $this->assertStringNotContainsString('rating_score', $call['sql']);
        }
    }

    public function testQueryMinAndMaxRatingBindBracketInClauseOrder(): void
    {
        // Positional binds (Workerman\MySQL) require the binding order to match
        // the clause order: the floor binds before the ceiling.
        $calls = $this->captureQueryCalls(['minRating' => 6.0, 'maxRating' => 8.5]);

        foreach ($calls as $call) {
            $floor = strpos($call['sql'], 'rating_score >= ?');
            $ceiling = strpos($call['sql'], '(rating_score IS NULL OR rating_score <= ?)');
            $this->assertIsInt($floor);
            $this->assertIsInt($ceiling);
            $this->assertLessThan($ceiling, $floor, 'floor clause must precede the cap clause');
            $minIdx = array_search(6.0, $call['params'], true);
            $maxIdx = array_search(8.5, $call['params'], true);
            $this->assertIsInt($minIdx);
            $this->assertIsInt($maxIdx);
            $this->assertLessThan($maxIdx, $minIdx, 'floor bind must precede the cap bind');
        }
    }
    public function testServiceTierRowDecodeLegsAreByteIdenticalToLegacyAcrossVectors(): void
    {
        // E-09 cohort 5a (ItemRepository): the pre-fold strict-guard ternaries in
        // getVideoStreamColorMetadata()/fetchRatingRows()/valueBuckets()/
        // letterCounts() transcribed verbatim from the parent tree; the folded
        // RowMap legs must produce the identical value for every vector,
        // including exception parity. Green at parent by construction: the
        // production legs ARE the legacy expressions there.
        $colorVectors = [
            [
                [
                    'color_space' => 'bt2020',
                    'color_transfer' => 'smpte2084',
                    'color_primaries' => 'bt2020',
                    'max_luminance' => 1000.5,
                    'avg_luminance' => 200.25,
                ],
                'typed',
            ],
            [
                [
                    'color_space' => '',
                    'color_transfer' => null,
                    'color_primaries' => 5,
                    'max_luminance' => null,
                    'avg_luminance' => 'x',
                ],
                'empty/null/wrong-type colors',
            ],
            [[], 'all keys missing'],
            [
                ['color_space' => 'bt709', 'max_luminance' => '4000', 'avg_luminance' => 12.0],
                'stringy luminance + absent arms',
            ],
            [['color_space' => 'bt709', 'max_luminance' => true, 'avg_luminance' => [1]], 'non-numeric luminance'],
            [['color_transfer' => 'hlg'], 'single color leg'],
        ];
        foreach ($colorVectors as [$row, $label]) {
            $service = new ItemRepository($this->rowConnection([$row], 'FROM media_streams'));
            $expected = self::legacyColorRow($row);
            $this->assertSame($expected, $service->getVideoStreamColorMetadata('item-1'), $label);
        }

        // :2974 id leg: keyed-in vs skipped, observed through the public batch walk.
        $ratingVectors = [
            ['id' => 'lookup-1', 'label' => 'string id'],
            ['id' => 7, 'label' => 'int id'],
            ['id' => null, 'label' => 'null id'],
            ['label' => 'missing id'],
            ['id' => '', 'label' => 'empty id'],
            ['id' => 1.5, 'label' => 'float id'],
        ];
        foreach ($ratingVectors as $row) {
            $row = array_merge($row, ['content_rating' => 'PG-MARK', 'parent_id' => null]);
            unset($row['label']);
            $service = new ItemRepository($this->rowConnection([$row], 'WHERE id IN'));
            $result = $service->effectiveContentRatingsForIds(['lookup-1']);
            $legacyId = isset($row['id']) && is_string($row['id']) ? $row['id'] : null;
            $expected = $legacyId !== null && $legacyId !== '' ? 'PG-MARK' : null;
            $this->assertSame(['lookup-1' => $expected], $result);
        }

        // :3445 item_count leg (bucket_value pass-through leg kept verbatim).
        $bucketVectors = [
            ['item_count' => 12],
            ['item_count' => '12'],
            ['item_count' => 12.9],
            ['item_count' => '1e3'],
            ['item_count' => true],
            ['item_count' => null],
            ['item_count' => 'x'],
            []
        ];
        foreach ($bucketVectors as $row) {
            $feed = array_merge(['bucket_value' => '2024'], $row);
            $service = new ItemRepository($this->rowConnection([$feed], 'bucket_value'));
            $count = isset($feed['item_count']) && is_numeric($feed['item_count']) ? (int) $feed['item_count'] : 0;
            $this->assertSame([['value' => '2024', 'count' => $count]], $service->valueBuckets('year', []));
        }

        // :3785 n leg (letter pass-through leg kept verbatim).
        foreach ($bucketVectors as $row) {
            $feed = array_merge(['letter' => 'A'], $row);
            $service = new ItemRepository($this->rowConnection([$feed], 'AS letter'));
            /** @psalm-suppress InvalidArrayOffset -- the verbatim :3785 letter leg probes a legacy SQL-alias key this fixture never carries by design (E1 SRV-CURE) */
            $count = isset($feed['n']) && is_numeric($feed['n']) ? (int) $feed['n'] : 0;
            $this->assertSame([['letter' => 'A', 'count' => $count]], $service->letterCounts([]));
        }
    }

    /**
     * @param array<string, mixed> $row
     *
     * @return array{
     *     color_space: string,
     *     color_transfer: string,
     *     color_primaries: string,
     *     max_luminance: float,
     *     avg_luminance: float
     * }|null
     */
    private static function legacyColorRow(array $row): ?array
    {
        $colorSpace = is_string($row['color_space'] ?? null) && $row['color_space'] !== ''
            ? (string) $row['color_space'] : null;
        $colorTransfer = is_string($row['color_transfer'] ?? null) && $row['color_transfer'] !== ''
            ? (string) $row['color_transfer'] : null;
        $colorPrimaries = is_string($row['color_primaries'] ?? null) && $row['color_primaries'] !== ''
            ? (string) $row['color_primaries'] : null;

        if ($colorSpace === null && $colorTransfer === null && $colorPrimaries === null) {
            return null;
        }

        return [
            'color_space' => $colorSpace ?? 'bt2020nc',
            'color_transfer' => $colorTransfer ?? 'bt709',
            'color_primaries' => $colorPrimaries ?? 'bt2020',
            'max_luminance' => is_numeric($row['max_luminance'] ?? null) ? (float) $row['max_luminance'] : 1000.0,
            'avg_luminance' => is_numeric($row['avg_luminance'] ?? null) ? (float) $row['avg_luminance'] : 200.0,
        ];
    }

    /**
     * A Connection mock whose query() returns [$row] (or the list) only for the
     * SQL discriminator, [] otherwise.
     *
     * @param list<array<string, mixed>> $rows
     */
    private function rowConnection(array $rows, string $discriminator): Connection
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static fn(mixed $sql): array => is_string($sql) && str_contains($sql, $discriminator) ? $rows : []
        );
        return $db;
    }

    /**
     * Finding phlix-server-library-006: buildSearchBindings() bound the RAW
     * search string into MATCH ... AGAINST(... IN BOOLEAN MODE), so an
     * operator-laden term ('C++', '+', '>', '~') reached MySQL's boolean-mode
     * parser and could abort the query (the browse path has no fallback of its
     * own around buildFilters). The leg must bind the SAME sanitized string
     * search() uses.
     */
    public function testSearchFilterBindsSanitizedFullTextTermNotRawOperators(): void
    {
        /** @var list<mixed>|null $captured */
        $captured = null;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function (string $sql, array $params = []) use (&$captured): array {
                if (str_contains($sql, 'MATCH(name) AGAINST')) {
                    $captured = $params;
                    return [['count' => 0]];
                }
                return [];
            }
        );

        $repo = new ItemRepository($db);
        $repo->query(['search' => 'C++']);

        $this->assertIsArray($captured);
        $this->assertContains('C+', $captured, 'the BOOLEAN MODE param must be the sanitized term');
        $this->assertNotContains('C++', $captured, 'the raw operator-laden term must never be bound');
    }

    /**
     * A search whose every character is a full-text operator sanitizes to the
     * empty string: the full-text leg must be dropped entirely (an empty
     * AGAINST('') is at best noise) and the filter degrades to the LIKE leg.
     */
    public function testSearchFilterOfPureOperatorsDropsTheFullTextLeg(): void
    {
        $statements = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function (string $sql, array $params = []) use (&$statements): array {
                $statements[] = $sql;
                return str_contains($sql, 'COUNT(*)') ? [['count' => 0]] : [];
            }
        );

        $repo = new ItemRepository($db);
        $repo->query(['search' => '@@@']);

        $joined = implode("\n", $statements);
        $this->assertStringNotContainsString('AGAINST', $joined);
        $this->assertStringContainsString('(name LIKE ?)', $joined);
    }

    /**
     * Finding phlix-server-library-022: the year range predicates must ride the
     * indexed materialized year_sort column (migration 121), not a per-row
     * CAST(JSON_EXTRACT(...)) which could not use an index.
     */
    public function testYearRangePredicatesUseMaterializedColumnOnBothSides(): void
    {
        $statements = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function (string $sql, array $params = []) use (&$statements): array {
                $statements[] = $sql;
                return str_contains($sql, 'COUNT(*)') ? [['count' => 0]] : [];
            }
        );

        $repo = new ItemRepository($db);
        $repo->query(['yearFrom' => 2010, 'yearTo' => 2020]);

        $joined = implode("\n", $statements);
        $this->assertStringContainsString('year_sort >= ?', $joined);
        $this->assertStringContainsString('year_sort <= ?', $joined);
        $this->assertStringNotContainsString('JSON_EXTRACT(metadata_json, "$.year")', $joined);
    }

    /**
     * Finding phlix-server-library-024: update() must admit only real writable
     * columns; an unknown key is dropped instead of reaching the SQL (which
     * would 1054 at best and let a caller write any column at worst).
     */
    public function testUpdateDropsColumnsOutsideTheAllowList(): void
    {
        $captured = null;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function (string $sql, array $params = []) use (&$captured): array {
                if (str_starts_with($sql, 'UPDATE media_items SET')) {
                    $captured = ['sql' => $sql, 'params' => $params];
                }
                return [];
            }
        );

        $repo = new ItemRepository($db);
        $repo->update('item-1', ['evil_col' => 'boom', 'name' => 'Keeper']);

        $this->assertIsArray($captured);
        $this->assertStringNotContainsString('evil_col', (string) $captured['sql']);
        $this->assertStringContainsString('name = ?', (string) $captured['sql']);
        $this->assertStringContainsString('sort_title = ?', (string) $captured['sql']);
    }

    public function testUpdateOfOnlyForeignColumnsWritesNothing(): void
    {
        $called = 0;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function (string $sql, array $params = []) use (&$called): array {
                if (str_starts_with($sql, 'UPDATE media_items SET')) {
                    $called++;
                }
                return [];
            }
        );

        $repo = new ItemRepository($db);
        $repo->update('item-1', ['id' => 'other', 'library_id' => 'other-lib']);

        $this->assertSame(0, $called, 'a foreign-key-only patch must not issue an UPDATE');
    }

    /**
     * `title` is not a media_items column; the repository-level alias maps it to
     * name (and thus materializes sort_title) so callers using the wire
     * vocabulary land on the real column instead of erroring.
     */
    public function testUpdateAliasesTitleOntoTheNameColumn(): void
    {
        $captured = null;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function (string $sql, array $params = []) use (&$captured): array {
                if (str_starts_with($sql, 'UPDATE media_items SET')) {
                    $captured = ['sql' => $sql, 'params' => $params];
                }
                return [];
            }
        );

        $repo = new ItemRepository($db);
        $repo->update('item-1', ['title' => 'Renamed']);

        $this->assertIsArray($captured);
        $this->assertStringContainsString('name = ?', (string) $captured['sql']);
        $this->assertStringNotContainsString('SET title', (string) $captured['sql']);
    }

    /**
     * Finding phlix-server-library-026: deleteByLibrary must delete in bounded
     * primary-key batches instead of one unbounded statement.
     */
    public function testDeleteByLibraryClearsInBatches(): void
    {
        $batch = 500;
        $deletes = [];
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function (string $sql, array $params = []) use (&$deletes, $batch): array {
                if (str_starts_with($sql, 'SELECT id FROM media_items')) {
                    // First round reports a full page, second a partial page,
                    // third empty — only the empty read ends the loop.
                    if ($deletes === []) {
                        return array_map(
                            static fn(int $n): array => ['id' => sprintf('item-%04d', $n)],
                            range(1, $batch)
                        );
                    }
                    if (count($deletes) === 1) {
                        return [['id' => 'item-9001'], ['id' => 'item-9002']];
                    }
                    return [];
                }

                if (str_starts_with($sql, 'DELETE FROM media_items')) {
                    $deletes[] = $params;
                }
                return [];
            }
        );

        (new ItemRepository($db))->deleteByLibrary('lib-9');

        $this->assertCount(2, $deletes);
        $this->assertCount($batch, $deletes[0]);
        $this->assertSame(['item-9001', 'item-9002'], $deletes[1]);
    }

    /**
     * Finding phlix-server-library-049: the genre-row DELETE+INSERT must be
     * transactional (BEGIN → DELETE → INSERT → COMMIT in that order) so a
     * mid-sync failure cannot leave an item with no genres.
     */
    public function testGenreSyncRunsInsideATransaction(): void
    {
        $calls = [];
        $db = $this->createMock(Connection::class);
        $db->method('beginTrans')->willReturnCallback(
            static function () use (&$calls): bool {
                $calls[] = 'begin';
                return true;
            }
        );
        $db->method('commitTrans')->willReturnCallback(
            static function () use (&$calls): bool {
                $calls[] = 'commit';
                return true;
            }
        );
        $db->method('rollBackTrans')->willReturnCallback(
            static function () use (&$calls): bool {
                $calls[] = 'rollback';
                return true;
            }
        );
        $db->method('query')->willReturnCallback(
            static function (string $sql, array $params = []) use (&$calls): array {
                if (str_starts_with($sql, 'UPDATE media_items SET')) {
                    $calls[] = 'update';
                } elseif (str_starts_with($sql, 'DELETE FROM media_item_genres')) {
                    $calls[] = 'genre-delete';
                } elseif (str_starts_with($sql, 'INSERT IGNORE INTO media_item_genres')) {
                    $calls[] = 'genre-insert';
                } elseif (str_starts_with($sql, 'DELETE FROM media_item_people')) {
                    $calls[] = 'people-delete';
                } elseif (str_starts_with($sql, 'INSERT IGNORE INTO media_item_people')) {
                    $calls[] = 'people-insert';
                }
                return [];
            }
        );

        $repo = new ItemRepository($db);
        $repo->update('item-1', ['metadata_json' => ['genres' => ['Drama']]]);

        // S-server-once-34: a metadata_json update now carries a SECOND
        // derived-index sync (the cast leg). The seeded blob has no cast, so
        // the cast flush is DELETE-only — the absent 'people-insert' proves
        // insertCastRows()'s empty-list early return.
        $this->assertSame(
            ['update', 'begin', 'genre-delete', 'genre-insert', 'commit', 'begin', 'people-delete', 'commit'],
            $calls,
            'sync must bracket DELETE+INSERT in one transaction'
        );
    }

    public function testGenreSyncRollsBackAndRethrowsWhenTheInsertLegFails(): void
    {
        $calls = [];
        $db = $this->createMock(Connection::class);
        $db->method('beginTrans')->willReturnCallback(
            static function () use (&$calls): bool {
                $calls[] = 'begin';
                return true;
            }
        );
        $db->method('rollBackTrans')->willReturnCallback(
            static function () use (&$calls): bool {
                $calls[] = 'rollback';
                return true;
            }
        );
        $db->method('commitTrans')->willReturnCallback(
            static function () use (&$calls): bool {
                $calls[] = 'commit';
                return true;
            }
        );
        $db->method('query')->willReturnCallback(
            static function (string $sql, array $params = []) use (&$calls): array {
                if (str_starts_with($sql, 'INSERT IGNORE INTO media_item_genres')) {
                    $calls[] = 'genre-insert';
                    throw new \RuntimeException('insert exploded');
                }
                return [];
            }
        );

        $repo = new ItemRepository($db);
        try {
            $repo->update('item-1', ['metadata_json' => ['genres' => ['Drama']]]);
            $this->fail('the genre failure must surface to the caller');
        } catch (\RuntimeException $e) {
            $this->assertSame('insert exploded', $e->getMessage());
        }

        $this->assertContains('rollback', $calls);
        $this->assertNotContains('commit', $calls);
    }

    /**
     * The healthy join path: an outer writer (SeriesMerger) already holds a
     * transaction open on this connection. syncGenreRows must DETECT that on
     * the handle itself — a nested BEGIN would throw, and on a plain vendor
     * connection that throw is routed through a null-errorInfo probe that
     * logs a PHP warning CI escalates — and join WITHOUT ever asking BEGIN:
     * no begin/commit/rollback calls, writes only, the owner keeps authority.
     */
    public function testGenreSyncDetectsAnOpenOuterTransactionAndNeverAsksBegin(): void
    {
        $calls = [];
        $db = $this->createMock(Connection::class);

        // A real PDO handle in an open transaction injected on the inherited
        // (protected) vendor property — the same reflection seam the helper
        // reads. SQLite in-memory stands in for the connection handle; only
        // its inTransaction() state matters here.
        $pdo = new \PDO('sqlite::memory:');
        $this->assertTrue($pdo->beginTransaction(), 'fixture: handle must sit in a transaction');
        $property = new \ReflectionProperty(Connection::class, 'pdo');
        $property->setValue($db, $pdo);

        $db->method('beginTrans')->willReturnCallback(
            static function () use (&$calls): bool {
                $calls[] = 'begin-must-never-be-asked';
                throw new \LogicException('joined sync must not ask BEGIN while a scope is open');
            }
        );
        $db->method('commitTrans')->willReturnCallback(
            static function () use (&$calls): bool {
                $calls[] = 'commit';
                return true;
            }
        );
        $db->method('rollBackTrans')->willReturnCallback(
            static function () use (&$calls): bool {
                $calls[] = 'rollback';
                return true;
            }
        );
        $db->method('query')->willReturnCallback(
            static function (string $sql, array $params = []) use (&$calls): array {
                if (str_starts_with($sql, 'DELETE FROM media_item_genres')) {
                    $calls[] = 'genre-delete';
                } elseif (str_starts_with($sql, 'INSERT IGNORE INTO media_item_genres')) {
                    $calls[] = 'genre-insert';
                }
                return [];
            }
        );

        $repo = new ItemRepository($db);
        $repo->update('item-1', ['metadata_json' => ['genres' => ['Drama']]]);

        $this->assertSame(
            ['genre-delete', 'genre-insert'],
            $calls,
            'the join writes through the caller scope without begin, commit, or rollback'
        );
        $this->assertTrue($pdo->inTransaction(), 'the outer handle must still be mid-transaction');

        $pdo->rollBack();
    }

    /**
     * The racy arm: the pre-probe saw no open scope (plain faked connection,
     * null handle), but by BEGIN time another writer had one — the nested
     * refusal THROWS `PDOException: There is already an active transaction`
     * (PhlixMySQLConnection delegates bare to the vendor PDO on the
     * same-coroutine holder branch; that fail-fast throw is pinned
     * estate-wide in PhlixMySQLConnectionTest). syncGenreRows must catch
     * exactly that refusal and join — participate without ending someone
     * else's transaction — while any other BEGIN failure still rethrows.
     */
    public function testGenreSyncJoinsAnOuterTransactionWithoutCommittingIt(): void
    {
        $calls = [];
        $db = $this->createMock(Connection::class);
        $db->method('beginTrans')->willReturnCallback(
            static function () use (&$calls): bool {
                $calls[] = 'begin-throws';
                throw new \PDOException('There is already an active transaction');
            }
        );
        $db->method('commitTrans')->willReturnCallback(
            static function () use (&$calls): bool {
                $calls[] = 'commit';
                return true;
            }
        );
        $db->method('rollBackTrans')->willReturnCallback(
            static function () use (&$calls): bool {
                $calls[] = 'rollback';
                return true;
            }
        );
        $db->method('query')->willReturnCallback(
            static function (string $sql, array $params = []) use (&$calls): array {
                if (str_starts_with($sql, 'DELETE FROM media_item_genres')) {
                    $calls[] = 'genre-delete';
                } elseif (str_starts_with($sql, 'INSERT IGNORE INTO media_item_genres')) {
                    $calls[] = 'genre-insert';
                } elseif (str_starts_with($sql, 'DELETE FROM media_item_people')) {
                    $calls[] = 'people-delete';
                } elseif (str_starts_with($sql, 'INSERT IGNORE INTO media_item_people')) {
                    $calls[] = 'people-insert';
                }
                return [];
            }
        );

        $repo = new ItemRepository($db);
        $repo->update('item-1', ['metadata_json' => ['genres' => ['Drama']]]);

        // S-server-once-34: the cast sync hits the SAME join arm — the second
        // 'begin-throws' is the proof — and without a cast in the seeded blob
        // it is DELETE-only. Still no commit/rollback for either leg.
        $this->assertSame(
            ['begin-throws', 'genre-delete', 'genre-insert', 'begin-throws', 'people-delete'],
            $calls,
            'a lost BEGIN race joins the outer scope but never ends the outer transaction'
        );
    }

    /**
     * Finding phlix-server-library-025: addExternalSubtitleStream's
     * SELECT MAX+1-then-INSERT race is made detectable by migration 136's
     * unique key and recoverable by a bounded retry that recomputes the index.
     */
    public function testExternalSubtitleAddRetriesOnceOnDuplicateIndex(): void
    {
        $inserts = [];
        $failNext = true;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function (string $sql, array $params = []) use (&$inserts, &$failNext): array {
                if (str_starts_with($sql, 'SELECT COALESCE(MAX(stream_index)')) {
                    // A racing writer landed index 3 between our reads.
                    return [['next_index' => count($inserts) === 0 ? 3 : 4]];
                }
                if (str_starts_with($sql, 'INSERT INTO media_streams')) {
                    $inserts[] = $params;
                    if ($failNext) {
                        $failNext = false;
                        throw new \PDOException(
                            'SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry',
                            23000
                        );
                    }
                }
                return [];
            }
        );

        $repo = new ItemRepository($db);
        $id = $repo->addExternalSubtitleStream('item-1', [
            'codec' => 'webvtt',
            'language' => 'eng',
            'title' => 'English',
            'source' => 'external',
            'storage_path' => '/s/en.vtt',
        ]);

        $this->assertCount(2, $inserts, 'the twin-index INSERT retries once with a recomputed index');
        $this->assertSame(3, $inserts[0][2]);
        $this->assertSame(4, $inserts[1][2]);
    }

    public function testExternalSubtitleAddGivesUpAfterTheBoundedRetries(): void
    {
        $attempts = 0;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function (string $sql, array $params = []) use (&$attempts): array {
                if (str_starts_with($sql, 'SELECT COALESCE(MAX(stream_index)')) {
                    return [['next_index' => 7]];
                }
                if (str_starts_with($sql, 'INSERT INTO media_streams')) {
                    $attempts++;
                    throw new \PDOException(
                        'SQLSTATE[23000]: Integrity constraint violation: 1062 Duplicate entry',
                        23000
                    );
                }
                return [];
            }
        );

        $repo = new ItemRepository($db);
        try {
            $repo->addExternalSubtitleStream('item-1', [
                'codec' => 'webvtt',
                'language' => 'eng',
                'title' => 'English',
                'source' => 'external',
                'storage_path' => '/s/en.vtt',
            ]);
            $this->fail('persistent duplicate-key pressure must surface, not spin forever');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('1062', $e->getMessage());
        }

        $this->assertSame(3, $attempts, 'bounded by EXTERNAL_SUBTITLE_INDEX_ATTEMPTS');
    }
}
