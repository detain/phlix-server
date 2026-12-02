<?php

/**
 * Phlix media server component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Workerman;

use Phlix\Auth\AuthManager;
use Phlix\Server\Core\Application;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\RequestAuthenticator;
use Phlix\Server\Http\Response;
use Phlix\Server\Workerman\HttpHandler;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * phlix-server-http-001 (CRITICAL): the page dispatcher used to serve four
 * raw byte-dispatch arms — `/books/{id}/cover` and `/books/{id}/download`
 * (BookController::getCover/downloadBook) plus
 * `/photo/photos/{id}/thumbnail` + `/photo/photos/{id}/full`
 * (PhotoController::getThumbnail/getFull) — for anonymous GETs that bypassed
 * the auth/CSRF chain gating the `/api/v1` spellings. The download arm was
 * the sharpest: its controller's serve-time cap no-ops without a userId, so
 * an anonymous page hit collected the FULL book file bytes ungated. The
 * router already serves the gated API paths, so all four arms are DELETED
 * (the plan-recorded default posture): these paths now fall through to
 * ErrorPages::notFound() like every other unrouted page path.
 *
 * The container mock THROWS on any get(): pre-fix, the four paths asked the
 * container for their controller and the pin convicts with a RuntimeException
 * (red at parent). Post-fix they 404 from the page dispatcher without ever
 * consulting it. The `/books/{id}/read` and `/photo/albums` SPA redirect
 * arms legitimately survive the deletion and are pinned below.
 */
final class HttpHandlerAnonPageDispatchPinTest extends TestCase
{
    private function makeHandler(): HttpHandler
    {
        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')
            ->willReturnCallback(
                /** @param class-string $id */
                static function (string $id): object {
                    throw new RuntimeException('unexpected container get: ' . $id);
                }
            );

        return new HttpHandler(
            $container,
            new RequestAuthenticator($this->createMock(AuthManager::class)),
            sys_get_temp_dir(),
            $this->createMock(Application::class),
            null,
        );
    }

    private function dispatchPath(string $path): Response
    {
        $request = new Request();
        $request->path = $path;
        $request->query = [];

        $m = new \ReflectionMethod(HttpHandler::class, 'dispatch');
        $result = $m->invoke($this->makeHandler(), $request);
        self::assertInstanceOf(Response::class, $result);

        return $result;
    }

    public function testBookCoverPath404sFromThePageDispatcher(): void
    {
        // Pre-fix the same dispatch asked the container for BookController —
        // the throwing mock above convicts that leg (red at parent).
        $response = $this->dispatchPath('/books/42/cover');

        self::assertSame(404, $response->statusCode);
        self::assertStringContainsString('Page not found', $response->body);
    }

    public function testPhotoThumbnailPath404sFromThePageDispatcher(): void
    {
        $response = $this->dispatchPath('/photo/photos/7/thumbnail');

        self::assertSame(404, $response->statusCode);
        self::assertStringContainsString('Page not found', $response->body);
    }

    public function testPhotoFullPath404sFromThePageDispatcher(): void
    {
        $response = $this->dispatchPath('/photo/photos/7/full');

        self::assertSame(404, $response->statusCode);
        self::assertStringContainsString('Page not found', $response->body);
    }

    public function testBookDownloadPath404sFromThePageDispatcher(): void
    {
        // Pre-fix the same dispatch asked the container for BookController
        // and streamed the FULL book file to the anonymous caller (the
        // controller's serve-time cap no-ops without a userId) — the
        // throwing mock above convicts that leg (red at parent). The gated
        // /api/v1/books/{id}/download route remains the served surface.
        $response = $this->dispatchPath('/books/42/download');

        self::assertSame(404, $response->statusCode);
        self::assertStringContainsString('Page not found', $response->body);
    }

    public function testBookReadRedirectArmSurvives(): void
    {
        // The SPA redirect arms around the deleted byte-dispatch must not be
        // collateral of the deletion.
        $response = $this->dispatchPath('/books/42/read');

        self::assertSame(302, $response->statusCode);
        self::assertSame('/app/books/42/read', $response->headers['Location']);
    }

    public function testPhotoAlbumsRedirectArmSurvives(): void
    {
        $response = $this->dispatchPath('/photo/albums');

        self::assertSame(302, $response->statusCode);
        self::assertSame('/app/photo/albums', $response->headers['Location']);
    }
}
