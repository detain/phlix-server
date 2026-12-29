<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Http\Controllers;

use Phlix\Admin\SettingsRepository;
use Phlix\Auth\AccountInactiveException;
use Phlix\Auth\AuthManager;
use Phlix\Auth\AuthMethodDisabledException;
use Phlix\Auth\AuthMethodPolicy;
use Phlix\Auth\AuthProviderBootstrapper;
use Phlix\Auth\AuthProviderRegistry;
use Phlix\Auth\JwtHandler;
use Phlix\Auth\PasswordChangeRequiredException;
use Phlix\Auth\ProviderManager;
use Phlix\Auth\RateLimitException;
use Phlix\Auth\UserIdentityRepository;
use Phlix\Auth\UserRepository;
use Phlix\Auth\WebAuthn\WebAuthnCredentialRepository;
use Phlix\Common\Logger\AuditLogger;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Server\Http\Controllers\AuthController;
use Phlix\Server\Http\Request;
use Phlix\Shared\Auth\AuthResult;
use Phlix\Shared\Auth\ProviderInterface;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;
use Workerman\Protocols\Http\Request as WorkermanHttpRequest;

/**
 * S-server-http-02 (phlix-server-http-002 HIGH) — under a simulated resident
 * Workerman worker (frozen $_SERVER['REMOTE_ADDR'] = '127.0.0.1') every login
 * surface must key its throttle bucket AND its failed-auth audit row on the
 * per-client TRUSTED IP, never the frozen loopback.
 *
 * S-server-auth-01 shipped the threading (login()/loginWithProvider() accept
 * the boundary-resolved IP + User-Agent) and pinned the charge key with a
 * mocked AuthManager. This file is the boundary-and-forensics half the finding
 * still demanded:
 *
 *  1. through the REAL controller over real wire bytes, two distinct clients
 *     get two distinct fallback-store windows (the plan's "two rows" pin) and
 *     a constant '127.0.0.1' key can never be produced by the login path;
 *  2. every login-path logFailedAuth arm (auth_method_disabled, unknown user,
 *     bad password, inactive account, change-password hold, provider failure,
 *     provider hold) carries 'ip_address' equal to the SAME trusted IP the
 *     throttle was charged on — an audit line without it is dead forensics.
 *
 * Pre-cure conviction: before the S-server-http-02 audit addition the captured
 * context has no 'ip_address' key at all, so leg 1 (per-row equality) and
 * tests 2-7 are red at the parent; the strip-mutation of any single site
 * reddens exactly its own arm test.
 */
final class AuthControllerLoginIpTest extends TestCase
{
    private const FROZEN_LOOPBACK = '127.0.0.1';

    /** @var list<array{reason:string, context:array<string,mixed>}> */
    private array $auditRows = [];

    /** @var list<string> log files minted by silentLogger(), removed in tearDown(). */
    private array $mintedLogPaths = [];

    private ?string $savedRemoteAddr = null;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        AuthManager::resetRateLimitStore();
        $this->auditRows = [];
        $this->savedRemoteAddr = $_SERVER['REMOTE_ADDR'] ?? null;
        // Simulate the resident-worker freeze this finding targets: every
        // legacy $_SERVER read inside the process now returns loopback.
        $_SERVER['REMOTE_ADDR'] = self::FROZEN_LOOPBACK;
    }

    #[\Override]
    protected function tearDown(): void
    {
        parent::tearDown();
        AuthManager::resetRateLimitStore();
        if ($this->savedRemoteAddr === null) {
            unset($_SERVER['REMOTE_ADDR']);
        } else {
            $_SERVER['REMOTE_ADDR'] = $this->savedRemoteAddr;
        }
        foreach ($this->mintedLogPaths as $path) {
            // S457 precedent: Monolog opens streams lazily — unlink only real files.
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $this->mintedLogPaths = [];
    }

    private function silentLogger(): StructuredLogger
    {
        $path = sys_get_temp_dir() . '/phlix_http02_' . uniqid('', true) . '.log';
        $this->mintedLogPaths[] = $path;

        return new StructuredLogger('test', [
            'handlers' => [
                'stream' => ['type' => 'stream', 'path' => $path, 'level' => 'debug'],
            ],
        ]);
    }

    /**
     * Audit double that records every (reason, context) pair the login paths
     * emit, so the forensics pins read the REAL calls instead of re-implementing.
     */
    private function capturingAudit(): AuditLogger
    {
        $audit = $this->createMock(AuditLogger::class);
        $audit->method('logFailedAuth')
            ->willReturnCallback(function (string $reason, array $context): void {
                $this->auditRows[] = ['reason' => $reason, 'context' => $context];
            });

        return $audit;
    }

    /**
     * @param array<string, mixed> $overrides server_settings rows for the real policy.
     */
    private function policy(array $overrides): AuthMethodPolicy
    {
        $settings = $this->createMock(SettingsRepository::class);
        $settings->method('getAllOverrides')->willReturn($overrides);
        $settings->method('getDefault')->willReturnCallback(
            static fn (string $key): mixed => match ($key) {
                'auth.password.enabled', 'auth.webauthn.enabled' => true,
                default => false,
            },
        );

        $waDb = $this->createMock(Connection::class);
        $waDb->method('query')->willReturn([]);

        return new AuthMethodPolicy(
            $settings,
            $this->createMock(UserRepository::class),
            new WebAuthnCredentialRepository($waDb),
            $this->createMock(UserIdentityRepository::class),
            $this->createMock(AuthProviderBootstrapper::class),
        );
    }

    private function manager(
        UserRepository $repo,
        ?AuthMethodPolicy $authPolicy = null,
        ?ProviderManager $providerManager = null
    ): AuthManager {
        return new AuthManager(
            $repo,
            new JwtHandler('test-secret-key-12345-32bytes-min!!', 'HS256', 3600, 604800),
            $this->capturingAudit(),
            $this->silentLogger(),
            authPolicy: $authPolicy,
            providerManager: $providerManager,
        );
    }

    /** A repository where NO identifier resolves (unknown-user branch). */
    private function missRepo(): UserRepository
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('findByUsername')->willReturn(null);
        $repo->method('findByEmail')->willReturn(null);

        return $repo;
    }

    /**
     * Real wire bytes through the fromWorkerman boundary; $peerIp mirrors the
     * per-connection peer line (remoteIp = $conn?->getRemoteIp()).
     */
    private function loginRequest(string $username, string $peerIp, string $deviceId = 'dev-9'): Request
    {
        $wire = "POST /api/v1/auth/login HTTP/1.1\r\n"
            . "Host: phlix.test\r\n"
            . "Content-Type: application/json\r\n"
            . "User-Agent: PhlixProbe/1.0\r\n"
            . "X-Device-Id: {$deviceId}\r\n"
            . "\r\n"
            . '{"username":"' . $username . '","password":"pw123456"}';

        $request = Request::fromWorkerman(new WorkermanHttpRequest($wire));
        $request->remoteIp = $peerIp;

        return $request;
    }

    /** @return array<string, array{attempts:int, reset_at:int}> */
    private function fallbackStore(): array
    {
        $prop = (new \ReflectionClass(AuthManager::class))->getProperty('rateLimitStore');

        /** @var array<string, array{attempts:int, reset_at:int}> $store */
        $store = $prop->getValue(null);

        return $store;
    }

    /**
     * Leg 2 helper: one failed-auth audit row on the given trusted IP, with the
     * username/device identity it was earned by.
     *
     * @param array{reason:string, context:array<string,mixed>} $row
     */
    private function assertRowCarriesTrustedIp(array $row, string $reason, string $ip, string $username): void
    {
        $this->assertSame($reason, $row['reason']);
        $this->assertArrayHasKey(
            'ip_address',
            $row['context'],
            "Failed-auth audit row '{$reason}' carries no client IP — dead forensics under resident workers"
        );
        $this->assertSame($ip, $row['context']['ip_address']);
        $this->assertSame($username, $row['context']['username'] ?? null);
        $this->assertNotSame(self::FROZEN_LOOPBACK, $row['context']['ip_address']);
    }

    /**
     * Pin 1 — the plan's two-distinct-client resident-worker pin through the
     * REAL controller + REAL AuthManager: the throttle key equals the request's
     * trusted client IP (two windows, per-client budgets), the frozen loopback
     * is never charged, and every failed-auth audit row carries the same IP.
     */
    public function test_two_clients_get_distinct_buckets_and_audits_never_the_frozen_loopback(): void
    {
        $ipA = '203.0.113.9';
        $ipB = '198.51.100.7';

        $controller = new AuthController($this->manager($this->missRepo()));

        // Drain client A's 5-attempt budget through the HTTP boundary.
        for ($i = 0; $i < 5; $i++) {
            $response = $controller->login($this->loginRequest('http02-a-' . $i, $ipA), []);
            $this->assertSame(401, $response->statusCode, 'Attempt ' . ($i + 1) . ' must answer the 401 arm');
            $decoded = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame('Invalid username or password', $decoded['error']);
            $this->assertSame('auth.invalid_credentials', $decoded['code']);
        }

        // The 6th from A trips its OWN exhausted window (central 429 mapping;
        // the controller deliberately lets RateLimitException propagate).
        $tripped = false;
        try {
            $controller->login($this->loginRequest('http02-a-5', $ipA), []);
        } catch (RateLimitException $e) {
            $tripped = true;
            $this->assertSame(0, $e->remaining);
        }
        $this->assertTrue($tripped, 'Exhausted client A must trip the throttle on its own key');

        // Pre-cure THIS is the conviction: with a single frozen 127.0.0.1 bucket
        // client B inherited A's spent budget and got 429'd without ever probing.
        $response = $controller->login($this->loginRequest('http02-b-0', $ipB), []);
        $this->assertSame(401, $response->statusCode, 'Client B must keep its own full budget');

        // Store forensics: the produced window keys are the two client IPs and
        // never the frozen constant; client windows carry the real charges.
        $store = $this->fallbackStore();
        $this->assertArrayHasKey($ipA, $store, 'Client A window must be keyed on its trusted IP');
        $this->assertArrayHasKey($ipB, $store, 'Client B window must be keyed on its trusted IP');
        $this->assertSame(5, $store[$ipA]['attempts']);
        $this->assertSame(1, $store[$ipB]['attempts']);
        $this->assertFalse(
            in_array(self::FROZEN_LOOPBACK, array_keys($store), true),
            'The login path must never produce a frozen-loopback window key'
        );

        // Audit forensics: 6 rows (the tripped 6th never reaches the audit —
        // checkRateLimit throws first), each carrying the CALLING client's IP.
        $this->assertCount(6, $this->auditRows);
        foreach (array_slice($this->auditRows, 0, 5) as $index => $row) {
            $this->assertRowCarriesTrustedIp($row, 'invalid_credentials', $ipA, 'http02-a-' . $index);
            $this->assertSame('dev-9', $row['context']['device_id'] ?? null);
        }
        $this->assertRowCarriesTrustedIp($this->auditRows[5], 'invalid_credentials', $ipB, 'http02-b-0');
    }

    /**
     * Pin 2 — bad-password arm: the audit row earned by a real user lookup
     * still keys forensics on the threaded trusted IP.
     */
    public function test_bad_password_arm_audit_carries_trusted_ip(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('findByUsername')->willReturn(['id' => 'u-bp', 'status' => 'active']);
        $repo->method('verifyPassword')->willReturn(false);

        $ip = '203.0.113.11';
        try {
            $this->manager($repo)->login('bob', 'wrong-pass', 'dev-b', $ip, 'PhlixProbe/1.0');
            $this->fail('Expected InvalidArgumentException on a bad password');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('Invalid username or password', $e->getMessage());
        }

        $this->assertCount(1, $this->auditRows);
        $this->assertRowCarriesTrustedIp($this->auditRows[0], 'invalid_credentials', $ip, 'bob');
        $this->assertSame('dev-b', $this->auditRows[0]['context']['device_id'] ?? null);
        $this->assertArrayHasKey($ip, $this->fallbackStore());
    }

    /**
     * Pin 3 — inactive-account arm (no attempt charge, audit only): the 403
     * forensics row still names the real client.
     */
    public function test_inactive_account_arm_audit_carries_trusted_ip(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('findByUsername')->willReturn(['id' => 'u-pend', 'status' => 'pending']);
        $repo->method('verifyPassword')->willReturn(true);

        $ip = '203.0.113.12';
        $this->expectException(AccountInactiveException::class);
        try {
            $this->manager($repo)->login('pat', 'right-pass', 'dev-p', $ip, 'PhlixProbe/1.0');
        } finally {
            $this->assertCount(1, $this->auditRows);
            $this->assertRowCarriesTrustedIp($this->auditRows[0], 'account_pending', $ip, 'pat');
        }
    }

    /**
     * Pin 4 — must_change_password hold arm: same audit keying on the 403 path.
     */
    public function test_password_change_hold_arm_audit_carries_trusted_ip(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('findByUsername')->willReturn(['id' => 'u-hold', 'status' => 'active']);
        $repo->method('verifyPassword')->willReturn(true);
        $repo->method('mustChangePassword')->willReturnCallback(
            static fn (string $userId): bool => $userId === 'u-hold'
        );

        $ip = '203.0.113.13';
        $this->expectException(PasswordChangeRequiredException::class);
        try {
            $this->manager($repo)->login('holden', 'right-pass', 'dev-h', $ip, 'PhlixProbe/1.0');
        } finally {
            $this->assertCount(1, $this->auditRows);
            $this->assertRowCarriesTrustedIp($this->auditRows[0], 'password_change_required', $ip, 'holden');
        }
    }

    /**
     * Pin 5 — F7 auth_method_disabled arm: the pre-lookup rejection carries
     * the trusted IP too (it shares the 401 family and charges the budget).
     */
    public function test_auth_method_disabled_arm_audit_carries_trusted_ip(): void
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->expects($this->never())->method('findByUsername');

        $ip = '203.0.113.14';
        $manager = $this->manager($repo, $this->policy(['auth.password.enabled' => false]));
        try {
            $manager->login('nina', 'whatever123', 'dev-n', $ip, 'PhlixProbe/1.0');
            $this->fail('Expected AuthMethodDisabledException with password sign-in off');
        } catch (AuthMethodDisabledException) {
            // expected
        }

        $this->assertCount(1, $this->auditRows);
        $this->assertRowCarriesTrustedIp($this->auditRows[0], 'auth_method_disabled', $ip, 'nina');
        $this->assertArrayHasKey($ip, $this->fallbackStore(), 'Disabled-surface probing still charges its IP');
    }

    /**
     * A real ProviderManager (final, cannot be mocked) holding a stub 'ldap'
     * provider that returns the given result (AuthProviderRateLimitTest idiom).
     */
    private function providerManagerReturning(AuthResult $result): ProviderManager
    {
        $registry = new AuthProviderRegistry();
        $provider = $this->createMock(ProviderInterface::class);
        $provider->method('name')->willReturn('ldap');
        $provider->method('authenticate')->willReturn($result);
        $registry->registerProvider($provider);

        return new ProviderManager($registry, $this->createMock(UserRepository::class));
    }

    /**
     * Pin 6 — provider failure arm: the `ldap:` surface shares the law —
     * audit row keys the per-client trusted IP and charges its own window.
     */
    public function test_provider_failure_arm_audit_carries_trusted_ip(): void
    {
        $providerManager = $this->providerManagerReturning(
            new AuthResult(success: false, error: 'invalid_credentials')
        );

        $ip = '203.0.113.16';
        $manager = $this->manager($this->missRepo(), null, $providerManager);
        try {
            $manager->loginWithProvider(
                'ldap:carol',
                ['username' => 'carol', 'password' => 'nope'],
                'dev-c',
                $ip,
                'PhlixProbe/1.0'
            );
            $this->fail('Expected InvalidArgumentException on provider rejection');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('invalid_credentials', $e->getMessage());
        }

        $this->assertCount(1, $this->auditRows);
        $this->assertRowCarriesTrustedIp($this->auditRows[0], 'invalid_credentials', $ip, 'ldap:carol');
        $this->assertArrayHasKey($ip, $this->fallbackStore());
    }

    /**
     * Pin 7 — provider-then-hold arm: an external account with the
     * must_change_password hold audits its real client, not the frozen peer.
     */
    public function test_provider_password_change_hold_arm_audit_carries_trusted_ip(): void
    {
        $providerManager = $this->providerManagerReturning(
            new AuthResult(success: true, userId: 'user-p')
        );

        $repo = $this->createMock(UserRepository::class);
        $repo->method('mustChangePassword')->willReturnCallback(
            static fn (string $userId): bool => $userId === 'user-p'
        );

        $ip = '203.0.113.18';
        $manager = new AuthManager(
            $repo,
            new JwtHandler('test-secret-key-12345-32bytes-min!!', 'HS256', 3600, 604800),
            $this->capturingAudit(),
            $this->silentLogger(),
            providerManager: $providerManager,
        );
        $this->expectException(PasswordChangeRequiredException::class);
        try {
            $manager->loginWithProvider(
                'ldap:dave',
                ['username' => 'dave', 'password' => 'right-pass'],
                'dev-d',
                $ip,
                'PhlixProbe/1.0'
            );
        } finally {
            $this->assertCount(1, $this->auditRows);
            $this->assertRowCarriesTrustedIp($this->auditRows[0], 'password_change_required', $ip, 'ldap:dave');
        }
    }
}
