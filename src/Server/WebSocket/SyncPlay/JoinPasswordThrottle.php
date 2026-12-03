<?php

/**
 * Phlix media server component: WebSocket.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Server\WebSocket\SyncPlay;

/**
 * R17-04 (budget math widened by S-server-auth-28): sliding-window throttle
 * for FAILED group-join password attempts on the SyncPlay WebSocket.
 *
 * A password-protected room is a brute-force target: without a limit, a
 * single authenticated socket can try candidate digests back-to-back as
 * fast as it can write frames. This throttle counts only FAILED join
 * attempts; when a window exceeds the ceiling the caller reject-closes the
 * socket (mirroring the inline-close discipline of the WS_CONNECT handshake
 * limiter in {@see \Phlix\Server\WebSocket\WebSocketServer::onWebSocketConnect()}
 * — the connection is closed, never merely warned).
 *
 * The original R17-04 shape — documented here honestly because it is being
 * amended, not quietly replaced — keyed the window on the CONNECTION alone
 * and cleared it at close. That was deliberate at the time (a held socket is
 * the only guess stream it modeled), but it left a named residual gap
 * (finding phlix-server-auth-048): cycling connections granted a fresh
 * 10-per-60s budget against the room password each time, and the per-IP
 * ws_connect limiter bounds the reconnect RATE, not the guess total. S-server-auth-28
 * closes both axes:
 *
 *  - failures are keyed per (connection, group) — an honest member mistyping
 *    GROUP-A no longer spends GROUP-B's budget (and vice versa);
 *  - a cross-connection (client IP, group) failed-join tally survives socket
 *    churn, so the guess budget follows the SOURCE, not the connection id.
 *
 * The rejection wire shape is unchanged: same envelope, same message prose,
 * zero new error codes — only the budget arithmetic widened.
 *
 * Deliberately in-memory and process-local: the `:8097` WS worker runs
 * `count=1`, so per-worker state IS server-wide state for this socket, the
 * same rationale as the WS_CONNECT limiter. The IP tally is fed from the
 * handshake-resolved client IP that WebSocketServer stamps on the wrapper
 * under {@see self::CLIENT_IP_SESSION_KEY}; peers that never got the stamp
 * (bare TCP paths, test doubles) fall back to the (connection, group) window
 * alone — the tally only ever tightens, never loosens, the ceiling.
 *
 * A successful join clears the CONNECTION-side windows (honest re-joins stay
 * free) but deliberately NOT the IP tally: the tally tracks the guess
 * stream, and a correct digest is never recorded as a failure — an honest
 * member who knows the password can always join, while a source that
 * guessed wrongly past its ceiling stays throttled until the window slides.
 * Failed joins produce no close event on the IP side, so every
 * {@see self::recordFailure()} sweeps expired stamps out of the tally, which
 * keeps its memory bounded by recent window activity.
 *
 * Pure logic — no clock, socket, or global reads inside; the caller
 * supplies the timestamp, which keeps the window arithmetic directly
 * testable.
 */
final class JoinPasswordThrottle
{
    /**
     * Session-data key carrying the handshake-resolved client IP.
     *
     * Written by WebSocketServer::onWebSocketConnect() (trusted-proxy-aware
     * resolution) and read back in the join path, so the per-IP tally works
     * even though the HAProxy loopback front makes the raw peer address
     * useless.
     */
    public const CLIENT_IP_SESSION_KEY = 'phlix_ws_client_ip';

    /** Failed attempts allowed per window before the socket is reject-closed. */
    public const MAX_FAILED_ATTEMPTS_PER_WINDOW = 10;

    /** Sliding window length in seconds. */
    public const WINDOW_SECONDS = 60;

    /** @var array<string, array<string, list<int>>> connection id -> group id -> failure timestamps (ascending by arrival) */
    private array $failures = [];

    /** @var array<string, array<string, list<int>>> client IP -> group id -> failure timestamps, surviving connection churn */
    private array $ipFailures = [];

    private readonly int $maxAttempts;

    private readonly int $windowSeconds;

    public function __construct(
        int $maxAttempts = self::MAX_FAILED_ATTEMPTS_PER_WINDOW,
        int $windowSeconds = self::WINDOW_SECONDS,
    ) {
        if ($maxAttempts < 1) {
            throw new \InvalidArgumentException('maxAttempts must be >= 1');
        }
        if ($windowSeconds < 1) {
            throw new \InvalidArgumentException('windowSeconds must be >= 1');
        }
        $this->maxAttempts = $maxAttempts;
        $this->windowSeconds = $windowSeconds;
    }

    /**
     * Records one failed password attempt for a (connection, group) pair at
     * `$now`, and — when `$clientIp` is supplied — for the same (IP, group)
     * pair across connections.
     *
     * @param string      $connectionId Socket identity (per-group window key).
     * @param int         $now          Caller-supplied unix timestamp.
     * @param string      $groupId      Target room; failure budgets are scoped
     *                                   per group so unrelated rooms never share one window.
     * @param string|null $clientIp     Handshake-resolved IP for the
     *                                   cross-connection tally, or null when the peer has
     *                                   no stamp (then only the socket window runs).
     *
     * @return bool True when either window has now EXCEEDED the ceiling — the
     *               caller must reject-close the socket.
     */
    public function recordFailure(
        string $connectionId,
        int $now,
        string $groupId = '',
        ?string $clientIp = null,
    ): bool {
        $recent = $this->slide($this->failures[$connectionId][$groupId] ?? [], $now);
        $recent[] = $now;
        $this->failures[$connectionId][$groupId] = $recent;
        $tripped = count($recent) > $this->maxAttempts;

        if ($clientIp !== null) {
            $this->sweepIpTally($now);
            $ipRecent = $this->ipFailures[$clientIp][$groupId] ?? [];
            $ipRecent[] = $now;
            $this->ipFailures[$clientIp][$groupId] = $ipRecent;
            $tripped = $tripped || count($ipRecent) > $this->maxAttempts;
        }

        return $tripped;
    }

    /**
     * Clears the connection-side windows for a socket (successful join, or
     * the connection closing — the latter keeps the socket map bounded).
     *
     * Deliberately does NOT clear the per-IP tally: reconnecting is exactly
     * the churn this tally must survive (phlix-server-auth-048), and it is
     * reclaimed by window slide in {@see self::sweepIpTally()} instead.
     */
    public function reset(string $connectionId): void
    {
        unset($this->failures[$connectionId]);
    }

    /**
     * Drops stamps at or outside the sliding window of one key's list.
     *
     * @param list<int> $timestamps
     * @return list<int>
     */
    private function slide(array $timestamps, int $now): array
    {
        $recent = [];
        foreach ($timestamps as $timestamp) {
            if ($timestamp > $now - $this->windowSeconds) {
                $recent[] = $timestamp;
            }
        }

        return $recent;
    }

    /**
     * Reclaims every expired (IP, group) entry. Runs on each tallied failure
     * because no close event exists for an IP: stale sources must not pin
     * memory forever. Cost is O(active source count), bounded by window
     * activity and by the failure rate the throttle itself imposes.
     */
    private function sweepIpTally(int $now): void
    {
        foreach ($this->ipFailures as $clientIp => $groups) {
            foreach (array_keys($groups) as $groupId) {
                /** @var list<int> $timestamps */
                $timestamps = $this->ipFailures[$clientIp][$groupId];
                $recent = $this->slide($timestamps, $now);
                if ($recent === []) {
                    unset($this->ipFailures[$clientIp][$groupId]);
                } else {
                    $this->ipFailures[$clientIp][$groupId] = $recent;
                }
            }
            if ($this->ipFailures[$clientIp] === []) {
                unset($this->ipFailures[$clientIp]);
            }
        }
    }
}
