<?php

/**
 * Phlix media server component: Media.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Library;

use PHPUnit\Framework\TestCase;
use Phlix\Media\Library\ItemRepository;
use Workerman\MySQL\Connection;

/**
 * S-once-36 (finding phlix-server-once-034): the create() twin probe that
 * joins a newly-inserted duplicate title to its version group.
 *
 * Grouping rule under test: same (library_id, type, canonical_key),
 * different id. The first copy of a title stays NULL (byte-identical to the
 * pre-migration behaviour); the second copy adopts the twin's existing group
 * or triggers a mint that stamps the twin in the same transaction. Since
 * S-server-once-36e the probe is a SELECT ... FOR UPDATE locking read and the
 * stamp a compare-and-set, so a lost stamp race adopts the rival's committed
 * group (or stays ungrouped when there is nothing to adopt) instead of
 * double-minting. The twin write must precede the INSERT, and a twin probe
 * must never run for rows without a canonical key.
 */
final class ItemRepositoryVersionGroupTest extends TestCase
{
    /**
     * Build a repository over a fake connection that records the statements
     * create() issues into the caller-owned $seen log, answers the twin probe
     * with $twinRows, answers the compare-and-set mint stamp with
     * $stampResult (the affected-row count the real driver returns), and
     * answers the locked re-read after a lost stamp with $reReadGroup
     * (null = nothing committed to adopt).
     *
     * @param list<array{id: string, version_group: string|null}> $twinRows
     * @param list<array{sql: string, params: array}>             $seen
     */
    private function repoWithTwin(
        array $twinRows,
        array &$seen,
        int $stampResult = 1,
        ?string $reReadGroup = null
    ): ItemRepository {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, $params = []) use (&$seen, $twinRows, $stampResult, $reReadGroup) {
                $seen[] = ['sql' => $sql, 'params' => is_array($params) ? $params : []];
                if (str_contains($sql, 'SELECT id, version_group FROM media_items')) {
                    return $twinRows;
                }
                if (str_contains($sql, 'SELECT version_group FROM media_items WHERE id')) {
                    return $reReadGroup === null ? [] : [['version_group' => $reReadGroup]];
                }
                if (str_contains($sql, 'UPDATE media_items SET version_group')) {
                    return $stampResult;
                }
                return [];
            }
        );

        return new ItemRepository($db);
    }

    /**
     * @param list<array{sql: string, params: array}> $seen statements create() issued
     * @return list<array{sql: string, params: array}> the version_group stamp statements
     */
    private function stampStatements(array $seen): array
    {
        return array_values(array_filter(
            $seen,
            static fn(array $s): bool => str_contains($s['sql'], 'UPDATE media_items SET version_group')
        ));
    }

    /**
     * @param list<array{sql: string, params: array}> $seen statements create() issued
     * @param string|null $group expected INSERT bind for version_group (null = ungrouped)
     */
    private function assertGroupOutcome(array $seen, ?string $group): void
    {
        $insert = null;
        $update = null;
        foreach ($seen as $statement) {
            if (str_starts_with(trim($statement['sql']), 'INSERT INTO media_items')) {
                $insert = $statement['params'];
            } elseif (str_contains($statement['sql'], 'UPDATE media_items SET version_group')) {
                $update = $statement['params'];
            }
        }

        $this->assertNotNull($insert, 'create() must still issue its main INSERT');
        // Bind order: id, library_id, parent_id, name, type, path,
        // canonical_key, version_group, sort_title, content_rating, metadata_json.
        $this->assertSame($group, $insert[7], 'the INSERT must carry the resolved group value');
        if ($group === null) {
            $this->assertNull($update, 'no group means no twin stamp');
            return;
        }
        if ($update !== null) {
            // Minted group: the INSERT must carry the stamped value itself.
            $this->assertSame($update[0], $group, 'a minted group is shared by stamp and INSERT');
        }
    }

    public function test_twin_with_existing_group_is_adopted_without_a_stamp(): void
    {
        $seen = [];
        $repo = $this->repoWithTwin([['id' => 'twin-1', 'version_group' => 'grp-A']], $seen);
        $repo->create([
            'id' => 'new-1',
            'library_id' => 'lib-1',
            'name' => 'Big Buck Bunny 4K',
            'type' => 'movie',
            'path' => '/movies/bbb-4k.mkv',
            'metadata_json' => ['canonical_key' => 'movie:tt0000001'],
        ]);

        $this->assertGroupOutcome($seen, 'grp-A');
        foreach ($seen as $statement) {
            $this->assertFalse(
                str_contains($statement['sql'], 'UPDATE media_items SET version_group'),
                'an already-grouped twin must not be rewritten'
            );
        }
        $probe = null;
        $probeSql = null;
        foreach ($seen as $statement) {
            if (str_contains($statement['sql'], 'SELECT id, version_group FROM media_items')) {
                $probe = $statement['params'];
                $probeSql = $statement['sql'];
            }
        }
        $this->assertSame(
            ['lib-1', 'movie', 'movie:tt0000001', 'new-1'],
            $probe,
            'the probe is scoped to library+type+key and excludes the new id'
        );
        $this->assertTrue(
            str_contains((string) $probeSql, 'ORDER BY id'),
            'the twin probe seeds deterministically (S-server-once-36 r1: no arbitrary LIMIT-1 pick)'
        );
        $this->assertTrue(
            str_contains((string) $probeSql, 'FOR UPDATE'),
            'the twin probe is a locking read (S-server-once-36e): concurrent creators serialize on the twin'
        );
    }

    public function test_twin_without_group_is_stamped_with_a_minted_shared_value(): void
    {
        $seen = [];
        $repo = $this->repoWithTwin([['id' => 'twin-1', 'version_group' => null]], $seen);
        $repo->create([
            'id' => 'new-2',
            'library_id' => 'lib-1',
            'name' => 'Big Buck Bunny',
            'type' => 'movie',
            'path' => '/movies/bbb.mkv',
            'metadata_json' => ['canonical_key' => 'movie:tt0000001'],
        ]);

        $update = null;
        $updateSql = null;
        $insert = null;
        foreach ($seen as $statement) {
            if (str_contains($statement['sql'], 'UPDATE media_items SET version_group')) {
                $update = $statement['params'];
                $updateSql = $statement['sql'];
            } elseif (str_starts_with(trim($statement['sql']), 'INSERT INTO media_items')) {
                $insert = $statement['params'];
            }
        }

        $this->assertIsArray($update, 'the ungrouped twin must be stamped');
        $this->assertSame('twin-1', $update[1], 'the stamp targets the twin row, not the new one');
        $this->assertTrue(
            str_contains((string) $updateSql, 'version_group IS NULL'),
            'the mint stamp is compare-and-set (S-server-once-36e): it can never overwrite a committed group'
        );
        $this->assertIsString($update[0]);
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/',
            $update[0],
            'the minted group is a UUID'
        );
        $this->assertSame($update[0], $insert[7], 'the INSERT must carry the very same minted group');

        // The stamp must run BEFORE the main INSERT (both inside the txn).
        $order = [];
        foreach ($seen as $statement) {
            if (str_contains($statement['sql'], 'UPDATE media_items SET version_group')) {
                $order[] = 'update';
            } elseif (str_starts_with(trim($statement['sql']), 'INSERT INTO media_items')) {
                $order[] = 'insert';
            }
        }
        $this->assertSame(['update', 'insert'], $order);
    }

    public function test_first_copy_of_a_title_stays_ungrouped(): void
    {
        $seen = [];
        $repo = $this->repoWithTwin([], $seen);
        $repo->create([
            'id' => 'new-3',
            'library_id' => 'lib-1',
            'name' => 'Alone',
            'type' => 'movie',
            'path' => '/movies/alone.mkv',
            'metadata_json' => ['canonical_key' => 'movie:tt9999999'],
        ]);

        $this->assertGroupOutcome($seen, null);
    }

    public function test_unkeyable_row_never_probes_for_a_twin(): void
    {
        $seen = [];
        $repo = $this->repoWithTwin([['id' => 'twin-1', 'version_group' => 'grp-X']], $seen);
        $repo->create([
            'id' => 'new-4',
            'library_id' => 'lib-1',
            'name' => 'No Key',
            'type' => 'movie',
            'path' => '/movies/nokey.mkv',
            'metadata_json' => ['year' => 2026],
        ]);

        foreach ($seen as $statement) {
            $this->assertFalse(
                str_contains($statement['sql'], 'SELECT id, version_group FROM media_items'),
                'a row without a canonical key has no twin concept and must not probe'
            );
        }
        $this->assertGroupOutcome($seen, null);
    }

    public function test_lost_stamp_race_adopts_the_committed_rival_group(): void
    {
        $seen = [];
        $repo = $this->repoWithTwin(
            [['id' => 'twin-1', 'version_group' => null]],
            $seen,
            0,          // compare-and-set affected zero rows: another writer committed first
            'grp-B'     // the locked re-read finds the rival's committed group
        );
        $repo->create([
            'id' => 'new-5',
            'library_id' => 'lib-1',
            'name' => 'Big Buck Bunny 4K',
            'type' => 'movie',
            'path' => '/movies/bbb-4k.mkv',
            'metadata_json' => ['canonical_key' => 'movie:tt0000001'],
        ]);

        $insert = null;
        foreach ($seen as $statement) {
            if (str_starts_with(trim($statement['sql']), 'INSERT INTO media_items')) {
                $insert = $statement['params'];
            }
        }
        $this->assertIsArray($insert, 'create() must still issue its main INSERT');

        $stamps = $this->stampStatements($seen);
        $this->assertCount(1, $stamps, 'a lost stamp is never blindly retried');
        $this->assertNotSame(
            'grp-B',
            $stamps[0]['params'][0],
            'the losing mint must not be the adopted value - the committed database group wins'
        );
        $this->assertSame(
            'grp-B',
            $insert[7],
            'after a lost compare-and-set the locked re-read adopts the committed group (S-server-once-36e)'
        );
    }

    public function test_stamp_race_lost_with_nothing_committed_inserts_ungrouped(): void
    {
        $seen = [];
        $repo = $this->repoWithTwin(
            [['id' => 'twin-1', 'version_group' => null]],
            $seen,
            0,     // compare-and-set affected zero rows
            null   // locked re-read finds no row at all — twin vanished mid-create
        );
        $repo->create([
            'id' => 'new-6',
            'library_id' => 'lib-1',
            'name' => 'Big Buck Bunny',
            'type' => 'movie',
            'path' => '/movies/bbb.mkv',
            'metadata_json' => ['canonical_key' => 'movie:tt0000001'],
        ]);

        $insert = null;
        foreach ($seen as $statement) {
            if (str_starts_with(trim($statement['sql']), 'INSERT INTO media_items')) {
                $insert = $statement['params'];
            }
        }
        $this->assertIsArray($insert, 'create() must still issue its main INSERT');
        $this->assertCount(1, $this->stampStatements($seen), 'the mint attempt happened but did not land');
        $this->assertNull(
            $insert[7],
            'a mint the twin never received must not become a stranded single-member group on the new row'
        );
    }
}
