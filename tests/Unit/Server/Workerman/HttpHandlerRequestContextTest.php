<?php

/**
 * Phlix media server component: Workerman — per-request identity in context.
 *
 * once-012's boundary proof: HttpHandler publishes the ONE minted request uid
 * into the coroutine context before dispatch (so every logger record inside
 * the request shares it), carries no identity for unauthenticated requests,
 * and clears both keys in the `finally` — a keep-alive sibling on the same
 * worker must never inherit a finished request's id (the event loop outside a
 * coroutine makes Context process-global between requests).
 *
 * Harness borrowed from HttpHandlerDirectCancelHookTest: the same container
 * mock + RequestAuthenticator over a mocked AuthManager — an unauthenticated
 * bare GET is exactly the real boundary shape.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Workerman;

use Phlix\Auth\AuthManager;
use Phlix\Media\Transcoding\SegmentProcessRegistry;
use Phlix\Server\Core\Application;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Server\Http\RequestAuthenticator;
use Phlix\Server\Http\RequestContext;
use Phlix\Server\Http\Response;
use Phlix\Server\Workerman\HttpHandler;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use support\Context;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Request as WorkermanRequest;

final class HttpHandlerRequestContextTest extends TestCase
{
    #[\Override]
    protected function tearDown(): void
    {
        Context::set(StructuredLogger::CONTEXT_REQUEST_ID, null);
        Context::set(StructuredLogger::CONTEXT_USER_ID, null);
        RequestContext::clearCancelGroup();
        parent::tearDown();
    }

    /**
     * @param array<int, int> $signalled
     */
    private function makeRegistry(array &$signalled): SegmentProcessRegistry
    {
        $signalled = [];
        $registry = new SegmentProcessRegistry(
            null,
            static function (int $pid, int $signal) use (&$signalled): void {
                $signalled[] = $pid;
            },
            static fn (int $pid): bool => false,
            0.01,
            static function (string $tmp): void {
                // no-op temp cleaner (never touch the filesystem in tests)
            },
        );
        $registry->setGroupMembersProbe(static fn (array $leaders): array => []);

        return $registry;
    }

    private function makeHandler(SegmentProcessRegistry $registry, ?Application $application = null): HttpHandler
    {
        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->willReturnCallback(
            static function (string $id) use ($registry): mixed {
                if ($id === SegmentProcessRegistry::class) {
                    return $registry;
                }
                throw new \RuntimeException('unexpected container get: ' . $id);
            }
        );
        $container->method('has')->willReturn(true);

        $authenticator = new RequestAuthenticator($this->createMock(AuthManager::class));

        return new HttpHandler(
            $container,
            $authenticator,
            '/nonexistent/public',
            $application ?? $this->createMock(Application::class),
            null,
        );
    }

    private function makeConnection(): TcpConnection
    {
        $conn = $this->createMock(TcpConnection::class);
        $conn->bytesRead = 0;
        $conn->bytesWritten = 0;

        return $conn;
    }

    public function test_request_identity_published_at_boundary_and_cleared_in_finally(): void
    {
        $signalled = [];
        $registry = $this->makeRegistry($signalled);

        $captured = ['rid' => 'UNSET', 'uid' => 'UNSET'];
        $application = $this->createMock(Application::class);
        $application->method('dispatch')->willReturnCallback(
            function ($request) use (&$captured): Response {
                $rid = Context::get(StructuredLogger::CONTEXT_REQUEST_ID);
                $uid = Context::get(StructuredLogger::CONTEXT_USER_ID);
                $captured = ['rid' => is_string($rid) ? $rid : null, 'uid' => is_string($uid) ? $uid : null];

                return (new Response())->status(200)->json(['ok' => true]);
            }
        );

        $conn = $this->makeConnection();
        $handler = $this->makeHandler($registry, $application);

        // Keep-alive residue: a stale id in the process-global context must be
        // REPLACED by the new request's boundary publish, never inherited.
        Context::set(StructuredLogger::CONTEXT_REQUEST_ID, 'stale-residue');

        $wr = new WorkermanRequest("GET /hls/job/seg-correlation.ts HTTP/1.1\r\nHost: localhost\r\n\r\n");
        $handler->__invoke($conn, $wr);

        $this->assertIsString($captured['rid'], 'the request id must be published BEFORE dispatch');
        $this->assertNotSame('stale-residue', $captured['rid'], 'a keep-alive sibling never inherits the previous id');
        $this->assertSame(1, preg_match('/^[0-9a-f]{16}$/', (string) $captured['rid']), 'uid shape: 16 hex from the CSPRNG mint');
        $this->assertNull($captured['uid'], 'an unauthenticated request publishes no user id');

        $this->assertNull(
            Context::get(StructuredLogger::CONTEXT_REQUEST_ID),
            'the finally must clear the published request id',
        );
        $this->assertNull(
            Context::get(StructuredLogger::CONTEXT_USER_ID),
            'the finally must clear any published user id',
        );
    }

    public function test_repeated_invocations_mint_distinct_context_ids(): void
    {
        $signalled = [];
        $registry = $this->makeRegistry($signalled);

        $seen = [];
        $application = $this->createMock(Application::class);
        $application->method('dispatch')->willReturnCallback(
            function ($request) use (&$seen): Response {
                $seen[] = Context::get(StructuredLogger::CONTEXT_REQUEST_ID);

                return (new Response())->status(200)->json(['ok' => true]);
            }
        );

        $conn = $this->makeConnection();
        $handler = $this->makeHandler($registry, $application);

        $handler->__invoke($conn, new WorkermanRequest("GET /hls/job/seg-a.ts HTTP/1.1\r\nHost: localhost\r\n\r\n"));
        $handler->__invoke($conn, new WorkermanRequest("GET /hls/job/seg-b.ts HTTP/1.1\r\nHost: localhost\r\n\r\n"));

        $this->assertCount(2, $seen);
        $this->assertIsString($seen[0]);
        $this->assertIsString($seen[1]);
        $this->assertNotSame($seen[0], $seen[1], 'each request re-mints its own id (no residue, no sharing)');
    }
}
