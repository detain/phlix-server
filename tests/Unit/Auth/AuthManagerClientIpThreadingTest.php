<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Auth;

use InvalidArgumentException;
use Phlix\Auth\AuthManager;
use Phlix\Auth\JwtHandler;
use Phlix\Auth\RateLimitException;
use Phlix\Auth\UserRepository;
use Phlix\Common\Logger\AuditLogger;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Server\Http\Controllers\AuthController;
use Phlix\Server\Http\Request;
use Phlix\Shared\Events\Auth\UserLoggedIn;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Workerman\Protocols\Http\Request as WorkermanHttpRequest;

/**
 * S-server-auth-01 (phlix-server-auth-001 CRIT + 051 LOW) — the login paths
 * charge the TRUSTED client IP, never the stale $_SERVER['REMOTE_ADDR'].
 *
 * Under resident Workerman workers $_SERVER is frozen at the process's last
 * CGI-era value (typically 127.0.0.1), so pre-cure every client shared one
 * global throttle bucket, forensic IPs lied, and the UserLoggedIn event went
 * out empty. These pins prove the plumbing end-to-end:
 *
 *  1. a threaded clientIp is the key charged against the per-IP window (and
 *     the frozen 127.0.0.1 bucket stays untouched by threaded traffic);
 *  2. the HTTP boundary (AuthController::login) feeds login() the request's
 *     getTrustedClientIp() + User-Agent — a fromWorkerman-shaped request
 *     with a real peer IP must NEVER fall to 127.0.0.1;
 *  3. the dispatched UserLoggedIn carries the threaded IP + UA.
 *
 * Pre-cure conviction: with the threaded args ignored, the exhausted key is
 * 127.0.0.1 and leg 2/3 calls die on ArgumentCountError-free extra args —
 * the second threaded IP then draws the SAME poisoned bucket and trips the
 * ladder (test 1), the controller capture sees only 3 args (test 2), and the
 * event carries empty forensic fields (test 3).
 */
final class AuthManagerClientIpThreadingTest extends TestCase
{
    /** @var list<string> log files minted by silentLogger(), removed in tearDown(). */
    private array $mintedLogPaths = [];

    private ?string $savedRemoteAddr = null;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        AuthManager::resetRateLimitStore();
        $this->savedRemoteAddr = $_SERVER['REMOTE_ADDR'] ?? null;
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
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $this->mintedLogPaths = [];
    }

    private function silentLogger(): StructuredLogger
    {
        $path = sys_get_temp_dir() . '/phlix_ipthread_' . uniqid() . '.log';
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

    /** @param \Psr\EventDispatcher\EventDispatcherInterface|null $eventDispatcher */
    private function manager(UserRepository $repo, ?EventDispatcherInterface $eventDispatcher = null): AuthManager
    {
        return new AuthManager(
            $repo,
            new JwtHandler('test-secret-key-12345-32bytes-min!!', 'HS256', 3600, 604800),
            $this->createMock(AuditLogger::class),
            $this->silentLogger(),
            $eventDispatcher,
        );
    }

    /** A repository where NO identifier resolves (unknown-user branch). */
    private function missRepo(): UserRepository
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('getStatus')->willReturn('active'); // mint-seam status consult (S-server-auth-04)
        $repo->method('findByUsername')->willReturn(null);
        $repo->method('findByEmail')->willReturn(null);

        return $repo;
    }

    /**
     * Pin 1 — the CHARGED per-IP window key is the threaded clientIp, and the
     * frozen $_SERVER bucket stays isolated from threaded traffic.
     *
     * Every attempt uses a FRESH username so the SH-017 account window never
     * trips — only the IP window under test can.
     */
    public function test_threaded_client_ip_owns_the_bucket_not_the_stale_server(): void
    {
        // The resident-worker freeze this cure targets: every $_SERVER read
        // returns 127.0.0.1 regardless of who actually connected.
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $manager = $this->manager($this->missRepo());

        $threadedIp = '203.0.113.9';
        for ($i = 0; $i < 5; $i++) {
            try {
                $manager->login('ip-probe-a-' . $i, 'wrong', 'dev-1', $threadedIp);
                $this->fail('Expected InvalidArgumentException on attempt ' . ($i + 1));
            } catch (InvalidArgumentException $e) {
                $this->assertSame('Invalid username or password', $e->getMessage());
            }
        }

        // 6th attempt from the SAME threaded IP: the budget is spent.
        $this->expectException(RateLimitException::class);
        $manager->login('ip-probe-a-6', 'wrong', 'dev-1', $threadedIp);
    }

    public function test_two_threaded_ips_keep_separate_buckets_from_the_frozen_server(): void
    {
        // Pre-cure this is THE conviction: one frozen 127.0.0.1 bucket was
        // shared, so draining IP A locked out IP B and the legacy callers.
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';
        $manager = $this->manager($this->missRepo());

        $ipA = '203.0.113.9';
        for ($i = 0; $i < 5; $i++) {
            try {
                $manager->login('ip-probe-b-' . $i, 'wrong', 'dev-1', $ipA);
            } catch (InvalidArgumentException $e) {
                // expected charge
            }
        }

        // A DIFFERENT threaded IP still has a full budget (own bucket).
        try {
            $manager->login('ip-probe-other-1', 'wrong', 'dev-1', '198.51.100.7');
        } catch (RateLimitException $e) {
            $this->fail('A second threaded IP must not inherit the first IP\'s exhausted bucket');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Invalid username or password', $e->getMessage());
        }

        // The legacy 3-arg path reads the frozen $_SERVER — that bucket was
        // NEVER charged by the threaded traffic above and stays spendable.
        try {
            $manager->login('ip-probe-legacy-1', 'wrong', 'dev-1');
        } catch (RateLimitException $e) {
            $this->fail('Threaded logins must not charge the stale 127.0.0.1 bucket');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Invalid username or password', $e->getMessage());
        }
    }

    /**
     * Pin 2 — the HTTP boundary: a fromWorkerman-shaped request (real wire
     * bytes, peer IP set the same way fromWorkerman() assigns it from
     * $conn->getRemoteIp()) threads its TRUSTED client IP + User-Agent into
     * AuthManager::login(), never the frozen 127.0.0.1.
     */
    public function test_controller_login_threads_trusted_ip_and_user_agent(): void
    {
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

        $wire = "POST /api/v1/auth/login HTTP/1.1\r\n"
            . "Host: phlix.test\r\n"
            . "Content-Type: application/json\r\n"
            . "User-Agent: PhlixProbe/1.0\r\n"
            . "X-Device-Id: dev-9\r\n"
            . "\r\n"
            . '{"username":"alice","password":"pw123456"}';

        $request = Request::fromWorkerman(new WorkermanHttpRequest($wire));
        // Mirrors the fromWorkerman() peer line: remoteIp = $conn?->getRemoteIp().
        $request->remoteIp = '203.0.113.9';

        $authManager = $this->createMock(AuthManager::class);
        $captured = null;
        $authManager->expects($this->once())
            ->method('login')
            ->willReturnCallback(
                static function (...$args) use (&$captured): array {
                    $captured = $args;

                    return [
                        'access_token' => 'tok',
                        'token_type' => 'Bearer',
                        'expires_in' => 3600,
                        'user' => ['id' => 'user-1', 'username' => 'alice', 'email' => 'alice@example.com'],
                    ];
                }
            );

        $controller = new AuthController($authManager);
        $response = $controller->login($request, []);

        $this->assertSame(200, $response->statusCode);
        // Full-arity capture: pre-cure login() received only the first three
        // and the trusted IP / UA never reached the throttle + event layers.
        $this->assertSame(
            ['alice', 'pw123456', 'dev-9', '203.0.113.9', 'PhlixProbe/1.0'],
            $captured
        );
        $this->assertNotContains('127.0.0.1', $captured, 'Stale $_SERVER must never reach the charge key');
    }

    /**
     * Pin 3 — forensic fields: the dispatched UserLoggedIn event carries the
     * threaded IP + User-Agent (pre-cure both fields shipped empty).
     */
    public function test_user_logged_in_event_carries_threaded_ip_and_agent(): void
    {
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

        $repo = $this->createMock(UserRepository::class);
        $repo->method('getStatus')->willReturn('active'); // mint-seam status consult (S-server-auth-04)
        $repo->method('findByUsername')->willReturn(['id' => 'user-ev', 'status' => 'active']);
        $repo->method('verifyPassword')->willReturn(true);
        $repo->method('findById')->willReturn([
            'id' => 'user-ev',
            'username' => 'alice',
            'email' => 'alice@example.com',
            'display_name' => 'Alice',
            'is_admin' => 0,
            'password_hash' => 'xxx',
        ]);

        $dispatched = null;
        $eventDispatcher = $this->createMock(EventDispatcherInterface::class);
        $eventDispatcher->expects($this->once())
            ->method('dispatch')
            ->willReturnCallback(
                static function (object $event) use (&$dispatched): object {
                    $dispatched = $event;

                    return $event;
                }
            );

        $manager = $this->manager($repo, $eventDispatcher);
        $manager->login('alice', 'right-pass', 'dev-9', '203.0.113.9', 'PhlixProbe/1.0');

        $this->assertInstanceOf(UserLoggedIn::class, $dispatched);
        $this->assertSame('user-ev', $dispatched->userId);
        $this->assertSame('dev-9', $dispatched->sessionId);
        $this->assertSame('203.0.113.9', $dispatched->ipAddress);
        $this->assertSame('PhlixProbe/1.0', $dispatched->userAgent);
    }
}
