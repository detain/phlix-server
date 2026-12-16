<?php

/**
 * Phlix media server component: Database.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Common\Database;

use Phlix\Common\Database\PooledMySQLConnection;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

/**
 * S-server-platform-11 — round-trip-count pins for the idle-age probe gate.
 *
 * The finding (phlix-server-platform-020): every pooled borrow used to pay a
 * SELECT 1 liveness-probe round-trip on BOTH idle arms of acquire(), doubling
 * the hot-path cost now that S339 lazy-return makes the non-empty-idle arm the
 * norm. The gate: a connection parked in the idle channel for less than
 * $probeIdleThresholdSeconds skips the probe — it was in successful use inside
 * that window, and a death inside the fresh window is recovered transparently
 * by the lease-level gone-away replay (PhlixMySQLConnection::execute(),
 * error 2006/2013) and the vendor beginTrans() reconnect arm. Parked AT or
 * past the threshold the probe fires exactly as before, so stale idle-timeout/
 * failover deaths still evict. 0.0 restores the historic always-probe
 * behaviour.
 *
 * These pins drive real coroutines in-process (the established pattern of
 * PooledMySQLConnectionTest: Swoole\Coroutine\go + Swoole\Event::wait between
 * phases so the lease always lands in the idle channel via the exit defer),
 * counting SELECT 1 round-trips per borrow on a fake connection that logs
 * probes.
 */
final class PooledMySQLConnectionIdleProbeGateTest extends TestCase
{
    /**
     * Build a pool under test with an explicit probe-gate threshold.
     *
     * @param \Closure():Connection $factory
     */
    private function pool(
        \Closure $factory,
        int $maxSize,
        float $acquireTimeout,
        float $probeIdleThresholdSeconds
    ): PooledMySQLConnection {
        return new PooledMySQLConnection(
            'h',
            3306,
            'u',
            'p',
            'db',
            $maxSize,
            'utf8mb4',
            $factory,
            $acquireTimeout,
            $probeIdleThresholdSeconds
        );
    }

    /**
     * Factory of fakes that count SELECT 1 liveness probes per connection.
     *
     * @param list<object{alive: bool, closes: int, probeCount: int, ownLog: list<string>}> $created
     */
    private function probeCountingFactory(array &$created): \Closure
    {
        return static function () use (&$created): Connection {
            $conn = new class extends Connection {
                public bool $alive = true;
                public int $closes = 0;
                public int $probeCount = 0;
                /** @var list<string> */
                public array $ownLog = [];

                public function __construct()
                {
                    // Deliberately NOT calling parent::__construct() — no real
                    // socket, mirroring PooledMySQLConnection itself.
                }

                /**
                 * @param string                         $query
                 * @param array<int|string, mixed>|null   $params
                 * @param int                             $fetchmode
                 * @return mixed
                 */
                #[\Override]
                public function query($query = '', $params = null, $fetchmode = \PDO::FETCH_ASSOC)
                {
                    $this->ownLog[] = 'query:' . $query;
                    if ($query === 'SELECT 1') {
                        $this->probeCount++;
                        if (!$this->alive) {
                            throw new \RuntimeException('server has gone away');
                        }
                        return [['1' => 1]];
                    }
                    return [];
                }

                #[\Override]
                public function closeConnection(): void
                {
                    $this->closes++;
                }
            };
            $created[] = $conn;
            return $conn;
        };
    }

    /**
     * Fresh non-blocking idle arm: a connection returned from use less than
     * the threshold ago is leased again with ZERO probe round-trips (the
     * historic code paid exactly one per borrow).
     */
    #[RequiresPhpExtension('swoole')]
    public function testFreshIdleReturnIsLeasedWithoutProbeRoundTrip(): void
    {
        if (!extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole extension required');
        }

        /** @var list<object{alive: bool, closes: int, probeCount: int, ownLog: list<string>}> $created */
        $created = [];
        $pool = $this->pool($this->probeCountingFactory($created), 1, 10.0, 1.0);

        // Coroutine A leases the only connection and ends; the exit defer
        // parks it in the idle channel (stamp attached at the push).
        \Swoole\Coroutine\go(static function () use ($pool): void {
            $pool->query('SELECT A');
        });
        \Swoole\Event::wait();
        self::assertCount(1, $created, 'coroutine A must have opened exactly one connection');

        // Coroutine B arrives microseconds later: the pop is FRESH, the gate
        // skips the probe, and the same connection is re-leased.
        \Swoole\Coroutine\go(static function () use ($pool): void {
            $pool->query('SELECT B');
        });
        \Swoole\Event::wait();

        self::assertCount(1, $created, 'the fresh idle connection must be re-leased, not replaced');
        self::assertSame(
            0,
            $created[0]->probeCount,
            'a borrow of a freshly-returned connection must pay ZERO SELECT 1 round-trips (S-server-platform-11)'
        );
        self::assertContains('query:SELECT B', $created[0]->ownLog, 'B must run on the reused connection');
    }

    /**
     * Stale non-blocking idle arm: once the park outlives the threshold the
     * probe fires again — exactly once, and the healthy connection is still
     * reused (the gate costs one round-trip per stale borrow, no eviction).
     */
    #[RequiresPhpExtension('swoole')]
    public function testStaleIdleReturnIsProbedExactlyOnceAndReused(): void
    {
        if (!extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole extension required');
        }

        /** @var list<object{alive: bool, closes: int, probeCount: int, ownLog: list<string>}> $created */
        $created = [];
        $pool = $this->pool($this->probeCountingFactory($created), 1, 10.0, 0.05);

        \Swoole\Coroutine\go(static function () use ($pool): void {
            $pool->query('SELECT A');
        });
        \Swoole\Event::wait();

        // Park the connection well past the 50 ms threshold (wall-clock nap
        // between the phase drains — deterministic, unlike in-loop delays).
        usleep(120_000);

        \Swoole\Coroutine\go(static function () use ($pool): void {
            $pool->query('SELECT B');
        });
        \Swoole\Event::wait();

        self::assertCount(1, $created, 'the alive stale connection must be re-leased, not replaced');
        self::assertSame(
            1,
            $created[0]->probeCount,
            'a stale idle borrow must pay exactly one SELECT 1 round-trip (probe preserved past the gate)'
        );
        self::assertContains('query:SELECT 1', $created[0]->ownLog);
        self::assertContains('query:SELECT B', $created[0]->ownLog);
    }

    /**
     * Behaviour parity with the gate ON: a connection that died while parked
     * STALE (past the threshold) is still detected by the probe, closed, and
     * replaced — the eviction guarantee of the historic pins survives the
     * fresh-skip.
     */
    #[RequiresPhpExtension('swoole')]
    public function testStaleDeadIdleReturnIsStillRetiredAndReplaced(): void
    {
        if (!extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole extension required');
        }

        /** @var list<object{alive: bool, closes: int, probeCount: int, ownLog: list<string>}> $created */
        $created = [];
        $pool = $this->pool($this->probeCountingFactory($created), 1, 10.0, 0.05);

        \Swoole\Coroutine\go(static function () use ($pool): void {
            $pool->query('SELECT A');
        });
        \Swoole\Event::wait();

        usleep(120_000); // park age >= 2x threshold
        // S128 idiom: the object shape is read-only to PHPStan; killing the
        // connection while it sits parked IS the simulation.
        // @phpstan-ignore assign.propertyReadOnly
        $created[0]->alive = false;

        \Swoole\Coroutine\go(static function () use ($pool): void {
            $pool->query('SELECT B');
        });
        \Swoole\Event::wait();

        self::assertCount(2, $created, 'the stale corpse must be replaced by a fresh connection');
        self::assertSame(1, $created[0]->probeCount, 'the stale borrow must have probed the corpse once');
        self::assertSame(1, $created[0]->closes, 'the evicted corpse must be closeConnection()d (FD-churn law)');
        self::assertNotContains('query:SELECT B', $created[0]->ownLog, 'the corpse must never serve a statement');
        self::assertContains('query:SELECT B', $created[1]->ownLog, 'B must run on the replacement');
        self::assertSame(0, $created[1]->probeCount, 'a fresh-from-factory lease is never probed');
    }

    /**
     * Fresh BLOCKING arm: a waiter woken by the push that returns the only
     * connection wakes effectively AT the push, so its pop is fresh by
     * construction and skips the probe (the TXMUTEX-A A6 pin keeps the same
     * arm's corpse retirement under an explicit always-probe threshold).
     */
    #[RequiresPhpExtension('swoole')]
    public function testConnectionWokenFromBlockingPopIsFreshAndSkipsProbe(): void
    {
        if (!extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole extension required');
        }

        /** @var list<object{alive: bool, closes: int, probeCount: int, ownLog: list<string>}> $created */
        $created = [];
        $pool = $this->pool($this->probeCountingFactory($created), 1, 2.0, 1.0);
        $handoff = new \Swoole\Coroutine\Channel(1);

        // A leases the only connection, signals B, and keeps holding until B
        // is parked in the exhausted pop; A's exit then pushes the connection,
        // which resumes B within the same scheduler beat (idle age ~ 0).
        \Swoole\Coroutine\go(static function () use ($pool, $handoff): void {
            $pool->query('SELECT A');
            $handoff->push(1);
            \Swoole\Coroutine::sleep(0.08);
        });
        \Swoole\Coroutine\go(static function () use ($pool, $handoff): void {
            $handoff->pop(1.0);
            \Swoole\Coroutine::sleep(0.02); // ensure B is parked in pop() before A exits
            $pool->query('SELECT B');
        });
        \Swoole\Event::wait();

        self::assertCount(1, $created, 'B must wake onto the returned connection, not open a replacement');
        self::assertSame(
            0,
            $created[0]->probeCount,
            'the woken blocking-arm borrow is fresh and must skip the SELECT 1 round-trip (S-server-platform-11)'
        );
        self::assertContains('query:SELECT B', $created[0]->ownLog, 'B must run on the woken connection');
    }

    /**
     * Explicit threshold 0.0 (and negative, clamped) restores the historic
     * always-probe parity: the same fresh borrow that skipped above pays one
     * probe here. These are the arms the legacy dead-idle pins (eviction +
     * TXMUTEX-A A6) now run under.
     */
    #[RequiresPhpExtension('swoole')]
    public function testZeroThresholdRestoresAlwaysProbeParity(): void
    {
        if (!extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole extension required');
        }

        foreach ([0.0, -5.0] as $threshold) {
            /** @var list<object{alive: bool, closes: int, probeCount: int, ownLog: list<string>}> $created */
            $created = [];
            $pool = $this->pool($this->probeCountingFactory($created), 1, 10.0, $threshold);

            \Swoole\Coroutine\go(static function () use ($pool): void {
                $pool->query('SELECT A');
            });
            \Swoole\Event::wait();

            \Swoole\Coroutine\go(static function () use ($pool): void {
                $pool->query('SELECT B');
            });
            \Swoole\Event::wait();

            self::assertCount(1, $created, "threshold {$threshold}: the idle connection must be reused");
            self::assertSame(
                1,
                $created[0]->probeCount,
                "threshold {$threshold} must restore the historic one-probe-per-borrow behaviour"
            );
        }
    }
}
