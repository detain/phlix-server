<?php

/**
 * Phlix media server component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Integration\Media\Library;

use Phlix\Common\Database\PhlixMySQLConnection;
use Phlix\Media\Library\AudiobookProgressStore;
use Phlix\Tests\Support\Database\UsesScratchDatabase;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * phlix-server-library-032 on REAL MySQL: markChapterComplete's read-merge-
 * write over the completed_chapters blob is serialized by the row's
 * FOR UPDATE lock, so two devices finishing different chapters keep BOTH
 * completions.
 *
 * Venue shape cloned from the B2/M-SERVER-83 serialization proofs
 * ({@see \Phlix\Tests\Integration\Auth\UserProfileCreateLockRace83RealDbTest}):
 * a second connection with `innodb_lock_wait_timeout = 1` turns "blocked by
 * the lock" into a thrown 1205 inside one second — no sleeps are used as
 * synchronization anywhere in this file. Throwaway `phlix_srvlib16_*` scratch
 * DATABASE (S345 rule), dropped in tearDown.
 *
 * Why each leg is RED pre-cure (the old mark was a lock-free
 * getProgress→PHP merge→ODKU clobber on autocommit):
 *  - test_second_mark_blocks_on_the_row_lock: without the FOR UPDATE read the
 *    rival mark never touched a lock — it simply landed mid-window.
 *  - test_both_completions_survive_the_interleave: the acceptance case with
 *    real interleave teeth. Device A is staged mid-merge (transaction open,
 *    row locked, its completion not yet committed — the same statement
 *    sequence the store issues; PhlixMySQLConnection::beginTrans is
 *    deliberately non-reentrant, so A's leg writes under its own BEGIN).
 *    Pre-cure, device B's mark sails past with a stale base read, A's commit
 *    clobbers it, and B's completion is erased from the blob. Post-cure, B
 *    blocks at the locked read, aborts honestly, and its retry merges on top
 *    of A's committed completion — both survive.
 */
final class AudiobookProgressStoreLockRaceRealDbTest extends TestCase
{
    use UsesScratchDatabase;

    private const USER = '11111111-1111-4111-8111-111111111111';
    private const BOOK = '22222222-2222-4222-8222-222222222222';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        // H-08: gate + scratch create share UsesScratchDatabase (S126 law).
        $this->openScratchDatabase(
            'skipping the audiobook progress lock-serialization proof. Runs in CI.',
            'srvlib16'
        );

        // DDL mirrors migrations/012_audiobook_progress.sql verbatim — the
        // PK (user_id, audiobook_id) is the row the FOR UPDATE guard takes.
        $this->scratch()->query(
            'CREATE TABLE audiobook_progress ('
            . ' user_id CHAR(36) NOT NULL,'
            . ' audiobook_id CHAR(36) NOT NULL,'
            . ' position_ms INT UNSIGNED NOT NULL DEFAULT 0,'
            . ' current_chapter_index SMALLINT UNSIGNED NOT NULL DEFAULT 0,'
            . " completed_chapters JSON NOT NULL DEFAULT ('[]'),"
            . ' percent_complete DECIMAL(5,2) NOT NULL DEFAULT 0.00,'
            . ' last_played_at INT UNSIGNED NOT NULL,'
            . ' PRIMARY KEY (user_id, audiobook_id),'
            . ' INDEX (audiobook_id)'
            . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
        );
        $this->scratch()->query(
            'INSERT INTO audiobook_progress'
            . ' (user_id, audiobook_id, position_ms, current_chapter_index,'
            . ' completed_chapters, percent_complete, last_played_at)'
            . ' VALUES (?, ?, 5000, 2, ?, 10.50, ?)',
            [self::USER, self::BOOK, '{"0":300000}', time()]
        );
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->cleanupScratchDatabase();

        parent::tearDown();
    }

    private function scratch(): PhlixMySQLConnection
    {
        // H-08: the trait's primary scratch session backs this accessor.
        $scratch = $this->db;
        self::assertInstanceOf(
            PhlixMySQLConnection::class,
            $scratch,
            'setUp must build the scratch connection'
        );

        return $scratch;
    }

    public function test_second_mark_blocks_on_the_row_lock(): void
    {
        $connA = $this->newScratchConnection();
        $connA->beginTrans();
        $connA->query(
            'SELECT * FROM audiobook_progress WHERE user_id = ? AND audiobook_id = ? FOR UPDATE',
            [self::USER, self::BOOK]
        );

        // Device B's FULL cured mark must now block at its locked read.
        $connB = $this->newScratchConnection();
        $connB->query('SET SESSION innodb_lock_wait_timeout = 1');
        $blocked = false;
        try {
            (new AudiobookProgressStore($connB))->markChapterComplete(self::USER, self::BOOK, 2);
        } catch (Throwable $e) {
            $blocked = str_contains($e->getMessage(), 'Lock wait timeout exceeded');
            if (!$blocked) {
                throw $e;
            }
        }
        self::assertTrue(
            $blocked,
            'B completed while A held the row lock — markChapterComplete is not serialized (library-032)',
        );

        $connA->commitTrans();
    }

    public function test_both_completions_survive_the_interleave(): void
    {
        // A is mid-mark: transaction open, row lock held, merge window live.
        $connA = $this->newScratchConnection();
        $connA->beginTrans();
        $locked = $connA->query(
            'SELECT * FROM audiobook_progress WHERE user_id = ? AND audiobook_id = ? FOR UPDATE',
            [self::USER, self::BOOK]
        );
        self::assertIsArray($locked);
        self::assertArrayHasKey(0, $locked);

        // Device B's full mark arrives concurrently: it must be serialized
        // out at its locked read, roll its own transaction back, and rethrow
        // the 1205 (the honest-abort posture). Pre-cure it is never blocked:
        // the stale-base merge lands here and is then clobbered below.
        $connB = $this->newScratchConnection();
        $connB->query('SET SESSION innodb_lock_wait_timeout = 1');
        $storeB = new AudiobookProgressStore($connB);
        try {
            $storeB->markChapterComplete(self::USER, self::BOOK, 2);
            self::fail("B's mark was not serialized by A's FOR UPDATE lock (library-032)");
        } catch (Throwable $e) {
            self::assertStringContainsString('Lock wait timeout exceeded', $e->getMessage());
        }

        // A finishes the merge its store method would have written — the same
        // upsert, issued under A's still-open transaction (beginTrans is
        // deliberately non-reentrant, so the mid-flight leg is staged here
        // directly, the way the srv83 proof stages its in-transaction entry).
        $connA->query(
            'INSERT INTO audiobook_progress'
            . ' (user_id, audiobook_id, position_ms, current_chapter_index,'
            . ' completed_chapters, percent_complete, last_played_at)'
            . ' VALUES (?, ?, ?, ?, ?, ?, ?)'
            . ' AS new_row'
            . ' ON DUPLICATE KEY UPDATE'
            . ' position_ms = new_row.position_ms,'
            . ' current_chapter_index = new_row.current_chapter_index,'
            . ' completed_chapters = new_row.completed_chapters,'
            . ' percent_complete = new_row.percent_complete,'
            . ' last_played_at = new_row.last_played_at',
            [self::USER, self::BOOK, 5000, 2, '{"0":300000,"1":5000}', 10.5, time()]
        );
        $connA->commitTrans();

        // B retries now the lock is released: its locked read sees A's
        // committed chapter-1 completion and merges chapter 2 on top of it.
        $storeB->markChapterComplete(self::USER, self::BOOK, 2);

        $row = $this->scratch()->query(
            'SELECT completed_chapters FROM audiobook_progress WHERE user_id = ? AND audiobook_id = ?',
            [self::USER, self::BOOK]
        );
        self::assertIsArray($row);
        $blob = $row[0]['completed_chapters'] ?? null;
        self::assertIsString($blob);
        $completed = json_decode($blob, true);
        self::assertIsArray($completed);
        self::assertSame(
            [0, 1, 2],
            array_keys($completed),
            'concurrent-device completions were clobbered — the blob lost an interleave (library-032)',
        );
    }
}
