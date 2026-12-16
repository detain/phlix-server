<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Core;

use DI\ContainerBuilder;
use PHPUnit\Framework\TestCase;
use Phlix\Auth\UserProfileManager;
use Phlix\Common\Container\ContainerFactory;
use Phlix\Common\Container\ServiceProviderInterface;
use Phlix\Common\Database\ConnectionPool;
use Phlix\Common\Logger\AuditLogger;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Media\Library\ItemRepository;
use Phlix\Media\Library\RatingGate;
use Phlix\Server\Core\Application;
use Phlix\Server\Http\Controllers\MediaItemController;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\RequestContext;
use Phlix\Server\Http\Response;
use Phlix\Server\Http\Router;
use Psr\Container\NotFoundExceptionInterface;
use ReflectionClass;
use ReflectionProperty;
use Workerman\MySQL\Connection;

use function DI\factory;

/**
 * R18-01 — the A-Z bucket route (`GET /api/v1/media/index`) must fail CLOSED
 * when the parental RatingGate cannot be resolved.
 *
 * ## The defect this pins shut
 *
 * The hunk above the catch promises "an unidentified request gets a deny-all
 * cap (S235)" — yet the catch arm left `$paramsArr` UNcapped whenever the gate
 * itself exploded (container/DB failure inside RatingGate resolution). A
 * transient settings/DB fault therefore widened the visible catalogue to every
 * rating for capped accounts: the exact rows the SQL predicate exists to hide.
 * The fix degrades the catch to `RatingGate::denyAll()` — the same array
 * `resolveFilterForUser('')` answers with — so a broken gate is indistinguishable
 * from the strictest cap, never from no cap.
 *
 * ## Harness posture
 *
 * Production route table (mirrors ServersAndJobsAuthGateTest): a real
 * `Application` over `ContainerFactory::defaultProviders()` with MySQL doubled;
 * the LAST provider overrides `ItemRepository` (capture fake) and `RatingGate`
 * (per-test definition). The handler closure is invoked directly — the same
 * unit of behaviour the router runs post-middleware — because the global
 * AccessScheduleMiddleware cannot authenticate a doubled DB in this harness
 * (same documented limit S437/ServersAndJobs record).
 *
 * Three arms pinned: resolved cap threads through unchanged; a null (permissive
 * / admin) resolution stays uncapped; a THROWING gate now carries the deny-all
 * pair into valueBuckets().
 */
final class ApplicationIndexBucketsFailClosedTest extends TestCase
{
    private const INDEX_PATH = '/api/v1/media/index';

    private string $tempDir = '';
    private string $loggerConfigPath = '';

    /** @var array<string, mixed>|null params captured from the last valueBuckets() call */
    private ?array $capturedParams = null;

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
        RequestContext::setUserId(null);
        RequestContext::setProfileId(null);
        $this->capturedParams = null;

        $this->tempDir = sys_get_temp_dir() . '/phlix_r1801_' . uniqid('', true);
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
    }

    #[\Override]
    protected function tearDown(): void
    {
        // Container graph resolution constructs MediaAssetJobStore /
        // SimilarityJobStore through MediaServicesProvider factories, which mint
        // the shared queue dirs (repo var/jobs/ since R14-14). Sweep so the suite leaves zero residue
        // (same duty ServersAndJobsAuthGateTest records).
        foreach (['media_asset', 'similarity'] as $sharedQueueName) {
            $sharedDir = \Phlix\Config\JobQueuePaths::dir($sharedQueueName);
            if (is_dir($sharedDir)) {
                foreach (glob($sharedDir . '/*') ?: [] as $queued) {
                    @unlink($queued);
                }
                @rmdir($sharedDir);
            }
        }
        RequestContext::setUserId(null);
        RequestContext::setProfileId(null);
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
        parent::tearDown();
    }

    // -----------------------------------------------------------------
    // Arms
    // -----------------------------------------------------------------

    public function testResolvedCapThreadsIntoTheBucketQueryUnchanged(): void
    {
        $filter = ['allowedRatings' => ['G', 'PG'], 'allowUnrated' => false];
        $response = $this->dispatchIndex($this->gateReturning($filter));

        $this->assertSame(200, $response->statusCode);
        $this->assertIsArray($this->capturedParams);
        $this->assertSame($filter['allowedRatings'], $this->capturedParams['allowedRatings']);
        $this->assertFalse($this->capturedParams['allowUnrated']);
    }

    public function testPermissiveResolutionLeavesParamsUncapped(): void
    {
        $response = $this->dispatchIndex($this->gateReturning(null));

        $this->assertSame(200, $response->statusCode);
        $this->assertIsArray($this->capturedParams);
        $this->assertArrayNotHasKey('allowedRatings', $this->capturedParams);
        $this->assertArrayNotHasKey('allowUnrated', $this->capturedParams);
    }

    public function testBrokenGateDegradesToTheDenyAllCapNotToUncapped(): void
    {
        $response = $this->dispatchIndex($this->gateThatThrows());

        $this->assertSame(200, $response->statusCode, 'the route still answers; only its cap changes');
        $this->assertIsArray($this->capturedParams);

        // REVIEW-FIX: LITERAL expectations. The original arm compared against
        // RatingGate::denyAll() output on both sides — an allowUnrated flip
        // (or sentinel rename) INSIDE denyAll() moved the oracle with the
        // capture and stayed green. These literals give the arm real teeth:
        // any widening of the deny-all shape reddens HERE, independent of the
        // gate's own source.
        $this->assertSame(
            ['__phlix_no_user__'],
            $this->capturedParams['allowedRatings'],
            'R18-01: a resolution failure must equal the strictest cap — the sentinel that '
            . 'matches no real row — never the pre-fix uncapped read. Literal, so a flip of '
            . 'denyAll() itself cannot move the oracle.'
        );
        $this->assertFalse(
            $this->capturedParams['allowUnrated'],
            'deny-all must keep allowUnrated=false literally — pinning the exact shipped '
            . 'shape so flipping it true inside RatingGate::denyAll() reddens this arm too.'
        );

        // SSOT linkage (second half): the degraded route must keep tracking
        // denyAll() byte-for-byte — if EITHER side drifts alone, one of the
        // two assertions above or this one fires.
        $denyAll = RatingGate::denyAll();
        $this->assertSame($denyAll, array_intersect_key(
            $this->capturedParams,
            array_flip(['allowedRatings', 'allowUnrated']),
        ), 'the degraded cap must equal the full denyAll() pair, key set included.');
    }

    // -----------------------------------------------------------------
    // Harness
    // -----------------------------------------------------------------

    /**
     * @param callable(): RatingGate $gateFactory container definition for the gate
     */
    private function dispatchIndex(callable $gateFactory): Response
    {
        $app = $this->application($gateFactory);
        $handler = $this->indexHandler($app);

        $request = new Request();
        $request->method = 'GET';
        $request->path = self::INDEX_PATH;
        $request->remoteIp = '127.0.0.1';
        $request->userId = 'user-1';

        /** @var Response $response */
        $response = $handler($request, []);

        return $response;
    }

    /**
     * Real final RatingGate over a profile-manager double (the class is final,
     * so it is composed, not mocked).
     */
    private function gateReturning(?array $filter): callable
    {
        return function () use ($filter): RatingGate {
            $profiles = $this->createMock(UserProfileManager::class);
            $profiles->method('getActiveRatingFilter')->willReturn($filter);

            return new RatingGate($this->createMock(ItemRepository::class), $profiles);
        };
    }

    private function gateThatThrows(): callable
    {
        return static function (): RatingGate {
            throw new \RuntimeException('R18-01 planted gate resolution failure');
        };
    }

    /**
     * @param callable(): RatingGate $gateFactory
     * @param array<string, mixed>   $extraDefinitions  additional (winning)
     *                                                  container definitions
     *                                                  merged into the LAST
     *                                                  provider — S-server-once-23
     *                                                  fix1 uses these to pin the
     *                                                  AuditLogger recorder and,
     *                                                  in one arm, an unbuildable
     *                                                  UserProfileManager.
     */
    private function application(callable $gateFactory, array $extraDefinitions = []): Application
    {
        $connection = $this->createMock(Connection::class);
        $itemsMock = $this->captureItemRepository();

        $providers = ContainerFactory::defaultProviders();
        // LAST provider wins: replace the media doubles for this route only.
        $providers[] = new class (
            $connection,
            $itemsMock,
            $gateFactory,
            $extraDefinitions,
        ) implements ServiceProviderInterface {
            public function __construct(
                private Connection $connection,
                private ItemRepository $items,
                private $gateFactory,
                private array $extraDefinitions,
            ) {
            }

            #[\Override]
            public function register(ContainerBuilder $builder, array $appConfig): void
            {
                $connection = $this->connection;
                $items = $this->items;
                $gateFactory = $this->gateFactory;
                $builder->addDefinitions([
                    Connection::class => factory(static fn (): Connection => $connection),
                    ItemRepository::class => factory(static fn (): ItemRepository => $items),
                    RatingGate::class => factory(static fn (): RatingGate => $gateFactory()),
                    // Spread AFTER the base defs: extras override by key.
                    ...$this->extraDefinitions,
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
     * ItemRepository double whose valueBuckets() records `$params` and answers
     * an empty bucket set (IndexBuckets builds a valid empty response from it).
     */
    private function captureItemRepository(): ItemRepository
    {
        $items = $this->createMock(ItemRepository::class);
        $items->method('valueBuckets')
            ->willReturnCallback(
                function (string $field, array $params, ?string $libraryId = null): array {
                    $this->capturedParams = $params;
                    return [];
                }
            );

        return $items;
    }

    /** @return callable(Request, array<string,string>): Response */
    private function indexHandler(Application $app): callable
    {
        $property = (new ReflectionClass(Application::class))->getProperty('router');
        $router = $property->getValue($app);
        $this->assertInstanceOf(Router::class, $router, 'ANTI-VACUITY: production router missing');

        foreach ($router->getRoutes()['GET'] ?? [] as $entry) {
            if (($entry['path'] ?? null) === self::INDEX_PATH) {
                $this->assertIsCallable($entry['handler']);

                return $entry['handler'];
            }
        }

        $this->fail(self::INDEX_PATH . ' is not registered on the production router.');
    }

    /**
     * Pull the eagerly-constructed MediaItemController out of the production
     * router (S-server-once-23 fix1): Application builds it at boot
     * (getMediaItemController at :709) and registers array callables
     * [$controller, 'method'], so the route table is the controller's own
     * witness — the same reflection walk {@see self::indexHandler()} uses.
     * Fails loudly if no item route carries the controller (anti-vacuity).
     */
    private function itemControllerOf(Application $app): MediaItemController
    {
        $property = (new ReflectionClass(Application::class))->getProperty('router');
        $router = $property->getValue($app);
        $this->assertInstanceOf(Router::class, $router, 'ANTI-VACUITY: production router missing');

        foreach ($router->getRoutes()['GET'] ?? [] as $entry) {
            $handler = $entry['handler'] ?? null;
            if (is_array($handler) && $handler[0] instanceof MediaItemController) {
                return $handler[0];
            }
        }

        $this->fail('no media item route is registered with a MediaItemController handler.');
    }

    /**
     * An AuditLogger double recording every permission-denied posture as a
     * [userId, resource, action] triple (S-server-once-23 fix1). Unconstrained
     * on purpose: one boot fires several catch arms (eager + wrapped route
     * groups), so assertions must check recorded SETS, not counts.
     *
     * @param list<array{0: string, 1: string, 2: string}> $events
     */
    private function auditRecorder(array &$events): AuditLogger
    {
        $audit = $this->createMock(AuditLogger::class);
        $audit->method('logPermissionDenied')
            ->willReturnCallback(
                function (string $userId, string $resource, string $action) use (&$events): void {
                    $events[] = [$userId, $resource, $action];
                }
            );

        return $audit;
    }

    /**
     * S-server-once-23 fix1 (reviewer MINOR-1): with a planted NON-NotFound
     * gate failure, the boot arms must REBUILD the fallback gate — the cached
     * item controller must carry a real RatingGate, never the worker-lifetime
     * null the old error_log arm baked — and the substitution must be audited
     * as rebuild_fallback_gate. Mutation-proven: forcing rebuildParentalGate()
     * to always-null reddens the gate assertion below.
     */
    public function testBrokenGateBootsWithRebuiltFallbackGateAndAuditsIt(): void
    {
        $events = [];
        $audit = $this->auditRecorder($events);

        $app = $this->application($this->gateThatThrows(), [
            AuditLogger::class => factory(static fn (): AuditLogger => $audit),
        ]);

        $property = new ReflectionProperty(MediaItemController::class, 'ratingGate');
        $gate = $property->getValue($this->itemControllerOf($app));

        self::assertInstanceOf(
            RatingGate::class,
            $gate,
            'S-server-once-23: an unbuildable shared gate definition must be replaced by the '
            . 'rebuilt fallback gate, not cached as a null (ungated-for-lifetime) one.'
        );
        self::assertContains(
            ['system', 'media-item-routes', 'rebuild_fallback_gate'],
            $events,
            'The boot-time substitution must be auditable, not just logged.'
        );
    }

    /**
     * The audited last resort (serve_ungated) branch of rebuildParentalGate is
     * NOT pinned here on purpose: making the rebuild impossible requires
     * poisoning the UserProfileManager/ItemRepository container entries, and
     * those entries are shared hard dependencies of other eager boot services
     * (AuthManager autowires UserProfileManager before the item controller is
     * built), so no boot-preserving harness lever exists to reach that arm.
     * It stays the code's guarded `return null` fallback (instanceof checks +
     * swallowed throws) with the audited posture asserted only for the arms
     * the harness can construct. Reviewer r1 marked this arm optional.
     */

    /**
     * Absence is a choice, not a fault (S-server-once-23 fix1): a
     * NotFoundExceptionInterface means the gate was never wired, so the
     * controller keeps the documented ungated no-op WITHOUT any degradation
     * audit event — pinning the arm the warnUnlessAbsent + type-split law
     * keeps permissive. (The sibling pre-split law lives in
     * PreRouterFastPathsRatingGateTest::testNeverWiredGateStaysUngatedByDesign;
     * this is the boot-time counterpart.)
     */
    public function testNeverWiredGateBootsUngatedWithoutAudit(): void
    {
        $events = [];
        $audit = $this->auditRecorder($events);
        $absent = new class extends \RuntimeException implements NotFoundExceptionInterface {
        };

        $app = $this->application(
            static function () use ($absent): RatingGate {
                throw $absent;
            },
            [AuditLogger::class => factory(static fn (): AuditLogger => $audit)]
        );

        $property = new ReflectionProperty(MediaItemController::class, 'ratingGate');

        self::assertNull(
            $property->getValue($this->itemControllerOf($app)),
            'A never-wired gate must stay the documented null — no rebuild from absence.'
        );
        foreach ($events as $event) {
            self::assertNotSame(
                'media-item-routes',
                $event[1],
                'Never-wired is absence by design: it must not emit a degradation audit at all.'
            );
        }
    }
}
