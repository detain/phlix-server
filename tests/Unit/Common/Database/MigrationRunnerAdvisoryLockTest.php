<?php

/**
 * Phlix media server component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Common\Database;

use Phlix\Common\Database\MigrationRunner;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Workerman\MySQL\Connection;

/**
 * S-platform-15 (finding phlix-server-platform-024) — the advisory lock that
 * serialises concurrent migration runs.
 *
 * The exact SQL, the call-order sandwich (acquire before any ledger work,
 * release after, even through statement errors), the fail-fast refusal shape
 * on every non-acquired verdict, and the no-lock empty-directory path. The
 * real-MySQL two-session proof lives in
 * tests/Integration/Common/Database/MigrationRunnerAdvisoryLockRealDbTest.php.
 */
final class MigrationRunnerAdvisoryLockTest extends TestCase
{
    private string $tmpDir = '';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $dir = sys_get_temp_dir() . '/phlix_lock_' . bin2hex(random_bytes(6));
        mkdir($dir, 0777, true);
        $this->tmpDir = $dir;
    }

    #[\Override]
    protected function tearDown(): void
    {
        if ($this->tmpDir !== '' && is_dir($this->tmpDir)) {
            foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($this->tmpDir);
        }
        $this->tmpDir = '';
        parent::tearDown();
    }

    private function writeMigration(string $name, string $sql): void
    {
        file_put_contents($this->tmpDir . '/' . $name, $sql);
    }

    /**
     * The exact acquire statement the runner must issue (timeout 0 — the
     * tryLock fail-fast posture, mirroring scripts/backfill-trickplay.php).
     */
    private static function acquireSql(): string
    {
        return sprintf(
            "SELECT GET_LOCK(CONCAT('%s:', DATABASE()), %d) AS acquired",
            MigrationRunner::LOCK_NAME,
            MigrationRunner::LOCK_TIMEOUT_SECONDS
        );
    }

    private static function releaseSql(): string
    {
        return sprintf("SELECT RELEASE_LOCK(CONCAT('%s:', DATABASE()))", MigrationRunner::LOCK_NAME);
    }

    /**
     * A Connection mock that records every statement and answers GET_LOCK with
     * whatever $lockAnswer returns; ledger and migration statements flow to the
     * optional $statement sink (inert empty rows when absent).
     *
     * @param callable():mixed $lockAnswer  what GET_LOCK returns
     * @param list<string>      $log         recorded statements (by reference)
     * @param (callable(string):array|null) $statement  sink for all other statements
     */
    private function recordingConnection(callable $lockAnswer, array &$log, ?callable $statement = null): Connection
    {
        $conn = $this->createMock(Connection::class);
        $conn->method('query')->willReturnCallback(
            function (string $sql, $params = null) use ($lockAnswer, &$log, $statement): array {
                $log[] = $sql;

                if (stripos($sql, 'GET_LOCK(') !== false) {
                    $answer = $lockAnswer();

                    return is_array($answer) ? $answer : [];
                }

                if (stripos($sql, 'RELEASE_LOCK(') !== false) {
                    return [];
                }

                return $statement !== null ? ($statement($sql) ?? []) : [];
            }
        );

        return $conn;
    }

    public function testTheAcquiredLockSandwichesAllLedgerWork(): void
    {
        $this->writeMigration('001_first.sql', 'CREATE TABLE a (id INT);');

        $log = [];
        $conn = $this->recordingConnection(static fn(): array => [['acquired' => '1']], $log);

        $runner = new MigrationRunner(static fn(): Connection => $conn, $this->tmpDir);
        $result = $runner->run();

        self::assertSame([], $result['errors']);
        self::assertSame(['001_first.sql'], $result['applied']);
        // First query of the run acquires the lock, on the exact SQL.
        self::assertSame(self::acquireSql(), $log[0]);
        // Last query releases it; the migration statement and the ledger
        // bookkeeping all happened strictly in between.
        $lastLogged = end($log);
        self::assertNotFalse($lastLogged);
        self::assertSame(self::releaseSql(), $lastLogged);
        $between = array_slice($log, 1, -1);
        $statementSeen = false;
        foreach ($between as $sql) {
            if (str_contains($sql, 'CREATE TABLE a')) {
                $statementSeen = true;
            }
        }
        self::assertTrue($statementSeen, 'the migration statement must run inside the lock');
        $ledgerSeen = false;
        foreach ($between as $sql) {
            if (str_contains($sql, 'schema_migrations')) {
                $ledgerSeen = true;
            }
        }
        self::assertTrue($ledgerSeen, 'ledger bootstrap/read/record must run inside the lock');
    }

    /**
     * @return list<array{0: int|string}>
     */
    public static function acquiredVerdictProvider(): array
    {
        // The result depends on emulated prepares: int 1 and string '1' are
        // both "acquired" (same law as the hub precedent).
        return [[1], ['1']];
    }

    #[DataProvider('acquiredVerdictProvider')]
    public function testAnAcquiredVerdictProceeds(int|string $verdict): void
    {
        $this->writeMigration('001_first.sql', 'CREATE TABLE a (id INT);');

        $log = [];
        $conn = $this->recordingConnection(
            static fn(): array => [['acquired' => $verdict]],
            $log
        );

        $result = (new MigrationRunner(static fn(): Connection => $conn, $this->tmpDir))->run();

        self::assertSame([], $result['errors']);
        self::assertSame(['001_first.sql'], $result['applied']);
        $lastLogged = end($log);
        self::assertNotFalse($lastLogged);
        self::assertSame(self::releaseSql(), $lastLogged);
    }

    /**
     * @return list<array{0: int|string, 1: string}>
     */
    public static function heldVerdictProvider(): array
    {
        return [[0, 'int 0'], ['0', 'string 0']];
    }

    #[DataProvider('heldVerdictProvider')]
    public function testAHeldLockRefusesTheRunWithoutTouchingTheLedger(int|string $verdict, string $_label): void
    {
        $this->writeMigration('001_first.sql', 'CREATE TABLE a (id INT);');

        $log = [];
        $conn = $this->recordingConnection(static fn(): array => [['acquired' => $verdict]], $log);

        $runner = new MigrationRunner(static fn(): Connection => $conn, $this->tmpDir);
        $result = $runner->run();

        // The named refusal IS the whole errors list — no half-work happened.
        self::assertSame([MigrationRunner::LOCK_REFUSAL_MESSAGE], $result['errors']);
        self::assertSame([], $result['applied']);
        self::assertSame([], $result['notes']);
        self::assertSame(0, $result['skipped_count']);
        self::assertSame(MigrationRunner::EXIT_FAILURE, MigrationRunner::exitCodeFor($result));
        // Exactly one query: the lock check. No ledger bootstrap, no release
        // (this session never held it), no statements.
        self::assertSame([self::acquireSql()], $log);
    }

    public function testNullVerdictIsRefusedAsServerFailure(): void
    {
        $this->writeMigration('001_first.sql', 'CREATE TABLE a (id INT);');

        $log = [];
        $conn = $this->recordingConnection(static fn(): array => [['acquired' => null]], $log);

        $result = (new MigrationRunner(static fn(): Connection => $conn, $this->tmpDir))->run();

        self::assertCount(1, $result['errors']);
        self::assertStringStartsWith(MigrationRunner::LOCK_REFUSAL_MESSAGE, $result['errors'][0]);
        self::assertStringContainsString('server error', $result['errors'][0]);
        self::assertSame([self::acquireSql()], $log);
    }

    public function testUnusableVerdictIsRefusedFailClosed(): void
    {
        $this->writeMigration('001_first.sql', 'CREATE TABLE a (id INT);');

        // A row without the 'acquired' column — a shape we cannot interpret.
        $log = [];
        $conn = $this->recordingConnection(static fn(): array => [['unexpected' => 1]], $log);

        $result = (new MigrationRunner(static fn(): Connection => $conn, $this->tmpDir))->run();

        self::assertCount(1, $result['errors']);
        self::assertStringStartsWith(MigrationRunner::LOCK_REFUSAL_MESSAGE, $result['errors'][0]);
        self::assertStringContainsString('unusable verdict', $result['errors'][0]);
        self::assertSame([self::acquireSql()], $log);
    }

    public function testGarbageVerdictValueIsRefusedFailClosed(): void
    {
        $this->writeMigration('001_first.sql', 'CREATE TABLE a (id INT);');

        $log = [];
        $conn = $this->recordingConnection(static fn(): array => [['acquired' => 'maybe']], $log);

        $result = (new MigrationRunner(static fn(): Connection => $conn, $this->tmpDir))->run();

        self::assertSame([MigrationRunner::LOCK_REFUSAL_MESSAGE], $result['errors']);
        self::assertSame([self::acquireSql()], $log);
    }

    public function testAThrowingLockCheckRefusesAndCarriesTheCause(): void
    {
        $this->writeMigration('001_first.sql', 'CREATE TABLE a (id INT);');

        $log = [];
        $conn = $this->createMock(Connection::class);
        $conn->method('query')->willReturnCallback(
            function (string $sql) use (&$log): array {
                $log[] = $sql;

                if (stripos($sql, 'GET_LOCK(') !== false) {
                    throw new RuntimeException('MySQL server has gone away');
                }

                return [];
            }
        );

        $result = (new MigrationRunner(static fn(): Connection => $conn, $this->tmpDir))->run();

        self::assertCount(1, $result['errors']);
        self::assertStringStartsWith(MigrationRunner::LOCK_REFUSAL_MESSAGE, $result['errors'][0]);
        self::assertStringContainsString('MySQL server has gone away', $result['errors'][0]);
        self::assertSame([self::acquireSql()], $log);
    }

    public function testEmptyMigrationsDirectoryNeverOpensTheLock(): void
    {
        // No files → the no-work early return must never acquire (mirrors the
        // hub precedent: an empty run is not a contender).
        $log = [];
        $conn = $this->recordingConnection(static fn(): array => [['acquired' => '1']], $log);

        $result = (new MigrationRunner(static fn(): Connection => $conn, $this->tmpDir))->run();

        self::assertSame([], $result['errors']);
        self::assertSame([], $log);
    }

    public function testAGenuineStatementErrorStillReleasesTheLock(): void
    {
        $this->writeMigration('001_first.sql', "GOOD STATEMENT;\nBAD STATEMENT;");

        $log = [];
        $conn = $this->recordingConnection(
            static fn(): array => [['acquired' => '1']],
            $log,
            static function (string $sql): array {
                if (str_contains($sql, 'BAD')) {
                    throw new RuntimeException('Syntax error near BAD STATEMENT');
                }

                return [];
            }
        );

        $result = (new MigrationRunner(static fn(): Connection => $conn, $this->tmpDir))->run();

        self::assertSame(['Syntax error near BAD STATEMENT'], $result['errors']);
        // The lock is released even though the run failed — no leaked lock.
        $lastLogged = end($log);
        self::assertNotFalse($lastLogged);
        self::assertSame(self::releaseSql(), $lastLogged);
    }

    public function testAReleaseFailureIsSwallowedAndDoesMaskNothing(): void
    {
        $this->writeMigration('001_first.sql', 'CREATE TABLE a (id INT);');

        $conn = $this->createMock(Connection::class);
        $conn->method('query')->willReturnCallback(
            function (string $sql): array {
                if (stripos($sql, 'GET_LOCK(') !== false) {
                    return [['acquired' => '1']];
                }

                if (stripos($sql, 'RELEASE_LOCK(') !== false) {
                    throw new RuntimeException('release blew up');
                }

                return [];
            }
        );

        $result = (new MigrationRunner(static fn(): Connection => $conn, $this->tmpDir))->run();

        // Session teardown is the backstop; the migration verdict stands clean.
        self::assertSame(['001_first.sql'], $result['applied']);
        self::assertSame([], $result['errors']);
    }

    public function testRefusalIsLoggedAsWarning(): void
    {
        $this->writeMigration('001_first.sql', 'CREATE TABLE a (id INT);');

        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects(self::once())
            ->method('warning')
            ->with(
                'Migration run refused (advisory lock)',
                self::callback(static fn(array $context): bool => $context['reason'] === MigrationRunner::LOCK_REFUSAL_MESSAGE)
            );

        $log = [];
        $conn = $this->recordingConnection(static fn(): array => [['acquired' => 0]], $log);

        $runner = new MigrationRunner(static fn(): Connection => $conn, $this->tmpDir, $logger);
        $result = $runner->run();

        self::assertSame([MigrationRunner::LOCK_REFUSAL_MESSAGE], $result['errors']);
    }

    public function testTheRefusalMessageCarriesTheNamedOperatorPhrase(): void
    {
        // The finding prescribes the fail-loud phrase; operators grep it.
        self::assertStringContainsString('another migration is running', MigrationRunner::LOCK_REFUSAL_MESSAGE);
        self::assertStringContainsString(MigrationRunner::LOCK_NAME, MigrationRunner::LOCK_REFUSAL_MESSAGE);
        self::assertSame('phlix_migrations', MigrationRunner::LOCK_NAME);
        self::assertSame(0, MigrationRunner::LOCK_TIMEOUT_SECONDS);
    }
}
