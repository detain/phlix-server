<?php

/**
 * Phlix media server component: Trakt.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Server\Integrations\Trakt;

/**
 * Server-side store for the Trakt OAuth `state` (CSRF) value and the
 * matching PKCE `code_verifier`.
 *
 * The store is one-shot per `state`: after {@see consume()} the entry
 * MUST be deleted so a malicious party cannot replay a captured
 * authorization code through a stolen state value.
 *
 * Implementations are expected to bind entries to whatever notion of
 * "user" the host already has (JWT subject, DB row keyed by user UUID, …).
 * The production implementation is the DB-backed {@see DbTraktOAuthStateStore}:
 * controllers require an explicit store or a Connection to build one and fail
 * loudly at construction when neither is supplied. (The former `$_SESSION`-backed
 * implementation was removed: under Workerman `$_SESSION` is not request-scoped,
 * so a process-resident worker could leak or cross-redeem one-shot state.)
 *
 * @since 0.16.0
 */
interface TraktOAuthStateStore
{
    /**
     * Persist a `(state, code_verifier)` pair for later one-shot lookup.
     *
     * The optional `$userId` records WHO initiated the flow (the authenticated
     * id at `authorize()` time). M-4 (security audit 2026-09-30): the callback
     * refuses any state whose bound identity does not match the admin
     * completing it, so an attacker can never ride a state issued to somebody
     * else — nor bind the server-wide Trakt account through an unbound flow.
     * `null` means "no identity was resolvable at initiation"; such rows exist
     * for pre-M-4 state issued before a deploy, and MUST be refused by the
     * Trakt callback rather than treated as a wildcard.
     */
    public function put(string $state, string $codeVerifier, ?string $userId = null): void;

    /**
     * Look up the code_verifier matching the supplied state and atomically
     * remove the entry. Returns null if no matching state exists, which
     * MUST be treated as a CSRF failure by callers.
     */
    public function consume(string $state): ?string;

    /**
     * One-shot consume that also reports the identity the entry was bound to.
     *
     * @return array{code_verifier: string, user_id: ?string}|null null when the
     *         state was never issued, already consumed, or expired — identical
     *         refusal semantics to {@see self::consume()}.
     */
    public function consumeWithIdentity(string $state): ?array;
}
