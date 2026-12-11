<?php

/**
 * Phlix media server component: Auth.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Auth;

use Phlix\Auth\Dto\UserRow;
use Phlix\Common\Http\PageLimit;
use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Uuid;
use Phlix\Common\Util\RowMap;
use Phlix\Plugins\ThemeRegistryFleetSync;
use Phlix\Shared\Auth\PasswordHasher as SharedHasher;
use Phlix\Shared\Database\UpsertSyntax;
use Phlix\Shared\Database\WriteResult;
use Phlix\Shared\Security\CredentialDigest;
use Phlix\Theming\BuiltInThemes;
use Phlix\Theming\ThemeSourceRegistry;
use Workerman\MySQL\Connection;

/**
 * User repository for user data access and management.
 *
 * This class provides comprehensive data access operations for user
 * management including user creation, retrieval, updates, password
 * verification, and user settings management.
 *
 * @author Phlix Team
 * @version 1.0.0
 * @description Provides data access layer for user entities with support
 *              for authentication, profile management, and settings storage.
 * @see AuthManager For authentication orchestration
 * @see UserProfileManager For profile-specific operations
 *
 * @property Connection $db Database connection instance
 */
class UserRepository
{
    /** @var Connection Database connection for MySQL queries */
    private Connection $db;

    /**
     * Process theme registry (the container singleton PluginLoader enables
     * plugin themes into and ThemesController lists from), or null when this
     * instance was built without DI wiring — in that fallback only the
     * host-owned {@see BuiltInThemes::IDS} are accepted as writable theme ids.
     */
    private ?ThemeSourceRegistry $themeSources;

    /**
     * S498 pool-freshness reconciler for the theme write path (2026-11-06
     * cure): consulted before validating a submitted theme so a peer worker's
     * enable is visible even when this worker never served a themes GET
     * since. Null in unwired harnesses — then theme validation keeps exactly
     * the pre-cure law (built-ins ∪ this process's registry).
     */
    private ?ThemeRegistryFleetSync $themeFleetSync;

    // NOTE: Cache architecture (S-server-auth-06, findings phlix-server-auth-002
    // / phlix-server-auth-045):
    //
    //  - INSTANCE scope. These caches were previously `private static`, which
    //    made them process-wide (shared across every UserRepository instance in
    //    the same Workerman worker / PHPUnit process). Under PHPUnit's default
    //    single-process execution this meant one test's cached row (keyed on a
    //    generic id/username like "user-1" or "alice") could leak into an
    //    unrelated, later-running test that happened to reuse the same key with
    //    a different mock DB — producing order-dependent failures (see
    //    UserRepositoryStatusTest::test_get_status_returns_disabled_for_disabled_user
    //    and ProviderManagerTest::test_fallback_to_password_auth). Each
    //    UserRepository is already constructed per-request (bound to a single
    //    `$db` connection), so scoping the cache to the instance gives the same
    //    within-request caching behaviour without the cross-instance leak.
    //
    //  - POINTER layout, symmetric invalidation. The full row is stored ONCE,
    //    in `$cacheById`; `$cacheByUsername` / `$cacheByEmail` hold only
    //    {id, expires_at} pointers into it. Every write path forgets the single
    //    primary entry via {@see self::forgetUserRow()}, and an alias whose row
    //    was forgotten can never resolve to a stale copy — the username/email
    //    lookup falls through to its own `WHERE username` / `WHERE email`
    //    re-read. The previous three-full-copies layout let a post-write login
    //    on a resident instance serve a stale password_hash or status through
    //    the username alias while only the by-id map was invalidated (finding
    //    phlix-server-auth-002, High).
    //
    //  - BOUNDED residency. Each map is a hard-capped insertion-order LRU
    //    ({@see self::lruPut()}, the same contract as AuthManager's
    //    $userStatusCache and ItemRepository::$genreFacetCache), so a long-lived
    //    instance cannot accumulate one entry per distinct user forever
    //    (finding phlix-server-auth-045, Low).
    //
    //  - WHAT THIS CACHE MAY SERVE: informational row data (including the
    //    password_hash consulted by {@see self::verifyPassword()}, which reads
    //    through {@see self::findById()}) for the lifetime of THIS instance —
    //    same-instance writes invalidate it immediately via the pointer docket
    //    above. The revocation path NEVER reads account status or the token
    //    watermark from here: getStatus() / getAuthState() hit the DB every
    //    call (M-6, security audit 2026-09-29 — the M-6 law, re-pinned by
    //    AuthManagerStatusCacheTest::test_revocation_ceiling_is_the_single_
    //    five_second_layer, is that exactly one status cache may sit under the
    //    documented ceiling, and it lives in AuthManager; a repo-level status/
    //    watermark layer here is forbidden), and the single authoritative ≤5s
    //    revocation ceiling lives in AuthManager::$userStatusCache.

    /** @var array<string, array{user: array<string, mixed>, expires_at: int}> Full user rows keyed by id — the single row store every alias points into */
    private array $cacheById = [];

    /** @var array<string, array{id: string, expires_at: int}> username -> id pointers into {@see self::$cacheById} */
    private array $cacheByUsername = [];

    /** @var array<string, array{id: string, expires_at: int}> email -> id pointers into {@see self::$cacheById} */
    private array $cacheByEmail = [];

    /**
     * Cache TTL in seconds (60). Bounds INFORMATIONAL row staleness for reads
     * that never touch the revocation path (see the class-level NOTE). Bounded
     * residency does not wait on this TTL: entries unused past the LRU caps
     * below are evicted by {@see self::lruPut()} regardless of expiry.
     */
    private const CACHE_TTL = 60;

    /**
     * Hard cap on distinct full user rows retained in the primary map. A
     * residency tuning knob (rows are the memory; finding phlix-server-auth-045),
     * NOT a security constant — no safety property depends on a row being
     * present in or absent from this cache.
     */
    private const CACHE_MAX_ROWS = 2000;

    /**
     * Hard cap on username/email alias pointers retained in EACH alias map.
     * Pointer entries are tiny ({id, expires_at}) and are only useful while
     * their primary row survives, so this ceiling sits above
     * {@see self::CACHE_MAX_ROWS}. Tuning knob, not a security constant.
     */
    private const CACHE_MAX_POINTERS = 5000;

    /**
     * Create a new UserRepository instance.
     *
     * @param Connection $db Workerman MySQL connection instance
     * @param ThemeSourceRegistry|null $themeSources Container singleton holding
     *        the enabled plugin theme ids; null restricts theme writes to the
     *        built-in ids ({@see BuiltInThemes::IDS}) only.
     * @param ThemeRegistryFleetSync|null $themeFleetSync S498 reconciler run
     *        before theme validation on settings writes carrying a `theme`
     *        value; null (unwired harness) keeps the pre-cure validation law.
     *
     * @example
     * ```php
     * $repo = new UserRepository($dbConnection);
     * ```
     */
    public function __construct(
        Connection $db,
        ?ThemeSourceRegistry $themeSources = null,
        ?ThemeRegistryFleetSync $themeFleetSync = null
    ) {
        $this->db = $db;
        $this->themeSources = $themeSources;
        $this->themeFleetSync = $themeFleetSync;
    }

    /**
     * Find a user by their unique identifier.
     *
     * @param string $id User UUID to look up
     *
     * @return array<string, mixed>|null User record with all fields including
     *         password_hash, or null if user not found
     *
     * @example
     * ```php
     * $user = $repo->findById('550e8400-e29b-41d4-a716-446655440000');
     * ```
     */
    public function findById(string $id): ?array
    {
        $now = time();

        // Check the primary store first; a hit is re-appended so hot rows
        // survive LRU trimming (insertion-order contract, see class NOTE).
        if (isset($this->cacheById[$id])) {
            $entry = $this->cacheById[$id];
            if ($entry['expires_at'] > $now) {
                $this->lruPut($this->cacheById, $id, $entry, self::CACHE_MAX_ROWS);
                return $entry['user'];
            }
            unset($this->cacheById[$id]);
        }

        $result = $this->db->query("SELECT * FROM users WHERE id = ?", [$id]);
        $user = UserRow::firstFromMixed($result);

        if ($user !== null) {
            $this->lruPut($this->cacheById, $id, [
                'user' => $user,
                'expires_at' => $now + self::CACHE_TTL,
            ], self::CACHE_MAX_ROWS);
        }

        return $user;
    }

    /**
     * Find a user by their username.
     *
     * @param string $username Username to look up (case-sensitive)
     *
     * @return array<string, mixed>|null User record or null if not found
     *
     * @example
     * ```php
     * $user = $repo->findByUsername('john_doe');
     * ```
     */
    public function findByUsername(string $username): ?array
    {
        $now = time();

        // Follow the alias pointer into the single primary store. A pointer
        // whose row was forgotten by any write path — or whose row/TTL lapsed —
        // cannot resolve to a cached copy: we fall through to the username
        // re-read below, which is the symmetric-invalidation guarantee
        // (S-server-auth-06; see class NOTE).
        $pointer = $this->followAlias($this->cacheByUsername, $username, $now);
        if ($pointer !== null && isset($this->cacheById[$pointer['id']])) {
            $entry = $this->cacheById[$pointer['id']];
            if ($entry['expires_at'] > $now) {
                $this->lruPut($this->cacheById, $pointer['id'], $entry, self::CACHE_MAX_ROWS);
                $this->lruPut($this->cacheByUsername, $username, $pointer, self::CACHE_MAX_POINTERS);
                return $entry['user'];
            }
        }

        $result = $this->db->query(
            "SELECT * FROM users WHERE username = ?",
            [$username]
        );
        $user = UserRow::firstFromMixed($result);

        if ($user !== null) {
            $this->storeRowAndAlias($user, $this->cacheByUsername, $username, $now);
        }

        return $user;
    }

    /**
     * Find a user by id, but only when the row's `is_admin` flag is
     * set. Returns `null` for unknown ids and for known-but-non-admin
     * users alike. Used by
     * {@see \Phlix\Server\Http\Middleware\AdminMiddleware} to gate the
     * `/api/v1/admin/*` JSON API in Step A.5.
     *
     * Security: callers MUST treat any non-null return as "this user
     * is allowed to perform privileged operations". Do not leak the
     * distinction between "user does not exist" and "user is not
     * admin" to the HTTP boundary — both should map to 403 / 404.
     *
     * @param string $id User UUID to look up.
     *
     * @return array<string, mixed>|null Row when the user exists and
     *         `is_admin = 1`, otherwise null.
     *
     * @since 0.10.0 (Step A.5)
     */
    public function findAdminById(string $id): ?array
    {
        // S1 security fix: a disabled admin must be treated as a non-admin, so
        // gate on status = 'active' as well as is_admin. Without this predicate
        // a suspended admin still passes AdminMiddleware::checkAccess().
        $result = $this->db->query(
            "SELECT * FROM users WHERE id = ? AND is_admin = 1 AND status = 'active'",
            [$id]
        );
        if (!is_array($result) || !isset($result[0]) || !is_array($result[0])) {
            return null;
        }
        /** @var array<string, mixed> $row */
        $row = $result[0];
        return $row;
    }

    /**
     * The active-admin set for the auth-method lock-out guard (F7 R2).
     *
     * Deliberately narrow projection — id + whether a password credential
     * exists — over exactly the population the guard protects: `is_admin = 1
     * AND status = 'active'`, the same predicate as
     * {@see self::findAdminById()} (an admin account disabled mid-incident is
     * not someone the toggles must keep a door open for). `password_hash` has
     * been nullable since migration 091 (external-provider-only accounts), so
     * NULL or '' both mean "no password factor".
     *
     * The remaining factors (passkeys, provider identities) are probed per
     * candidate by {@see AuthMethodPolicy} only when the cheap ones cannot
     * answer, so this query stays a single unindexed-but-tiny scan of the
     * admin minority of `users`.
     *
     * @return list<array{id: string, has_password: bool}>
     */
    public function findActiveAdminsForLockoutProbe(): array
    {
        $result = $this->db->query(
            "SELECT id, (password_hash IS NOT NULL AND password_hash <> '') AS has_password"
                . " FROM users WHERE is_admin = 1 AND status = 'active'",
        );
        if (!is_array($result)) {
            return [];
        }

        $admins = [];
        foreach ($result as $row) {
            if (!is_array($row) || !is_string($row['id'] ?? null)) {
                continue;
            }
            $admins[] = [
                'id' => $row['id'],
                // MySQL answers the boolean expression as 1/0 (int or
                // numeric string depending on emulated prepares).
                'has_password' => (bool) $row['has_password'],
            ];
        }

        return $admins;
    }

    /**
     * Look up only a user's account status by id.
     *
     * S1 security fix: the authenticated hot path (token refresh + per-request
     * access-token validation in {@see \Phlix\Auth\AuthManager}) uses this to
     * re-check the backing user's status so an account disabled mid-session is
     * revoked rather than continuing to work until its token expires. Kept to a
     * single lightweight lookup on the primary key, selecting only `status`.
     *
     * NOT CACHED HERE on purpose (M-6, security audit 2026-09-29): this used to
     * carry a 60-second in-repository cache while {@see AuthManager}'s hot path
     * claimed a 5-second revocation ceiling — the inner layer silently made the
     * real ceiling 60s and made the documented bound a lie. The revocation
     * ceiling is now pinned to exactly ONE layer (AuthManager's 5s status
     * cache, bounded by `AuthManagerRevocationCeilingTest`); a per-repository
     * second TTL below it would only re-introduce the same documentation trap.
     * A PK lookup amortised to once per user per 5 seconds per worker is the
     * intended cost of an honest ceiling.
     *
     * @param string $id User UUID to look up.
     *
     * @return string|null The stored status string, or null when the user does
     *         not exist (caller MUST treat null as "not active" — see H-1 in
     *         {@see \Phlix\Auth\AuthManager::getCachedUserStatus()} for why a
     *         null here must never be defaulted to 'active').
     *
     * @since S1 (signup approval gate — security follow-up)
     */
    public function getStatus(string $id): ?string
    {
        return $this->getAuthState($id)['status'] ?? null;
    }

    /**
     * The auth-hot-path projection of a user row: status + token-revocation
     * watermark, in ONE primary-key lookup.
     *
     * M-1 (security audit 2026-09-29): the per-request revocation check must
     * test both "is the account still active" and "was this token minted before
     * the user last logged out / changed their password". Both ride the same
     * PK lookup so the hot path never pays for two queries.
     *
     * Like {@see getStatus()} this is deliberately UNcached at the repository
     * layer (single-layer cache doctrine, see M-6 note there); AuthManager's
     * 5-second in-worker cache is the only caching tier on this path.
     *
     * @param string $id User UUID to look up.
     *
     * @return array{status: string|null, tokensNotValidAfter: int}|null
     *         `status` is the stored ENUM value; `tokensNotValidAfter` is the
     *         epoch-second revocation watermark (UNIX_TIMESTAMP of the column)
     *         or 0 when no revocation has ever been recorded. Null is returned
     *         only when the user row does not exist — callers must treat a
     *         null row as "not active" (never default it to active).
     */
    public function getAuthState(string $id): ?array
    {
        $result = $this->db->query(
            'SELECT status, UNIX_TIMESTAMP(tokens_not_valid_after) AS tokens_not_valid_after FROM users WHERE id = ?',
            [$id]
        );
        $row = UserRow::firstFromMixed($result);
        if ($row === null) {
            return null;
        }

        $watermark = $row['tokens_not_valid_after'] ?? null;

        return [
            'status' => UserRow::string($row, 'status'),
            'tokensNotValidAfter' => is_numeric($watermark) ? (int) $watermark : 0,
        ];
    }

    /**
     * Record "every token minted up to NOW() is dead" for one user (M-1).
     *
     * The DATETIME is written by the database clock (`NOW()`) rather than a
     * PHP-side timestamp so the comparison basis stays identical to the
     * `iat`-derived epoch embedded in tokens (both are Unix seconds, both come
     * from the same server fleet's clock — same trust the JWT `exp` check
     * already relies on).
     *
     * @param string $id User UUID whose outstanding token pairs should die.
     *
     * @return void
     */
    public function revokeTokensBeforeNow(string $id): void
    {
        $this->db->query(
            'UPDATE users SET tokens_not_valid_after = NOW() WHERE id = ?',
            [$id]
        );

        // S-server-auth-06: the watermark is a write to the users row and the
        // cached full copy carries tokens_not_valid_after (UserRow::forWire
        // keeps the column) — without the docket a warmed row would serve the
        // stale watermark for the rest of the TTL.
        $this->forgetUserRow($id);
    }

    /**
     * Total number of rows in the `users` table, optionally filtered by a predicate.
     *
     * Used by {@see \Phlix\Auth\AuthManager::register()} to detect the very
     * first registration on a fresh install and auto-promote that user
     * to admin (Step A.5 minimum-viable admin bootstrap).
     *
     * @param string $predicate Optional SQL WHERE clause (e.g. "is_admin = 1").
     *                           SECURITY: The predicate is appended directly to
     *                           the COUNT query after "WHERE " — callers MUST pass
     *                           ONLY hardcoded, internal literals (no user input).
     *                           In practice only 'is_admin = 1' is ever passed from
     *                           AdminUserController::countAdmins().
     *
     * HOUSE LAW (review minor 55): `$predicate` is interpolated into SQL text,
     * so it accepts ONLY server-authored constant fragments — never anything
     * derived from request input. The whole-repo call-site census at the time
     * of writing is three verified literals ('is_admin = 1' x2, '' x1); new
     * callers must pass a literal or use a parameterized query instead.
     *
     * @return int Total user count (>= 0).
     *
     * @since 0.10.0 (Step A.5)
     */
    public function countUsers(string $predicate = ''): int
    {
        $sql = 'SELECT COUNT(*) AS c FROM users';
        if ($predicate !== '') {
            $sql .= ' WHERE ' . $predicate;
        }
        $row = UserRow::firstFromMixed($this->db->query($sql));
        return UserRow::int($row, 'c', 0);
    }

    /**
     * Locked sibling of {@see self::countUsers()} for the signup election.
     *
     * S-server-auth-07 (review r1 #4): the first-user bootstrap exception in
     * findOrCreateByExternalId() must not rest on an unlocked COUNT(*) — a
     * concurrent signup could commit between the probe and the INSERT. Called
     * INSIDE that transaction, the InnoDB `FOR UPDATE` read takes the gap/row
     * locks over the scanned range, serializing competing account elections so
     * the "server was empty" claim re-verified here is stable until commit.
     * Literal SQL only (same house law as countUsers()); no predicate seam.
     *
     * @return int Total user count under the lock (>= 0).
     */
    private function lockUserCount(): int
    {
        $row = UserRow::firstFromMixed(
            $this->db->query('SELECT COUNT(*) AS c FROM users FOR UPDATE'),
        );

        return UserRow::int($row, 'c', 0);
    }

    /**
     * Count the users flagged `is_admin = 1`.
     *
     * The repository-level counterpart to the last-admin safety check the HTTP
     * {@see \Phlix\Server\Http\Controllers\Admin\AdminUserController} applies
     * inline (its private helper delegates to the exact same
     * `countUsers('is_admin = 1')` predicate). Exposing it here — rather than
     * keeping it controller-private — is what lets the `user:promote --revoke`,
     * `user:disable` and `user:delete` console commands enforce the same
     * "never lose the last administrator" invariant without reaching into HTTP
     * code. Read-only: it issues a single `SELECT COUNT`, never a write.
     *
     * @return int Number of admin users (>= 0).
     *
     * @since S61
     */
    public function countAdmins(): int
    {
        return $this->countUsers('is_admin = 1');
    }

    /**
     * Whether demoting, disabling or deleting the given user would remove the
     * LAST remaining administrator.
     *
     * True only when the row is itself an admin AND there is at most one admin
     * in total; any non-admin row short-circuits to false. The predicate is the
     * same shape the admin controller uses at its three guard sites
     * (`!empty($user['is_admin']) && countAdmins() <= 1`), so console and HTTP
     * agree on what "the last admin" means. Callers treat `true` as an absolute
     * invariant — never bypassable, not even by an operator's `--force`.
     *
     * @param array<string, mixed> $user A resolved user row (as returned by
     *        {@see findById()}, {@see findByUsername()} or {@see findByEmail()}).
     *
     * @since S61
     */
    public function isLastAdmin(array $user): bool
    {
        if (empty($user['is_admin'])) {
            return false;
        }

        return $this->countAdmins() <= 1;
    }

    /**
     * Return all users.
     *
     * The row set behind `GET /api/v1/admin/users`. Hydrated through
     * {@see UserRow::forWire()}: credential columns (`password_hash`,
     * `password_reset_token`, `provider_data`) never leave this method, so no
     * consumer of the admin listing can serialize them (SRV-M12).
     *
     * @return array<int, array<string, mixed>> Array of wire-safe user rows
     */
    public function findAll(): array
    {
        $result = $this->db->query('SELECT * FROM users');

        return array_map(UserRow::forWire(...), RowMap::listFromMixed($result));
    }

    /**
     * Delete a user by ID.
     *
     * The user's collections outlive them by design — migration 112 ships
     * `collections.created_by` WITHOUT a foreign key so rows survive user
     * deletion — so the ownership stamp is released here first: a dangling
     * created_by pointing at a deleted id is invisible to every member under
     * the read predicate (created_by = ? OR created_by IS NULL), an
     * unreachable ghost. NULLing it moves the rows onto the documented
     * shared-owner policy: visible to all authenticated users, writable
     * only by active admins.
     *
     * @param string $id User UUID to delete
     *
     * @return void
     */
    public function delete(string $id): void
    {
        // Release owned collections before the row goes, so no ghost stamp
        // can exist even transiently for a concurrent reader.
        $this->db->query(
            'UPDATE collections SET created_by = NULL WHERE created_by = ?',
            [$id]
        );

        $this->db->query('DELETE FROM users WHERE id = ?', [$id]);

        // Invalidate caches for this user (docket: aliases cannot resolve a
        // forgotten row, so this unset is symmetric across all lookup paths)
        $this->forgetUserRow($id);
    }

    /**
     * Promote (or demote) a user's admin flag.
     *
     * @param string $id      User UUID to update.
     * @param bool   $isAdmin Whether the user should be admin.
     *
     * @since 0.10.0 (Step A.5)
     */
    public function setAdmin(string $id, bool $isAdmin): void
    {
        $this->db->query(
            "UPDATE users SET is_admin = ? WHERE id = ?",
            [$isAdmin ? 1 : 0, $id]
        );

        // Invalidate caches for this user - admin status affects auth decisions
        $this->forgetUserRow($id);
    }

    /**
     * Set a user's account status.
     *
     * Part of the signup approval gate (S1): admins move a 'pending' account to
     * 'active' (approve) or 'disabled' (suspend); registration writes 'pending'
     * or 'active' through {@see create()}.
     *
     * @param string $id     User UUID to update.
     * @param string $status One of 'pending', 'active', 'disabled'. Any other
     *                       value is ignored (no-op) so the ENUM is never fed a
     *                       bad value.
     *
     * @return void
     *
     * @since S1 (signup approval gate)
     */
    public function setStatus(string $id, string $status): void
    {
        if (!in_array($status, ['pending', 'active', 'disabled'], true)) {
            return;
        }
        $this->db->query(
            "UPDATE users SET status = ? WHERE id = ?",
            [$status, $id]
        );

        // Invalidate caches for this user - status affects session validity
        // (freshness contract with AuthManagerStatusCacheTest: the row cache is
        // never a status authority — but a same-instance disable must at least
        // never leave this instance's informational row copy stale)
        $this->forgetUserRow($id);
    }

    /**
     * Return all users whose account status matches the given value.
     *
     * Backs the admin "pending approval" queue
     * (`GET /api/v1/admin/users?status=pending`).
     *
     * Hydrated through {@see UserRow::forWire()} like {@see findAll()}: the
     * credential columns never reach a caller of the admin listing (SRV-M12).
     *
     * @param string $status One of 'pending', 'active', 'disabled'.
     *
     * @return array<int, array<string, mixed>> Matching wire-safe user rows
     *         (empty when the status is invalid or no rows match).
     *
     * @since S1 (signup approval gate)
     */
    public function listByStatus(string $status): array
    {
        if (!in_array($status, ['pending', 'active', 'disabled'], true)) {
            return [];
        }

        $result = $this->db->query('SELECT * FROM users WHERE status = ?', [$status]);

        return array_map(UserRow::forWire(...), RowMap::listFromMixed($result));
    }

    /**
     * Paginated slice of the admin users listing (S-ui-admin-28 server leg).
     *
     * Backs `GET /api/v1/admin/users?limit=..&offset=..`. The ORDER BY is
     * deterministic (`username ASC, id ASC` — username is UNIQUE by schema,
     * so `id` is a defensive tie-break only): without a stable order, LIMIT
     * pages overlap or drop rows between requests. The limit is clamped
     * through {@see PageLimit} here as defense in depth — the estate law is
     * that no caller-supplied `?limit=` may ever reach a `LIMIT ?` unclamped
     * (resident Workerman worker, one request must not OOM the process).
     *
     * Hydrated through {@see UserRow::forWire()} like {@see findAll()} and
     * {@see listByStatus()}: the credential columns never reach a caller of
     * the admin listing (SRV-M12).
     *
     * @param ?string $status null = all users; otherwise one of 'pending',
     *                        'active', 'disabled' (validated by the caller at
     *                        the HTTP boundary; the value is bound, never
     *                        interpolated).
     * @param int     $limit  Requested page size (clamped to PageLimit::MIN..MAX).
     * @param int     $offset Rows to skip (clamped non-negative).
     *
     * @return array<int, array<string, mixed>> Wire-safe rows for one page
     *         (empty when the page lies past the last row).
     *
     * @since S-ui-admin-28 (server leg)
     */
    public function listPage(?string $status, int $limit, int $offset): array
    {
        $limit = PageLimit::clamp($limit);
        $offset = PageLimit::clampOffset($offset);

        $sql = 'SELECT * FROM users';
        $binds = [];
        if ($status !== null) {
            $sql .= ' WHERE status = ?';
            $binds[] = $status;
        }
        $sql .= ' ORDER BY username ASC, id ASC LIMIT ? OFFSET ?';
        $binds[] = $limit;
        $binds[] = $offset;

        $result = $this->db->query($sql, $binds);

        return array_map(UserRow::forWire(...), RowMap::listFromMixed($result));
    }

    /**
     * Total row count behind {@see listPage()} for the same status filter.
     *
     * Fully parameterized (unlike the literal-predicate seam in
     * {@see countUsers()}) — the status value is bound, so the house law on
     * interpolated predicates does not apply here.
     *
     * @param ?string $status null = count all users; otherwise one of
     *                        'pending', 'active', 'disabled'.
     *
     * @return int Total matching rows (>= 0) across all pages.
     *
     * @since S-ui-admin-28 (server leg)
     */
    public function countForList(?string $status): int
    {
        $sql = 'SELECT COUNT(*) AS c FROM users';
        if ($status === null) {
            $row = UserRow::firstFromMixed($this->db->query($sql));
        } else {
            $sql .= ' WHERE status = ?';
            $row = UserRow::firstFromMixed($this->db->query($sql, [$status]));
        }

        return UserRow::int($row, 'c', 0);
    }

    /**
     * Find a user by their email address.
     *
     * @param string $email Email address to look up (case-sensitive)
     *
     * @return array<string, mixed>|null User record or null if not found
     *
     * @example
     * ```php
     * $user = $repo->findByEmail('john@example.com');
     * ```
     */
    public function findByEmail(string $email): ?array
    {
        $now = time();

        // Pointer resolution is identical to findByUsername(): an alias whose
        // primary row was forgotten or expired falls through to the email
        // re-read, never to a stale copy.
        $pointer = $this->followAlias($this->cacheByEmail, $email, $now);
        if ($pointer !== null && isset($this->cacheById[$pointer['id']])) {
            $entry = $this->cacheById[$pointer['id']];
            if ($entry['expires_at'] > $now) {
                $this->lruPut($this->cacheById, $pointer['id'], $entry, self::CACHE_MAX_ROWS);
                $this->lruPut($this->cacheByEmail, $email, $pointer, self::CACHE_MAX_POINTERS);
                return $entry['user'];
            }
        }

        $result = $this->db->query(
            "SELECT * FROM users WHERE email = ?",
            [$email]
        );
        $user = UserRow::firstFromMixed($result);

        if ($user !== null) {
            $this->storeRowAndAlias($user, $this->cacheByEmail, $email, $now);
        }

        return $user;
    }

    /**
     * Create a new user account.
     *
     * Creates a new user with hashed password using Argon2ID and initializes
     * default user settings. Returns the new user's UUID.
     *
     * @param array<string, mixed> $data User data including:
     *        - username: Unique username (required)
     *        - email: Valid email address (required)
     *        - password: Plain text password (required, will be hashed)
     *        - display_name: Display name (optional, defaults to username)
     *        - status: Account status enum (optional, defaults to 'active' so
     *                  existing callers keep creating immediately-usable users;
     *                  the signup approval gate passes 'pending' when the
     *                  `auth.signup_mode` setting is 'approval').
     *
     * @return string Generated UUID for the new user
     *
     * @throws \Exception If database insert fails
     *
     * @example
     * ```php
     * $userId = $repo->create([
     *     'username' => 'john_doe',
     *     'email' => 'john@example.com',
     *     'password' => 'secure_password',
     *     'display_name' => 'John Doe'
     * ]);
     * ```
     */
    public function create(array $data): string
    {
        $id = $this->generateUuid();
        $passwordRaw = $data['password'] ?? '';
        if (!is_string($passwordRaw)) {
            throw new \InvalidArgumentException('The password must be text.');
        }
        $passwordHash = PasswordHasher::hash($passwordRaw);

        // Default to 'active' so existing callers (admin user create, external
        // provider create) keep producing immediately-usable accounts. The
        // signup approval gate passes 'pending' explicitly. Any unknown value is
        // coerced back to 'active' rather than letting the ENUM reject it.
        $statusRaw = $data['status'] ?? 'active';
        $status = is_string($statusRaw) && in_array($statusRaw, ['pending', 'active', 'disabled'], true)
            ? $statusRaw
            : 'active';

        $this->db->query(
            "INSERT INTO users (id, username, email, password_hash, display_name, status) VALUES (?, ?, ?, ?, ?, ?)",
            [
                $id,
                $data['username'],
                $data['email'],
                $passwordHash,
                $data['display_name'] ?? $data['username'],
                $status,
            ]
        );

        // Create default settings
        $this->db->query(
            "INSERT INTO user_settings (user_id) VALUES (?)",
            [$id]
        );

        return $id;
    }

    /**
     * Update user profile data.
     *
     * Supports updating display_name, email, and password. Only provided
     * fields are updated; others remain unchanged.
     *
     * @param string $id User UUID to update
     * @param array<string, mixed> $data Fields to update:
     *        - display_name: New display name
     *        - email: New email address
     *        - password: New plain text password (will be hashed)
     *
     * @return void
     *
     * @example
     * ```php
     * $repo->update('user-uuid-123', [
     *     'display_name' => 'John Smith',
     *     'email' => 'newemail@example.com'
     * ]);
     * ```
     */
    public function update(string $id, array $data): void
    {
        $sets = [];
        $values = [];

        if (isset($data['display_name'])) {
            $sets[] = 'display_name = ?';
            $values[] = $data['display_name'];
        }

        if (isset($data['email'])) {
            $sets[] = 'email = ?';
            $values[] = $data['email'];
        }

        if (isset($data['password'])) {
            $passwordRaw = $data['password'];
            if (!is_string($passwordRaw)) {
                throw new \InvalidArgumentException('The password must be text.');
            }
            $sets[] = 'password_hash = ?';
            $values[] = PasswordHasher::hash($passwordRaw);
            // M-1 (security audit 2026-09-29): a password write IS a
            // revocation event — every JWT minted before it must die with the
            // old secret. Stamped HERE, inside the same UPDATE, because this
            // is the only choke point through which every password write in
            // the codebase passes (admin update, console reset, account-link
            // updates); a caller-side bump could be forgotten by the next
            // caller.
            $sets[] = 'tokens_not_valid_after = NOW()';
        }

        if (empty($sets)) {
            return;
        }

        $values[] = $id;
        $this->db->query(
            "UPDATE users SET " . implode(', ', $sets) . " WHERE id = ?",
            $values
        );

        // Single docket: the row copy dies, username/email pointers cannot
        // resolve it (S-server-auth-06 symmetric invalidation).
        $this->forgetUserRow($id);
    }

    /**
     * Update the user's last login timestamp.
     *
     * @param string $id User UUID to update
     *
     * @return void
     *
     * @example
     * ```php
     * $repo->updateLastLogin('user-uuid-123');
     * ```
     */
    public function updateLastLogin(string $id): void
    {
        $this->db->query("UPDATE users SET last_login = NOW() WHERE id = ?", [$id]);

        // S-server-auth-06: this is a write to the users row too. A resident
        // instance (auth path warms the row before stamping it) would else
        // serve a pre-login copy for the rest of the TTL window.
        $this->forgetUserRow($id);
    }

    /**
     * Get user settings including profile-related preferences.
     *
     * Retrieves user settings such as streaming preferences, content
     * ratings, and subtitle settings. Parses JSON-encoded fields.
     *
     * @param string $userId User UUID to get settings for
     *
     * @return array<string, mixed>|null User settings record or null if not found
     *
     * @example
     * ```php
     * $settings = $repo->getSettings('user-uuid-123');
     * if ($settings) {
     *     echo "Max streams: " . $settings['max_streams'];
     * }
     * ```
     */
    public function getSettings(string $userId): ?array
    {
        $result = $this->db->query(
            "SELECT * FROM user_settings WHERE user_id = ?",
            [$userId]
        );

        $settings = UserRow::firstFromMixed($result);
        if ($settings === null) {
            return null;
        }

        // Parse JSON fields if present
        if (isset($settings['transcoding_preferences']) && is_string($settings['transcoding_preferences'])) {
            $decoded = json_decode($settings['transcoding_preferences'], true);
            $settings['transcoding_preferences'] = is_array($decoded)
                ? RowMap::fromMixed($decoded)
                : [];
        }

        // Fetch active theme from user_profiles and add to settings
        $profileResult = $this->db->query(
            "SELECT active_theme_id FROM user_profiles WHERE user_id = ? AND is_active = TRUE",
            [$userId]
        );
        $profile = UserRow::firstFromMixed($profileResult);
        if ($profile !== null && isset($profile['active_theme_id']) && is_string($profile['active_theme_id'])) {
            $settings['theme'] = $profile['active_theme_id'];
        }

        return $settings;
    }

    /**
     * Update user settings.
     *
     * Supports updating streaming preferences, content ratings, and subtitle
     * settings. Creates settings record if it doesn't exist.
     *
     * @param string $userId User UUID to update settings for
     * @param array<string, mixed> $settings Settings to update:
     *        - max_streams: Maximum concurrent streams
     *        - max_bitrate: Maximum streaming bitrate
     *        - preferred_audio_language: Preferred audio language code
     *        - preferred_subtitle_language: Preferred subtitle language code
     *        - subtitle_mode: Subtitle display mode
     *        - default_content_rating: Default content rating filter
     *        - transcoding_preferences: Array of transcoding options
     *        - theme: A live theme id — {@see BuiltInThemes::IDS} or a plugin
     *          theme registered in the wired ThemeSourceRegistry. A payload
     *          carrying this key first reconciles this worker's registry
     *          against the durable plugin state (S498 fleet sync, 2026-11-06
     *          settings-path cure), so a theme enabled on any worker is
     *          writable here immediately. Persisted to
     *          user_profiles.active_theme_id, not user_settings.
     *          CLEARING IS NOT SUPPORTED (v1 law): there is deliberately no
     *          API path that resets active_theme_id back to NULL — a null (or
     *          any other non-string) theme value throws like any unknown id
     *          rather than being read as "clear". NULL in the column means
     *          "the user has never chosen a theme" (the migration default);
     *          every reader degrades on it by design — getSettings() omits the
     *          theme key entirely, so clients fall back to their own default.
     *
     * @return void
     *
     * @throws \InvalidArgumentException If a submitted theme value is not a
     *         string or names no known theme. Thrown BEFORE any write, so a
     *         rejected payload changes zero rows.
     *
     * @example
     * ```php
     * $repo->updateSettings('user-uuid-123', [
     *     'max_streams' => 3,
     *     'preferred_audio_language' => 'eng'
     * ]);
     * ```
     */
    public function updateSettings(string $userId, array $settings): void
    {
        // Parse first, write never on bad data: a submitted theme must name a
        // theme that exists RIGHT NOW (built-ins ∪ enabled plugin themes). The
        // pre-S85-era fossil whitelist this replaces
        // ('phlix-light'/'phlix-dark'/'phlix-amoled'/'phlix-contrast') had an
        // EMPTY intersection with the live id namespace, so every theme ever
        // PUT was silently dropped while the endpoint still answered 200.
        // Validation runs before any query: a rejected payload changes zero rows.
        $validatedTheme = null;
        if (array_key_exists('theme', $settings)) {
            // Reconcile before validating (2026-11-06 settings-path cure): a
            // peer worker's enable is durable truth the moment it commits, but
            // it is invisible HERE until this process's registry catches up. A
            // worker that never served a themes GET since the enable would
            // otherwise 400 the exact slug the client just saw in
            // GET /api/v1/themes. Payloads without `theme` skip the plugin arm
            // entirely — zero added work on the common path.
            $this->reconcileThemeRegistry();
            $validatedTheme = $this->validateThemeId($settings['theme']);
        }

        // Build a parallel column list and bound-value list. We keep the column
        // names and the placeholders separate so the INSERT and the UPDATE
        // clause are both well-formed — the previous implementation reused
        // "col = ?" fragments as INSERT column names, producing invalid SQL like
        // `INSERT INTO user_settings (user_id, max_streams = ?, ...)` that threw
        // on a user's first-ever save.
        $columns = [];
        $values = [];

        $allowedFields = [
            'max_streams',
            'max_bitrate',
            'preferred_audio_language',
            'preferred_subtitle_language',
            'subtitle_mode',
            'default_content_rating',
        ];

        foreach ($allowedFields as $field) {
            if (isset($settings[$field])) {
                $columns[] = $field;
                $values[] = $settings[$field];
            }
        }

        if (isset($settings['transcoding_preferences']) && is_array($settings['transcoding_preferences'])) {
            $columns[] = 'transcoding_preferences';
            $values[] = json_encode($settings['transcoding_preferences']);
        }

        if ($columns !== []) {
            // Upsert in a single statement (user_id is the PRIMARY KEY), written in
            // row-alias form and rendered through the shared UpsertSyntax kernel like
            // the other upsert doors in this codebase (e.g. AudiobookProgressStore):
            // adapt() keeps the alias form on engines that know it (MySQL 8.0.19+)
            // and falls back to the VALUES() form on MariaDB. On a new row the
            // VALUES are inserted; on an existing row only the supplied columns update.
            $insertColumns = array_merge(['user_id'], $columns);
            $placeholders = implode(', ', array_fill(0, count($insertColumns), '?'));
            $updateClause = implode(
                ', ',
                array_map(static fn (string $col): string => "{$col} = new_row.{$col}", $columns)
            );

            $sql = UpsertSyntax::adapt(
                'INSERT INTO user_settings (' . implode(', ', $insertColumns) . ')'
                . ' VALUES (' . $placeholders . ')'
                . ' AS new_row'
                . ' ON DUPLICATE KEY UPDATE ' . $updateClause
            );

            $this->db->query($sql, array_merge([$userId], $values));
        }

        // Handle theme separately — it goes to user_profiles, not user_settings.
        // The value was validated (and thus normalized to a known id string)
        // above, before any write.
        if ($validatedTheme !== null) {
            $this->db->query(
                'UPDATE user_profiles SET active_theme_id = ? WHERE user_id = ? AND is_active = TRUE',
                [$validatedTheme, $userId]
            );
        }
    }

    /**
     * Resolve a submitted theme value to a writable theme id.
     *
     * "Known" means: one of the host-owned {@see BuiltInThemes::IDS}, or an id
     * currently registered in the wired process {@see ThemeSourceRegistry} —
     * the same container singleton {@see \Phlix\Plugins\PluginLoader} enables
     * plugin themes into and {@see \Phlix\Server\Http\Controllers\ThemesController}
     * lists from. Anything else throws; a silent drop is not an option.
     *
     * @param mixed $theme Candidate value from the settings payload
     *
     * @return string The validated theme id
     *
     * @throws \InvalidArgumentException If the value is not a non-empty string
     *         or names no currently known theme
     */
    private function validateThemeId(mixed $theme): string
    {
        if (!is_string($theme) || $theme === '') {
            throw new \InvalidArgumentException(sprintf(
                'The theme must be one of: %s.',
                implode(', ', $this->knownThemeIds())
            ));
        }

        if (in_array($theme, BuiltInThemes::IDS, true) || $this->themeSources?->has($theme) === true) {
            return $theme;
        }

        throw new \InvalidArgumentException(sprintf(
            'Unknown theme "%s". Valid themes: %s.',
            $theme,
            implode(', ', $this->knownThemeIds())
        ));
    }

    /**
     * The live theme id namespace for error messages: built-in ids first, then
     * the registered plugin theme ids sorted (empty when no registry is wired).
     *
     * @return list<string>
     */
    private function knownThemeIds(): array
    {
        $pluginIds = $this->themeSources?->ids() ?? [];
        sort($pluginIds);

        // array_values: sort() widens list<string> to a keyed array in
        // static analysis; the merge result is structurally re-listed.
        return array_values(array_merge(BuiltInThemes::IDS, $pluginIds));
    }

    /**
     * Fold the durable `plugins` table into this worker's theme registry
     * before the write path consults it (2026-11-06 settings-path cure).
     *
     * Delegates to the SAME S498 {@see ThemeRegistryFleetSync} the themes read
     * path uses — stamp fold and rebuild exist in exactly one implementation.
     *
     * Deliberately fail-safe: if the reconcile's own durable read throws (e.g.
     * a DB blip), the settings write must not crash because of it. The failure
     * leaves an error_log trace and validation proceeds against the process
     * registry — exactly the pre-cure behavior, never worse. The wire contract
     * is identical either way: a rejected theme still surfaces as the router's
     * existing flat {"error": message} 400, with no new error codes.
     */
    private function reconcileThemeRegistry(): void
    {
        if ($this->themeFleetSync === null) {
            return;
        }

        try {
            $this->themeFleetSync->flushIfStale();
        } catch (\Throwable $e) {
            LoggerFactory::get(LogChannels::APPLICATION)->error(
                'settings: theme registry reconcile skipped: ' . $e->getMessage(),
            );
        }
    }

    /**
     * Update user avatar URL.
     *
     * @param string $userId User UUID to update
     * @param string $avatarUrl URL to the avatar image
     *
     * @return void
     *
     * @example
     * ```php
     * $repo->updateAvatar('user-uuid-123', 'https://example.com/avatars/john.jpg');
     * ```
     */
    public function updateAvatar(string $userId, string $avatarUrl): void
    {
        $this->db->query(
            "UPDATE users SET avatar_url = ? WHERE id = ?",
            [$avatarUrl, $userId]
        );

        // Invalidate cache for this user
        $this->forgetUserRow($userId);
    }

    /**
     * Get user avatar URL.
     *
     * @param string $userId User UUID to get avatar for
     *
     * @return string|null Avatar URL or null if not set
     *
     * @example
     * ```php
     * $avatarUrl = $repo->getAvatar('user-uuid-123');
     * ```
     */
    public function getAvatar(string $userId): ?string
    {
        $result = $this->db->query(
            "SELECT avatar_url FROM users WHERE id = ?",
            [$userId]
        );

        return UserRow::string(UserRow::firstFromMixed($result), 'avatar_url');
    }

    /**
     * Clear user avatar URL.
     *
     * Sets the avatar_url to NULL for the given user.
     *
     * @param string $userId User UUID to clear avatar for
     *
     * @return void
     *
     * @example
     * ```php
     * $repo->clearAvatar('user-uuid-123');
     * ```
     */
    public function clearAvatar(string $userId): void
    {
        $this->db->query(
            "UPDATE users SET avatar_url = NULL WHERE id = ?",
            [$userId]
        );

        // Invalidate cache for this user
        $this->forgetUserRow($userId);
    }

    /**
     * Verify a user's password.
     *
     * Uses bcrypt/Argon2 to securely compare the provided password
     * against the stored hash. Returns false if user doesn't exist.
     *
     * @param string $id User UUID to verify
     * @param string $password Plain text password to verify
     *
     * @return bool True if password matches, false otherwise
     *
     * @example
     * ```php
     * if ($repo->verifyPassword('user-uuid-123', 'provided_password')) {
     *     // Password is correct
     * }
     * ```
     */
    public function verifyPassword(string $id, string $password): bool
    {
        $user = $this->findById($id);
        if (!$user) {
            return false;
        }

        $hash = UserRow::string($user, 'password_hash');
        if ($hash === null) {
            return false;
        }

        if (!PasswordHasher::verify($password, $hash)) {
            return false;
        }

        // B-06 (2026-11-19) forward-only cost correction: a credential that
        // just authenticated but was minted outside the canonical ARGON2ID
        // parameters — old bare password_hash() calls, drifted host ini
        // defaults, bcrypt/argon2i history — is re-minted now, at the moment
        // the plaintext is legitimately in hand. No migration exists or is
        // needed: password verification always reads the parameters embedded
        // in each hash, so stale shapes keep working until their owner logs
        // in. A failed verify never reaches this line.
        if (PasswordHasher::needsRehash($hash)) {
            $this->persistPasswordHash($id, PasswordHasher::hash($password));
        }

        return true;
    }

    /**
     * Persist a re-minted credential from {@see self::verifyPassword()}.
     *
     * Deliberately NOT the M-1 revocation stamp: a transparent cost re-mint
     * keeps the SAME secret valid, so tokens minted under the old (weaker)
     * parameters stay valid — {@see self::update()} remains the only path
     * where a password write is a revocation event. A DB failure here
     * surfaces: the login itself already succeeded and the caller's session
     * continues against the still-valid old hash, but the lane makes no
     * silent promises (the same posture updateLastLogin() already has on
     * this path). The cached row copy is dropped through the single docket
     * so a later read cannot act on the stale hash.
     */
    private function persistPasswordHash(string $id, string $hash): void
    {
        $this->db->query(
            "UPDATE users SET password_hash = ? WHERE id = ?",
            [$hash, $id]
        );

        $this->forgetUserRow($id);
    }

    /**
     * Spend one Argon2id verification's worth of CPU on a password that will
     * never match (L-1, security audit 2026-09-29 — login timing oracle).
     *
     * Before this, an unknown username returned immediately while a known
     * username burned a full argon2id verify (~100ms), so the response time
     * itself enumerated accounts. Callers on the "no such user" path invoke
     * this BEFORE throwing the same generic error, making the two failure
     * timings indistinguishable. The dummy hash below is a real argon2id hash
     * minted with the same canonical cost parameters
     * {@see PasswordHasher::ARGON2ID_OPTIONS} that every SRV-4 mint passes
     * explicitly (m=65536,t=4,p=1); its plaintext is unknown by construction and
     * the stored value is irrelevant — only its cost shape matters.
     *
     * @param string $password The candidate password to burn-verify.
     *
     * @return void
     */
    public function burnPasswordVerifyTime(string $password): void
    {
        PasswordHasher::verify($password, self::TIMING_BURN_DUMMY_HASH);
    }

    /**
     * Argon2id (canonical costs — {@see PasswordHasher::ARGON2ID_OPTIONS})
     * dummy hash for {@see burnPasswordVerifyTime()}. Regenerate it in
     * lockstep with any change to the canonical options; PasswordHasherTest
     * pins the embedded parameters against the SSOT constant.
     */
    private const TIMING_BURN_DUMMY_HASH = SharedHasher::TIMING_BURN_DUMMY_HASH;

    /**
     * Whether the user has a usable LOCAL password sign-in method.
     *
     * `users.password_hash` is nullable since migration 091 (S44) — a
     * purely-external account (created via OIDC/LDAP) has NULL here. S47's
     * unlink safety guard uses this together with the count of remaining
     * external identities to refuse removing a user's LAST sign-in method
     * (which would lock them out).
     *
     * @param string $userId User UUID.
     * @return bool True when a non-empty password hash is stored.
     */
    public function hasLocalPassword(string $userId): bool
    {
        $user = $this->findById($userId);
        if ($user === null) {
            return false;
        }

        $hash = UserRow::string($user, 'password_hash');

        return $hash !== null && $hash !== '';
    }

    /**
     * Check if an email is already registered.
     *
     * @param string          $email     Email address to check
     * @param int|string|null $excludeId Optional user id (UUID string) to
     *                                   exclude from the match — used when
     *                                   updating an existing user's email.
     *
     * @return bool True if email exists, false otherwise
     *
     * @example
     * ```php
     * if ($repo->emailExists('test@example.com')) {
     *     // Email already taken
     * }
     * ```
     */
    public function emailExists(string $email, int|string|null $excludeId = null): bool
    {
        if ($excludeId !== null) {
            $result = $this->db->query(
                'SELECT 1 FROM users WHERE email = ? AND id != ?',
                [$email, $excludeId]
            );
        } else {
            $result = $this->db->query(
                'SELECT 1 FROM users WHERE email = ?',
                [$email]
            );
        }
        return !empty($result);
    }

    /**
     * Check if a username is already taken.
     *
     * @param string $username Username to check
     *
     * @return bool True if username exists, false otherwise
     *
     * @example
     * ```php
     * if ($repo->usernameExists('john_doe')) {
     *     // Username already taken
     * }
     * ```
     */
    public function usernameExists(string $username): bool
    {
        $result = $this->db->query(
            "SELECT 1 FROM users WHERE username = ?",
            [$username]
        );
        return !empty($result);
    }

    /**
     * Find a user by their external (provider-specific) identity.
     *
     * Used during external provider authentication to look up the local
     * user account linked to a given external ID.
     *
     * @param string $provider   Provider name (e.g. "oidc", "ldap").
     * @param string $externalId Provider's unique identifier for the user.
     *
     * @return array<string, mixed>|null User record or null if not found.
     *
     * @since 0.12.0 (Step D.1)
     *
     * @example
     * ```php
     * $user = $repo->findByExternalId('oidc', 'https://accounts.google.com/12345');
     * ```
     */
    public function findByExternalId(string $provider, string $externalId): ?array
    {
        $result = $this->db->query(
            "SELECT * FROM users WHERE provider = ? AND external_id = ?",
            [$provider, $externalId]
        );

        if (!is_array($result) || !isset($result[0]) || !is_array($result[0])) {
            return null;
        }

        /** @var array<string, mixed> $row */
        $row = $result[0];

        return $row;
    }

    /**
     * Find or create a user by their external identity.
     *
     * On first login via an external provider, creates a new local user
     * record with password_hash = NULL and the provider/external_id set.
     * On subsequent logins, returns the existing user record.
     *
     * The existence lookup is scoped by BOTH `(provider, external_id)` — the
     * same key as {@see self::findByExternalId()} and the `UNIQUE(provider,
     * external_id)` index from migration 009. Scoping by `external_id` alone
     * (the prior behaviour) risked cross-matching two different providers that
     * happen to mint the same opaque id, and the row was always inserted with
     * the literal `'external'` regardless of which provider actually
     * authenticated — losing the ability to tell an OIDC identity from an LDAP
     * one. Both are fixed here: the caller threads the REAL provider name
     * (`oidc` / `ldap`), taken from {@see \Phlix\Shared\Auth\AuthResult::$attributes}`['provider']`.
     *
     * @param string $provider    Provider name that authenticated (e.g. "oidc",
     *                             "ldap"). Stored verbatim in `users.provider`
     *                             and used to scope the existence lookup.
     * @param string $externalId  Provider's unique identifier.
     * @param string|null $email  User's email (used as username seed).
     * @param string|null $displayName User's display name.
     * @param string|null $signupMode Resolved `auth.signup_mode` that gates a
     *                             just-in-time creation ('open'|'approval'|
     *                             'disabled'); unknown values fail closed to
     *                             'approval'. NULL means no gate was resolved
     *                             and keeps the legacy active-row behavior
     *                             byte-identical (S-server-auth-07).
     * @param string|null $newUserStatus Out-flag: the `users.status` a NEWLY
     *                             created account landed on ('active'|
     *                             'pending'). Left untouched for pre-existing
     *                             owners and ungated callers so they observe
     *                             the legacy shape (nothing reported).
     *
     * @return string The local user UUID (existing or newly created).
     *
     * @since 0.12.0 (Step D.1)
     *
     * @example
     * ```php
     * $userId = $repo->findOrCreateByExternalId(
     *     'oidc',
     *     'https://accounts.google.com/12345',
     *     'alice@example.com',
     *     'Alice'
     * );
     * ```
     */
    public function findOrCreateByExternalId(
        string $provider,
        string $externalId,
        ?string $email = null,
        ?string $displayName = null,
        ?bool &$created = null,
        ?string $signupMode = null,
        ?string &$newUserStatus = null
    ): string {
        // S47 LOGIN-READ REPOINT (the riskiest change): resolve the owning user
        // via the forward-looking `user_identities` join table (migration 092)
        // FIRST, keyed on (provider, default-instance '', external_id).
        //
        // This is what makes an identity LINKED to an EXISTING account via S45
        // usable for login. S45 linking writes a `user_identities` row but NEVER
        // mutates `users`, so the legacy users-only lookup (the fallback below)
        // could not see a linked identity — an OIDC/LDAP login for a linked
        // identity would miss the owner and wrongly CREATE a duplicate account.
        // Reading `user_identities` first resolves that linked identity to its
        // real owner instead.
        //
        // BACKWARD COMPATIBILITY: S46's migration backfilled one identity row per
        // pre-existing external user, so this read also resolves every user who
        // could log in before the repoint. The `users`-table fallback below is
        // belt-and-suspenders for any row a backfill somehow missed, so NO
        // existing user loses login.
        $identityRow = (new UserIdentityRepository($this->db))->findByProviderExternalId(
            $provider,
            '', // default single-instance sentinel (migration 092)
            $externalId,
        );
        if ($identityRow !== null) {
            $ownerId = $identityRow['user_id'] ?? null;
            if (is_string($ownerId) && $ownerId !== '') {
                return $ownerId;
            }
        }

        // BACKWARD-COMPAT FALLBACK: the pre-S47 authoritative login columns.
        // Same (provider, external_id) scoping the login path used before the
        // repoint, so an un-backfilled external user still resolves and nobody
        // loses login.
        $existingRow = UserRow::firstFromMixed(
            $this->db->query(
                "SELECT * FROM users WHERE provider = ? AND external_id = ?",
                [$provider, $externalId]
            )
        );

        if ($existingRow !== null) {
            $userId = UserRow::string($existingRow, 'id');
            if ($userId !== null) {
                return $userId;
            }
        }

        $id = $this->generateUuid();

        // Stable hash of the unique identity key (provider, external_id) —
        // migration 009. Computed once and reused for BOTH the username and
        // email fallbacks below so every email-less external user gets a
        // distinct, deterministic value.
        $identityHash = CredentialDigest::digest($provider . "\0" . $externalId);

        // `users.username` is NOT NULL + UNIQUE (migration 001). The old
        // fallback 'user_' . substr($externalId, 0, 16) collides whenever two
        // email-less external identities share the first 16 chars of their
        // external_id — realistic for LDAP where external_id = 'ldap.' + DN
        // (e.g. 'ldap.uid=john.smith,ou=people' vs
        // 'ldap.uid=john.smart,ou=people' both truncate to 'ldap.uid=john.sm'),
        // and possible for OIDC composite `sub` values. The second create then
        // hits the UNIQUE index -> 500. Derive the fallback from the identity
        // hash instead so each email-less external user gets a distinct,
        // deterministic username ('user_' + 24 hex chars = 29 chars, well
        // within VARCHAR(255) and the 3-50 local-registration bound, hex-only
        // so it is always a valid username). A provider-supplied email (used as
        // the username seed) still wins.
        $username = $email ?? 'user_' . substr($identityHash, 0, 24);

        // `users.email` is NOT NULL + UNIQUE (migration 001), yet external
        // providers (OIDC/LDAP) may not supply an email. A shared '' placeholder
        // would make a SECOND email-less external user collide on the unique
        // index. Derive a stable, per-identity placeholder from the same
        // identity hash so every email-less external user gets a distinct,
        // deterministic value that is bounded well under VARCHAR(255)
        // regardless of external_id length.
        $emailValue = ($email !== null && $email !== '')
            ? $email
            : $provider . '+' . $identityHash . '@no-email.local';

        // S-server-auth-07: a just-in-time provider account must honour
        // `auth.signup_mode` exactly like AuthManager::register() does. Before
        // this the INSERT below omitted `status` and the migration-037 ENUM
        // DEFAULT ('active') made every provider first-login self-serve an
        // ACTIVE account — silently bypassing both the approval queue and a
        // closed signup. Callers thread their resolved mode; an unknown value
        // fails closed to 'approval' (same law as resolveSignupMode()).
        // 'disabled' refuses BEFORE the transaction opens: zero writes.
        //
        // Review r1 #4: the COUNT(*) probe is not an atom — a concurrent signup
        // could land between it and this INSERT, so the "server is empty" claim
        // (which lets a first provider account bootstrap ACTIVE) is re-verified
        // under the transaction's SELECT ... FOR UPDATE lock below before any
        // row is written. Note the exception is a FIRST-JIT-ACCOUNT rule, not
        // an admin one: the first-admin election belongs to register() alone;
        // a fresh server's first provider login lands active, never as admin.
        $gatedStatus = null;
        $firstUserClaim = false;
        if ($signupMode !== null) {
            $mode = in_array($signupMode, ['open', 'approval', 'disabled'], true)
                ? $signupMode
                : 'approval';

            if ($mode !== 'open') {
                if ($this->countUsers() > 0) {
                    if ($mode === 'disabled') {
                        throw new SignupDisabledException();
                    }

                    $gatedStatus = 'pending';
                } else {
                    $firstUserClaim = true;
                }
            }
        }

        // password_hash stays NULL: an external identity has no local password,
        // and a fake '' hash could interfere with password verification.
        //
        // S46 DUAL-WRITE: the new external user is written to BOTH the
        // authoritative login columns (`users.provider` / `users.external_id`,
        // which remain the login read path — see findByExternalId) AND the new
        // forward-looking `user_identities` table (migration 092;
        // provider_instance = '' — the NOT NULL default-instance sentinel — for
        // this single-instance identity, so the UNIQUE index enforces). All
        // writes share ONE transaction so the two stores can never diverge: a
        // failure rolls back the `users` row too, so we never leave a user
        // WITHOUT its identity row. The identity INSERT goes through
        // UserIdentityRepository on the SAME connection, so it participates in
        // this transaction and reuses the exact INSERT S45 linking will use.
        $this->db->beginTrans();

        try {
            // S-server-auth-07 (review r1 #4): re-verify the empty-server claim
            // under the lock. A competing signup that committed after the
            // unlocked COUNT(*) now blocks this read (or is already visible to
            // it), so the window between probe and INSERT closes: the late
            // arrival is demoted to the gated path instead of bootstrapping
            // active. A throw here rolls the transaction back — still zero
            // writes on the refusal arm.
            if ($firstUserClaim && $this->lockUserCount() > 0) {
                if ($mode === 'disabled') {
                    throw new SignupDisabledException();
                }

                $gatedStatus = 'pending';
            }

            if ($gatedStatus === null) {
                $this->db->query(
                    "INSERT INTO users (id, username, email, display_name, provider, external_id, password_hash)
                     VALUES (?, ?, ?, ?, ?, ?, ?)",
                    [
                        $id,
                        $username,
                        $emailValue,
                        $displayName ?? $username,
                        $provider,
                        $externalId,
                        null,
                    ],
                );
            } else {
                // S-server-auth-07: approval-gated JIT lands the row straight on
                // the `pending` status, never the ENUM default — the same row
                // shape register() writes for an approval-mode signup.
                $this->db->query(
                    "INSERT INTO users (id, username, email, display_name, provider, external_id, password_hash, status)
                     VALUES (?, ?, ?, ?, ?, ?, ?, ?)",
                    [
                        $id,
                        $username,
                        $emailValue,
                        $displayName ?? $username,
                        $provider,
                        $externalId,
                        null,
                        $gatedStatus,
                    ],
                );
            }

            $this->db->query(
                "INSERT INTO user_settings (user_id) VALUES (?)",
                [$id],
            );

            (new UserIdentityRepository($this->db))->create(
                $id,
                $provider,
                '',
                $externalId,
                null,
            );

            $this->db->commitTrans();
        } catch (\Throwable $e) {
            try {
                $this->db->rollBackTrans();
            } catch (\Throwable) {
                // Best-effort rollback; re-throw the original failure below.
            }

            throw $e;
        }

        // S81: only the create path reports "created" — the two pre-existing
        // resolutions above (user_identities join, users fallback) return an
        // existing owner and must NOT trigger first-profile creation.
        if ($created !== null) {
            $created = true;
        }

        // S-server-auth-07: a gated caller learns the status the new account
        // landed on so it can refuse the token mint for a pending row. An
        // ungated (null-mode) caller keeps the legacy shape: nothing reported.
        if ($signupMode !== null) {
            $newUserStatus = $gatedStatus ?? 'active';
        }

        return $id;
    }

    /**
     * Update the provider_data JSON column for a user.
     *
     * Stores arbitrary provider-specific metadata (e.g. OIDC claims,
     * refresh tokens) on the user's local record.
     *
     * @param string $userId  Local user UUID.
     * @param array<string, mixed> $data Key-value pairs to store in provider_data.
     *
     * @return void
     *
     * @since 0.12.0 (Step D.1)
     *
     * @example
     * ```php
     * $repo->updateProviderData('user-uuid-123', [
     *     'refresh_token' => 'rt_abc123',
     *     'expires_at' => 1717000000,
     * ]);
     * ```
     */
    public function updateProviderData(string $userId, array $data): void
    {
        $this->db->query(
            "UPDATE users SET provider_data = ? WHERE id = ?",
            [json_encode($data), $userId],
        );

        // Invalidate cache for this user
        $this->forgetUserRow($userId);
    }

    /**
     * Set or clear the must_change_password flag on a user account.
     *
     * S7+F1: When an admin resets a password, the flag marks the account as
     * held: no new session is minted while it is set (SRV-M18 widened the
     * refusal from the two password legs to EVERY token-minting path —
     * login, refresh, provider sign-in, the passkey/quick-connect/
     * profile-switch mints that converge on {@see \Phlix\Auth\AuthManager::buildAuthResponse()},
     * and — the rework leg — the OIDC/GitHub browser callbacks and the
     * hub-token exchange, all behind the single
     * {@see \Phlix\Auth\PasswordChangeRequiredException::refuseIfHeld()}
     * guard; the OPDS HTTP-Basic surface consults it too, so the hold covers
     * streaming as well as minting).
     *
     * @param string $userId         Local user UUID.
     * @param bool   $mustChange     Whether the user must change their password.
     *
     * @return void
     *
     * @since S7+F1
     */
    public function setMustChangePassword(string $userId, bool $mustChange): void
    {
        $this->db->query(
            "UPDATE users SET must_change_password = ? WHERE id = ?",
            [$mustChange ? 1 : 0, $userId],
        );

        // Invalidate cache for this user - must_change_password affects auth
        $this->forgetUserRow($userId);
    }

    /**
     * Check if a user must change their password before accessing content.
     *
     * S7+F1: Gates login/refresh to require a password change when the flag is
     * set; SRV-M18 (review server__pm) widened the wall — every token-minting
     * path (provider sign-in included, every external minter through
     * {@see \Phlix\Auth\AuthManager::buildAuthResponse()}, and the OAuth
     * callback + hub-token legs through the shared
     * {@see \Phlix\Auth\PasswordChangeRequiredException::refuseIfHeld()}
     * guard) consults it too, as does the OPDS HTTP-Basic surface via
     * {@see \Phlix\Auth\AuthManager::verifyCredentials()}.
     *
     * @param string $userId Local user UUID.
     *
     * @return bool True when must_change_password = 1, false otherwise.
     *
     * @since S7+F1
     */
    public function mustChangePassword(string $userId): bool
    {
        $result = $this->db->query(
            "SELECT must_change_password FROM users WHERE id = ?",
            [$userId],
        );
        $row = UserRow::firstFromMixed($result);
        return UserRow::int($row, 'must_change_password', 0) === 1;
    }

    /**
     * Store a one-time password reset token (hashed at rest).
     *
     * S7+F1: The token is hashed with password_hash() before storage so raw
     * tokens never appear in the database. It expires after a configurable
     * window (default 15 minutes / 900 seconds).
     *
     * @param string $userId       Local user UUID.
     * @param string $hashedToken The hashed reset token (from password_hash).
     * @param int    $expiresAt    Unix timestamp when this token expires.
     *
     * @return void
     *
     * @since S7+F1
     */
    public function setPasswordResetToken(string $userId, string $hashedToken, int $expiresAt): void
    {
        $this->db->query(
            "UPDATE users SET password_reset_token = ?, password_reset_expires_at = ? WHERE id = ?",
            [$hashedToken, $expiresAt, $userId],
        );

        // Invalidate cache for this user
        $this->forgetUserRow($userId);
    }

    /**
     * Get the stored password reset token hash and expiry for a user.
     *
     * @param string $userId Local user UUID.
     *
     * @return array{token: string|null, expires_at: int|null}|null The stored
     *         hashed token and expiry timestamp, or null if none set.
     *
     * @since S7+F1
     */
    public function getPasswordResetData(string $userId): ?array
    {
        $result = $this->db->query(
            "SELECT password_reset_token, password_reset_expires_at FROM users WHERE id = ?",
            [$userId],
        );
        $row = UserRow::firstFromMixed($result);
        if ($row === null) {
            return null;
        }
        return [
            'token' => UserRow::string($row, 'password_reset_token'),
            'expires_at' => UserRow::intOrNull($row, 'password_reset_expires_at'),
        ];
    }

    /**
     * Clear the stored password reset token and expiry.
     *
     * Called after a successful password change that was triggered by a
     * reset token, or when the token expires.
     *
     * @param string $userId Local user UUID.
     *
     * @return void
     *
     * @since S7+F1
     */
    public function clearPasswordResetToken(string $userId): void
    {
        $this->db->query(
            "UPDATE users SET password_reset_token = NULL, password_reset_expires_at = NULL WHERE id = ?",
            [$userId],
        );

        // Invalidate cache for this user
        $this->forgetUserRow($userId);
    }

    /**
     * Atomically consume a live reset token and install the new password.
     *
     * S-server-once-33 (finding phlix-server-once-002): the redemption leg of
     * the admin-issued reset flow. ONE statement carries the whole law:
     * the new hash lands, the account hold (`must_change_password`) clears,
     * the session family dies (`tokens_not_valid_after = NOW()`, the same
     * revocation stamp {@see self::update()} applies to every password
     * write — this is the second and final writer of that column), and the
     * token is burned (both columns NULLed). The WHERE clause re-checks the
     * expiry server-side, so a concurrent redeem can never double-consume:
     * the loser's statement matches no row and returns false.
     *
     * @param string $userId        Account id (UUID string).
     * @param string $plainPassword New password; hashed here at the choke point.
     *
     * @return bool True when this call consumed the token and set the password.
     */
    public function completePasswordReset(string $userId, string $plainPassword): bool
    {
        $result = $this->db->query(
            "UPDATE users SET password_hash = ?, tokens_not_valid_after = NOW(), must_change_password = 0, "
            . "password_reset_token = NULL, password_reset_expires_at = NULL "
            . "WHERE id = ? AND password_reset_token IS NOT NULL AND password_reset_expires_at > UNIX_TIMESTAMP()",
            [PasswordHasher::hash($plainPassword), $userId],
        );

        $this->forgetUserRow($userId);

        return WriteResult::affectedRows($result) >= 1;
    }

    /**
     * Clear all in-memory caches on this repository instance.
     *
     * This is primarily useful for unit testing to ensure a clean cache state
     * between tests. In production residency is bounded on its own — entries
     * die at CACHE_TTL and the maps never outgrow CACHE_MAX_ROWS /
     * CACHE_MAX_POINTERS — so no caller needs to invoke this to reclaim memory.
     *
     * Instance-scoped (not static): each UserRepository already owns its own
     * cache (see the class-level NOTE above the cache properties), so there
     * is no process-wide state left to clear from outside an instance.
     *
     * @return void
     *
     * @since 0.32.0
     */
    public function clearCache(): void
    {
        $this->cacheById = [];
        $this->cacheByUsername = [];
        $this->cacheByEmail = [];
    }

    /**
     * Resolve an alias pointer, dropping it when expired.
     *
     * @param array<string, array{id: string, expires_at: int}> $aliases
     *
     * @return array{id: string, expires_at: int}|null The live pointer, or null
     *         when absent/expired (an expired pointer is unset on the way out).
     */
    private function followAlias(array &$aliases, string $key, int $now): ?array
    {
        $pointer = $aliases[$key] ?? null;
        if ($pointer === null) {
            return null;
        }

        if ($pointer['expires_at'] <= $now) {
            unset($aliases[$key]);
            return null;
        }

        return $pointer;
    }

    /**
     * Store a freshly read row in the primary store plus its lookup alias.
     *
     * The row copy lives ONCE (keyed by its own id); the alias map only ever
     * holds a pointer, so a later write that forgets the row invalidates every
     * lookup path symmetrically (S-server-auth-06, finding phlix-server-auth-002).
     *
     * @param array<string, mixed> $user
     * @param array<string, array{id: string, expires_at: int}> $aliases
     */
    private function storeRowAndAlias(array $user, array &$aliases, string $aliasKey, int $now): void
    {
        $rowId = $user['id'] ?? null;
        if (!is_string($rowId) || $rowId === '') {
            // Fail-safe: a malformed row (no usable id) gets no alias and no
            // row copy — every read for it re-queries. Never cache a row we
            // cannot invalidate by id.
            return;
        }

        $ttl = self::CACHE_TTL;
        $this->lruPut($this->cacheById, $rowId, ['user' => $user, 'expires_at' => $now + $ttl], self::CACHE_MAX_ROWS);
        $this->lruPut($aliases, $aliasKey, ['id' => $rowId, 'expires_at' => $now + $ttl], self::CACHE_MAX_POINTERS);
    }

    /**
     * The single invalidation docket: drop a user's cached row copy.
     *
     * Every mutation of the users row must funnel through here after it lands
     * in the DB. Because username/email lookups are pointers into the primary
     * store, forgetting the one row copy invalidates ALL lookup shapes — the
     * asymmetry that finding phlix-server-auth-002 reported cannot recur.
     */
    private function forgetUserRow(string $id): void
    {
        unset($this->cacheById[$id]);
    }

    /**
     * Insert-or-touch a cache entry, then trim to the bounded-LRU ceiling.
     *
     * Insertion order is the LRU order: re-inserting a live key (unset then
     * assign) makes it the most recently used; the front of the map is always
     * the coldest entry. This is the same contract AuthManager's
     * $userStatusCache and ItemRepository::$genreFacetCache observe.
     *
     * @template T of array<string, mixed>
     *
     * @param array<string, T> $map
     * @param T $entry
     * @param-out array<string, T> $map
     */
    private function lruPut(array &$map, string $key, array $entry, int $max): void
    {
        unset($map[$key]);
        $map[$key] = $entry;

        while (count($map) > $max) {
            $coldest = array_key_first($map);
            if ($coldest === null) {
                break;
            }
            unset($map[$coldest]);
        }
    }

    /**
     * Generate a UUID v4 string.
     *
     * @return string UUID in standard format: xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx
     *
     * @example
     * ```php
     * $uuid = $this->generateUuid();
     * // Returns: '550e8400-e29b-41d4-a716-446655440000'
     * ```
     */
    private function generateUuid(): string
    {
        return Uuid::v4();
    }
}
