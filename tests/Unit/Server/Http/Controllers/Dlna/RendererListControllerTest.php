<?php

/**
 * Phlix media server component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Http\Controllers\Dlna;

use Phlix\Auth\SignedUrl;
use Phlix\Config\EffectiveConfig;
use Phlix\Dlna\PlayToManager;
use Phlix\Dlna\PlayToSession;
use Phlix\Server\Core\Application;
use Phlix\Server\Http\Controllers\Dlna\RendererListController;
use Phlix\Server\Http\Middleware\AuthMiddleware;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\RequestContext;
use Phlix\Server\Http\Router;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;

/**
 * Envelope + refusal-arm pins for the authenticated DLNA renderer control API
 * (S-server-http-12, finding phlix-server-http-015). Every case below goes
 * through the REAL {@see Application::loadDlnaRendererRoutes()} composition and
 * {@see Application::dispatch()} — the router-composition lesson of this file's
 * sibling guards: `loadDlnaRendererRoutes()` swallows registration failures
 * silently inside try/catch, so a controller-only unit test cannot tell a live
 * rail from a hollow one.
 *
 * Wire shapes pinned:
 *   - auth refusals are the FULL envelope `{error, code:'auth.required'}`;
 *   - the controller's own refusals are the legacy HALF envelope — bare
 *     `{error: "…"}` with NO code key (status 400/404/500 arms);
 *   - JSON answers default to `Cache-Control: no-store` (session state is
 *     per-user and must never be cached).
 * No 503 arm exists anywhere on this surface: service-unavailable style refusals
 * are the casting middleware's 404 and the handler's 500 (disclosed against the
 * plan in the step's commit body).
 *
 * The plan's "10 cast-control actions": 5 renderer actions (play/pause/stop/
 * seek/status) + list, and the Roku sibling file's 4 actions + list — 11
 * handlers covered across the two files.
 */
final class RendererListControllerTest extends TestCase
{
    private const LIVE_UDN = 'udn-live';
    private const IDLE_UDN = 'udn-idle';
    private const USER = 'user-1';

    /**
     * @var MockObject&PlayToManager
     */
    private PlayToManager $manager;
    private Application $app;
    private Router $router;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        EffectiveConfig::reset();
        RequestContext::setUserId(null);

        $this->manager = $this->createMock(PlayToManager::class);

        $container = $this->container([PlayToManager::class => $this->manager]);

        $this->app = (new ReflectionClass(Application::class))->newInstanceWithoutConstructor();
        $this->router = new Router($container);

        (new ReflectionProperty(Application::class, 'container'))->setValue($this->app, $container);
        (new ReflectionProperty(Application::class, 'router'))->setValue($this->app, $this->router);

        (new ReflectionMethod(Application::class, 'loadDlnaRendererRoutes'))->invoke($this->app);
    }

    #[\Override]
    protected function tearDown(): void
    {
        RequestContext::setUserId(null);
        RequestContext::setProfileId(null);
        EffectiveConfig::reset();
        parent::tearDown();
    }

    /**
     * @param array<string, object> $map
     */
    private function container(array $map): ContainerInterface
    {
        return new class ($map) implements ContainerInterface {
            /** @param array<string, object> $map */
            public function __construct(private readonly array $map)
            {
            }

            #[\Override]
            public function get(string $id): mixed
            {
                if (!isset($this->map[$id])) {
                    throw new class ('Not found: ' . $id) extends \RuntimeException implements
                        NotFoundExceptionInterface
                    {
                    };
                }

                return $this->map[$id];
            }

            #[\Override]
            public function has(string $id): bool
            {
                return isset($this->map[$id]);
            }
        };
    }

    /**
     * @param array<string, mixed> $body
     */
    private function dispatch(
        string $method,
        string $path,
        array $body = [],
        ?string $userId = self::USER
    ): \Phlix\Server\Http\Response {
        $request = new Request();
        $request->method = $method;
        $request->path = $path;
        $request->remoteIp = '127.0.0.1';
        $request->body = $body;
        $request->userId = $userId;
        // [r1] The push arrives on the authority the minted fixtures name;
        // the guard threads this Host header as the own-authority proof.
        $request->headers = ['HOST' => '192.0.2.5:8096'];

        return $this->app->dispatch($request);
    }

    /**
     * @return array<string, mixed>
     */
    private function jsonOf(\Phlix\Server\Http\Response $response): array
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    /**
     * @return MockObject&PlayToSession
     */
    private function sessionStub(
        string $sessionId = 'sess-1',
        string $state = 'playing',
        int $position = 42,
        string $rendererName = 'Living Room TV',
    ): PlayToSession {
        $session = $this->createMock(PlayToSession::class);
        $session->method('getSessionId')->willReturn($sessionId);
        $session->method('getState')->willReturn($state);
        $session->method('getPosition')->willReturn($position);
        $session->method('getRendererId')->willReturn(self::LIVE_UDN);
        $session->method('getRendererName')->willReturn($rendererName);

        return $session;
    }

    /**
     * STRUCTURAL PROOF (anti-vacuity, S239 lesson): all six rails are really
     * registered by the production loader, point at this controller's named
     * methods, and sit behind AuthMiddleware — exact template-path equality
     * matches only (never substring containment).
     *
     * RED ON REVERT: a rail renamed/deleted/ungated reddens this by name before
     * any behaviour assertion can pass vacuously.
     */
    public function test_the_six_renderer_rails_are_registered_behind_auth(): void
    {
        $expected = [
            'GET /api/v1/dlna/renderers' => 'listRenderers',
            'GET /api/v1/dlna/renderers/{id}/status' => 'getStatus',
            'POST /api/v1/dlna/renderers/{id}/play' => 'playTo',
            'POST /api/v1/dlna/renderers/{id}/pause' => 'pause',
            'POST /api/v1/dlna/renderers/{id}/stop' => 'stop',
            'POST /api/v1/dlna/renderers/{id}/seek' => 'seek',
        ];

        $routes = $this->router->getRoutes();
        $byRail = [];
        foreach ($routes as $method => $entries) {
            foreach ($entries as $entry) {
                $byRail[$method . ' ' . ($entry['path'] ?? '?')] = $entry;
            }
        }

        foreach ($expected as $rail => $handlerMethod) {
            [$method, $template] = explode(' ', $rail, 2);
            $entry = $byRail[$method . ' ' . $template] ?? null;

            self::assertIsArray($entry, "{$rail} must be registered by loadDlnaRendererRoutes().");
            self::assertInstanceOf(
                RendererListController::class,
                $entry['handler'][0],
                "{$rail} must dispatch to RendererListController.",
            );
            self::assertSame($handlerMethod, $entry['handler'][1]);

            $hasAuth = false;
            foreach ($entry['middleware'] as $middleware) {
                if ($middleware instanceof AuthMiddleware) {
                    $hasAuth = true;
                }
            }

            self::assertTrue($hasAuth, "{$rail} must be inside the AuthMiddleware group.");
        }
    }

    /**
     * THE LIST ENVELOPE: per-renderer session enrichment — the active renderer
     * carries session_state/session_position, the idle one only
     * has_active_session=false (no stale keys), and count matches. Session
     * visibility follows the REQUESTER's identity (Device-M1 fail-closed
     * pairing): the controller forwards $request->userId to getSession.
     * JSON answers must carry the default no-store cache posture.
     */
    public function test_the_list_rail_enriches_each_renderer_by_owner(): void
    {
        $this->manager->method('discoverRenderers')->willReturn([
            ['udn' => self::LIVE_UDN, 'friendly_name' => 'Living Room TV'],
            ['udn' => self::IDLE_UDN, 'friendly_name' => 'Bedroom TV'],
        ]);
        $this->manager->method('getSession')->willReturnCallback(
            fn (string $rendererId, ?string $userId) => $rendererId === self::LIVE_UDN && $userId === self::USER
                ? $this->sessionStub(state: 'playing', position: 999)
                : null,
        );

        $response = $this->dispatch('GET', '/api/v1/dlna/renderers');

        self::assertSame(200, $response->statusCode);
        self::assertSame('application/json', $response->headers['Content-Type'] ?? null);
        self::assertSame('no-store', $response->headers['Cache-Control'] ?? null);

        $body = $this->jsonOf($response);
        self::assertSame(2, $body['count']);

        $live = $body['renderers'][0];
        self::assertSame(self::LIVE_UDN, $live['udn']);
        self::assertTrue($live['has_active_session']);
        self::assertSame('playing', $live['session_state']);
        self::assertSame(999, $live['session_position']);

        $idle = $body['renderers'][1];
        self::assertFalse($idle['has_active_session']);
        self::assertArrayNotHasKey('session_state', $idle, 'An idle renderer must not carry session keys.');
        self::assertArrayNotHasKey('session_position', $idle);
    }

    /**
     * THE AUTH GATE: an anonymous request is refused with the FULL envelope
     * (error + registered code), which is deliberately distinguishable from both
     * the router's 404 and every handler half-envelope below — the three refusal
     * shapes must never be confused, because a client that can tell them apart
     * knows whether to log in, re-path, or (re)start a session.
     */
    public function test_an_anonymous_request_is_refused_with_the_auth_required_envelope(): void
    {
        $this->manager->expects(self::never())->method('discoverRenderers');

        $response = $this->dispatch('GET', '/api/v1/dlna/renderers', userId: null);

        self::assertSame(401, $response->statusCode);

        $body = $this->jsonOf($response);
        self::assertSame('Unauthorized', $body['error']);
        self::assertSame('auth.required', $body['code']);
    }

    /**
     * PLAY, SUCCESS: the manager is called with the renderer id from the path,
     * the body fields verbatim, and the requester's identity; the session answer
     * is the documented five-key shape. Metadata defaults to '' when the client
     * omits it — pinned because it feeds DIDL-Lite on the wire to the TV.
     */
    public function test_play_starts_a_session_and_answers_the_documented_shape(): void
    {
        // [S-devices-04] the PLAY rail now admits only server-minted targets;
        // this fixture mints a genuine HLS URL on the authority the request
        // below arrives on ([r1] the mint names the path; the host must be own).
        $uri = 'http://192.0.2.5:8096' . SignedUrl::fromEnv()->mint('/hls/job-9/master.m3u8');

        $this->manager->expects(self::once())
            ->method('startSession')
            ->with(self::LIVE_UDN, 'item-9', $uri, '', self::USER)
            ->willReturn($this->sessionStub('sess-play', 'playing', 0, 'Living Room TV'));

        $response = $this->dispatch('POST', '/api/v1/dlna/renderers/' . self::LIVE_UDN . '/play', [
            'media_item_id' => 'item-9',
            'uri' => $uri,
        ]);

        self::assertSame(200, $response->statusCode);
        self::assertSame([
            'session_id' => 'sess-play',
            'renderer_id' => self::LIVE_UDN,
            'renderer_name' => 'Living Room TV',
            'state' => 'playing',
            'position' => 0,
        ], $this->jsonOf($response));
    }

    /**
     * PLAY REFUSALS (HALF envelope — no code key):
     *   - 400 when media_item_id (or the item_id alias) / uri are missing;
     *   - 500 when the manager refuses the session (device unreachable etc.).
     * The item_id alias is pinned because legacy web-ui builds send it.
     */
    public function test_play_refuses_a_body_without_media_id_or_uri_at_400(): void
    {
        $this->manager->expects(self::never())->method('startSession');

        $response = $this->dispatch('POST', '/api/v1/dlna/renderers/' . self::LIVE_UDN . '/play', []);

        self::assertSame(400, $response->statusCode);
        self::assertSame(['error' => 'Missing media_item_id or uri in request body'], $this->jsonOf($response));
    }

    public function test_play_accepts_the_item_id_alias(): void
    {
        $uri = 'http://192.0.2.5:8096' . SignedUrl::fromEnv()->mint('/hls/job-7/master.m3u8');

        $this->manager->expects(self::once())
            ->method('startSession')
            ->with(self::LIVE_UDN, 'item-7', $uri, '', self::USER)
            ->willReturn($this->sessionStub());

        $response = $this->dispatch('POST', '/api/v1/dlna/renderers/' . self::LIVE_UDN . '/play', [
            'item_id' => 'item-7',
            'uri' => $uri,
        ]);

        self::assertSame(200, $response->statusCode);
    }

    public function test_play_answers_500_when_the_session_cannot_start(): void
    {
        $this->manager->method('startSession')->willReturn(null);

        $response = $this->dispatch('POST', '/api/v1/dlna/renderers/' . self::LIVE_UDN . '/play', [
            'media_item_id' => 'item-9',
            'uri' => 'http://192.0.2.5:8096' . SignedUrl::fromEnv()->mint('/hls/job-9/master.m3u8'),
        ]);

        self::assertSame(500, $response->statusCode);
        self::assertSame(['error' => 'Failed to start play-to session'], $this->jsonOf($response));
    }

    /**
     * PAUSE/STOP, SUCCESS + NO-SESSION REFUSAL: state-changing calls require a
     * live session for THIS requester (404 half-envelope otherwise); on success
     * the device-side verb fires exactly once and the reply is the post-action
     * snapshot (pause → {state, position}, stop → {state} only — stop discards
     * position on purpose, it is dead data after teardown).
     */
    public function test_pause_and_stop_fire_their_verbs_and_refuse_without_a_session(): void
    {
        $session = $this->sessionStub(state: 'paused', position: 1500);
        $session->expects(self::once())->method('pause');
        $session->expects(self::once())->method('stop');
        $this->manager->method('getSession')->willReturn($session);

        $pause = $this->dispatch('POST', '/api/v1/dlna/renderers/' . self::LIVE_UDN . '/pause');
        self::assertSame(200, $pause->statusCode);
        self::assertSame(['state' => 'paused', 'position' => 1500], $this->jsonOf($pause));

        $stop = $this->dispatch('POST', '/api/v1/dlna/renderers/' . self::LIVE_UDN . '/stop');
        self::assertSame(200, $stop->statusCode);
        self::assertSame(['state' => 'paused'], $this->jsonOf($stop), 'stop must not ship a position key.');

        $noSession = $this->createMock(PlayToManager::class);
        $noSession->method('getSession')->willReturn(null);
        $routerless = (new RendererListController($noSession));
        $request = new Request();
        $request->userId = self::USER;

        foreach (['pause', 'stop'] as $action) {
            $refused = $routerless->{$action}($request, ['id' => self::IDLE_UDN]);
            self::assertSame(404, $refused->statusCode, "{$action} without a session must 404.");
            self::assertSame(['error' => 'No active session for this renderer'], json_decode($refused->body, true));
        }
    }

    /**
     * THE ORDERING PIN that makes these refusals non-vacuous: SEEK checks the
     * session BEFORE the body. With no session, even a perfectly valid
     * position_ticks answers 404, not 400 — body validation must never leak
     * which renderers exist to a caller with no session on them.
     *
     * RED ON REVERT: moving the position_ticks guard above the session lookup
     * turns the first assertion's 404 into a 400.
     */
    public function test_seek_validates_the_session_before_the_body(): void
    {
        $this->manager->method('getSession')->willReturn(null);

        $response = $this->dispatch('POST', '/api/v1/dlna/renderers/' . self::LIVE_UDN . '/seek', [
            'position_ticks' => 1234,
        ]);

        self::assertSame(404, $response->statusCode);
        self::assertSame(['error' => 'No active session for this renderer'], $this->jsonOf($response));
    }

    /**
     * SEEK, BODY REFUSALS: position_ticks must be numeric and > 0 — missing,
     * non-numeric, zero and negative all refuse (DLNA tick units: 1/10 000 000 s;
     * 0 means "unset" in the device contract, so 0 is not a seek-to-start).
     * seek() must NOT fire for any refused body.
     */
    public function test_seek_refuses_missing_non_numeric_zero_and_negative_ticks(): void
    {
        $session = $this->sessionStub();
        $session->expects(self::never())->method('seek');
        $this->manager->method('getSession')->willReturn($session);

        $badTicks = [
            ['no key', []],
            ['string', ['position_ticks' => 'abc']],
            ['zero', ['position_ticks' => 0]],
            ['negative', ['position_ticks' => -5]],
        ];
        foreach ($badTicks as [$label, $body]) {
            $response = $this->dispatch('POST', '/api/v1/dlna/renderers/' . self::LIVE_UDN . '/seek', $body);

            self::assertSame(400, $response->statusCode, "ticks body ({$label}) must refuse at 400.");
            self::assertSame(
                ['error' => 'Missing or invalid position_ticks in request body'],
                $this->jsonOf($response),
            );
        }
    }

    /**
     * SEEK, SUCCESS: a numeric tick value reaches the session as int and the
     * reply is the post-seek position only.
     */
    public function test_seek_forwards_ticks_and_answers_the_position(): void
    {
        $session = $this->sessionStub(state: 'playing', position: 1234);
        $session->expects(self::once())->method('seek')->with(1234);
        $this->manager->method('getSession')->willReturn($session);

        $response = $this->dispatch('POST', '/api/v1/dlna/renderers/' . self::LIVE_UDN . '/seek', [
            'position_ticks' => '1234',
        ]);

        self::assertSame(200, $response->statusCode);
        self::assertSame(['position' => 1234], $this->jsonOf($response));
    }

    /**
     * STATUS, THREE SHAPES:
     *   1. live session → the full six-key record with has_active_session=true;
     *   2. known renderer, no session → a 200 availability answer (the UI greys
     *      the device out — NOT a 404), with no session keys;
     *   3. unknown udn → 404 'Renderer not found', provably distinct text from
     *      the pause/stop/seek no-session 404.
     */
    public function test_the_status_rail_answers_the_three_known_shapes(): void
    {
        $this->manager->method('getSession')->willReturn($this->sessionStub('sess-st', 'PLAYING', 77));

        $live = $this->dispatch('GET', '/api/v1/dlna/renderers/' . self::LIVE_UDN . '/status');
        self::assertSame(200, $live->statusCode);
        self::assertSame([
            'renderer_id' => self::LIVE_UDN,
            'renderer_name' => 'Living Room TV',
            'session_id' => 'sess-st',
            'state' => 'PLAYING',
            'position' => 77,
            'has_active_session' => true,
        ], $this->jsonOf($live));
    }

    public function test_status_reports_an_idle_known_renderer_as_available_without_session_keys(): void
    {
        $this->manager->method('getSession')->willReturn(null);
        $this->manager->method('discoverRenderers')->willReturn([
            ['udn' => self::IDLE_UDN, 'friendly_name' => 'Bedroom TV'],
        ]);

        $response = $this->dispatch('GET', '/api/v1/dlna/renderers/' . self::IDLE_UDN . '/status');

        self::assertSame(200, $response->statusCode);
        self::assertSame([
            'renderer_id' => self::IDLE_UDN,
            'renderer_name' => 'Bedroom TV',
            'has_active_session' => false,
        ], $this->jsonOf($response));
    }

    public function test_status_of_an_unknown_udn_is_a_distinct_not_found(): void
    {
        $this->manager->method('getSession')->willReturn(null);
        $this->manager->method('discoverRenderers')->willReturn([]);

        $response = $this->dispatch('GET', '/api/v1/dlna/renderers/udn-ghost/status');

        self::assertSame(404, $response->statusCode);
        self::assertSame(['error' => 'Renderer not found'], $this->jsonOf($response));
    }

    /**
     * DISPATCH-MISS CONTROL (anti-vacuity): a path that is NOT one of the six
     * rails answers the ROUTER's 404 — same status as two handler arms,
     * provably different body. This is the control that keeps every 404 above
     * meaningful: without it, a loader that registered nothing would still see
     * these tests "pass" on 404s.
     */
    public function test_a_non_rail_path_under_the_renderer_prefix_answers_the_router_not_found(): void
    {
        $response = $this->dispatch('GET', '/api/v1/dlna/renderers/' . self::LIVE_UDN . '/nonsense');

        self::assertSame(404, $response->statusCode);
        $body = $this->jsonOf($response);
        self::assertSame('Not Found', $body['error'] ?? null);
        self::assertStringNotContainsString('Renderer not found', $response->body);
        self::assertStringNotContainsString('No active session', $response->body);
    }

    /**
     * DEFENSE IN DEPTH (direct controller calls): the `Missing renderer ID`
     * arms are UNREACHABLE through dispatch — the {id} regex requires a non-empty
     * segment — so they are pinned by calling the handlers with params
     * ['id' => '']. They guard a future registration that loses the pattern.
     */
    public function test_every_action_refuses_an_empty_renderer_id_before_touching_the_manager(): void
    {
        $this->manager->expects(self::never())->method('getSession');
        $this->manager->expects(self::never())->method('startSession');

        $controller = new RendererListController($this->manager);
        $request = new Request();
        $request->userId = self::USER;

        foreach (['playTo', 'pause', 'stop', 'seek', 'getStatus'] as $action) {
            $response = $controller->{$action}($request, ['id' => '']);

            self::assertSame(400, $response->statusCode, "{$action} must refuse an empty renderer id.");
            self::assertSame(['error' => 'Missing renderer ID'], json_decode($response->body, true));
        }
    }
}
