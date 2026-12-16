<?php

/**
 * Phlix media server component: OAuth2.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Plugins\OAuth2;

use Phlix\Common\Database\PruneDeadline;
use Phlix\Common\Database\RetentionPrune;
use Phlix\Shared\Database\WriteResult;
use Phlix\Common\Util\RowMap;
use Phlix\Common\Uuid;
use Workerman\MySQL\Connection;

/**
 * DB-backed implementation of {@see OAuth2StateStore}.
 *
 * Stores PKCE state entries in the unified `oauth_state_store` table (migration
 * 048) instead of `$_SESSION`, which leaks/races across Workerman workers and
 * requests (see CLAUDE.md "Workerman Session Model"). The `provider` column tags
 * the owning provider family (e.g. `github`), so a single table serves OIDC,
 * GitHub, Trakt, Last.fm, etc. without key collisions.
 *
 * Each entry has a TTL to prevent stale-state accumulation; expired entries are
 * swept in batches on each {@see consume()} call. Mirrors
 * {@see \Phlix\Plugins\Oidc\DbOidcStateStore} minus the OIDC `nonce`.
 *
 * @package Phlix\Plugins\OAuth2
 * @since 0.102.0
 */
final class DbOAuth2StateStore implements OAuth2StateStore
{
    /** Default TTL for state entries in seconds (10 minutes). */
    private const int TTL_SECONDS = 600;

    /** Number of expired entries to delete per cleanup batch. */
    private const int CLEANUP_BATCH_SIZE = 100;

    private Connection $db;
    private string $provider;
    private int $ttlSeconds;

    /**
     * @param Connection $db         Workerman MySQL connection instance.
     * @param string     $provider   Provider family tag (e.g. `github`) written to
     *                               the `oauth_state_store.provider` column.
     * @param int        $ttlSeconds Optional TTL in seconds (default 600).
     */
    public function __construct(Connection $db, string $provider, int $ttlSeconds = self::TTL_SECONDS)
    {
        $this->db = $db;
        $this->provider = $provider;
        $this->ttlSeconds = $ttlSeconds > 0 ? $ttlSeconds : self::TTL_SECONDS;
    }

    /**
     * Persist a PKCE verifier keyed by the state value.
     *
     * @param array<string, mixed>|null $context Optional server-side context
     *                                          (e.g. a link intent) stored in the
     *                                          same `data` JSON and returned by
     *                                          {@see consume()}. Never exposed to
     *                                          the client.
     *
     * @throws \RuntimeException If the database insert fails.
     */
    #[\Override]
    public function put(string $state, string $codeVerifier, ?array $context = null): void
    {
        $id = Uuid::v4();
        $expiresAt = time() + $this->ttlSeconds;
        $payload = [
            'code_verifier' => $codeVerifier,
        ];
        if ($context !== null && $context !== []) {
            $payload['context'] = $context;
        }
        $data = json_encode($payload);

        $result = $this->db->query(
            "INSERT INTO oauth_state_store (id, provider, state_value, data, expires_at)
             VALUES (?, ?, ?, ?, FROM_UNIXTIME(?))",
            [$id, $this->provider, $state, $data, $expiresAt],
        );

        // This was `$result === false`, which could never fire: the client
        // THROWS on a real error and has no `return false` at all. `null` — a
        // zero-row INSERT, or an unrecognised leading keyword after a reformat
        // — is the falsy value it does return, and an unpersisted state must
        // not be handed to the caller as if it had been stored. See
        // {@see WriteResult} for the measured return table and both traps.
        if (WriteResult::wroteNothing($result)) {
            throw new \RuntimeException('Failed to persist OAuth2 state to database');
        }
    }

    /**
     * One-shot lookup and deletion of the entry for a given state.
     *
     * @return array{code_verifier: string, context?: array<string, mixed>}|null
     */
    #[\Override]
    public function consume(string $state): ?array
    {
        $entry = $this->fetchAndDelete($state);
        $this->cleanupExpiredEntries();

        return $entry;
    }

    /**
     * Fetch the entry and delete it atomically within a transaction.
     *
     * The SELECT takes a `FOR UPDATE` row lock (review r1, Finding 11): without it
     * two concurrent callbacks carrying the same state could BOTH read the row
     * before either DELETE landed, and the "one-shot" replay guarantee would be
     * advisory only. With the lock the second reader blocks until the first
     * transaction commits and then sees no row.
     *
     * @return array{code_verifier: string, context?: array<string, mixed>}|null
     */
    private function fetchAndDelete(string $state): ?array
    {
        $this->db->beginTrans();
        try {
            $result = $this->db->query(
                "SELECT data FROM oauth_state_store
                 WHERE provider = ? AND state_value = ? AND expires_at > NOW()
                 FOR UPDATE",
                [$this->provider, $state],
            );

            if (!is_array($result) || !isset($result[0]) || !is_array($result[0])) {
                $this->db->rollBackTrans();
                return null;
            }

            /** @var array<string, mixed> $row */
            $row = $result[0];

            $deleteResult = $this->db->query(
                "DELETE FROM oauth_state_store WHERE provider = ? AND state_value = ?",
                [$this->provider, $state],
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
            // It does NOT catch `rowCount() === 0`. In THIS class that is fine:
            // the SELECT above holds a `FOR UPDATE` row lock (review r1,
            // Finding 11), so no concurrent consumer can have deleted the row
            // between the read and this DELETE. ⚠ The three sibling stores —
            // {@see \Phlix\Plugins\Oidc\DbOidcStateStore},
            // {@see \Phlix\Server\Integrations\Trakt\DbTraktOAuthStateStore}
            // and {@see \Phlix\Server\Integrations\Lastfm\DbLastfmOAuthStateStore}
            // — do NOT take that lock, so for them a zero-row DELETE is a real
            // double-consume signal that nothing tests. S131 measured it and
            // deliberately left it: closing it is a behaviour change in an auth
            // path that needs its own real-MySQL proof.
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

            $entry = ['code_verifier' => $codeVerifier];
            if (isset($data['context']) && is_array($data['context'])) {
                /** @var array<string, mixed> $context */
                $context = $data['context'];
                $entry['context'] = $context;
            }

            return $entry;
        } catch (\Throwable) {
            $this->db->rollBackTrans();
            return null;
        }
    }

    /**
     * Delete expired entries in batches to prevent table bloat.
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
