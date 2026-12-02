<?php

declare(strict_types=1);

namespace Phlix\Tests\Integration\Common\Database;

use Phlix\Common\Database\MigrationRunner;
use Phlix\Tests\Support\Database\UsesScratchDatabase;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

/**
 * S-platform-15 (finding phlix-server-platform-024) — the migration advisory
 * lock, proven over TWO REAL MySQL SESSIONS.
 *
 * Nothing here is mocked because the property under proof is a SERVER-side
 * session semantic: `GET_LOCK()` is per session, and only a second genuine
 * connection can observe that the first holds the lock. The shape follows the
 * B2 precedent (tests/Integration/Admin/AdminSettingsAuthLockB2Test.php) for
 * two-connection lock probes, and the acquisition/release discipline mirrors
 * the hub's S-hub-once-26 GET_LOCK migration serialisation
 * (phlix-hub 398df7b2) — with this server's prescribed fail-fast timeout of 0
 * (the scripts/backfill-trickplay.php tryLock posture) instead of a wait.
 *
 * Every object lives in a throwaway `phlix_s15lock_*` scratch database
 * (UsesScratchDatabase) and is dropped in tearDown.
 */
final class MigrationRunnerAdvisoryLockRealDbTest extends TestCase
{
    use UsesScratchDatabase;

    private const SKIP_REASON = 'skipping the S-platform-15 migration advisory-lock proof. Runs in CI.';

    private const MIGRATION_NAME = '001_lock_probe.sql';

    private string $fixDir = '';

    protected function setUp(): void
    {
        parent::setUp();

        $this->openScratchDatabase(self::SKIP_REASON, 's15lock');

        $this->fixDir = $this->scratchFixDir('fix');
        file_put_contents(
            $this->fixDir . '/' . self::MIGRATION_NAME,
            'CREATE TABLE lock_probe (id INT NOT NULL) ENGINE=InnoDB;'
        );
    }

    protected function tearDown(): void
    {
        $this->cleanupScratchDatabase();

        parent::tearDown();
    }

    /**
     * Normalise the workerman/emulated-prepares row shape: GET_LOCK returns a
     * single row whose only column is the verdict, as int 1 or string '1'
     * (both are "acquired"; the same law the runner's own parse accepts).
     */
    /**
     * Normalise the workerman/emulated-prepares row shape: GET_LOCK/RELEASE_LOCK
     * return a single row whose only column is the verdict, as int 1 or string
     * '1' (the GET_LOCK probe aliases it `AS acquired`; the release probe keeps
     * MySQL's default column name — hence first-value, not key, matching).
     */
    private static function isAcquiredVerdict(mixed $row): bool
    {
        if (!is_array($row)) {
            return false;
        }

        $first = reset($row);

        return $first === 1 || $first === '1';
    }

    /**
     * @return list<string> every table in the scratch database, lower-cased.
     */
    private function tablesInScratch(): array
    {
        $rows = $this->db->query('SHOW TABLES');
        $tables = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            $first = reset($row);
            if (is_string($first)) {
                $tables[] = strtolower($first);
            }
        }

        return $tables;
    }

    public function testSecondSessionRefusesWhileTheFirstHoldsTheLockThenProceedsAfterRelease(): void
    {
        // ── Session A acquires the advisory lock (this is what a migration
        //    run in progress looks like to the rest of the world).
        $holder = $this->newScratchConnection();
        $acquired = $holder->query(sprintf("SELECT GET_LOCK('%s', %d) AS acquired", MigrationRunner::LOCK_NAME, MigrationRunner::LOCK_TIMEOUT_SECONDS));
        $firstRow = is_array($acquired) ? reset($acquired) : false;
        self::assertTrue(
            self::isAcquiredVerdict($firstRow),
            'the holder session must genuinely acquire the advisory lock on a real server'
        );

        // ── Session B runs the production MigrationRunner: fail-fast refusal.
        $refusedRunner = new MigrationRunner(fn(): Connection => $this->newScratchConnection(), $this->fixDir);
        $refused = $refusedRunner->run();

        self::assertSame(
            [MigrationRunner::LOCK_REFUSAL_MESSAGE],
            $refused['errors'],
            'a concurrent holder means the named refusal and nothing else'
        );
        self::assertSame([], $refused['applied']);
        self::assertSame([], $refused['notes']);
        self::assertSame(0, $refused['skipped_count']);
        self::assertSame(MigrationRunner::EXIT_FAILURE, MigrationRunner::exitCodeFor($refused));

        // The refusal happened BEFORE any ledger work: the scratch database
        // still has zero tables — neither schema_migrations nor the probe
        // table the refused run would have created.
        self::assertSame([], $this->tablesInScratch(), 'a refused run touches nothing: no ledger bootstrap, no statements');

        // ── Session A releases; session C runs the same files to completion.
        $released = $holder->query(sprintf("SELECT RELEASE_LOCK('%s')", MigrationRunner::LOCK_NAME));
        self::assertTrue(
            self::isAcquiredVerdict(is_array($released) ? reset($released) : false),
            'RELEASE_LOCK must return 1 on the holding session'
        );

        $cleanRunner = new MigrationRunner(fn(): Connection => $this->newScratchConnection(), $this->fixDir);
        $clean = $cleanRunner->run();

        self::assertSame([], $clean['errors']);
        self::assertSame([self::MIGRATION_NAME], $clean['applied']);
        self::assertSame(MigrationRunner::EXIT_SUCCESS, MigrationRunner::exitCodeFor($clean));

        // The ledger recorded the file, through the production apply path.
        $ledger = $this->db->query('SELECT name FROM schema_migrations');
        $names = [];
        foreach (is_array($ledger) ? $ledger : [] as $row) {
            $names[] = (string) ($row['name'] ?? '');
        }
        self::assertSame([self::MIGRATION_NAME], $names);

        // And the clean run released the lock on its own session: a fresh
        // session can acquire it again immediately.
        $probe = $this->newScratchConnection();
        $again = $probe->query(sprintf("SELECT GET_LOCK('%s', %d) AS acquired", MigrationRunner::LOCK_NAME, MigrationRunner::LOCK_TIMEOUT_SECONDS));
        self::assertTrue(
            self::isAcquiredVerdict(is_array($again) ? reset($again) : false),
            'the lock must be free after a clean run — never leaked'
        );
        $probe->query(sprintf("SELECT RELEASE_LOCK('%s')", MigrationRunner::LOCK_NAME));
    }

    public function testARefusedRunLeavesAHealthyLedgerUntouchedAndReplayable(): void
    {
        // Seed the ledger through a real clean run first.
        $firstRunner = new MigrationRunner(fn(): Connection => $this->newScratchConnection(), $this->fixDir);
        self::assertSame([], $firstRunner->run()['errors']);

        // A second holder (simulating a concurrent run elsewhere)...
        $holder = $this->newScratchConnection();
        $acquired = $holder->query(sprintf("SELECT GET_LOCK('%s', %d) AS acquired", MigrationRunner::LOCK_NAME, MigrationRunner::LOCK_TIMEOUT_SECONDS));
        self::assertTrue(self::isAcquiredVerdict(is_array($acquired) ? reset($acquired) : false));

        // ...refuses this runner WITHOUT rewriting anything: same ledger rows,
        // same one-file ledger, after the refusal.
        $before = $this->db->query('SELECT name FROM schema_migrations');
        $refused = (new MigrationRunner(fn(): Connection => $this->newScratchConnection(), $this->fixDir))->run();
        self::assertSame([MigrationRunner::LOCK_REFUSAL_MESSAGE], $refused['errors']);
        self::assertSame($before, $this->db->query('SELECT name FROM schema_migrations'));

        $holder->query(sprintf("SELECT RELEASE_LOCK('%s')", MigrationRunner::LOCK_NAME));

        // After release the same files are a clean steady-state no-op replay
        // (ledger-skip), proving the refusal left no half-applied state.
        $replay = (new MigrationRunner(fn(): Connection => $this->newScratchConnection(), $this->fixDir))->run();
        self::assertSame([], $replay['errors']);
        self::assertSame([], $replay['applied']);
        self::assertSame(1, $replay['skipped_count']);
    }
}
