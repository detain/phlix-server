<?php

/**
 * Phlix media server component: Casting.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Casting;

/**
 * Process-wide admission counter for cast session state polls [S-server-devices-05].
 *
 * Every casting transport (Chromecast, Roku, DLNA PlayTo) runs a resident
 * 5-second poll per session, and each tick performs ONE synchronous,
 * time-bounded LAN fetch (5-10 s bound per leg — see
 * {@see \Phlix\Common\Net\LanEndpointGuard} and the timeout constants on the
 * individual clients). A single bounded fetch is a registered exception, not
 * a problem; the blast radius is the product: N live sessions polling at the
 * same moment can stack N x 10 s of blocked worker time on one tick, and one
 * slow or unanswerable device turns into every session's stall.
 *
 * This class caps how many of those polls may be in flight at once inside one
 * worker. A tick that cannot get admission SKIPS its beat — it is not charged
 * as a poll failure (the device did nothing wrong; the budget did), so the
 * three-strike abandon ladder keeps measuring device health, not local
 * congestion. The next tick 5 s later tries again.
 *
 * The counter is static and process-local on purpose: the resource it bounds
 * (one worker's event loop blocked by synchronous reads) is process-local,
 * and every casting session object lives in exactly one worker. Cross-worker
 * pile-ups are re-entrant only through the same 5 s cadence and are handled
 * where they matter — the per-leg fetch bounds themselves.
 *
 * @package Phlix\Casting
 * @since 1.5.0
 */
final class CastPollBudget
{
    /**
     * Maximum number of cast state polls allowed in flight per worker at the
     * same instant. Four covers a generous single-device burst (state,
     * position, artwork and transport probes) while keeping the worst-case
     * stacked stall at 4 x the per-leg bound instead of sessions x bound.
     */
    public const MAX_ACTIVE_POLLS = 4;

    /** @var int Polls currently admitted (in flight) in this process. */
    private static int $inFlight = 0;

    /**
     * Attempt to admit one poll tick.
     *
     * @return bool true when the caller owns a budget slot and MUST pair
     *               this call with {@see end()} in a finally block; false
     *               when the cap is reached and the tick must be skipped
     *               without charging a poll failure.
     */
    public static function tryBegin(): bool
    {
        if (self::$inFlight >= self::MAX_ACTIVE_POLLS) {
            return false;
        }

        self::$inFlight++;

        return true;
    }

    /**
     * Release one admitted slot. Never dips below zero so a stray release
     * cannot silently widen the budget for everyone else.
     */
    public static function end(): void
    {
        self::$inFlight = max(0, self::$inFlight - 1);
    }

    /**
     * Current in-flight count (observation seam for tests and diagnostics).
     */
    public static function inFlight(): int
    {
        return self::$inFlight;
    }

    /**
     * Reset the counter. Test seam only — production code never calls it;
     * every admission is paired with a release in the same tick's finally.
     */
    public static function reset(): void
    {
        self::$inFlight = 0;
    }
}
