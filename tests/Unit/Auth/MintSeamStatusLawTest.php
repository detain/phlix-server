<?php

/**
 * Phlix media server component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Auth;

use Phlix\Auth\AccountInactiveException;
use Phlix\Auth\AuthManager;
use Phlix\Auth\AuthProviderRegistry;
use Phlix\Auth\JwtHandler;
use Phlix\Auth\PasswordChangeRequiredException;
use Phlix\Auth\ProviderManager;
use Phlix\Auth\UserRepository;
use Phlix\Common\Logger\AuditLogger;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Shared\Auth\AuthResult;
use Phlix\Shared\Auth\ProviderInterface;
use PHPUnit\Framework\TestCase;

/**
 * S-server-auth-04 (finding phlix-server-auth-009) — the LIVE account-status
 * law on the mint paths.
 *
 * Before the cure the mint chokepoints consulted only the must-change latch
 * (PasswordChangeRequiredException::refuseIfHeld()) — never the status
 * column. loginWithProvider() ran its success bookkeeping (updateLastLogin,
 * the logLogin(true) audit row, the activity record, the login event) and
 * then minted a full token pair for an account an administrator had since
 * disabled: the audit trail attested a successful login that was never
 * authorized, and the tokens were real. The WebAuthn finish and the
 * quick-connect token leg mint through buildAuthResponse(), so the seam
 * consult closes those callers too (their boundary envelopes are pinned by
 * AccountInactiveHttpBoundaryTest).
 *
 * The law is single-sourced in AuthManager::blockingMintStatus(): a live
 * (deliberately uncached) UserRepository::getStatus() read; 'active' mints,
 * anything else refuses, and a gone row is fail-closed as 'deleted'. The
 * provider leg refuses with the refresh leg's generic
 * InvalidArgumentException voice — the ldapLogin boundary maps
 * AccountInactiveException to a 503 environment fault, and the typed 403
 * boundary legs stay login()/WebAuthn/QuickConnect (S44-F5: the truth lives
 * in the audit reason, not the wire). The login() password leg keeps its own
 * pre-bookkeeping gate, and the refresh leg's cached check is unchanged.
 *
 * The latch keeps precedence: a held AND disabled account still gets the
 * shipped auth.password_change_required envelope (order-preservation pin).
 *
 * @package Phlix\Tests\Unit\Auth
 */
final class MintSeamStatusLawTest extends TestCase
{
    private const SECRET = 'test-secret-key-12345-32bytes-min!!';
    private const DISABLED_COPY = 'Your account has been disabled. Please contact an administrator.';
    private const PENDING_COPY = 'Your account is awaiting administrator approval.';

    /** @var list<string> log files minted by silentLogger(), removed in tearDown(). */
    private array $mintedLogPaths = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // Same doctrine as AuthManagerLatchGateTest: the rate-limit store is
        // a process-wide static keyed on client IP.
        AuthManager::resetRateLimitStore();
    }

    #[\Override]
    protected function tearDown(): void
    {
        parent::tearDown();
        AuthManager::resetRateLimitStore();
        foreach ($this->mintedLogPaths as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $this->mintedLogPaths = [];
    }

    private function silentLogger(): StructuredLogger
    {
        $path = sys_get_temp_dir() . '/phlix_mint_status_law_' . uniqid() . '.log';
        $this->mintedLogPaths[] = $path;

        return new StructuredLogger('test', [
            'handlers' => [
                'stream' => [
                    'type' => 'stream',
                    'path' => $path,
                    'level' => 'debug',
                ],
            ],
        ]);
    }

    private function manager(
        UserRepository $repo,
        ?ProviderManager $providerManager = null,
        ?AuditLogger $audit = null,
        ?JwtHandler $jwt = null,
    ): AuthManager {
        return new AuthManager(
            $repo,
            $jwt ?? new JwtHandler(self::SECRET, 'HS256', 3600, 604800),
            $audit ?? $this->createMock(AuditLogger::class),
            $this->silentLogger(),
            null,   // eventDispatcher
            null,   // db
            $providerManager,
        );
    }

    /**
     * A real ProviderManager (final, so it cannot be mocked) wired to a
     * registry holding a stub 'ldap' provider that returns the given result.
     */
    private function providerReturning(AuthResult $result, UserRepository $repo): ProviderManager
    {
        $registry = new AuthProviderRegistry();
        $provider = $this->createMock(ProviderInterface::class);
        $provider->method('name')->willReturn('ldap');
        $provider->method('authenticate')->willReturn($result);
        $registry->registerProvider($provider);

        return new ProviderManager($registry, $repo);
    }

    /** @return JwtHandler&\PHPUnit\Framework\MockObject\MockObject */
    private function neverMintingJwt(): JwtHandler
    {
        $jwt = $this->createMock(JwtHandler::class);
        $jwt->expects(self::never())->method('createAccessToken');
        $jwt->expects(self::never())->method('createRefreshToken');

        return $jwt;
    }

    // -----------------------------------------------------------------
    // The mint seam: buildAuthResponse() converges every internal mint
    // -----------------------------------------------------------------

    public function test_the_mint_seam_refuses_a_disabled_account_without_minting(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('mustChangePassword')->willReturnCallback(static fn (string $id): bool => false);
        $repo->method('getStatus')->willReturn('disabled');

        $audit = $this->createMock(AuditLogger::class);
        $audit->expects(self::once())->method('logFailedAuth')->with(
            'account_disabled',
            self::callback(static fn (array $context): bool => ($context['user_id'] ?? null) === 'user-1'
                && ($context['context'] ?? null) === 'auth_response'),
        );

        $manager = $this->manager($repo, null, $audit, $this->neverMintingJwt());

        try {
            $manager->buildAuthResponse('user-1');
            self::fail('the mint seam must refuse a disabled account');
        } catch (AccountInactiveException $e) {
            self::assertSame(AccountInactiveException::ERROR_DISABLED, $e->errorCode);
            self::assertSame(self::DISABLED_COPY, $e->getMessage());
        }
    }

    public function test_the_mint_seam_refuses_a_pending_account_without_minting(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('mustChangePassword')->willReturnCallback(static fn (string $id): bool => false);
        $repo->method('getStatus')->willReturn('pending');

        $audit = $this->createMock(AuditLogger::class);
        $audit->expects(self::once())->method('logFailedAuth')->with(
            'account_pending',
            self::callback(static fn (array $context): bool => ($context['user_id'] ?? null) === 'user-1'
                && ($context['context'] ?? null) === 'auth_response'),
        );

        $manager = $this->manager($repo, null, $audit, $this->neverMintingJwt());

        try {
            $manager->buildAuthResponse('user-1');
            self::fail('the mint seam must refuse a pending account');
        } catch (AccountInactiveException $e) {
            self::assertSame(AccountInactiveException::ERROR_PENDING, $e->errorCode);
            self::assertSame(self::PENDING_COPY, $e->getMessage());
        }
    }

    public function test_the_mint_seam_fails_closed_when_the_row_is_gone(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('mustChangePassword')->willReturnCallback(static fn (string $id): bool => false);
        // Unstubbed-by-design PK read: the mock answers null, the gone row
        // must read as 'deleted' in the audit and refuse (H-1 fail-closed).
        $repo->method('getStatus')->willReturn(null);

        $audit = $this->createMock(AuditLogger::class);
        $audit->expects(self::once())->method('logFailedAuth')->with(
            'account_deleted',
            self::callback(static fn (array $context): bool => ($context['user_id'] ?? null) === 'user-1'),
        );

        $manager = $this->manager($repo, null, $audit, $this->neverMintingJwt());

        try {
            $manager->buildAuthResponse('user-1');
            self::fail('a gone account row must never mint');
        } catch (AccountInactiveException $e) {
            // The DISABLED envelope: 'awaiting approval' would be a lie for
            // a row that never gets approved; the honest reason is audited.
            self::assertSame(AccountInactiveException::ERROR_DISABLED, $e->errorCode);
        }
    }

    public function test_the_mint_seam_keeps_the_hold_law_first_on_held_and_disabled_accounts(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('mustChangePassword')->willReturnCallback(static fn (string $id): bool => $id === 'user-1');
        $repo->method('getStatus')->willReturn('disabled');

        $audit = $this->createMock(AuditLogger::class);
        $audit->expects(self::once())->method('logFailedAuth')->with(
            'password_change_required',
            self::callback(static fn (array $context): bool => ($context['context'] ?? null) === 'auth_response'),
        );

        $manager = $this->manager($repo, null, $audit, $this->neverMintingJwt());

        // The shipped SRV-M18 envelope is byte-identical: the hold still
        // speaks first and no account_* audit row may double-report.
        $this->expectException(PasswordChangeRequiredException::class);

        $manager->buildAuthResponse('user-1');
    }

    public function test_the_mint_seam_mints_for_an_active_unheld_account(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('mustChangePassword')->willReturnCallback(static fn (string $id): bool => false);
        $repo->method('getStatus')->willReturn('active');

        $audit = $this->createMock(AuditLogger::class);
        $audit->expects(self::never())->method('logFailedAuth');

        $manager = $this->manager($repo, null, $audit);

        $response = $manager->buildAuthResponse('user-1');

        self::assertIsString($response['access_token']);
        self::assertIsString($response['refresh_token']);
        self::assertSame('Bearer', $response['token_type']);
    }

    // -----------------------------------------------------------------
    // loginWithProvider(): refusal BEFORE any success bookkeeping
    // -----------------------------------------------------------------

    public function test_login_with_provider_refuses_a_disabled_account_before_bookkeeping(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('mustChangePassword')->willReturnCallback(static fn (string $id): bool => false);
        $repo->method('getStatus')->willReturn('disabled');
        $repo->expects(self::never())->method('updateLastLogin');

        $audit = $this->createMock(AuditLogger::class);
        $audit->expects(self::never())->method('logLogin');
        $audit->expects(self::once())->method('logFailedAuth')->with(
            'account_disabled',
            self::callback(static fn (array $context): bool => ($context['username'] ?? null) === 'ldap:alice'
                && ($context['device_id'] ?? null) === 'device-1'),
        );

        $manager = $this->manager(
            $repo,
            $this->providerReturning(new AuthResult(success: true, userId: 'user-1'), $repo),
            $audit,
            $this->neverMintingJwt(),
        );

        // Generic 401-mapping voice (S44-F5): the audit carries the truth.
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Account is not active');

        $manager->loginWithProvider(
            'ldap:alice',
            ['username' => 'alice', 'password' => 'hunter2'],
            'device-1',
        );
    }

    public function test_login_with_provider_refuses_a_pending_account_before_bookkeeping(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('mustChangePassword')->willReturnCallback(static fn (string $id): bool => false);
        $repo->method('getStatus')->willReturn('pending');
        $repo->expects(self::never())->method('updateLastLogin');

        $audit = $this->createMock(AuditLogger::class);
        $audit->expects(self::never())->method('logLogin');
        $audit->expects(self::once())->method('logFailedAuth')->with(
            'account_pending',
            self::callback(static fn (array $context): bool => ($context['username'] ?? null) === 'ldap:alice'),
        );

        $manager = $this->manager(
            $repo,
            $this->providerReturning(new AuthResult(success: true, userId: 'user-1'), $repo),
            $audit,
            $this->neverMintingJwt(),
        );

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Account is not active');

        $manager->loginWithProvider(
            'ldap:alice',
            ['username' => 'alice', 'password' => 'hunter2'],
            'device-1',
        );
    }

    public function test_login_with_provider_fails_closed_when_the_row_is_gone(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('mustChangePassword')->willReturnCallback(static fn (string $id): bool => false);
        $repo->method('getStatus')->willReturn(null);
        $repo->expects(self::never())->method('updateLastLogin');

        $audit = $this->createMock(AuditLogger::class);
        $audit->expects(self::never())->method('logLogin');
        $audit->expects(self::once())->method('logFailedAuth')->with('account_deleted', self::anything());

        $manager = $this->manager(
            $repo,
            $this->providerReturning(new AuthResult(success: true, userId: 'user-1'), $repo),
            $audit,
            $this->neverMintingJwt(),
        );

        $this->expectException(\InvalidArgumentException::class);

        $manager->loginWithProvider(
            'ldap:alice',
            ['username' => 'alice', 'password' => 'hunter2'],
            'device-1',
        );
    }

    public function test_login_with_provider_keeps_the_hold_law_first_on_held_and_disabled_accounts(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('mustChangePassword')->willReturnCallback(static fn (string $id): bool => $id === 'user-1');
        $repo->method('getStatus')->willReturn('disabled');

        $audit = $this->createMock(AuditLogger::class);
        $audit->expects(self::once())->method('logFailedAuth')->with('password_change_required', self::anything());

        $manager = $this->manager(
            $repo,
            $this->providerReturning(new AuthResult(success: true, userId: 'user-1'), $repo),
            $audit,
            $this->neverMintingJwt(),
        );

        // SRV-M18 shipped first and keeps its voice unchanged.
        $this->expectException(PasswordChangeRequiredException::class);

        $manager->loginWithProvider(
            'ldap:alice',
            ['username' => 'alice', 'password' => 'hunter2'],
            'device-1',
        );
    }
}
