<?php

/**
 * Phlix media server component: Auth.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Server\Http\Controllers\Auth;

use Phlix\Auth\AuthManager;
use Phlix\Auth\Dto\UserRow;
use Phlix\Auth\PasswordHasher;
use Phlix\Auth\PasswordPolicy;
use Phlix\Auth\UserRepository;
use Phlix\Server\Http\Controllers\ControllerCopy;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\Response;

/**
 * Password-reset redemption and authenticated self-service password change
 * (S-server-once-33, finding phlix-server-once-002 option (a)).
 *
 * - POST /api/v1/auth/reset-password (public) — redeems a single-use token
 *   minted by the admin reset endpoint. The token was stored as a hash with
 *   a 15-minute expiry; redemption consumes it atomically: the same UPDATE
 *   sets the new password hash, clears the `must_change_password` account
 *   hold, stamps `tokens_not_valid_after`, and NULLs the token columns.
 *   Every unauthenticated failure arm answers the same generic 400 so the
 *   endpoint is not an account/token oracle.
 * - POST /api/v1/auth/me/password (AuthMiddleware-guarded) — signed-in users
 *   change their own password by proving the current one. Success routes
 *   through UserRepository::update(), whose password arm is the estate's
 *   single choke point: it revokes every outstanding JWT (this caller's
 *   included) in the same statement, so a re-login is required.
 *
 * Neither leg mints a token pair — completion intentionally returns no
 * session, which also keeps the MintSeamLawTripwire enumeration untouched.
 *
 * @package Phlix\Server\Http\Controllers\Auth
 * @since   2026-12-04
 */
final class PasswordResetController
{
    /**
     * The single generic refusal shared by every unauthenticated redemption
     * failure: unknown account, no token on file, expired, wrong token, or
     * a lost consume race. Byte-identical on all arms on purpose.
     */
    private const INVALID_TOKEN_ERROR = 'Invalid or expired reset token';

    public function __construct(
        private readonly UserRepository $userRepository,
        private readonly ?AuthManager $authManager = null,
    ) {
    }

    /**
     * Redeem an admin-issued password-reset token.
     *
     * Body: { identifier (username or email), token, password }. The token
     * is verified against its stored hash before any policy feedback is
     * given, so password-strength messages cannot be produced without a
     * valid unexpired token in hand.
     *
     * @param Request               $request JSON body via input().
     * @param array<string, string> $params  Unused path parameters.
     *
     * @return Response 200 { message } | 400 { error } | 400 { error, field_errors }
     */
    public function redeem(Request $request, array $params): Response
    {
        $identifier = $request->input('identifier');
        $token = $request->input('token');
        $password = $request->input('password');

        if (
            !is_string($identifier) || trim($identifier) === ''
            || !is_string($token) || trim($token) === ''
            || !is_string($password) || $password === ''
        ) {
            return $this->invalidToken();
        }
        $identifier = trim($identifier);
        $token = trim($token);

        $user = $this->userRepository->findByUsername($identifier)
            ?? $this->userRepository->findByEmail($identifier);
        if ($user === null) {
            return $this->invalidToken();
        }
        $userId = UserRow::string($user, 'id');
        if ($userId === null) {
            return $this->invalidToken();
        }

        $data = $this->userRepository->getPasswordResetData($userId);
        if ($data === null || $data['token'] === null || $data['expires_at'] === null) {
            return $this->invalidToken();
        }
        if ($data['expires_at'] <= time()) {
            return $this->invalidToken();
        }
        if (!PasswordHasher::verify($token, $data['token'])) {
            return $this->invalidToken();
        }

        // A valid, unexpired token is now in hand: policy feedback is safe
        // to return (it no longer leaks account existence).
        $policyError = $this->passwordPolicy()->validate($password);
        if ($policyError !== null) {
            return (new Response())->status(400)->json([
                'error' => 'Invalid password',
                'field_errors' => ['password' => $policyError],
            ]);
        }

        // Atomic consume-and-set: false means the row's token was cleared or
        // lapsed between the checks above and this UPDATE (consumed by a
        // concurrent redeem, or expired mid-request). Answer the same generic
        // refusal; a used token must not look different from a wrong one.
        if (!$this->userRepository->completePasswordReset($userId, $password)) {
            return $this->invalidToken();
        }

        return (new Response())->json([
            'message' => 'Password reset complete. Sign in with your new password.',
        ]);
    }

    /**
     * Authenticated self-service password change.
     *
     * Body: { current_password, password }. Wrong current password answers
     * 401 with the generic credentials copy (no account oracle). Success
     * clears the must-change latch (the requirement is by definition met)
     * and burns any outstanding reset token; every session is revoked by
     * the update() choke point.
     *
     * @param Request               $request Authenticated JSON request.
     * @param array<string, string> $params  Unused path parameters.
     *
     * @return Response 200 { message } | 401 { error } | 400 { error, field_errors? }
     */
    public function changePassword(Request $request, array $params): Response
    {
        $userId = $request->userId ?? null;
        if ($userId === null || $userId === '') {
            return (new Response())->status(401)->json(['error' => ControllerCopy::UNAUTHENTICATED_LABEL]);
        }

        $current = $request->input('current_password');
        $password = $request->input('password');
        if (!is_string($current) || $current === '' || !is_string($password) || $password === '') {
            return (new Response())->status(400)->json([
                'error' => 'Missing required fields: current_password, password',
            ]);
        }

        $user = $this->userRepository->findById($userId);
        if ($user === null) {
            return (new Response())->status(401)->json(['error' => ControllerCopy::UNAUTHENTICATED_LABEL]);
        }
        $hash = UserRow::string($user, 'password_hash');
        if ($hash === null || !PasswordHasher::verify($current, $hash)) {
            return (new Response())->status(401)->json(['error' => 'Invalid credentials']);
        }

        $policyError = $this->passwordPolicy()->validate($password);
        if ($policyError !== null) {
            return (new Response())->status(400)->json([
                'error' => 'Invalid password',
                'field_errors' => ['password' => $policyError],
            ]);
        }

        $this->userRepository->update($userId, ['password' => $password]);
        $this->userRepository->setMustChangePassword($userId, false);
        $this->userRepository->clearPasswordResetToken($userId);

        return (new Response())->json([
            'message' => 'Password changed. All sessions were signed out; sign in again with your new password.',
        ]);
    }

    private function invalidToken(): Response
    {
        return (new Response())->status(400)->json(['error' => self::INVALID_TOKEN_ERROR]);
    }

    /**
     * Same seam as AdminUserController: the live AuthManager policy when
     * wired, the historical default otherwise (PHP-DI skips optional ctor
     * params during autowire — see AdminUserController::passwordPolicy()).
     */
    private function passwordPolicy(): PasswordPolicy
    {
        return $this->authManager?->passwordPolicy() ?? new PasswordPolicy();
    }
}
