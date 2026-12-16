<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Access;

use PHPUnit\Framework\TestCase;
use Phlix\Access\StreamSessionService;
use Phlix\Common\Database\PhlixMySQLConnection;
use Phlix\Tests\Support\Database\IntegrationDbGuard;
use Phlix\Tests\Support\Database\RequiresRealDatabase;
use ReflectionProperty;
use RuntimeException;
use Throwable;
use Workerman\MySQL\Connection;
use Workerman\Worker;

/**
 * Unit tests for the per-session stream heartbeat timer accounting (SV-0.5).
 *
 * Verifies the heartbeat timer is one-shot, keyed + deduped per session, torn
 * down on stream release, and does not accumulate across many start/stop cycles.
 */
class StreamSessionServiceTest extends TestCase
{
    use RequiresRealDatabase;

    /** @var array<int, Worker> */
    private array $savedWorkers = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        // S266: snapshot the process-global Worker registry BEFORE registering
        // our bare worker, so tearDown hands it back untouched. A leaked Worker
        // is what made Workerman\Timer::add() order-dependent for the six
        // LiveTv/Relay cases across the estate (±6 skips between seeds).
        $this->savedWorkers = Worker::getAllWorkers();

        // Workerman\Timer::add() throws unless at least one Worker exists in the
        // process. Construct a bare (non-listening) worker so the timer subsystem
        // is usable under PHPUnit's SIGALRM-scheduler path.
        if (!Worker::getAllWorkers()) {
            new Worker();
        }
    }

    #[\Override]
    protected function tearDown(): void
    {
        $workers = new ReflectionProperty(Worker::class, 'workers');
        $workers->setValue(null, $this->savedWorkers);
        parent::tearDown();
    }

    /**
     * Build a service with a stubbed DB connection.
     */
    private function service(): StreamSessionService
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);

        return new StreamSessionService($db);
    }

    public function testHeartbeatTimerIsKeyedDedupedAndSelfClearing(): void
    {
        $service = $this->service();
        $this->assertSame(0, $service->activeHeartbeatTimerCount());

        $service->registerHeartbeatTimer('sess-a');
        $this->assertSame(1, $service->activeHeartbeatTimerCount());

        // Dedup: a second request for the same session must NOT add a second timer.
        $service->registerHeartbeatTimer('sess-a');
        $this->assertSame(1, $service->activeHeartbeatTimerCount());

        $service->registerHeartbeatTimer('sess-b');
        $this->assertSame(2, $service->activeHeartbeatTimerCount());

        // One-shot: firing clears the session's own slot (so it can be re-armed),
        // leaving the other session's timer intact.
        $service->onHeartbeatTimerFired('sess-a');
        $this->assertSame(1, $service->activeHeartbeatTimerCount());

        // Refresh: the session can be re-armed after its one-shot timer fired.
        $service->registerHeartbeatTimer('sess-a');
        $this->assertSame(2, $service->activeHeartbeatTimerCount());

        // Teardown: releasing a stream cancels its heartbeat timer.
        $service->releaseStream('sess-a');
        $service->releaseStream('sess-b');
        $this->assertSame(0, $service->activeHeartbeatTimerCount());
    }

    public function testTimerFiringRefreshesHeartbeat(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->with($this->stringContains('UPDATE active_streams'), ['sess-x'])
            ->willReturn([]);

        $service = new StreamSessionService($db);
        $service->registerHeartbeatTimer('sess-x');
        $this->assertSame(1, $service->activeHeartbeatTimerCount());

        // The one-shot callback refreshes last_heartbeat_at and clears its slot.
        $service->onHeartbeatTimerFired('sess-x');
        $this->assertSame(0, $service->activeHeartbeatTimerCount());
    }

    public function testNoTimerLeakAcrossManyStreamStartStopCycles(): void
    {
        $service = $this->service();
        $baseline = $service->activeHeartbeatTimerCount();

        $sessionCount = 100;

        for ($i = 0; $i < $sessionCount; $i++) {
            $sessionId = 'sess-' . $i;
            // Simulate many requests per session (e.g. every HLS segment fetch).
            // Dedup must keep this to a single timer per session, not one per call.
            $service->registerHeartbeatTimer($sessionId);
            $service->registerHeartbeatTimer($sessionId);
            $service->registerHeartbeatTimer($sessionId);
        }

        // One timer per session despite three registrations each.
        $this->assertSame($baseline + $sessionCount, $service->activeHeartbeatTimerCount());

        for ($i = 0; $i < $sessionCount; $i++) {
            $service->releaseStream('sess-' . $i);
        }

        // Active-timer count returns to baseline: no per-request accumulation.
        $this->assertSame($baseline, $service->activeHeartbeatTimerCount());
    }

    /**
     * 🔴 S131 — `'0'` is what a SUCCESSFUL write returns here, and it is FALSY.
     *
     * `updateStreamLimit()` issues an `INSERT … ON DUPLICATE KEY UPDATE` into
     * `profile_stream_limits`, whose primary key is `profile_id CHAR(36)` with
     * no `AUTO_INCREMENT` (`migrations/063_device_stream_limits.sql:6-11`). So
     * `PDO::lastInsertId()` — which is what
     * `Workerman\MySQL\Connection::query()` returns for an INSERT that affected
     * rows — answers the string `'0'`.
     *
     * `'0'` is falsy in PHP. Rewriting this method as `return (bool) $result;`
     * or `return !WriteResult::wroteNothing($result);` reports every real
     * update as a failure. This test is the tripwire on that.
     *
     * @return void
     */
    public function testUpdateStreamLimitTreatsTheFalsyStringZeroAsSuccess(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn('0');

        $service = new StreamSessionService($db);

        $this->assertTrue(
            $service->updateStreamLimit('profile-1', 3, 8000),
            "'0' is lastInsertId() on a CHAR(36)-PK table — a SUCCESSFUL write. "
            . 'A falsy or wroteNothing() test here reports every real update as a failure.'
        );
    }

    /**
     * ⚠ S131 — `null` is ALSO success here, and this is the one insert-result
     * site in the repo where the shared strict helper is the WRONG predicate.
     *
     * Measured against real MySQL 8 (S96 review r3): an
     * `INSERT … ON DUPLICATE KEY UPDATE` whose values are already current
     * affects **0 rows**, and the client answers `null`. That means "the row
     * already says exactly what you asked for" — success, not failure.
     *
     * So `return !WriteResult::wroteNothing($result);` — which reads like the
     * obvious completion of S131 — is a REGRESSION: it makes an idempotent
     * PUT to `/api/v1/profiles/{id}/stream-limits` report a failed update.
     * This test exists to redden that, not to bless it.
     *
     * @return void
     */
    public function testUpdateStreamLimitTreatsANoOpUpsertAsSuccessNotFailure(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn(null);

        $service = new StreamSessionService($db);

        $this->assertTrue(
            $service->updateStreamLimit('profile-1', 3, 8000),
            'an ON DUPLICATE KEY UPDATE whose values are already current returns null '
            . '(measured, real MySQL 8) — the limit IS what was asked for, so this is success'
        );
    }

    /**
     * S131 — `cleanupStaleStreams()` is a DELETE, and its `@return int` used to
     * be a lie.
     *
     * The client returns `rowCount()` for a `delete` — an int — so the method
     * must report that count. It used to read `return $result !== false ? 1 : 0;`,
     * which reported `1` for every sweep no matter how many rows it removed,
     * and could never report `0` (the client has no `return false`).
     *
     * @return void
     */
    public function testCleanupStaleStreamsReportsTheRowCountItActuallyDeleted(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn(7);

        $service = new StreamSessionService($db);

        $this->assertSame(
            7,
            $service->cleanupStaleStreams(),
            'a DELETE returns rowCount(); the documented "number of stale streams removed" '
            . 'must be that number, not a constant 1'
        );
    }

    /**
     * S131 — and a sweep that removed nothing must report `0`, not `1`.
     *
     * @return void
     */
    public function testCleanupStaleStreamsReportsZeroWhenNothingWasStale(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn(0);

        $service = new StreamSessionService($db);

        $this->assertSame(0, $service->cleanupStaleStreams());
    }

    /**
     * S131 — a non-int result (the `null` shape from
     * {@see \Phlix\Shared\Database\WriteResult} trap 3, where a reformat hides
     * the leading `DELETE` keyword from the client's keyword match) degrades to
     * `0` rather than crashing on a bad cast.
     *
     * @return void
     */
    public function testCleanupStaleStreamsDegradesToZeroWhenTheResultIsNotACount(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn(null);

        $service = new StreamSessionService($db);

        $this->assertSame(0, $service->cleanupStaleStreams());
    }

    /**
     * A profile at its limit whose only occupant is a DEAD row (heartbeat long
     * past the 60 s window) must still admit a new device: the stale sweep has
     * to run BEFORE the limit count. It used to run after a pre-sweep count
     * that already returned false, so the sweep was unreachable and the
     * profile stayed locked out with 429 until some other path cleaned up
     * (observed live: one row 80 min stale held a limit-1 profile's only slot).
     *
     * @return void
     */
    public function testRegisterStreamSweepsStaleRowsBeforeEnforcingTheLimit(): void
    {
        $swept = false;
        $inserted = false;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function (string $sql) use (&$swept, &$inserted): mixed {
                if (str_starts_with($sql, 'SELECT 1 FROM active_streams')) {
                    return []; // this session is new
                }
                if (str_starts_with($sql, 'SELECT * FROM profile_stream_limits')) {
                    return [['profile_id' => 'p-1', 'max_concurrent_streams' => 1]];
                }
                if (str_starts_with($sql, 'DELETE FROM active_streams WHERE last_heartbeat_at')) {
                    $swept = true;
                    return 1;
                }
                if (str_starts_with($sql, 'SELECT COUNT(*)')) {
                    // one stale row until the sweep removes it
                    return [['cnt' => $swept ? 0 : 1]];
                }
                if (str_starts_with($sql, 'INSERT INTO active_streams')) {
                    $inserted = true;
                    // The conditional insert (auth-023) writes a row: the vendored
                    // client answers a successful INSERT on an AUTO_INCREMENT table
                    // with the new id as a numeric string.
                    return '7';
                }
                return [];
            }
        );

        $service = new StreamSessionService($db);

        $this->assertTrue($service->registerStream('p-1', 'dev-new', 'sess-new'));
        $this->assertTrue($swept, 'the stale sweep must run before the limit is enforced');
        $this->assertTrue($inserted);
    }

    /**
     * auth-017: the heartbeat write runs on a Workerman Timer callback. An
     * uncaught throw there escapes into the event loop and takes the whole HTTP
     * worker down, so the callback must contain it — and still release the
     * session's timer slot, because that release (BEFORE the write) is what
     * makes swallowing cost at most one heartbeat instead of a wedged slot.
     */
    public function testHeartbeatTimerFaultIsContainedAndTheWorkerSurvives(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')
            ->willReturnCallback(
                static function (string $sql): mixed {
                    if (str_starts_with($sql, 'UPDATE active_streams')) {
                        throw new RuntimeException('MySQL server has gone away');
                    }
                    return [];
                }
            );

        $service = new StreamSessionService($db);
        $service->registerHeartbeatTimer('sess-boom');
        $this->assertSame(1, $service->activeHeartbeatTimerCount());

        // The throw must not propagate out of the timer callback...
        $service->onHeartbeatTimerFired('sess-boom');

        // ...and the slot must still be released: re-arming afterwards works.
        $this->assertSame(0, $service->activeHeartbeatTimerCount());
        $service->registerHeartbeatTimer('sess-boom');
        $this->assertSame(1, $service->activeHeartbeatTimerCount());
    }

    /**
     * auth-023: the registration write is a CONDITIONAL insert — the limit is
     * re-checked inside the statement, and a zero-row answer (the vendored
     * client's `null` for an insert that wrote nothing) is a refusal. The mock
     * hands back the refusal shape; the old check-then-insert code wrote
     * unconditionally and returned true here (red at the parent).
     */
    public function testRegisterStreamRefusesWhenTheConditionalInsertWritesNothing(): void
    {
        /** @var string|null $insertSql */
        $insertSql = null;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function (string $sql) use (&$insertSql): mixed {
                if (str_starts_with($sql, 'SELECT 1 FROM active_streams')) {
                    return [];
                }
                if (str_starts_with($sql, 'SELECT * FROM profile_stream_limits')) {
                    return [['profile_id' => 'p-1', 'max_concurrent_streams' => 1]];
                }
                if (str_starts_with($sql, 'DELETE FROM active_streams WHERE last_heartbeat_at')) {
                    return 0;
                }
                if (str_starts_with($sql, 'SELECT COUNT(*)')) {
                    return [['cnt' => 0]];
                }
                if (str_starts_with($sql, 'INSERT INTO active_streams')) {
                    $insertSql = $sql;
                    return null; // zero rows written: the race was lost
                }
                return [];
            }
        );

        $service = new StreamSessionService($db);

        $this->assertFalse($service->registerStream('p-1', 'dev-lost', 'sess-lost'));
        $this->assertIsString($insertSql);
        $this->assertStringContainsString('SELECT', (string) $insertSql);
        $this->assertStringContainsString('COUNT(*)', (string) $insertSql);
        $this->assertStringNotContainsString('VALUES', (string) $insertSql);
        $this->assertFalse(
            $this->memoContains($service, 'sess-lost'),
            'a refused registration must not enter the memo'
        );
    }

    /**
     * auth-023, the winning side: a conditional insert that wrote a row answers
     * with the new AUTO_INCREMENT id as a numeric string — truthy, and NOT
     * `wroteNothing` — so registration succeeds and the memo records it.
     */
    public function testRegisterStreamSucceedsWhenTheConditionalInsertWritesARow(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function (string $sql): mixed {
                if (str_starts_with($sql, 'SELECT 1 FROM active_streams')) {
                    return [];
                }
                if (str_starts_with($sql, 'SELECT * FROM profile_stream_limits')) {
                    return [['profile_id' => 'p-1', 'max_concurrent_streams' => 1]];
                }
                if (str_starts_with($sql, 'DELETE FROM active_streams WHERE last_heartbeat_at')) {
                    return 0;
                }
                if (str_starts_with($sql, 'SELECT COUNT(*)')) {
                    return [['cnt' => 0]];
                }
                if (str_starts_with($sql, 'INSERT INTO active_streams')) {
                    return '7';
                }
                return [];
            }
        );

        $service = new StreamSessionService($db);

        $this->assertTrue($service->registerStream('p-1', 'dev-win', 'sess-win'));
        $this->assertTrue($this->memoContains($service, 'sess-win'));
    }

    /**
     * auth-023, REAL MySQL: two workers whose ordinary reads both passed the
     * pre-count must never both land a row. Staged deterministically: worker A
     * registers uncommitted; worker B opens its REPEATABLE READ snapshot BEFORE
     * A commits (so B's ordinary reads still see zero rows — the exact state
     * the check-then-insert race exploited); A commits; B registers on its
     * stale snapshot. The conditional insert re-reads under locks, sees A's
     * committed row, writes nothing, and B is refused. The pre-fix plain
     * `INSERT ... VALUES` wrote unconditionally and left TWO rows against a
     * limit of ONE (red at the parent).
     */
    public function testConcurrentRegistrationOnRealMysqlNeverExceedsTheLimit(): void
    {
        $this->requireHealthyDatabase('the registration-race leg needs a real MySQL.');

        $host = IntegrationDbGuard::host();
        $port = IntegrationDbGuard::port();
        $user = (string) (getenv('DB_USER') ?: 'root');
        $password = (string) (getenv('DB_PASSWORD') ?: '');
        $base = (string) (getenv('DB_DATABASE') ?: 'phlix_test');
        $scratch = 'phlix_s21_' . bin2hex(random_bytes(4));

        $admin = new PhlixMySQLConnection($host, $port, $user, $password, $base);
        try {
            $admin->query('SELECT 1');
        } catch (Throwable $e) {
            $this->markTestSkipped("base database '{$base}' is not present on this box: " . $e->getMessage());
        }

        $admin->query("CREATE DATABASE `{$scratch}`");

        $beganA = false;
        $beganB = false;
        /** @var ?PhlixMySQLConnection $connA */
        $connA = null;
        /** @var ?PhlixMySQLConnection $connB */
        $connB = null;

        try {
            $setup = new PhlixMySQLConnection($host, $port, $user, $password, $scratch);
            $setup->query(
                'CREATE TABLE profile_stream_limits ('
                . ' profile_id CHAR(36) PRIMARY KEY,'
                . ' max_concurrent_streams INT UNSIGNED NOT NULL DEFAULT 1,'
                . ' max_total_bandwidth_kbps INT UNSIGNED NULL,'
                . ' updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP'
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
            );
            $setup->query(
                'CREATE TABLE active_streams ('
                . ' id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY,'
                . ' profile_id CHAR(36) NOT NULL,'
                . ' device_id VARCHAR(100) NOT NULL,'
                . ' session_id VARCHAR(100) NOT NULL,'
                . ' started_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,'
                . ' last_heartbeat_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,'
                . " stream_type ENUM('direct','transcode','relay') NOT NULL DEFAULT 'direct',"
                . ' INDEX idx_profile_session (profile_id, session_id),'
                . ' INDEX idx_heartbeat (last_heartbeat_at)'
                . ') ENGINE=InnoDB DEFAULT CHARSET=utf8mb4'
            );
            $setup->query(
                'INSERT INTO profile_stream_limits (profile_id, max_concurrent_streams) VALUES (?, ?)',
                ['p-1', 1],
            );

            // Assertions run AFTER the finally block: a red conviction must
            // never strand an open transaction, or the scratch DROP below
            // waits on the metadata lock forever.
            $connA = new PhlixMySQLConnection($host, $port, $user, $password, $scratch);
            $connB = new PhlixMySQLConnection($host, $port, $user, $password, $scratch);
            $serviceA = new StreamSessionService($connA);
            $serviceB = new StreamSessionService($connB);

            // Worker A registers; its row is not committed yet.
            $connA->beginTrans();
            $beganA = true;
            $registeredA = $serviceA->registerStream('p-1', 'dev-a', 'sess-a');

            // Worker B's snapshot is pinned BEFORE A commits.
            $connB->beginTrans();
            $beganB = true;
            /** @var array<array<string, mixed>> $bSnapshot */
            $bSnapshot = $connB->query('SELECT COUNT(*) AS cnt FROM active_streams WHERE profile_id = ?', ['p-1']);
            $snapshotCount = (string) $bSnapshot[0]['cnt'];

            $connA->commitTrans();
            $beganA = false;

            // B still passes its pre-count on the stale snapshot; the
            // conditional insert is the gate: A's committed row => refusal.
            $registeredB = $serviceB->registerStream('p-1', 'dev-b', 'sess-b');
            $connB->commitTrans();
            $beganB = false;

            /** @var array<array<string, mixed>> $committed */
            $committed = $connB->query('SELECT COUNT(*) AS cnt FROM active_streams WHERE profile_id = ?', ['p-1']);
            $finalCount = (string) $committed[0]['cnt'];
        } finally {
            if ($connA !== null && $beganA) {
                $connA->commitTrans();
            }
            if ($connB !== null && $beganB) {
                $connB->commitTrans();
            }
            $admin->query("DROP DATABASE `{$scratch}`");
        }

        $this->assertTrue($registeredA, 'worker A must win the free slot');
        $this->assertSame('0', $snapshotCount, "B's snapshot must predate A's commit");
        $this->assertFalse(
            $registeredB,
            'two workers both passing the pre-count must not both be admitted'
        );
        $this->assertSame(
            '1',
            $finalCount,
            'two workers racing the same slot must never exceed the limit'
        );
    }

    /**
     * Read the per-instance registration memo (private by design; the memo
     * pins in StreamRegistrationMemoTest reflect into it the same way).
     */
    private function memoContains(StreamSessionService $service, string $sessionId): bool
    {
        $property = new ReflectionProperty($service, 'registeredNs');
        /** @var array<string, array<string, mixed>> $memo */
        $memo = $property->getValue($service);

        return isset($memo[$sessionId]);
    }

    /**
     * E-09 cohort-5b oracle: the seven column grammars of
     * getActiveStreamsForProfile() across the driver-reachable domain. The
     * RowMap folds (intFromNumeric + strict str defaults) are value-identical
     * here: isset() collapses into the accessors' missing/NULL arms, and a
     * value-NULL never passes isset() to reach the is_string() arm either.
     * Green before AND after the fold — that is the proof.
     */
    public function testGetActiveStreamsColumnGrammars(): void
    {
        $full = [
            'id' => '42',
            'profile_id' => 'p-1',
            'device_id' => 'd-1',
            'session_id' => 's-1',
            'started_at' => '2026-01-01 00:00:00',
            'last_heartbeat_at' => '2026-01-01 00:00:05',
            'stream_type' => 'hls',
        ];

        $vectors = [
            [$full, 42, 'p-1', 'd-1', 's-1', '2026-01-01 00:00:00', '2026-01-01 00:00:05', 'hls'],
            [['id' => 7], 7, '', '', '', '', '', 'direct'],
            [['id' => '7.9'], 7, '', '', '', '', '', 'direct'],
            [['id' => 'abc'], 0, '', '', '', '', '', 'direct'],
            [['id' => null], 0, '', '', '', '', '', 'direct'],
            [[], 0, '', '', '', '', '', 'direct'],
            [
                array_merge($full, ['profile_id' => 5, 'stream_type' => null]),
                42, '', 'd-1', 's-1', '2026-01-01 00:00:00', '2026-01-01 00:00:05', 'direct',
            ],
        ];

        foreach ($vectors as $i => [$row, $id, $profileId, $deviceId, $sessionId, $startedAt, $heartbeat, $type]) {
            $db = $this->createMock(Connection::class);
            $db->method('query')->willReturn([$row]);

            $streams = (new StreamSessionService($db))->getActiveStreamsForProfile('p-1');

            $this->assertCount(1, $streams, 'vector ' . $i);
            $this->assertSame(
                [
                    'id' => $id,
                    'profile_id' => $profileId,
                    'device_id' => $deviceId,
                    'session_id' => $sessionId,
                    'started_at' => $startedAt,
                    'last_heartbeat_at' => $heartbeat,
                    'stream_type' => $type,
                ],
                $streams[0],
                'vector ' . $i
            );
        }
    }
}
