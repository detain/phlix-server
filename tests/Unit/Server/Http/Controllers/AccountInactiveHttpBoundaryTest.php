<?php

/**
 * Phlix media server component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Http\Controllers;

use Phlix\Auth\AccountInactiveException;
use Phlix\Auth\AuthManager;
use Phlix\Auth\QuickConnectPair;
use Phlix\Auth\QuickConnectStateStore;
use Phlix\Auth\QuickConnectStateStoreInterface;
use Phlix\Auth\WebAuthn\WebAuthnManager;
use Phlix\Server\Http\Controllers\Auth\QuickConnectController;
use Phlix\Server\Http\Controllers\WebAuthnController;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\Response;
use Phlix\Shared\Auth\AuthResult;
use PHPUnit\Framework\TestCase;

/**
 * S-server-auth-04 (finding phlix-server-auth-009) — the HTTP boundary
 * mapping for the mint-seam status law, mirroring the SRV-M17 hold-law
 * shape pinned by PasswordChangeRequiredHttpBoundaryTest.
 *
 * The seam now throws AccountInactiveException (contracts-registered
 * auth.account_disabled / auth.account_pending, 403 — zero new wire codes)
 * when a ceremony succeeds for a suspended account. Both external mint
 * callers map that refusal to the typed 403 envelope instead of letting it
 * escape to the router's bare 500:
 *   POST /api/v1/auth/webauthn/finish          → 403 { error, code }
 *   POST /api/v1/auth/quick-connect/{code}/token → 403 (pair stays spent)
 *
 * Known bound, by design: the profile-switch endpoint (ProfilesController)
 * catches the hold law but carries no typed arm for THIS law — its file is
 * outside this step's locks — so an already-sessioned user disabled between
 * sessions receives the fail-closed router 500 rather than the 403 copy. No
 * session ever mints on an inactive account either way; the typed arm there
 * is recorded follow-up scope.
 *
 * @package Phlix\Tests\Unit\Server\Http\Controllers
 */
final class AccountInactiveHttpBoundaryTest extends TestCase
{
    private const DISABLED_COPY = 'Your account has been disabled. Please contact an administrator.';
    private const PENDING_COPY = 'Your account is awaiting administrator approval.';

    // -----------------------------------------------------------------
    // POST /api/v1/auth/webauthn/finish — ceremony succeeds, mint refuses
    // -----------------------------------------------------------------

    public function test_webauthn_finish_on_disabled_account_answers_403(): void
    {
        $webauthnManager = $this->createMock(WebAuthnManager::class);
        $webauthnManager->method('finishAuthentication')
            ->willReturn(new AuthResult(success: true, userId: 'user-1'));

        $authManager = $this->createMock(AuthManager::class);
        $authManager->method('buildAuthResponse')
            ->willThrowException(AccountInactiveException::forStatus('disabled'));

        $controller = new WebAuthnController($webauthnManager, $authManager);
        $request = new Request();
        $request->body = [
            'username' => 'gone-dark',
            'credential' => ['id' => 'c1'],
            'challenge' => 'ch-1',
        ];

        $response = $controller->finishAuthentication($request, []);

        self::assertInactiveEnvelope($response, AccountInactiveException::ERROR_DISABLED, self::DISABLED_COPY);
    }

    // -----------------------------------------------------------------
    // POST /api/v1/auth/quick-connect/{code}/token — holder's pairing is
    // already spent when the mint seam refuses
    // -----------------------------------------------------------------

    public function test_quick_connect_token_on_pending_approver_answers_403_and_pair_stays_spent(): void
    {
        $pair = new QuickConnectPair(
            'ACDFGH',
            's',
            QuickConnectPair::STATE_APPROVED,
            'user-1',
            time() + 300,
            'profile-1',
        );
        $store = $this->createMock(QuickConnectStateStoreInterface::class);
        // The one-shot consume ran BEFORE the mint: the deliberate burn
        // mirrors the hold arm — the pairing is never rewound for a retry.
        $store->expects(self::once())
            ->method('consumeApproved')
            ->with('ACDFGH', 's')
            ->willReturn([QuickConnectStateStore::RESULT_APPROVED, $pair]);

        $authManager = $this->createMock(AuthManager::class);
        $authManager->method('buildAuthResponseForOwnedProfile')
            ->willThrowException(AccountInactiveException::forStatus('pending'));

        $controller = new QuickConnectController($authManager, $store);
        $request = new Request();
        $request->body = ['secret' => 's'];

        $response = $controller->token($request, ['code' => 'ACDFGH']);

        self::assertInactiveEnvelope($response, AccountInactiveException::ERROR_PENDING, self::PENDING_COPY);
    }

    /**
     * The SRV-M17-shape 403 law: exactly { error: copy, code: the
     * contracts-registered auth.account_* } — no token keys, nothing
     * session-shaped may ride out of a refusal.
     */
    private static function assertInactiveEnvelope(Response $response, string $code, string $copy): void
    {
        self::assertSame(403, $response->statusCode);

        $body = json_decode((string) $response->body, true);
        self::assertIsArray($body);
        self::assertSame($copy, $body['error'] ?? null);
        self::assertSame($code, $body['code'] ?? null);
        self::assertSame(['error', 'code'], array_keys($body));

        self::assertArrayNotHasKey('access_token', $body);
        self::assertArrayNotHasKey('refresh_token', $body);
    }
}
