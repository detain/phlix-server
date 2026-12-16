<?php

declare(strict_types=1);

namespace Phlix\Tests\Integration\Media;

use Phlix\Common\Database\MigrationRunner;
use Phlix\Media\MarkerService;
use Phlix\Media\MarkerType;
use Phlix\Tests\Support\Database\UsesScratchDatabase;
use Throwable;
use Workerman\MySQL\Connection;

/**
 * S-server-library-14 fresh-apply proof for migration 137 — the UNIQUE
 * `(media_item_id, marker_type, start_time_ms, user_id)` key that finally makes
 * `MarkerService::upsert()`'s ON DUPLICATE KEY UPDATE arm fire at all (finding
 * phlix-server-library-028: with only the AUTO_INCREMENT primary the insert
 * never collided, so every re-save appended a twin row).
 *
 * Deliberately a THROWAWAY-DATABASE migration test (the 125/136 family shape):
 * a migration landing in the same commit as its test CANNOT exist on any
 * pre-migrated database yet. The production MigrationRunner applies the real
 * file to a fresh `phlix_srvlib14_*` database whose table carries the exact
 * shape migration 137 inherits from the chain (053 CREATE + 058/059/069
 * amendments; no foreign keys anywhere).
 *
 * Proofs:
 *  1. fresh apply — the pre-pass collapses each legacy twin group to its
 *     LARGEST id (last save wins), NULL-user groups collapse too via `<=>`,
 *     cross-user pairs at one position SURVIVE separately (ownership guard:
 *     the update arm assigns user_id, so the key must carry it), the UNIQUE
 *     lands with the documented column order, idx_media_item_id retires, every
 *     other index survives, and the ledger records the file;
 *  2. a twin insert is then rejected by 1062 naming the index;
 *  3. the acceptance leg — the REAL service upserted twice at one position
 *     lands EXACTLY ONE row and the second save RETURNS (proving the survivor
 *     read-back keyed on the 137 identity tuple carries the update path — the
 *     old lastInsertId() read-back threw there because MySQL discards the
 *     auto-increment on an ODKU update), and the label shows the second
 *     write;
 *  4. distinct users at one position never clobber each other;
 *  5. NULL-user rows stay NULL-distinct (the documented exemption: the
 *     chapter scanner's rows keep their append-today behavior, nothing silently
 *     "unique-ifies" them);
 *  6. replay is a no-op via the ledger AND, ledger deleted, via the
 *     INFORMATION_SCHEMA guards (never 1060/1061).
 */
final class MediaMarkersUniqueMigration137RealDbTest extends \PHPUnit\Framework\TestCase
{
    use UsesScratchDatabase;

    private const MIGRATION = '137_media_markers_unique.sql';
    private const UNIQUE_KEY = 'uk_media_markers_item_type_start_user';

    /**
     * media_markers exactly as migration 137 inherits it: 053's CREATE
     * (id BIGINT AUTO_INCREMENT PRIMARY, the three NOT NULL timing columns, no
     * FKs) plus 059's thumbnail_path AFTER end_time_ms and 069's user_id AFTER
     * label, and every index the chain added (053 trio, 058 pair, 059 thumb,
     * 069 user).
     */
    private const FIXTURE_DDL = <<<'SQL'
        CREATE TABLE media_markers (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            media_item_id CHAR(36) NOT NULL,
            marker_type ENUM('intro','outro','credits','ad') NOT NULL,
            start_time_ms INT UNSIGNED NOT NULL,
            end_time_ms INT UNSIGNED NOT NULL,
            thumbnail_path VARCHAR(500) DEFAULT NULL,
            label VARCHAR(255) NOT NULL,
            user_id CHAR(36) DEFAULT NULL,
            created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
            updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
            PRIMARY KEY (id),
            INDEX idx_media_item_id (media_item_id),
            INDEX idx_type (marker_type),
            INDEX idx_start_time (start_time_ms),
            INDEX idx_media_markers_type_start (marker_type, start_time_ms),
            INDEX idx_media_markers_thumb (thumbnail_path),
            INDEX idx_user_id (user_id)
        ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        SQL;

    #[\Override]
    protected function setUp(): void
    {
        $db = $this->openScratchDatabase(
            'skipping the media_markers unique-key fresh-apply proof. Runs in CI.',
            'srvlib14'
        );

        $db->query(self::FIXTURE_DDL);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->cleanupScratchDatabase();
    }

    public function test_fresh_apply_collapses_twins_and_builds_the_key(): void
    {
        $db = $this->requireDb();
        $item = $this->uuid();
        $user = $this->uuid();
        $other = $this->uuid();

        // Group A: three same-user twins at one position — the append-era
        // shape. Survivor must be the LAST inserted (largest id): upsert's
        // contract is last-write-wins, so the newest save's label survives.
        $db->query(
            'INSERT INTO media_markers (media_item_id, marker_type, start_time_ms, end_time_ms, label, user_id) VALUES (?, ?, 1000, 2000, ?, ?)',
            [$item, 'intro', 'first', $user]
        );
        $db->query(
            'INSERT INTO media_markers (media_item_id, marker_type, start_time_ms, end_time_ms, label, user_id) VALUES (?, ?, 1000, 2000, ?, ?)',
            [$item, 'intro', 'second', $user]
        );
        $db->query(
            'INSERT INTO media_markers (media_item_id, marker_type, start_time_ms, end_time_ms, label, user_id) VALUES (?, ?, 1000, 2000, ?, ?)',
            [$item, 'intro', 'newest', $user]
        );
        // Group B: NULL-user twins (chapter-scanner shape) — `<=>` must collapse them.
        $db->query(
            'INSERT INTO media_markers (media_item_id, marker_type, start_time_ms, end_time_ms, label, thumbnail_path, user_id) VALUES (?, ?, 5000, 5000, ?, ?, NULL)',
            [$item, 'intro', 'scan-a', '/ch/a.jpg']
        );
        $db->query(
            'INSERT INTO media_markers (media_item_id, marker_type, start_time_ms, end_time_ms, label, thumbnail_path, user_id) VALUES (?, ?, 5000, 5000, ?, ?, NULL)',
            [$item, 'intro', 'scan-b', '/ch/b.jpg']
        );
        // Group C: two DIFFERENT users at one position — both must survive.
        $db->query(
            'INSERT INTO media_markers (media_item_id, marker_type, start_time_ms, end_time_ms, label, user_id) VALUES (?, ?, 6000, 7000, ?, ?)',
            [$item, 'outro', 'by-user-a', $user]
        );
        $db->query(
            'INSERT INTO media_markers (media_item_id, marker_type, start_time_ms, end_time_ms, label, user_id) VALUES (?, ?, 6000, 7000, ?, ?)',
            [$item, 'outro', 'by-user-b', $other]
        );

        $result = $this->runMigration($db, self::MIGRATION);

        $this->assertSame([], $result['errors'], 'migration 137 must apply clean atop its inherited shape');
        $this->assertSame([self::MIGRATION], $result['applied']);

        $groupA = $db->query(
            'SELECT label, id FROM media_markers WHERE media_item_id = ? AND marker_type = ? AND start_time_ms = 1000 AND user_id = ?',
            [$item, 'intro', $user]
        );
        $listA = is_array($groupA) ? $groupA : [];
        $this->assertCount(1, $listA, 'the triple collapses to one row');
        $this->assertSame('newest', (string) ($listA[0]['label'] ?? ''), 'the LARGEST id (last save) survives');

        $groupB = $db->query(
            'SELECT COUNT(*) AS cnt FROM media_markers WHERE media_item_id = ? AND start_time_ms = 5000 AND user_id IS NULL',
            [$item]
        );
        $firstB = is_array($groupB) ? ($groupB[0] ?? null) : null;
        $this->assertSame(1, (int) (is_array($firstB) ? ($firstB['cnt'] ?? -1) : -1), 'the NULL-safe pre-pass collapses the NULL-user group too');

        $groupC = $db->query(
            'SELECT COUNT(*) AS cnt FROM media_markers WHERE media_item_id = ? AND start_time_ms = 6000',
            [$item]
        );
        $firstC = is_array($groupC) ? ($groupC[0] ?? null) : null;
        $this->assertSame(2, (int) (is_array($firstC) ? ($firstC['cnt'] ?? -1) : -1), 'distinct users at one position are NOT twins — ownership survives');

        // The key exists with the documented shape...
        $statistics = $db->query(
            'SELECT COLUMN_NAME, SEQ_IN_INDEX, NON_UNIQUE FROM information_schema.STATISTICS '
            . 'WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND INDEX_NAME = ? ORDER BY SEQ_IN_INDEX',
            [$this->scratchDb, 'media_markers', self::UNIQUE_KEY]
        );
        $statRows = is_array($statistics) ? $statistics : [];
        $this->assertCount(4, $statRows, 'the key covers exactly four columns');
        $this->assertSame(
            ['media_item_id', 'marker_type', 'start_time_ms', 'user_id'],
            array_map(static fn (array $r): string => (string) $r['COLUMN_NAME'], $statRows)
        );
        $this->assertSame('0', (string) $statRows[0]['NON_UNIQUE'], 'the added key must be UNIQUE');

        // ...the strict left-prefix index is retired...
        $legacy = $db->query(
            'SELECT COUNT(*) AS cnt FROM information_schema.STATISTICS '
            . 'WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND INDEX_NAME = ?',
            [$this->scratchDb, 'media_markers', 'idx_media_item_id']
        );
        $legacyFirst = is_array($legacy) ? ($legacy[0] ?? null) : null;
        $this->assertSame(0, (int) (is_array($legacyFirst) ? ($legacyFirst['cnt'] ?? -1) : -1), '137 retires idx_media_item_id');

        // ...and every non-prefix index the readers rely on survives.
        $kept = $db->query(
            'SELECT COUNT(DISTINCT INDEX_NAME) AS cnt FROM information_schema.STATISTICS '
            . 'WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND INDEX_NAME IN (?, ?, ?, ?, ?)',
            [$this->scratchDb, 'media_markers', 'idx_type', 'idx_start_time', 'idx_media_markers_type_start', 'idx_media_markers_thumb', 'idx_user_id']
        );
        $keptFirst = is_array($kept) ? ($kept[0] ?? null) : null;
        $this->assertSame(5, (int) (is_array($keptFirst) ? ($keptFirst['cnt'] ?? -1) : -1), 'only the covered prefix index may disappear');

        // The ledger recorded the file.
        $ledger = $db->query("SELECT name FROM schema_migrations WHERE name LIKE '137_%'");
        $names = [];
        foreach (is_array($ledger) ? $ledger : [] as $row) {
            $names[] = (string) ($row['name'] ?? '');
        }
        $this->assertContains(self::MIGRATION, $names, 'the production runner must ledger-record 137 on apply');
    }

    public function test_twin_insert_is_rejected_by_name_after_apply(): void
    {
        $db = $this->requireDb();
        $item = $this->uuid();
        $user = $this->uuid();
        $this->runMigration($db, self::MIGRATION);

        $db->query(
            'INSERT INTO media_markers (media_item_id, marker_type, start_time_ms, end_time_ms, label, user_id) VALUES (?, ?, 9000, 9500, ?, ?)',
            [$item, 'credits', 'first', $user]
        );

        $rejected = null;
        try {
            $db->query(
                'INSERT INTO media_markers (media_item_id, marker_type, start_time_ms, end_time_ms, label, user_id) VALUES (?, ?, 9000, 9500, ?, ?)',
                [$item, 'credits', 'twin', $user]
            );
        } catch (Throwable $error) {
            $rejected = $error;
        }

        $this->assertNotNull($rejected, 'the fresh UNIQUE must reject a twin (item, type, start, user) insert');
        $message = $rejected->getMessage();
        $this->assertTrue(
            str_contains($message, '1062') && str_contains($message, 'Duplicate entry'),
            'the rejection must be errno 1062, got: ' . $message
        );
        $this->assertStringContainsString(self::UNIQUE_KEY, $message, 'the rejection must name the marker identity key');
    }

    public function test_upsert_twice_lands_exactly_one_row_and_returns_the_survivor_id(): void
    {
        $db = $this->requireDb();
        $item = $this->uuid();
        $user = $this->uuid();
        $this->runMigration($db, self::MIGRATION);

        $service = new MarkerService($db);

        $first = $service->upsert($item, MarkerType::Intro, 120000, 180000, 'First pass', $user);
        $second = $service->upsert($item, MarkerType::Intro, 120000, 180000, 'Second pass', $user);

        // The acceptance clause: two saves, one row.
        $count = $db->query(
            'SELECT COUNT(*) AS cnt FROM media_markers WHERE media_item_id = ? AND start_time_ms = 120000',
            [$item]
        );
        $countFirst = is_array($count) ? ($count[0] ?? null) : null;
        $this->assertSame(1, (int) (is_array($countFirst) ? ($countFirst['cnt'] ?? -1) : -1), 'upsert twice must land exactly one row');

        // Same survivor row: the decisive proof is that the SECOND call
        // RETURNED at all — with the pre-fix `SELECT * WHERE id = ?` read-back
        // keyed on lastInsertId(), the ODKU update path reports the DISCARDED
        // pre-generated auto-increment, the read-back hydrates nothing, and
        // upsert() throws (this test would error red). The identity-keyed
        // read-back fixes that. The hydrated Marker ids agree (whatever the
        // driver's string/int posture); the survivor is pinned at SQL level below.
        $this->assertSame($first->id, $second->id, 'both saves returned the same survivor id');
        $survivor = $db->query(
            'SELECT id, label FROM media_markers WHERE media_item_id = ? AND start_time_ms = 120000',
            [$item]
        );
        $survivorFirst = is_array($survivor) ? ($survivor[0] ?? null) : null;
        $this->assertIsArray($survivorFirst);
        $this->assertGreaterThan(0, (int) $survivorFirst['id'], 'exactly one survivor row carries a real id');
        $this->assertSame('Second pass', $second->label, 'the update arm wrote the new label');
        $this->assertSame('Second pass', (string) $survivorFirst['label']);
        $this->assertSame('Second pass', $service->findByMediaItem($item)[0]->label ?? null);

        $stored = $db->query(
            'SELECT end_time_ms, user_id FROM media_markers WHERE media_item_id = ? AND start_time_ms = 120000',
            [$item]
        );
        $storedFirst = is_array($stored) ? ($stored[0] ?? null) : null;
        $this->assertIsArray($storedFirst);
        $this->assertSame('180000', (string) $storedFirst['end_time_ms'], 'the non-key payload column updated through the arm');
        $this->assertSame($user, (string) $storedFirst['user_id']);
    }

    public function test_distinct_user_upserts_at_one_position_do_not_clobber(): void
    {
        $db = $this->requireDb();
        $item = $this->uuid();
        $userA = $this->uuid();
        $userB = $this->uuid();
        $this->runMigration($db, self::MIGRATION);

        $service = new MarkerService($db);
        $service->upsert($item, MarkerType::Outro, 30000, 35000, 'A owns this', $userA);
        $service->upsert($item, MarkerType::Outro, 30000, 35000, 'B saves too', $userB);

        $service->upsert($item, MarkerType::Outro, 30000, 35000, 'A revises', $userA);

        // SQL-level shape: two rows, one per owner, each carrying its OWN
        // latest label — a key without user_id would have left one row holding
        // 'B saves too' under user A's id (the ownership hijack the plan names).
        $rows = $db->query(
            'SELECT id, user_id, label FROM media_markers WHERE media_item_id = ? AND start_time_ms = 30000 ORDER BY id',
            [$item]
        );
        $list = is_array($rows) ? $rows : [];
        $this->assertCount(2, $list, 'a second user at one position lands a NEW row, not a clobber');
        $this->assertNotSame((string) $list[0]['id'], (string) $list[1]['id']);
        $this->assertSame([$userA, 'A revises'], [(string) $list[0]['user_id'], (string) $list[0]['label']]);
        $this->assertSame([$userB, 'B saves too'], [(string) $list[1]['user_id'], (string) $list[1]['label']]);
    }

    public function test_null_user_rows_stay_null_distinct_as_documented(): void
    {
        $db = $this->requireDb();
        $item = $this->uuid();
        $this->runMigration($db, self::MIGRATION);

        $service = new MarkerService($db);
        $service->upsert($item, MarkerType::Ad, 40000, 41000, 'scan pass one', null);
        $service->upsert($item, MarkerType::Ad, 40000, 41000, 'scan pass two', null);

        // The exemption named in the migration header: MySQL unique indexes
        // treat NULLs as distinct, so the chapter-scanner path (user_id NULL)
        // keeps its append-today behavior instead of being silently upgraded —
        // pinned so a future "fix" that changes it is a visible decision.
        $count = $db->query(
            'SELECT COUNT(*) AS cnt FROM media_markers WHERE media_item_id = ? AND start_time_ms = 40000',
            [$item]
        );
        $first = is_array($count) ? ($count[0] ?? null) : null;
        $this->assertSame(2, (int) (is_array($first) ? ($first['cnt'] ?? -1) : -1));
    }

    public function test_replay_is_a_no_op_via_ledger_and_guards(): void
    {
        $db = $this->requireDb();

        $first = $this->runMigration($db, self::MIGRATION);
        $this->assertSame([self::MIGRATION], $first['applied']);

        // Ledger-driven second run: skipped entirely.
        $second = $this->runMigration($db, self::MIGRATION);
        $this->assertSame([], $second['applied'], 'a ledger-recorded replay must apply nothing');
        $this->assertSame(1, $second['skipped_count']);

        // Guard-driven third run: ledger deleted, so the statements themselves
        // replay — each guarded by INFORMATION_SCHEMA, so the ADD sees the key
        // it made and the DROP sees the index it retired. Neither may raise
        // 1060/1061.
        $db->query('DELETE FROM schema_migrations WHERE name = ?', [self::MIGRATION]);
        $third = $this->runMigration($db, self::MIGRATION);
        $this->assertSame([], $third['errors'], 'guard-driven replay must complete without schema errors');

        $statistics = $db->query(
            'SELECT COUNT(DISTINCT INDEX_NAME) AS idx_count FROM information_schema.STATISTICS '
            . 'WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ? AND INDEX_NAME IN (?, ?)',
            [$this->scratchDb, 'media_markers', self::UNIQUE_KEY, 'idx_media_item_id']
        );
        $statFirst = is_array($statistics) ? ($statistics[0] ?? null) : null;
        $this->assertSame(
            1,
            (int) (is_array($statFirst) ? ($statFirst['idx_count'] ?? -1) : -1),
            'exactly the unique key survives a full un-ledgered replay'
        );

        $ledger = $db->query("SELECT COUNT(*) AS cnt FROM schema_migrations WHERE name LIKE '137_%'");
        $ledgerFirst = is_array($ledger) ? ($ledger[0] ?? null) : null;
        $this->assertSame(1, (int) (is_array($ledgerFirst) ? ($ledgerFirst['cnt'] ?? -1) : -1), 'the replay re-enters the ledger exactly once');
    }

    // ------------------------------------------------------------------

    private function requireDb(): Connection
    {
        $this->assertNotNull($this->db, 'scratch connection missing (setUp did not complete)');

        return $this->db;
    }

    /**
     * Apply one real migration file, in its own isolated fix directory,
     * against the scratch database (the 121/136 idiom — per-run dirs so a
     * second apply never reads the first one's ledger away).
     */
    private function runMigration(Connection $db, string $basename): array
    {
        static $runs = 0;
        $runs++;

        $fixDir = $this->scratchFixDir('fix-' . basename($basename, '.sql') . '-' . $runs, [$basename]);

        return (new MigrationRunner(static fn(): Connection => $db, $fixDir))->run();
    }

    private function uuid(): string
    {
        $hex = bin2hex(random_bytes(16));

        return sprintf(
            '%s-%s-%s-%s-%s',
            substr($hex, 0, 8),
            substr($hex, 8, 4),
            substr($hex, 12, 4),
            substr($hex, 16, 4),
            substr($hex, 20, 12)
        );
    }
}
