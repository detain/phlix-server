<?php

/**
 * Phlix media server component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Integration\Common\RateLimit;

use Phlix\Common\RateLimit\DbRateLimiter;
use Phlix\Tests\Support\Database\UsesScratchDatabase;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Real-MySQL proofs for {@see DbRateLimiter} (platform-029).
 *
 * The unit file drives the DB with a behavioural fake, so it can never show
 * that the window restart is evaluated by the SQL engine itself, that the
 * per-key row is shared across connections (the whole point vs the worker-local
 * limiter), or that a second writer on the same bucket BLOCKS instead of
 * silently overwriting. This file pins exactly those three, against the real
 * migration 085 DDL on a throwaway scratch database (B2 venue shape).
 *
 * Every observation is behavioral — stored counter values and lock-wait
 * outcomes — never the SQL text, so the proofs keep standing when the
 * statement is consolidated further (S-platform-13's LAST_INSERT_ID plan):
 * they become the regression net for that work rather than being rewritten by
 * it. Clocks are injected, so no test compares PHP time against MySQL
 * NOW(); the estate's 00:00-04:00Z date-skew flake class is structurally
 * out of reach here.
 *
 *  - Cross-session accumulation: N separate connections each hit one key once
 *    inside an active window; the stored counter is exactly N (one shared row,
 *    no per-connection counters).
 *  - Boundary restart: at reset_at <= now the stored window restarts at 1 with
 *    the NEW reset_at, and the following hit inside that fresh window
 *    increments — arithmetic the database computes, pinned across connections.
 *  - Expired-row sweep: a hit on another key after expiry removes the stale
 *    row (bounded retention) and never touches the row just written.
 *  - Serialization: while another transaction holds the bucket row, a hit on a
 *    second connection MUST block (1-second lock-wait timeout throws 1205) —
 *    the increment is never applied unserialized; after the holder commits,
 *    the retry lands and the running count is exact (no lost increment).
 */
final class DbRateLimiterWindowRaceRealDbTest extends TestCase
{
    use UsesScratchDatabase;

    private const KEY = 'register:203.0.113.7';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        // S126 gate + scratch create/quintet/naming live in UsesScratchDatabase
        // (H-08): skip on genuine absence, LOUD on reachable-but-unusable.
        $this->openScratchDatabase('skipping the real-MySQL rate-limit window race proof. Runs in CI.', 'rlw');

        $ddl = file_get_contents(dirname(__DIR__, 4) . '/migrations/085_rate_limit_buckets.sql');
        $this->assertIsString($ddl, 'migration 085 must be present to build the scratch store');
        $this->db->query($ddl);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->cleanupScratchDatabase();

        parent::tearDown();
    }

    public function test_active_window_hits_from_separate_connections_accumulate_exactly(): void
    {
        $now = time();
        $clock = static function () use (&$now): int {
            return $now;
        };

        $observed = [];
        for ($i = 0; $i < 8; $i++) {
            $limiter = new DbRateLimiter($this->newScratchConnection(), 600, 100, $clock);
            $observed[] = $limiter->hit(self::KEY)->count;
        }

        // Strictly increasing 1..8 across fresh sessions: one shared row per
        // key, never a per-connection counter (the ~14x worker multiplication
        // this class exists to kill).
        $this->assertSame(range(1, 8), $observed);

        $stored = $this->storedBucket(self::KEY);
        $this->assertSame(8, $stored['attempts']);
        $this->assertSame($now + 600, $stored['reset_at'], 'an active window keeps its reset_at');

        // A ninth fresh session sees the shared total, and peek() agrees.
        $ninth = new DbRateLimiter($this->newScratchConnection(), 600, 100, $clock);
        $this->assertSame(9, $ninth->hit(self::KEY)->count);
        $this->assertSame(9, $ninth->peek(self::KEY)->count);
    }

    public function test_window_boundary_restart_and_next_window_increment_are_computed_in_sql(): void
    {
        $now = time();
        $clock = static function () use (&$now): int {
            return $now;
        };

        $first = new DbRateLimiter($this->newScratchConnection(), 2, 50, $clock);
        $first->hit(self::KEY);
        $secondWindow = $first->hit(self::KEY);
        $this->assertSame(2, $secondWindow->count);
        $this->assertSame($now + 2, $secondWindow->resetAt);

        // Step exactly onto the boundary (reset_at <= now is the restart arm)
        // from a DIFFERENT session: the window restarts at 1 with the new
        // reset_at, it does not keep counting from 2.
        $now += 2;
        $across = new DbRateLimiter($this->newScratchConnection(), 2, 50, $clock);
        $restarted = $across->hit(self::KEY);
        $this->assertSame(1, $restarted->count, 'an expired window restarts the counter at 1');
        $this->assertSame($now + 2, $restarted->resetAt, 'the restart takes a fresh full window');

        // Still inside the restarted window: increment, keep reset_at.
        $inFresh = $across->hit(self::KEY);
        $this->assertSame(2, $inFresh->count);
        $this->assertSame($now + 2, $inFresh->resetAt);

        $stored = $this->storedBucket(self::KEY);
        $this->assertSame(2, $stored['attempts']);
        $this->assertSame($now + 2, $stored['reset_at']);
    }

    public function test_expired_rows_are_swept_after_a_boundary_hit_and_live_rows_are_never_touched(): void
    {
        $now = time();
        $clock = static function () use (&$now): int {
            return $now;
        };

        $stale = new DbRateLimiter($this->newScratchConnection(), 1, 10, $clock);
        $stale->hit('stale:gone-soon');
        $this->assertNotNull($this->storedBucketOrNull('stale:gone-soon'));

        // Past expiry, a hit on an unrelated key runs the bounded sweep.
        $now += 1;
        $live = new DbRateLimiter($this->newScratchConnection(), 600, 10, $clock);
        $state = $live->hit(self::KEY);
        $this->assertSame(1, $state->count);

        $this->assertNull(
            $this->storedBucketOrNull('stale:gone-soon'),
            'the expired row must be reclaimed by the post-write sweep',
        );
        $stored = $this->storedBucket(self::KEY);
        $this->assertSame(1, $stored['attempts'], 'the sweep never touches the row just written');
        $this->assertSame($now + 600, $stored['reset_at']);
    }

    public function test_second_connection_blocks_on_the_bucket_row_and_lands_exact_after_the_holder_commits(): void
    {
        $now = time();
        $clock = static function () use (&$now): int {
            return $now;
        };

        // Seed one live bucket from the main scratch connection.
        $seed = new DbRateLimiter($this->db, 600, 100, $clock);
        $seed->hit(self::KEY);

        // Holder: an open transaction locks the bucket row (mimics one
        // uncommitted increment) while we probe the second writer.
        $holder = $this->newScratchConnection();
        $holder->query('BEGIN');
        $holder->query(
            'UPDATE rate_limit_buckets SET attempts = attempts + 1 WHERE rate_key = ?',
            [self::KEY],
        );

        // Second writer: the atomic upsert MUST serialize on the row lock —
        // proved with a 1-second innodb_lock_wait_timeout (error 1205), the
        // same no-sleeps sync primitive as the B2 auth-lock suite. A split
        // read-then-write limiter would have read the stale count here and
        // written an overwrite; the single statement cannot.
        $racer = $this->newScratchConnection();
        $racer->query('SET SESSION innodb_lock_wait_timeout = 1');
        $racerLimiter = new DbRateLimiter($racer, 600, 100, $clock);

        $blocked = false;
        try {
            $racerLimiter->hit(self::KEY);
        } catch (Throwable $e) {
            $blocked = true;
            $this->assertStringContainsString('Lock wait timeout exceeded', $e->getMessage());
        }

        $holder->query('COMMIT');
        $this->assertTrue($blocked, 'the concurrent increment must block, never slip past unserialized');

        // After the holder commits (its increment landed: 1 seed + 1 held = 2),
        // the retry appends exactly one more — no lost increment, no double.
        $afterCommit = $racerLimiter->hit(self::KEY);
        $this->assertSame(3, $afterCommit->count);

        $stored = $this->storedBucket(self::KEY);
        $this->assertSame(3, $stored['attempts']);
        $this->assertSame($now + 600, $stored['reset_at']);
    }

    /**
     * @return array{attempts: int, reset_at: int}
     */
    private function storedBucket(string $key): array
    {
        $row = $this->storedBucketOrNull($key);
        $this->assertIsArray($row, 'bucket row for ' . $key . ' must exist');

        return $row;
    }

    /**
     * @return array{attempts: int, reset_at: int}|null
     */
    private function storedBucketOrNull(string $key): ?array
    {
        $rows = $this->db->query(
            'SELECT attempts, reset_at FROM rate_limit_buckets WHERE rate_key = ?',
            [$key],
        );
        $this->assertIsArray($rows);

        if ($rows === []) {
            return null;
        }

        $row = $rows[0];
        $this->assertIsArray($row);

        return [
            'attempts' => (int) $row['attempts'],
            'reset_at' => (int) $row['reset_at'],
        ];
    }
}
