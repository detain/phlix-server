<?php

/**
 * Phlix media server component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Http\Controllers\Admin;

use ArrayObject;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Phlix\Auth\UserRepository;
use Phlix\Common\Logger\AuditLogger;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\LiveTv\ChannelManager;
use Phlix\LiveTv\GuideManager;
use Phlix\LiveTv\LiveTvManager;
use Phlix\LiveTv\Recorder;
use Phlix\LiveTv\Recording\SeriesRuleManager;
use Phlix\Server\Core\Application;
use Phlix\Server\Http\Controllers\Admin\AdminLiveTvController;
use Phlix\Server\Http\Middleware\AdminMiddleware;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\Router;
use Phlix\Tests\Support\Http\RouterDispatchableHandlers;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionProperty;
use RuntimeException;

/**
 * S-http-13 (phlix-server-http-016) — the admin LiveTV surface is gated on
 * EVERY reachable action, and the gate is the ROUTE-LEVEL
 * {@see AdminMiddleware}, not an in-handler seam.
 *
 * ## Why this file looks different from its siblings
 *
 * The other `*AdminGateIsStructuralTest` files guard controllers that gate
 * themselves with a required {@see AdminMiddleware} constructor seam.
 * `AdminLiveTvController` is the first member of the family whose gate lives
 * in `Application::loadLiveTvAdminRoutes()`: the whole `/api/v1/admin/livetv`
 * group is registered with `[[$adminMiddleware]]`-style middleware, and the
 * controller itself deliberately contains no admin seam at all. That makes a
 * different pair of defects the dangerous ones:
 *
 *  1. the route group being registered with an empty (or reduced) middleware
 *     list, silently publishing 23 destructive/admin state-changing actions
 *     (tuner delete, recording delete, series-rule delete, config merge) to
 *     any authenticated user — or to anonymous callers entirely; and
 *  2. `loadLiveTvAdminRoutes()`'s `Throwable` loader-catch swallowing a wiring
 *     failure in a way that ends up registering SOME endpoints UN-gated (the
 *     catch is deliberate and stays; what must never happen is a partial or
 *     middleware-less registration escaping it).
 *
 * ## The nets
 *
 *  1. **Denominator** — every dispatchable handler of the controller is
 *     enumerated from reflection; adding a public action without a gated route
 *     reddens the walk (it must appear exactly once, under the group prefix).
 *  2. **Identity** — every one of the 23 registered entries carries the SAME
 *     AdminMiddleware instance as its only middleware. An emptied or replaced
 *     middleware array cannot pass.
 *  3. **Behavioural 3 arms** — all 23 routes driven anonymous (401
 *     `auth.required`), authenticated non-admin (403 `auth.not_admin`) and
 *     admin (reaches the handler body). Both refusal arms assert that NOT ONE
 *     manager was resolved from the container: "refused" means "the handler
 *     body never ran", which the S323 family requires as the no-side-effect
 *     companion of the status pin.
 *  4. **Fail-closed loader** — when the loader throws it swallows, logs, and
 *     leaves ZERO LiveTV routes registered: verified by driving both throw
 *     sites (middleware lookup, controller lookup) and asserting the fresh
 *     router contains nothing under the prefix, plus the APPLICATION-channel error line.
 *
 * NB: this file deliberately carries NO coverage-metadata annotation (S141
 * policy); do not add one — the marker token must not be spelled even in prose.
 */
final class AdminLiveTvControllerAdminGateIsStructuralTest extends TestCase
{
    use RouterDispatchableHandlers;

    private const ROUTE_PREFIX = '/api/v1/admin/livetv';

    /**
     * handler => [HTTP verb, dispatch path suffix (concrete id segment),
     * registration template suffix, admin-arm status with default-empty
     * manager mocks, whether the admin arm resolves a manager (the two
     * 400-validation actions answer before resolution)].
     */
    private const ROUTES = [
        'listTuners' => ['GET', '/tuners', '/tuners', 200, true],
        'scanTuners' => ['GET', '/tuners/scan', '/tuners/scan', 200, true],
        'getTuner' => ['GET', '/tuners/t-1', '/tuners/{id}', 404, true],
        'updateTuner' => ['PUT', '/tuners/t-1', '/tuners/{id}', 404, true],
        'deleteTuner' => ['DELETE', '/tuners/t-1', '/tuners/{id}', 404, true],
        'listChannels' => ['GET', '/channels', '/channels', 200, true],
        'getChannel' => ['GET', '/channels/c-1', '/channels/{id}', 404, true],
        'updateChannel' => ['PUT', '/channels/c-1', '/channels/{id}', 404, true],
        'streamChannel' => ['GET', '/channels/c-1/stream', '/channels/{id}/stream', 500, true],
        'listGuide' => ['GET', '/guide', '/guide', 200, true],
        'getProgram' => ['GET', '/guide/programs/p-1', '/guide/programs/{id}', 404, true],
        'refreshGuide' => ['POST', '/guide/refresh', '/guide/refresh', 200, true],
        'listRecordings' => ['GET', '/recordings', '/recordings', 200, true],
        'listUpcomingRecordings' => ['GET', '/recordings/upcoming', '/recordings/upcoming', 200, true],
        'listBySeries' => ['GET', '/recordings/series/s-1', '/recordings/series/{seriesId}', 200, true],
        'getRecording' => ['GET', '/recordings/r-1', '/recordings/{id}', 404, true],
        'createRecording' => ['POST', '/recordings', '/recordings', 400, false],
        'deleteRecording' => ['DELETE', '/recordings/r-1', '/recordings/{id}', 404, true],
        'listSeriesRules' => ['GET', '/series-rules', '/series-rules', 200, true],
        'getSeriesRule' => ['GET', '/series-rules/rule-1', '/series-rules/{id}', 404, true],
        'createSeriesRule' => ['POST', '/series-rules', '/series-rules', 400, false],
        'updateSeriesRule' => ['PUT', '/series-rules/rule-1', '/series-rules/{id}', 404, true],
        'deleteSeriesRule' => ['DELETE', '/series-rules/rule-1', '/series-rules/{id}', 404, true],
    ];

    public function testTheControllerExposesExactlyTheEnumeratedHandlers(): void
    {
        $handlers = $this->dispatchableRequestHandlers(AdminLiveTvController::class);

        $expected = array_keys(self::ROUTES);
        sort($expected);

        self::assertCount(
            23,
            $handlers,
            'the LiveTV admin surface changed size — expected ' . implode(', ', $expected)
        );
        self::assertSame($expected, $handlers);
    }

    public function testEveryLiveTvRouteIsRegisteredOnceBehindTheAdminMiddleware(): void
    {
        $adminMiddleware = new AdminMiddleware(
            $this->userRepository(),
            $this->createMock(AuditLogger::class),
        );
        $resolved = new ArrayObject();
        $router = $this->gatedRouter($adminMiddleware, $resolved);

        $seen = [];
        foreach ($router->getRoutes() as $method => $entries) {
            foreach ($entries as $entry) {
                self::assertIsString($entry['path']);
                if (!str_starts_with($entry['path'], self::ROUTE_PREFIX)) {
                    continue;
                }

                self::assertIsArray($entry['middleware']);
                self::assertCount(1, $entry['middleware'], $entry['path'] . ' lost its gate');
                self::assertSame(
                    $adminMiddleware,
                    $entry['middleware'][0],
                    $entry['path'] . ' does not carry THE admin middleware instance'
                );

                self::assertIsArray($entry['handler']);
                self::assertInstanceOf(AdminLiveTvController::class, $entry['handler'][0]);
                $name = $entry['handler'][1];
                self::assertIsString($name);
                self::assertArrayNotHasKey($name, $seen, $name . ' registered twice');
                $seen[$name] = $method . ' ' . $entry['path'];
            }
        }

        $expected = [];
        foreach (self::ROUTES as $name => [$verb, $suffix, $template]) {
            $expected[$name] = $verb . ' ' . self::ROUTE_PREFIX . $template;
        }
        ksort($seen);
        ksort($expected);

        self::assertSame(
            $expected,
            $seen,
            'the route table under ' . self::ROUTE_PREFIX . ' diverged from the handler set'
        );
    }

    public function testTheControllerCarriesNoInternalAdminMiddlewareSeam(): void
    {
        $class = new ReflectionClass(AdminLiveTvController::class);
        $constructor = $class->getConstructor();
        self::assertInstanceOf(ReflectionMethod::class, $constructor);

        $parameters = $constructor->getParameters();
        self::assertCount(1, $parameters);
        $type = $parameters[0]->getType();
        self::assertInstanceOf(ReflectionNamedType::class, $type);
        self::assertSame(ContainerInterface::class, $type->getName());
        self::assertFalse($parameters[0]->isOptional(), 'an optional seam invites the S323 null-bypass');

        $file = $class->getFileName();
        self::assertIsString($file);
        self::assertSame(
            0,
            substr_count($this->sourceWithoutComments($file), 'AdminMiddleware'),
            'AdminLiveTvController grew an in-handler admin seam; the gate belongs to the route group'
        );
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: string, 3: int, 4: bool}>
     */
    public static function routeProvider(): array
    {
        $rows = [];
        foreach (self::ROUTES as $name => [$verb, $suffix, $template, $status, $resolves]) {
            $rows[$name] = [$name, $verb, self::ROUTE_PREFIX . $suffix, $status, $resolves];
        }

        return $rows;
    }

    #[DataProvider('routeProvider')]
    public function testAnonymousCallersAreRefusedBeforeAnyManagerIsTouched(
        string $name,
        string $verb,
        string $path,
        int $ignoredStatus,
        bool $ignoredResolves,
    ): void {
        $resolved = new ArrayObject();
        $router = $this->gatedRouter($this->adminMiddleware(), $resolved);

        $request = new Request();
        $request->method = $verb;
        $request->path = $path;
        $request->userId = null;

        $response = $router->dispatch($request);

        self::assertSame(401, $response->statusCode, $name . ' must answer 401 to anonymous callers');
        $body = json_decode($response->body, true);
        self::assertIsArray($body);
        self::assertSame('auth.required', $body['code']);
        self::assertSame('Unauthorized', $body['error']);
        self::assertSame([], $resolved->getArrayCopy(), $name . ' resolved a manager behind the gate');
    }

    #[DataProvider('routeProvider')]
    public function testAuthenticatedNonAdminCallersAreRefusedWithZeroSideEffects(
        string $name,
        string $verb,
        string $path,
        int $ignoredStatus,
        bool $ignoredResolves,
    ): void {
        $resolved = new ArrayObject();
        $router = $this->gatedRouter($this->adminMiddleware(), $resolved);

        $request = new Request();
        $request->method = $verb;
        $request->path = $path;
        $request->userId = 'user-1';

        $response = $router->dispatch($request);

        self::assertSame(403, $response->statusCode, $name . ' must answer 403 to non-admins');
        $body = json_decode($response->body, true);
        self::assertIsArray($body);
        self::assertSame('auth.not_admin', $body['code']);
        self::assertSame([], $resolved->getArrayCopy(), $name . ' resolved a manager behind the gate');
    }

    #[DataProvider('routeProvider')]
    public function testAdminCallersReachTheHandlerBodyItself(
        string $name,
        string $verb,
        string $path,
        int $expectedStatus,
        bool $expectResolution,
    ): void {
        $resolved = new ArrayObject();
        $router = $this->gatedRouter($this->adminMiddleware(), $resolved);

        $request = new Request();
        $request->method = $verb;
        $request->path = $path;
        $request->userId = 'admin-1';

        $response = $router->dispatch($request);

        self::assertSame($expectedStatus, $response->statusCode, $name . ' admin arm drifted');
        $body = json_decode($response->body, true);
        self::assertIsArray($body);
        // Gate refusals always carry a `code` key; no handler body does. Its
        // absence is what proves the admin arm reached the handler and did not
        // merely get a different refusal back.
        self::assertArrayNotHasKey('code', $body, $name . ' admin arm never reached the handler body');

        if ($expectResolution) {
            self::assertNotCount(0, $resolved->getArrayCopy(), $name . ' admin arm resolved no manager');
        } else {
            self::assertSame(
                [],
                $resolved->getArrayCopy(),
                $name . ' answered after validation without touching the container',
            );
        }
    }

    public function testMiddlewareResolutionFailureRegistersNoEndpointsAndOnlyLogs(): void
    {
        $this->assertLoaderSwallowsAndRegistersNothing(static function (string $id): mixed {
            if ($id === AdminMiddleware::class) {
                throw new RuntimeException('probe-middleware-unavailable');
            }

            throw new RuntimeException('probe-unexpected-' . $id);
        }, 'probe-middleware-unavailable');
    }

    public function testControllerResolutionFailureRegistersNoEndpointsAndOnlyLogs(): void
    {
        $adminMiddleware = new AdminMiddleware(
            $this->userRepository(),
            $this->createMock(AuditLogger::class),
        );

        $this->assertLoaderSwallowsAndRegistersNothing(
            static function (string $id) use ($adminMiddleware): mixed {
                if ($id === AdminMiddleware::class) {
                    return $adminMiddleware;
                }

                if ($id === AdminLiveTvController::class) {
                    throw new RuntimeException('probe-controller-unavailable');
                }

                throw new RuntimeException('probe-unexpected-' . $id);
            },
            'probe-controller-unavailable',
        );
    }

    private function assertLoaderSwallowsAndRegistersNothing(callable $get, string $needle): void
    {
        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->willReturnCallback($get);

        $logDir = sys_get_temp_dir() . '/phlix-once26-livetv-' . uniqid('', true);
        mkdir($logDir, 0775, true);
        $logFile = $logDir . '/channel.log';
        file_put_contents(
            $logDir . '/logger.php',
            "<?php\nreturn [\n"
            . "    'default' => 'file',\n"
            . "    'handlers' => [\n"
            . "        'file' => [\n"
            . "            'type' => 'stream',\n"
            . "            'path' => " . var_export($logFile, true) . ",\n"
            . "            'level' => 'debug',\n"
            . "        ],\n"
            . "    ],\n"
            . "];\n",
        );
        LoggerFactory::reset();
        LoggerFactory::init($logDir . '/logger.php');

        try {
            $router = new Router($container);
            $this->driveLoadLiveTvAdminRoutes($container, $router);
            $log = (string) file_get_contents($logFile);
        } finally {
            LoggerFactory::reset();
            foreach ([$logFile, $logDir . '/logger.php'] as $scratch) {
                if (is_file($scratch)) {
                    unlink($scratch);
                }
            }
            @rmdir($logDir);
        }

        foreach ($router->getRoutes() as $entries) {
            foreach ($entries as $entry) {
                self::assertFalse(
                    str_starts_with((string) $entry['path'], self::ROUTE_PREFIX),
                    'the loader registered ' . $entry['path'] . ' despite a swallowed Throwable',
                );
            }
        }

        self::assertStringContainsString(
            'routes: admin LiveTV endpoints not registered: ' . $needle,
            $log,
            'the loader catch must log the failure — logged, never silent (M8)',
        );
    }

    private function driveLoadLiveTvAdminRoutes(ContainerInterface $container, Router $router): void
    {
        $app = (new ReflectionClass(Application::class))->newInstanceWithoutConstructor();
        (new ReflectionProperty(Application::class, 'container'))->setValue($app, $container);
        (new ReflectionProperty(Application::class, 'router'))->setValue($app, $router);

        (new ReflectionMethod(Application::class, 'loadLiveTvAdminRoutes'))->invoke($app);
    }

    private function adminMiddleware(): AdminMiddleware
    {
        return new AdminMiddleware($this->userRepository(), $this->createMock(AuditLogger::class));
    }

    private function userRepository(): UserRepository
    {
        $users = $this->createMock(UserRepository::class);
        $users->method('findAdminById')->willReturnCallback(
            static fn (string $id): ?array => $id === 'admin-1'
                ? ['id' => 'admin-1', 'username' => 'admin', 'is_admin' => 1]
                : null,
        );

        return $users;
    }

    /**
     * A Router populated by the REAL loader, with the controller's container
     * side recording every manager lookup so refusals can be proven inert.
     */
    private function gatedRouter(AdminMiddleware $adminMiddleware, ArrayObject $resolved): Router
    {
        $managers = [
            LiveTvManager::class => $this->createMock(LiveTvManager::class),
            ChannelManager::class => $this->createMock(ChannelManager::class),
            GuideManager::class => $this->createMock(GuideManager::class),
            Recorder::class => $this->createMock(Recorder::class),
            SeriesRuleManager::class => $this->createMock(SeriesRuleManager::class),
        ];

        $controller = new AdminLiveTvController(
            $this->recordingContainer($managers, $resolved),
        );

        $loader = $this->createMock(ContainerInterface::class);
        $loader->method('get')->willReturnCallback(
            static fn (string $id): mixed => match ($id) {
                AdminMiddleware::class => $adminMiddleware,
                AdminLiveTvController::class => $controller,
                default => throw new RuntimeException('probe-unexpected-' . $id),
            },
        );

        $router = new Router($loader);
        $this->driveLoadLiveTvAdminRoutes($loader, $router);

        return $router;
    }

    /**
     * @param array<class-string, object> $services
     */
    private function recordingContainer(array $services, ArrayObject $resolved): ContainerInterface
    {
        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->willReturnCallback(
            static function (string $id) use ($services, $resolved): mixed {
                $resolved->append($id);

                return $services[$id] ?? null;
            },
        );

        return $container;
    }

    #[\Override]
    protected function tearDown(): void
    {
        parent::tearDown();
        // 2026-12-16 (PHPUnit 12, CI-serial Server corpus): this file points the logging
        // factory at a temp config; restore the shipped config at every test exit so the
        // next file in the one-process run never resolves a deleted path and belts its
        // zero-handler announcement into an innocent test.
        LoggerFactory::reset();
        LoggerFactory::init(dirname(__DIR__, 6) . '/config/logger.php');
    }
}
