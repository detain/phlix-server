<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Workerman;

use DI\ContainerBuilder;
use Phlix\Auth\AuthManager;
use Phlix\Auth\UserProfileManager;
use Phlix\Auth\UserRepository;
use Phlix\Auth\WatchHistory;
use Phlix\Common\Container\ContainerFactory;
use Phlix\Common\Container\ServiceProviderInterface;
use Phlix\Common\Database\ConnectionPool;
use Phlix\Common\Logger\AuditLogger;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Media\Library\ItemRepository;
use Phlix\Media\Library\LibraryManager;
use Phlix\Media\Markers\MarkerService;
use Phlix\Media\Markers\PlaybackMarkerService;
use Phlix\Media\Transcoding\SegmentProcessRegistry;
use Phlix\Server\Core\Application;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\RequestAuthenticator;
use Phlix\Server\Http\Response;
use Phlix\Server\Http\Router;
use Phlix\Server\WebPortal\WebPortalRouter;
use Phlix\Server\Workerman\HttpHandler;
use Phlix\Session\PlaybackController;
use Phlix\Session\SessionManager;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Workerman\Connection\TcpConnection;
use Workerman\MySQL\Connection;
use Workerman\Protocols\Http\Request as WorkermanRequest;

use function DI\factory;

/**
 * S-server-once-24 (r2 cure) — the composed fall-through shape pins.
 *
 * ## The hole this file closes
 *
 * S-server-once-24 deleted the nine shadowed route registrations the portal
 * router carried beside Application's (see the class docs on
 * {@see \Phlix\Tests\Unit\Server\Contracts\OpenapiSpecCurrencyTest} and
 * {@see WebPortalRouter::registerRoutes()}). The registry arithmetic proved
 * the set of served (verb, path) pairs was unchanged, but the r1 review
 * measured that the composed RESPONSE on a miss had shifted: `HttpHandler`
 * dispatched Application first, and a handler-specific 404/405 verdict from a
 * pair Application registers was DISCARDED whenever the portal table answered
 * its own generic miss — so `DELETE /api/v1/media/{id}` on a missing item
 * served the portal's 405 (`GET` claims the pattern) instead of the owner's
 * 404 `{"error":"Item not found"}`, and six more pairs lost their specific
 * envelopes the same way.
 *
 * ## The shipped doctrine these pins lock in
 *
 * A 404/405 answered by a route the Application table REGISTERS for the exact
 * (method, path) is the handler's own verdict and TERMINAL
 * (`Router::hasRouteFor` gate in `HttpHandler::__invoke`). The portal table
 * is consulted only for pairs Application does not register at all — the
 * M-SERVER-52 doctrine in `HttpHandler`'s comments, now stated as
 * registration-strict rather than path-loose. The survivor bodies below are
 * the real handlers' miss envelopes, cited at their emitting line; the
 * composition rule is what this file exercises, not the handler internals
 * (each cited controller pins its own bytes in its own suite).
 *
 * ## Why the ownership side is REAL
 *
 * `hasRouteFor` is asked of the composed production `Application` router
 * (same ContainerFactory recipe as ComposedRouteInventoryTest), so an
 * accidental un-registration of any pinned pair reddens the ownership census
 * here rather than silently downgrading a terminal answer to a fall-through.
 * The application double's `dispatch()` supplies the miss envelope (running
 * the real controller would need a live MySQL); the portal side IS the real
 * container-composed `WebPortalRouter`, so a pair that started being
 * terminal while NOT Application-registered — the M-SERVER-52 class —
 * surfaces as the wrong status line here.
 */
final class HttpHandlerAppOwnedMissTest extends TestCase
{
    /**
     * The seven tuples whose composed miss shape the r1 landing regressed,
     * mapped to the miss envelope the SURVIVING Application-side registration
     * emits (literal cited). All are 404 `errorPlain`-shape JSON bodies.
     */
    private const APP_MISS_SHAPES = [
        // MediaItemController::delete — src/Server/Http/Controllers/MediaItemController.php:335
        'DELETE /api/v1/media/999999' => ['status' => 404, 'body' => ['error' => 'Item not found']],
        // LibraryController::show — src/Server/Http/Controllers/LibraryController.php:514
        'GET /api/v1/libraries/no-such-lib' => ['status' => 404, 'body' => ['error' => 'Library not found']],
        // MediaPosterController::list — src/Server/Http/Controllers/MediaPosterController.php:116
        'GET /api/v1/media/999999/posters' => ['status' => 404, 'body' => ['error' => 'Item not found']],
        // MediaPosterController::set — src/Server/Http/Controllers/MediaPosterController.php:227
        'PUT /api/v1/media/999999/poster' => ['status' => 404, 'body' => ['error' => 'Item not found']],
        // TranscodeController::start — src/Server/Http/Controllers/TranscodeController.php:101
        'POST /api/v1/media/999999/transcode' => ['status' => 404, 'body' => ['error' => 'Item not found']],
        // TranscodeController::status — src/Server/Http/Controllers/TranscodeController.php:242/:248
        'GET /api/v1/transcode/no-such-job/status' => ['status' => 404, 'body' => ['error' => 'Job not found']],
        // CollectionController::show (Option-A 404 contract) — src/Server/Http/Controllers/CollectionController.php:1059
        'GET /api/v1/collections/00000000-0000-4000-8000-000000000000' => ['status' => 404, 'body' => ['error' => 'Collection not found']],
    ];

    private string $tempDir = '';
    private string $loggerConfigPath = '';
    private string $publicRoot = '';
    private Router $appRouter;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        LoggerFactory::reset();
        // 2026-12-16 (PHPUnit 12, CI-serial Server corpus): a bare reset here left
        // the factory uninitialized; the next LoggerFactory::get() in this one-process
        // run belted its once-014 announcement into that test's captured output.
        // Restore the shipped config at the boundary: deterministic file-start, no fallback.
        LoggerFactory::init(dirname(__DIR__, 4) . '/config/logger.php');

        $this->tempDir = sys_get_temp_dir() . '/phlix_once24_' . uniqid('', true);
        mkdir($this->tempDir, 0775, true);
        $this->loggerConfigPath = $this->tempDir . '/logger.php';
        file_put_contents(
            $this->loggerConfigPath,
            "<?php\nreturn [\n"
            . "    'default' => 'file',\n"
            . "    'handlers' => [\n"
            . "        'file' => [\n"
            . "            'type' => 'stream',\n"
            . "            'path' => " . var_export($this->tempDir . '/app.log', true) . ",\n"
            . "            'level' => 'debug',\n"
            . "        ],\n"
            . "    ],\n"
            . "];\n"
        );

        $this->publicRoot = sys_get_temp_dir() . '/phlix_once24_root_' . uniqid('', true);
        mkdir($this->publicRoot, 0775, true);

        $this->appRouter = $this->composeApplication()->getRouter();
        $this->assertGreaterThan(
            100,
            count($this->appRouter->getRoutes()['GET'] ?? []),
            'ANTI-VACUITY: the composed Application router registered almost no GET '
            . 'routes, so the ownership assertions below would be comparing against an '
            . 'empty table. The container recipe broke.'
        );
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach (['media_asset', 'similarity'] as $sharedQueueName) {
            $sharedDir = \Phlix\Config\JobQueuePaths::dir($sharedQueueName);
            if (is_dir($sharedDir)) {
                foreach (glob($sharedDir . '/*') ?: [] as $queued) {
                    @unlink($queued);
                }
                @rmdir($sharedDir);
            }
        }
        LoggerFactory::reset();
        // 2026-12-16 (PHPUnit 12, CI-serial Server corpus): a bare reset here left
        // the factory uninitialized; the next LoggerFactory::get() in this one-process
        // run belted its once-014 announcement into that test's captured output.
        // Restore the shipped config at the boundary: deterministic file-start, no fallback.
        LoggerFactory::init(dirname(__DIR__, 4) . '/config/logger.php');
        foreach (glob($this->tempDir . '/*') ?: [] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        if (is_dir($this->tempDir)) {
            rmdir($this->tempDir);
        }
        if (is_dir($this->publicRoot)) {
            rmdir($this->publicRoot);
        }
        parent::tearDown();
    }

    // -----------------------------------------------------------------
    // Ownership: the composed production table registers exactly these
    // -----------------------------------------------------------------

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function ownedMissProvider(): array
    {
        $cases = [];
        foreach (array_keys(self::APP_MISS_SHAPES) as $key) {
            [$method, $path] = explode(' ', $key, 2);
            $cases[$key] = [$method, $path];
        }

        return $cases;
    }

    #[DataProvider('ownedMissProvider')]
    public function testTheSurvivorRegistrationIsOwnedByTheApplicationTable(string $method, string $path): void
    {
        $this->assertTrue(
            $this->appRouter->hasRouteFor($method, $path),
            "the composed Application router no longer registers {$method} {$path}; "
            . 'this test pins the SURVIVOR of the shadow-rail deletion — if the '
            . 'registration moved, re-anchor it here rather than deleting the pin.'
        );
    }

    public function testHasRouteForAnswersRegistrationStrictly(): void
    {
        // Static hit, parametric hit.
        $this->assertTrue($this->appRouter->hasRouteFor('GET', '/api/v1/libraries/no-such-lib'));
        // Unregistered VERB on a claimed path must be false: the Application
        // table registers no GET /api/v1/media/{id} (the portal owns it) even
        // though DELETE on that pattern exists. This is the M-SERVER-52 leg.
        $this->assertFalse($this->appRouter->hasRouteFor('GET', '/api/v1/media/999999'));
        // No HEAD→GET aliasing: fallback is a dispatch behavior, not a registration.
        $this->assertFalse($this->appRouter->hasRouteFor('HEAD', '/api/v1/media/999999/transcode'));
        // Whole-table miss.
        $this->assertFalse($this->appRouter->hasRouteFor('GET', '/api/v1/__no_such_rail__'));
    }

    // -----------------------------------------------------------------
    // Composition: the owned miss is what reaches the wire
    // -----------------------------------------------------------------

    #[DataProvider('ownedMissProvider')]
    public function testTheAppOwnedMissEnvelopeIsWhatTheComposedSurfaceServes(string $method, string $path): void
    {
        $shape = self::APP_MISS_SHAPES["{$method} {$path}"];
        $wire = $this->wireFor($method, $path);

        $this->assertStringStartsWith(
            "HTTP/1.1 {$shape['status']} ",
            $wire,
            "{$method} {$path}: the composed surface answered a different status than the "
            . 'Application handler registers for the miss.'
        );
        foreach ($shape['body'] as $key => $value) {
            $this->assertStringContainsString(
                '"' . $key . '":"' . $value . '"',
                $wire,
                "{$method} {$path}: the survivor handler's own miss envelope ({$value}, see its "
                . 'cited line in APP_MISS_SHAPES) must be what reaches the wire — a portal '
                . 'generic 404/405 overriding it here is exactly the regression S-server-once-24 r1 measured.'
            );
        }
        $this->assertStringNotContainsString(
            'The requested resource was not found.',
            $wire,
            "{$method} {$path}: an unowned generic portal 404 body surfaced on an Application-registered pair."
        );
    }

    public function testTheMissingItemDeleteStaysAHandlerMissNotAPortalMethodMismatch(): void
    {
        // The single worst flip of the r1 landing: with the portal's DELETE rail
        // gone, its kept GET pattern matched the path and the composed answer
        // became a 405 Method Not Allowed — a lying verb list — instead of the
        // Application handler's 404. Pin the exact wire shape.
        $wire = $this->wireFor('DELETE', '/api/v1/media/999999');

        $this->assertStringStartsWith('HTTP/1.1 404 ', $wire);
        $this->assertStringNotContainsString('Method Not Allowed', $wire, 'the DELETE miss flipped to 405 again');
        $this->assertStringNotContainsString('Allow:', $wire);
    }

    // -----------------------------------------------------------------
    // Preservation: what the fall-through is FOR still falls through
    // -----------------------------------------------------------------

    public function testThePortalStillServesTheUnregisteredGetOfAnAppOwnedDeletePath(): void
    {
        // M-SERVER-52's live example: the Application table owns the DELETE
        // pair but not GET /api/v1/media/{id} — the portal rail (kept by
        // S-server-once-24) must still answer. Anonymous, its auth group
        // speaks first, which is still unmistakably the PORTAL's voice (the
        // Application double below would have said 405 for this pair).
        $wire = $this->wireFor('GET', '/api/v1/media/999999');

        $this->assertStringStartsWith('HTTP/1.1 401 ', $wire, 'the kept portal rail stopped answering');
    }

    public function testThePortalStillServesRailsTheApplicationTableNeverRegisters(): void
    {
        // POST /api/v1/music/scan lives ONLY on the portal (admin group). The
        // application double answers the generic table-miss 404; the composed
        // wire must carry the portal admin gate's answer, never that 404.
        $wire = $this->wireFor('POST', '/api/v1/music/scan');

        $this->assertMatchesRegularExpression(
            '#^HTTP/1\.1 40[13] #',
            $wire,
            'the portal-only admin rail must answer a request the Application table does not own at all.'
        );
    }

    public function testAnApiPathNeitherTableOwnsReachesThePortalGenericMiss(): void
    {
        // The pure both-miss leg: Application's double answers the generic
        // table-miss 404 for an unregistered pair, the portal 404s too, and
        // the PRE-CURE restore rule (portal wins on both-miss unless the app
        // 405-restoration applies) left the portal body on the wire — the
        // cure must not have changed anything for wholly unknown /api/ paths.
        $wire = $this->wireFor('GET', '/api/v1/__no_such_rail__');

        $this->assertStringStartsWith('HTTP/1.1 404 ', $wire);
        $this->assertStringContainsString('The requested resource was not found.', $wire);
    }

    // -----------------------------------------------------------------
    // Harness
    // -----------------------------------------------------------------

    private function composeApplication(): Application
    {
        $connection = $this->createMock(Connection::class);

        $providers = ContainerFactory::defaultProviders();
        $providers[] = new class ($connection) implements ServiceProviderInterface {
            public function __construct(private Connection $connection)
            {
            }

            #[\Override]
            public function register(ContainerBuilder $builder, array $appConfig): void
            {
                $connection = $this->connection;

                $builder->addDefinitions([
                    Connection::class => factory(static fn (): Connection => $connection),
                ]);
            }
        };

        $container = ContainerFactory::create([
            'logger_config_path' => $this->loggerConfigPath,
            'db_config_path' => null,
        ], $providers);

        $pool = $this->createMock(ConnectionPool::class);
        $pool->method('getPooledConnection')->willReturn($connection);

        return new Application($container, ['hub' => ['config_dir' => $this->tempDir]], $pool);
    }

    /**
     * An Application double whose router IS the composed production one and
     * whose dispatch() answers each registered pair with the real handler's
     * cited miss envelope (see class docblock for why dispatch is doubled).
     */
    private function appWithRealRouter(): Application
    {
        $application = $this->createMock(Application::class);
        $application->method('getRouter')->willReturn($this->appRouter);
        $application->method('dispatch')->willReturnCallback(
            function (Request $request): Response {
                $key = $request->method . ' ' . $request->path;
                if (isset(self::APP_MISS_SHAPES[$key])) {
                    $shape = self::APP_MISS_SHAPES[$key];

                    return (new Response())->status($shape['status'])->json($shape['body']);
                }
                if ($request->method === 'GET' && preg_match('#^/api/v1/media/[^/]+$#', $request->path) === 1) {
                    // The composed Application router answers GET on the
                    // DELETE-registered pattern with its own 405 (M-SERVER-52).
                    return (new Response())->status(405)->header('Allow', 'DELETE')->json([
                        'error' => 'Method Not Allowed',
                        'message' => 'The requested resource does not support GET (allowed: DELETE).',
                    ]);
                }

                return (new Response())->status(404)->json([
                    'error' => 'Not Found',
                    'message' => 'The requested resource was not found.',
                ]);
            }
        );

        return $application;
    }

    /**
     * A TcpConnection double that records every raw send.
     *
     * @param list<mixed> $sent
     */
    private function makeConnection(array &$sent): TcpConnection
    {
        $sent = [];
        $connection = $this->createMock(TcpConnection::class);
        $connection->bytesRead = 0;
        $connection->bytesWritten = 0;
        $connection->method('send')->willReturnCallback(
            static function (mixed $data) use (&$sent): bool {
                $sent[] = $data;

                return true;
            }
        );

        return $connection;
    }

    private function makeHandler(): HttpHandler
    {
        $registry = new SegmentProcessRegistry();
        $portal = $this->makePortal();

        $container = $this->createMock(ContainerInterface::class);
        $container->method('get')->willReturnCallback(
            static function (string $id) use ($registry, $portal): mixed {
                if ($id === SegmentProcessRegistry::class) {
                    return $registry;
                }
                if ($id === WebPortalRouter::class) {
                    return $portal;
                }
                throw new RuntimeException('unexpected container get: ' . $id);
            }
        );
        $container->method('has')->willReturnCallback(
            static fn (string $id): bool => $id === SegmentProcessRegistry::class || $id === WebPortalRouter::class
        );

        return new HttpHandler(
            $container,
            new RequestAuthenticator($this->createMock(AuthManager::class)),
            $this->publicRoot,
            $this->appWithRealRouter(),
            null,
        );
    }

    /** The real container-composed portal router (WebPortalRouterWirePathGuardTest recipe). */
    private function makePortal(): WebPortalRouter
    {
        $watchHistory = $this->createMock(WatchHistory::class);
        $watchHistory->method('getNextUp')->willReturn([]);

        $libraryManager = $this->createMock(LibraryManager::class);
        $libraryManager->method('getAllLibraries')->willReturn([]);

        $itemRepository = $this->createMock(ItemRepository::class);
        $itemRepository->method('countByType')->willReturn(0);
        $itemRepository->method('findById')->willReturn(null);

        $playback = $this->createMock(PlaybackController::class);
        $playback->method('getContinueWatching')->willReturn([]);
        $playback->method('getRecentlyWatched')->willReturn([]);

        $userRepository = $this->createMock(UserRepository::class);
        $userRepository->method('findById')->willReturn(['id' => 'u1', 'is_admin' => 1]);

        $profileManager = $this->createMock(UserProfileManager::class);
        $profileManager->method('getActiveProfile')->willReturn(['id' => 'p1']);
        $profileManager->method('getActiveRatingFilter')->willReturn(null);

        return new WebPortalRouter(
            $libraryManager,
            $itemRepository,
            $this->createMock(SessionManager::class),
            $playback,
            $this->createMock(AuthManager::class),
            $this->createMock(PlaybackMarkerService::class),
            $this->createMock(MarkerService::class),
            null,
            $userRepository,
            $watchHistory,
            $profileManager,
            null,
            null,
            $this->createMock(AuditLogger::class),
        );
    }

    /** Drive one raw request end to end and return the single response bytes. */
    private function wireFor(string $method, string $path): string
    {
        $sent = [];
        $connection = $this->makeConnection($sent);
        $handler = $this->makeHandler();

        $raw = "{$method} {$path} HTTP/1.1\r\n" . "Host: localhost\r\n" . "Content-Length: 0\r\n\r\n";
        $handler->__invoke($connection, new WorkermanRequest($raw));

        $this->assertCount(1, $sent, 'exactly one response must reach the connection');

        return (string) $sent[0];
    }
}
