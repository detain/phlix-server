<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Auth;

use Phlix\Admin\SettingsRepository;
use Phlix\Auth\AccountInactiveException;
use Phlix\Auth\AuthManager;
use Phlix\Auth\AuthProviderRegistry;
use Phlix\Auth\JwtHandler;
use Phlix\Auth\ProviderManager;
use Phlix\Auth\SignupDisabledException;
use Phlix\Auth\UserProfileManager;
use Phlix\Auth\UserRepository;
use Phlix\Common\Logger\AuditLogger;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Shared\Auth\AuthResult;
use Phlix\Shared\Auth\ProviderInterface;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;
use Workerman\MySQL\Connection;

/**
 * Verifies the S1 signup-approval gate in {@see AuthManager::register()} and
 * {@see AuthManager::login()}:
 *
 *  - register() honours `auth.signup_mode` (open|approval|disabled).
 *  - first user always bootstraps active+admin regardless of mode.
 *  - login() rejects non-active accounts with distinct error codes.
 *  - provider just-in-time creation honours the same mode: approval parks
 *    the new account pending with no session, disabled refuses it outright
 *    (S-server-auth-07, finding phlix-server-auth-006).
 *
 * Mirrors the existing AuthManager test setup (createMock UserRepository,
 * real JwtHandler, mocked AuditLogger, silent StructuredLogger). The
 * SettingsRepository is mocked and stubbed to return the signup mode.
 */
final class AuthManagerSignupGateTest extends TestCase
{
    /**
     * The IP-keyed rate-limit store is a process-wide static on AuthManager.
     * Reset it (and the default client IP) before each test so attempts from
     * one test never trip the limiter in another.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $ref = new ReflectionClass(AuthManager::class);
        $prop = $ref->getProperty('rateLimitStore');
        $prop->setValue(null, []);
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
    }

    #[\Override]
    protected function tearDown(): void
    {
        unset($_SERVER['REMOTE_ADDR']);
        // S439: every silentLogger() mints a fresh stream path — sweep them all.
        foreach ($this->mintedLogPaths as $path) {
            // S457: Monolog opens stream handlers lazily, so a logger that never
            // wrote has no file on disk — and even an @-suppressed unlink of it
            // records a PHP warning event that paraunit surfaces (serial printers
            // hide suppressed events). Remove only what was actually created.
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $this->mintedLogPaths = [];
        parent::tearDown();
    }

    /** @var list<string> log files minted by silentLogger(), removed in tearDown(). */
    private array $mintedLogPaths = [];

    private function silentLogger(): StructuredLogger
    {
        $path = sys_get_temp_dir() . '/phlix_signupgate_' . uniqid('', true) . '.log';
        $this->mintedLogPaths[] = $path;

        return new StructuredLogger('test', [
            'handlers' => [
                'stream' => [
                    'type' => 'stream',
                    'path' => $path,
                    'level' => 'debug',
                ],
            ],
            'processors' => [
                'context' => true,
                'request_id' => false,
                'user_id' => false,
            ],
        ]);
    }

    /**
     * Build an AuthManager with an optional settings mode. The same real
     * JwtHandler is reused so tests that mint a token can hand it back in.
     * The repository answers 'active' to the mint seam's live status consult
     * (S-server-auth-04); every fixture here builds an active-status user.
     *
     * @param \PHPUnit\Framework\MockObject\MockObject&UserRepository $repo
     */
    private function manager(UserRepository $repo, ?string $mode, ?JwtHandler $jwt = null): AuthManager
    {
        $repo->method('getStatus')->willReturn('active');
        $settings = null;
        if ($mode !== null) {
            $settings = $this->createMock(SettingsRepository::class);
            $settings->method('getEffective')->with('auth.signup_mode')->willReturn($mode);
        }

        return new AuthManager(
            $repo,
            $jwt ?? new JwtHandler('test-secret-key-12345-32bytes-min!!', 'HS256', 3600, 604800),
            $this->createMock(AuditLogger::class),
            $this->silentLogger(),
            null,
            null,
            null,
            null,
            $settings,
        );
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function userRow(array $overrides = []): array
    {
        return array_merge([
            'id' => 'user-9',
            'username' => 'nina',
            'email' => 'nina@example.com',
            'display_name' => 'nina',
            'is_admin' => 0,
            'status' => 'active',
            'password_hash' => 'xxx',
        ], $overrides);
    }

    // ─────────────────────────────────────────────────────────────────
    // register() — signup mode gate
    // ─────────────────────────────────────────────────────────────────

    public function test_register_open_mode_creates_active_user_with_tokens(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('usernameExists')->willReturn(false);
        $repo->method('emailExists')->willReturn(false);
        $repo->method('countUsers')->willReturn(5); // not first user
        $repo->expects($this->once())
            ->method('create')
            ->with($this->callback(static fn (array $data): bool => ($data['status'] ?? null) === 'active'))
            ->willReturn('user-9');
        $repo->expects($this->never())->method('setAdmin');
        $repo->method('findById')->willReturn($this->userRow());

        /** @var array{user: array<string, mixed>} $result */
        $result = $this->manager($repo, 'open')->register('nina', 'nina@example.com', 'topsecret123');

        $this->assertArrayHasKey('access_token', $result);
        $this->assertArrayHasKey('refresh_token', $result);
        $this->assertSame('user-9', $result['user']['id']);
    }

    public function test_register_approval_mode_creates_pending_user_with_no_tokens(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('usernameExists')->willReturn(false);
        $repo->method('emailExists')->willReturn(false);
        $repo->method('countUsers')->willReturn(5); // not first user
        $repo->expects($this->once())
            ->method('create')
            ->with($this->callback(static fn (array $data): bool => ($data['status'] ?? null) === 'pending'))
            ->willReturn('user-9');
        $repo->expects($this->never())->method('setAdmin');
        // No tokens issued, so findById (for the auth response user) is never needed.
        $repo->expects($this->never())->method('findById');

        $result = $this->manager($repo, 'approval')->register('nina', 'nina@example.com', 'topsecret123');

        $this->assertSame('pending', $result['status']);
        $this->assertNull($result['user']);
        $this->assertArrayNotHasKey('access_token', $result);
        $this->assertArrayNotHasKey('refresh_token', $result);
        $this->assertIsString($result['message']);
    }

    public function test_register_disabled_mode_throws_signup_disabled(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('usernameExists')->willReturn(false);
        $repo->method('emailExists')->willReturn(false);
        $repo->method('countUsers')->willReturn(5); // not first user
        // No account is created when signups are disabled.
        $repo->expects($this->never())->method('create');

        $this->expectException(SignupDisabledException::class);
        $this->manager($repo, 'disabled')->register('nina', 'nina@example.com', 'topsecret123');
    }

    public function test_register_disabled_exception_carries_stable_code(): void
    {
        $this->assertSame('auth.signups_disabled', SignupDisabledException::ERROR_CODE);
    }

    public function test_first_user_is_active_admin_even_when_mode_disabled(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('usernameExists')->willReturn(false);
        $repo->method('emailExists')->willReturn(false);
        $repo->method('countUsers')->willReturn(0); // first user
        $repo->expects($this->once())
            ->method('create')
            ->with($this->callback(static fn (array $data): bool => ($data['status'] ?? null) === 'active'))
            ->willReturn('user-1');
        $repo->expects($this->once())->method('setAdmin')->with('user-1', true);
        $repo->method('findById')->willReturn($this->userRow([
            'id' => 'user-1',
            'username' => 'root',
            'is_admin' => 1,
        ]));

        /** @var array{user: array<string, mixed>} $result */
        $result = $this->manager($repo, 'disabled')->register('root', 'root@example.com', 'topsecret123');

        // First user bootstraps active + admin and gets tokens despite mode=disabled.
        $this->assertArrayHasKey('access_token', $result);
        $this->assertSame('user-1', $result['user']['id']);
    }

    public function test_first_user_is_active_admin_even_when_mode_approval(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('usernameExists')->willReturn(false);
        $repo->method('emailExists')->willReturn(false);
        $repo->method('countUsers')->willReturn(0); // first user
        $repo->expects($this->once())
            ->method('create')
            ->with($this->callback(static fn (array $data): bool => ($data['status'] ?? null) === 'active'))
            ->willReturn('user-1');
        $repo->expects($this->once())->method('setAdmin')->with('user-1', true);
        $repo->method('findById')->willReturn($this->userRow([
            'id' => 'user-1',
            'username' => 'root',
            'is_admin' => 1,
        ]));

        /** @var array{user: array<string, mixed>} $result */
        $result = $this->manager($repo, 'approval')->register('root', 'root@example.com', 'topsecret123');

        $this->assertArrayHasKey('access_token', $result);
        $this->assertSame('user-1', $result['user']['id']);
    }

    public function test_register_without_settings_repo_falls_back_to_open(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('usernameExists')->willReturn(false);
        $repo->method('emailExists')->willReturn(false);
        $repo->method('countUsers')->willReturn(5); // not first user
        $repo->expects($this->once())
            ->method('create')
            ->with($this->callback(static fn (array $data): bool => ($data['status'] ?? null) === 'active'))
            ->willReturn('user-9');
        $repo->method('findById')->willReturn($this->userRow());

        // No settings repository wired => legacy open behaviour, active + tokens.
        $result = $this->manager($repo, null)->register('nina', 'nina@example.com', 'topsecret123');

        $this->assertArrayHasKey('access_token', $result);
    }

    public function test_register_defaults_to_approval_when_settings_read_throws(): void
    {
        $settings = $this->createMock(SettingsRepository::class);
        $settings->method('getEffective')->willThrowException(new RuntimeException('settings unavailable'));

        $repo = $this->createMock(UserRepository::class);
        $repo->method('usernameExists')->willReturn(false);
        $repo->method('emailExists')->willReturn(false);
        $repo->method('countUsers')->willReturn(5); // not first user
        $repo->expects($this->once())
            ->method('create')
            ->with($this->callback(static fn (array $data): bool => ($data['status'] ?? null) === 'pending'))
            ->willReturn('user-9');

        $manager = new AuthManager(
            $repo,
            new JwtHandler('test-secret-key-12345-32bytes-min!!', 'HS256', 3600, 604800),
            $this->createMock(AuditLogger::class),
            $this->silentLogger(),
            null,
            null,
            null,
            null,
            $settings,
        );

        $result = $manager->register('nina', 'nina@example.com', 'topsecret123');
        $this->assertSame('pending', $result['status']);
    }

    public function test_register_defaults_to_approval_on_unknown_mode_value(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('usernameExists')->willReturn(false);
        $repo->method('emailExists')->willReturn(false);
        $repo->method('countUsers')->willReturn(5);
        $repo->expects($this->once())
            ->method('create')
            ->with($this->callback(static fn (array $data): bool => ($data['status'] ?? null) === 'pending'))
            ->willReturn('user-9');

        $result = $this->manager($repo, 'banana')->register('nina', 'nina@example.com', 'topsecret123');
        $this->assertSame('pending', $result['status']);
    }

    // ─────────────────────────────────────────────────────────────────
    // login() — active-account gate
    // ─────────────────────────────────────────────────────────────────

    public function test_login_active_user_succeeds(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('findByUsername')->with('nina')->willReturn($this->userRow(['status' => 'active']));
        $repo->method('verifyPassword')->willReturn(true);
        $repo->method('findById')->willReturn($this->userRow(['status' => 'active']));

        /** @var array{user: array<string, mixed>, access_token?: mixed} $result */
        $result = $this->manager($repo, 'open')->login('nina', 'topsecret123', 'device-1');

        $this->assertArrayHasKey('access_token', $result);
        $this->assertSame('user-9', $result['user']['id']);
    }

    public function test_login_pending_user_throws_account_pending(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('findByUsername')->with('nina')->willReturn($this->userRow(['status' => 'pending']));
        $repo->method('verifyPassword')->willReturn(true);
        // No tokens issued for an inactive account.
        $repo->expects($this->never())->method('updateLastLogin');

        try {
            $this->manager($repo, 'open')->login('nina', 'topsecret123', 'device-1');
            $this->fail('Expected AccountInactiveException for a pending account');
        } catch (AccountInactiveException $e) {
            $this->assertSame(AccountInactiveException::ERROR_PENDING, $e->errorCode);
            $this->assertSame('auth.account_pending', $e->errorCode);
        }
    }

    public function test_login_disabled_user_throws_account_disabled(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('findByUsername')->with('nina')->willReturn($this->userRow(['status' => 'disabled']));
        $repo->method('verifyPassword')->willReturn(true);
        $repo->expects($this->never())->method('updateLastLogin');

        try {
            $this->manager($repo, 'open')->login('nina', 'topsecret123', 'device-1');
            $this->fail('Expected AccountInactiveException for a disabled account');
        } catch (AccountInactiveException $e) {
            $this->assertSame(AccountInactiveException::ERROR_DISABLED, $e->errorCode);
            $this->assertSame('auth.account_disabled', $e->errorCode);
        }
    }

    public function test_login_missing_status_defaults_to_active(): void
    {
        $repo = $this->createMock(UserRepository::class);
        // Row without a 'status' key (e.g. pre-migration column) — login should
        // treat it as active for safety.
        $row = $this->userRow();
        unset($row['status']);
        $repo->method('findByUsername')->with('nina')->willReturn($row);
        $repo->method('verifyPassword')->willReturn(true);
        $repo->method('findById')->willReturn($this->userRow());

        $result = $this->manager($repo, 'open')->login('nina', 'topsecret123', 'device-1');
        $this->assertArrayHasKey('access_token', $result);
    }

    public function test_login_rate_limit_still_enforced_after_failed_attempts(): void
    {
        // The rate-limit store is reset in setUp(), so this test starts clean.
        $repo = $this->createMock(UserRepository::class);
        $repo->method('findByUsername')->willReturn(null);
        $repo->method('findByEmail')->willReturn(null);

        $manager = $this->manager($repo, 'open');

        // 5 failed attempts trip the limiter (RATE_LIMIT_MAX_ATTEMPTS = 5).
        for ($i = 0; $i < 5; $i++) {
            try {
                $manager->login('ghost', 'whatever123', 'device-1');
            } catch (\InvalidArgumentException) {
                // expected: invalid credentials
            }
        }

        $this->expectException(\Phlix\Auth\RateLimitException::class);
        $manager->login('ghost', 'whatever123', 'device-1');
    }

    // ─────────────────────────────────────────────────────────────────
    // refreshToken() — re-check DB status (S1 security fix, finding 1)
    // ─────────────────────────────────────────────────────────────────

    public function test_refresh_token_succeeds_for_active_user(): void
    {
        $jwt = new JwtHandler('test-secret-key-12345-32bytes-min!!', 'HS256', 3600, 604800);
        $refreshToken = $jwt->createRefreshToken('user-9');

        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())->method('getAuthState')->with('user-9')
            ->willReturn(['status' => 'active', 'tokensNotValidAfter' => 0]);
        $repo->method('findById')->willReturn($this->userRow(['status' => 'active']));

        /** @var array{user: array<string, mixed>, access_token?: mixed, refresh_token?: mixed} $result */
        $result = $this->manager($repo, 'open', $jwt)->refreshToken($refreshToken);

        $this->assertArrayHasKey('access_token', $result);
        $this->assertArrayHasKey('refresh_token', $result);
        $this->assertSame('user-9', $result['user']['id']);
    }

    public function test_refresh_token_rejects_disabled_user(): void
    {
        $jwt = new JwtHandler('test-secret-key-12345-32bytes-min!!', 'HS256', 3600, 604800);
        $refreshToken = $jwt->createRefreshToken('user-9');

        $repo = $this->createMock(UserRepository::class);
        $repo->method('getAuthState')->with('user-9')
            ->willReturn(['status' => 'disabled', 'tokensNotValidAfter' => 0]);
        // A disabled account must not be issued fresh tokens.
        $repo->expects($this->never())->method('findById');

        $this->expectException(\InvalidArgumentException::class);
        $this->manager($repo, 'open', $jwt)->refreshToken($refreshToken);
    }

    public function test_refresh_token_rejects_pending_user(): void
    {
        $jwt = new JwtHandler('test-secret-key-12345-32bytes-min!!', 'HS256', 3600, 604800);
        $refreshToken = $jwt->createRefreshToken('user-9');

        $repo = $this->createMock(UserRepository::class);
        $repo->method('getAuthState')->with('user-9')
            ->willReturn(['status' => 'pending', 'tokensNotValidAfter' => 0]);

        $this->expectException(\InvalidArgumentException::class);
        $this->manager($repo, 'open', $jwt)->refreshToken($refreshToken);
    }

    /**
     * H-1 (security audit 2026-09-29, fail-OPEN fix). This test USED to pin the
     * bug: a null status — which for a NOT NULL ENUM column can only mean the
     * user ROW IS GONE (deleted account) — was defaulted to 'active', letting
     * deleted users re-mint 7-day refresh pairs forever. The defaulted branch
     * is deleted; the deleted row now must be rejected with the exact same
     * invalid-token failure contract (InvalidArgumentException → 401).
     */
    public function test_refresh_token_rejects_deleted_user_missing_row(): void
    {
        $jwt = new JwtHandler('test-secret-key-12345-32bytes-min!!', 'HS256', 3600, 604800);
        $refreshToken = $jwt->createRefreshToken('user-9');

        $repo = $this->createMock(UserRepository::class);
        // getAuthState returns null when the row does not exist.
        $repo->method('getAuthState')->with('user-9')->willReturn(null);
        // Rejection must happen BEFORE any token re-mint reads the user row.
        $repo->expects($this->never())->method('findById');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Account is not active');
        $this->manager($repo, 'open', $jwt)->refreshToken($refreshToken);
    }

    // ─────────────────────────────────────────────────────────────────
    // validateAccessToken() — re-check DB status (S1 security fix, finding 1)
    // ─────────────────────────────────────────────────────────────────

    public function test_validate_access_token_returns_info_for_active_user(): void
    {
        $jwt = new JwtHandler('test-secret-key-12345-32bytes-min!!', 'HS256', 3600, 604800);
        $accessToken = $jwt->createAccessToken('user-9');

        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->once())->method('getAuthState')->with('user-9')
            ->willReturn(['status' => 'active', 'tokensNotValidAfter' => 0]);

        $info = $this->manager($repo, 'open', $jwt)->validateAccessToken($accessToken);

        $this->assertIsArray($info);
        $this->assertSame('user-9', $info['user_id']);
        $this->assertArrayHasKey('expires_at', $info);
    }

    public function test_validate_access_token_returns_null_for_disabled_user(): void
    {
        $jwt = new JwtHandler('test-secret-key-12345-32bytes-min!!', 'HS256', 3600, 604800);
        $accessToken = $jwt->createAccessToken('user-9');

        $repo = $this->createMock(UserRepository::class);
        $repo->method('getAuthState')->with('user-9')
            ->willReturn(['status' => 'disabled', 'tokensNotValidAfter' => 0]);

        // A live token for a now-disabled account is revoked → null (mirrors the
        // invalid-token contract so HttpHandler leaves the request unauthenticated).
        $this->assertNull($this->manager($repo, 'open', $jwt)->validateAccessToken($accessToken));
    }

    public function test_validate_access_token_returns_null_for_pending_user(): void
    {
        $jwt = new JwtHandler('test-secret-key-12345-32bytes-min!!', 'HS256', 3600, 604800);
        $accessToken = $jwt->createAccessToken('user-9');

        $repo = $this->createMock(UserRepository::class);
        $repo->method('getAuthState')->with('user-9')
            ->willReturn(['status' => 'pending', 'tokensNotValidAfter' => 0]);

        $this->assertNull($this->manager($repo, 'open', $jwt)->validateAccessToken($accessToken));
    }

    /**
     * H-1 companion on the access path: deleted row ⇒ null ⇒ request
     * unauthenticated (never the old defaulted-'active' pass).
     */
    public function test_validate_access_token_rejects_deleted_user_missing_row(): void
    {
        $jwt = new JwtHandler('test-secret-key-12345-32bytes-min!!', 'HS256', 3600, 604800);
        $accessToken = $jwt->createAccessToken('user-9');

        $repo = $this->createMock(UserRepository::class);
        $repo->method('getAuthState')->with('user-9')->willReturn(null);

        $this->assertNull($this->manager($repo, 'open', $jwt)->validateAccessToken($accessToken));
    }

    // ─────────────────────────────────────────────────────────────────
    // M-1 token-revocation watermark — logout/password-change kills lineage
    // ─────────────────────────────────────────────────────────────────

    public function test_validate_access_token_rejects_token_issued_before_watermark(): void
    {
        $jwt = new JwtHandler('test-secret-key-12345-32bytes-min!!', 'HS256', 3600, 604800);
        $accessToken = $jwt->createAccessToken('user-9'); // iat = now

        $repo = $this->createMock(UserRepository::class);
        $repo->method('getAuthState')->with('user-9')
            // Watermark stamped at (or after) the token's iat: the pair predates
            // the logout/password-change and must not authenticate.
            ->willReturn(['status' => 'active', 'tokensNotValidAfter' => time() + 5]);

        $this->assertNull($this->manager($repo, 'open', $jwt)->validateAccessToken($accessToken));
    }

    public function test_refresh_token_rejects_pair_issued_before_watermark(): void
    {
        $jwt = new JwtHandler('test-secret-key-12345-32bytes-min!!', 'HS256', 3600, 604800);
        $refreshToken = $jwt->createRefreshToken('user-9');

        $repo = $this->createMock(UserRepository::class);
        $repo->method('getAuthState')->with('user-9')
            ->willReturn(['status' => 'active', 'tokensNotValidAfter' => time() + 5]);
        $repo->expects($this->never())->method('findById');

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Token has been revoked');
        $this->manager($repo, 'open', $jwt)->refreshToken($refreshToken);
    }

    public function test_tokens_minted_after_watermark_still_work(): void
    {
        // The denylist is a LINEAGE cut, not a kill-switch: an account whose
        // watermark sits in the past (revoked then re-logged-in) must pass —
        // iat strictly AFTER the watermark is alive.
        $jwt = new JwtHandler('test-secret-key-12345-32bytes-min!!', 'HS256', 3600, 604800);
        $accessToken = $jwt->createAccessToken('user-9');

        $repo = $this->createMock(UserRepository::class);
        $repo->method('getAuthState')->with('user-9')
            ->willReturn(['status' => 'active', 'tokensNotValidAfter' => time() - 60]);

        $info = $this->manager($repo, 'open', $jwt)->validateAccessToken($accessToken);
        $this->assertIsArray($info);
        $this->assertSame('user-9', $info['user_id']);
    }

    // ─────────────────────────────────────────────────────────────────
    // S-server-auth-07 — provider JIT accounts honour signup_mode
    //
    // Repository level: a mode threaded into findOrCreateByExternalId()
    // decides the status the new row lands on (approval -> pending row,
    // disabled -> refusal with ZERO writes, open / first-user -> the
    // legacy byte-identical INSERT) and reports it back through the
    // by-ref out-param; a null mode keeps the pre-fix shape untouched.
    //
    // Manager level: loginWithProvider() threads its resolved mode into
    // the JIT create, skips first-profile creation for a pending row,
    // and the existing S-server-auth-04 mint seam refuses the pending
    // account's session — audited account_pending, zero tokens minted.
    // ─────────────────────────────────────────────────────────────────

    /**
     * A real UserRepository over a mocked Connection that records every
     * write into &$writes and answers SELECT COUNT(*) from $userCount:
     * an int answers every count with it; a list consumes its entries in
     * order (first the unlocked probe, then the FOR UPDATE re-check under
     * the transaction), repeating the final element. Every other read is
     * empty — no identity, no fallback row, so the create branch runs.
     *
     * @param int|list<int>                                       $userCount
     * @param list<array{0: string, 1: ?array<int, mixed>}>       $writes
     */
    private function recordingRepo(int|array $userCount, array &$writes): UserRepository
    {
        $counts = is_array($userCount) ? $userCount : [$userCount];
        $countIndex = 0;

        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function ($sql, $params = null, $fetchmode = null) use (&$counts, &$countIndex, &$writes) {
                $trimmed = trim((string) $sql);

                if (stripos($trimmed, 'SELECT COUNT(*)') === 0) {
                    $answer = $counts[$countIndex] ?? end($counts);
                    $countIndex++;

                    return [['c' => $answer]];
                }

                if (stripos($trimmed, 'SELECT') === 0) {
                    return [];
                }

                $writes[] = [$trimmed, is_array($params) ? array_values($params) : null];

                return true;
            }
        );

        return new UserRepository($db);
    }

    /**
     * AuthManager wired for the provider-JIT legs: a real ProviderManager
     * whose provider authenticates an unknown external identity, so the
     * JIT create branch of loginWithProvider() runs against $repo.
     *
     * @param \PHPUnit\Framework\MockObject\MockObject&UserRepository $repo
     */
    private function providerJitManager(
        UserRepository $repo,
        ?string $mode,
        JwtHandler $jwt,
        AuditLogger $audit,
        UserProfileManager $profiles
    ): AuthManager {
        $registry = new AuthProviderRegistry();
        $provider = $this->createMock(ProviderInterface::class);
        $provider->method('name')->willReturn('oidc');
        $provider->method('authenticate')->willReturn(new AuthResult(
            success: true,
            userId: null,
            externalId: 'oidc|ext-123',
            attributes: ['provider' => 'oidc']
        ));
        $registry->registerProvider($provider);

        $settings = null;
        if ($mode !== null) {
            $settings = $this->createMock(SettingsRepository::class);
            $settings->method('getEffective')->with('auth.signup_mode')->willReturn($mode);
        }

        return new AuthManager(
            $repo,
            $jwt,
            $audit,
            $this->silentLogger(),
            null,
            null,
            new ProviderManager($registry, $repo),
            null,
            $settings,
            null,
            $profiles
        );
    }

    public function test_jit_disabled_mode_refuses_before_any_write(): void
    {
        $writes = [];
        $repo = $this->recordingRepo(1, $writes);
        $created = false;
        $newUserStatus = null;

        try {
            $repo->findOrCreateByExternalId('oidc', 'ext-1', null, null, $created, 'disabled', $newUserStatus);
            $this->fail('expected the disabled JIT create to be refused');
        } catch (SignupDisabledException $e) {
            $this->assertSame('Signups are currently disabled.', $e->getMessage());
        }

        // The refusal carries the pre-existing wire code — no new vocabulary.
        $this->assertSame('auth.signups_disabled', SignupDisabledException::ERROR_CODE);
        // The transaction never opened: zero writes of any kind.
        $this->assertSame([], $writes);
        // S81 out-param convention: the refusal reports nothing (false stays).
        $this->assertFalse($created);
        $this->assertNull($newUserStatus);
    }

    public function test_jit_approval_mode_lands_pending_row_with_status_column(): void
    {
        $writes = [];
        $repo = $this->recordingRepo(1, $writes);
        $created = false;
        $newUserStatus = null;

        $repo->findOrCreateByExternalId(
            'oidc',
            'ext-2',
            'ext@example.com',
            'Ext',
            $created,
            'approval',
            $newUserStatus
        );

        $this->assertTrue($created);
        $this->assertSame('pending', $newUserStatus);

        $this->assertNotEmpty($writes);
        [$usersSql, $usersParams] = $writes[0];
        $this->assertStringStartsWith(
            'INSERT INTO users (id, username, email, display_name, provider, external_id, password_hash, status)',
            $usersSql
        );
        $this->assertIsArray($usersParams);
        $this->assertSame('pending', $usersParams[7]);
    }

    public function test_jit_open_mode_creates_active_with_legacy_columns(): void
    {
        $writes = [];
        $repo = $this->recordingRepo(1, $writes);
        $created = false;
        $newUserStatus = null;

        $repo->findOrCreateByExternalId('oidc', 'ext-3', null, null, $created, 'open', $newUserStatus);

        $this->assertTrue($created);
        $this->assertSame('active', $newUserStatus);
        [$usersSql] = $writes[0];
        $this->assertStringNotContainsString('status', $usersSql);
        $this->assertStringContainsString('VALUES (?, ?, ?, ?, ?, ?, ?)', $usersSql);
    }

    public function test_jit_null_mode_insert_is_byte_identical_to_open_mode(): void
    {
        $writesA = [];
        $repoA = $this->recordingRepo(1, $writesA);

        $createdA = false;
        $statusA = 'unset';
        $repoA->findOrCreateByExternalId('oidc', 'ext-4', 'a@example.com', 'A', $createdA, null, $statusA);
        $this->assertNotEmpty($writesA);
        $legacySql = $writesA[0][0];
        $legacyParams = $writesA[0][1];
        // A legacy (null-mode) caller learns nothing: the out-param is untouched.
        $this->assertSame('unset', $statusA);
        $this->assertIsArray($legacyParams);

        $writesB = [];
        $repoB = $this->recordingRepo(1, $writesB);
        $createdB = false;
        $statusB = null;
        $repoB->findOrCreateByExternalId('oidc', 'ext-4', 'a@example.com', 'A', $createdB, 'open', $statusB);
        $this->assertSame('active', $statusB);
        $this->assertIsArray($writesB[0][1]);

        // Same inputs, different uuid — the statement shape and every
        // non-primary-key binding line up: the legacy row is byte-for-byte.
        $this->assertSame($legacySql, $writesB[0][0]);
        $this->assertSame(array_slice($legacyParams, 1), array_slice($writesB[0][1], 1));
    }

    public function test_jit_first_user_bypasses_disabled_gate(): void
    {
        $writes = [];
        $repo = $this->recordingRepo(0, $writes);
        $created = false;
        $newUserStatus = null;

        $repo->findOrCreateByExternalId('oidc', 'ext-5', null, null, $created, 'disabled', $newUserStatus);

        $this->assertTrue($created);
        $this->assertSame('active', $newUserStatus);
        $this->assertStringNotContainsString('status', $writes[0][0]);
    }

    public function test_jit_first_user_claim_recheck_parks_when_server_filled_race(): void
    {
        // Review r1 #4: the empty-server probe said 0, but the locked re-check
        // inside the transaction sees a concurrent signup land first — the late
        // arrival must be demoted to the approval-gated path, never bootstrapped
        // active.
        $writes = [];
        $repo = $this->recordingRepo([0, 1], $writes);
        $created = false;
        $newUserStatus = null;

        $repo->findOrCreateByExternalId('oidc', 'ext-7', null, null, $created, 'approval', $newUserStatus);

        $this->assertTrue($created);
        $this->assertSame('pending', $newUserStatus);
        $this->assertStringStartsWith(
            'INSERT INTO users (id, username, email, display_name, provider, external_id, password_hash, status)',
            $writes[0][0],
        );
    }

    public function test_jit_first_user_claim_recheck_disabled_rolls_back_refusal(): void
    {
        // Same race under 'disabled': the locked re-check fires INSIDE the
        // opened transaction, so the refusal travels the rollback arm — the
        // exception propagates and zero writes ever commit.
        $writes = [];
        $counts = [0, 1];
        $countIndex = 0;

        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function ($sql, $params = null, $fetchmode = null) use (&$counts, &$countIndex, &$writes) {
                $trimmed = trim((string) $sql);

                if (stripos($trimmed, 'SELECT COUNT(*)') === 0) {
                    $answer = $counts[$countIndex] ?? end($counts);
                    $countIndex++;

                    return [['c' => $answer]];
                }

                if (stripos($trimmed, 'SELECT') === 0) {
                    return [];
                }

                $writes[] = [$trimmed, is_array($params) ? array_values($params) : null];

                return true;
            }
        );
        $db->expects($this->once())->method('beginTrans');
        $db->expects($this->once())->method('rollBackTrans');
        $db->expects($this->never())->method('commitTrans');

        $repo = new UserRepository($db);
        $created = false;
        $newUserStatus = null;

        try {
            $repo->findOrCreateByExternalId('oidc', 'ext-8', null, null, $created, 'disabled', $newUserStatus);
            $this->fail('Expected the disabled-mode refusal to propagate.');
        } catch (SignupDisabledException) {
            // Expected: refused after the locked re-check, via rollback.
        }

        $this->assertFalse($created);
        $this->assertNull($newUserStatus);
        $this->assertSame([], $writes);
    }

    public function test_jit_unknown_mode_fails_closed_to_pending(): void
    {
        $writes = [];
        $repo = $this->recordingRepo(1, $writes);
        $created = false;
        $newUserStatus = null;

        $repo->findOrCreateByExternalId('oidc', 'ext-6', null, null, $created, 'banana', $newUserStatus);

        $this->assertTrue($created);
        $this->assertSame('pending', $newUserStatus);
    }

    public function test_provider_jit_approval_mode_parks_pending_and_mints_nothing(): void
    {
        $seen = [];
        $repo = $this->createMock(UserRepository::class);
        $repo->method('findOrCreateByExternalId')->willReturnCallback(
            static function (
                string $provider,
                string $externalId,
                ?string $email = null,
                ?string $displayName = null,
                ?bool &$created = null,
                ?string $signupMode = null,
                ?string &$newUserStatus = null
            ) use (&$seen): string {
                $seen['mode'] = $signupMode;
                $created = true;
                $newUserStatus = 'pending';

                return 'user-ext-new';
            }
        );
        $repo->method('getStatus')->willReturn('pending');
        $repo->expects($this->never())->method('updateLastLogin');

        $jwt = $this->createMock(JwtHandler::class);
        $jwt->expects($this->never())->method('createAccessToken');
        $jwt->expects($this->never())->method('createRefreshToken');

        $profiles = $this->createMock(UserProfileManager::class);
        $profiles->expects($this->never())->method('create');

        $audit = $this->createMock(AuditLogger::class);
        $audit->expects($this->once())->method('logFailedAuth')
            ->with('account_pending', $this->callback(
                static fn (array $context): bool => ($context['username'] ?? null) === 'oidc:ext-123'
            ));

        $manager = $this->providerJitManager($repo, 'approval', $jwt, $audit, $profiles);

        try {
            $manager->loginWithProvider('oidc:ext-123', ['id_token' => 'x'], 'device-1');
            $this->fail('expected the pending JIT account to be refused a session');
        } catch (\InvalidArgumentException $e) {
            // The auth-04 mint-seam voice, reused verbatim for a pending JIT row.
            $this->assertSame('Account is not active', $e->getMessage());
        }

        $this->assertSame('approval', $seen['mode']);
    }

    public function test_provider_jit_disabled_mode_audits_and_propagates_the_refusal(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('findOrCreateByExternalId')
            ->willThrowException(new SignupDisabledException());
        $repo->expects($this->never())->method('getStatus');

        $jwt = $this->createMock(JwtHandler::class);
        $jwt->expects($this->never())->method('createAccessToken');

        $profiles = $this->createMock(UserProfileManager::class);
        $profiles->expects($this->never())->method('create');

        $audit = $this->createMock(AuditLogger::class);
        $audit->expects($this->once())->method('logFailedAuth')
            ->with('signups_disabled', $this->callback(
                static fn (array $context): bool => ($context['username'] ?? null) === 'oidc:ext-123'
            ));

        $manager = $this->providerJitManager($repo, 'disabled', $jwt, $audit, $profiles);

        $this->expectException(SignupDisabledException::class);
        $manager->loginWithProvider('oidc:ext-123', ['id_token' => 'x'], 'device-1');
    }

    public function test_provider_jit_open_mode_threads_mode_and_mints_session(): void
    {
        $seen = [];
        $repo = $this->createMock(UserRepository::class);
        $repo->method('findOrCreateByExternalId')->willReturnCallback(
            static function (
                string $provider,
                string $externalId,
                ?string $email = null,
                ?string $displayName = null,
                ?bool &$created = null,
                ?string $signupMode = null,
                ?string &$newUserStatus = null
            ) use (&$seen): string {
                $seen['mode'] = $signupMode;
                $created = true;
                $newUserStatus = 'active';

                return 'user-ext-new';
            }
        );
        $repo->method('getStatus')->willReturn('active');
        $repo->method('findById')->willReturn([
            'id' => 'user-ext-new',
            'username' => 'oidc:ext-123',
            'email' => 'ext@example.com',
            'display_name' => 'Ext',
            'is_admin' => 0,
            'password_hash' => null,
        ]);

        $profiles = $this->createMock(UserProfileManager::class);
        $profiles->expects($this->once())->method('create')
            ->with('user-ext-new', ['name' => AuthManager::FIRST_PROFILE_NAME]);

        $manager = $this->providerJitManager(
            $repo,
            'open',
            new JwtHandler('test-secret-key-12345-32bytes-min!!', 'HS256', 3600, 604800),
            $this->createMock(AuditLogger::class),
            $profiles
        );

        $result = $manager->loginWithProvider('oidc:ext-123', ['id_token' => 'x'], 'device-1');

        $this->assertSame('user-ext-new', $result['user']['id']);
        $this->assertSame('open', $seen['mode']);
    }
}
