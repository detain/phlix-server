<?php

/**
 * Phlix media server component: WebSocket.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Server\WebSocket;

/**
 * Manages active WebSocket connections in a thread-safe manner.
 *
 * This class implements a singleton pattern to provide global
 * access to the connection pool from anywhere in the application.
 *
 * @author Phlix Media Server Team
 * @version 1.0.0
 * @description Singleton connection pool for managing active WebSocket connections.
 * @see Connection For the connection wrapper class
 * @see ConnectionInterface For the connection contract
 */
class ConnectionPool
{
    /** @var ConnectionPool Singleton instance */
    private static ConnectionPool $instance;

    /** @var array<string, ConnectionInterface> Active connections indexed by ID */
    private array $connections = [];

    /** @var array<int, ConnectionInterface> Connections indexed by TcpConnection object ID for O(1) lookup */
    private array $connectionsByObjectId = [];

    /** @var array<string, array<string, ConnectionInterface>> Connections indexed by userId */
    private array $connectionsByUserId = [];

    /** @var array<string, array<string, ConnectionInterface>> Connections indexed by sessionId */
    private array $connectionsBySessionId = [];

    /**
     * Gets the singleton ConnectionPool instance.
     *
     * @return ConnectionPool The singleton instance
     *
     * @description Returns the global connection pool for managing all active WebSocket connections.
     */
    public static function getInstance(): ConnectionPool
    {
        if (!isset(self::$instance)) {
            self::$instance = new self();
        }
        return self::$instance;
    }

    /**
     * Adds a connection to the pool.
     *
     * @param ConnectionInterface $connection The connection to add
     * @return void
     */
    public function add(ConnectionInterface $connection): void
    {
        $id = $connection->getId();

        // Identity-gated slot takeover (S-auth-29 / phlix-server-auth-054).
        // A Connection id embeds spl_object_id($tcp) plus a uniqid()
        // microsecond stamp, so a recycled Workerman object-id slot whose
        // replacement wrapper is minted within the same microsecond can
        // re-register an id a retiring wrapper still occupies. Overwriting
        // the primary map alone would strand the incumbent in the derived
        // indexes (a dead connection findByUserId() keeps handing out), so
        // unlink it first — never touching slots the new registration owns.
        $incumbent = $this->connections[$id] ?? null;
        if ($incumbent !== null && $incumbent !== $connection) {
            $this->purgeDerivedEntries($id, $incumbent);
        }

        $this->connections[$id] = $connection;

        // Index by TcpConnection object ID for O(1) findConnection lookup
        if ($connection instanceof Connection) {
            $tcpConnection = $connection->getConnection();
            $objectId = spl_object_id($tcpConnection);
            $this->connectionsByObjectId[$objectId] = $connection;

            // Index by userId for O(1) sendToUser lookup
            $userId = $connection->getUserId();
            if ($userId !== null) {
                $this->connectionsByUserId[$userId] ??= [];
                $this->connectionsByUserId[$userId][$id] = $connection;
            }

            // Index by sessionId for O(1) sendToSession lookup
            $sessionId = $connection->getSessionId();
            if ($sessionId !== null) {
                $this->connectionsBySessionId[$sessionId] ??= [];
                $this->connectionsBySessionId[$sessionId][$id] = $connection;
            }
        }
    }

    /**
     * Removes a connection from the pool.
     *
     * Identity gate (S-auth-29 / phlix-server-auth-054): when the expected
     * connection is supplied, eviction is gated on object identity — the same
     * mapping-gate discipline as WebSocketServer::finalizeConnectionTeardown().
     * A late close of a retired wrapper (Workerman defers destroy()/onClose
     * behind an undrained send buffer) can arrive after a replacement session
     * has re-registered under the reused id; an unconditional by-id unset
     * would then evict the NEW live session, hiding it from every pool-driven
     * broadcast until its next inbound frame re-adds it. With the gate, that
     * stale teardown pass is a no-op.
     *
     * @param string $id The connection ID to remove
     * @param ConnectionInterface|null $connection When given, the entry is
     *        removed only if the pool's current occupant of $id is this exact
     *        object; a legacy id-only call removes whatever occupies the slot
     * @return void
     */
    public function remove(string $id, ?ConnectionInterface $connection = null): void
    {
        $registered = $this->connections[$id] ?? null;
        if ($registered === null) {
            return;
        }

        if ($connection !== null && $registered !== $connection) {
            // The slot belongs to a different, live connection: this call is
            // the retired wrapper's late teardown. Leaving every index alone
            // is correct — under an id collision the replacement's add()
            // already overwrote (or identity-gated purged) the incumbent's
            // derived slots, so nothing here still points at the dead object.
            return;
        }

        unset($this->connections[$id]);
        $this->purgeDerivedEntries($id, $registered);
    }

    /**
     * Unlinks derived-index entries that still point at exactly one wrapper.
     *
     * Every unset below is identity-gated: under an id-reuse collision a
     * derived slot may already belong to the replacement registration (the
     * object-id map shares the recycled number, the user/session leaves
     * share the reused connection id), so an unconditional unset would evict
     * the live replacement instead of the retired wrapper it names. Indexes
     * must never outlive the primary-map entry they index, and never preempt
     * a live one (see clear()).
     *
     * @param string $id The connection id the user/session leaves are keyed under
     * @param ConnectionInterface $connection The retired wrapper to unlink
     * @return void
     */
    private function purgeDerivedEntries(string $id, ConnectionInterface $connection): void
    {
        if (! $connection instanceof Connection) {
            return;
        }

        $objectId = spl_object_id($connection->getConnection());
        if (($this->connectionsByObjectId[$objectId] ?? null) === $connection) {
            unset($this->connectionsByObjectId[$objectId]);
        }

        $userId = $connection->getUserId();
        if ($userId !== null) {
            if (($this->connectionsByUserId[$userId][$id] ?? null) === $connection) {
                unset($this->connectionsByUserId[$userId][$id]);
            }
            if (($this->connectionsByUserId[$userId] ?? []) === []) {
                unset($this->connectionsByUserId[$userId]);
            }
        }

        $sessionId = $connection->getSessionId();
        if ($sessionId !== null) {
            if (($this->connectionsBySessionId[$sessionId][$id] ?? null) === $connection) {
                unset($this->connectionsBySessionId[$sessionId][$id]);
            }
            if (($this->connectionsBySessionId[$sessionId] ?? []) === []) {
                unset($this->connectionsBySessionId[$sessionId]);
            }
        }
    }

    /**
     * Gets a connection by ID.
     *
     * @param string $id The connection ID to look up
     * @return ConnectionInterface|null The connection or null if not found
     */
    public function get(string $id): ?ConnectionInterface
    {
        return $this->connections[$id] ?? null;
    }

    /**
     * Gets a connection by TcpConnection object ID (O(1) lookup).
     *
     * @param \Workerman\Connection\TcpConnection $tcpConnection The Workerman TCP connection
     * @return ConnectionInterface|null The connection or null if not found
     */
    public function getByObjectId(\Workerman\Connection\TcpConnection $tcpConnection): ?ConnectionInterface
    {
        $objectId = spl_object_id($tcpConnection);

        return $this->connectionsByObjectId[$objectId] ?? null;
    }

    /**
     * Gets all active connections.
     *
     * @return array<ConnectionInterface> Array of all connections
     */
    public function all(): array
    {
        return array_values($this->connections);
    }

    /**
     * Gets the total number of active connections.
     *
     * @return int Connection count
     */
    public function count(): int
    {
        return count($this->connections);
    }

    /**
     * Finds all connections for a specific user.
     *
     * A user may have multiple connections (e.g., multiple devices).
     * Uses indexed lookup for O(1) retrieval when the connection is a
     * {@see Connection} instance (which updates indexes on userId change).
     * Falls back to linear scan for non-Connection test doubles.
     *
     * @param string $userId The user ID to search for
     * @return array<ConnectionInterface> Array of matching connections
     */
    public function findByUserId(string $userId): array
    {
        // Fast path: indexed lookup for real Connection instances
        if (isset($this->connectionsByUserId[$userId])) {
            return array_values($this->connectionsByUserId[$userId]);
        }

        // Fallback: linear scan for test doubles that don't extend Connection
        $found = [];
        foreach ($this->connections as $connection) {
            if ($connection->getUserId() === $userId) {
                $found[] = $connection;
            }
        }
        return $found;
    }

    /**
     * Finds all connections in a specific session.
     * Uses indexed lookup for O(1) retrieval when the connection is a
     * {@see Connection} instance (which updates indexes on sessionId change).
     * Falls back to linear scan for non-Connection test doubles.
     *
     * @param string $sessionId The session ID to search for
     * @return array<ConnectionInterface> Array of matching connections
     */
    public function findBySessionId(string $sessionId): array
    {
        // Fast path: indexed lookup for real Connection instances
        if (isset($this->connectionsBySessionId[$sessionId])) {
            return array_values($this->connectionsBySessionId[$sessionId]);
        }

        // Fallback: linear scan for test doubles that don't extend Connection
        $found = [];
        foreach ($this->connections as $connection) {
            if ($connection->getSessionId() === $sessionId) {
                $found[] = $connection;
            }
        }
        return $found;
    }

    /**
     * Updates the indexes for a connection after its userId or sessionId changes.
     *
     * Called by the connection itself when setAuthenticated() or setSessionId() is invoked.
     *
     * @param Connection $connection The connection to re-index
     * @param string|null $oldUserId The previous userId (null if not previously set)
     * @param string|null $oldSessionId The previous sessionId (null if not previously set)
     * @return void
     */
    public function updateIndexes(Connection $connection, ?string $oldUserId, ?string $oldSessionId): void
    {
        $connectionId = $connection->getId();
        $newUserId = $connection->getUserId();
        $newSessionId = $connection->getSessionId();

        // Update userId index: remove from old, add to new
        if ($oldUserId !== null && $oldUserId !== $newUserId) {
            unset($this->connectionsByUserId[$oldUserId][$connectionId]);
            if ($this->connectionsByUserId[$oldUserId] === []) {
                unset($this->connectionsByUserId[$oldUserId]);
            }
        }
        if ($newUserId !== null && $newUserId !== $oldUserId) {
            $this->connectionsByUserId[$newUserId] ??= [];
            $this->connectionsByUserId[$newUserId][$connectionId] = $connection;
        }

        // Update sessionId index: remove from old, add to new
        if ($oldSessionId !== null && $oldSessionId !== $newSessionId) {
            unset($this->connectionsBySessionId[$oldSessionId][$connectionId]);
            if ($this->connectionsBySessionId[$oldSessionId] === []) {
                unset($this->connectionsBySessionId[$oldSessionId]);
            }
        }
        if ($newSessionId !== null && $newSessionId !== $oldSessionId) {
            $this->connectionsBySessionId[$newSessionId] ??= [];
            $this->connectionsBySessionId[$newSessionId][$connectionId] = $connection;
        }
    }

    /**
     * Removes all connections from the pool, resetting every derived index.
     *
     * The object-id / userId / sessionId maps are keyed by connections that
     * stop existing the moment the primary map is emptied, so clearing only
     * `connections` would strand stale entries that outlive their wrappers:
     * `findByUserId()`/`findBySessionId()`/`getByObjectId()` fast paths would
     * then resolve connections that were never added (or were removed), and
     * since the pool is a process-wide singleton this leaks across the
     * random-ordered suite. Indexes must never outlive the map they index.
     *
     * @return void
     *
     * @description Clears all connections and their index entries. Useful for
     * testing or server shutdown.
     */
    public function clear(): void
    {
        $this->connections = [];
        $this->connectionsByObjectId = [];
        $this->connectionsByUserId = [];
        $this->connectionsBySessionId = [];
    }
}
