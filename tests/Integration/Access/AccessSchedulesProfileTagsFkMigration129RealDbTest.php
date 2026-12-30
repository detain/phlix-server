<?php

/**
 * Phlix media server component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Integration\Access;

use Phlix\Auth\UserProfileManager;
use Phlix\Common\Database\MigrationRunner;
use Phlix\Tests\Support\Database\UsesScratchDatabase;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

/**
 * finding phlix-server-auth-012 — real-MySQL proof that migration 129 prunes
 * the dangling access_schedules / profile_tags edges and replaces the
 * index-only promises with two explicit, named, CASCADE foreign keys — then
 * that UserProfileManager::delete()'s single parent DELETE delivers the whole
 * contract, that new orphans are rejected, and that a replay (ledger AND
 * unguarded) is a no-op without 1826.
 *
 * ## Why real MySQL is the only venue (S345 rule 2 — the real artefact)
 *
 * Prune ordering, the 1452 the constraint check would raise if any orphan
 * survived, the INFORMATION_SCHEMA guards, CASCADE delivery on real deletes
 * and the ledger over THIS file are live-server properties. A mocked
 * Connection accepts everything and models none of it.
 *
 * SAFETY: every proof runs in a throwaway `phlix_srvaut18_*` DATABASE (the
 * 121/122 pattern) against fixture tables carrying the 061/062 real shapes —
 * never the shared tables. tearDown drops the scratch DB.
 */
final class AccessSchedulesProfileTagsFkMigration129RealDbTest extends TestCase
{
    use UsesScratchDatabase;

    /** Fix-dir label uniquifier for in-test replay calls (per-test instance). */
    private int $migrationRuns = 0;

    private const MIGRATION_129 = '129_access_schedules_profile_tags_fk.sql';

    private const FIXTURE_DDL = [
        // Migration 002 shape minus its `users` edge — the grandparent is
        // irrelevant to the profile-child proof this file makes.
        'user_profiles' =>
            "CREATE TABLE user_profiles ("
            . " id CHAR(36) PRIMARY KEY,"
            . " user_id CHAR(36) NOT NULL,"
            . " name VARCHAR(100) NOT NULL,"
            . " avatar_url VARCHAR(500),"
            . " is_active BOOLEAN DEFAULT FALSE,"
            . " is_admin BOOLEAN DEFAULT FALSE,"
            . " created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP,"
            . " updated_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,"
            . " INDEX idx_user (user_id),"
            . " INDEX idx_active (is_active)"
            . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        // Migration 061 verbatim in shape (post-120 collation) — including the
        // ABSENT foreign key this migration exists to add.
        'access_schedules' =>
            "CREATE TABLE access_schedules ("
            . " id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,"
            . " profile_id CHAR(36) NOT NULL,"
            . " name VARCHAR(100) NOT NULL,"
            . " start_time TIME NOT NULL,"
            . " end_time TIME NOT NULL,"
            . " days_of_week SET('mon','tue','wed','thu','fri','sat','sun') NOT NULL,"
            . " is_active BOOLEAN NOT NULL DEFAULT TRUE,"
            . " created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,"
            . " updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,"
            . " INDEX idx_profile (profile_id)"
            . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
        // Migration 062 verbatim in shape (post-120 collation) — FK absent.
        'profile_tags' =>
            "CREATE TABLE profile_tags ("
            . " id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,"
            . " profile_id CHAR(36) NOT NULL,"
            . " tag VARCHAR(100) NOT NULL,"
            . " tag_type ENUM('blocked','allowed') NOT NULL,"
            . " created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,"
            . " UNIQUE KEY uk_profile_tag (profile_id, tag, tag_type),"
            . " INDEX idx_profile_type (profile_id, tag_type)"
            . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        // S126 gate + scratch create/naming live in UsesScratchDatabase
        // (H-08): skip on genuine absence, LOUD on reachable-but-unusable.
        $this->openScratchDatabase('skipping the migration-129 profile-FK proof. Runs in CI.', 'srvaut18');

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

    public function testPrunesEveryDanglingEdgeThenConstrainsBoth(): void
    {
        $db = $this->requireDb();
        $this->seedWithOrphans();

        $result = $this->runMigrationFile(self::MIGRATION_129);
        $this->assertSame(
            [],
            $result['errors'],
            'prune must converge BEFORE the ADDs — a surviving orphan would fail the'
            . ' constraint build 1452 on the very edge seeded dangling'
        );

        $this->assertSame(
            [['profile_id' => 'P1']],
            (array) $db->query('SELECT profile_id FROM access_schedules'),
            'only the schedule whose profile exists survives'
        );
        $this->assertSame(
            [['profile_id' => 'P1', 'tag' => 'horror'], ['profile_id' => 'P1', 'tag' => 'docs']],
            (array) $db->query('SELECT profile_id, tag FROM profile_tags ORDER BY id'),
            'both live tags survive; the ghost-profile tag is gone'
        );

        $constraints = (array) $db->query(
            'SELECT k.CONSTRAINT_NAME, k.TABLE_NAME, k.DELETE_RULE'
            . ' FROM INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS k'
            . ' WHERE k.CONSTRAINT_SCHEMA = ? ORDER BY k.CONSTRAINT_NAME',
            [$this->scratchDb]
        );
        $this->assertSame([
            'fk_access_schedules_profile@access_schedules:CASCADE',
            'fk_profile_tags_profile@profile_tags:CASCADE',
        ], array_map(
            static fn (array $r): string => $r['CONSTRAINT_NAME'] . '@'
                . $r['TABLE_NAME'] . ':' . $r['DELETE_RULE'],
            $constraints
        ), 'exactly the two named CASCADE edges — the 122 no-implicit-name law');

        $ledger = (array) $db->query(
            'SELECT name FROM schema_migrations WHERE name LIKE ?',
            ['129_access_schedules_profile_tags_fk%']
        );
        $this->assertCount(1, $ledger, 'the ledger must record THIS file (S114 pattern)');
    }

    public function testManagerDeleteCascadesBothTablesAndRejectsNewOrphans(): void
    {
        $db = $this->requireDb();
        $this->assertSame([], $this->runMigrationFile(self::MIGRATION_129)['errors']);

        // Clean schema seeded AFTER apply (the apply above ran against empty
        // fixtures): live rows only, so the seeds themselves respect the keys.
        $db->query("INSERT INTO user_profiles (id, user_id, name) VALUES ('P1','U1','live profile')");
        $db->query(
            "INSERT INTO access_schedules (profile_id, name, start_time, end_time, days_of_week) VALUES"
            . " ('P1','weekday','18:00:00','22:00:00','mon,tue')"
        );
        $db->query(
            "INSERT INTO profile_tags (profile_id, tag, tag_type) VALUES"
            . " ('P1','horror','blocked'),('P1','docs','allowed')"
        );

        // New orphans are refused outright (pre-migration they were accepted).
        try {
            $db->query(
                "INSERT INTO access_schedules (profile_id, name, start_time, end_time, days_of_week)"
                . " VALUES ('P-GHOST','x','00:00:00','01:00:00','wed')"
            );
            $this->fail('the access_schedules profile_id key must reject a dangling child row');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('foreign key constraint fails', $e->getMessage());
        }
        try {
            $db->query(
                "INSERT INTO profile_tags (profile_id, tag, tag_type) VALUES ('P-GHOST','x','blocked')"
            );
            $this->fail('the profile_tags profile_id key must reject a dangling child row');
        } catch (\PDOException $e) {
            $this->assertStringContainsString('foreign key constraint fails', $e->getMessage());
        }

        // The real contract: UserProfileManager::delete() issues exactly ONE
        // parent DELETE — the schema must take both child tables with it.
        (new UserProfileManager($db))->delete('P1');

        $this->assertSame(
            [],
            (array) $db->query('SELECT id FROM user_profiles'),
            'the parent row itself is gone'
        );
        $this->assertSame(
            [],
            (array) $db->query('SELECT id FROM access_schedules'),
            'the CASCADE emptied access_schedules — zero orphans remain'
        );
        $this->assertSame(
            [],
            (array) $db->query('SELECT id FROM profile_tags'),
            'the CASCADE emptied profile_tags — zero orphans remain'
        );
    }

    public function testReplayIsANoOpLedgerAndUnguarded(): void
    {
        $db = $this->requireDb();
        $this->seedWithOrphans();
        $this->assertSame([], $this->runMigrationFile(self::MIGRATION_129)['errors']);

        // Ledger skip.
        $second = $this->runMigrationFile(self::MIGRATION_129);
        $this->assertSame([], $second['errors']);
        $this->assertSame([], $second['applied']);
        $this->assertSame(1, $second['skipped_count']);

        // The file's OWN guards: strip the ledger row, replay must still no-op
        // (INFORMATION_SCHEMA constraint-count guards → SELECT 1; the prunes
        // delete nothing), and must never eat 1826 (duplicate key name).
        $db->query('DELETE FROM schema_migrations WHERE name LIKE ?', ['129_access_schedules_profile_tags_fk%']);
        $third = $this->runMigrationFile(self::MIGRATION_129);
        $this->assertSame([], $third['errors'], 'unguarded-schema replay must no-op via the TABLE_CONSTRAINTS guards');
        $this->assertCount(
            2,
            (array) $db->query(
                'SELECT CONSTRAINT_NAME FROM INFORMATION_SCHEMA.REFERENTIAL_CONSTRAINTS'
                . ' WHERE CONSTRAINT_SCHEMA = ?',
                [$this->scratchDb]
            ),
            'replay must neither duplicate nor drop any edge'
        );

        // Pruned state is undisturbed.
        $this->assertSame(
            [['profile_id' => 'P1']],
            (array) $db->query('SELECT profile_id FROM access_schedules')
        );
    }

    /**
     * One row per edge class the migration touches: a live profile with its
     * schedule and two tags, plus one ghost-profile schedule and one
     * ghost-profile tag — the dangling rows the prune passes must delete
     * BEFORE the constraint build could fail 1452 on them.
     */
    private function seedWithOrphans(): void
    {
        $db = $this->requireDb();
        $db->query("INSERT INTO user_profiles (id, user_id, name) VALUES ('P1','U1','live profile')");
        $db->query(
            "INSERT INTO access_schedules (profile_id, name, start_time, end_time, days_of_week) VALUES"
            . " ('P1','weekday','18:00:00','22:00:00','mon,tue'),"
            . " ('P-GHOST','orphan','00:00:00','23:59:59','sun')"
        );
        $db->query(
            "INSERT INTO profile_tags (profile_id, tag, tag_type) VALUES"
            . " ('P1','horror','blocked'),"
            . " ('P1','docs','allowed'),"
            . " ('P-GHOST','stale','blocked')"
        );
    }

    /**
     * Run ONE real migration file through the production runner over a
     * single-file fixDir (the 121/122 test's scratch-DB isolation pattern).
     * The dir lives in the trait's registered set (H-08); the per-instance
     * counter keeps replay calls' labels distinct, matching the old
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
