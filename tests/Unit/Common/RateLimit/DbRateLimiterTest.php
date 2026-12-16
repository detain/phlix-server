<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Common\RateLimit;

use Phlix\Common\RateLimit\DbRateLimiter;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

/**
 * Behaviour tests for {@see DbRateLimiter} — the shared, DB-backed per-surface
 * limiter (SV-4.15 sub-step e, table `rate_limit_buckets`, migration 085).
 *
 * The DB is driven by a behavioural fake ({@see makeFakeDb()}) that models the
 * `rate_limit_buckets` table AND the read-through wire protocol shipped by
 * S-server-platform-13: the atomic upsert's trailing assignment packs
 * `(attempts, reset_at)` into the connection's LAST_INSERT_ID() slot, which
 * the MySQL OK-packet delivers as the statement's insert-id — so the fake's
 * upsert branch RETURNS that slot exactly as {@see Connection::query()} does
 * (fresh insert: '0' because VALUES() never evaluates the function;
 * re-arm/increment: the decimal-packed (attempts, reset_at)). A re-SELECT is
 * no longer part of hit(): the pins below assert the hot path is a single
 * statement, and the bucket values prove the state travels through the wire
 * slot rather than being silently recomputed client-side.
 *
 * Unlike the hub donor (named `:param`), the server binds POSITIONAL `?`, so
 * the fake interprets params by POSITION and a dedicated test asserts no named
 * placeholders leak in. Time is driven by an injected clock so windows advance
 * with no real sleeps. The DB is mocked so the tests run without a MySQL server
 * (matching the repo's {@see \Phlix\Auth\DbLoginRateLimitStore} test idiom).
 */
final class DbRateLimiterTest extends TestCase
{
    /** Same base the limiter's trailing assignment uses (2^32). */
    private const PACK_BASE = 4294967296;

    /**
     * @var list<array{sql: string, params: array<int, mixed>}> Captured queries.
     */
    private array $log = [];

    /**
     * @var array<string, array{attempts: int, reset_at: int}> In-memory table.
     */
    private array $table = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->log = [];
        $this->table = [];
    }

    public function testHitInsertsFreshWindowAtOne(): void
    {
        $now = 1_000;
        $limiter = new DbRateLimiter($this->makeFakeDb(), 900, 5, static fn (): int => $now);

        $state = $limiter->hit('register:1.2.3.4');

        self::assertSame(1, $state->count);
        self::assertSame(4, $state->remaining);
        self::assertFalse($state->limited);
        self::assertSame(5, $state->limit);
        self::assertSame($now + 900, $state->resetAt);
    }

    /**
     * Acceptance core (S-server-platform-13 / finding phlix-server-platform-022):
     * a brand-new key costs ONE upsert statement — its window is fully known
     * from the slot-0 property — plus the bounded retention sweep that opens
     * the window. No re-SELECT round-trip remains.
     */
    public function testHitOnNewKeyIssuesSingleUpsertPlusSweep(): void
    {
        $now = 1_000;
        $limiter = new DbRateLimiter($this->makeFakeDb(), 900, 5, static fn (): int => $now);

        $limiter->hit('k');

        self::assertCount(2, $this->log, 'Fresh hit = upsert + retention sweep, nothing else.');
        self::assertStringContainsString('ON DUPLICATE KEY UPDATE', $this->log[0]['sql']);
        self::assertStringContainsString('DELETE', $this->log[1]['sql']);
        self::assertStringContainsString('LIMIT', $this->log[1]['sql']);
    }

    /**
     * The hot path: an INCREMENT inside an active window is exactly ONE
     * statement — no re-SELECT, no sweep. The repeat-key flood (a brute-force
     * attacker hammering one bucket) is precisely this path; it used to cost
     * three round-trips per request.
     */
    public function testHitWithinActiveWindowIssuesExactlyOneStatement(): void
    {
        $now = 1_000;
        $limiter = new DbRateLimiter($this->makeFakeDb(), 900, 5, static fn (): int => $now);

        $limiter->hit('k');
        $this->log = [];

        $state = $limiter->hit('k');

        self::assertSame(2, $state->count);
        self::assertCount(1, $this->log, 'An active-window hit must be a single statement.');
        /** @var list<array{sql: string, params: array<int, mixed>}> $log */
        $log = $this->log;
        self::assertStringContainsString('ON DUPLICATE KEY UPDATE', $log[0]['sql']);
    }

    public function testHitIncrementsAndTripsLimitWithinWindow(): void
    {
        $now = 2_000;
        $limiter = new DbRateLimiter($this->makeFakeDb(), 900, 3, static fn (): int => $now);

        $first = $limiter->hit('k');
        self::assertSame(1, $first->count);
        self::assertFalse($first->limited);

        $limiter->hit('k');
        $third = $limiter->hit('k');
        self::assertSame(3, $third->count);
        self::assertSame(0, $third->remaining);
        self::assertTrue($third->limited, 'Reaching maxAttempts must trip the limit.');

        // reset_at is fixed at the FIRST hit's window (does not slide on
        // increment) — and the value PROVES read-through-wire: the fake only
        // ever hands back the packed stored bucket, never a client-side guess.
        self::assertSame($now + 900, $third->resetAt);

        $fourth = $limiter->hit('k');
        self::assertSame(4, $fourth->count);
        self::assertSame(0, $fourth->remaining, 'remaining clamps at 0.');
        self::assertTrue($fourth->limited);
    }

    /**
     * The wire slot must round-trip the STORED bucket exactly: attempts from
     * the high 32 bits, the frozen (non-sliding) reset from the low 32 bits.
     * A pack that decoded to the freshly-computed `now + window` on an
     * increment would mean the wire read is being ignored — red here.
     */
    public function testIncrementStateTravelsThroughThePackedSlot(): void
    {
        $now = 1_000;
        $clock = $now;
        $limiter = new DbRateLimiter($this->makeFakeDb(), 100, 5, static function () use (&$clock): int {
            return $clock;
        });

        $limiter->hit('k');

        // Move the clock: a client-side guess would slide the reset; the
        // stored bucket (delivered packed) must keep the original window.
        $clock = $now + 50;
        $second = $limiter->hit('k');

        self::assertSame(2, $second->count);
        self::assertSame($now + 100, $second->resetAt, 'Reset comes from the stored bucket, not now + window.');
    }

    public function testDistinctKeysHaveIndependentBuckets(): void
    {
        $now = 500;
        $limiter = new DbRateLimiter($this->makeFakeDb(), 100, 2, static fn (): int => $now);

        $limiter->hit('webauthn_start:alice');
        $limiter->hit('webauthn_start:alice');
        self::assertTrue($limiter->peek('webauthn_start:alice')->limited);
        self::assertFalse(
            $limiter->peek('webauthn_start:bob')->limited,
            'A separate opaque key is unaffected.'
        );
    }

    /**
     * Window expiry re-arms through the UPDATE branch (the row exists, so the
     * trailing assignment DOES evaluate): the fake packs (1, newReset) and the
     * decoded attempts<=1 result is a window-opening — the sweep rides along.
     */
    public function testHitRestartsWindowAfterExpiry(): void
    {
        $now = 1_000;
        $clock = $now;
        $limiter = new DbRateLimiter($this->makeFakeDb(), 100, 5, static function () use (&$clock): int {
            return $clock;
        });

        $limiter->hit('k');
        $this->log = [];
        $limiter->hit('k');
        self::assertCount(1, $this->log, 'Active-window increment stays single-statement.');
        self::assertSame(2, $limiter->peek('k')->count);

        // Advance past the window: the next hit restarts the counter at 1
        // and re-runs the sweep (a window-opening).
        $clock = $now + 101;
        $this->log = [];
        $restarted = $limiter->hit('k');

        self::assertSame(1, $restarted->count);
        self::assertSame($clock + 100, $restarted->resetAt);
        self::assertCount(2, $this->log, 'Window re-arm must ride the bounded sweep.');
        /** @var list<array{sql: string, params: array<int, mixed>}> $log */
        $log = $this->log;
        self::assertStringContainsString('LIMIT', $log[1]['sql']);
    }

    public function testPeekReportsEmptyWhenNoRecord(): void
    {
        $limiter = new DbRateLimiter($this->makeFakeDb(), 900, 5, static fn (): int => 10);

        $state = $limiter->peek('missing');
        self::assertSame(0, $state->count);
        self::assertSame(5, $state->remaining);
        self::assertSame(0, $state->resetAt);
        self::assertFalse($state->limited);
        self::assertSame(5, $state->limit);
    }

    public function testPeekReportsEmptyForExpiredWindowWithoutWriting(): void
    {
        $now = 1_000;
        $clock = $now;
        $limiter = new DbRateLimiter($this->makeFakeDb(), 100, 5, static function () use (&$clock): int {
            return $clock;
        });

        $limiter->hit('k');
        $clock = $now + 200; // past expiry
        $before = count($this->log); // isolate the peek's queries

        $state = $limiter->peek('k');
        self::assertSame(0, $state->count, 'Expired window reports empty.');
        self::assertFalse($state->limited);

        // peek is read-only: it must NOT write on the hot path.
        foreach (array_slice($this->log, $before) as $entry) {
            self::assertStringStartsWith(
                'SELECT',
                ltrim($entry['sql']),
                'peek() must issue only reads, never a write.'
            );
        }
    }

    public function testResetClearsBucket(): void
    {
        $now = 1_000;
        $captured = null;
        $limiter = new DbRateLimiter($this->makeFakeDb(), 900, 5, static fn (): int => $now);

        $limiter->hit('k');
        $limiter->hit('k');
        self::assertSame(2, $limiter->peek('k')->count);

        $before = count($this->log);
        $limiter->reset('k');

        // reset() issues exactly a DELETE keyed on rate_key with the bucket key.
        foreach (array_slice($this->log, $before) as $entry) {
            self::assertStringContainsString('DELETE', $entry['sql']);
            self::assertStringContainsString('rate_key', $entry['sql']);
            self::assertSame(['k'], array_values($entry['params']));
            $captured = $entry;
        }
        self::assertNotNull($captured, 'reset() must issue a DELETE.');

        self::assertSame(0, $limiter->peek('k')->count, 'reset() empties the bucket.');
        self::assertFalse($limiter->peek('k')->limited);
    }

    public function testHitUpsertsAndRunsBoundedSweep(): void
    {
        $now = 1_000;
        $limiter = new DbRateLimiter($this->makeFakeDb(), 900, 5, static fn (): int => $now);
        $limiter->hit('k');

        $upsert = array_filter(
            $this->log,
            static fn (array $e): bool => str_contains($e['sql'], 'INSERT')
                && str_contains($e['sql'], 'ON DUPLICATE KEY UPDATE')
        );
        self::assertNotEmpty($upsert, 'hit() must upsert the counter atomically.');

        $sweep = array_filter(
            $this->log,
            static fn (array $e): bool => str_contains($e['sql'], 'DELETE')
                && str_contains($e['sql'], 'reset_at')
                && str_contains($e['sql'], 'LIMIT')
        );
        self::assertNotEmpty($sweep, 'A window-opening hit must run a bounded LIMITed sweep.');
    }

    /**
     * The sweep DELETE stays byte-compatible with the shared RetentionPrune
     * renderer (table + reset_at column + LIMIT), keeping the pruned
     * just-written row safe: its fresh reset_at is ABOVE the threshold.
     */
    public function testWindowOpeningSweepNeverTouchesTheJustOpenedBucket(): void
    {
        $now = 1_000;
        $limiter = new DbRateLimiter($this->makeFakeDb(), 900, 5, static fn (): int => $now);

        $limiter->hit('k');

        $selfRow = $this->table['k'] ?? null;
        self::assertNotNull($selfRow, 'The hit must have stored its bucket.');
        self::assertSame(1, $selfRow['attempts']);
        self::assertSame($now + 900, $selfRow['reset_at']);
    }

    /**
     * An OFF-PROTOCOL slot (here: the plain `1` an unpinned fake or a
     * differently-prepared driver might hand back) must be treated as a
     * window-opening single hit, never as a bogus attempt count. The stored
     * row's true count is recovered by the next peek.
     */
    public function testOffProtocolSlotFallsBackToWindowOpeningHit(): void
    {
        $now = 1_000;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static fn (string $sql, ?array $params = null): mixed => str_contains($sql, 'ON DUPLICATE KEY UPDATE')
                ? 1
                : (str_starts_with(ltrim($sql), 'SELECT') ? [] : true)
        );
        $limiter = new DbRateLimiter($db, 900, 5, static fn (): int => $now);

        $state = $limiter->hit('k');

        self::assertSame(1, $state->count, 'Off-protocol slot reports the window as opening at one attempt.');
        self::assertSame($now + 900, $state->resetAt);
    }

    /**
     * Regression guard for the 1064 bug: under the project DB layer's emulated
     * prepares a string-bound LIMIT renders `LIMIT '100'` → MySQL 1064. The
     * sweep MUST bind both numeric params as ints. A future `(string)` cast
     * turns this red. (Mirrors DbLoginRateLimitStoreTest's guard.)
     */
    public function testSweepBindsNumericParamsAsInt(): void
    {
        $now = 1_000;
        $limiter = new DbRateLimiter($this->makeFakeDb(), 900, 5, static fn (): int => $now);
        $limiter->hit('k');

        $sweep = null;
        foreach ($this->log as $entry) {
            if (str_contains($entry['sql'], 'DELETE') && str_contains($entry['sql'], 'LIMIT')) {
                $sweep = $entry['params'];
            }
        }

        self::assertNotNull($sweep, 'Expected a bounded DELETE ... LIMIT sweep.');
        self::assertCount(2, $sweep, 'Sweep binds [reset_at threshold, LIMIT].');

        // The LIMIT param (positional index 1) MUST be an int — a string here
        // produces `LIMIT '100'` under emulated prepares → MySQL 1064.
        self::assertIsInt(
            $sweep[1],
            'The LIMIT param must be bound as int, not string (PARAM_STR would quote it → 1064).'
        );

        // The reset_at threshold (index 0) is compared against an INT UNSIGNED
        // column and should likewise be an int.
        self::assertIsInt(
            $sweep[0],
            'The reset_at threshold must be bound as int (reset_at is INT UNSIGNED).'
        );
    }

    /**
     * Server DB rule (differs from the hub donor): POSITIONAL `?` placeholders
     * only — never named `:param`. Every bound param array must be a plain
     * int-keyed list.
     */
    public function testEveryQueryUsesPositionalPlaceholders(): void
    {
        $now = 1_000;
        $limiter = new DbRateLimiter($this->makeFakeDb(), 900, 5, static fn (): int => $now);

        $limiter->hit('k');
        $limiter->hit('k');
        $limiter->peek('k');
        $limiter->reset('k');

        self::assertNotEmpty($this->log);
        foreach ($this->log as $entry) {
            self::assertDoesNotMatchRegularExpression(
                '/:[a-zA-Z_]/',
                $entry['sql'],
                'No named placeholders — server uses positional ?.'
            );
            self::assertTrue(
                array_is_list($entry['params']),
                'Positional binds must be a plain int-keyed list.'
            );
        }
    }

    /**
     * Non-positive window/max clamp to 1 (never a never-limited bucket),
     * mirroring the in-memory {@see \Phlix\Common\RateLimit\RateLimiter}.
     */
    public function testNonPositiveThresholdsClampToOne(): void
    {
        $now = 1_000;
        $limiter = new DbRateLimiter($this->makeFakeDb(), 0, 0, static fn (): int => $now);

        $state = $limiter->hit('k');
        self::assertSame(1, $state->limit, 'maxAttempts clamps to 1.');
        self::assertTrue($state->limited, 'A single hit trips a max-of-1 bucket.');
        self::assertSame($now + 1, $state->resetAt, 'window clamps to 1 second.');
    }

    /**
     * A mock {@see Connection} whose `query()` models the `rate_limit_buckets`
     * table AND the read-through wire slot well enough to exercise the real
     * hit/peek/reset/window-expiry semantics under POSITIONAL `?` binding
     * (params interpreted by index). The upsert branch returns what the vendor
     * layer hands callers: the decimal LAST_INSERT_ID() slot (fresh inserts
     * '0', re-arms/increments the packed bucket) as a numeric string.
     */
    private function makeFakeDb(): Connection
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /**
             * @param array<int, mixed>|null $params
             * @return list<array<string, int>>|bool|string
             */
            function (string $sql, ?array $params = null): array|bool|string {
                $params ??= [];
                /** @var array<int, mixed> $params */
                $this->log[] = ['sql' => $sql, 'params' => $params];

                if (str_contains($sql, 'ON DUPLICATE KEY UPDATE')) {
                    return $this->applyUpsert($params);
                }
                if (str_starts_with(ltrim($sql), 'SELECT')) {
                    return $this->applySelect($params);
                }
                if (str_contains($sql, 'DELETE') && str_contains($sql, 'LIMIT')) {
                    return $this->applySweep($params);
                }
                if (str_contains($sql, 'DELETE') && str_contains($sql, 'rate_key')) {
                    unset($this->table[self::paramStr($params, 0)]);
                    return true;
                }

                return true;
            }
        );

        return $db;
    }

    /**
     * Model the atomic upsert INCLUDING its trailing read-through assignment:
     * `INSERT … VALUES (?, 1, ?, ?) ON DUPLICATE KEY UPDATE attempts = IF(…),
     * reset_at = IF(…), attempts = LAST_INSERT_ID(attempts * 2^32 + reset_at)
     * DIV 2^32`. The OK-packet insert-id depends ONLY on the branch taken:
     * a genuine INSERT never evaluates the function (slot '0'); any UPDATE
     * (re-arm or increment) leaves the packed bucket in the slot.
     *
     * Positional params: [0]=rate_key, [1]=fresh reset_at, [2]=created_at,
     * [3]=now (attempts IF), [4]=now (reset_at IF), [5]=renew reset_at.
     *
     * @param array<int, mixed> $params
     */
    private function applyUpsert(array $params): string
    {
        $key = self::paramStr($params, 0);
        $fresh = self::paramInt($params, 1);
        $now = self::paramInt($params, 3);

        $existing = $this->table[$key] ?? null;
        if ($existing === null) {
            $this->table[$key] = ['attempts' => 1, 'reset_at' => $fresh];
            return '0';
        }

        if ($existing['reset_at'] <= $now) {
            $this->table[$key] = ['attempts' => 1, 'reset_at' => $fresh];
        } else {
            $this->table[$key]['attempts']++;
        }

        $row = $this->table[$key];

        return (string) ($row['attempts'] * self::PACK_BASE + $row['reset_at']);
    }

    /**
     * Model `SELECT attempts, reset_at FROM rate_limit_buckets WHERE rate_key = ?`.
     *
     * @param array<int, mixed> $params
     * @return list<array{attempts: int, reset_at: int}>
     */
    private function applySelect(array $params): array
    {
        $key = self::paramStr($params, 0);
        $row = $this->table[$key] ?? null;

        return $row === null ? [] : [$row];
    }

    /**
     * Model `DELETE … WHERE reset_at <= ? LIMIT ?`.
     * Positional params: [0]=threshold, [1]=batch.
     *
     * @param array<int, mixed> $params
     */
    private function applySweep(array $params): bool
    {
        $threshold = self::paramInt($params, 0);
        $batch = self::paramInt($params, 1);

        $removed = 0;
        foreach ($this->table as $key => $row) {
            if ($removed >= $batch) {
                break;
            }
            if ($row['reset_at'] <= $threshold) {
                unset($this->table[$key]);
                $removed++;
            }
        }

        return true;
    }

    /**
     * Coerce a positional bound param (typed `mixed`) to a string.
     *
     * @param array<int, mixed> $params
     */
    private static function paramStr(array $params, int $index): string
    {
        $value = $params[$index] ?? '';

        return is_scalar($value) ? (string) $value : '';
    }

    /**
     * Coerce a positional bound param (typed `mixed`) to an int.
     *
     * @param array<int, mixed> $params
     */
    private static function paramInt(array $params, int $index): int
    {
        $value = $params[$index] ?? 0;

        return is_numeric($value) ? (int) $value : 0;
    }
}
