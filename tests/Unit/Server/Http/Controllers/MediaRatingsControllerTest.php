<?php

/**
 * Phlix media server component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Http\Controllers;

use DateTimeImmutable;
use DI\Container;
use DI\ContainerBuilder;
use Phlix\Common\Container\ContainerFactory;
use Phlix\Common\Container\ServiceProviderInterface;
use Psr\Container\ContainerInterface;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Config\JobQueuePaths;
use Phlix\Media\Library\ItemRepository;
use Phlix\Media\Metadata\Rating;
use Phlix\Media\Metadata\RatingService;
use Phlix\Media\Metadata\RatingSource;
use Phlix\Media\Metadata\RatingType;
use Phlix\Server\Http\Controllers\MediaRatingsController;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\Response;
use Phlix\Server\WebPortal\WebPortalRouter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Workerman\MySQL\Connection;

use function DI\factory;

/**
 * S-server-http-11 — MediaRatingsController: production wiring + full behavior.
 *
 * ## The measured hole this file closes
 *
 * {@see MediaRatingsController} existed with every shape spelled out, but
 * `WebPortalServicesProvider` handed `WebPortalRouter` a NULL controller
 * (the arg literally read `null, // MediaRatingsController (not wired in
 * this context)`), so the POST rail answered 503 for the life of the worker
 * on every production container, while the GET rail died even earlier with a
 * signature TypeError at dispatch before reaching the null arm (the bridge
 * was array-only; Router::callHandler invokes (Request, params)) — at the
 * parent the observable pair was 500-for-GET / 503-for-POST. The router's
 * null arm and the openapi registration stayed, which hid the dead end:
 * nothing on the test battery drove the provider, so no gate ever observed
 * the 503-vs-served difference.
 *
 * ## What is pinned here, at two different strengths
 *
 *  - **Behavior pins** (green before and after — they pin the prescribed
 *    response shapes): all five createRating arms, the happy upsert call
 *    shape (RatingSource::User / RatingType::User / null votes), the numeric
 *    string coercion, both range boundaries, and the getRatings map/empty
 *    list contract (unknown item is an empty list, NOT a 404).
 *  - **Production-wiring pins** (red at the parent commit, green at this
 *    one): the WebPortalRouter the PRODUCTION container resolves must carry a
 *    non-null MediaRatingsController, built from the container's own
 *    ItemRepository, and dispatching GET /api/v1/media/{id}/ratings through
 *    that resolved router must serve the real envelope, not the 503. Strip
 *    the provider wiring back to null and both pins redden by name.
 *
 * The router's null arm is NOT deleted: WebPortalRouterUnwiredServiceCopyTest
 * pins it as the degraded-build posture (31 named surfaces), and the
 * WirePathGuard manifest pins the route strings — neither moves, because this
 * commit changes no registration and no router source.
 */
final class MediaRatingsControllerTest extends TestCase
{
    private string $tempDir = '';
    private string $loggerConfigPath = '';
    /** @var array<string, mixed> */
    private array $baseConfig = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        // Force the production path (stream handler on a temp file) for every
        // logger-creating call under test.
        LoggerFactory::reset();
        // 2026-12-16 (PHPUnit 12, CI-serial Server corpus): a bare reset here left
        // the factory uninitialized; the next LoggerFactory::get() in this one-process
        // run belted its once-014 announcement into that test's captured output.
        // Restore the shipped config at the boundary: deterministic file-start, no fallback.
        LoggerFactory::init(dirname(__DIR__, 5) . '/config/logger.php');
        $this->tempDir = sys_get_temp_dir() . '/phlix_http11_' . uniqid('', true);
        @mkdir($this->tempDir, 0775, true);
        $logFile = $this->tempDir . '/app.log';
        $this->loggerConfigPath = $this->tempDir . '/logger.php';
        $loggerPhp = "<?php\nreturn ['default' => 'file', 'handlers' => ['file' => "
            . "['type' => 'stream', 'path' => " . var_export($logFile, true)
            . ", 'level' => 'debug']]];";
        file_put_contents($this->loggerConfigPath, $loggerPhp);
        $this->baseConfig = [
            'logger_config_path' => $this->loggerConfigPath,
            'db_config_path' => null,
        ];
    }

    #[\Override]
    protected function tearDown(): void
    {
        // S439 cross-talk: MediaServicesProvider::register() may have run and
        // created the default job-queue dirs during container build. Remove any
        // empty ones so sibling server suites see the pristine absence they expect.
        foreach (['media_asset', 'similarity'] as $name) {
            $dir = JobQueuePaths::dir($name);
            if (is_dir($dir)) {
                $files = glob($dir . '/*');
                foreach (is_array($files) ? $files : [] as $file) {
                    @unlink($file);
                }
                @rmdir($dir);
            }
        }

        parent::tearDown();
        LoggerFactory::reset();
        // 2026-12-16 (PHPUnit 12, CI-serial Server corpus): a bare reset here left
        // the factory uninitialized; the next LoggerFactory::get() in this one-process
        // run belted its once-014 announcement into that test's captured output.
        // Restore the shipped config at the boundary: deterministic file-start, no fallback.
        LoggerFactory::init(dirname(__DIR__, 5) . '/config/logger.php');
        $scratchFiles = glob($this->tempDir . '/*');
        foreach (is_array($scratchFiles) ? $scratchFiles : [] as $f) {
            @unlink($f);
        }
        @rmdir($this->tempDir);
    }

    // -----------------------------------------------------------------
    // Fixtures
    // -----------------------------------------------------------------

    private function makeRating(
        int $id,
        string $itemId,
        RatingSource $source,
        RatingType $type,
        float $score,
        ?int $votes
    ): Rating {
        $createdAt = new DateTimeImmutable('2026-01-01 00:00:00');
        $updatedAt = new DateTimeImmutable('2026-01-02 00:00:00');
        return new Rating($id, $itemId, $source, $type, $score, $votes, $createdAt, $updatedAt);
    }

    private function controller(ItemRepository $items, RatingService $ratings): MediaRatingsController
    {
        return new MediaRatingsController($items, $ratings);
    }

    private function signedRequest(array $body): Request
    {
        $request = new Request();
        $request->method = 'POST';
        $request->path = '/api/v1/media/m1/ratings';
        $request->userId = 'u1';
        $request->body = $body;

        return $request;
    }

    /**
     * @return array<string, mixed>
     */
    private function body(Response $response): array
    {
        $decoded = json_decode($response->body, true);
        $this->assertIsArray($decoded, 'the response body must be a JSON object');

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * The full production container (mirrors ContainerFactoryTest /
     * ThemeEndpointsReachabilityTest — later definitions win, so the DB is a
     * mock and the optional RatingService override reaches the provider
     * factory's own $c->get(RatingService::class) leg).
     */
    private function containerWithMockedDb(?RatingService $ratingService = null): ContainerInterface
    {
        $mockConnection = $this->createMock(Connection::class);

        $providers = ContainerFactory::defaultProviders();
        $providers[] = new class ($mockConnection, $ratingService) implements ServiceProviderInterface {
            public function __construct(
                private readonly Connection $connection,
                private readonly ?RatingService $ratingService,
            ) {
            }

            /**
             * @param ContainerBuilder<Container> $builder
             * @param array<string, mixed>        $appConfig
             */
            #[\Override]
            public function register(ContainerBuilder $builder, array $appConfig): void
            {
                $connection = $this->connection;
                $ratings = $this->ratingService;

                $definitions = [Connection::class => factory(static fn (): Connection => $connection)];
                if ($ratings !== null) {
                    $definitions[RatingService::class] = factory(static fn (): RatingService => $ratings);
                }

                $builder->addDefinitions($definitions);
            }
        };

        return ContainerFactory::create($this->baseConfig, $providers);
    }

    private function readPrivate(object $target, string $property): mixed
    {
        $prop = (new ReflectionClass($target))->getProperty($property);

        return $prop->getValue($target);
    }

    // -----------------------------------------------------------------
    // 1. getRatings — the public rail
    // -----------------------------------------------------------------

    public function testGetRatingsMapsEachRatingThroughTheVoToArray(): void
    {
        $rows = [
            $this->makeRating(1, 'm1', RatingSource::Tmdb, RatingType::Average, 7.2, 31),
            $this->makeRating(2, 'm1', RatingSource::Imdb, RatingType::Average, 6.4, null),
        ];

        $ratings = $this->createMock(RatingService::class);
        $ratings->method('findByMediaItem')->with('m1')->willReturn($rows);

        $controller = $this->controller($this->createMock(ItemRepository::class), $ratings);
        $result = $controller->getRatings(['id' => 'm1']);

        $this->assertSame([
            [
                'id' => 1,
                'mediaItemId' => 'm1',
                'source' => 'tmdb',
                'type' => 'average',
                'score' => 7.2,
                'votes' => 31,
            ],
            [
                'id' => 2,
                'mediaItemId' => 'm1',
                'source' => 'imdb',
                'type' => 'average',
                'score' => 6.4,
                'votes' => null,
            ],
        ], $result, 'getRatings must serialize each Rating through its VO toArray()'
            . ' — the wire row shape is clients-facing');
    }

    public function testGetRatingsAnswersAnEmptyListForAnUnknownItem(): void
    {
        $ratings = $this->createMock(RatingService::class);
        $ratings->method('findByMediaItem')->willReturn([]);

        $this->assertSame(
            [],
            $this->controller($this->createMock(ItemRepository::class), $ratings)->getRatings(['id' => 'missing']),
            'an item with no ratings rows is an empty list, NOT a 404 — the public rail'
            . ' is caching-friendly and does not leak item existence'
        );
    }

    // -----------------------------------------------------------------
    // 2. createRating — the five rejection arms
    // -----------------------------------------------------------------

    public function testCreateRatingRejectsAnAnonymousRequest(): void
    {
        $request = new Request();
        $request->method = 'POST';
        $request->path = '/api/v1/media/m1/ratings';

        $response = $this->controller($this->createMock(ItemRepository::class), $this->createMock(RatingService::class))
            ->createRating($request, ['id' => 'm1']);

        $this->assertSame(401, $response->statusCode);
        $this->assertSame(
            ['error' => 'Unauthorized'],
            $this->body($response),
            'flat {error} envelope — byte-identical contract, no new codes'
        );
    }

    public function testCreateRatingRejectsAnEmptyItemId(): void
    {
        $response = $this->controller($this->createMock(ItemRepository::class), $this->createMock(RatingService::class))
            ->createRating($this->signedRequest(['score' => 8.5]), ['id' => '']);

        $this->assertSame(400, $response->statusCode);
        $this->assertSame(['error' => 'Media item ID is required'], $this->body($response));
    }

    public function testCreateRatingRejectsAnUnknownItem(): void
    {
        $items = $this->createMock(ItemRepository::class);
        $items->method('findById')->with('missing')->willReturn(null);

        $response = $this->controller($items, $this->createMock(RatingService::class))
            ->createRating($this->signedRequest(['score' => 8.5]), ['id' => 'missing']);

        $this->assertSame(404, $response->statusCode);
        $this->assertSame(['error' => 'Item not found'], $this->body($response));
    }

    public function testCreateRatingRejectsAMissingOrNonNumericScore(): void
    {
        $items = $this->createMock(ItemRepository::class);
        $items->method('findById')->willReturn(['id' => 'm1']);

        foreach ([[], ['score' => 'abc']] as $body) {
            $response = $this->controller($items, $this->createMock(RatingService::class))
                ->createRating($this->signedRequest($body), ['id' => 'm1']);

            $encoded = json_encode($body);
            $label = is_string($encoded) ? $encoded : '?';
            $this->assertSame(400, $response->statusCode, 'body ' . $label . ' must be a 400');
            $this->assertSame(['error' => 'Score is required and must be numeric'], $this->body($response));
        }
    }

    public static function outOfRangeScores(): array
    {
        return ['below zero' => [-0.1], 'above ten' => [10.1]];
    }

    #[DataProvider('outOfRangeScores')]
    public function testCreateRatingRejectsAnOutOfRangeScore(float $score): void
    {
        $items = $this->createMock(ItemRepository::class);
        $items->method('findById')->willReturn(['id' => 'm1']);

        $response = $this->controller($items, $this->createMock(RatingService::class))
            ->createRating($this->signedRequest(['score' => $score]), ['id' => 'm1']);

        $this->assertSame(400, $response->statusCode);
        $this->assertSame(['error' => 'Score must be between 0.0 and 10.0'], $this->body($response));
    }

    // -----------------------------------------------------------------
    // 3. createRating — the happy path
    // -----------------------------------------------------------------

    public function testCreateRatingUpsertsAsUserSourceAndTypeWithNullVotes(): void
    {
        $items = $this->createMock(ItemRepository::class);
        $items->method('findById')->with('m1')->willReturn(['id' => 'm1']);

        $ratings = $this->createMock(RatingService::class);
        $ratings->expects($this->once())->method('upsert')
            ->with('m1', RatingSource::User, RatingType::User, 8.5, null)
            ->willReturn($this->makeRating(9, 'm1', RatingSource::User, RatingType::User, 8.5, null));

        $response = $this->controller($items, $ratings)
            ->createRating($this->signedRequest(['score' => 8.5]), ['id' => 'm1']);

        $this->assertSame(200, $response->statusCode);
        $this->assertSame(
            ['message' => 'Rating saved'],
            $this->body($response),
            'the success envelope is a bare {message} object — adding a key or wrapping'
            . ' breaks the clients written against it'
        );
    }

    public static function acceptedScores(): array
    {
        return [
            'stringified numeric' => ['8.5', 8.5],
            'lower boundary' => [0.0, 0.0],
            'upper boundary' => [10.0, 10.0],
        ];
    }

    /**
     * The coercion arm (is_numeric + (float) cast) and the closed interval:
     * '8.5' must persist as 8.5, and both boundaries must pass.
     */
    #[DataProvider('acceptedScores')]
    public function testCreateRatingAcceptsNumericStringsAndBothBoundaries(
        int | float | string $raw,
        float $expected
    ): void {
        $items = $this->createMock(ItemRepository::class);
        $items->method('findById')->willReturn(['id' => 'm1']);

        $ratings = $this->createMock(RatingService::class);
        $ratings->expects($this->once())->method('upsert')
            ->with('m1', RatingSource::User, RatingType::User, $expected, null)
            ->willReturn($this->makeRating(10, 'm1', RatingSource::User, RatingType::User, $expected, null));

        $response = $this->controller($items, $ratings)
            ->createRating($this->signedRequest(['score' => $raw]), ['id' => 'm1']);

        $this->assertSame(200, $response->statusCode);
    }

    // -----------------------------------------------------------------
    // 4. Production wiring pins — RED at the parent commit
    // -----------------------------------------------------------------

    /**
     * The provider factory used to pass the router `null` for this slot, so
     * the resolved production router answered 503 on both ratings rails for
     * the life of the worker despite the endpoints being spec'd and
     * registered. That dead end is the finding; this is its pin.
     */
    public function testTheProductionContainerWiresTheMediaRatingsController(): void
    {
        $container = $this->containerWithMockedDb();

        $router = $container->get(WebPortalRouter::class);
        $this->assertInstanceOf(WebPortalRouter::class, $router);

        $controller = $this->readPrivate($router, 'mediaRatingsController');
        $this->assertInstanceOf(
            MediaRatingsController::class,
            $controller,
            'WebPortalServicesProvider must hand the router a REAL MediaRatingsController'
            . ' — a null here means both spec\'d ratings endpoints answer 503 forever'
            . ' (S-server-http-11, finding phlix-server-http-014)'
        );

        // Identity, not just type: the controller shares the container-scoped
        // ItemRepository (one resolution graph, visible to any future
        // per-request memoization on that service).
        $this->assertSame(
            $container->get(ItemRepository::class),
            $this->readPrivate($controller, 'itemRepository'),
            'the wired controller must reuse the container ItemRepository, not a fresh one'
        );
        $this->assertInstanceOf(RatingService::class, $this->readPrivate($controller, 'ratingService'));
    }

    /**
     * End-to-end over the PRODUCTION graph: dispatch the GET rail through the
     * container-resolved router and assert the served envelope. At the parent
     * this dispatch fails with the array-only signature TypeError (the Request
     * lands in $params at Router::callHandler and never reaches any arm); with
     * the union signature restored but a null wiring — the intermediate this
     * pin guards against regressing — it dispatches to the 503 copy ({"error":
     * "Ratings isn't available on this server..."}) and the assertion below
     * convicts exactly that response.
     */
    public function testTheRatingsRailIsServedThroughTheProductionRouterDispatch(): void
    {
        $rating = $this->makeRating(3, 'm-e2e', RatingSource::Tmdb, RatingType::Average, 7.5, 128);

        $ratingService = $this->createMock(RatingService::class);
        $ratingService->method('findByMediaItem')->with('m-e2e')->willReturn([$rating]);

        $container = $this->containerWithMockedDb($ratingService);

        /** @var WebPortalRouter $router */
        $router = $container->get(WebPortalRouter::class);

        $request = new Request();
        $request->method = 'GET';
        $request->path = '/api/v1/media/m-e2e/ratings';

        $response = $router->dispatch($request);

        $this->assertSame(
            200,
            $response->statusCode,
            'GET /api/v1/media/{id}/ratings must be SERVED through the production router'
            . ' graph. A 503 here means the provider wiring regressed to the dead null'
            . ' arm (S-server-http-11).'
        );
        $this->assertSame(
            [
                'ratings' => [
                    [
                        'id' => 3,
                        'mediaItemId' => 'm-e2e',
                        'source' => 'tmdb',
                        'type' => 'average',
                        'score' => 7.5,
                        'votes' => 128,
                    ],
                ],
            ],
            $this->body($response),
            'the served envelope is the bare {ratings:[…]} list of VO rows — the router wraps, the controller maps'
        );
    }
}
