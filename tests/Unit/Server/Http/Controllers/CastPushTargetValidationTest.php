<?php

/**
 * Phlix media server component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Http\Controllers;

use Phlix\Auth\SignedUrl;
use Phlix\Chromecast\CastManager;
use Phlix\Chromecast\CastSession;
use Phlix\Dlna\PlayToManager;
use Phlix\Dlna\PlayToSession;
use Phlix\Common\Net\CastStreamTargetGuard;
use Phlix\Roku\RokuManager;
use Phlix\Roku\RokuSession;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Server\Http\Controllers\Chromecast\ChromecastController;
use Phlix\Server\Http\Controllers\Dlna\RendererListController;
use Phlix\Server\Http\Controllers\Roku\RokuController;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\Response;
use PHPUnit\Framework\TestCase;

/**
 * [S-devices-04] Device-008 push-rail law, asserted at the controller seam:
 * a caller-chosen absolute URL (http://evil.example/x and friends) is
 * refused with the half-envelope {error} BEFORE any manager (and therefore
 * any device, any SOAP SetAVTransportURI, any Roku/Cast ECU command) sees
 * the request, while a genuinely minted stream URL on the request's own
 * authority flows through verbatim. [r1] Minted bytes republished under a
 * foreign authority are in the refused class too — the signature never
 * covered the host, so the header/name must match this server.
 *
 * Handlers are called DIRECTLY (the router-level suites already pin rails,
 * middleware, and envelopes) so the exact manager doubles can prove the
 * "never reached the device" half of the finding.
 */
final class CastPushTargetValidationTest extends TestCase
{
    private const USER = 'user-1';
    private const AUTHORITY = '192.0.2.5:8096';

    private function request(string $path, array $body): Request
    {
        $request = new Request();
        $request->method = 'POST';
        $request->path = $path;
        $request->remoteIp = '127.0.0.1';
        $request->body = $body;
        $request->userId = self::USER;
        // [r1] The push arrives ON the authority the minted fixtures name —
        // the controller threads this Host header into the guard, so the
        // accept legs carry an own authority exactly like production.
        $request->headers = ['HOST' => self::AUTHORITY];

        return $request;
    }

    private function minted(string $path = '/hls/job-9/master.m3u8'): string
    {
        return 'http://' . self::AUTHORITY . SignedUrl::fromEnv()->mint($path);
    }

    private function jsonOf(Response $response): mixed
    {
        return json_decode($response->body, true);
    }

    public function test_play_to_refuses_a_caller_chosen_url_before_the_manager_runs(): void
    {
        $manager = $this->createMock(PlayToManager::class);
        $manager->expects(self::never())->method('startSession');
        $controller = new RendererListController($manager);

        $response = $controller->playTo(
            $this->request('/api/v1/dlna/renderers/r-1/play', [
                'media_item_id' => 'item-9',
                'uri' => 'http://evil.example/x',
            ]),
            ['id' => 'r-1']
        );

        self::assertSame(400, $response->statusCode);
        self::assertSame(['error' => CastStreamTargetGuard::REFUSAL_MEDIA], $this->jsonOf($response));
    }

    public function test_play_to_refuses_authentic_mint_bytes_republished_under_a_foreign_authority(): void
    {
        // [r1] CONVICTION: the exp/sig pair verifies against the real key on
        // a real stream path — pre-cure this exact string was pushable. The
        // mint proves the server signed the bytes, never that it serves them
        // at the host the URL names.
        $manager = $this->createMock(PlayToManager::class);
        $manager->expects(self::never())->method('startSession');
        $controller = new RendererListController($manager);

        $response = $controller->playTo(
            $this->request('/api/v1/dlna/renderers/r-1/play', [
                'media_item_id' => 'item-9',
                'uri' => 'http://evil.example' . SignedUrl::fromEnv()->mint('/hls/job-9/master.m3u8'),
            ]),
            ['id' => 'r-1']
        );

        self::assertSame(400, $response->statusCode);
        self::assertSame(['error' => CastStreamTargetGuard::REFUSAL_MEDIA], $this->jsonOf($response));
    }

    public function test_play_to_accepts_a_server_minted_stream_url_verbatim(): void
    {
        $uri = $this->minted();
        $session = $this->createMock(PlayToSession::class);
        $manager = $this->createMock(PlayToManager::class);
        $manager->expects(self::once())
            ->method('startSession')
            ->with('r-1', 'item-9', $uri, '', self::USER)
            ->willReturn($session);
        $controller = new RendererListController($manager);

        $response = $controller->playTo(
            $this->request('/api/v1/dlna/renderers/r-1/play', [
                'media_item_id' => 'item-9',
                'uri' => $uri,
            ]),
            ['id' => 'r-1']
        );

        self::assertSame(200, $response->statusCode);
    }

    public function test_play_to_refuses_injected_didl_before_the_manager_runs(): void
    {
        $manager = $this->createMock(PlayToManager::class);
        $manager->expects(self::never())->method('startSession');
        $controller = new RendererListController($manager);

        $response = $controller->playTo(
            $this->request('/api/v1/dlna/renderers/r-1/play', [
                'media_item_id' => 'item-9',
                'uri' => $this->minted(),
                'metadata' => '<!DOCTYPE html><x/>',
            ]),
            ['id' => 'r-1']
        );

        self::assertSame(400, $response->statusCode);
        self::assertSame(['error' => CastStreamTargetGuard::REFUSAL_METADATA], $this->jsonOf($response));
    }

    public function test_roku_send_refuses_a_caller_chosen_url_before_the_manager_runs(): void
    {
        $manager = $this->createMock(RokuManager::class);
        $manager->expects(self::never())->method('startSession');
        $controller = new RokuController($manager, $this->createMock(StructuredLogger::class));

        $response = $controller->sendMedia(
            $this->request('/api/v1/roku/devices/r-1/send', ['media_url' => 'http://evil.example/x']),
            ['id' => 'r-1']
        );

        self::assertSame(400, $response->statusCode);
        self::assertSame(['error' => CastStreamTargetGuard::REFUSAL_MEDIA], $this->jsonOf($response));
    }

    public function test_roku_send_refuses_a_caller_chosen_thumbnail_host(): void
    {
        $manager = $this->createMock(RokuManager::class);
        $manager->expects(self::never())->method('startSession');
        $controller = new RokuController($manager, $this->createMock(StructuredLogger::class));

        $response = $controller->sendMedia(
            $this->request('/api/v1/roku/devices/r-1/send', [
                'media_url' => $this->minted(),
                'thumbnail' => 'http://evil.example/monitoring-cam.png',
            ]),
            ['id' => 'r-1']
        );

        self::assertSame(400, $response->statusCode);
        self::assertSame(['error' => CastStreamTargetGuard::REFUSAL_THUMBNAIL], $this->jsonOf($response));
    }

    public function test_roku_send_accepts_minted_media_and_thumbnail(): void
    {
        $mediaUrl = $this->minted();
        $thumbnail = 'http://192.0.2.5:8096' . SignedUrl::fromEnv()->mint('/api/v1/artwork/9?size=large');
        $session = $this->createMock(RokuSession::class);
        $manager = $this->createMock(RokuManager::class);
        $manager->expects(self::once())
            ->method('startSession')
            ->with('r-1', $mediaUrl, 'application/x-mpegurl', '', $thumbnail, self::USER)
            ->willReturn($session);
        $controller = new RokuController($manager, $this->createMock(StructuredLogger::class));

        $response = $controller->sendMedia(
            $this->request('/api/v1/roku/devices/r-1/send', [
                'media_url' => $mediaUrl,
                'thumbnail' => $thumbnail,
            ]),
            ['id' => 'r-1']
        );

        self::assertSame(200, $response->statusCode);
    }

    public function test_chromecast_cast_refuses_a_caller_chosen_url_before_the_manager_runs(): void
    {
        $manager = $this->createMock(CastManager::class);
        $manager->expects(self::never())->method('startSession');
        $controller = new ChromecastController($manager);

        $response = $controller->cast(
            $this->request('/api/v1/chromecast/devices/c-1/cast', ['media_url' => 'http://evil.example/x']),
            ['id' => 'c-1']
        );

        self::assertSame(400, $response->statusCode);
        self::assertSame(['error' => CastStreamTargetGuard::REFUSAL_MEDIA], $this->jsonOf($response));
    }

    public function test_chromecast_cast_accepts_a_server_minted_stream_url(): void
    {
        $uri = $this->minted();
        $session = $this->createMock(CastSession::class);
        $manager = $this->createMock(CastManager::class);
        $manager->expects(self::once())
            ->method('startSession')
            ->with('c-1', $uri, 'application/x-mpegurl', '', 0, self::USER)
            ->willReturn($session);
        $controller = new ChromecastController($manager);

        $response = $controller->cast(
            $this->request('/api/v1/chromecast/devices/c-1/cast', ['media_url' => $uri]),
            ['id' => 'c-1']
        );

        self::assertSame(200, $response->statusCode);
    }
}
