<?php

/**
 * Phlix media server component: Hub.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub;

/**
 * In-memory JWKS cache with TTL support and fetch-rate bookkeeping.
 *
 * Caches JWK objects keyed by kid (key ID) with a configurable
 * time-to-live. Supports invalidation for key rotation scenarios.
 *
 * Expired entries are retained — but only for a bounded grace window
 * (served through {@see getStale()} until they exceed {@see $maxStaleAge})
 * so a validator under a forged-unknown-kid flood can keep verifying
 * legitimately rotated keys while its refetch is rate-limited, WITHOUT the
 * stale set becoming a permanent revocation hole (phlix-server-devices-011):
 * a key the hub has rotated away stops being accepted for stale reads once
 * it is older than the ceiling, and beyond-age entries are purged on every
 * access so memory growth is bounded too.
 *
 * @package Phlix\Hub
 * @since 0.11.0
 */
final class JwksCache
{
    /**
     * Cache entries keyed by kid.
     *
     * stored_at/expires_at live on the monotonic hrtime-seconds clock (process
     * uptime), never the wall clock — see S-server-devices-16.
     *
     * @var array<string, array{jwk: array<string, mixed>, stored_at: float, expires_at: float}>
     */
    private array $cache = [];

    /** @var int Cache TTL in seconds (default 900 = 15 minutes) */
    private int $ttl;

    /** @var int Maximum age (seconds since stored) an entry may still serve {@see getStale()} reads */
    private int $maxStaleAge;

    /** @var float|null Monotonic hrtime seconds of the last recorded JWKS fetch attempt; null = never. */
    private ?float $lastFetchAttemptAt = null;

    /** @var \Closure(): float Monotonic now-seam returning hrtime seconds; injectable for deterministic tests. */
    private \Closure $monotonicNow;

    /**
     * Creates a new JwksCache.
     *
     * @param int      $ttl         Cache TTL in seconds (default 900).
     * @param int|null $maxStaleAge Seconds a stored entry remains eligible for
     *                              {@see getStale()} reads (default: 2 x $ttl).
     *                              Entries older than this are dropped on access
     *                              and never served, even stale.
     * @param \Closure():float|null $monotonicNow Override of the monotonic
     *                              now-clock (returns seconds); tests inject a
     *                              deterministic clock, production defaults to
     *                              hrtime(true) / 1e9 (S-server-devices-16).
     */
    public function __construct(int $ttl = 900, ?int $maxStaleAge = null, ?\Closure $monotonicNow = null)
    {
        $this->ttl = $ttl;
        $this->maxStaleAge = $maxStaleAge ?? $ttl * 2;
        $this->monotonicNow = $monotonicNow ?? static fn(): float => hrtime(true) / 1_000_000_000;
    }

    /**
     * Gets a cached JWK by key ID.
     *
     * Returns null if the key is not cached OR if the cached entry
     * has expired. Expired entries within the stale grace window are
     * retained (still served by {@see getStale()}) while a refetch is
     * cooling down; beyond-age entries are purged here.
     *
     * @param string $kid The key ID to look up.
     *
     * @return array<string, mixed>|null The JWK array, or null if not found/expired.
     */
    public function get(string $kid): ?array
    {
        $this->purgeBeyondStaleAge();

        $entry = $this->cache[$kid] ?? null;

        if ($entry === null) {
            return null;
        }

        if ($entry['expires_at'] <= ($this->monotonicNow)()) {
            return null;
        }

        return $entry['jwk'];
    }

    /**
     * Gets a cached JWK by key ID, ignoring its expiry — but not its age.
     *
     * Used by the validator as the cooldown fallback: serving the last-known
     * key for an already-seen kid beats dropping every request while the
     * refetch is rate-limited (a key rotation that already happened on the
     * hub keeps validating until the next successful fetch refreshes it).
     * The grace window is capped at {@see $maxStaleAge}: an entry stored
     * longer ago than that is purged and never served, so a revoked key
     * cannot survive indefinitely on the stale path (phlix-server-devices-011).
     *
     * @param string $kid The key ID to look up.
     *
     * @return array<string, mixed>|null The JWK array if cached within the
     *                                   stale grace window, else null.
     */
    public function getStale(string $kid): ?array
    {
        $entry = $this->cache[$kid] ?? null;

        if ($entry === null) {
            return null;
        }

        if (($this->monotonicNow)() > $entry['stored_at'] + $this->maxStaleAge) {
            unset($this->cache[$kid]);

            return null;
        }

        return $entry['jwk'];
    }

    /**
     * Records that a JWKS fetch attempt was just made (success or failure).
     *
     * @return void
     */
    public function noteFetchAttempt(): void
    {
        $this->lastFetchAttemptAt = ($this->monotonicNow)();
    }

    /**
     * Whether a fetch attempt happened within the last $cooldownSeconds.
     *
     * A cooldown of 0 or less disables rate-limiting (always false), and a
     * cache that never recorded an attempt is never cooling down.
     *
     * @param int $cooldownSeconds Minimum seconds between refetch attempts.
     *
     * @return bool True while the cooldown window is still open.
     */
    public function isFetchCoolingDown(int $cooldownSeconds): bool
    {
        if ($cooldownSeconds <= 0 || $this->lastFetchAttemptAt === null) {
            return false;
        }

        return (($this->monotonicNow)() - $this->lastFetchAttemptAt) < $cooldownSeconds;
    }

    /**
     * Stores a JWK in the cache with the configured TTL.
     *
     * Purges beyond-age entries first (memory growth clause): stale-read
     * eligibility is bounded in time, and dead entries are dropped at the
     * next write rather than accumulating forever.
     *
     * @param string $kid The key ID.
     * @param array<string, mixed> $jwk The JWK array to cache.
     *
     * @return void
     */
    public function set(string $kid, array $jwk): void
    {
        $this->purgeBeyondStaleAge();

        $now = ($this->monotonicNow)();

        $this->cache[$kid] = [
            'jwk' => $jwk,
            'stored_at' => $now,
            'expires_at' => $now + $this->ttl,
        ];
    }

    /**
     * Drops every entry whose stale grace window has elapsed.
     *
     * Strict `>` comparison: an entry exactly maxStaleAge old is still
     * eligible, one second older is gone. Called from the accessors so the
     * cache cannot grow unboundedly on long-lived processes.
     *
     * @return void
     */
    private function purgeBeyondStaleAge(): void
    {
        $now = ($this->monotonicNow)();

        foreach ($this->cache as $kid => $entry) {
            if ($now > $entry['stored_at'] + $this->maxStaleAge) {
                unset($this->cache[$kid]);
            }
        }
    }

    /**
     * Invalidates all cached JWKS.
     *
     * Used when a key rotation is detected or when explicit
     * cache invalidation is required.
     *
     * @return void
     */
    public function invalidate(): void
    {
        $this->cache = [];
    }

    /**
     * Returns all cached JWKS.
     *
     * @return array<string, array<string, mixed>> All cached JWKs (excludes expired).
     */
    public function getAll(): array
    {
        $this->purgeBeyondStaleAge();

        $now = ($this->monotonicNow)();
        $result = [];

        foreach ($this->cache as $kid => $entry) {
            if ($entry['expires_at'] > $now) {
                $result[$kid] = $entry['jwk'];
            }
        }

        return $result;
    }
}
