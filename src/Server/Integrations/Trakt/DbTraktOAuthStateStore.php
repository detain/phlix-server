<?php

/**
 * Phlix media server component: Trakt.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Server\Integrations\Trakt;

use Phlix\Common\Database\PruneDeadline;
use Phlix\Common\Database\RetentionPrune;
use Phlix\Shared\Database\WriteResult;
use Phlix\Common\Util\RowMap;
use Phlix\Common\Uuid;
use Workerman\MySQL\Connection;

/**
 * DB-backed implementation of {@see TraktOAuthStateStore}.
 *
 * Stores Trakt OAuth PKCE state entries in a database table instead of $_SESSION,
 * which causes state leakage between Workerman workers/requests.
 *
 * Uses the unified `oauth_state_store` table with provider = 'trakt' and
 * data JSON containing {code_verifier}.
 *
 * Each entry has a 10-minute TTL to prevent stale state accumulation.
 * Expired entries are cleaned up on each {@see consume()} call.
 *
 * @since 0.16.0
 */
final class DbTraktOAuthStateStore implements TraktOAuthStateStore
{
    /**
     * Provider identifier for Trakt in the unified oauth_state_store table.
     */
    private const string PROVIDER = 'trakt';

    /**
     * Default TTL for state entries in seconds (10 minutes).
     */
    private const int TTL_SECONDS = 600;

    /**
     * Number of expired entries to delete per cleanup batch.
     */
    private const int CLEANUP_BATCH_SIZE = 100;

    private Connection $db;
    private int $ttlSeconds;

    /**
     * Create a new DbTraktOAuthStateStore instance.
     *
     * @param Connection $db Workerman MySQL connection instance
     * @param int        $ttlSeconds Optional TTL in seconds (default: 600 = 10 minutes)
     */
    public function __construct(Connection $db, int $ttlSeconds = self::TTL_SECONDS)
    {
        $this->db = $db;
        $this->ttlSeconds = $ttlSeconds > 0 ? $ttlSeconds : self::TTL_SECONDS;
    }

    /**
     * Persist a PKCE code verifier keyed by the state value.
     *
     * @param string      $state        Unique state identifier
     * @param string      $codeVerifier PKCE code verifier
     * @param string|null $userId       Identity that initiated the flow
     *                                  (migration 110); NULL for unbound rows.
     *
     * @throws \RuntimeException If database insert fails
     */
    #[\Override]
    public function put(string $state, string $codeVerifier, ?string $userId = null): void
    {
        $id = Uuid::v4();
        $expiresAt = time() + $this->ttlSeconds;
        $data = json_encode(['code_verifier' => $codeVerifier]);
        // M-4: parse at the boundary — an empty identity is NO identity.
        $boundUserId = ($userId === '') ? null : $userId;

        $result = $this->db->query(
            "INSERT INTO oauth_state_store (id, provider, state_value, user_id, data, expires_at)
             VALUES (?, ?, ?, ?, ?, FROM_UNIXTIME(?))",
            [$id, self::PROVIDER, $state, $boundUserId, $data, $expiresAt]
        );

        // This was `$result === false`, which could never fire: the client
        // THROWS on a real error and has no `return false` at all. `null` — a
        // zero-row INSERT, or an unrecognised leading keyword after a reformat
        // — is the falsy value it does return, and an unpersisted state must
        // not be handed to the caller as if it had been stored. See
        // {@see WriteResult} for the measured return table and both traps.
        if (WriteResult::wroteNothing($result)) {
            throw new \RuntimeException('Failed to persist Trakt OAuth state to database');
        }
    }

    /**
     * One-shot lookup and deletion of the entry for a given state.
     *
     * Returns null if the state was never issued, has already been consumed,
     * or has expired (TTL exceeded).
     *
     * Cleans up expired entries in batches to prevent table bloat.
     *
     * @param string $state State value to consume
     *
     * @return string|null The code verifier if found and consumed, null otherwise
     */
    #[\Override]
    public function consume(string $state): ?string
    {
        $entry = $this->consumeWithIdentity($state);

        return $entry === null ? null : $entry['code_verifier'];
    }

    /**
     * One-shot consume that also reports the identity (migration 110
     * `user_id` column) the entry was bound to at initiation.
     *
     * @return array{code_verifier: string, user_id: ?string}|null null with the
     *         same refusal semantics as {@see consume()}; a row whose user_id
     *         is NULL (issued before M-4, or by a 2-arg put) comes back bound
     *         to null so the CALLER decides — the Trakt callback refuses
     *         unbound state.
     */
    #[\Override]
    public function consumeWithIdentity(string $state): ?array
    {
        // Atomic consume: SELECT within transaction, then DELETE
        $entry = $this->fetchAndDelete($state);
        if ($entry === null) {
            $this->cleanupExpiredEntries();
            return null;
        }

        $this->cleanupExpiredEntries();

        return $entry;
    }

    /**
     * Fetch the entry and delete it atomically within a transaction.
     *
     * @param string $state State value to look up
     *
     * @return array{code_verifier: string, user_id: ?string}|null The consumed
     *         entry, or null when nothing valid was found.
     */
    private function fetchAndDelete(string $state): ?array
    {
        $this->db->beginTrans();
        try {
            $result = $this->db->query(
                "SELECT data, user_id FROM oauth_state_store"
                . " WHERE provider = ? AND state_value = ? AND expires_at > NOW()",
                [self::PROVIDER, $state]
            );

            if (!is_array($result) || !isset($result[0]) || !is_array($result[0])) {
                $this->db->rollBackTrans();
                return null;
            }

            /** @var array<string, string|null> $row */
            $row = $result[0];

            $deleteResult = $this->db->query(
                "DELETE FROM oauth_state_store WHERE provider = ? AND state_value = ?",
                [self::PROVIDER, $state]
            );

            // ⚠ FAIL-CLOSED BUT NARROW, AND THE NARROWNESS IS DELIBERATE.
            // For a `delete` the client returns `rowCount()` — an int — so
            // neither `false` (the shape this replaced) nor `null` is
            // reachable for the statement as written. The arm that CAN fire is
            // `null`, and only if this SQL is reformatted so that `DELETE`
            // stops being the first space-delimited token ({@see WriteResult}
            // trap 3), at which point "we cannot tell whether the row was
            // deleted" must not result in handing out a one-shot verifier.
            //
            // It does NOT catch `rowCount() === 0` — a concurrent consumer
            // deleting the row between our non-locking SELECT and this DELETE,
            // i.e. a double-consume of one-shot state. Treating that as a
            // refusal is a behaviour change in an auth path and needs its own
            // real-MySQL proof; S131 measured it and deliberately left it.
            if (WriteResult::wroteNothing($deleteResult)) {
                $this->db->rollBackTrans();
                return null;
            }

            $this->db->commitTrans();

            $rawData = RowMap::nullableStr($row, 'data');
            $data = $rawData === null ? null : json_decode($rawData, true);
            if (!is_array($data)) {
                return null;
            }

            $codeVerifier = is_string($data['code_verifier'] ?? null) ? $data['code_verifier'] : '';

            if ($codeVerifier === '') {
                return null;
            }

            $boundUserId = RowMap::nullableNonEmptyStr($row, 'user_id');

            return ['code_verifier' => $codeVerifier, 'user_id' => $boundUserId];
        } catch (\Throwable) {
            $this->db->rollBackTrans();
            return null;
        }
    }

    /**
     * Delete expired entries in batches to prevent table bloat.
     *
     * Called after each {@see consume()} to lazily clean up stale entries.
     * This approach avoids adding overhead to every put() call.
     *
     * D-14: shared retention-prune engine, SOFT posture — the sweep rides
     * the OAuth callback path, so a failing cleanup must never sink a token
     * exchange that already succeeded (migration cured the previously-
     * throwing janitor; disclosed in the D-14 register).
     */
    private function cleanupExpiredEntries(): void
    {
        RetentionPrune::sweep(
            $this->db,
            'oauth_state_store',
            'expires_at',
            PruneDeadline::notAfterNow(),
            self::CLEANUP_BATCH_SIZE,
            failLoud: false
        );
    }
}
