<?php

/**
 * Phlix media server component: RateLimit.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Common\RateLimit;

use Closure;

/**
 * Worker-local, TTL-windowed rate limiter backed by a BOUNDED array with
 * active eviction.
 *
 * Each key tracks an attempt count and a window-reset timestamp. When the
 * window expires the bucket restarts; over the configured maximum the
 * bucket reports {@see RateLimitState::$limited}. The backing array is
 * capped (`$cap`, default 10k keys): admitting a brand-new key at the cap
 * runs SAMPLED eviction — one bounded scan of at most `$evictionSample`
 * buckets (rotating cursor, so every region is visited across events)
 * reclaiming an expired bucket when the sample holds one and otherwise
 * evicting the soonest-resetting bucket in the sample. Full-map sweeps were
 * dropped deliberately: under a distinct-key flood they turned every insert
 * into two O(cap) scans (S-server-platform-13 / finding phlix-server-platform-049).
 * The cap SEMANTICS are unchanged — the map never exceeds `$cap`, every new
 * key is admitted, and expired entries are reclaimed. This deliberately
 * avoids the classic resident-memory leak of an unbounded per-worker map
 * (one entry per distinct IP, never reclaimed), which grows slowly but
 * forever under Workerman/Swoole. There is no `static` state here; the map
 * is an instance field with a hard size ceiling.
 *
 * SCOPE / CAVEAT: state is held in THIS worker process only. Under
 * `workers > 1` (or multiple boxes) each worker keeps an independent
 * count, so the effective limit is per-worker, not global. That is
 * acceptable for surfaces where a soft per-worker budget is sufficient. A
 * cluster-safe backend (shared DB table / shared memory) can be substituted
 * later by binding a different {@see RateLimiterInterface} implementation —
 * call sites are unaffected.
 *
 * NOT thread-safe in the OS-thread sense, but Workerman + Swoole coroutine
 * workers are single-threaded per process and array mutations here contain
 * no coroutine yield points, so concurrent coroutines cannot interleave
 * mid-update.
 *
 * @package Phlix\Common\RateLimit
 */
final class RateLimiter implements RateLimiterInterface
{
    /**
     * Bucket map keyed by the caller's opaque key.
     *
     * @var array<string, array{count: int, reset_at: int}>
     */
    private array $buckets = [];

    /** Validated window length in seconds (>= 1). */
    private readonly int $windowSeconds;

    /** Validated maximum attempts per window (>= 1). */
    private readonly int $maxAttempts;

    /** Validated key-count ceiling (>= 1). */
    private readonly int $cap;

    /** Validated per-event eviction sample size (>= 1). */
    private readonly int $evictionSample;

    /** Next sampled-eviction window start (rotates across events). */
    private int $evictCursor = 0;

    /**
     * Monotonic-enough clock returning a unix timestamp. Injectable so
     * tests can advance time deterministically; defaults to {@see time()}.
     *
     * @var Closure(): int
     */
    private readonly Closure $clock;

    /**
     * @param int                    $windowSeconds  length of the counting window in seconds
     * @param int                    $maxAttempts    attempts allowed within a window before `limited`
     * @param int                    $cap            maximum number of distinct keys retained in memory
     * @param (callable(): int)|null $clock          unix-timestamp source (defaults to {@see time()})
     * @param int                    $evictionSample buckets inspected per at-cap eviction event (>= 1)
     */
    public function __construct(
        int $windowSeconds = 900,
        int $maxAttempts = 5,
        int $cap = 10000,
        ?callable $clock = null,
        int $evictionSample = 64,
    ) {
        $this->windowSeconds = $windowSeconds > 0 ? $windowSeconds : 1;
        $this->maxAttempts = $maxAttempts > 0 ? $maxAttempts : 1;
        $this->cap = $cap > 0 ? $cap : 1;
        $this->evictionSample = $evictionSample > 0 ? $evictionSample : 1;

        $this->clock = $clock !== null
            ? Closure::fromCallable($clock)
            : static fn (): int => time();
    }

    /**
     * @inheritDoc
     */
    #[\Override]
    public function hit(string $key): RateLimitState
    {
        $now = ($this->clock)();

        $bucket = $this->buckets[$key] ?? null;
        if ($bucket === null || $bucket['reset_at'] <= $now) {
            // Fresh window. Make room before inserting a brand-new key.
            if ($bucket === null) {
                $this->evictIfNeeded($now);
            }
            $bucket = ['count' => 1, 'reset_at' => $now + $this->windowSeconds];
        } else {
            $bucket['count']++;
        }

        $this->buckets[$key] = $bucket;

        return $this->stateFor($bucket);
    }

    /**
     * @inheritDoc
     */
    #[\Override]
    public function reset(string $key): void
    {
        unset($this->buckets[$key]);
    }

    /**
     * @inheritDoc
     */
    #[\Override]
    public function peek(string $key): RateLimitState
    {
        $now = ($this->clock)();
        $bucket = $this->buckets[$key] ?? null;

        if ($bucket === null || $bucket['reset_at'] <= $now) {
            return new RateLimitState(
                count: 0,
                remaining: $this->maxAttempts,
                resetAt: 0,
                limited: false,
                limit: $this->maxAttempts,
            );
        }

        return $this->stateFor($bucket);
    }

    /**
     * Number of buckets currently retained. Exposed for tests/observability;
     * never exceeds the configured cap.
     */
    public function size(): int
    {
        return count($this->buckets);
    }

    /**
     * Build a state snapshot from a live bucket.
     *
     * @param array{count: int, reset_at: int} $bucket
     */
    private function stateFor(array $bucket): RateLimitState
    {
        $count = $bucket['count'];
        $remaining = $this->maxAttempts - $count;

        return new RateLimitState(
            count: $count,
            remaining: $remaining > 0 ? $remaining : 0,
            resetAt: $bucket['reset_at'],
            limited: $count >= $this->maxAttempts,
            limit: $this->maxAttempts,
        );
    }

    /**
     * Sampled active eviction: at the cap, inspect ONE bounded window of at
     * most `$evictionSample` buckets — reclaiming an expired bucket when the
     * window holds one (one reclaim already admits the new key), otherwise
     * evicting the soonest-resetting bucket within the window. The window
     * start rotates (cursor advances past each scanned region), so repeated
     * events sweep the whole map without ever paying a full O(cap) scan per
     * insert (finding phlix-server-platform-049). Cap semantics are intact:
     * the map never exceeds `$cap`, every new key is admitted, expired
     * entries are reclaimed (an expired bucket in view ALWAYS wins over a
     * live eviction, exactly as the previous full-sweep policy guaranteed for
     * the first expired entry it found).
     */
    private function evictIfNeeded(int $now): void
    {
        $count = count($this->buckets);
        if ($count < $this->cap) {
            return;
        }

        $keys = array_keys($this->buckets);
        $sample = $this->evictionSample < $count ? $this->evictionSample : $count;
        $start = $this->evictCursor % $count;
        // Next event resumes right after the region this one scanned.
        $this->evictCursor = ($start + $sample) % $count;

        $victim = null;
        $victimReset = PHP_INT_MAX;

        for ($i = 0; $i < $sample; $i++) {
            /** @var string $k */
            $k = $keys[($start + $i) % $count];
            $reset = $this->buckets[$k]['reset_at'];

            if ($reset <= $now) {
                unset($this->buckets[$k]);
                return;
            }

            if ($reset < $victimReset) {
                $victimReset = $reset;
                $victim = $k;
            }
        }

        if ($victim !== null) {
            unset($this->buckets[$victim]);
        }
    }
}
