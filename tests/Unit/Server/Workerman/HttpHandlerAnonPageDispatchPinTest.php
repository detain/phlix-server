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
use Phlix\Server\Http\Controllers\BookController;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\RequestAuthenticator;
use Phlix\Server\Http\Response;
use Phlix\Server\Workerman\HttpHandler;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;

/**
 * phlix-server-http-001 (CRITICAL): the page dispatcher used to serve three
 * raw byte-dispatch arms — `/books/{id}/cover` (BookController::getCover) and
 * `/photo/photos/{id}/thumbnail` + `/photo/photos/{id}/full`
 * (PhotoController::getThumbnail/getFull) — for anonymous GETs that bypassed
 * the auth/CSRF chain gating the `/api/v1` spellings. The router already
 * serves the gated API paths, so the arms are DELETED (the plan-recorded
 * default posture): these paths now fall through to ErrorPages::notFound()
 * like every other unrouted page path.
 *
 * The container mock THROWS on any get(): pre-fix, the three paths asked the
 * container for their controller and the pin convicts with a RuntimeException
 * (red at parent). Post-fix they 404 from the page dispatcher without ever
 * consulting it. The `/books/{id}/download` arm is outside part-1's deletion
 * enumeration (kept), so a survival guard pins it serves through
 * BookController::downloadBook exactly once.
 */
final class HttpHandlerAnonPageDispatchPinTest extends TestCase
{
    private function makeHandler(?BookController $book = null): HttpHandler
    {
        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')
            ->willReturnCallback(
                /** @param class-string $id */
                static function (string $id) use ($book): object {
                    if ($book !== null && $id === BookController::class) {
                        return $book;
                    }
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

    private function dispatchPath(string $path, ?BookController $book = null): Response
    {
        $request = new Request();
        $request->path = $path;
        $request->query = [];

        $m = new \ReflectionMethod(HttpHandler::class, 'dispatch');
        $result = $m->invoke($this->makeHandler($book), $request);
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

    public function testBookDownloadArmStillServesThroughTheController(): void
    {
        // Over-deletion guard: the download arm stayed (outside part-1's
        // enumerated cover/thumbnail/full set) and still routes once through
        // BookController::downloadBook with the id parameter.
        $sentinel = (new Response())->status(206);

        $book = $this->createMock(BookController::class);
        $book->expects(self::once())
            ->method('downloadBook')
            ->with(
                self::anything(),
                self::callback(static fn(array $params): bool => $params === ['id' => '42'])
            )
            ->willReturn($sentinel);

        $response = $this->dispatchPath('/books/42/download', $book);

        self::assertSame(spl_object_id($sentinel), spl_object_id($response));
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
