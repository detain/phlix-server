<?php

declare(strict_types=1);

namespace Phlix\Tests\Integration\Media;

use Phlix\Common\Database\MigrationRunner;
use Phlix\Media\Library\ItemRepository;
use Phlix\Tests\Support\Database\UsesScratchDatabase;
use Throwable;
use Workerman\MySQL\Connection;

/**
 * S-server-library-12 fresh-apply proof for migration 136 — the UNIQUE
 * `(media_item_id, stream_index)` key that turns addExternalSubtitleStream's
 * read-max-then-insert race (finding phlix-server-library-025) into a
 * duplicate-key error the repository retries through.
 *
 * This is deliberately a THROWAWAY-DATABASE migration test (the
 * MediaItemsYearSortMigration121RealDbTest pattern), NOT a shared-DB schema
 * probe: a migration landing in the same commit as its test CANNOT exist on
 * any pre-migrated database yet, so asserting presence against a shared DB
 * would measure staleness, not the migration. Production `MigrationRunner`
 * applies the real file to a fresh `phlix_srvlib12_*` database whose tables
 * carry the exact shapes the migration inherits from the chain:
 *
 *   - media_streams with INDEX idx_media_item AND a FOREIGN KEY on
 *     media_item_id — the FK is what makes the file's ADD-the-UNIQUE-BEFORE
 *     retiring-the-non-unique-index ordering load-bearing (MySQL errno 1553
 *     refuses to drop a FK's last supporting index; with the unique key in
 *     place its leftmost prefix takes over);
 *   - media_items lean enough for migration 121's guarded generated-column
 *     ADD (the year_sort leg of the same finding bundle) plus the year-range
 *     EXPLAIN plan probe.
 *
 * Proofs: (1) a fresh apply collapses legacy twins to one row per key, lands
 * the UNIQUE with the documented column order, retires idx_media_item, and
 * records the ledger row; (2) twin inserts are then REJECTED by 1062 naming
 * the index; (3) the repository's real addExternalSubtitleStream path lands
 * distinct indexes across calls; (4) a replay is a no-op both via the ledger
 * and — ledger deleted — via the INFORMATION_SCHEMA guards (never 1060/1061);
 * (5) 121's index is the plan's chosen access path for a year-range filter
 * (the year_sort filter leg of finding phlix-server-library-022); (6) the
 * r1-review CRITICAL pin — update()'s genre sync JOINs a real connection's
 * outer transaction (commit AND rollback belong to the caller), the shape
 * SeriesMerger's merge loop actually runs.
 */
final class StreamsItemIndexUniquePresentTest extends \PHPUnit\Framework\TestCase
{
    use UsesScratchDatabase;

    private const MIGRATION = '136_media_streams_item_index_unique.sql';

    /**
     * Minimal media_items: the columns migration 121's guarded ALTER
     * references, plus the three the update() metadata/name legs derive into
     * (canonical_key, content_rating, sort_title) for the genre-sync join
     * proofs below.
     */
    private const MEDIA_ITEMS_DDL = <<<'SQL'
        CREATE TABLE media_items (
            id CHAR(36) NOT NULL,
            library_id CHAR(36) NOT NULL,
            name VARCHAR(255) NOT NULL,
            metadata_json JSON DEFAULT NULL,
            canonical_key VARCHAR(191) DEFAULT NULL,
            content_rating VARCHAR(32) DEFAULT NULL,
            sort_title VARCHAR(255) DEFAULT NULL,
            PRIMARY KEY (id),
            INDEX idx_library (library_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL;

    /**
     * media_streams as migration 136 inherits it: 001's columns (incl the
     * FK + idx_media_item the ordering deviation depends on) plus the later
     * columns addExternalSubtitleStream inserts into (071/088).
     */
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
            INDEX idx_media_item (media_item_id),
            FOREIGN KEY (media_item_id) REFERENCES media_items(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL;

    private const MEDIA_GENRES_DDL = <<<'SQL'
        CREATE TABLE media_item_genres (
            media_item_id CHAR(36) NOT NULL,
            genre VARCHAR(100) NOT NULL COLLATE utf8mb4_bin,
            PRIMARY KEY (media_item_id, genre)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL;

    /**
     * media_item_people: the derived cast index migration 141 adds and the
     * update() metadata leg reconciles via syncCastRows() on the same trigger
     * as the genre sync these proofs exercise (S-server-once-34) — the scratch
     * schema must carry it or the join-the-caller-transaction legs 1146 on a
     * table the live repository DELETEs+INSERTs inside the very transaction
     * under proof (re-anchored 2026-12-08 CI sweep).
     */
    private const MEDIA_ITEM_PEOPLE_DDL = <<<'SQL'
        CREATE TABLE media_item_people (
            media_item_id CHAR(36) NOT NULL,
            person_key VARCHAR(64) COLLATE utf8mb4_bin NOT NULL,
            name VARCHAR(255) COLLATE utf8mb4_bin NOT NULL,
            PRIMARY KEY (media_item_id, person_key),
            INDEX idx_media_item_people_person_key (person_key),
            CONSTRAINT fk_media_item_people_media_item_id FOREIGN KEY (media_item_id) REFERENCES media_items(id) ON DELETE CASCADE
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL;

    #[\Override]
    protected function setUp(): void
    {
        $db = $this->openScratchDatabase(
            'skipping the media_streams unique-key fresh-apply proof. Runs in CI.',
            'srvlib12'
        );

        $db->query(self::MEDIA_ITEMS_DDL);
        $db->query(self::MEDIA_STREAMS_DDL);
        $db->query(self::MEDIA_GENRES_DDL);
        $db->query(self::MEDIA_ITEM_PEOPLE_DDL);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->cleanupScratchDatabase();
    }

    public function test_fresh_apply_collapses_twins_and_builds_the_key(): void
    {
        $db = $this->requireDb();
        $itemId = $this->seedItem($db, 'Twin Item', ['year' => 2001]);

        // Legacy twins AND a triple on one (item, index): the dedup pre-pass
        // must leave exactly one row per key, the lexicographic-min id — so
        // the trio is seeded with deterministic a/b/c ids, min first.
        $dupA = str_repeat('a', 36);
        $dupB = str_repeat('b', 36);
        $dupC = str_repeat('c', 36);
        $keepOther = $this->uuid();
        $db->query(
            'INSERT INTO media_streams (id, media_item_id, stream_index, stream_type, codec) VALUES (?, ?, 2, \'subtitle\', \'subrip\'), (?, ?, 2, \'subtitle\', \'ass\'), (?, ?, 2, \'subtitle\', \'dvb_teletext\'), (?, ?, 3, \'subtitle\', \'webvtt\')',
            [$dupA, $itemId, $dupB, $itemId, $dupC, $itemId, $keepOther, $itemId]
        );

        $result = $this->runMigration($db, self::MIGRATION);

        $this->assertSame([], $result['errors'], 'migration 136 must apply clean atop its inherited shapes');
        $this->assertSame([self::MIGRATION], $result['applied']);

        // Dedup survivorship: one row per key, min id kept.
        $rows = $db->query('SELECT id, stream_index FROM media_streams WHERE media_item_id = ? ORDER BY stream_index, id', [$itemId]);
        $list = is_array($rows) ? $rows : [];
        $this->assertCount(2, $list, 'the twin/triple groups collapse to one row each');
        $indexToIds = [];
        foreach ($list as $row) {
            $indexToIds[(int) $row['stream_index']][] = (string) $row['id'];
        }
        $this->assertSame([$dupA], $indexToIds[2], 'the (item, index=2) group keeps its lexicographic-min id');
        $this->assertSame([$keepOther], $indexToIds[3]);

        // The key exists with the documented shape...
        $statistics = $db->query(
            'SELECT COLUMN_NAME, SEQ_IN_INDEX, NON_UNIQUE FROM information_schema.STATISTICS '
            . 'WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND INDEX_NAME = ? ORDER BY SEQ_IN_INDEX',
            [$this->scratchDb, 'media_streams', 'uk_media_streams_item_index']
        );
        $statRows = is_array($statistics) ? $statistics : [];
        $this->assertCount(2, $statRows, 'uk_media_streams_item_index must cover exactly two columns');
        $this->assertSame(['media_item_id', 'stream_index'], array_map(static fn (array $r): string => (string) $r['COLUMN_NAME'], $statRows));
        $this->assertSame('0', (string) $statRows[0]['NON_UNIQUE'], 'the added key must be UNIQUE');

        // ...and the retired non-unique single-column index is gone.
        $legacy = $db->query(
            'SELECT COUNT(*) AS cnt FROM information_schema.STATISTICS '
            . 'WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND INDEX_NAME = ?',
            [$this->scratchDb, 'media_streams', 'idx_media_item']
        );
        $legacyFirst = is_array($legacy) ? ($legacy[0] ?? null) : null;
        $this->assertSame(0, (int) (is_array($legacyFirst) ? ($legacyFirst['cnt'] ?? -1) : -1), 'migration 136 retires idx_media_item');

        // The ledger recorded the file.
        $ledger = $db->query("SELECT name FROM schema_migrations WHERE name LIKE '136_%'");
        $names = [];
        foreach (is_array($ledger) ? $ledger : [] as $row) {
            $names[] = (string) ($row['name'] ?? '');
        }
        $this->assertContains(self::MIGRATION, $names, 'the production runner must ledger-record 136 on apply');
    }

    public function test_twin_insert_is_rejected_by_name_after_apply(): void
    {
        $db = $this->requireDb();
        $itemId = $this->seedItem($db, 'Locked Item', ['year' => 2002]);
        $this->runMigration($db, self::MIGRATION);

        $first = $this->uuid();
        $twin = $this->uuid();
        $db->query(
            'INSERT INTO media_streams (id, media_item_id, stream_index, stream_type, codec) VALUES (?, ?, 4, \'subtitle\', \'webvtt\')',
            [$first, $itemId]
        );

        $rejected = null;
        try {
            $db->query(
                'INSERT INTO media_streams (id, media_item_id, stream_index, stream_type, codec) VALUES (?, ?, 4, \'subtitle\', \'ass\')',
                [$twin, $itemId]
            );
        } catch (Throwable $error) {
            $rejected = $error;
        }

        $this->assertNotNull($rejected, 'the fresh UNIQUE must reject a twin (media_item_id, stream_index) insert');
        $message = $rejected->getMessage();
        $this->assertTrue(
            str_contains($message, '1062') && str_contains($message, 'Duplicate entry'),
            'the rejection must be errno 1062, got: ' . $message
        );
        $this->assertStringContainsString(
            'uk_media_streams_item_index',
            $message,
            'the rejection must name the index the repository retry loop was added for'
        );
    }

    public function test_sequential_repository_adds_land_distinct_indexes(): void
    {
        $db = $this->requireDb();
        $itemId = $this->seedItem($db, 'Subtitle Host', ['year' => 2003]);
        $this->runMigration($db, self::MIGRATION);

        $repository = new ItemRepository($db);
        $repository->addExternalSubtitleStream($itemId, ['codec' => 'webvtt', 'language' => 'eng', 'title' => 'English', 'source' => 'external', 'storage_path' => '/subs/eng.vtt']);
        $repository->addExternalSubtitleStream($itemId, ['codec' => 'ass', 'language' => 'spa', 'title' => 'Espanol', 'source' => 'external', 'storage_path' => '/subs/spa.ass']);

        $rows = $db->query('SELECT stream_index FROM media_streams WHERE media_item_id = ? ORDER BY stream_index', [$itemId]);
        $indexes = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $indexes[] = (int) $row['stream_index'];
        }

        $this->assertSame([0, 1], $indexes, 'consecutive repository adds must land distinct indexes (max+1 over the fresh key)');
    }

    public function test_replay_is_a_no_op_via_ledger_and_guards(): void
    {
        $db = $this->requireDb();
        $itemId = $this->seedItem($db, 'Replay Item', ['year' => 2004]);

        $first = $this->runMigration($db, self::MIGRATION);
        $this->assertSame([self::MIGRATION], $first['applied']);

        // Ledger-driven second run: skipped entirely.
        $second = $this->runMigration($db, self::MIGRATION);
        $this->assertSame([], $second['applied'], 'a ledger-recorded replay must apply nothing');
        $this->assertSame(1, $second['skipped_count']);

        // Guard-driven third run: ledger wiped, so the statements themselves
        // replay — each guarded by INFORMATION_SCHEMA, so the ADD sees the key
        // it made and the DROP sees the index it retired. Neither may raise
        // 1060/1061.
        $db->query('DELETE FROM schema_migrations WHERE name = ?', [self::MIGRATION]);
        $third = $this->runMigration($db, self::MIGRATION);
        $this->assertSame([], $third['errors'], 'guard-driven replay must complete without schema errors');

        $statistics = $db->query(
            'SELECT COUNT(DISTINCT INDEX_NAME) AS idx_count FROM information_schema.STATISTICS '
            . 'WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND INDEX_NAME IN (?, ?)',
            [$this->scratchDb, 'media_streams', 'uk_media_streams_item_index', 'idx_media_item']
        );
        $statFirst = is_array($statistics) ? ($statistics[0] ?? null) : null;
        $this->assertSame(
            1,
            (int) (is_array($statFirst) ? ($statFirst['idx_count'] ?? -1) : -1),
            'exactly the unique key survives a full un-ledgered replay'
        );
    }

    public function test_year_sort_index_backs_the_range_filter_plan(): void
    {
        $db = $this->requireDb();
        $libraryId = $this->libraryScope();

        $applied = $this->runMigration($db, '121_media_items_year_sort.sql');
        $this->assertSame([], $applied['errors'], 'migration 121 must apply atop the media_items fixture');

        // Enough spread that the optimizer has a real choice on the range.
        $inserts = [];
        $params = [];
        for ($n = 0; $n < 20; $n++) {
            $inserts[] = '(?, ?, ?, ?)';
            $params[] = $this->uuid();
            $params[] = $libraryId;
            $params[] = 'Year Item ' . $n;
            $params[] = json_encode(['year' => 1980 + $n]);
        }
        $db->query(
            'INSERT INTO media_items (id, library_id, name, metadata_json) VALUES ' . implode(', ', $inserts),
            $params
        );
        $db->query('ANALYZE TABLE media_items');

        // The two-sided shape of this repo's EXPLAIN proofs: the plan must
        // at least offer the composite index for the filter buildFilters now
        // emits, and forced to choose, it must land on it (key_len 6, the
        // CHAR(36) + SMALLINT legs the migration documents).
        $row = $db->row(
            'EXPLAIN SELECT id FROM media_items WHERE library_id = ? AND year_sort >= ? AND year_sort <= ?',
            [$libraryId, 1985, 1995]
        );
        $possibleKeys = (string) (is_array($row) ? ($row['possible_keys'] ?? '') : '');
        $this->assertStringContainsString(
            'idx_media_items_library_year',
            $possibleKeys,
            'the year-range plan must see idx_media_items_library_year, got possible_keys=' . $possibleKeys
        );

        $forced = $db->row(
            'EXPLAIN SELECT id FROM media_items FORCE INDEX (idx_media_items_library_year) WHERE library_id = ? AND year_sort >= ? AND year_sort <= ?',
            [$libraryId, 1985, 1995]
        );
        $this->assertSame(
            'idx_media_items_library_year',
            (string) (is_array($forced) ? ($forced['key'] ?? '') : ''),
            'the composite materialized-year index must serve the range when chosen'
        );
    }

    /**
     * CRITICAL-fix proof (finding phlix-server-library-049 re-review): a
     * caller that already holds a transaction — SeriesMerger's merge loop,
     * whose :322 metadata backfill update() feeds syncGenreRows — must be
     * JOINED, not crashed into. The nested beginTrans() throws on a real
     * connection (the vendor contract PhlixMySQLConnection delegates to);
     * syncGenreRows catches exactly that refusal and lets the CALLER's
     * commit own the result. On the pre-fix code this test fails with the
     * raw PDOException propagating out of update().
     */
    public function test_genre_sync_joins_the_callers_transaction_and_lands_on_its_commit(): void
    {
        $db = $this->requireDb();
        $itemId = $this->seedItem($db, 'Merged Item', ['year' => 2005, 'genres' => ['rock']]);
        $db->query('INSERT INTO media_item_genres (media_item_id, genre) VALUES (?, ?)', [$itemId, 'rock']);

        $this->assertTrue($db->beginTrans(), 'the caller must be able to open its scope');

        // Pin the CI posture too: joining must not provoke the vendor
        // beginTrans() refusal path (whose null-errorInfo probe logs a PHP
        // warning that failOnWarning escalates). Capture warnings locally.
        $warnings = [];
        set_error_handler(
            static function (int $errno, string $message) use (&$warnings): bool {
                if ($errno === E_WARNING) {
                    $warnings[] = $message;
                }
                return true;
            },
            E_WARNING
        );

        try {
            $repository = new ItemRepository($db);
            $repository->update($itemId, ['metadata_json' => ['year' => 2005, 'genres' => ['jazz']]]);
        } finally {
            restore_error_handler();
        }

        $this->assertSame([], $warnings, 'joining the outer transaction must never provoke a vendor warning');

        // Inside the outer scope the joined sync has already replaced the rows.
        $inside = $db->query('SELECT genre FROM media_item_genres WHERE media_item_id = ?', [$itemId]);
        $insideGenres = array_map(static fn (array $r): string => (string) $r['genre'], is_array($inside) ? $inside : []);
        $this->assertSame(['jazz'], $insideGenres, 'the joined sync writes through the caller transaction');

        $this->assertTrue($db->commitTrans(), 'the caller keeps commit authority');

        $after = $db->query('SELECT genre FROM media_item_genres WHERE media_item_id = ?', [$itemId]);
        $afterGenres = array_map(static fn (array $r): string => (string) $r['genre'], is_array($after) ? $after : []);
        $this->assertSame(['jazz'], $afterGenres, 'the genre swap lands through the caller commit');
    }

    /**
     * The other half of the join: a sync that joined an outer scope must NOT
     * have committed anything of its own, so the caller's rollback discards
     * it whole (pre-fix, a self-owning begin/commit here would have left the
     * caller unable to roll the swap back at all).
     */
    public function test_rolled_back_caller_transaction_discards_the_joined_genre_sync(): void
    {
        $db = $this->requireDb();
        $itemId = $this->seedItem($db, 'Reverted Item', ['year' => 2006, 'genres' => ['rock']]);
        $db->query('INSERT INTO media_item_genres (media_item_id, genre) VALUES (?, ?)', [$itemId, 'rock']);

        $this->assertTrue($db->beginTrans());

        $repository = new ItemRepository($db);
        $repository->update($itemId, ['metadata_json' => ['year' => 2006, 'genres' => ['punk']]]);

        $this->assertTrue($db->rollBackTrans(), 'the rollback belongs to the caller and must succeed');

        $rows = $db->query('SELECT genre FROM media_item_genres WHERE media_item_id = ?', [$itemId]);
        $genres = array_map(static fn (array $r): string => (string) $r['genre'], is_array($rows) ? $rows : []);
        $this->assertSame(['rock'], $genres, 'joined (not self-committing) writes vanish with the owner rollback');
    }

    // ------------------------------------------------------------------

    private function requireDb(): Connection
    {
        $this->assertNotNull($this->db, 'scratch connection missing (setUp did not complete)');

        return $this->db;
    }

    /**
     * Apply one real migration file, in its own isolated fix directory,
     * against the scratch database (the 121-test idiom — per-run dirs so a
     * second apply never reads the first one's ledger away).
     */
    private function runMigration(Connection $db, string $basename): array
    {
        static $runs = 0;
        $runs++;

        $fixDir = $this->scratchFixDir('fix-' . basename($basename, '.sql') . '-' . $runs, [$basename]);
        $runner = new MigrationRunner(static fn (): Connection => $db, $fixDir);

        return $runner->run();
    }

    private function seedItem(Connection $db, string $name, array $metadata): string
    {
        // The media_items fixture carries no FK on library_id, so an opaque
        // uuid stands in for the library scope (the plan probe filters on it).
        static $libraryId = null;
        $libraryId ??= $this->uuid();

        $id = $this->uuid();
        $db->query(
            'INSERT INTO media_items (id, library_id, name, metadata_json) VALUES (?, ?, ?, ?)',
            [$id, $libraryId, $name, json_encode($metadata)]
        );

        return $id;
    }

    private function libraryScope(): string
    {
        static $libraryId = null;

        return $libraryId ??= $this->uuid();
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
