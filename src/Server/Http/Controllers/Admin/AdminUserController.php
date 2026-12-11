<?php

/**
 * Phlix media server component: Admin.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Server\Http\Controllers\Admin;

use Phlix\Admin\PasswordResetMailer;
use Phlix\Auth\AuthManager;
use Phlix\Auth\Dto\UserRow;
use Phlix\Auth\PasswordHasher;
use Phlix\Auth\PasswordPolicy;
use Phlix\Auth\UserRepository;
use Phlix\Common\Token;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\RequestContext;
use Phlix\Server\Http\Response;

/**
 * Admin JSON API for user management (Step 1.2a).
 *
 * Provides REST endpoints for administering server users:
 * - GET    /api/v1/admin/users          — list all users (?status= filter)
 * - GET    /api/v1/admin/users/{id}     — get a single user
 * - POST   /api/v1/admin/users         — create a new user
 * - PUT    /api/v1/admin/users/{id}     — update an existing user
 * - DELETE /api/v1/admin/users/{id}    — delete a user
 * - POST   /api/v1/admin/users/{id}/set-admin — promote or demote admin status
 * - POST   /api/v1/admin/users/{id}/reset-password — email a single-use reset
 *   token and force a password change (no password is returned)
 * - POST   /api/v1/admin/users/{id}/approve — approve a pending signup (S1)
 * - POST   /api/v1/admin/users/{id}/disable — disable a user (S1)
 * - POST   /api/v1/admin/users/{id}/reject  — reject (delete) a pending signup (S1)
 *
 * All routes are gated by {@see \Phlix\Server\Http\Middleware\AdminMiddleware}
 * (registered in {@see \Phlix\Server\Http\Routes\AdminRoutes}); non-admin
 * callers receive a JSON 401/403 from the middleware. This controller assumes
 * it only runs for authenticated admins.
 *
 * @package Phlix\Server\Http\Controllers\Admin
 * @since 1.2a
 */
final class AdminUserController
{
    /**
     * @param UserRepository   $userRepository Repository for user data access
     * @param AuthManager|null $authManager    Optional; when supplied, its
     *                         in-worker user-status cache (SV-2.7) is
     *                         invalidated immediately after any action here
     *                         that changes a user's `status` (approve,
     *                         disable, reject/delete) so a status change
     *                         takes effect on THIS worker's very next request
     *                         for that user rather than waiting out the
     *                         cache TTL. Null in unit tests / legacy callers,
     *                         in which case only the TTL bounds staleness.
     * @param PasswordResetMailer|null $mailer S-server-once-33: delivers the
     *                         admin-issued reset token. Null (or unconfigured)
     *                         makes the reset endpoint REFUSE before minting
     *                         anything — the account is never left holding an
     *                         undeliverable token.
     */
    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly ?AuthManager $authManager = null,
        private readonly ?PasswordResetMailer $mailer = null,
    ) {
    }

    /**
     * The effective password policy behind `auth.password.min_length`.
     *
     * Deliberately taken from {@see AuthManager::passwordPolicy()} rather than
     * injected as its own optional constructor parameter. PHP-DI skips optional
     * parameters during autowiring, so an unnamed `?PasswordPolicy` param would
     * silently arrive null here and this controller would quietly fall back to
     * the historical floor while self-service registration honoured the
     * configured value — reintroducing exactly the half-effective split that
     * centralising this check was meant to remove.
     *
     * `authManager` IS explicitly bound in `AdminServicesProvider`, so this
     * path is reachable in production; the null branch covers unit tests and
     * legacy callers and enforces the same baseline the literals used to.
     *
     * @return PasswordPolicy The effective policy.
     *
     * @since 1.3.0
     */
    private function passwordPolicy(): PasswordPolicy
    {
        return $this->authManager?->passwordPolicy() ?? new PasswordPolicy();
    }

    /**
     * List users, optionally filtered by account status and/or paginated.
     *
     * `GET /api/v1/admin/users` returns every user; `?status=pending`
     * (or active|disabled) narrows the list — used by the admin UI to render
     * the pending-approval queue (S1). Each row includes the `status` column.
     *
     * S-ui-admin-28 (server leg): `?limit=`/`?offset=` switch the response to
     * server-side pagination (page size clamped through
     * {@see \Phlix\Common\Http\PageLimit}, deterministic `username ASC, id`
     * order). The switch is key-presence, so the legacy no-params call shape
     * is untouched: it still fetches every row through the same
     * `findAll()`/`listByStatus()` seam. The `pagination` metadata object is
     * always present (additive key — `users` keeps its exact prior shape in
     * both modes); in legacy mode it mirrors the full list it returned.
     *
     * The rows arrive already credential-free: {@see UserRepository::findAll()},
     * {@see UserRepository::listByStatus()} and {@see UserRepository::listPage()}
     * hydrate through {@see UserRow::forWire()}, so `password_hash`,
     * `password_reset_token` and `provider_data` structurally cannot reach this
     * response (SRV-M12). This method must keep serializing the repository rows
     * verbatim — a future "enrichment" that re-reads a raw row (e.g. via
     * `findById()`) has to pass it through the same helper first.
     *
     * @param Request|null $request The HTTP request (optional `status`,
     *                              `limit`, `offset` query parameters).
     *
     * @return Response 200 { users: User[], pagination: { limit, offset,
     *         total, count } } — wire-safe rows, never the raw users-table
     *         rows (no credential columns; see above).
     */
    public function list(?Request $request = null): Response
    {
        $status = $request !== null ? $request->queryString('status') : null;
        $statusFilter = is_string($status) && in_array($status, ['pending', 'active', 'disabled'], true)
            ? $status
            : null;

        if (
            $request !== null
            && (array_key_exists('limit', $request->query) || array_key_exists('offset', $request->query))
        ) {
            $limit = $request->queryPageSize('limit');
            $offset = $request->queryOffset('offset');
            $total = $this->userRepository->countForList($statusFilter);
            $users = $this->userRepository->listPage($statusFilter, $limit, $offset);

            return (new Response())->json([
                'users' => $users,
                'pagination' => [
                    'limit' => $limit,
                    'offset' => $offset,
                    'total' => $total,
                    'count' => count($users),
                ],
            ]);
        }

        // Legacy unpaginated shape (admin-046 back-compat): every row, same
        // repository seam as before this change.
        $users = $statusFilter !== null
            ? $this->userRepository->listByStatus($statusFilter)
            : $this->userRepository->findAll();

        return (new Response())->json([
            'users' => $users,
            'pagination' => [
                'limit' => count($users),
                'offset' => 0,
                'total' => count($users),
                'count' => count($users),
            ],
        ]);
    }

    /**
     * Approve a pending user: set status='active' so they can log in (S1).
     *
     * @param Request              $request The HTTP request (unused body).
     * @param array<string, string> $params Path parameters ({id}).
     *
     * @return Response 200 { message } | 404 { error }
     */
    public function approve(Request $request, array $params): Response
    {
        return $this->changeStatus($params['id'] ?? '', 'active', 'User approved successfully');
    }

    /**
     * Disable a user: set status='disabled' so they can no longer log in (S1).
     *
     * Refuses to disable the last remaining admin so the box can't lock itself
     * out, mirroring {@see delete()} / {@see setAdmin()}.
     *
     * @param Request              $request The HTTP request (unused body).
     * @param array<string, string> $params Path parameters ({id}).
     *
     * @return Response 200 { message } | 404 | 400 { error }
     */
    public function disable(Request $request, array $params): Response
    {
        $id = $params['id'] ?? '';
        $user = $this->userRepository->findById($id);
        if ($user === null) {
            return (new Response())->status(404)->json(['error' => 'User not found']);
        }

        // Cannot disable yourself.
        $currentUserId = RequestContext::getUserId();
        if ($currentUserId !== null && (string) $currentUserId === $id) {
            return (new Response())->status(400)->json(['error' => 'Cannot disable your own account']);
        }

        // Cannot disable the last admin.
        if (!empty($user['is_admin']) && $this->countAdmins() <= 1) {
            return (new Response())->status(400)->json(['error' => 'Cannot disable the last admin']);
        }

        $this->userRepository->setStatus($id, 'disabled');
        // M-1 (security audit 2026-09-29): disabling must also kill every
        // outstanding JWT now — the status check alone would let already-
        // minted access tokens ride out their hour (and refresh would be
        // blocked, but the pair on the wire is not). Bump the per-user
        // revocation watermark; the cache invalidation makes it immediate on
        // this worker, ≤5s cross-worker (documented AuthManager ceiling).
        $this->authManager?->revokeUserTokens($id, 'admin_disable');
        $this->authManager?->invalidateUserStatusCache($id);
        return (new Response())->json(['message' => 'User disabled successfully.']);
    }

    /**
     * Reject a pending user: delete the account (S1).
     *
     * Only meaningful for a still-pending account; an already-active account
     * should be disabled instead, so this refuses non-pending users.
     *
     * @param Request              $request The HTTP request (unused body).
     * @param array<string, string> $params Path parameters ({id}).
     *
     * @return Response 200 { message } | 404 | 400 { error }
     */
    public function reject(Request $request, array $params): Response
    {
        $id = $params['id'] ?? '';
        $user = $this->userRepository->findById($id);
        if ($user === null) {
            return (new Response())->status(404)->json(['error' => 'User not found']);
        }

        $status = is_string($user['status'] ?? null) ? $user['status'] : 'active';
        if ($status !== 'pending') {
            return (new Response())->status(400)->json([
                'error' => 'Only pending users can be rejected; disable an active account instead',
            ]);
        }

        // M-1: bump the watermark BEFORE the row goes away (a UPDATE against
        // a deleted id is a no-op). Post-delete the row's absence fails the
        // status check closed anyway (H-1); this is defense-in-depth for the
        // cache window.
        $this->authManager?->revokeUserTokens($id, 'user_rejected');
        $this->userRepository->delete($id);
        $this->authManager?->invalidateUserStatusCache($id);
        return (new Response())->json(['message' => 'Request declined.']);
    }

    /**
     * Shared helper: ensure the user exists, then set its status.
     *
     * @param string $id            User UUID.
     * @param string $status        Target status (active|disabled|pending).
     * @param string $successMessage Message returned on success.
     *
     * @return Response 200 { message } | 404 { error }
     */
    private function changeStatus(string $id, string $status, string $successMessage): Response
    {
        $user = $this->userRepository->findById($id);
        if ($user === null) {
            return (new Response())->status(404)->json(['error' => 'User not found']);
        }

        $this->userRepository->setStatus($id, $status);
        // M-1: only a transition INTO a non-active status revokes — enabling
        // an account must not bump the watermark (approve is not revocation).
        if ($status !== 'active') {
            $this->authManager?->revokeUserTokens($id, 'admin_status_' . $status);
        }
        $this->authManager?->invalidateUserStatusCache($id);
        return (new Response())->json(['message' => $successMessage]);
    }

    /**
     * Get a single user by ID.
     *
     * `findById()` deliberately returns the RAW row (the authentication paths
     * need `password_hash`), so the wire redaction that
     * {@see UserRepository::findAll()} and {@see UserRepository::listByStatus()}
     * apply at their source has to happen HERE for this endpoint — same secret
     * set, same helper (SRV-M12: the wire-boundary reads of raw user rows
     * enumerated by the mechanical call-site census in
     * `UserRowWireRedactionTest` — the admin surfaces plus the SRV-m43
     * `getUser()` family — go through {@see UserRow::forWire()}).
     *
     * @param Request               $request The HTTP request (unused body).
     * @param array<string, string> $params  Path parameters ({id} — a UUID string).
     *
     * @return Response 200 { user: User } (credential columns stripped) |
     *         404 { error }
     */
    public function get(Request $request, array $params): Response
    {
        $id = is_string($params['id'] ?? null) ? $params['id'] : '';
        $user = $this->userRepository->findById($id);
        if ($user === null) {
            return (new Response())->status(404)->json(['error' => 'User not found']);
        }

        return (new Response())->json(['user' => UserRow::forWire($user)]);
    }

    /**
     * Create a new user.
     *
     * @param Request $req Request with username, email, password, and optional is_admin
     *
     * @return Response 201 { user_id: string (UUID), message: string } | 400 { error, field_errors?: object }
     */
    public function create(Request $req): Response
    {
        $username = is_string($req->input('username')) ? trim($req->input('username')) : '';
        $email = is_string($req->input('email')) ? trim($req->input('email')) : '';
        $password = is_string($req->input('password')) ? $req->input('password') : '';
        $isAdmin = (bool) $req->input('is_admin', false);

        // Validate username: 3-50 chars, alphanumeric + underscore
        if (strlen($username) < 3 || strlen($username) > 50) {
            return (new Response())->status(400)->json([
                'error' => 'Invalid username',
                'field_errors' => ['username' => 'Username must be 3-50 characters'],
            ]);
        }
        if (!preg_match('/^[a-zA-Z0-9_]+$/', $username)) {
            return (new Response())->status(400)->json([
                'error' => 'Invalid username',
                'field_errors' => ['username' => 'Username must be alphanumeric with underscores only'],
            ]);
        }

        // Validate email format
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return (new Response())->status(400)->json([
                'error' => 'Invalid email format',
                'field_errors' => ['email' => 'Invalid email format'],
            ]);
        }

        // Validate password against the effective `auth.password.min_length`
        // policy -- the SAME instance self-service registration uses, so an
        // admin cannot create a weaker password than the policy allows.
        $passwordError = $this->passwordPolicy()->validate($password);
        if ($passwordError !== null) {
            return (new Response())->status(400)->json([
                'error' => 'Invalid password',
                'field_errors' => ['password' => $passwordError],
            ]);
        }

        // Check email uniqueness
        if ($this->userRepository->emailExists($email)) {
            return (new Response())->status(400)->json([
                'error' => 'That email address is already in use',
                'field_errors' => ['email' => 'That email address is already in use'],
            ]);
        }

        // Password hashing is the REPOSITORY's contract (UserRepository::create()
        // runs password_hash($data['password'], ARGON2ID) itself). Pre-hashing
        // here stored argon2(argon2(plaintext)) and made every admin-created
        // account unable to ever log in — 2026-11-03 review server__srphp CRITICAL.
        $userId = $this->userRepository->create([
            'username' => $username,
            'email' => $email,
            'password' => $password,
            'is_admin' => $isAdmin ? 1 : 0, // DB column is TINYINT(1), not boolean
        ]);

        return (new Response())->status(201)->json([
            'user_id' => $userId,
            'message' => 'User created successfully.',
        ]);
    }

    /**
     * Update an existing user.
     *
     * @param Request               $request The HTTP request (optional username, email, password).
     * @param array<string, string> $params  Path parameters ({id} — a UUID string).
     *
     * @return Response 200 { message } | 404 | 400 { error }
     */
    public function update(Request $request, array $params): Response
    {
        $id = is_string($params['id'] ?? null) ? $params['id'] : '';
        $user = $this->userRepository->findById($id);
        if ($user === null) {
            return (new Response())->status(404)->json(['error' => 'User not found']);
        }

        $username = $request->input('username');
        $email = $request->input('email');
        $password = $request->input('password');

        // Validate username if provided
        if ($username !== null) {
            $username = is_string($username) ? trim($username) : '';
            if (strlen($username) < 3 || strlen($username) > 50) {
                return (new Response())->status(400)->json([
                    'error' => 'Invalid username',
                    'field_errors' => ['username' => 'Username must be 3-50 characters'],
                ]);
            }
            if (!preg_match('/^[a-zA-Z0-9_]+$/', $username)) {
                return (new Response())->status(400)->json([
                    'error' => 'Invalid username',
                    'field_errors' => ['username' => 'Username must be alphanumeric with underscores only'],
                ]);
            }
        }

        // Validate email if provided
        if ($email !== null) {
            $email = is_string($email) ? trim($email) : '';
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                return (new Response())->status(400)->json([
                    'error' => 'Invalid email format',
                    'field_errors' => ['email' => 'Invalid email format'],
                ]);
            }
            // Check email uniqueness (excluding current user)
            if ($this->userRepository->emailExists($email, $id)) {
                return (new Response())->status(400)->json([
                    'error' => 'That email address is already in use',
                    'field_errors' => ['email' => 'That email address is already in use'],
                ]);
            }
        }

        // Validate password if provided
        if ($password !== null) {
            $password = is_string($password) ? $password : '';
            $passwordError = $this->passwordPolicy()->validate($password);
            if ($passwordError !== null) {
                return (new Response())->status(400)->json([
                    'error' => 'Invalid password',
                    'field_errors' => ['password' => $passwordError],
                ]);
            }
        }

        // Build update data
        $data = [];
        if ($username !== null) {
            $data['username'] = $username;
        }
        if ($email !== null) {
            $data['email'] = $email;
        }
        if ($password !== null) {
            // Hash-once law: pass plaintext through — UserRepository::update()
            // hashes it (and stamps M-1 token revocation in the same UPDATE).
            $data['password'] = $password;
        }

        if ($data !== []) {
            $this->userRepository->update($id, $data);
        }

        return (new Response())->json(['message' => 'User updated successfully.']);
    }

    /**
     * Delete a user.
     *
     * @param Request               $request The HTTP request (unused body).
     * @param array<string, string> $params  Path parameters ({id} — a UUID string).
     *
     * @return Response 200 { message } | 404 | 400 { error }
     */
    public function delete(Request $request, array $params): Response
    {
        $id = is_string($params['id'] ?? null) ? $params['id'] : '';
        $user = $this->userRepository->findById($id);
        if ($user === null) {
            return (new Response())->status(404)->json(['error' => 'User not found']);
        }

        // Cannot delete own account
        $currentUserId = RequestContext::getUserId();
        if ($currentUserId !== null && (string) $currentUserId === $id) {
            return (new Response())->status(400)->json(['error' => 'Cannot delete your own account']);
        }

        // Cannot delete the last admin
        if (!empty($user['is_admin'])) {
            $adminCount = $this->countAdmins();
            if ($adminCount <= 1) {
                return (new Response())->status(400)->json(['error' => 'Cannot delete the last admin']);
            }
        }

        // M-1: watermark bump BEFORE the row goes away — see reject().
        $this->authManager?->revokeUserTokens($id, 'admin_delete');
        $this->userRepository->delete($id);
        $this->authManager?->invalidateUserStatusCache($id);
        return (new Response())->json(['message' => 'User deleted successfully.']);
    }

    /**
     * Promote or demote a user's admin status.
     *
     * @param Request               $request The HTTP request (is_admin bool).
     * @param array<string, string> $params  Path parameters ({id} — a UUID string).
     *
     * @return Response 200 { message } | 404 | 400 { error }
     */
    public function setAdmin(Request $request, array $params): Response
    {
        $id = is_string($params['id'] ?? null) ? $params['id'] : '';
        $user = $this->userRepository->findById($id);
        if ($user === null) {
            return (new Response())->status(404)->json(['error' => 'User not found']);
        }

        $isAdmin = (bool) $request->input('is_admin');

        // Cannot demote yourself
        $currentUserId = RequestContext::getUserId();
        if ($currentUserId !== null && (string) $currentUserId === $id && !$isAdmin) {
            return (new Response())->status(400)->json(['error' => 'Cannot demote yourself']);
        }

        // Cannot demote the last admin
        if (!$isAdmin && !empty($user['is_admin'])) {
            $adminCount = $this->countAdmins();
            if ($adminCount <= 1) {
                return (new Response())->status(400)->json(['error' => 'Cannot demote the last admin']);
            }
        }

        $this->userRepository->setAdmin($id, $isAdmin);
        return (new Response())->json(['message' => 'User admin status updated successfully.']);
    }

    /**
     * Issue a one-time password reset token for a user and EMAIL it to them
     * (S-server-once-33, finding phlix-server-once-002 — real redemption).
     *
     * This endpoint generates a cryptographically secure random token,
     * stores it as a hash in the database with a 15-minute expiry, and sets
     * the `must_change_password` flag — an ACCOUNT HOLD: every token-minting
     * path refuses while it is set (SRV-M18, review server__pm). Password
     * login (`AuthController::login`) and token refresh answer their own
     * earlier typed refusals; provider sign-in
     * (`AuthManager::loginWithProvider()`) is refused before
     * any success bookkeeping, and the passkey finish
     * (`WebAuthnController::finishAuthentication()`), quick-connect approval
     * and profile-switch mints all converge on
     * AuthManager::buildAuthResponse(), which refuses a held account at that
     * seam before minting anything. The rework closed the three legs that
     * minted outside AuthManager: the OIDC and GitHub browser callbacks
     * (answered `?error=password_change_required`, no cookies) and the
     * hub-token exchange (`HubTokenController`) all call the shared
     * `PasswordChangeRequiredException::refuseIfHeld()` guard first, and the
     * OPDS HTTP-Basic surface (`AuthManager::verifyCredentials()`) answers a
     * held account with its own silent refusal — so the hold covers minting
     * AND streaming. A `tests/Unit/Auth/MintSeamLawTripwireTest` scan pins
     * the enumeration: any new token-minting site reddens it until gated.
     *
     * The hold is survivable, in this order:
     * - The plaintext token is emailed to the account address and consumed
     *   at the public `POST /api/v1/auth/reset-password` endpoint, which
     *   installs the new password and clears the flag in one statement
     *   (`UserRepository::completePasswordReset`).
     * - The account holder can change their own password at the
     *   authenticated `POST /api/v1/auth/me/password` once signed in.
     * - Operators keep the single CLI step: `bin/phlix user:reset-password`
     *   re-hashes the password and — since rider R-SERVER-02 — lifts the
     *   flag itself (README, "Bad days: recovery from the CLI").
     *
     * Fail-closed delivery law: when no sender address is configured, or the
     * user has no email on file, or the transport refuses the wire, the
     * endpoint changes NOTHING (or unwinds its own writes) and answers 500
     * with fix instructions — the printed-but-undeliverable state that made
     * the old mint a lockout trap is structurally impossible now. Sessions
     * are revoked only after the email is confirmed delivered.
     *
     * @param Request               $request The HTTP request (unused body).
     * @param array<string, string> $params  Path parameters ({id} — a UUID string).
     *
     * @return Response 200 { message } | 404 { error } | 500 { error }
     */
    public function resetPassword(Request $request, array $params): Response
    {
        $id = is_string($params['id'] ?? null) ? $params['id'] : '';
        $user = $this->userRepository->findById($id);
        if ($user === null) {
            return (new Response())->status(404)->json(['error' => 'User not found']);
        }

        // Delivery must be possible BEFORE the latch: minting a token nobody
        // can receive would reproduce the lockout trap (finding once-002).
        if ($this->mailer === null || !$this->mailer->isConfigured()) {
            $refusal = $this->mailer?->refusalMessage()
                ?? 'Password reset email could not be sent: no sender address is configured '
                    . 'on this server (set newsletter.from_email). Use the CLI reset instead: '
                    . 'bin/phlix user:reset-password <username>.';
            return (new Response())->status(500)->json(['error' => $refusal]);
        }

        $email = UserRow::string($user, 'email');
        $username = UserRow::string($user, 'username') ?? '';
        if ($email === null || $email === '') {
            return (new Response())->status(500)->json([
                'error' => 'Password reset email could not be sent: this user has no email '
                    . 'address on file. Use the CLI reset instead: bin/phlix user:reset-password '
                    . $username . '.',
            ]);
        }

        // Mint the reset secret through the named Token policy: 32 bytes,
        // stored hashed below, so the budget is auditable at the table.
        $token = Token::resetToken();
        $hashedToken = PasswordHasher::hash($token);
        $expiresAt = time() + 900; // 15 minutes from now.

        // Store the hashed token, its expiry, and force a password change.
        $this->userRepository->setPasswordResetToken($id, $hashedToken, $expiresAt);
        $this->userRepository->setMustChangePassword($id, true);

        try {
            $this->mailer->send($email, $username, $token, $expiresAt);
        } catch (\RuntimeException $failure) {
            // The token never reached the user. Unwind NOW, before any
            // revocation ran: clear the burned-in latch and drop the token,
            // so no undeliverable state persists and the account's login
            // path stays open on its current password.
            $this->userRepository->clearPasswordResetToken($id);
            $this->userRepository->setMustChangePassword($id, false);
            return (new Response())->status(500)->json([
                'error' => 'Password reset email could not be delivered (' . $failure->getMessage() . '). '
                    . 'No state was changed — the account can still sign in with its current password. '
                    . 'Use the CLI reset instead: bin/phlix user:reset-password ' . $username . '.',
            ]);
        }

        // M-1 (security audit 2026-09-29): a reset token being issued means the
        // account's password is considered compromised-or-about-to-be. Kill
        // every outstanding JWT pair NOW — must_change_password already blocks
        // re-mints, and access tokens would otherwise ride out their hour.
        // Deferred past the send so a transport failure never kills live
        // sessions for a reset that did not happen.
        $this->authManager?->revokeUserTokens($id, 'password_reset_issued');

        return (new Response())->json([
            'message' => 'Password reset email sent. The user must change their password before accessing content.',
        ]);
    }

    /**
     * Count the number of admin users.
     *
     * @return int Number of users with is_admin = 1
     */
    private function countAdmins(): int
    {
        return $this->userRepository->countUsers('is_admin = 1');
    }
}
