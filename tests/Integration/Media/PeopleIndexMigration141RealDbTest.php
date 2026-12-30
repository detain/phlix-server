<?php

/**
 * Phlix media server component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Integration\Media;

use Phlix\Common\Database\MigrationRunner;
use Phlix\Tests\Support\Database\UsesScratchDatabase;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

/**
 * S-server-once-34 (finding phlix-server-once-008) — real-MySQL proof that
 * migration 141 creates the derived `media_item_people` cast index and that
 * its JSON_TABLE backfill materialises exactly the (person_key, name) rows the
 * PHP write path derives from the same `metadata_json.$.cast` blobs — then
 * that a replay (ledger AND unguarded) is a no-op, the FK delivers CASCADE on
 * a real parent delete, and new orphans are rejected.
 *
 * ## Why real MySQL is the only venue (S345 rule 2 — the real artefact)
 *
 * JSON_TABLE evaluation, the LOWER(SHA1(...)) key parity against PHP sha1(),
 * the INFORMATION_SCHEMA shape of the named CASCADE edge, and the ledger
 * over THIS file are live-server properties. A mocked Connection accepts
 * everything and models none of it. The write path itself (create()/update()
 * sync) is pinned separately in tests/Unit/Media/Library/ItemRepositoryTest.php
 * against recorded SQL — this file owns the SCHEMA + BACKFILL half.
 *
 * SAFETY: every proof runs in a throwaway `phlix_srvonc34_*` DATABASE (the
 * 121/122/129 pattern) against a fixture table carrying the real media_items
 * columns the backfill reads (id + metadata_json) plus the name/sort_title
 * pair the listing ORDER BY needs — never the shared tables. tearDown drops
 * the scratch DB.
 */
final class PeopleIndexMigration141RealDbTest extends TestCase
{
    use UsesScratchDatabase;

    /** Fix-dir label uniquifier for in-test replay calls (per-test instance). */
    private int $migrationRuns = 0;

    private const MIGRATION_141 = '141_media_item_people_join_table.sql';

    /** Cast entry fixtures — the same shapes the unit tests derive keys from. */
    private const BOB_PATH = '/m/xyz.jpg';

    private const DEE_PATH = '/m/dee.jpg';

    private const FIXTURE_DDL = [
        // media_items shape (migration 002 lineage) trimmed to the columns the
        // backfill SELECT and the listing ORDER BY touch; the FK target is the
        // id PK, which the real table also carries.
        'media_items' =>
            "CREATE TABLE media_items ("
            . " id CHAR(36) PRIMARY KEY,"
            . " name VARCHAR(255) NOT NULL DEFAULT '',"
            . " sort_title VARCHAR(255) NULL,"
            . " metadata_json JSON NULL"
            . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        // S126 gate + scratch create/naming live in UsesScratchDatabase
        // (H-08): skip on genuine absence, LOUD on reachable-but-unusable.
        $this->openScratchDatabase('skipping the migration-141 people-index proof. Runs in CI.', 'srvonc34');

        foreach (self::FIXTURE_DDL as $ddl) {
            $this->db->query($ddl);
        }
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->cleanupScratchDatabase();

        parent::tearDown();
    }

    public function testAppliesSchemaWithNamedIndexAndCascadeEdge(): void
    {
        $this->assertSame([], $this->runMigrationFile(self::MIGRATION_141)['errors']);

        $db = $this->requireDb();

        $table = (array) $db->query(
            'SELECT TABLE_NAME FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
            [$this->scratchDb, 'media_item_people']
        );
        $this->assertSame([['TABLE_NAME' => 'media_item_people']], $table, 'the derived index table must exist');

        $index = (array) $db->query(
            'SELECT INDEX_NAME, COLUMN_NAME FROM INFORMATION_SCHEMA.STATISTICS'
            . ' WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND INDEX_NAME = ?',
            [$this->scratchDb, 'media_item_people', 'idx_media_item_people_person_key']
        );
        $this->assertSame(
            [['INDEX_NAME' => 'idx_media_item_people_person_key', 'COLUMN_NAME' => 'person_key']],
            $index,
            'the filmography lookup must ride its named B-tree index'
        );

        $constraints = (array) $db->query(
            'SELECT k.CONSTRAINT_NAME, k.TABLE_NAME, k.DELETE_RULE'
            . ' FROM INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS k'
            . ' WHERE k.CONSTRAINT_SCHEMA = ? ORDER BY k.CONSTRAINT_NAME',
            [$this->scratchDb]
        );
        $this->assertSame([
            'fk_media_item_people_media_item_id@media_item_people:CASCADE',
        ], array_map(
            static fn (array $r): string => $r['CONSTRAINT_NAME'] . '@'
                . $r['TABLE_NAME'] . ':' . $r['DELETE_RULE'],
            $constraints
        ), 'exactly the one named CASCADE edge — the 122 no-implicit-name law');

        $ledger = (array) $db->query(
            'SELECT name FROM schema_migrations WHERE name LIKE ?',
            ['141_media_item_people_join_table%']
        );
        $this->assertCount(1, $ledger, 'the ledger must record THIS file (S114 pattern)');
    }

    public function testBackfillDerivesExactlyThePersonKeyGrammarFromSeededBlobs(): void
    {
        $this->seedCastItems();
        $this->assertSame([], $this->runMigrationFile(self::MIGRATION_141)['errors']);

        $db = $this->requireDb();
        $rows = (array) $db->query(
            'SELECT media_item_id, person_key, name FROM media_item_people ORDER BY media_item_id, person_key'
        );

        // The full expected row set, keys computed PHP-side: this is the
        // SQL CASE (digits<=12 verbatim / LOWER(SHA1(profile_path)) /
        // LOWER(SHA1(CONCAT('name:', TRIM(name))))) pinned against sha1().
        $bob = sha1(self::BOB_PATH);
        $expected = [
            ['M1', '0012', 'Eric'],
            ['M1', '228', 'Alice'],
            ['M1', sha1('name:Bad'), 'Bad'],
            ['M1', sha1('name:Carol'), 'Carol'],
            ['M1', $bob, 'Bob'],
            ['M1', sha1(self::DEE_PATH), 'Dee'],
            ['M2', '7', 'Faye'],
            ['M2', $bob, 'Bob'],
        ];
        usort($expected, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        $actual = array_map(
            static fn (array $r): array => [$r['media_item_id'], $r['person_key'], $r['name']],
            $rows
        );

        $this->assertSame(
            $expected,
            $actual,
            'backfill must index exactly the cast rows with the PHP-identical key grammar — '
            . 'crew, non-array entries, blank names and the duplicate spelling are all absent by design'
        );
    }

    public function testReplayIsANoOpLedgerAndUnguarded(): void
    {
        $db = $this->requireDb();
        // Seed BEFORE the apply (same posture as the backfill-grammar test):
        // the replay must have REAL derived rows to preserve — an empty table
        // would make the byte-identity and no-duplication proofs vacuous.
        $this->seedCastItems();
        $this->assertSame([], $this->runMigrationFile(self::MIGRATION_141)['errors']);

        // Ledger skip.
        $second = $this->runMigrationFile(self::MIGRATION_141);
        $this->assertSame([], $second['errors']);
        $this->assertSame([], $second['applied']);
        $this->assertSame(1, $second['skipped_count']);

        // The file's OWN guards: strip the ledger row, replay must still no-op
        // (CREATE TABLE IF NOT EXISTS + INSERT IGNORE over the PK), re-deriving
        // byte-identical rows from the seeded blobs.
        $before = (array) $db->query(
            'SELECT media_item_id, person_key, name FROM media_item_people ORDER BY media_item_id, person_key'
        );
        $this->assertNotCount(0, $before, 'the apply under test must have backfilled rows');

        $db->query('DELETE FROM schema_migrations WHERE name LIKE ?', ['141_media_item_people_join_table%']);
        $third = $this->runMigrationFile(self::MIGRATION_141);
        $this->assertSame([], $third['errors'], 'unguarded replay must no-op via CREATE-IF-NOT-EXISTS + INSERT IGNORE');

        $after = (array) $db->query(
            'SELECT media_item_id, person_key, name FROM media_item_people ORDER BY media_item_id, person_key'
        );
        $this->assertSame($before, $after, 'replay must neither duplicate nor drop any derived row');

        $this->assertCount(
            1,
            (array) $db->query(
                'SELECT CONSTRAINT_NAME FROM INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS'
                . ' WHERE CONSTRAINT_SCHEMA = ?',
                [$this->scratchDb]
            ),
            'replay must neither duplicate nor drop the CASCADE edge'
        );
    }

    public function testParentDeleteCascadesAndNewOrphansAreRejected(): void
    {
        $db = $this->requireDb();
        $this->assertSame([], $this->runMigrationFile(self::MIGRATION_141)['errors']);

        // Clean schema seeded AFTER apply (the apply above ran against empty
        // fixtures): live rows only, so the seeds respect the key.
        $db->query("INSERT INTO media_items (id, name) VALUES ('M1','live item'),('M2','other item')");
        $db->query(
            "INSERT INTO media_item_people (media_item_id, person_key, name) VALUES"
            . " ('M1','228','Alice'),('M2','228','Alice'),('M1','0012','Eric')"
        );

        // New orphans are refused outright (pre-migration nothing constrained
        // the pair at all).
        try {
            $db->query("INSERT INTO media_item_people (media_item_id, person_key, name) VALUES ('M-GHOST','9','Boo')");
            $this->fail('the media_item_people media_item_id key must reject a dangling child row');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('foreign key constraint fails', $e->getMessage());
        }

        // The real contract: one parent DELETE takes the item's cast rows with
        // it — and ONLY its own rows.
        $db->query("DELETE FROM media_items WHERE id = 'M1'");

        $this->assertSame(
            [['media_item_id' => 'M2', 'person_key' => '228']],
            (array) $db->query('SELECT media_item_id, person_key FROM media_item_people ORDER BY media_item_id, person_key'),
            'the CASCADE emptied M1 rows; the same person under M2 survives untouched'
        );
    }

    /**
     * Seed items exercising every CASE branch plus the exclusions:
     * digit-id verbatim, zero-padded STRING digit id, profile sha1, name-salt
     * with a trailing space to prove TRIM parity, a 13-digit id that must fall
     * to the profile branch, a duplicate spelling that the PK collapses, and
     * the crew / scalar-cast / blank-name / nameless garbage that never
     * indexes. M3 proves a cast-less item contributes zero rows.
     */
    private function seedCastItems(): void
    {
        $db = $this->requireDb();

        $m1 = json_encode([
            'cast' => [
                ['name' => 'Alice', 'id' => 228],
                ['name' => 'Alice Duplicate', 'id' => '228'],
                ['name' => 'Bob', 'profile_path' => self::BOB_PATH],
                ['name' => 'Carol '],
                ['name' => 'Dee', 'id' => 1234567890123, 'profile_path' => self::DEE_PATH],
                ['name' => 'Eric', 'id' => '0012'],
                ['name' => 'Bad'],
                ['name' => '   '],
                ['profile_path' => '/p.jpg'],
                'not-an-array',
            ],
            'crew' => [['name' => 'Zed', 'job' => 'Director']],
        ], JSON_THROW_ON_ERROR);

        $m2 = json_encode([
            'cast' => [
                ['name' => 'Faye', 'id' => 7],
                ['name' => 'Bob', 'profile_path' => self::BOB_PATH],
            ],
        ], JSON_THROW_ON_ERROR);

        $m3 = json_encode([
            'cast' => 'scalar, not an array',
            'crew' => [['name' => 'Gus', 'job' => 'Writer']],
        ], JSON_THROW_ON_ERROR);

        $db->query(
            'INSERT INTO media_items (id, name, metadata_json) VALUES (?,?,?),(?,?,?),(?,?,?)',
            ['M1', 'Cast Movie', $m1, 'M2', 'Second Movie', $m2, 'M3', 'Crew Only', $m3]
        );
    }

    /**
     * Run ONE real migration file through the production runner over a
     * single-file fixDir (the 121/122/129 test's scratch-DB isolation
     * pattern). The dir lives in the trait's registered set (H-08); the
     * per-instance counter keeps replay calls' labels distinct, matching the
     * fresh-random-dir-per-call semantics.
     *
     * @return array{
     *     applied: list<string>,
     *     notes: list<array{message: string, statement: string|null}>,
     *     errors: list<string>,
     *     skipped_count: int
     *}
     */
    private function runMigrationFile(string $basename): array
    {
        $this->migrationRuns++;
        $fixDir = $this->scratchFixDir('fix-' . $basename . '-' . $this->migrationRuns, [$basename]);

        $db = $this->requireDb();
        $runner = new MigrationRunner(static fn (): Connection => $db, $fixDir);

        return $runner->run();
    }

    private function requireDb(): Connection
    {
        $this->assertNotNull($this->db, 'scratch connection missing (setUp did not complete)');

        return $this->db;
    }
}
