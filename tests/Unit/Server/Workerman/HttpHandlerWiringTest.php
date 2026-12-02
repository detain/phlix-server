<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Workerman;

use Phlix\Auth\AuthManager;
use Phlix\Server\Core\Application;
use Phlix\Server\Http\Middleware\CorsManager;
use Phlix\Server\Http\Request as AppRequest;
use Phlix\Server\Http\RequestAuthenticator;
use Phlix\Server\WebPortal\Controllers\SharedUiController;
use Phlix\Server\Workerman\HttpHandler;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionNamedType;
use ReflectionParameter;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Request as WorkermanRequest;
use Workerman\Protocols\Http\Response as WorkermanResponse;

/**
 * Regression guard for the daemon (start.php) HTTP worker wiring.
 *
 * start.php is the Workerman daemon entry point. It is NOT exercised by the
 * unit-test suite (it boots Worker processes) and lives at the repo root,
 * outside the `src/` tree analysed by PHPStan in CI — so a type mismatch in
 * how it constructs {@see HttpHandler} slips past every existing gate and only
 * surfaces as a worker-startup TypeError in production.
 *
 * That is exactly what happened: start.php passed a raw {@see AuthManager} to
 * HttpHandler arg #2, which actually requires the shared
 * {@see RequestAuthenticator} collaborator — the pre-S171 CGI front controller
 * `public/index.php` (since deleted) wrapped the
 * AuthManager in one; start.php had drifted, and every HTTP worker died at boot.
 *
 * This test pins the contract start.php depends on:
 *  - HttpHandler's constructor arg #2 is typed `RequestAuthenticator`.
 *  - A RequestAuthenticator is constructible from an AuthManager.
 *  - The full HttpHandler wiring (the same `new HttpHandler(...)` call start.php
 *    makes) instantiates without a TypeError.
 */
final class HttpHandlerWiringTest extends TestCase
{
    /**
     * Pins HttpHandler's second constructor parameter to RequestAuthenticator.
     *
     * If someone changes the signature, this fails loudly here rather than at
     * daemon boot. start.php must pass a RequestAuthenticator, never the raw
     * AuthManager.
     */
    public function testHttpHandlerSecondConstructorArgIsRequestAuthenticator(): void
    {
        $ctor = (new \ReflectionClass(HttpHandler::class))->getConstructor();
        self::assertNotNull($ctor, 'HttpHandler must declare a constructor.');

        $params = $ctor->getParameters();
        self::assertArrayHasKey(1, $params, 'HttpHandler constructor must have a second parameter.');

        $second = $params[1];
        self::assertSame(
            RequestAuthenticator::class,
            $this->typeName($second),
            'HttpHandler arg #2 must be RequestAuthenticator — start.php wraps the AuthManager in one.',
        );
    }

    /**
     * A RequestAuthenticator must be constructible directly from an AuthManager,
     * exactly as start.php builds it (as the pre-S171 public/index.php did too).
     */
    public function testRequestAuthenticatorIsConstructibleFromAuthManager(): void
    {
        $ctor = (new \ReflectionClass(RequestAuthenticator::class))->getConstructor();
        self::assertNotNull($ctor, 'RequestAuthenticator must declare a constructor.');

        $params = $ctor->getParameters();
        self::assertArrayHasKey(0, $params, 'RequestAuthenticator constructor must accept an argument.');
        self::assertSame(
            AuthManager::class,
            $this->typeName($params[0]),
            'RequestAuthenticator arg #1 must be AuthManager.',
        );

        $authManager = $this->createMock(AuthManager::class);
        $authenticator = new RequestAuthenticator($authManager);
        self::assertInstanceOf(RequestAuthenticator::class, $authenticator);
    }

    /**
     * Builds the daemon HTTP worker wiring the way start.php's onWorkerStart
     * closure does — resolve an AuthManager, wrap it in a RequestAuthenticator,
     * and construct the HttpHandler — and asserts it instantiates WITHOUT a
     * TypeError. This is the assertion that would have caught the boot crash.
     */
    public function testDaemonHttpHandlerWiringInstantiatesWithoutTypeError(): void
    {
        $container = $this->createMock(ContainerInterface::class);
        $authManager = $this->createMock(AuthManager::class);
        $application = $this->createMock(Application::class);

        // Mirror start.php exactly: wrap the AuthManager, then new HttpHandler.
        $authenticator = new RequestAuthenticator($authManager);
        $handler = new HttpHandler($container, $authenticator, '/var/www/phlix/public', $application);

        self::assertInstanceOf(HttpHandler::class, $handler);
    }

    /**
     * Resolve the (non-nullable, single) type name of a reflection parameter.
     */
    private function typeName(ReflectionParameter $param): ?string
    {
        $type = $param->getType();

        return $type instanceof ReflectionNamedType ? $type->getName() : null;
    }

    /**
     * phlix-server-http-021: the CORS preflight exit (204, answered before any
     * dispatch) used to be the handler's one raw send without the
     * SecurityHeaders decoration every other exit ships. With an allowlisted
     * origin configured, an OPTIONS preflight now leaves through
     * $securityHeaders->decorate() first — pinned end-to-end here: the sent
     * 204 must carry X-Content-Type-Options. Red at parent (null header).
     */
    public function testTheCorsPreflightExitCarriesSecurityHeaders(): void
    {
        $previous = getenv(CorsManager::ENV_ALLOWED_ORIGINS);
        putenv(CorsManager::ENV_ALLOWED_ORIGINS . '=https://tv.example.com');

        try {
            $sent = [];
            $conn = $this->createMock(TcpConnection::class);
            $conn->bytesRead = 0;
            $conn->bytesWritten = 0;
            $conn->method('send')->willReturnCallback(
                static function (mixed $data) use (&$sent): bool {
                    $sent[] = $data;

                    return true;
                }
            );

            $handler = new HttpHandler(
                $this->createMock(ContainerInterface::class),
                new RequestAuthenticator($this->createMock(AuthManager::class)),
                '/var/www/phlix/public',
                $this->createMock(Application::class)
            );

            $wr = new WorkermanRequest(
                "OPTIONS /app HTTP/1.1\r\nHost: localhost\r\n"
                . "Origin: https://tv.example.com\r\nAccess-Control-Request-Method: POST\r\n\r\n"
            );
            $handler->__invoke($conn, $wr);

            self::assertCount(1, $sent, 'exactly the preflight reply may be sent');
            self::assertInstanceOf(WorkermanResponse::class, $sent[0]);
            self::assertSame(204, $sent[0]->getStatusCode());
            self::assertSame(
                'nosniff',
                (string) $sent[0]->getHeader('X-Content-Type-Options'),
                'the 204 preflight must ship the SecurityHeaders decoration'
            );
        } finally {
            if ($previous === false) {
                putenv(CorsManager::ENV_ALLOWED_ORIGINS);
            } else {
                putenv(CorsManager::ENV_ALLOWED_ORIGINS . '=' . $previous);
            }
        }
    }

    /**
     * phlix-server-http-031: dispatchSharedUi() constructed a fresh
     * SharedUiController per request; the controller is stateless (its
     * constructor holds only the public root), so it is now built once per
     * worker and memoised in the $sharedUi instance field — the same shape as
     * the fast-paths memo. Red at parent: the property does not exist
     * (ReflectionException).
     */
    public function testTheSharedUiControllerIsMemoisedPerHandler(): void
    {
        $handler = new HttpHandler(
            $this->createMock(ContainerInterface::class),
            new RequestAuthenticator($this->createMock(AuthManager::class)),
            '/var/www/phlix/public',
            $this->createMock(Application::class)
        );

        $dispatch = new \ReflectionMethod(HttpHandler::class, 'dispatch');
        $memo = new \ReflectionProperty(HttpHandler::class, 'sharedUi');

        $request = new AppRequest();
        $request->path = '/app';
        $request->query = [];
        $dispatch->invoke($handler, $request);
        $first = $memo->getValue($handler);
        self::assertInstanceOf(SharedUiController::class, $first);

        $again = new AppRequest();
        $again->path = '/app';
        $again->query = [];
        $dispatch->invoke($handler, $again);
        $second = $memo->getValue($handler);

        // The nonexistent public root answers 503 from shell() without ever
        // consulting the container — the memo identity below is what the
        // finding pins: one controller per worker, reused across dispatches.
        self::assertSame(spl_object_id($first), spl_object_id($second), 'second dispatch must reuse the memo');
    }
}
