<?php

/**
 * Phlix media server component: Media.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Integration\Media;

use Phlix\Auth\UserProfileManager;
use Phlix\Common\Database\MigrationRunner;
use Phlix\Media\Library\ItemRepository;
use Phlix\Media\MarkerService as ChapterMarkerService;
use Phlix\Media\Markers\MarkerService;
use Phlix\Media\Playback\GaplessPlaybackManager;
use Phlix\Media\Streaming\Trickplay\TrickplayController;
use Phlix\Media\UserItemDataRepository;
use Phlix\Server\Http\Controllers\MediaItemController;
use Phlix\Tests\Support\Database\UsesScratchDatabase;
use ReflectionMethod;
use Workerman\MySQL\Connection;

/**
 * S-once-36 (finding phlix-server-once-034): version groups end to end on a
 * throwaway MySQL database — the migration-140 fresh-apply/replay proofs, the
 * real create() twin-grouping behaviour, the watched group READ law through
 * the real UserItemDataRepository, and the sources[] view the detail
 * endpoint builds via reflection on the controller's pure projection.
 *
 * Follows the StreamsItemIndexUniquePresentTest (136) throwaway-DATABASE idiom
 * exactly: production MigrationRunner, per-run fix dirs, INFORMATION_SCHEMA
 * presence checks, ledger-driven and guard-driven replay (never 1060/1061).
 */
final class VersionGroupRealDbTest extends \PHPUnit\Framework\TestCase
{
    use UsesScratchDatabase;

    private const MIGRATION = '140_media_items_version_group.sql';

    /** media_items with every column the create() INSERT names (pre-140 shape). */
    private const MEDIA_ITEMS_DDL = <<<'SQL'
        CREATE TABLE media_items (
            id CHAR(36) NOT NULL,
            library_id CHAR(36) NOT NULL,
            parent_id CHAR(36) DEFAULT NULL,
            name VARCHAR(255) NOT NULL,
            type VARCHAR(20) NOT NULL,
            path VARCHAR(1024) DEFAULT NULL,
            canonical_key VARCHAR(191) DEFAULT NULL,
            sort_title VARCHAR(255) DEFAULT NULL,
            content_rating VARCHAR(32) DEFAULT NULL,
            metadata_json JSON DEFAULT NULL,
            PRIMARY KEY (id),
            INDEX idx_library (library_id),
            INDEX idx_canonical (canonical_key)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL;

    private const MEDIA_ITEM_GENRES_DDL = <<<'SQL'
        CREATE TABLE media_item_genres (
            media_item_id CHAR(36) NOT NULL,
            genre VARCHAR(100) NOT NULL COLLATE utf8mb4_bin,
            PRIMARY KEY (media_item_id, genre)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL;

    private const USER_ITEM_DATA_DDL = <<<'SQL'
        CREATE TABLE user_item_data (
            user_id CHAR(36) NOT NULL,
            profile_id CHAR(36) NOT NULL,
            item_id CHAR(36) NOT NULL,
            favorite TINYINT(1) NOT NULL DEFAULT 0,
            rating INT NULL,
            like_level INT NOT NULL DEFAULT 0,
            watched TINYINT(1) NULL,
            updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (user_id, profile_id, item_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL;

    private const MEDIA_STREAMS_DDL = <<<'SQL'
        CREATE TABLE media_streams (
            id CHAR(36) NOT NULL,
            media_item_id CHAR(36) NOT NULL,
            stream_index INT NOT NULL,
            stream_type ENUM('video','audio','subtitle') NOT NULL,
            codec VARCHAR(50) DEFAULT NULL,
            language VARCHAR(10) DEFAULT NULL,
            bitrate INT DEFAULT NULL,
            channels INT DEFAULT NULL,
            width INT DEFAULT NULL,
            height INT DEFAULT NULL,
            title VARCHAR(255) DEFAULT NULL,
            is_default TINYINT(1) NOT NULL DEFAULT 0,
            source VARCHAR(64) DEFAULT NULL,
            storage_path VARCHAR(1024) DEFAULT NULL,
            hearing_impaired TINYINT(1) NOT NULL DEFAULT 0,
            PRIMARY KEY (id),
            INDEX idx_media_item (media_item_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL;

    #[\Override]
    protected function setUp(): void
    {
        $db = $this->openScratchDatabase(
            'skipping the version-group real-DB proof. Requires real MySQL. Runs in CI.',
            'srv36'
        );

        $db->query(self::MEDIA_ITEMS_DDL);
        $db->query(self::MEDIA_ITEM_GENRES_DDL);
        $db->query(self::USER_ITEM_DATA_DDL);
        $db->query(self::MEDIA_STREAMS_DDL);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->cleanupScratchDatabase();
    }

    public function test_fresh_apply_lands_column_and_index(): void
    {
        $db = $this->requireDb();

        $result = $this->runMigration($db, self::MIGRATION);
        $this->assertSame([], $result['errors'], 'migration 140 must apply clean atop the pre-140 shape');
        $this->assertSame([self::MIGRATION], $result['applied']);

        $column = $db->query(
            'SELECT COLUMN_NAME, DATA_TYPE, IS_NULLABLE FROM information_schema.COLUMNS '
            . 'WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$this->scratchDb, 'media_items', 'version_group']
        );
        $columnRows = is_array($column) ? $column : [];
        $this->assertCount(1, $columnRows, 'version_group must exist after the fresh apply');
        $this->assertSame('char', (string) $columnRows[0]['DATA_TYPE']);
        $this->assertSame('YES', (string) $columnRows[0]['IS_NULLABLE'], 'the column must stay nullable');

        $index = $db->query(
            'SELECT COLUMN_NAME FROM information_schema.STATISTICS '
            . 'WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND INDEX_NAME = ?',
            [$this->scratchDb, 'media_items', 'idx_media_items_version_group']
        );
        $indexRows = is_array($index) ? $index : [];
        $this->assertCount(1, $indexRows, 'the group lookup index must exist');
        $this->assertSame('version_group', (string) $indexRows[0]['COLUMN_NAME']);

        $ledger = $db->query("SELECT name FROM schema_migrations WHERE name LIKE '140_%'");
        $names = array_map(static fn (array $r): string => (string) ($r['name'] ?? ''), is_array($ledger) ? $ledger : []);
        $this->assertContains(self::MIGRATION, $names, 'the production runner must ledger-record 140 on apply');
    }

    public function test_replay_is_a_no_op_via_ledger_and_guards(): void
    {
        $db = $this->requireDb();

        $first = $this->runMigration($db, self::MIGRATION);
        $this->assertSame([self::MIGRATION], $first['applied']);

        $second = $this->runMigration($db, self::MIGRATION);
        $this->assertSame([], $second['applied'], 'a ledger-recorded replay must apply nothing');
        $this->assertSame(1, $second['skipped_count']);

        $db->query('DELETE FROM schema_migrations WHERE name = ?', [self::MIGRATION]);
        $third = $this->runMigration($db, self::MIGRATION);
        $this->assertSame([], $third['errors'], 'guard-driven replay must complete without schema errors (never 1060/1061)');

        $column = $db->query(
            'SELECT COUNT(*) AS cnt FROM information_schema.COLUMNS '
            . 'WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND COLUMN_NAME = ?',
            [$this->scratchDb, 'media_items', 'version_group']
        );
        $columnFirst = is_array($column) ? ($column[0] ?? null) : null;
        $this->assertSame(1, (int) (is_array($columnFirst) ? ($columnFirst['cnt'] ?? -1) : -1));

        $index = $db->query(
            'SELECT COUNT(DISTINCT INDEX_NAME) AS idx_count FROM information_schema.STATISTICS '
            . 'WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND INDEX_NAME = ?',
            [$this->scratchDb, 'media_items', 'idx_media_items_version_group']
        );
        $indexFirst = is_array($index) ? ($index[0] ?? null) : null;
        $this->assertSame(1, (int) (is_array($indexFirst) ? ($indexFirst['idx_count'] ?? -1) : -1));
    }

    public function test_create_joins_duplicates_and_leaves_first_copies_alone(): void
    {
        $db = $this->requireDb();
        $this->runMigration($db, self::MIGRATION);

        $repo = new ItemRepository($db);
        $libraryId = $this->uuid();
        $key = 'movie:tt0000001';

        $first = $repo->create([
            'id' => $this->uuid(),
            'library_id' => $libraryId,
            'name' => 'Big Buck Bunny',
            'type' => 'movie',
            'path' => '/movies/bbb.mkv',
            'metadata_json' => ['canonical_key' => $key],
        ]);
        $this->assertNull($this->groupOf($db, $first), 'the first copy stays ungrouped');

        $second = $repo->create([
            'id' => $this->uuid(),
            'library_id' => $libraryId,
            'name' => 'Big Buck Bunny (4K remux)',
            'type' => 'movie',
            'path' => '/movies/bbb-4k.mkv',
            'metadata_json' => ['canonical_key' => $key],
        ]);
        $group = $this->groupOf($db, $second);
        $this->assertNotNull($group, 'the second copy must join a group');
        $this->assertSame($group, $this->groupOf($db, $first), 'the twin was stamped with the same minted group');

        $third = $repo->create([
            'id' => $this->uuid(),
            'library_id' => $libraryId,
            'name' => 'Big Buck Bunny (extended)',
            'type' => 'movie',
            'path' => '/movies/bbb-ext.mkv',
            'metadata_json' => ['canonical_key' => $key],
        ]);
        $this->assertSame($group, $this->groupOf($db, $third), 'a later duplicate adopts the existing group');

        $other = $repo->create([
            'id' => $this->uuid(),
            'library_id' => $libraryId,
            'name' => 'Elephants Dream',
            'type' => 'movie',
            'path' => '/movies/ed.mkv',
            'metadata_json' => ['canonical_key' => 'movie:tt0000002'],
        ]);
        $this->assertNull($this->groupOf($db, $other), 'a distinct key never borrows the group');

        $members = $repo->findByVersionGroup($group);
        $memberIds = array_map(static fn (array $r): string => (string) $r['id'], $members);
        sort($memberIds);
        $expected = [$first, $second, $third];
        sort($expected);
        $this->assertSame($expected, $memberIds, 'findByVersionGroup returns exactly the group');
    }

    public function test_watched_state_merges_across_the_group(): void
    {
        $db = $this->requireDb();
        $this->runMigration($db, self::MIGRATION);

        $repo = new ItemRepository($db);
        $libraryId = $this->uuid();
        $key = 'movie:tt0000001';
        $a = $repo->create([
            'id' => $this->uuid(),
            'library_id' => $libraryId,
            'name' => 'Item A',
            'type' => 'movie',
            'path' => '/movies/a.mkv',
            'metadata_json' => ['canonical_key' => $key],
        ]);
        $b = $repo->create([
            'id' => $this->uuid(),
            'library_id' => $libraryId,
            'name' => 'Item B',
            'type' => 'movie',
            'path' => '/movies/b.mkv',
            'metadata_json' => ['canonical_key' => $key],
        ]);
        $c = $repo->create([
            'id' => $this->uuid(),
            'library_id' => $libraryId,
            'name' => 'Item C',
            'type' => 'movie',
            'path' => '/movies/c.mkv',
            'metadata_json' => ['canonical_key' => 'movie:tt0000009'],
        ]);

        $profiles = $this->createMock(UserProfileManager::class);
        $profiles->method('resolveProfileIdForUser')->willReturn('prof-1');
        $userData = new UserItemDataRepository($db, $profiles);
        $user = $this->uuid();

        // PIN (acceptance): mark watched on ONE version, the GROUP reflects it.
        $userData->setWatched($user, $b, true);
        $map = $userData->getWatchedMap($user, [$a, $b, $c]);
        $this->assertTrue($map[$b] ?? false, 'the individually watched member is watched');
        $this->assertTrue($map[$a] ?? false, 'the sibling member reflects the group watch');
        $this->assertArrayNotHasKey($c, $map, 'an ungrouped item is untouched by the law');

        $detailA = $userData->getItemData($user, $a);
        $this->assertNotNull($detailA);
        $this->assertTrue($detailA['watched'], 'single-item detail projects the group watch');
        $this->assertFalse($detailA['favorite']);
        $this->assertNull($detailA['rating']);
        $this->assertSame(0, $detailA['like_level']);
        $this->assertNull($userData->getItemData($user, $c), 'ungrouped detail stays null exactly as before');

        // Un-watching the one row removes the group projection too (reads are a
        // pure projection of the same rows — no fan-out residue).
        $userData->setWatched($user, $b, false);
        $map = $userData->getWatchedMap($user, [$a, $b]);
        $this->assertFalse($map[$a] ?? false, 'group law must not outlive the watched row');
        $this->assertFalse($map[$b] ?? false);
    }

    public function test_sources_view_exposes_quality_and_constraints(): void
    {
        $db = $this->requireDb();
        $this->runMigration($db, self::MIGRATION);

        $repo = new ItemRepository($db);
        $libraryId = $this->uuid();
        $key = 'movie:tt0000001';
        $a = $repo->create([
            'id' => $this->uuid(),
            'library_id' => $libraryId,
            'name' => 'Item A 1080p',
            'type' => 'movie',
            'path' => '/movies/a.mkv',
            'metadata_json' => ['canonical_key' => $key, 'duration' => 600],
        ]);
        $b = $repo->create([
            'id' => $this->uuid(),
            'library_id' => $libraryId,
            'name' => 'Item A 4K HEVC',
            'type' => 'movie',
            'path' => '/movies/b.mkv',
            'metadata_json' => ['canonical_key' => $key],
        ]);
        $group = (string) $this->groupOf($db, $a);

        $db->query(
            'INSERT INTO media_streams (id, media_item_id, stream_index, stream_type, codec, bitrate, width, height) VALUES '
            . '(?, ?, 0, \'video\', \'h264\', 8000000, 1920, 1080), '
            . '(?, ?, 1, \'audio\', \'aac\', 128000, NULL, NULL), '
            . '(?, ?, 0, \'video\', \'hevc\', 40000000, 3840, 2160), '
            . '(?, ?, 1, \'audio\', \'eac3\', 640000, NULL, NULL)',
            [$this->uuid(), $a, $this->uuid(), $a, $this->uuid(), $b, $this->uuid(), $b]
        );

        $members = $repo->findByVersionGroup($group);
        $memberIds = [];
        foreach ($members as $member) {
            $memberIds[] = (string) $member['id'];
        }
        $streams = $repo->streamsForItems($memberIds);

        $controller = new MediaItemController(
            $repo,
            $this->createMock(MarkerService::class),
            $this->createMock(GaplessPlaybackManager::class),
            $this->createMock(TrickplayController::class),
            new ChapterMarkerService($db)
        );
        $method = new ReflectionMethod($controller, 'buildVersionSources');
        $method->setAccessible(true);

        $sources = $method->invoke($controller, $members, $streams, $a, null);
        $this->assertCount(2, $sources, 'both group members are exposed');
        $byId = [];
        foreach ($sources as $source) {
            $byId[$source['media_item_id']] = $source;
        }
        $this->assertTrue($byId[$a]['current']);
        $this->assertFalse($byId[$b]['current']);
        $this->assertSame(1080, (int) $byId[$a]['quality']['height']);
        $this->assertSame('h264', $byId[$a]['quality']['video_codec']);
        $this->assertSame('aac', $byId[$a]['quality']['audio_codec']);
        $this->assertSame(2160, (int) $byId[$b]['quality']['height']);
        $this->assertSame('hevc', $byId[$b]['quality']['video_codec']);
        $this->assertSame(600, $byId[$a]['quality']['duration_seconds']);
        $this->assertFalse(isset($byId[$a]['constraints']['meets_playback_constraints']), 'no constraints in play means no verdict key');
        $this->assertTrue($byId[$b]['constraints']['hevc']);
        $this->assertFalse($byId[$b]['constraints']['av1']);

        $judged = $method->invoke($controller, $members, $streams, $a, ['exclude_hevc' => true]);
        $judgedById = [];
        foreach ($judged as $source) {
            $judgedById[$source['media_item_id']] = $source;
        }
        $this->assertTrue($judgedById[$a]['constraints']['meets_playback_constraints'], 'an h264 source meets an exclude-hevc request');
        $this->assertFalse($judgedById[$b]['constraints']['meets_playback_constraints'], 'the hevc source does not');
    }

    /**
     * S-server-once-36e (the leg deferred by fix 8821eba4): the twin probe's
     * SELECT ... FOR UPDATE serializes concurrent creators. Writer A holds the
     * twin's row lock through its mint stamp and its own INSERT; writer B — on
     * its own session with innodb_lock_wait_timeout lowered to 1s — is blocked
     * inside its create() transaction and rolls back cleanly through the
     * exception path; after A commits, B's fresh create adopts A's group via
     * the ordinary locking-probe adoption. Net effect: three rows, ONE group
     * value, zero stranded single-member groups — the double-mint the r1 review
     * merely bounded is now impossible under this protocol.
     */
    public function test_concurrent_creates_converge_on_one_group(): void
    {
        $db = $this->requireDb();
        $this->runMigration($db, self::MIGRATION);

        $libraryId = $this->uuid();
        $key = 'movie:tt0000001';
        $twin = (new ItemRepository($db))->create([
            'id' => $this->uuid(),
            'library_id' => $libraryId,
            'name' => 'Big Buck Bunny',
            'type' => 'movie',
            'path' => '/movies/bbb.mkv',
            'metadata_json' => ['canonical_key' => $key],
        ]);
        $this->assertNull($this->groupOf($db, $twin), 'the seed twin starts ungrouped');

        // Writer A: replicate the create() adoption protocol by hand — locking
        // probe, compare-and-set mint stamp, own INSERT — and LEAVE THE
        // TRANSACTION OPEN so B must collide with the twin's row lock.
        $connA = $this->newScratchConnection();
        $idA = $this->uuid();
        $groupA = $this->uuid();
        $connA->beginTrans();
        $locked = $connA->query(
            'SELECT id, version_group FROM media_items
             WHERE library_id = ? AND type = ? AND canonical_key = ? AND id <> ?
             ORDER BY id LIMIT 1 FOR UPDATE',
            [$libraryId, 'movie', $key, $idA]
        );
        $this->assertNotSame([], $locked, 'A must find (and lock) the ungrouped twin');
        $stampedA = $connA->query(
            'UPDATE media_items SET version_group = ? WHERE id = ? AND version_group IS NULL',
            [$groupA, $twin]
        );
        $this->assertSame(1, $stampedA, 'A wins the compare-and-set on the still-ungrouped twin');
        $connA->query(
            'INSERT INTO media_items (id, library_id, name, type, path, canonical_key, version_group)
             VALUES (?, ?, ?, ?, ?, ?, ?)',
            [$idA, $libraryId, 'Big Buck Bunny (4K remux)', 'movie', '/movies/bbb-4k.mkv', $key, $groupA]
        );

        // Writer B: the same create() path on a second session, starved to a
        // 1s lock-wait budget. Its locking probe must block behind A, and the
        // 1205 must surface through create()'s rollback-and-rethrow path.
        $connB = $this->newScratchConnection();
        $connB->query('SET SESSION innodb_lock_wait_timeout = 1');
        $idB = $this->uuid();
        $blocked = false;
        try {
            (new ItemRepository($connB))->create([
                'id' => $idB,
                'library_id' => $libraryId,
                'name' => 'Big Buck Bunny (extended)',
                'type' => 'movie',
                'path' => '/movies/bbb-ext.mkv',
                'metadata_json' => ['canonical_key' => $key],
            ]);
        } catch (\Throwable $e) {
            $blocked = true;
            $this->assertStringContainsString(
                'Lock wait timeout exceeded',
                $e->getMessage(),
                'B must be convicted by the twin row lock held by A'
            );
        }
        $this->assertTrue($blocked, 'the FOR UPDATE probe did not serialize B behind A');

        $partial = $db->query('SELECT id FROM media_items WHERE id = ?', [$idB]);
        $this->assertSame([], $partial, 'B\'s rolled-back create must leave no partial row');

        $connA->commitTrans();

        // B's retry: the locking probe now returns A's committed group, adopted
        // with no mint and no second stamp — ordinary grouped-twin adoption.
        $retryB = (new ItemRepository($this->newScratchConnection()))->create([
            'id' => $this->uuid(),
            'library_id' => $libraryId,
            'name' => 'Big Buck Bunny (extended)',
            'type' => 'movie',
            'path' => '/movies/bbb-ext.mkv',
            'metadata_json' => ['canonical_key' => $key],
        ]);

        $this->assertSame($groupA, $this->groupOf($db, $retryB), 'the loser adopts the committed group');
        $this->assertSame($groupA, $this->groupOf($db, $twin), 'the twin keeps the winner\'s single mint');
        $this->assertSame($groupA, $this->groupOf($db, $idA), 'the winner row shares the group');

        $distinct = $db->query(
            'SELECT COUNT(DISTINCT version_group) AS n FROM media_items
             WHERE library_id = ? AND type = ? AND canonical_key = ?',
            [$libraryId, 'movie', $key]
        );
        $this->assertSame(
            1,
            (int) $distinct[0]['n'],
            'the concurrent double-mint stranding is closed: one group value survives'
        );
    }

    // ------------------------------------------------------------------

    private function requireDb(): Connection
    {
        $this->assertNotNull($this->db, 'scratch connection missing (setUp did not complete)');

        return $this->db;
    }

    private function runMigration(Connection $db, string $basename): array
    {
        static $runs = 0;
        $runs++;

        $fixDir = $this->scratchFixDir('fix-' . basename($basename, '.sql') . '-' . $runs, [$basename]);
        $runner = new MigrationRunner(static fn (): Connection => $db, $fixDir);

        return $runner->run();
    }

    private function groupOf(Connection $db, string $itemId): ?string
    {
        $rows = $db->query('SELECT version_group FROM media_items WHERE id = ?', [$itemId]);
        $first = is_array($rows) ? ($rows[0] ?? null) : null;
        $group = is_array($first) ? ($first['version_group'] ?? null) : null;

        return is_string($group) ? $group : null;
    }

    private function uuid(): string
    {
        return sprintf(
            '%04x%04x-%04x-%04x-%04x-%04x%04x%04x',
            random_int(0, 0xffff),
            random_int(0, 0xffff),
            random_int(0, 0xffff),
            random_int(0, 0x0fff) | 0x4000,
            random_int(0, 0x3fff) | 0x8000,
            random_int(0, 0xffff),
            random_int(0, 0xffff),
            random_int(0, 0xffff)
        );
    }
}
