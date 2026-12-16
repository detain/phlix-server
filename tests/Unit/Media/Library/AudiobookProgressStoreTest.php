<?php

namespace Phlix\Tests\Unit\Media\Library;

use PDO;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Phlix\Media\Library\AudiobookProgress;
use Phlix\Media\Library\AudiobookProgressStore;
use RuntimeException;
use Throwable;
use Workerman\MySQL\Connection;

class AudiobookProgressStoreTest extends TestCase
{
    private const USER = 'user-123';
    private const BOOK = 'audiobook-456';

    /** @return Connection&MockObject */
    private function createMockConnection(): Connection
    {
        return $this->createMock(Connection::class);
    }

    public function testCanCreateAudiobookProgressStore(): void
    {
        $db = $this->createMockConnection();
        $store = new AudiobookProgressStore($db);

        $this->assertInstanceOf(AudiobookProgressStore::class, $store);
    }

    public function testSaveAndRetrieveProgress(): void
    {
        $db = $this->createMockConnection();

        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->stringContains('INSERT INTO audiobook_progress'),
                $this->callback(function ($params) {
                    return count($params) === 7
                        && $params[0] === 'user-123'
                        && $params[1] === 'audiobook-456'
                        && $params[2] === 5000
                        && $params[3] === 2
                        && is_string($params[4]);
                })
            );

        $progress = new AudiobookProgress(
            'audiobook-456',
            'user-123',
            5000,
            2,
            [0 => 300000, 1 => 600000],
            15.5,
            time()
        );

        $store = new AudiobookProgressStore($db);
        $store->saveProgress($progress);
    }

    public function testMarkChapterComplete(): void
    {
        $db = $this->createMockConnection();

        // First call - standalone getProgress returns existing progress.
        // Second call - markChapterComplete's locked read (no row -> the
        // merge starts from a fresh VO, exactly as the pre-cure run did).
        // Third call - saveProgress upsert inside the transaction.
        $db->method('query')
            ->willReturnOnConsecutiveCalls(
                [[
                    'user_id' => 'user-123',
                    'audiobook_id' => 'audiobook-456',
                    'position_ms' => 5000,
                    'current_chapter_index' => 2,
                    'completed_chapters' => '[]',
                    'percent_complete' => 10.5,
                    'last_played_at' => time(),
                ]],
                [[]],
                [[]]
            );

        $store = new AudiobookProgressStore($db);

        // First, get existing progress
        $existingProgress = $store->getProgress('user-123', 'audiobook-456');

        $this->assertInstanceOf(AudiobookProgress::class, $existingProgress);
        $this->assertEquals('user-123', $existingProgress->user_id);
        $this->assertEquals('audiobook-456', $existingProgress->audiobook_id);

        // Mark chapter 1 complete
        $store->markChapterComplete('user-123', 'audiobook-456', 1);
    }

    public function testGetProgressReturnsNullForNewUser(): void
    {
        $db = $this->createMockConnection();
        $db->method('query')->willReturn([]);

        $store = new AudiobookProgressStore($db);
        $result = $store->getProgress('user-new', 'audiobook-new');

        $this->assertNull($result);
    }

    public function testMarkChapterCompleteRunsTheEstateLockProtocol(): void
    {
        $server = new FakeProgressServer();
        $conn = new FakeProgressConnection($server);
        $store = new AudiobookProgressStore($conn);

        $store->markChapterComplete(self::USER, self::BOOK, 1);

        // The merge window is BEGIN -> locked read -> upsert -> COMMIT: the
        // row lock is taken before the blob is read and released only at the
        // transaction end, so no other writer interleaves inside it.
        $this->assertSame('begin', $conn->log[0]);
        $this->assertStringStartsWith('SELECT', $conn->log[1]);
        $this->assertStringContainsString('FOR UPDATE', $conn->log[1]);
        $this->assertSame('UPSERT', $conn->log[2]);
        $this->assertSame('commit', $conn->log[3]);
        $this->assertCount(4, $conn->log);
        $this->assertSame([], $server->keyLocks, 'the lock must be released at COMMIT');
        $this->assertFalse($conn->inTxn);
    }

    public function testMarkChapterCompleteRollsBackWhenTheWriteFails(): void
    {
        $server = new FakeProgressServer();
        $server->rows[self::USER . '|' . self::BOOK] = self::baseRow();
        $server->failNextWrite = true;

        $conn = new FakeProgressConnection($server);
        $store = new AudiobookProgressStore($conn);

        $failed = null;
        try {
            $store->markChapterComplete(self::USER, self::BOOK, 7);
        } catch (Throwable $e) {
            $failed = $e;
        }

        $this->assertInstanceOf(RuntimeException::class, $failed, 'the write failure must rethrow');
        $this->assertStringContainsString('forced audiobook write failure', $failed->getMessage());
        $this->assertSame('begin', $conn->log[0]);
        $this->assertStringContainsString('FOR UPDATE', $conn->log[1]);
        $this->assertSame('UPSERT-FAILED', $conn->log[2], 'the failed write attempt is logged');
        $this->assertSame('rollback', $conn->log[3]);
        $this->assertCount(4, $conn->log);
        $this->assertNotContains('commit', $conn->log);
        $this->assertFalse($conn->inTxn, 'the aborted transaction must be closed');
        $this->assertSame([], $server->keyLocks, 'the lock must be released at ROLLBACK');
        // Half-merged blob never lands: chapter 7 is absent from the committed row.
        $this->assertSame('{"0":300000}', $server->rows[self::USER . '|' . self::BOOK]['completed_chapters']);
    }

    /**
     * @return array<string, mixed>
     */
    private static function baseRow(): array
    {
        return [
            'user_id' => self::USER,
            'audiobook_id' => self::BOOK,
            'position_ms' => 5000,
            'current_chapter_index' => 2,
            'completed_chapters' => '{"0":300000}',
            'percent_complete' => 10.5,
            'last_played_at' => time(),
        ];
    }

    /**
     * phlix-server-library-032 proof, transaction-order unit double:
     * two devices finishing DIFFERENT chapters, second one arriving while
     * the first's merge window is open.
     *
     * Device A's mark is staged mid-flight through the same statement
     * sequence markChapterComplete issues (BEGIN, locked read, upsert,
     * COMMIT) because the public method only exposes the atomic whole. With
     * the lock in place device B's own mark cannot slip its write between
     * A's read and A's write: B blocks at the locked read (the 1205
     * simulation), aborts honestly, and lands on retry AFTER A's commit —
     * over a blob that already contains A's completion, so both survive.
     *
     * Mutation teeth: strip `FOR UPDATE` from the store's locked read and
     * B is no longer blocked (its assertTrue goes red) and its stale-base
     * merge clobbers A's chapter — the exact pre-cure loss.
     */
    public function testLockedMarksSerializeAndKeepBothCompletions(): void
    {
        $server = new FakeProgressServer();
        $server->rows[self::USER . '|' . self::BOOK] = self::baseRow();

        $connA = new FakeProgressConnection($server);
        $connB = new FakeProgressConnection($server);
        $storeB = new AudiobookProgressStore($connB);

        // A is mid-mark: transaction open, row lock held, merge window live.
        $connA->beginTrans();
        $connA->query(
            'SELECT * FROM audiobook_progress WHERE user_id = ? AND audiobook_id = ? FOR UPDATE',
            [self::USER, self::BOOK]
        );

        // B's full mark arrives concurrently and must be serialized out.
        $blocked = false;
        try {
            $storeB->markChapterComplete(self::USER, self::BOOK, 2);
        } catch (Throwable $e) {
            $blocked = str_contains($e->getMessage(), 'Lock wait timeout exceeded');
            if (!$blocked) {
                throw $e;
            }
        }
        $this->assertTrue(
            $blocked,
            'B completed while A held the FOR UPDATE lock — the mark is not serialized (library-032)',
        );
        $this->assertSame('begin', $connB->log[0]);
        $this->assertStringContainsString(
            'FOR UPDATE',
            $connB->log[1],
            'the blocked mark stalls at its locked read and never reaches a write',
        );
        $this->assertSame('rollback', $connB->log[2], 'the blocked mark must close its transaction');
        $this->assertCount(3, $connB->log);
        $this->assertNotContains('UPSERT', $connB->log);

        // A finishes its merge (the upsert the store's saveProgress issues)
        // and commits; the commit is what releases the lock.
        $connA->query(
            'INSERT INTO audiobook_progress (user_id, audiobook_id, position_ms, current_chapter_index,'
            . ' completed_chapters, percent_complete, last_played_at) VALUES (?, ?, ?, ?, ?, ?, ?)'
            . ' ON DUPLICATE KEY UPDATE completed_chapters = new_row.completed_chapters',
            [self::USER, self::BOOK, 5000, 2, '{"0":300000,"1":5000}', 10.5, time()]
        );
        $connA->commitTrans();

        // B retries now that the lock is released; its locked read sees A's
        // committed completion and merges its own chapter on top.
        $storeB->markChapterComplete(self::USER, self::BOOK, 2);

        $completed = json_decode($server->rows[self::USER . '|' . self::BOOK]['completed_chapters'], true);
        $this->assertIsArray($completed);
        $this->assertArrayHasKey(0, $completed, 'the pre-existing completion was lost');
        $this->assertArrayHasKey(1, $completed, "device A's completion was clobbered (library-032)");
        $this->assertArrayHasKey(2, $completed, "device B's completion never landed");
    }

    /**
     * Sequential locked marks on a FRESH key keep both completions: each
     * transaction's buffered write is released at its commit, so the second
     * device's locked read sees the first device's row.
     */
    public function testMarksOnFreshKeyKeepBothCompletions(): void
    {
        $server = new FakeProgressServer();
        $connA = new FakeProgressConnection($server);
        $connB = new FakeProgressConnection($server);

        (new AudiobookProgressStore($connA))->markChapterComplete(self::USER, self::BOOK, 1);
        (new AudiobookProgressStore($connB))->markChapterComplete(self::USER, self::BOOK, 2);

        $completed = json_decode($server->rows[self::USER . '|' . self::BOOK]['completed_chapters'], true);
        $this->assertIsArray($completed);
        $this->assertSame([1, 2], array_keys($completed));
    }
}

/**
 * The in-memory "server" shared by {@see FakeProgressConnection} instances:
 * committed rows plus the FOR UPDATE lock table.
 */
final class FakeProgressServer
{
    /** @var array<string, array<string, mixed>> committed rows keyed by "user|book" */
    public array $rows = [];

    /** @var array<string, int> key => id of the connection holding its FOR UPDATE lock */
    public array $keyLocks = [];

    public bool $failNextWrite = false;

    public int $nextId = 1;
}

/**
 * In-memory stand-in for Workerman\MySQL\Connection modelling the three
 * behaviours the library-032 proof depends on:
 *  - SELECT ... FOR UPDATE is legal only inside a transaction, takes an
 *    exclusive per-key lock, and throws the MySQL 1205 "Lock wait timeout
 *    exceeded" message when another open transaction already holds it;
 *  - writes issued inside a transaction are buffered and become visible only
 *    at commit; outside a transaction they autocommit (the pre-cure shape);
 *  - rollback discards the buffer and releases the locks.
 *
 * A locked read of an absent key takes the same exclusive key lock. Real
 * MySQL takes a gap lock there instead, and racing first-marks of one fresh
 * key deadlock (1213) with one loser aborting honestly — the posture
 * documented in the store; the real-DB sibling test
 * (tests/Integration/Media/Library/AudiobookProgressStoreLockRaceRealDbTest.php)
 * exercises the true engine shape.
 */
final class FakeProgressConnection extends Connection
{
    public int $id;

    public bool $inTxn = false;

    /** @var list<string> ordered protocol events (begin/commit/rollback, SELECT statements, UPSERT) */
    public array $log = [];

    /** @var array<string, array<string, mixed>> writes buffered until COMMIT */
    private array $buffer = [];

    /** @var array<string, true> keys locked by this transaction */
    private array $myLocks = [];

    public function __construct(public FakeProgressServer $server)
    {
        $this->id = $server->nextId++;
    }

    #[\Override]
    public function beginTrans()
    {
        $this->log[] = 'begin';
        $this->inTxn = true;
        $this->buffer = [];
        $this->myLocks = [];

        return true;
    }

    #[\Override]
    public function commitTrans()
    {
        $this->log[] = 'commit';
        foreach ($this->buffer as $key => $row) {
            $this->server->rows[$key] = $row;
        }
        $this->buffer = [];
        $this->releaseLocks();
        $this->inTxn = false;

        return true;
    }

    #[\Override]
    public function rollBackTrans()
    {
        $this->log[] = 'rollback';
        $this->buffer = [];
        $this->releaseLocks();
        $this->inTxn = false;

        return true;
    }

    /**
     * @param mixed $query
     * @param mixed $params
     * @param mixed $fetchmode
     * @return mixed
     */
    #[\Override]
    public function query($query = '', $params = null, $fetchmode = PDO::FETCH_ASSOC)
    {
        $sql = trim((string) $query);
        $upper = strtoupper($sql);

        if (str_starts_with($upper, 'SELECT')) {
            $this->log[] = $sql;
            [$user, $book] = (array) $params;
            $key = $user . '|' . $book;

            if (str_contains($upper, 'FOR UPDATE')) {
                if (!$this->inTxn) {
                    throw new RuntimeException("locked read issued outside a transaction: $sql");
                }
                $holder = $this->server->keyLocks[$key] ?? null;
                if ($holder !== null && $holder !== $this->id) {
                    throw new RuntimeException(
                        'SQLSTATE[HY000]: General error: 1205 Lock wait timeout exceeded; try restarting transaction'
                    );
                }
                $this->server->keyLocks[$key] = $this->id;
                $this->myLocks[$key] = true;
            }

            $row = $this->buffer[$key] ?? $this->server->rows[$key] ?? null;

            return $row === null ? [] : [$row];
        }

        if (str_starts_with($upper, 'INSERT')) {
            if ($this->server->failNextWrite) {
                $this->server->failNextWrite = false;
                $this->log[] = 'UPSERT-FAILED';
                throw new RuntimeException('SQLSTATE[HY000]: General error: forced audiobook write failure');
            }
            $this->log[] = 'UPSERT';
            [$user, $book, $positionMs, $chapterIndex, $completedJson, $percent, $lastPlayed] = (array) $params;
            $key = $user . '|' . $book;
            $row = [
                'user_id' => $user,
                'audiobook_id' => $book,
                'position_ms' => $positionMs,
                'current_chapter_index' => $chapterIndex,
                'completed_chapters' => $completedJson,
                'percent_complete' => $percent,
                'last_played_at' => $lastPlayed,
            ];
            if ($this->inTxn) {
                $this->buffer[$key] = $row;
            } else {
                // Autocommit shape (the pre-cure write path).
                $this->server->rows[$key] = $row;
            }

            return [[]];
        }

        throw new RuntimeException("unexpected SQL in fake connection: $sql");
    }

    private function releaseLocks(): void
    {
        foreach (array_keys($this->myLocks) as $key) {
            if (($this->server->keyLocks[$key] ?? null) === $this->id) {
                unset($this->server->keyLocks[$key]);
            }
        }
        $this->myLocks = [];
    }
}
