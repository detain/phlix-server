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
use Phlix\Common\Database\PruneDeadline;
use Phlix\Common\Database\RetentionPrune;
use Phlix\Shared\Database\WriteResult;
use Workerman\MySQL\Connection;

/**
 * Shared, DB-backed TTL-windowed rate limiter (SV-4.15 sub-step e).
 *
 * A cluster/cross-worker-safe {@see RateLimiterInterface} implementation backed
 * by the `rate_limit_buckets` table (migration 085). One row per opaque bucket
 * key (`rate_key` natural PK — e.g. `register:<ip>` or `webauthn_start:<user>`)
 * holds the current window's `attempts` counter and its `reset_at` Unix expiry,
 * so EVERY resident worker process shares one counter for a key.
 *
 * ## Why (vs the worker-local {@see RateLimiter})
 *
 * The worker-local {@see RateLimiter} keeps its bucket map on the instance, so
 * each of the server's HTTP workers counts INDEPENDENTLY and the real
 * brute-force budget is roughly `max × workers` (~14× with 14 workers) instead
 * of the intended `max` — a genuine weakening on brute-force surfaces
 * (register / refresh / WebAuthn). Backing the bucket with a single shared row
 * per key unifies the counter across all workers. Surfaces where a soft
 * per-worker budget is acceptable stay on the in-memory {@see RateLimiter};
 * only the genuinely-global profiles are bound here.
 *
 * This mirrors the shape of the server's existing IP-keyed
 * {@see \Phlix\Auth\DbLoginRateLimitStore} (migration 074), generalised to an
 * OPAQUE key and the {@see RateLimiterInterface} contract. The `login` surface
 * keeps using {@see \Phlix\Auth\DbLoginRateLimitStore} / migration 074
 * unchanged — this is a NEW, additive limiter for the other surfaces.
 *
 * ## Semantics (identical to {@see RateLimiter})
 *
 * - {@see hit()} records one attempt: a fresh (or expired) window restarts the
 *   counter at 1 with `reset_at = now + window`; an active window increments
 *   and keeps its `reset_at`. Returns the resulting {@see RateLimitState}
 *   (`limited` once `attempts >= max`). The counter mutation is an atomic
 *   `INSERT … ON DUPLICATE KEY UPDATE` so concurrent workers can't lose an
 *   increment (the shared-store race the in-memory version cannot have), and
 *   the post-write window travels BACK ON THE SAME STATEMENT — the UPDATE
 *   clause's trailing assignment packs `(attempts, reset_at)` into the
 *   connection's `LAST_INSERT_ID()` slot, which the MySQL OK-packet delivers
 *   as the statement's insert-id. No re-SELECT is needed on the hot path
 *   (S-server-platform-13); see the wire-protocol section below for the
 *   packing contract and the conservative fallback when a driver returns
 *   something off-protocol.
 * - {@see peek()} inspects WITHOUT recording (read-only, no writes — it may run
 *   on a hot path); an absent or expired window reports an empty, unlimited
 *   state.
 * - {@see reset()} clears the bucket row (e.g. after a successful auth).
 *
 * ## DB conventions (server rules — differ from the hub donor)
 *
 * - `Workerman\MySQL\Connection` with POSITIONAL `?` placeholders (the server's
 *   `PhlixMySQLConnection`/`PooledMySQLConnection` support positional `?`),
 *   mirroring {@see \Phlix\Auth\DbLoginRateLimitStore}. The hub's donor
 *   `DbRateLimiter` uses NAMED `:param` placeholders — do not confuse the two.
 * - The bounded sweep binds its `LIMIT` as a native PHP INT. Under the project
 *   DB layer's emulated prepares a PHP string maps to `PDO::PARAM_STR`, which
 *   PDO QUOTES, so a stringified `LIMIT` renders `LIMIT '100'` → MySQL error
 *   1064 (this store's IP-keyed sibling hit exactly this). Passing an int binds
 *   as `PARAM_INT` (unquoted) and defends against a future regression.
 *
 * ## Table bound
 *
 * The table holds one row per distinct key (not per attempt), but expired rows
 * for keys that never return accumulate, so {@see hit()} runs a bounded
 * `DELETE … WHERE reset_at <= ? LIMIT <int>` sweep to keep it from growing
 * without bound — mirroring {@see \Phlix\Auth\DbLoginRateLimitStore}. The sweep
 * is EVENT-THROTTLED: it runs only on window-OPENING results (a fresh insert or
 * a re-arm past expiry) and never on an in-window increment, so the repeated-key
 * brute-force hot path costs exactly ONE statement. Throttling by wall-clock
 * time inside the process was rejected deliberately — the integration net
 * ({@see \Phlix\Tests\Integration\Common\RateLimit\DbRateLimiterWindowRaceRealDbTest})
 * pins reclaim-on-unrelated-fresh-hit deterministically, and a static time-gate
 * would turn that into cross-test flake roulette.
 *
 * ## Read-through wire protocol (S-server-platform-13)
 *
 * The UPDATE clause ends with `attempts = LAST_INSERT_ID(attempts *
 * 4294967296 + reset_at) DIV 4294967296`. MySQL evaluates the assignment list
 * LEFT-TO-RIGHT, so the trailing expression sees the post-`IF()` window: it
 * packs the true `attempts` into the high 32 bits and `reset_at` into the low
 * 32 bits, `LAST_INSERT_ID(expr)` both RETURNS the pack (the stored column then
 * divides it back down to the untouched true `attempts`) and REMEMBERS it, so
 * the statement's OK-packet insert-id carries the whole bucket. A fresh INSERT
 * never evaluates the UPDATE clause, leaving the slot at 0 — which the client
 * decodes as exactly `(1, :reset)` without reading anything back at all.
 *
 * Bounds: with both columns `INT UNSIGNED` the pack reaches 2^64-1, but a
 * decoded slot is only trusted while it round-trips through PHP's signed
 * 64-bit int (attempts < 2^31 — i.e. more than 2.1 billion hits on one key in
 * one window). Anything off-protocol (slot 0, an unreadable return shape, an
 * out-of-band pack) is treated as a window-opening single hit at the reset
 * this call computed, mirroring the pre-protocol `stateFrom(1, $reset)`
 * fallback. `reset_at` lives in the low 32 unsigned bits, matching the
 * column's own 2038 boundary exactly — the pack neither adds nor hides a
 * date-range limit.
 *
 * @package Phlix\Common\RateLimit
 */
final class DbRateLimiter implements RateLimiterInterface
{
    /** Expired rows removed per {@see hit()} sweep batch (bounds the table). */
    private const int CLEANUP_BATCH_SIZE = 100;

    /**
     * Radix of the read-through pack (2^32): `attempts` occupies the high
     * words, `reset_at` the low 32 bits — matching the columns' own ranges.
     */
    private const int PACK_BASE = 4294967296;

    /**
     * Largest digit-string {@see decodeSlot()} may trust ((int) must not
     * saturate). Equals (string) PHP_INT_MAX on the 64-bit platforms this
     * estate ships; a literal because PHP constant expressions forbid casts.
     */
    private const string PACK_MAX_DIGITS = '9223372036854775807';

    /** Validated window length in seconds (>= 1). */
    private readonly int $windowSeconds;

    /** Validated maximum attempts per window (>= 1). */
    private readonly int $maxAttempts;

    /**
     * Unix-timestamp clock. Injectable so tests advance time deterministically;
     * defaults to {@see time()}.
     *
     * @var Closure(): int
     */
    private readonly Closure $clock;

    /**
     * @param Connection             $db            Workerman MySQL connection (positional `?`)
     * @param int                    $windowSeconds length of the counting window in seconds
     * @param int                    $maxAttempts   attempts allowed within a window before `limited`
     * @param (callable(): int)|null $clock         unix-timestamp source (defaults to {@see time()})
     */
    public function __construct(
        private readonly Connection $db,
        int $windowSeconds = 900,
        int $maxAttempts = 5,
        ?callable $clock = null,
    ) {
        $this->windowSeconds = $windowSeconds > 0 ? $windowSeconds : 1;
        $this->maxAttempts = $maxAttempts > 0 ? $maxAttempts : 1;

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
        $reset = $now + $this->windowSeconds;

        // Atomic increment/restart and read-through result in ONE statement
        // (never split into a read-then-write): a fresh or expired window
        // restarts at 1 with a new reset_at; an active window increments and
        // keeps its reset_at. The whole update is a single INSERT … ON
        // DUPLICATE KEY UPDATE so concurrent workers cannot lose an increment,
        // and the trailing assignment ships the post-write window back on the
        // statement's OK-packet insert-id (class docblock: read-through wire
        // protocol) instead of a second re-SELECT. Positional `?` throughout.
        $slot = $this->db->query(
            'INSERT INTO rate_limit_buckets (rate_key, attempts, reset_at, created_at) '
            . 'VALUES (?, 1, ?, ?) '
            . 'ON DUPLICATE KEY UPDATE '
            . 'attempts = IF(reset_at <= ?, 1, attempts + 1), '
            . 'reset_at = IF(reset_at <= ?, ?, reset_at)'
            . ', attempts = LAST_INSERT_ID(attempts * 4294967296 + reset_at) DIV 4294967296',
            [$key, $reset, $now, $now, $now, $reset]
        );

        // slot 0 / off-protocol / failed statement => the UPDATE clause never
        // ran (or its result is untrustworthy): the window opened to a single
        // hit at OUR reset. The failure arm is decided by the estate SSOT
        // helper (S342) — wroteNothing(false/null) — and every numeric shape
        // still goes through decodeSlot, whose off-protocol arms (0, '0',
        // non-digit, beyond-band) return null and reach the same branch.
        $window = WriteResult::wroteNothing($slot) ? null : self::decodeSlot($slot);

        if ($window === null) {
            // Bounded reclamation of stale rows — a window-opening event is
            // exactly the moment an expired row could have been re-armed or a
            // fresh key inserted. Never touches the row we just wrote (its
            // reset_at > now).
            $this->sweepExpired($now);

            return $this->stateFrom(1, $reset);
        }

        [$attempts, $resetAt] = $window;

        if ($attempts <= 1) {
            // The window just re-armed past expiry — same cleanup moment as a
            // fresh insert. An in-window increment stays one statement.
            $this->sweepExpired($now);
        }

        return $this->stateFrom($attempts, $resetAt);
    }

    /**
     * Unpack the read-through slot the upsert's OK-packet insert-id carries
     * into the post-write `[attempts, reset_at]` window.
     *
     * Returns null whenever the value is OFF-PROTOCOL — the fresh-insert zero
     * (the window is then known to be `(1, :reset)` without any read-back), a
     * driver return that is not an integer digit-string, or a pack beyond
     * PHP's signed-int band (attempts >= 2^31). Callers treat null as
     * "window opened to a single hit at the reset we computed" — the same
     * conservative shape the pre-protocol re-SELECT fallback reported when its
     * row raced away to null.
     *
     * @return array{0: int, 1: int}|null
     */
    private static function decodeSlot(mixed $slot): ?array
    {
        if (is_int($slot)) {
            $value = $slot;
        } elseif (is_string($slot) && preg_match('/^\d{1,19}$/', $slot) === 1) {
            if (strlen($slot) === strlen(self::PACK_MAX_DIGITS) && strcmp($slot, self::PACK_MAX_DIGITS) > 0) {
                return null;
            }
            $value = (int) $slot;
        } else {
            return null;
        }

        if ($value < self::PACK_BASE) {
            return null;
        }

        $attempts = intdiv($value, self::PACK_BASE);
        $resetAt = $value % self::PACK_BASE;

        if ($attempts < 1 || $resetAt < 1) {
            return null;
        }

        return [$attempts, $resetAt];
    }

    /**
     * @inheritDoc
     */
    #[\Override]
    public function reset(string $key): void
    {
        $this->db->query('DELETE FROM rate_limit_buckets WHERE rate_key = ?', [$key]);
    }

    /**
     * @inheritDoc
     */
    #[\Override]
    public function peek(string $key): RateLimitState
    {
        $now = ($this->clock)();
        $row = $this->fetchBucket($key);

        if ($row === null || $row['reset_at'] <= $now) {
            return $this->emptyState();
        }

        return $this->stateFrom($row['attempts'], $row['reset_at']);
    }

    /**
     * Read the bucket row for `$key`, or null when absent.
     *
     * @return array{attempts: int, reset_at: int}|null
     */
    private function fetchBucket(string $key): ?array
    {
        $result = $this->db->query(
            'SELECT attempts, reset_at FROM rate_limit_buckets WHERE rate_key = ?',
            [$key]
        );

        if (!is_array($result) || !isset($result[0]) || !is_array($result[0])) {
            return null;
        }

        /** @var array<string, mixed> $row */
        $row = $result[0];

        return [
            'attempts' => self::toInt($row['attempts'] ?? 0),
            'reset_at' => self::toInt($row['reset_at'] ?? 0),
        ];
    }

    /**
     * Coerce a query-result cell (typed `mixed` under strict analysis) to a
     * non-negative int, defaulting to 0 for non-numeric values.
     */
    private static function toInt(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    /**
     * Bounded sweep of expired rows via the shared retention-prune engine
     * (D-14). The `LIMIT` is bound as a native int so the project's emulated
     * prepares don't quote it (see class docblock — a string LIMIT renders
     * `LIMIT '100'` → MySQL 1064).
     *
     * SOFT posture (B-03.3 janitor law): this sweep rides the rate-limit
     * decision path, so a failing sweep must not 500 the request that merely
     * triggered cleanup — the engine swallows and the next call retries.
     * Migration cured the previously-throwing janitor to this documented
     * posture (disclosed in the D-14 register).
     */
    private function sweepExpired(int $now): void
    {
        RetentionPrune::sweep(
            $this->db,
            'rate_limit_buckets',
            'reset_at',
            PruneDeadline::atMostUnixTime($now),
            self::CLEANUP_BATCH_SIZE,
            failLoud: false
        );
    }

    /**
     * Build a state snapshot from a live bucket's counters.
     */
    private function stateFrom(int $attempts, int $resetAt): RateLimitState
    {
        $remaining = $this->maxAttempts - $attempts;

        return new RateLimitState(
            count: $attempts,
            remaining: $remaining > 0 ? $remaining : 0,
            resetAt: $resetAt,
            limited: $attempts >= $this->maxAttempts,
            limit: $this->maxAttempts,
        );
    }

    /**
     * The empty (unlimited, full-remaining) state for an absent/expired window.
     */
    private function emptyState(): RateLimitState
    {
        return new RateLimitState(
            count: 0,
            remaining: $this->maxAttempts,
            resetAt: 0,
            limited: false,
            limit: $this->maxAttempts,
        );
    }
}
