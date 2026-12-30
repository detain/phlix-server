<?php

/**
 * Phlix media server component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Integration\Collections;

use Phlix\Auth\UserRepository;
use Phlix\Collections\CollectionRepository;
use Phlix\Common\Database\MigrationRunner;
use Phlix\Tests\Support\Database\UsesScratchDatabase;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

/**
 * Collections ghosting on user deletion — real-MySQL proof that
 * {@see UserRepository::delete()} releases the deleted user's collection
 * ownership (created_by = NULL) in the same flow that removes the row.
 *
 * ## The ghost the fix kills
 *
 * Migration 112 deliberately ships `collections.created_by` WITHOUT a foreign
 * key ("rows must survive user deletion"), and the member read predicate is
 * `created_by = ? OR created_by IS NULL`. A physical user delete that leaves
 * the stamp dangling therefore hides the rows from EVERY member — not just the
 * dead owner — while they still occupy the table: unreachable ghosts. NULLing
 * the stamp on delete moves the rows onto the documented shared-owner policy
 * (visible to all authenticated users, writable only by active admins).
 *
 * ## Why real MySQL is the venue (S345 rule 2 — the real artefact)
 *
 * The observable is the survival and re-visibility of real rows through the
 * real read paths (CollectionRepository's visibility predicates) after a real
 * DELETE. A mocked Connection accepts every statement and models none of the
 * column state, so only a live schema built from the production migration
 * files proves the predicate outcomes.
 *
 * SAFETY: every proof runs in a throwaway `phlix_sp26_*` DATABASE built from
 * the REAL migration 005 + 112 through the production MigrationRunner (the
 * 112 test's pattern) — never against the shared `phlix_test` tables.
 * tearDown drops the scratch DB.
 */
final class CollectionsGhostingOnUserDeleteRealDbTest extends TestCase
{
    use UsesScratchDatabase;

    private const MIGRATION_005 = '005_collections.sql';

    private const MIGRATION_112 = '112_collections_created_by.sql';

    /**
     * The exact `users` subset the delete flow and ownership reads touch.
     * Mirrors the 112 test: re-running the full users lineage here would test
     * THEIR shape, not the delete-time ownership release.
     */
    private const USERS_FIXTURE_DDL =
        "CREATE TABLE users ("
        . " id CHAR(36) PRIMARY KEY,"
        . " is_admin TINYINT(1) NOT NULL DEFAULT 0,"
        . " status ENUM('pending', 'active', 'disabled') NOT NULL DEFAULT 'active',"
        . " created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP"
        . ") ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci";

    /**
     * Fix-dir label uniquifier for in-test migration calls (per-test instance).
     */
    private int $migrationRuns = 0;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        // H-08: gate + scratch create share UsesScratchDatabase (S126 law:
        // skip on genuine absence, LOUD on reachable-but-unusable).
        $this->openScratchDatabase(
            'skipping the collections ghosting-on-delete proof. Runs in CI.',
            'sp26'
        );

        $this->db->query(self::USERS_FIXTURE_DDL);

        // Real ownership schema first: production 005, then production 112
        // (no rows exist yet, so the backfill is a no-op and every stamp
        // below is one the CREATE flow would have written post-migration).
        $this->assertSame([], $this->runMigrationFile(self::MIGRATION_005)['errors']);
        $this->assertSame([], $this->runMigrationFile(self::MIGRATION_112)['errors']);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->cleanupScratchDatabase();

        parent::tearDown();
    }

    public function testDeletingAnOwnerReleasesTheirCollectionsInsteadOfGhostingThem(): void
    {
        $db = $this->requireDb();
        $this->seedUser('u-admin', is_admin: true, status: 'active');
        $this->seedUser('u-owner', is_admin: false, status: 'active');
        $this->seedUser('u-viewer', is_admin: false, status: 'active');

        // Post-112 production shape: the create flow stamps created_by.
        $this->seedCollection('col-owned', 'Owned List', 'u-owner');
        $this->seedCollection('col-viewers', "Viewer's List", 'u-viewer');

        (new UserRepository($db))->delete('u-owner');

        // The user row is gone...
        $users = $db->query('SELECT COUNT(*) AS n FROM users WHERE id = ?', ['u-owner']);
        $this->assertIsArray($users);
        $this->assertSame(0, (int) $users[0]['n'], 'the physical delete must still happen');

        // ...the collections survive (migration 112's rows-must-outlive design)
        // with the dead stamp released and the live stamp untouched.
        $rows = $db->query('SELECT id, created_by FROM collections ORDER BY id');
        $this->assertIsArray($rows);
        $stamps = [];
        foreach ($rows as $row) {
            $stamps[(string) $row['id']] = $row['created_by'];
        }
        $this->assertSame(
            ['col-owned' => null, 'col-viewers' => 'u-viewer'],
            $stamps,
            'owned rows move to the shared NULL policy; other owners are never touched'
        );

        // The ghost predicate: nothing may keep pointing at the deleted id.
        $ghosts = $db->query('SELECT COUNT(*) AS n FROM collections WHERE created_by = ?', ['u-owner']);
        $this->assertIsArray($ghosts);
        $this->assertSame(0, (int) $ghosts[0]['n'], 'no row may dangle at a deleted user id');

        // Real read paths: the released rows are visible to an unrelated
        // member (the whole point — a ghost was invisible to everyone),
        // library-scoped and globally, and admins still see them unscoped.
        $repo = new CollectionRepository($db);

        $viewerGlobal = array_map(
            static fn ($collection): string => $collection->id,
            $repo->findAllVisibleTo('u-viewer')
        );
        $this->assertContains(
            'col-owned',
            $viewerGlobal,
            'released rows list for every member, not just the dead owner'
        );
        $this->assertContains('col-viewers', $viewerGlobal, "the member's own rows stay visible");

        $viewerScoped = array_map(
            static fn ($collection): string => $collection->id,
            $repo->findVisibleByLibraryId('lib-1', 'u-viewer')
        );
        $this->assertContains('col-owned', $viewerScoped, 'library-scoped visibility honors the NULL policy too');

        $adminAll = array_map(
            static fn ($collection): string => $collection->id,
            $repo->findAll()
        );
        $this->assertContains('col-owned', $adminAll, 'admin unscoped listing sees the surviving rows');
    }

    public function testDeletingAUserWithoutCollectionsReleasesNothingAndChangesNothing(): void
    {
        $db = $this->requireDb();
        $this->seedUser('u-admin', is_admin: true, status: 'active');
        $this->seedUser('u-loner', is_admin: false, status: 'active');
        $this->seedCollection('col-admin', 'Admin List', 'u-admin');

        (new UserRepository($db))->delete('u-loner');

        // Zero-match release: the live stamp of another user must be intact.
        $rows = $db->query('SELECT id, created_by FROM collections ORDER BY id');
        $this->assertIsArray($rows);
        $this->assertCount(1, $rows);
        $this->assertSame('u-admin', $rows[0]['created_by'], 'the release must be scoped to the deleted id');

        $users = $db->query('SELECT COUNT(*) AS n FROM users WHERE id = ?', ['u-loner']);
        $this->assertIsArray($users);
        $this->assertSame(0, (int) $users[0]['n'], 'the user delete itself is unaffected');
    }

    // -----------------------------------------------------------------
    // Harness
    // -----------------------------------------------------------------

    private function requireDb(): Connection
    {
        $this->assertNotNull($this->db);
        return $this->db;
    }

    /**
     * Run ONE real migration file through the production runner over a
     * single-file fixDir (mirrors the 112 test's scratch-DB isolation).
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

    private function seedUser(string $id, bool $is_admin, string $status): void
    {
        $db = $this->requireDb();
        $db->query(
            'INSERT INTO users (id, is_admin, status) VALUES (?, ?, ?)',
            [$id, $is_admin ? 1 : 0, $status]
        );
    }

    private function seedCollection(string $id, string $name, string $createdBy): void
    {
        $db = $this->requireDb();
        // created_at/updated_at are DATETIME NOT NULL with no default in 005;
        // the post-112 repository INSERT also stamps created_by.
        $db->query(
            'INSERT INTO collections (id, name, library_id, smart_playlist_id, parent_id, sort_order,'
            . " created_at, updated_at, created_by) VALUES (?, ?, 'lib-1', NULL, NULL, 0,"
            . " '2020-01-01 00:00:00', '2020-01-01 00:00:00', ?)",
            [$id, $name, $createdBy]
        );
    }
}
