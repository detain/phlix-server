<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Common\RateLimit;

use Phlix\Common\RateLimit\RateLimiter;
use Phlix\Common\RateLimit\RateLimitState;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for {@see RateLimiter}.
 *
 * Exercises the behaviours that matter: TTL window expiry (a stale window
 * restarts rather than accumulating forever), cap-bounded SAMPLED active
 * eviction (the map never grows past the configured ceiling, avoiding the
 * unbounded per-worker map leak; since S-server-platform-13 each at-cap
 * event inspects one bounded rotating window instead of sweeping the whole
 * map twice — finding phlix-server-platform-049), and
 * {@see RateLimiter::reset()}. Time is driven by an injected clock so windows
 * advance deterministically with no real sleeps.
 */
final class RateLimiterTest extends TestCase
{
    public function testHitIncrementsAndTripsLimitWithinWindow(): void
    {
        $now = 1_000;
        $limiter = new RateLimiter(windowSeconds: 100, maxAttempts: 3, cap: 10, clock: static fn (): int => $now);

        $first = $limiter->hit('ip-1');
        self::assertSame(1, $first->count);
        self::assertSame(2, $first->remaining);
        self::assertFalse($first->limited);
        self::assertSame(3, $first->limit);
        self::assertSame(1_100, $first->resetAt);

        $limiter->hit('ip-1');
        $third = $limiter->hit('ip-1');
        self::assertSame(3, $third->count);
        self::assertSame(0, $third->remaining);
        self::assertTrue($third->limited, 'Reaching maxAttempts must trip the limit.');

        // Further hits stay limited and remaining clamps at 0.
        $fourth = $limiter->hit('ip-1');
        self::assertSame(4, $fourth->count);
        self::assertSame(0, $fourth->remaining);
        self::assertTrue($fourth->limited);
    }

    public function testDistinctKeysHaveIndependentBuckets(): void
    {
        $now = 500;
        $limiter = new RateLimiter(windowSeconds: 100, maxAttempts: 2, cap: 10, clock: static fn (): int => $now);

        $limiter->hit('ip-a');
        $limiter->hit('ip-a');
        $a = $limiter->peek('ip-a');
        $b = $limiter->peek('ip-b');

        self::assertTrue($a->limited);
        self::assertFalse($b->limited);
        self::assertSame(0, $b->count);
    }

    public function testWindowExpiryRestartsTheCounter(): void
    {
        $now = 0;
        // Clock advances by reference so we can step time forward.
        $clock = static function () use (&$now): int {
            /** @var int $now */
            return $now;
        };
        $limiter = new RateLimiter(windowSeconds: 60, maxAttempts: 2, cap: 10, clock: $clock);

        $now = 100;
        $limiter->hit('ip-1');
        $limiter->hit('ip-1');
        self::assertTrue($limiter->peek('ip-1')->limited, 'Two hits should trip a max of 2.');

        // Advance past the window (reset_at = 100 + 60 = 160).
        $now = 161;
        $afterExpiry = $limiter->peek('ip-1');
        self::assertFalse($afterExpiry->limited, 'Expired window must report unlimited.');
        self::assertSame(0, $afterExpiry->count);

        // A hit after expiry starts a brand-new window at count 1.
        $fresh = $limiter->hit('ip-1');
        self::assertSame(1, $fresh->count);
        self::assertFalse($fresh->limited);
        self::assertSame(161 + 60, $fresh->resetAt);
    }

    public function testCapBoundsTheMapWithActiveEviction(): void
    {
        $now = 0;
        $clock = static function () use (&$now): int {
            /** @var int $now */
            return $now;
        };
        $cap = 5;
        $limiter = new RateLimiter(windowSeconds: 100, maxAttempts: 10, cap: $cap, clock: $clock);

        // Insert well past the cap; the map must never exceed it.
        $now = 1_000;
        for ($i = 0; $i < 50; $i++) {
            $limiter->hit('key-' . $i);
            self::assertLessThanOrEqual($cap, $limiter->size(), 'Map must stay bounded by the cap.');
        }

        self::assertSame($cap, $limiter->size());
    }

    public function testExpiredEntriesAreReclaimedBeforeEvictingLiveOnes(): void
    {
        $now = 0;
        $clock = static function () use (&$now): int {
            /** @var int $now */
            return $now;
        };
        $cap = 3;
        $limiter = new RateLimiter(windowSeconds: 10, maxAttempts: 5, cap: $cap, clock: $clock);

        // Fill the map at t=100 (these windows reset at 110).
        $now = 100;
        $limiter->hit('old-1');
        $limiter->hit('old-2');
        $limiter->hit('old-3');
        self::assertSame($cap, $limiter->size());

        // Advance past their windows so they are all expired, then insert a
        // new key: the sweep should reclaim the expired ones, NOT evict a
        // live entry, and the new key is present.
        $now = 200;
        $limiter->hit('new-1');
        self::assertLessThanOrEqual($cap, $limiter->size());
        self::assertSame(1, $limiter->peek('new-1')->count);
        self::assertFalse($limiter->peek('old-1')->limited);
    }

    /**
     * Sampled eviction (S-server-platform-13): an expired bucket WITHIN the
     * scanned window always wins over evicting a live one, exactly the
     * guarantee the old full-sweep policy gave for the first expired entry.
     */
    public function testSampledWindowPrefersAnExpiredBucketOverALiveEviction(): void
    {
        $now = 0;
        $clock = static function () use (&$now): int {
            /** @var int $now */
            return $now;
        };
        $limiter = new RateLimiter(
            windowSeconds: 10,
            maxAttempts: 5,
            cap: 4,
            clock: $clock,
            evictionSample: 2,
        );

        // Map order [b, d, a, c] (insertion order): b/d hit at t=100 reset at
        // 110 — expired by probe time; a/c hit at t=250 reset 260 — live.
        $now = 100;
        $limiter->hit('b');
        $limiter->hit('d');
        $now = 250;
        $limiter->hit('a');
        $limiter->hit('c');
        self::assertSame(4, $limiter->size());

        // New key at t=250: first window covers map slots [0, 1] = (b, d) —
        // both expired; the first one scanned (b) is reclaimed and NO live
        // bucket is evicted.
        $limiter->hit('n-1');

        self::assertLessThanOrEqual(4, $limiter->size());
        self::assertSame(1, $limiter->peek('n-1')->count, 'A new key is always admitted.');
        self::assertSame(
            1,
            $limiter->peek('a')->count,
            'Live buckets must not be evicted when the window holds an expired one.'
        );
        self::assertSame(0, $limiter->peek('b')->count, 'The in-window expired bucket was the victim.');
    }

    /**
     * Sampling means the window, not the whole map, decides the victim: an
     * EXPIRED bucket outside the scanned window survives this event while the
     * soonest live bucket inside it is evicted. Under the old full-sweep
     * policy the expired entries would have been reclaimed first and k0/k1
     * untouched — this pin reddens any return to full-map scanning (a later
     * rotated window still reclaims the stale entry, see the rotation test).
     */
    public function testSampledWindowEvictsInsideTheWindowNotTheWholeMap(): void
    {
        $now = 0;
        $clock = static function () use (&$now): int {
            /** @var int $now */
            return $now;
        };
        $limiter = new RateLimiter(
            windowSeconds: 10,
            maxAttempts: 5,
            cap: 4,
            clock: $clock,
            evictionSample: 2,
        );

        // Map order [k0, k1, k2, k3]; k2/k3 go stale (reset 10).
        $limiter->hit('k0');
        $limiter->hit('k1');
        $limiter->hit('k2');
        $limiter->hit('k3');

        // Re-hit k0/k1 after their windows lapse: they restart LIVE (reset
        // 210) but KEEP their map slots — the front two, which is exactly
        // what the first sampled window will cover.
        $now = 200;
        $limiter->hit('k0');
        $limiter->hit('k1');
        self::assertSame(4, $limiter->size());

        // Full at cap: the [k0, k1] window holds no expired bucket, so the
        // soonest reset inside it (k0) is the victim — while the EXPIRED k2
        // behind the window survives untouched this event. A full-sweep
        // policy would instead have reclaimed BOTH stale buckets and kept
        // k0, leaving the map one UNDER the cap after this insert; the
        // sampled window always removes exactly one victim, so the map
        // stays pinned at cap and k0 is the casualty. (peek() reports
        // count 0 for an expired resident too — TTL semantics — so size()
        // is the observable that separates window-bounded eviction from
        // full-map sweeping.)
        $limiter->hit('n-1');

        self::assertSame(1, $limiter->peek('n-1')->count, 'A new key is always admitted.');
        self::assertSame(0, $limiter->peek('k0')->count, 'The in-window soonest live bucket is the victim.');
        self::assertSame(1, $limiter->peek('k1')->count);
        self::assertSame(
            4,
            $limiter->size(),
            'Exactly one victim per event: window-bounded eviction never shrinks the map below cap.'
        );
    }

    /**
     * The rotating cursor visits every region across events: all-expired
     * entries are progressively reclaimed by successive bounded windows even
     * though no single event sweeps the whole map (and some events evict a
     * live bucket when their window happens to miss every expired one).
     */
    public function testRotatingWindowsReclaimAllExpiredEntriesOverSuccessiveEvents(): void
    {
        $now = 0;
        $clock = static function () use (&$now): int {
            /** @var int $now */
            return $now;
        };
        $cap = 6;
        $limiter = new RateLimiter(
            windowSeconds: 10,
            maxAttempts: 9,
            cap: $cap,
            clock: $clock,
            evictionSample: 2,
        );

        $now = 100;
        for ($i = 0; $i < $cap; $i++) {
            $limiter->hit('old-' . $i); // all reset at 110
        }

        $now = 200; // every old bucket is expired now
        for ($i = 0; $i < 12; $i++) {
            $limiter->hit('new-' . $i);
            self::assertLessThanOrEqual($cap, $limiter->size());
        }

        for ($i = 0; $i < $cap; $i++) {
            self::assertSame(
                0,
                $limiter->peek('old-' . $i)->count,
                'Rotating windows must eventually reach every expired entry.'
            );
        }
    }

    /**
     * A large cap with the default sample: floods of distinct keys stay
     * bounded without a per-insert full scan (a 5k-entry map with 6k inserts
     * would be quadratically punished by the old double-sweep policy).
     */
    public function testLargeCapFloodStaysBoundedWithDefaultSample(): void
    {
        $now = 1_000;
        $limiter = new RateLimiter(
            windowSeconds: 100_000,
            maxAttempts: 3,
            cap: 5_000,
            clock: static fn (): int => $now,
        );

        for ($i = 0; $i < 6_000; $i++) {
            $limiter->hit('ip-' . $i);
        }

        self::assertSame(5_000, $limiter->size(), 'The map sits exactly at the cap under flood.');
        self::assertSame(1, $limiter->peek('ip-5999')->count, 'The newest key was admitted.');
    }

    public function testResetClearsBucket(): void
    {
        $now = 42;
        $limiter = new RateLimiter(windowSeconds: 100, maxAttempts: 2, cap: 10, clock: static fn (): int => $now);

        $limiter->hit('ip-1');
        $limiter->hit('ip-1');
        self::assertTrue($limiter->peek('ip-1')->limited);

        $limiter->reset('ip-1');

        $state = $limiter->peek('ip-1');
        self::assertSame(0, $state->count);
        self::assertFalse($state->limited);
        self::assertSame(0, $limiter->size());

        // Resetting an unknown key is a no-op.
        $limiter->reset('never-seen');
        self::assertSame(0, $limiter->size());
    }

    public function testPeekDoesNotRecordAnAttempt(): void
    {
        $now = 7;
        $limiter = new RateLimiter(windowSeconds: 100, maxAttempts: 3, cap: 10, clock: static fn (): int => $now);

        $limiter->peek('ip-1');
        $limiter->peek('ip-1');
        self::assertSame(0, $limiter->size(), 'peek() must not create a bucket.');

        $state = $limiter->hit('ip-1');
        self::assertSame(1, $state->count, 'First hit after peeks must be count 1.');
    }

    public function testRetryAfterReportsSecondsUntilReset(): void
    {
        $state = new RateLimitState(count: 5, remaining: 0, resetAt: 1_160, limited: true, limit: 5);

        self::assertSame(60, $state->retryAfter(1_100));
        self::assertSame(0, $state->retryAfter(1_160));
        self::assertSame(0, $state->retryAfter(2_000), 'retryAfter must never be negative.');
    }

    public function testNonPositiveConstructorArgsAreClampedToSaneMinimums(): void
    {
        $now = 0;
        $limiter = new RateLimiter(windowSeconds: 0, maxAttempts: 0, cap: 0, clock: static fn (): int => $now);

        $state = $limiter->hit('ip-1');
        // max clamps to >=1, so the very first hit is already limited.
        self::assertTrue($state->limited);
        self::assertSame(1, $limiter->size());
    }
}
