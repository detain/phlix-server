<?php

/**
 * Phlix media server component: Session.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Session;

use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Common\Uuid;
use Phlix\Common\Util\RowMap;
use Workerman\MySQL\Connection;

/**
 * Session manager for device session lifecycle management.
 *
 * This class manages user device sessions including creation, retrieval,
 * activity tracking, and cleanup of stale sessions. Sessions track which
 * devices a user has authenticated from and their last activity time.
 *
 * @author Phlix Team
 * @version 1.0.0
 * @description Manages device sessions for multi-device support including
 *              session creation, tracking, and cleanup of stale sessions.
 * @see PlaybackController For playback session management
 *
 * @property Connection $db Database connection instance
 * @property array<string, array<string, mixed>> $activeSessions In-memory active session cache
 * @property StructuredLogger $logger Application logger
 */
class SessionManager
{
    /** @var Connection Database connection for MySQL queries */
    private Connection $db;

    /** @var array<string, array<string, mixed>> In-memory cache of active sessions indexed by session ID */
    private array $activeSessions = [];

    /** @var StructuredLogger Application logger for session events */
    private StructuredLogger $logger;

    /** @var list<callable(string): void> Listeners notified when a session ends */
    private array $sessionEndListeners = [];

    /**
     * Create a new SessionManager instance.
     *
     * @param Connection $db Workerman MySQL connection instance
     * @param StructuredLogger|null $logger Optional application logger
     *
     * @example
     * ```php
     * $sessionManager = new SessionManager($dbConnection);
     * ```
     */
    public function __construct(Connection $db, ?StructuredLogger $logger = null)
    {
        $this->db = $db;
        $this->logger = $logger ?? $this->createDefaultLogger();
    }

    /**
     * The shared SESSION-channel logger — not a private one in a temp directory.
     *
     * The old body `mkdir()`ed a `sys_get_temp_dir()/phlix_session_<uniqid>`
     * directory on every construction and pointed a private `StructuredLogger`
     * at a log file inside it — a per-instance leak that survived for the life
     * of the worker. `LoggerFactory::get()` returns one cached instance per
     * channel, so the whole family shares a single logger.
     *
     * @return StructuredLogger The shared SESSION channel logger, routed by
     *         `config/logger.php` to `.logs/app.log` and `.logs/error.log` —
     *         an install-dir destination that creates no directory.
     */
    private function createDefaultLogger(): StructuredLogger
    {
        return LoggerFactory::get(LogChannels::SESSION);
    }

    /**
     * Create a new session for a device.
     *
     * If a session already exists for the device, returns the existing
     * session ID and updates its activity timestamp.
     *
     * @param string $userId User UUID who owns this session
     * @param string $deviceId Unique device identifier (e.g., device UUID)
     * @param string $deviceName Human-readable device name
     * @param string $deviceType Device type (e.g., 'mobile', 'desktop', 'tv')
     *
     * @return string Generated or existing session UUID
     *
     * @example
     * ```php
     * $sessionId = $sessionManager->createSession(
     *     'user-uuid-123',
     *     'device-uuid-456',
     *     'iPhone 15 Pro',
     *     'mobile'
     * );
     * ```
     */
    public function createSession(string $userId, string $deviceId, string $deviceName, string $deviceType): string
    {
        // M-4 (security audit 2026-09-29): the device reuse lookup used to be
        // keyed by device_id ALONE, so user B calling createSession with a
        // device id user A had already registered returned A's session id — a
        // cross-user session handle (guessability of the 36-char UUID and
        // downstream 403s were the only thing between that and full session
        // hijack). Reuse is now scoped to the (user, device) pair: a device
        // switching accounts mints a FRESH row instead of inheriting.
        $existing = $this->findSessionForUserDevice($userId, $deviceId);
        if ($existing !== null) {
            $existingId = $existing['id'] ?? null;
            if (is_string($existingId) && $existingId !== '') {
                $this->updateActivity($existingId, $userId);
                return $existingId;
            }
        }

        $sessionId = $this->generateUuid();

        $this->db->query(
            "INSERT INTO sessions (id, user_id, device_id, device_name, device_type) VALUES (?, ?, ?, ?, ?)",
            [$sessionId, $userId, $deviceId, $deviceName, $deviceType]
        );

        $this->activeSessions[$sessionId] = [
            'id' => $sessionId,
            'user_id' => $userId,
            'device_id' => $deviceId,
            'last_activity' => time(),
        ];

        $this->logger->info('Session created', [
            'session_id' => $sessionId,
            'user_id' => $userId,
            'device_id' => $deviceId,
        ]);

        return $sessionId;
    }

    /**
     * Get a session by ID.
     *
     * Checks in-memory cache first, then falls back to database.
     *
     * @param string $sessionId Session UUID to look up
     *
     * @return array<string, mixed>|null Session record or null if not found
     *
     * @example
     * ```php
     * $session = $sessionManager->getSession('session-uuid-123');
     * ```
     */
    public function getSession(string $sessionId): ?array
    {
        if (isset($this->activeSessions[$sessionId])) {
            return $this->activeSessions[$sessionId];
        }

        $result = $this->db->query(
            "SELECT * FROM sessions WHERE id = ?",
            [$sessionId]
        );

        $rows = RowMap::listFromMixed($result);
        return $rows[0] ?? null;
    }

    /**
     * Batch-load sessions by id — one query for the cache misses.
     *
     * Review M10 (srphp major 3): the admin dashboard hydrated every active
     * stream's session with a per-row getSession() poll (~N queries per
     * refresh). This is the same batch law the estate adopted for favorites.
     * Semantics are identical to calling getSession() per id: the in-memory
     * activeSessions cache is consulted first, only the misses go to the
     * database, and an unknown id is simply absent from the returned map
     * (the per-id contract's null).
     *
     * @param list<string> $ids Session UUIDs (duplicates and empty strings are ignored)
     *
     * @return array<string, array<string, mixed>> id-keyed session rows
     */
    public function getSessionsByIds(array $ids): array
    {
        $out = [];
        $missing = [];

        foreach (array_unique($ids) as $id) {
            if ($id === '') {
                continue;
            }
            if (isset($this->activeSessions[$id])) {
                $out[$id] = $this->activeSessions[$id];
                continue;
            }
            $missing[] = $id;
        }

        if ($missing !== []) {
            $placeholders = implode(',', array_fill(0, count($missing), '?'));
            $rows = RowMap::listFromMixed($this->db->query(
                "SELECT * FROM sessions WHERE id IN ({$placeholders})",
                $missing
            ));
            foreach ($rows as $row) {
                $id = $row['id'] ?? null;
                if (is_string($id)) {
                    $out[$id] = $row;
                }
            }
        }

        return $out;
    }

    /**
     * Find a session by device ID.
     *
     * Returns the most recently active session for the device.
     *
     * @param string $deviceId Device UUID to look up
     *
     * @return array<string, mixed>|null Most recent session for device or null
     *
     * @example
     * ```php
     * $session = $sessionManager->findByDeviceId('device-uuid-456');
     * ```
     */
    public function findByDeviceId(string $deviceId): ?array
    {
        $result = $this->db->query(
            "SELECT * FROM sessions WHERE device_id = ? ORDER BY last_activity DESC LIMIT 1",
            [$deviceId]
        );

        $rows = RowMap::listFromMixed($result);
        return $rows[0] ?? null;
    }

    /**
     * Find the session a specific USER holds on a specific DEVICE (M-4).
     *
     * The owner-scoped sibling of {@see findByDeviceId()} and the only shape
     * the create-session reuse path may use: device ids are client-asserted,
     * so a device_id-keyed lookup lets one user's `createSession` claim
     * another user's session row.
     *
     * @param string $userId   Session owner UUID.
     * @param string $deviceId Device UUID.
     *
     * @return array<string, mixed>|null Most recent owned session or null.
     */
    public function findSessionForUserDevice(string $userId, string $deviceId): ?array
    {
        $result = $this->db->query(
            "SELECT * FROM sessions WHERE user_id = ? AND device_id = ? ORDER BY last_activity DESC LIMIT 1",
            [$userId, $deviceId]
        );

        $rows = RowMap::listFromMixed($result);
        return $rows[0] ?? null;
    }

    /**
     * Get all sessions for a user.
     *
     * @param string $userId User UUID to get sessions for
     *
     * @return array<int, array<string, mixed>> Array of session records ordered by last activity
     *
     * @example
     * ```php
     * $sessions = $sessionManager->getUserSessions('user-uuid-123');
     * foreach ($sessions as $session) {
     *     echo $session['device_name'] . ' - last active: ' . $session['last_activity'];
     * }
     * ```
     */
    public function getUserSessions(string $userId): array
    {
        $result = $this->db->query(
            "SELECT * FROM sessions WHERE user_id = ? ORDER BY last_activity DESC",
            [$userId]
        );

        return RowMap::listFromMixed($result);
    }

    /**
     * Update session's last activity timestamp.
     *
     * M-4 (security audit 2026-09-29): takes the asserting owner and scopes the
     * UPDATE with it — the row simply cannot be touched under the wrong
     * account, ownership-blind even if the caller forgets its own check. The
     * in-memory mirror only refreshes when it agrees on the owner (a cached
     * row belonging to someone else is left alone, never resurrected).
     *
     * @param string $sessionId Session UUID to update
     * @param string $userId    Owner whose session may be touched; a mismatch
     *                          (or missing row) makes this a silent no-op in
     *                          SQL — callers that must distinguish use
     *                          {@see getSession()} first.
     *
     * @return void
     *
     * @example
     * ```php
     * $sessionManager->updateActivity('session-uuid-123', 'user-uuid-123');
     * ```
     */
    public function updateActivity(string $sessionId, string $userId): void
    {
        $this->db->query(
            "UPDATE sessions SET last_activity = NOW() WHERE id = ? AND user_id = ?",
            [$sessionId, $userId]
        );

        if (isset($this->activeSessions[$sessionId])) {
            $cachedOwner = $this->activeSessions[$sessionId]['user_id'] ?? null;
            if ($cachedOwner === $userId) {
                $this->activeSessions[$sessionId]['last_activity'] = time();
            }
        }
    }

    /**
     * End and delete a session, scoped to its owner (M-4).
     *
     * The DELETE carries the `user_id` predicate, so even a caller that skips
     * the controller-level ownership check cannot end another user's session
     * (defense in depth, mirroring {@see \Phlix\Auth\WebAuthn\WebAuthnCredentialRepository::delete()}'s
     * `WHERE credential_id = ? AND user_id = ?` shape).
     *
     * @param string $sessionId Session UUID to end
     * @param string $userId    Owner whose session may be ended.
     *
     * @return void
     *
     * @example
     * ```php
     * $sessionManager->endSession('session-uuid-123', 'user-uuid-123');
     * ```
     */
    public function endSession(string $sessionId, string $userId): void
    {
        $session = $this->getSession($sessionId);
        if ($session === null) {
            return;
        }
        $owner = $session['user_id'] ?? null;
        if (!is_string($owner) || $owner !== $userId) {
            // Ownership-blind end was the M-4 hole; refuse loudly rather than
            // silently deleting someone else's row.
            $this->logger->warning('Rejected cross-user session end attempt', [
                'session_id' => $sessionId,
                'requesting_user_id' => $userId,
            ]);
            return;
        }

        $this->db->query("DELETE FROM sessions WHERE id = ? AND user_id = ?", [$sessionId, $userId]);
        unset($this->activeSessions[$sessionId]);

        $this->logger->info('Session ended', ['session_id' => $sessionId]);

        // phlix-server-auth-044: tell owners of resident per-session state
        // (registered via onSessionEnded) that this session is gone.
        $this->notifySessionEnded($sessionId);
    }

    /**
     * Register a listener notified when a session ends.
     *
     * Fires on both death paths this class can name sessions for: an explicit
     * {@see self::endSession()} and the idle sweep in
     * {@see self::cleanupStaleSessions()} — the latter is the death
     * certificate of ABANDONED sessions (closed tab, dropped network, crashed
     * client): none of them ever sends the stop request, so per-session
     * in-memory state can only be reclaimed through this hook. The blind
     * {@see self::endAllUserSessions()} DELETE cannot name the rows it
     * removes, so it does not notify; state it leaves behind must be bounded
     * by its owner (phlix-server-auth-044: PlaybackController caps its map).
     *
     * @param callable(string): void $listener Receives the ended session UUID.
     *
     * @return void
     */
    public function onSessionEnded(callable $listener): void
    {
        $this->sessionEndListeners[] = $listener;
    }

    /**
     * Fan out a session-end notification to every registered listener.
     *
     * @param string $sessionId Session UUID that just ended.
     *
     * @return void
     */
    private function notifySessionEnded(string $sessionId): void
    {
        foreach ($this->sessionEndListeners as $listener) {
            $listener($sessionId);
        }
    }

    /**
     * End all sessions for a user, optionally except one.
     *
     * Useful for "logout everywhere" functionality.
     *
     * @param string $userId User UUID to end sessions for
     * @param string|null $exceptSessionId Optional session ID to keep
     *
     * @return void
     *
     * @example
     * ```php
     * // End all sessions except current
     * $sessionManager->endAllUserSessions('user-uuid-123', $currentSessionId);
     *
     * // End ALL sessions
     * $sessionManager->endAllUserSessions('user-uuid-123');
     * ```
     */
    public function endAllUserSessions(string $userId, ?string $exceptSessionId = null): void
    {
        $sql = "DELETE FROM sessions WHERE user_id = ?";
        $params = [$userId];

        if ($exceptSessionId) {
            $sql .= " AND id != ?";
            $params[] = $exceptSessionId;
        }

        $this->db->query($sql, $params);

        $this->logger->info('All user sessions ended', [
            'user_id' => $userId,
            'except_session' => $exceptSessionId,
        ]);
    }

    /**
     * Clean up stale sessions older than max idle time.
     *
     * @param int $maxIdleSeconds Maximum idle time in seconds (default: 86400 = 24 hours)
     *
     * @return int Number of sessions cleaned up — exactly the set the sweep
     *         harvested under its single cutoff evaluation (minors M-SERVER-85)
     *
     * @example
     * ```php
     * $cleaned = $sessionManager->cleanupStaleSessions(86400);
     * echo "Cleaned up $cleaned stale sessions";
     * ```
     */
    public function cleanupStaleSessions(int $maxIdleSeconds = 86400): int
    {
        // R19-03: clock unification. last_activity is WRITTEN with the database
        // clock (updateActivity() uses NOW(), and the column defaults to
        // CURRENT_TIMESTAMP), so the idle cutoff must be computed by the
        // database too — DATE_SUB(NOW(), INTERVAL ? SECOND). The previous
        // date('Y-m-d H:i:s', time() - $idle) built a PHP-local-time string and
        // compared it against DB-clock timestamps: whenever the host TZ differed
        // from MySQL's, every session looked stale (or never stale) by the whole
        // UTC offset — a nightly mass-logout on any TZ-mismatched host.
        // Migration 113 adds the sessions(last_activity) index this scan needs.
        $result = $this->db->query(
            'SELECT id FROM sessions WHERE last_activity < DATE_SUB(NOW(), INTERVAL ? SECOND)',
            [$maxIdleSeconds]
        );

        $rows = RowMap::listFromMixed($result);

        // minors M-SERVER-85 (W-min109): the DELETE used to RE-EVALUATE the
        // same NOW()-based predicate a second later. Seconds ticking between
        // the two statements silently widened the window, so the returned
        // count understated what actually left the table — every time rows
        // crossed the line in between. The sweep now rides the house
        // two-phase law (StatsCollector R19-10 / hub ServerReaper): harvest
        // ids under ONE NOW(), then `DELETE ... WHERE id IN (...)` — never a
        // DELETE with an unbounded range predicate (that form also holds gap
        // locks across the whole expired window). The count is, by
        // construction, exactly the set removed.
        $ids = [];
        foreach ($rows as $row) {
            $id = $row['id'] ?? null;
            // Session ids are CHAR(36) UUIDs, but depending on driver mode
            // SELECT can hand back ints or numeric strings. Accept any
            // non-empty scalar and bind it through placeholders — the id
            // never interpolates into SQL.
            if ((is_int($id) && $id >= 0) || (is_string($id) && $id !== '')) {
                $ids[] = $id;
            }
        }

        $count = count($ids);

        if ($count > 0) {
            $placeholders = implode(',', array_fill(0, $count, '?'));
            $this->db->query(
                "DELETE FROM sessions WHERE id IN ({$placeholders})",
                $ids
            );

            $this->logger->info('Cleaned up stale sessions', ['count' => $count]);

            // phlix-server-auth-044: the sweep reclaims abandoned sessions;
            // notify per-id so resident per-session state is dropped with
            // them. Ids ride in as strings (CHAR(36) UUIDs) but driver mode
            // may hand back ints — cast to the client-supplied string form;
            // an id no listener knows simply clears nothing.
            foreach ($ids as $id) {
                $this->notifySessionEnded((string) $id);
            }
        }

        return $count;
    }

    /**
     * Get count of active in-memory sessions.
     *
     * Note: This only counts sessions in the in-memory cache, not total DB sessions.
     *
     * @return int Number of active cached sessions
     *
     * @example
     * ```php
     * $activeCount = $sessionManager->getActiveSessionCount();
     * ```
     */
    public function getActiveSessionCount(): int
    {
        return count($this->activeSessions);
    }

    /**
     * Get list of online user IDs.
     *
     * Users with activity within the last 5 minutes are considered online.
     *
     * @return array<int, string> Array of online user IDs
     *
     * @example
     * ```php
     * $onlineUsers = $sessionManager->getOnlineUsers();
     * echo "Users online: " . count($onlineUsers);
     * ```
     */
    public function getOnlineUsers(): array
    {
        // R19-03: DB-clock cutoff (see cleanupStaleSessions() for the law);
        // the (last_activity) index from migration 113 serves this range scan.
        $result = $this->db->query(
            'SELECT DISTINCT user_id FROM sessions WHERE last_activity > DATE_SUB(NOW(), INTERVAL ? SECOND)',
            [300] // 5 minutes
        );

        $rows = RowMap::listFromMixed($result);
        $userIds = [];
        foreach ($rows as $row) {
            $userId = $row['user_id'] ?? null;
            if (is_string($userId)) {
                $userIds[] = $userId;
            }
        }
        return $userIds;
    }

    /**
     * Generate a UUID v4 string.
     *
     * @return string UUID in standard format
     */
    private function generateUuid(): string
    {
        return Uuid::v4();
    }
}
