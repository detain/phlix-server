<?php

/**
 * Phlix media server component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Http\Controllers\Roku;

use Phlix\Admin\SettingsRepository;
use Phlix\Auth\SignedUrl;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Config\EffectiveConfig;
use Phlix\Roku\RokuDevice;
use Phlix\Roku\RokuManager;
use Phlix\Roku\RokuSession;
use Phlix\Server\Core\Application;
use Phlix\Server\Http\Controllers\Roku\RokuController;
use Phlix\Server\Http\Middleware\AuthMiddleware;
use Phlix\Server\Http\Middleware\CastingEnabledMiddleware;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\RequestContext;
use Phlix\Server\Http\Response;
use Phlix\Server\Http\Router;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Psr\Container\NotFoundExceptionInterface;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Phlix\Common\Logger\LoggerFactory;

/**
 * Envelope + refusal-arm pins for the authenticated, casting-gated Roku API
 * (S-server-http-12, finding phlix-server-http-015). All rails go through the
 * REAL {@see Application::loadRokuRoutes()} composition and
 * {@see Application::dispatch()}; the loader swallows failures silently, so
 * structural registration is asserted separately (S239 anti-vacuity lesson).
 *
 * Refusal geometry pinned here is four-way distinguishable:
 *   auth 401 `{error:'Unauthorized', code:'auth.required'}` ·
 *   casting-gate 404 `{error:'… disabled …', code:'casting.disabled'}` ·
 *   handler 400/404/500 HALF envelopes `{error}` (no code key) ·
 *   router 404 `{error:'Not Found'}` for non-rails.
 * There is no 503 anywhere on this surface (the plan hoped for one; the shipped
 * gate answers 404-on-disabled by design — disclosed in the step's commit body).
 *
 * ## Why the device-throw arms are pinned by DIRECT controller call
 *
 * `loadRokuRoutes()` builds the controller as `new RokuController($manager)` —
 * its logger then defaults to the REAL `LoggerFactory::get(MEDIA)` channel, so a
 * router-dispatched throw arm would write the LAN URL into the production log
 * file during the suite. The 500 arms are therefore exercised on a directly
 * constructed controller with an injected recorder, which also lets them pin
 * the OTHER half of the L2 law two-sided: the internal `192.0.2.x` ECP URL must
 * appear in the log record AND never on the wire.
 */
final class RokuControllerTest extends TestCase
{
    private const DEVICE = 'roku-9';
    private const USER = 'user-1';
    private const LAN_URL_DETAIL = 'connect to http://192.0.2.7:8060/launch failed';

    /**
     * @var MockObject&RokuManager
     */
    private RokuManager $manager;
    private Application $app;
    private Router $router;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        EffectiveConfig::reset();
        RequestContext::setUserId(null);

        $this->manager = $this->createMock(RokuManager::class);

        $container = $this->container([
            RokuManager::class        => $this->manager,
            SettingsRepository::class => $this->createMock(SettingsRepository::class),
        ]);

        $this->app = (new ReflectionClass(Application::class))->newInstanceWithoutConstructor();
        $this->router = new Router($container);

        (new ReflectionProperty(Application::class, 'container'))->setValue($this->app, $container);
        (new ReflectionProperty(Application::class, 'router'))->setValue($this->app, $this->router);

        (new ReflectionMethod(Application::class, 'loadRokuRoutes'))->invoke($this->app);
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
     * A second boot in which casting.roku.enabled resolves FALSE through the
     * settings store — the shipped middleware reads one key only for this group.
     */
    private function bootCastingDisabled(): Application
    {
        $settings = $this->createMock(SettingsRepository::class);
        $settings->method('getEffective')->willReturnCallback(
            fn (string $key) => $key === 'casting.roku.enabled' ? false : null,
        );

        $container = $this->container([
            RokuManager::class        => $this->createMock(RokuManager::class),
            SettingsRepository::class => $settings,
        ]);

        $app = (new ReflectionClass(Application::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(Application::class, 'container'))->setValue($app, $container);
        (new ReflectionProperty(Application::class, 'router'))->setValue($app, new Router($container));
        (new ReflectionMethod(Application::class, 'loadRokuRoutes'))->invoke($app);

        return $app;
    }

    /**
     * @param array<string, mixed> $body
     */
    private function dispatch(
        string $method,
        string $path,
        array $body = [],
        ?string $userId = self::USER,
        ?Application $via = null,
    ): Response {
        $request = new Request();
        $request->method = $method;
        $request->path = $path;
        $request->remoteIp = '127.0.0.1';
        $request->body = $body;
        $request->userId = $userId;
        // [r1] The push arrives on the authority the minted fixtures name;
        // the guard threads this Host header as the own-authority proof.
        $request->headers = ['HOST' => '192.0.2.5:8096'];

        return ($via ?? $this->app)->dispatch($request);
    }

    /**
     * @return array<string, mixed>
     */
    private function jsonOf(Response $response): array
    {
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($response->body, true, 512, JSON_THROW_ON_ERROR);

        return $decoded;
    }

    /**
     * @return MockObject&RokuSession
     */
    private function sessionStub(string $sessionId = 'rsess-1', string $state = 'playing'): RokuSession
    {
        $session = $this->createMock(RokuSession::class);
        $session->method('getSessionId')->willReturn($sessionId);
        $session->method('getState')->willReturn($state);

        return $session;
    }

    /**
     * STRUCTURAL PROOF (anti-vacuity, S239 lesson): the five rails are really
     * registered, point at this controller's named methods, and carry BOTH
     * gates — AuthMiddleware and CastingEnabledMiddleware('roku') — by exact
     * template-path equality (never substring).
     *
     * RED ON REVERT: a rail removed/renamed, or moved out of the two-middleware
     * group, reddens this by name.
     */
    public function test_the_five_roku_rails_are_registered_behind_auth_and_the_casting_gate(): void
    {
        $expected = [
            'GET /api/v1/roku/devices' => 'listDevices',
            'POST /api/v1/roku/devices/{id}/send' => 'sendMedia',
            'POST /api/v1/roku/devices/{id}/launch/{channelId}' => 'launchChannel',
            'POST /api/v1/roku/devices/{id}/key/{keyName}' => 'sendKey',
            'GET /api/v1/roku/devices/{id}/status' => 'getStatus',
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

            self::assertIsArray($entry, "{$rail} must be registered by loadRokuRoutes().");
            self::assertInstanceOf(RokuController::class, $entry['handler'][0]);
            self::assertSame($handlerMethod, $entry['handler'][1]);

            $hasAuth = false;
            $hasCasting = false;
            foreach ($entry['middleware'] as $middleware) {
                if ($middleware instanceof AuthMiddleware) {
                    $hasAuth = true;
                }
                if ($middleware instanceof CastingEnabledMiddleware) {
                    $hasCasting = true;
                }
            }

            self::assertTrue($hasAuth, "{$rail} must be inside the AuthMiddleware group.");
            self::assertTrue($hasCasting, "{$rail} must be inside the CastingEnabledMiddleware group.");
        }
    }

    /**
     * THE LIST ENVELOPE: real RokuDevice records project the documented seven
     * keys each (address = host:port from getAddress()), plus count. A shape
     * change here breaks every client picker; an int/string slip on port breaks
     * JSON consumers that type-switch on it.
     */
    public function test_the_devices_rail_projects_every_device_field(): void
    {
        $this->manager->method('discoverDevices')->willReturn([
            new RokuDevice(self::DEVICE, 'Kitchen Roku', '192.0.2.10', 8060, 'Roku Express', '14.6.0'),
        ]);

        $response = $this->dispatch('GET', '/api/v1/roku/devices');

        self::assertSame(200, $response->statusCode);
        self::assertSame('application/json', $response->headers['Content-Type'] ?? null);
        self::assertSame('no-store', $response->headers['Cache-Control'] ?? null);
        self::assertSame([
            'devices' => [[
                'device_id' => self::DEVICE,
                'name' => 'Kitchen Roku',
                'host' => '192.0.2.10',
                'port' => 8060,
                'model' => 'Roku Express',
                'software_version' => '14.6.0',
                'address' => '192.0.2.10:8060',
            ]],
            'count' => 1,
        ], $this->jsonOf($response));
    }

    /**
     * SEND, SUCCESS: the manager receives the device id from the path, the url
     * verbatim, the DEFAULTED mime type when the body omits it
     * (application/x-mpegurl — HLS is the platform contract), empty
     * title/thumbnail defaults, and the requester's identity. Answer is the
     * documented three-key session record.
     */
    public function test_send_starts_a_session_with_the_defaulted_mime_and_answers_the_shape(): void
    {
        // [S-devices-04] the SEND rail now admits only server-minted targets.
        $mediaUrl = 'http://192.0.2.5:8096' . SignedUrl::fromEnv()->mint('/hls/job-9/master.m3u8');

        $this->manager->expects(self::once())
            ->method('startSession')
            ->with(
                self::DEVICE,
                $mediaUrl,
                'application/x-mpegurl',
                '',
                '',
                self::USER,
            )
            ->willReturn($this->sessionStub('rsess-9', 'buffering'));

        $response = $this->dispatch('POST', '/api/v1/roku/devices/' . self::DEVICE . '/send', [
            'media_url' => $mediaUrl,
        ]);

        self::assertSame(200, $response->statusCode);
        self::assertSame([
            'session_id' => 'rsess-9',
            'device_id' => self::DEVICE,
            'state' => 'buffering',
        ], $this->jsonOf($response));
    }

    /**
     * SEND REFUSALS: missing/empty media_url is a 400 HALF envelope before the
     * manager is consulted; a null session (device gone, store refused the
     * anonymous ownerless start) is a 500.
     */
    public function test_send_refuses_a_missing_media_url_without_touching_the_manager(): void
    {
        $this->manager->expects(self::never())->method('startSession');

        foreach ([[], ['media_url' => ''], ['media_url' => 42]] as $label => $body) {
            $response = $this->dispatch('POST', '/api/v1/roku/devices/' . self::DEVICE . '/send', $body);

            self::assertSame(400, $response->statusCode, "media_url arm ({$label}) must refuse at 400.");
            self::assertSame(['error' => 'Media URL is required'], $this->jsonOf($response));
        }
    }

    public function test_send_answers_500_when_the_session_cannot_start(): void
    {
        $this->manager->method('startSession')->willReturn(null);

        $response = $this->dispatch('POST', '/api/v1/roku/devices/' . self::DEVICE . '/send', [
            'media_url' => 'http://192.0.2.5:8096' . SignedUrl::fromEnv()->mint('/hls/job-9/master.m3u8'),
        ]);

        self::assertSame(500, $response->statusCode);
        self::assertSame(['error' => 'Failed to start Roku session'], $this->jsonOf($response));
    }

    /**
     * THE M6 NUMERIC GATE (security-shaped refusal): the channel id is
     * interpolated into the ECP /launch/{id} path, so anything non-numeric is
     * refused at 400 BEFORE any session lookup — a forged value must never reach
     * the raw path append.
     *
     * RED ON REVERT: loosening ctype_digit/is_string lets 'abc' reach
     * getSession and the never() expectation convicts it.
     */
    public function test_launch_refuses_a_non_numeric_channel_id_before_touching_the_manager(): void
    {
        $this->manager->expects(self::never())->method('getSession');

        $response = $this->dispatch('POST', '/api/v1/roku/devices/' . self::DEVICE . '/launch/abc');

        self::assertSame(400, $response->statusCode);
        self::assertSame(['error' => 'Channel ID must be numeric'], $this->jsonOf($response));
    }

    /**
     * LAUNCH, NO-SESSION: numeric id but no session for THIS requester → 404
     * half envelope (identity-gated like the DLNA pairing).
     */
    public function test_launch_refuses_without_an_active_session(): void
    {
        $this->manager->method('getSession')->willReturn(null);

        $response = $this->dispatch('POST', '/api/v1/roku/devices/' . self::DEVICE . '/launch/12345');

        self::assertSame(404, $response->statusCode);
        self::assertSame(['error' => 'No active session for device'], $this->jsonOf($response));
    }

    /**
     * KEY ALLOWLIST (M6): the raw `key=` form append in the ECP client must never
     * see caller-controlled bytes. Every one of the 14 sanctioned names is
     * admitted; every other value — including case variants and the ECP-only
     * 'Home' (the shipped name is 'SendHome') — is refused at 400 before any
     * session lookup.
     *
     * RED ON REVERT: widening or removing the in_array gate reddens 'BogusKey'
     * (or the never(getSession) conviction).
     */
    public function test_keypress_admits_only_the_allowlisted_names(): void
    {
        $allowed = [
            'SendHome', 'Select', 'Up', 'Down', 'Left', 'Right',
            'Back', 'Play', 'Pause', 'Rev', 'Fwd', 'Info', 'Backspace', 'Enter',
        ];

        $session = $this->sessionStub();
        $session->method('sendKey')->willReturn(['queued' => true]);
        $this->manager->method('getSession')->willReturn($session);

        foreach ($allowed as $key) {
            $response = $this->dispatch('POST', '/api/v1/roku/devices/' . self::DEVICE . '/key/' . $key);

            self::assertSame(200, $response->statusCode, "allowlisted key {$key} must be admitted.");
            self::assertSame(['success' => true, 'result' => ['queued' => true]], $this->jsonOf($response));
        }

        $gateOnly = $this->createMock(RokuManager::class);
        $gateOnly->expects(self::never())->method('getSession');

        $refusalApp = (new ReflectionClass(Application::class))->newInstanceWithoutConstructor();
        $refusalContainer = $this->container([
            RokuManager::class        => $gateOnly,
            SettingsRepository::class => $this->createMock(SettingsRepository::class),
        ]);
        (new ReflectionProperty(Application::class, 'container'))->setValue($refusalApp, $refusalContainer);
        (new ReflectionProperty(Application::class, 'router'))->setValue($refusalApp, new Router($refusalContainer));
        (new ReflectionMethod(Application::class, 'loadRokuRoutes'))->invoke($refusalApp);

        foreach (['BogusKey', 'home', 'SELECT', 'Review'] as $key) {
            $keyPath = '/api/v1/roku/devices/' . self::DEVICE . '/key/' . $key;
            $response = $this->dispatch('POST', $keyPath, via: $refusalApp);

            self::assertSame(400, $response->statusCode, "unlisted key {$key} must be refused.");
            self::assertSame(['error' => 'Unsupported key name'], $this->jsonOf($response));
        }
    }

    /**
     * KEYPRESS, NO-SESSION → 404 half envelope (after the allowlist gate,
     * evidenced by the distinct 400 body above).
     */
    public function test_keypress_refuses_without_an_active_session(): void
    {
        $this->manager->method('getSession')->willReturn(null);

        $response = $this->dispatch('POST', '/api/v1/roku/devices/' . self::DEVICE . '/key/Select');

        self::assertSame(404, $response->statusCode);
        self::assertSame(['error' => 'No active session for device'], $this->jsonOf($response));
    }

    /**
     * STATUS, BOTH SHAPES: no session is a 200 {device_id, active:false}
     * (absence is not an error — the UI polls this), a live session adds
     * session_id/state/player_state (the raw ECP player snapshot pass-through).
     */
    public function test_status_answers_inactive_without_a_session(): void
    {
        $this->manager->method('getSession')->willReturn(null);

        $response = $this->dispatch('GET', '/api/v1/roku/devices/' . self::DEVICE . '/status');

        self::assertSame(200, $response->statusCode);
        self::assertSame(['device_id' => self::DEVICE, 'active' => false], $this->jsonOf($response));
    }

    public function test_status_answers_the_full_record_for_a_live_session(): void
    {
        $session = $this->sessionStub('rsess-live', 'playing');
        $session->method('getPlayerState')->willReturn(['state' => 'buffering', 'error' => null]);
        $this->manager->method('getSession')->willReturn($session);

        $response = $this->dispatch('GET', '/api/v1/roku/devices/' . self::DEVICE . '/status');

        self::assertSame(200, $response->statusCode);
        self::assertSame([
            'device_id' => self::DEVICE,
            'active' => true,
            'session_id' => 'rsess-live',
            'state' => 'playing',
            'player_state' => ['state' => 'buffering', 'error' => null],
        ], $this->jsonOf($response));
    }

    /**
     * THE CASTING GATE: with casting.roku.enabled = false the whole surface
     * ANSWERS 404 with the registered code — deliberately shaped like absence
     * (not 403), and distinguishable from both router-404 and handler-404. The
     * manager is never consulted, so a disabled casting stack provably does not
     * touch the LAN.
     */
    public function test_a_disabled_casting_gate_answers_the_casting_disabled_envelope(): void
    {
        $disabled = $this->bootCastingDisabled();

        $response = $this->dispatch('GET', '/api/v1/roku/devices', via: $disabled);

        self::assertSame(404, $response->statusCode);

        $body = $this->jsonOf($response);
        self::assertSame('casting.disabled', $body['code'] ?? null);
        self::assertSame('Roku casting is disabled on this server.', $body['error'] ?? null);
    }

    /**
     * THE AUTH GATE, ordered against the casting gate: an anonymous request is
     * 401 FULL envelope (auth runs first in the group); the two refusals must
     * never collapse into each other — one says "log in", the other says
     * "feature off".
     */
    public function test_an_anonymous_request_is_refused_with_the_auth_required_envelope(): void
    {
        $response = $this->dispatch('GET', '/api/v1/roku/devices', userId: null);

        self::assertSame(401, $response->statusCode);

        $body = $this->jsonOf($response);
        self::assertSame('Unauthorized', $body['error']);
        self::assertSame('auth.required', $body['code']);
        self::assertStringNotContainsString('casting.disabled', $response->body);
    }

    /**
     * DISPATCH-MISS CONTROL (anti-vacuity): a non-rail path under the prefix
     * answers the ROUTER's 404 — provably different bytes from the casting-404
     * and handler-404 arms above.
     */
    public function test_a_non_rail_path_under_the_roku_prefix_answers_the_router_not_found(): void
    {
        $response = $this->dispatch('GET', '/api/v1/roku/devices/' . self::DEVICE . '/nonsense');

        self::assertSame(404, $response->statusCode);
        $body = $this->jsonOf($response);
        self::assertSame('Not Found', $body['error'] ?? null);
        self::assertStringNotContainsString('No active session', $response->body);
        self::assertStringNotContainsString('casting.disabled', $response->body);
    }

    /**
     * THE L2 THROW ARMS, two-sided — direct construction with a recorder logger
     * (see class docblock for why this bypasses the router).
     *
     * Both device-throwing actions must answer 500 with the CONSTANT wire message
     * and must carry the internal LAN URL ONLY into the structured log record.
     * This is the URL-leak face of error handling: an ECP exception string
     * embeds a private LAN address, and echoing $e->getMessage() to the client
     * would publish the home network map.
     *
     * RED ON REVERT: replacing the constant with $e->getMessage() puts
     * 192.0.2.7 on the wire and reddens the not-contains; dropping the log call
     * reddens the expects().
     */
    public function test_device_side_failures_log_the_detail_and_answer_the_constant_message(): void
    {
        foreach (['launchChannel' => '12345', 'sendKey' => 'Select'] as $action => $value) {
            $session = $this->createMock(RokuSession::class);
            $session->method('getSessionId')->willReturn('rsess-throw');
            $session->method('getState')->willReturn('playing');
            $session
                ->method($action === 'launchChannel' ? 'launchChannel' : 'sendKey')
                ->willThrowException(new \RuntimeException(self::LAN_URL_DETAIL));

            $manager = $this->createMock(RokuManager::class);
            $manager->method('getSession')->willReturn($session);

            $logger = $this->createMock(StructuredLogger::class);
            $logger
                ->expects(self::once())
                ->method('error')
                ->with(
                    self::logicalOr(
                        self::identicalTo('Roku channel launch failed'),
                        self::identicalTo('Roku keypress failed'),
                    ),
                    self::callback(static function (array $context) use ($value): bool {
                        return ($context['error'] ?? null) === self::LAN_URL_DETAIL
                            && (($context['channel_id'] ?? null) === $value || ($context['key'] ?? null) === $value);
                    }),
                );

            $controller = new RokuController($manager, $logger);
            $request = new Request();
            $request->userId = self::USER;

            $params = $action === 'launchChannel'
                ? ['id' => self::DEVICE, 'channelId' => '12345']
                : ['id' => self::DEVICE, 'keyName' => 'Select'];

            $response = $controller->{$action}($request, $params);

            self::assertSame(500, $response->statusCode, "{$action} throw arm must 500.");
            self::assertSame(['error' => 'Roku device request failed'], json_decode($response->body, true));
            self::assertStringNotContainsString('192.0.2.7', $response->body);
        }
    }

    /**
     * DEFENSE IN DEPTH (direct controller calls): the null-id / null-keyName /
     * null-channelId guards are UNREACHABLE through dispatch — the pattern
     * segments require non-empty captures, and the launch/key rails are
     * two-segment paths — so they are pinned by calling the handlers with the
     * params key missing.
     */
    public function test_the_handlers_guard_missing_params_before_any_manager_call(): void
    {
        $manager = $this->createMock(RokuManager::class);
        $manager->expects(self::never())->method('getSession');
        $manager->expects(self::never())->method('startSession');
        $manager->expects(self::never())->method('discoverDevices');

        $controller = new RokuController($manager, $this->createMock(StructuredLogger::class));
        $request = new Request();
        $request->userId = self::USER;
        $request->body = ['media_url' => 'http://192.0.2.5:8096/m/9.m3u8'];

        $cases = [
            'sendMedia'      => [[], 'Device ID is required'],
            'launchChannel'  => [[], 'Device ID is required'],
            'launchChannel-channel' => [['id' => self::DEVICE], 'Channel ID is required'],
            'sendKey'        => [[], 'Device ID is required'],
            'sendKey-key'    => [['id' => self::DEVICE], 'Key name is required'],
            'getStatus'      => [[], 'Device ID is required'],
        ];

        foreach ($cases as $label => [$params, $message]) {
            $method = explode('-', $label, 2)[0];

            $response = $controller->{$method}($request, $params);

            self::assertSame(400, $response->statusCode, "{$label} must refuse at 400.");
            self::assertSame(['error' => $message], json_decode($response->body, true), $label);
        }
    }
}
