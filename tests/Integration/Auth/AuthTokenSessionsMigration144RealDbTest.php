<?php

/**
 * Phlix media server component: Integration tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Integration\Auth;

use Phlix\Common\Database\MigrationRunner;
use Phlix\Tests\Support\Database\UsesScratchDatabase;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

/**
 * S-server-auth-17 (phlix-server-auth-020): real-MySQL proof for migration
 * 144 — the covering sort index behind `listActiveSessions()`.
 *
 * The device-list query (`WHERE user_id = ? AND status = 'active' ORDER BY
 * last_used_at DESC LIMIT 200`) previously rode `idx_ats_user_status` and then
 * FILESORTED every selected row on `last_used_at`: the D-1a live-read posture
 * runs this query on each session list request, and the MAX_LISTED_SESSIONS
 * bound caps the OUTPUT, not the sort work. `idx_ats_user_status_last
 * (user_id, status, last_used_at)` lets the scan read the already-ordered
 * tail directly — EXPLAIN for a warm three-column equality prefix walks the
 * index instead of materialising a sort buffer (recorded here as the
 * acceptance note; the STATISTICS shape is what this test can pin).
 *
 * Legs: fresh apply lands the index with the exact column order and records
 * the ledger row; a ledger REPLAY is a no-op; the guard is proven load-bearing
 * by deleting the ledger row and re-applying straight onto the existing index
 * — with the INFORMATION_SCHEMA guard absent that second ALTER would die with
 * error 1061 and the runner would report it. ADD-ONLY is also pinned: both
 * 127-era indexes survive (the FK-support lesson from 136).
 */
final class AuthTokenSessionsMigration144RealDbTest extends TestCase
{
    use UsesScratchDatabase;

    private int $migrationRuns = 0;

    private const MIGRATION_144 = '144_auth_token_sessions_sort_index.sql';

    /**
     * The 127-era table shape WITHOUT the users foreign key — the fixture
     * proves the INDEX migration, and a self-contained table lets it run in
     * any apply order (the FK parent would drag the whole users schema in).
     */
    private const FIXTURE_DDL = [
        'auth_token_sessions' => "CREATE TABLE auth_token_sessions (
            id CHAR(36) NOT NULL PRIMARY KEY,
            user_id CHAR(36) NOT NULL,
            status ENUM('active', 'revoked') NOT NULL DEFAULT 'active',
            revoke_reason VARCHAR(64) NULL,
            device_type VARCHAR(50) NULL,
            device_name VARCHAR(255) NULL,
            created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            last_used_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
            revoked_at TIMESTAMP NULL DEFAULT NULL,
            INDEX idx_ats_user (user_id),
            INDEX idx_ats_user_status (user_id, status)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci",
    ];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->openScratchDatabase(
            'skipping the migration-144 covering-index proof. Runs in CI.',
            'srvaut17'
        );

        $db = $this->requireDb();
        foreach (self::FIXTURE_DDL as $ddl) {
            $db->query($ddl);
        }
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->cleanupScratchDatabase();

        parent::tearDown();
    }

    public function test_fresh_apply_lands_the_covering_index_in_column_order(): void
    {
        $db = $this->requireDb();

        $result = $this->runMigrationFile(self::MIGRATION_144);
        self::assertSame([], $result['errors'], 'migration 144 must apply clean onto the 127 shape');

        $rows = $db->query(
            'SELECT COLUMN_NAME FROM INFORMATION_SCHEMA.STATISTICS'
            . " WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'auth_token_sessions'"
            . " AND INDEX_NAME = 'idx_ats_user_status_last' ORDER BY SEQ_IN_INDEX",
            [$this->scratchDb]
        );
        $columns = array_map(static fn (array $r): string => (string) $r['COLUMN_NAME'], $rows);
        self::assertSame(
            ['user_id', 'status', 'last_used_at'],
            $columns,
            'the covering shape IS the contract: equality prefix then the sort column'
        );

        $ledger = $db->query(
            'SELECT name FROM schema_migrations WHERE name LIKE ?',
            ['144_auth_token_sessions_sort_index%']
        );
        self::assertCount(1, $ledger, 'exactly one ledger row for 144');
    }

    public function test_ledger_replay_is_a_no_op(): void
    {
        $db = $this->requireDb();

        self::assertSame([], $this->runMigrationFile(self::MIGRATION_144)['errors']);

        $result = $this->runMigrationFile(self::MIGRATION_144);
        self::assertSame([], $result['errors']);
        self::assertSame([], $result['applied'], 'the ledger must skip 144 on replay');
        self::assertSame(1, $result['skipped_count']);
    }

    public function test_the_guard_is_load_bearing_replay_without_the_ledger_row_still_no_ops(): void
    {
        $db = $this->requireDb();

        self::assertSame([], $this->runMigrationFile(self::MIGRATION_144)['errors']);

        // Erase the ledger row: the runner re-ATTEMPTS the file. The
        // INFORMATION_SCHEMA guard must turn that into a no-op; without it the
        // second ALTER dies with 1061 (duplicate key name) and the runner
        // reports the error — the shape migration 136 follows for the same
        // halfway-replay reason.
        $db->query("DELETE FROM schema_migrations WHERE name LIKE '144_auth_token_sessions_sort_index%'");

        $result = $this->runMigrationFile(self::MIGRATION_144);
        self::assertSame([], $result['errors'], 'the guarded ALTER must tolerate the existing index');

        $rows = $db->query(
            'SELECT DISTINCT INDEX_NAME FROM INFORMATION_SCHEMA.STATISTICS'
            . " WHERE TABLE_SCHEMA = ? AND TABLE_NAME = 'auth_token_sessions' ORDER BY INDEX_NAME",
            [$this->scratchDb]
        );
        $indexes = array_map(static fn (array $r): string => (string) $r['INDEX_NAME'], $rows);
        self::assertSame(
            ['idx_ats_user', 'idx_ats_user_status', 'idx_ats_user_status_last', 'PRIMARY'],
            $indexes,
            'ADD-ONLY: both 127-era indexes survive and no duplicate was created'
        );
    }

    /**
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
        self::assertNotNull($this->db, 'scratch connection missing (setUp did not complete)');

        return $this->db;
    }
}
