<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Contracts;

use DI\ContainerBuilder;
use Phlix\Common\Container\ContainerFactory;
use Phlix\Common\Container\ServiceProviderInterface;
use Phlix\Common\Database\ConnectionPool;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Version;
use Phlix\Server\Core\Application;
use Phlix\Server\Http\RequestContext;
use Phlix\Server\Http\Router;
use Phlix\Server\WebPortal\WebPortalRouter;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;
use Workerman\MySQL\Connection;

use function DI\factory;

/**
 * S65 — machine-readable OpenAPI currency guard for `openapi.yaml`.
 *
 * ## The contract this file enforces
 *
 * `openapi.yaml` must describe EXACTLY the routes the server actually serves — no
 * phantom operation (a documented route nobody registers: the S204 defect class), no
 * undocumented operation (a served route the spec omits), and every documented
 * operation's `x-phlix-middleware` must equal the REAL route-level middleware chain,
 * in order. This is the same tuple-set == spec-paths currency the phlix-hub S66 guard
 * (tests/Unit/Http/RouteRegistration/OpenApiSpecMatchesRouterTest.php) establishes,
 * mirrored here for phlix-server.
 *
 * ## Why the comparison is honest (the point of the whole step)
 *
 * The registry side is NOT a list this file declares — it is recomposed live from the
 * PRODUCTION container on every assertion, exactly as
 * {@see \Phlix\Tests\Unit\Server\Core\ApplicationRouterWirePathGuardTest} recomposes
 * `Application`'s router and {@see \Phlix\Tests\Unit\Server\WebPortal\WebPortalRouterWirePathGuardTest}
 * recomposes `WebPortalRouter`'s. The spec side is parsed straight out of the committed
 * YAML. A derived spec regenerated in CI could never disagree with the code it derived
 * from; a hand-maintained one can, and that is precisely what fails loud here.
 *
 * ## The 404-tuple ground truth (W50 re-spec; re-derived on the S73 rebase, S240)
 *
 * The served surface is the UNION of the two routers with `Application` taking
 * precedence on overlap: `HttpHandler` dispatches `Application` first, and falls
 * through to the container-composed `WebPortalRouter` only when `Application`
 * answers 404/405 for a (method, path) its own table does NOT register
 * (src/Server/Workerman/HttpHandler.php). S-server-once-24 (r2) made that
 * distinction exact: a 404/405 the Application router answers for a pair it
 * DOES register is the handler's own miss verdict and TERMINAL, never
 * re-dispatched to the portal. So the effective middleware for a method+path
 * both routers expose is `Application`'s — the S349 "single real path" rule: the spec
 * documents the path the dispatcher actually serves, never a shadowed second opinion.
 * Measured at this commit: 393 (Application) + 43 (WebPortalRouter, post
 * S-server-once-24 + the S-server-once-34 people pair) − 2 overlap = 434 composed
 * operations across 370 path templates — and the composed surface is BYTE-STABLE across the shadow-rail
 * deletion: the portal exposed 50 operations before it, eleven of them
 * overlaps, and deleting the nine {@see self::SHADOWED_TUPLES} rails leaves
 * the two pure-delegate watched/unwatched twins (identical handler AND
 * identical chain on both routers, outside the nine, deliberately kept):
 * 386 + 50 − 11 = 425 before == 425 after at that commit (427 == 427
 * measured here, both once-24 legs carried forward plus the once-34 pair).
 * That equality is a
 * REGISTRY-identity proof — the composed behavior identity it once stood for
 * needed the terminal-ownership rule above plus the per-tuple miss-envelope
 * pins in {@see \Phlix\Tests\Unit\Server\Workerman\HttpHandlerAppOwnedMissTest}
 * (the r1 review showed fall-through alone had flipped seven observable miss
 * shapes to generic 404/405; that is what the new pins and guard hold down).
 * Four of the former eleven overlaps exposed
 * divergent chains (`GET /api/v1/libraries`, `GET /api/v1/libraries/{id}`,
 * `GET /api/v1/media/{id}/posters` and `PUT /api/v1/media/{id}/poster` are
 * `[]` from `Application` while the deleted portal twin carried the group's
 * gate) — `Application` won dispatch, so the spec always documented the
 * winner; with the shadows gone it documents sole registrations everywhere.
 * (The paragraph formerly read "367 + 48 − 11 = 404 operations across 342
 * path templates" — prose arithmetic that drifted behind sibling landings;
 * the numbers above are the ones the live routers actually compose.)
 *
 * ## The token, and why it sits in code
 *
 * {@see self::SPEC_TOKEN} is the step's collision sentinel, executed by an assertion and
 * mirrored into the YAML header, so a stray duplicate copy of this work is detectable by
 * grep alone and a spec that loses its sentinel is caught here. It deliberately lives in
 * no prose file (S457 house pattern).
 *
 * ## M-SERVER-24 — the response-code leg
 *
 * The bijection above guards path/method/middleware only, so success STATUS codes could
 * (and did: 34 operations) drift unseen. {@see self::adjudicatedSuccessCodes()} is the
 * per-operation adjudicated table — every pair verified at 8b849b0b with the evidence in
 * `/home/sites/phlix/.reviews/fixlog/M-SERVER-24__fix.md` — and the leg asserts the spec
 * declares exactly that truth (plus 204-empty / 302-Location shape laws and the emitter
 * token still standing). It is deliberately a pinned adjudication table, not a wholesale
 * whole-spec emitter/code differ: route→emitter inference at scale was the review's
 * unbounded-scope trap, and a table that fails LOUD per row is the bounded cure.
 */
final class OpenapiSpecCurrencyTest extends TestCase
{
    public const SPEC_TOKEN = 'CS65OPENAPISPECX9G';

    private const REPO = __DIR__ . '/../../../..';

    private const SPEC = self::REPO . '/openapi.yaml';

    /**
     * Anti-vacuity floor on the operation count, on BOTH sides of the comparison.
     *
     * Deliberately a floor and not the exact 401: its job is to turn "the extractor read
     * nothing" or "the production container collapsed into a hand-rolled 53-route graph"
     * into a NAMED failure instead of a vacuous green. It sits below the measured 401 and
     * far above the 53 a wrong container yields (S164).
     */
    private const MINIMUM_OPERATIONS = 350;

    /**
     * The verbs the registry can hold. Mirrors the hub whitelist verbatim so an
     * unexpected verb in either artefact is invisible to neither side.
     *
     * @var list<string>
     */
    private const HTTP_VERBS = ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace'];

    /** A single operation's identity as it appears in both artefacts: `"<VERB> <path>"`. */
    private const PROBE_PATH = '/api/v1/shuffle';

    private string $tempDir = '';

    private string $loggerConfigPath = '';

    private ?ContainerInterface $sharedContainer = null;

    private ?Application $sharedApplication = null;

    // -----------------------------------------------------------------
    // Fixtures — the production container, MySQL doubled, routing untouched
    // -----------------------------------------------------------------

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

        // Application registers AccessScheduleMiddleware GLOBALLY and it answers 403
        // whenever RequestContext carries a user id. That context is process static, so a
        // sibling that left one set could change what the composed graph's dispatch-time
        // behaviour would be. The route TABLE is registered at construction and is not
        // affected, but clearing it keeps this harness identical to its siblings.
        RequestContext::setUserId(null);
        RequestContext::setProfileId(null);

        $this->tempDir = sys_get_temp_dir() . '/phlix_s65_' . uniqid('', true);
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
        // The container graph this test resolves constructs MediaAssetJobStore and
        // SimilarityJobStore through MediaServicesProvider's factories at the production
        // default queue paths; their constructors mint the shared queue dirs
        // (repo var/jobs/ since R14-14). Sweep so the suite leaves zero residue
        // (identical to ApplicationRouterWirePathGuardTest).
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

    private function container(): ContainerInterface
    {
        if ($this->sharedContainer !== null) {
            return $this->sharedContainer;
        }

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

        return $this->sharedContainer = ContainerFactory::create([
            'logger_config_path' => $this->loggerConfigPath,
            'db_config_path' => null,
        ], $providers);
    }

    private function application(): Application
    {
        if ($this->sharedApplication !== null) {
            return $this->sharedApplication;
        }

        $pool = $this->createMock(ConnectionPool::class);
        $pool->method('getPooledConnection')->willReturn($this->createMock(Connection::class));

        return $this->sharedApplication = new Application($this->container(), [], $pool);
    }

    // -----------------------------------------------------------------
    // Registry side — recomposed live, never declared here
    // -----------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function routerOf(object $owner): array
    {
        $property = (new ReflectionClass($owner))->getProperty('router');
        $router = $property->getValue($owner);

        if (!$router instanceof Router) {
            throw new RuntimeException(
                static::class . ': expected a Router instance, got ' . get_debug_type($router)
            );
        }

        return $router->getRoutes();
    }

    // -----------------------------------------------------------------
    // Shadowed-rail identity (S-server-once-24)
    // -----------------------------------------------------------------

    /**
     * once-011 (shadowed route registrations) — registration-identity guard.
     *
     * S-server-once-24 deleted nine (verb, path) tuples from WebPortalRouter;
     * each now has EXACTLY one live registration on Application. The composed
     * surface the spec mirrors is INVARIANT across that deletion (386 + 50 − 11
     * = 425 composed operations before, 386 + 41 − 2 = 425 after — Application
     * already answered every overlapping key), a REGISTRY-level fact. Whether
     * the deletion changed anything observable on the wire is a different
     * question, and fall-through alone had in fact flipped seven miss-shaped
     * responses to the portal's generic 404/405 — the r1 review's Critical. The
     * shipped answer is the terminal-ownership rule in HttpHandler (an
     * Application-registered pair's own 404/405 is final) plus the composed
     * pins in {@see \Phlix\Tests\Unit\Server\Workerman\HttpHandlerAppOwnedMissTest},
     * which together restore the pre-deletion envelopes. The frozen per-tuple
     * chains below pin that; a re-registration
     * on the portal side, a moved Application registration, or any chain
     * drift reds this test. Per-shape response evidence lives in the
     * surviving controllers' own suites (LibraryControllerTest +
     * paths-redaction, CollectionsOwnerGateTest, TranscodeController suites,
     * MediaPoster suites, MediaItemController delete coverage,
     * ApplicationIndexBucketsFailClosedTest).
     *
     * @return array<string, array<int, string>>
     */
    private const SHADOWED_TUPLES = [
        'GET /api/v1/libraries' => [],
        'GET /api/v1/libraries/{id}' => [],
        'GET /api/v1/media/index' => ['AuthMiddleware'],
        'POST /api/v1/media/{id}/transcode' => ['AuthMiddleware'],
        'GET /api/v1/transcode/{jobId}/status' => ['AuthMiddleware'],
        'GET /api/v1/media/{id}/posters' => [],
        'PUT /api/v1/media/{id}/poster' => [],
        'DELETE /api/v1/media/{id}' => ['AdminMiddleware'],
        'GET /api/v1/collections/{id}' => ['AuthMiddleware'],
    ];

    public function testTheNineShadowedTuplesHaveASingleLiveRegistrationEach(): void
    {
        $appTable = $this->flatten($this->routerOf($this->application()));
        $portalTable = $this->flatten($this->routerOf(
            $this->container()->get(WebPortalRouter::class)
        ));

        foreach (self::SHADOWED_TUPLES as $tuple => $chain) {
            $this->assertArrayNotHasKey(
                $tuple,
                $portalTable,
                'S-server-once-24 deleted the WebPortalRouter copy of "' . $tuple
                    . '"; a re-registration would resurrect the shadow'
            );
            $this->assertArrayHasKey(
                $tuple,
                $appTable,
                '"' . $tuple . '" must keep its single live registration on Application'
            );
            $this->assertSame(
                $chain,
                $appTable[$tuple],
                'middleware chain of the sole live registration for "' . $tuple . '" drifted'
            );
        }

        // One registration per (verb, path) is the whole finding: the tables
        // may now share only the two pure-delegate watched/unwatched twins
        // (identical handler AND identical chain, outside the nine).
        $shared = array_keys(array_intersect_key($appTable, $portalTable));
        sort($shared);
        $this->assertSame(
            ['POST /api/v1/media/{id}/unwatched', 'POST /api/v1/media/{id}/watched'],
            $shared,
            'only the watched/unwatched delegate twins may overlap the routers'
        );
    }

    public function testTheSimilarRailIsGatedExactlyOnce(): void
    {
        $registry = $this->composedRegistry();

        // once-037: the portal used to wrap this rail in a redundant nested
        // AuthMiddleware group, so the composed record carried the gate TWICE.
        // The spec line was rotated to match; this pin keeps the collapse from
        // silently re-doubling (a re-wrap reds here AND through the drift
        // bijection).
        $this->assertSame(
            ['AuthMiddleware'],
            $registry['GET /api/v1/media/{id}/similar'],
            'the similar rail must inherit the enclosing auth group exactly once'
        );
    }

    /**
     * The composed served surface: `"<VERB> <path literal>" => ordered middleware short
     * names`, with `Application` winning every method+path both routers expose.
     *
     * @return array<string, list<string>>
     */
    private function composedRegistry(): array
    {
        $appTable = $this->flatten($this->routerOf($this->application()));
        $portalTable = $this->flatten($this->routerOf($this->container()->get(WebPortalRouter::class)));

        // Application is dispatched first, so its middleware chain is the truth on overlap.
        $registry = $portalTable;
        foreach ($appTable as $key => $chain) {
            $registry[$key] = $chain;
        }

        ksort($registry);

        if (count($registry) < self::MINIMUM_OPERATIONS) {
            $this->fail(sprintf(
                'ANTI-VACUITY: the composed served surface holds %d operation(s), below the %d floor. '
                . 'Either a loader was hollowed out or this harness stopped reading the production '
                . 'container (a hand-rolled one collapses to 53). The currency guard is NOT guarding.',
                count($registry),
                self::MINIMUM_OPERATIONS
            ));
        }

        return $registry;
    }

    /**
     * @param array<string, array<string, array<string, mixed>>> $routes
     *
     * @return array<string, list<string>>
     */
    private function flatten(array $routes): array
    {
        $out = [];
        foreach ($routes as $method => $entries) {
            foreach ($entries as $entry) {
                $path = $entry['path'];
                $this->assertIsString($path, 'every route entry must carry its literal path');

                $chain = [];
                foreach ($entry['middleware'] ?? [] as $middleware) {
                    $this->assertIsObject($middleware, "{$method} {$path} carries a non-object middleware");
                    $chain[] = $middleware instanceof \Closure
                        ? 'Closure'
                        : (new ReflectionClass($middleware))->getShortName();
                }

                // Defense-in-depth, not the primary detector: `Router::addRoute` keys
                // static routes by [METHOD][path] and parametric ones by [METHOD][pattern],
                // so a *same-key* re-registration is already folded last-wins before
                // `getRoutes()` ever returns — and last-wins there equals dispatch-wins,
                // so the served truth is preserved regardless. The realistic case this
                // assert still catches is two method-*case* variants folding to one key.
                $key = strtoupper($method) . ' ' . $path;
                $this->assertArrayNotHasKey(
                    $key,
                    $out,
                    "{$key} collides twice within one router after method-case folding; "
                    . 'same-key re-registration is folded last-wins upstream (== dispatch-wins).'
                );
                $out[$key] = $chain;
            }
        }

        return $out;
    }

    // -----------------------------------------------------------------
    // Spec side — the narrow line-wise reader (mirrors hub verbatim)
    // -----------------------------------------------------------------

    /**
     * Parse `"<VERB> <path>" => ordered middleware` straight out of the YAML.
     *
     * The extractor is deliberately line-wise (the runtime ships no YAML parser, and pinning
     * the exact indentation contract — path at two spaces, operation verb at four,
     * `x-phlix-middleware` at six — is part of what the currency test guards). It FAILS
     * rather than quietly returning less: a missing/empty file, a missing `paths:` section,
     * an operation without a middleware line, or an under-filled extraction each raise.
     *
     * @return array<string, list<string>>
     */
    private function specOperations(?string $overrideFile = null): array
    {
        $file = $overrideFile ?? self::SPEC;
        $lines = $this->readSpecLines($file);

        /** @var array<string, list<string>> $operations */
        $operations = [];
        $inPaths = false;
        $currentPath = null;
        $routerPath = null;
        $currentVerb = null;
        $currentKey = null;
        $sawMiddleware = false;
        $operationsForPath = 0;

        foreach ($lines as $raw) {
            $line = rtrim($raw, "\r");

            if (!$inPaths) {
                if ($line === 'paths:') {
                    $inPaths = true;
                }
                continue;
            }

            // A column-0 key ends the paths section.
            if (preg_match('/^[A-Za-z_][A-Za-z0-9_.-]*:/', $line) === 1) {
                break;
            }

            if (preg_match('/^  "(\/[^"]*)":$/', $line, $m) === 1) {
                $this->closeOperation($currentVerb, $currentKey, $sawMiddleware);
                if ($currentPath !== null) {
                    $this->assertGreaterThan(
                        0,
                        $operationsForPath,
                        sprintf('Path "%s" declares no operations.', $currentPath)
                    );
                }
                $currentPath = $m[1];
                $routerPath = null;
                $currentVerb = null;
                $currentKey = null;
                $sawMiddleware = false;
                $operationsForPath = 0;
                continue;
            }

            if (preg_match('/^    x-phlix-route: "(.+)"$/', $line, $m) === 1) {
                $this->assertNotNull($currentPath, 'x-phlix-route appeared outside a path item');
                $routerPath = $m[1];
                continue;
            }

            if (preg_match('/^    ([a-z]+):$/', $line, $m) === 1 && in_array($m[1], self::HTTP_VERBS, true)) {
                $this->closeOperation($currentVerb, $currentKey, $sawMiddleware);
                $currentVerb = strtoupper($m[1]);
                $currentKey = $currentVerb . ' ' . ($routerPath ?? (string) $currentPath);
                $sawMiddleware = false;
                $operationsForPath++;
                continue;
            }

            if (preg_match('/^      x-phlix-middleware: \[(.*)\]$/', $line, $m) === 1) {
                $this->assertNotNull($currentKey, 'x-phlix-middleware appeared outside an operation');
                /** @var list<string> $chain */
                $chain = array_values(array_filter(
                    array_map('trim', explode(',', $m[1])),
                    static fn (string $name): bool => $name !== ''
                ));
                $operations[(string) $currentKey] = $chain;
                $sawMiddleware = true;
            }
        }

        $this->assertTrue($inPaths, 'openapi.yaml has no `paths:` section.');

        $this->closeOperation($currentVerb, $currentKey, $sawMiddleware);

        $this->assertGreaterThanOrEqual(
            self::MINIMUM_OPERATIONS,
            count($operations),
            'ANTI-VACUITY: the spec extraction found fewer operations than the floor — the reader '
            . 'no longer matches the file layout, or the file was truncated.'
        );

        ksort($operations);

        return $operations;
    }

    /**
     * The state-machine's one assertion on a finished operation: an operation is only
     * ever recorded after its middleware line is seen, so reaching this point with a
     * current operation whose middleware was never seen is the exact "operation with no
     * x-phlix-middleware" defect and must fail by name — not be silently skipped.
     */
    private function closeOperation(?string $verb, ?string $key, bool $sawMiddleware): void
    {
        if ($verb === null || $key === null) {
            return;
        }

        $this->assertTrue(
            $sawMiddleware,
            sprintf('%s has no x-phlix-middleware line. Every operation must declare one.', $key)
        );
    }

    /**
     * @return list<string>
     */
    private function readSpecLines(string $file): array
    {
        if (!is_file($file)) {
            $this->fail(sprintf('The OpenAPI spec at %s does not exist. It is the served contract.', $file));
        }
        $contents = file_get_contents($file);
        if (!is_string($contents) || trim($contents) === '') {
            $this->fail(sprintf('The OpenAPI spec at %s is empty.', $file));
        }

        return preg_split('/\r\n|\n/', $contents) ?: [];
    }

    // -----------------------------------------------------------------
    // The pure drift report — the single place bijection + chains are compared
    // -----------------------------------------------------------------

    /**
     * @param array<string, list<string>> $registry
     * @param array<string, list<string>> $spec
     *
     * @return list<string>
     */
    private function driftReport(array $registry, array $spec): array
    {
        $problems = [];

        foreach ($registry as $key => $chain) {
            if (!array_key_exists($key, $spec)) {
                $problems[] = sprintf(
                    'REGISTERED BUT UNDOCUMENTED: %s (route-level middleware [%s]).',
                    $key,
                    implode(', ', $chain)
                );
                continue;
            }
            if ($spec[$key] !== $chain) {
                $problems[] = sprintf(
                    'MIDDLEWARE MISMATCH: %s — registry [%s], spec [%s].',
                    $key,
                    implode(', ', $chain),
                    implode(', ', $spec[$key])
                );
            }
        }

        foreach ($spec as $key => $chain) {
            if (!array_key_exists($key, $registry)) {
                $problems[] = sprintf(
                    'DOCUMENTED BUT NOT REGISTERED: %s (spec middleware [%s]).',
                    $key,
                    implode(', ', $chain)
                );
            }
        }

        sort($problems);

        return $problems;
    }

    // -----------------------------------------------------------------
    // Assertions
    // -----------------------------------------------------------------

    public function testTheSpecificationIsWellFormedOpenApi(): void
    {
        /** @var array<string, mixed> $doc */
        $doc = Yaml::parseFile(self::SPEC);

        $this->assertSame('3.1.0', $doc['openapi'] ?? null, 'the spec must be OpenAPI 3.1.0');
        $this->assertIsArray($doc['paths'] ?? null, 'the spec must carry a paths object');
        // 339 at the S65 authoring; 340 after the S73 people-photo endpoint
        // (GET /api/v1/people/{personId}/photo), re-measured on this rebase; 342 after
        // S240's additive music detail-by-name query routes (GET /api/v1/music/artist,
        // GET /api/v1/music/album), re-measured from this phpunit red; 348 after
        // S518's quick-connect pairing quartet (initiate + {code}/status + {code}/approve
        // + {code}/token), the consent-gated telemetry heartbeat and its admin census read
        // — 404→410 operations — re-measured from this phpunit red; 349 after the M-6
        // security lane registered /api/v1/books/{id}/progress (GET+POST, one template)
        // so BookReaderPage's silent-catch POST actually lands — re-measured here; 350
        // after xrepo__server-ui M1 registered the member GET watch-history twin
        // (alias /api/v1/me/history — one new template; the canonical
        // /api/v1/users/me/history GET joins an existing one) — re-measured here; 351
        // after xrepo__server-ui M3 registered GET /api/v1/servers/{id} (the admin
        // MetricsPage detail card) — re-measured from this phpunit red; 352 after
        // CP-004 registered POST /api/v1/auth/logout (the JSON companion the shipped
        // ui has been posting into a 404) — re-measured from this phpunit red; 354
        // after CP-029 (D-1a) registered the session-family pair — GET
        // /api/v1/auth/sessions + DELETE /api/v1/auth/sessions/{id} (two new
        // templates) — re-measured from this phpunit red; 355 after S-server-plugins-06
        // registered GET /api/v1/admin/plugins/jobs/{id} (queued-job poll) — re-measured
        // from this phpunit red; 356 after S-server-once-27 registered GET /readiness
        // (the dependency-aware probe beside the cheap /health liveness surface); 358
        // after S-server-once-32 registered the playlist export/import pair —
        // re-measured from this phpunit red; 359 after S-server-once-35c registered
        // GET /api/v1/music/{id}/lyrics (the embedded-lyrics surface,
        // phlix-server-once-035) — re-measured from this phpunit red; 361
        // after S-server-once-33 registered the password-reset redemption
        // pair — POST /api/v1/auth/reset-password (public single-use redeem)
        // + POST /api/v1/auth/me/password (authenticated self-change) —
        // re-measured from this phpunit red; 363 after S-server-once-34
        // registered the people browse pair — GET /api/v1/people +
        // GET /api/v1/people/{id}/items (cast index rails, both bearer+cookie
        // ops) — re-measured from this phpunit red; 372 after S-server-once-37b
        // registered the member series-rule read pair — GET
        // /api/v1/livetv/series-rules + /api/v1/livetv/series-rules/{id}
        // (both bearer+cookie ops) — re-measured from this phpunit red.
        $this->assertCount(372, $doc['paths'], 'the served surface is 372 distinct path templates');

        // The contract version is pinned to the app release version on purpose: the
        // whole thesis of this file is that drift must fail LOUD, so `info.version`
        // is not allowed to sit silently stale after a release bump either.
        $this->assertSame(
            Version::STRING,
            (string) ($doc['info']['version'] ?? ''),
            'openapi.yaml info.version must track Phlix\Common\Version::STRING'
        );

        $operations = 0;
        foreach ($doc['paths'] as $path => $item) {
            $this->assertIsArray($item, "path {$path} must be a path item");
            $declared = 0;
            foreach ($item as $verb => $op) {
                if ($verb === 'x-phlix-route') {
                    continue;
                }
                $this->assertContains($verb, self::HTTP_VERBS, "unexpected key {$verb} under {$path}");
                $this->assertArrayHasKey('operationId', $op, "{$verb} {$path} needs an operationId");
                $this->assertArrayHasKey('x-phlix-middleware', $op, "{$verb} {$path} needs x-phlix-middleware");
                $declared++;
                $operations++;
            }
            $this->assertGreaterThan(0, $declared, "{$path} declares no operations");
        }
        $this->assertGreaterThanOrEqual(self::MINIMUM_OPERATIONS, $operations);
    }

    public function testTheSpecTokenIsExecutedAndMirroredIntoTheArtefact(): void
    {
        $this->assertSame(18, strlen(self::SPEC_TOKEN), 'the collision sentinel is 18 chars');
        $this->assertMatchesRegularExpression('/^[A-Z0-9]+$/', self::SPEC_TOKEN);

        $contents = (string) file_get_contents(self::SPEC);
        $this->assertStringContainsString(
            self::SPEC_TOKEN,
            $contents,
            'the executed SPEC_TOKEN must be mirrored into openapi.yaml (code == artefact).'
        );
    }

    public function testEveryDocumentedOperationIsServedAndEveryServedOperationIsDocumented(): void
    {
        $problems = $this->driftReport($this->composedRegistry(), $this->specOperations());

        $this->assertSame(
            [],
            $problems,
            "openapi.yaml has drifted from the composed route registry:\n" . implode("\n", $problems)
        );
    }

    /**
     * The planted-drift RED proof: each of the three failure modes the guard exists to
     * catch is EXECUTED against a mutated copy of the spec and asserted to be caught, by
     * name. A guard nobody has seen fail is a guard nobody can trust (S457 house pattern).
     */
    public function testPlantedDriftTurnsTheGuardRed(): void
    {
        $registry = $this->composedRegistry();

        // 1. A phantom operation (documented, never registered) — the S204 class.
        $phantomFile = $this->tempFile($this->withPhantomPath());
        $phantomReport = $this->driftReport($registry, $this->specOperations($phantomFile));
        $this->assertNotEmpty($phantomReport, 'a phantom path must be caught');
        $this->assertTrue(
            $this->reportMentions($phantomReport, 'DOCUMENTED BUT NOT REGISTERED: GET /api/v1/s65-planted-phantom'),
            'the phantom drift must name the planted path'
        );

        // 2. A registered operation removed from the spec — the silent-rename class.
        $missingFile = $this->tempFile($this->withoutPath(self::PROBE_PATH));
        $missingReport = $this->driftReport($registry, $this->specOperations($missingFile));
        $this->assertTrue(
            $this->reportMentions($missingReport, 'REGISTERED BUT UNDOCUMENTED: POST ' . self::PROBE_PATH),
            'removing a served route from the spec must be caught and named'
        );

        // 3. A re-gated operation: the chain edited without the registry moving.
        $regateFile = $this->tempFile($this->regateProbe());
        $regateReport = $this->driftReport($registry, $this->specOperations($regateFile));
        $this->assertTrue(
            $this->reportMentions($regateReport, 'MIDDLEWARE MISMATCH: POST ' . self::PROBE_PATH),
            'a middleware-chain edit must be caught and named'
        );

        // Control: the unmutated spec is clean under the exact same report helper.
        $this->assertSame([], $this->driftReport($registry, $this->specOperations()));
    }

    // -----------------------------------------------------------------
    // M-SERVER-24 — response-code currency leg (the bijection above is
    // path/method/middleware only; success STATUS codes were its blind spot)
    // -----------------------------------------------------------------

    /**
     * The adjudicated success-code truth: 34 operations whose shipped wire status
     * differs from (or was fictional in) the pre-M-24 spec, corrected TO THE EMITTED
     * side. Every pair was adjudicated per-operation — status codes are contract law
     * and the spec follows shipped truth (docs-only change, zero runtime edits);
     * the full evidence table lives in
     * `/home/sites/phlix/.reviews/fixlog/M-SERVER-24__fix.md`.
     *
     * Rows: [verb, spec path, adjudicated success code, emitter file]. The emitter
     * side is checked for the literal `->status(<code>)` token WITHOUT pinning a line
     * number — line churn in controllers must not red this gate while the emitted
     * truth stands; exact coords are pinned in the fixlog for human review.
     *
     * @return list<array{0: string, 1: string, 2: string, 3: string}>
     */
    private static function adjudicatedSuccessCodes(): array
    {
        // Shared emitters (several spec ops route to one handler method).
        $library = 'src/Server/Http/Controllers/LibraryController.php';
        $collections = 'src/Server/Http/Controllers/CollectionController.php';
        $schedules = 'src/Server/Http/Controllers/AccessScheduleController.php';
        $tags = 'src/Server/Http/Controllers/ProfileTagController.php';
        $webhooks = 'src/Server/Http/Controllers/Webhooks/WebhookAdminController.php';
        $adminWebhooks = 'src/Server/Http/Controllers/Admin/AdminWebhooksController.php';
        $lastfm = 'src/Server/Http/Controllers/Admin/LastfmController.php';
        $trakt = 'src/Server/Http/Controllers/TraktOAuthController.php';
        $github = 'src/Plugins/Github/Controller/GithubCallbackController.php';
        $oidc = 'src/Plugins/Oidc/Controller/OidcCallbackController.php';

        return [
            // 201 Created — genuine resource creation (REST idiom; controllers return status(201)).
            ['post', '/api/v1/sessions', '201', 'src/Server/Http/Controllers/SessionController.php'],
            ['post', '/api/v1/libraries', '201', $library],
            ['post', '/api/v1/collections', '201', $collections],
            ['post', '/api/v1/playlists', '201', $collections],
            ['post', '/api/v1/playlists/import', '201', $collections],
            ['post', '/api/v1/profiles', '201', 'src/Server/Http/Controllers/ProfilesController.php'],
            ['post', '/api/v1/profiles/{profileId}/schedules', '201', $schedules],
            ['post', '/api/v1/profiles/{profileId}/tags', '201', $tags],
            ['post', '/api/v1/admin/profiles/{profileId}/schedules', '201', $schedules],
            ['post', '/api/v1/admin/profiles/{profileId}/tags', '201', $tags],
            ['post', '/api/v1/admin/users', '201', 'src/Server/Http/Controllers/Admin/AdminUserController.php'],
            ['post', '/api/v1/admin/users/{userId}/profiles', '201',
                'src/Server/Http/Controllers/Admin/AdminProfileController.php'],
            ['post', '/api/v1/admin/webhooks', '201', $webhooks],
            ['post', '/api/v1/admin/webhooks/subscriptions', '201', $adminWebhooks],
            // 202 Accepted — asynchronous job enqueue; body carries {job_id, status}.
            // (S-server-plugins-06: the plugin install/update trio enqueues a
            // plugin_install_jobs row and answers 202 + {job:{id,kind,state}};
            // the blocking legs run on the worker seat, never inline.)
            ['post', '/api/v1/admin/plugins/install', '202', 'src/Server/Http/Controllers/PluginAdminController.php'],
            ['post', '/api/v1/admin/plugins/updates/apply', '202', 'src/Server/Http/Controllers/PluginCatalogController.php'],
            ['post', '/api/v1/admin/plugins/{name}/update', '202', 'src/Server/Http/Controllers/PluginCatalogController.php'],
            ['post', '/api/v1/libraries/{id}/scan', '202', $library],
            ['post', '/api/v1/libraries/{id}/rescan', '202', $library],
            ['post', '/api/v1/libraries/{id}/match-metadata', '202', $library],
            ['post', '/api/v1/libraries/{id}/refresh-metadata', '202', $library],
            ['post', '/api/v1/libraries/{id}/prune', '202', $library],
            ['post', '/api/v1/libraries/{id}/clear-metadata', '202', $library],
            ['post', '/api/v1/libraries/{id}/clear-artwork', '202', $library],
            ['post', '/api/v1/libraries/{id}/delete-all', '202', $library],
            ['post', '/api/v1/libraries/{id}/regenerate-assets', '202', $library],
            ['post', '/api/v1/admin/updates/check', '202',
                'src/Server/Http/Controllers/Admin/AdminUpdatesController.php'],
            // 204 No Content — deletes answer empty; a 200-with-body declaration was fiction.
            ['delete', '/api/v1/admin/webhooks/{id}', '204', $webhooks],
            ['delete', '/api/v1/admin/webhooks/subscriptions/{id}', '204', $adminWebhooks],
            // 302 Found — OAuth handshakes are browser redirects; the declared JSON-200 never happened.
            ['get', '/api/v1/oauth/lastfm', '302', $lastfm],
            ['get', '/api/v1/oauth/lastfm/callback', '302', $lastfm],
            ['get', '/api/v1/oauth/trakt', '302', $trakt],
            ['get', '/api/v1/oauth/trakt/callback', '302', $trakt],
            ['get', '/auth/github/authorize', '302', $github],
            ['get', '/auth/github/callback', '302', $github],
            ['get', '/auth/oidc/authorize', '302', $oidc],
            ['get', '/auth/oidc/callback', '302', $oidc],
        ];
    }

    public function testTheSpecDeclaresTheAdjudicatedSuccessCodes(): void
    {
        /** @var array<string, mixed> $doc */
        $doc = Yaml::parseFile(self::SPEC);

        $problems = $this->successCodeReport($doc);

        $this->assertSame(
            [],
            $problems,
            "openapi.yaml success codes have drifted from the adjudicated shipped truth:\n"
            . implode("\n", $problems)
        );
    }

    /**
     * The planted-regression RED proof for the response-code leg: reverting one
     * adjudicated operation's success key back to the old fictional "200" must be
     * caught BY NAME (house pattern: a guard nobody has seen fail guards nothing).
     * The probe operation is POST /api/v1/sessions (adjudicated 201).
     */
    public function testAPlantedSuccessCodeReversionTurnsTheLegRed(): void
    {
        $mutated = $this->tempFile($this->revertSessionsProbeToGhostTwoZeroZero());

        /** @var array<string, mixed> $doc */
        $doc = Yaml::parseFile($mutated);
        $report = $this->successCodeReport($doc);

        $this->assertTrue(
            $this->reportMentions($report, 'POST /api/v1/sessions does not declare adjudicated success code 201'),
            'reverting a served success code to a fictional 200 must be caught and named'
        );
        $this->assertTrue(
            $this->reportMentions($report, 'POST /api/v1/sessions declares a ghost "200"'),
            'the ghost 200 must ALSO be named by the second law (both laws fire together)'
        );

        // Control: the committed spec is clean under the same report helper.
        /** @var array<string, mixed> $committed */
        $committed = Yaml::parseFile(self::SPEC);
        $this->assertSame([], $this->successCodeReport($committed));
    }

    /**
     * CP-002 (cookie program, w28L1 — COOKIE-DESIGN.md §3): the spec advertises
     * the cookie carrier next to the bearer. `sessionCookie` (type apiKey,
     * in cookie, name phlix_session) must be declared under securitySchemes, and
     * EVERY operation secured by bearerAuth must list sessionCookie as an
     * ALTERNATIVE security — {@see \Phlix\Server\Http\RequestAuthenticator}
     * accepts either credential on every authenticated route (bearer header
     * first, then the HttpOnly session cookie), and the spec saying so is the
     * machine-readable statement of cookie mode consumers key their onboarding
     * docs against. The public auth-establishment operations (login/register/
     * refresh) deliberately keep `security: []`: the cookie is EMITTED by the
     * response, never REQUIRED by the request. The leg is spec-additive — no
     * body envelope, middleware chain, or status code anywhere changes.
     */
    public function testSessionCookieCarrierIsAdvertisedAlongsideBearerAuth(): void
    {
        /** @var array<string, mixed> $committed */
        $committed = Yaml::parseFile(self::SPEC);

        $this->assertSame([], $this->cookieCarrierReport($committed));
    }

    /**
     * Anti-vacuity leg (same discipline as {@see self::testAPlantedSuccessCodeReversionTurnsTheLegRed()}):
     * deleting the scheme or stripping the alternatives out of the parsed
     * document must be caught and NAMED by the same report helper — and the
     * strip must demonstrably touch 380 operations, so the carrier law can never
     * be green-by-emptiness.
     */
    public function testPlantedCarrierReversionTurnsTheLegRed(): void
    {
        /** @var array<string, mixed> $committed */
        $committed = Yaml::parseFile(self::SPEC);
        $this->assertSame([], $this->cookieCarrierReport($committed), 'control: the committed spec is clean');

        $withoutScheme = $committed;
        unset($withoutScheme['components']['securitySchemes']['sessionCookie']);
        $this->assertTrue(
            $this->reportMentions(
                $this->cookieCarrierReport($withoutScheme),
                'components.securitySchemes.sessionCookie is missing'
            ),
            'deleting the scheme declaration must be caught and named'
        );

        [$stripped, $strippedCount] = $this->stripCookieAlternatives($committed);
        $report = $this->cookieCarrierReport($stripped);
        $this->assertSame(
            380,
            $strippedCount,
            'the mutation must find exactly the bearer operation set (380) — other numbers mean vacuity'
        );
        $named = array_values(array_filter(
            $report,
            static fn (string $line): bool => str_contains($line, 'lacks the sessionCookie alternative')
        ));
        $this->assertCount(380, $named, 'every bearer-only operation must be named by the report');
    }

    /**
     * S-once-21 (finding phlix-server-once-010) — the media query-parameter leg.
     *
     * `GET /api/v1/media` documented ZERO parameters while the live handler read 17
     * query keys, so every filter the portal toolbar offers (search/genres/ratings/
     * types/actors/companies/match/sort/order/limit/offset/yearFrom/yearTo/parentId/
     * topLevel/minRating/maxRating) was invisible to spec consumers. This leg derives
     * the truth from the handlers' OWN source — no hand-maintained list to rot:
     *
     *   - `getMedia` and `getLetterIndex` route through
     *     `WebPortalRouter::extractMediaQueryParams()`; every `$params['key'] =`
     *     assignment in that extractor must appear as a query parameter on both
     *     operations, plus each handler's own direct `$request->queryString('key')`
     *     reads (`libraryId` everywhere).
     *   - `getMediaFacets` bypasses the extractor and reads ONLY `?libraryId`; the
     *     `/api/v1/media/facets` operation must document exactly that key.
     *
     * Part one left the sibling `/api/v1/media/index` and
     * `/api/v1/media/letter-index` operations undeclared; once-21b declared their
     * full query surface, so this leg now covers every consumer of the extractor —
     * the scope call named in part one, taken. Rename or drop a key in the extractor
     * and the sets stop matching on all three operations; the leg reddens there,
     * naming the offending keys.
     *
     * S-server-once-24 rotates the index row: the portal's `getMediaIndex` was a
     * SHADOWED copy (Application's media/index closure always won dispatch), and
     * the rail now has a single registration — the closure. So the index
     * expectation comes from the SERVING source: the closure's own literal
     * `$request->queryString('key')` / `$request->query['key']` reads, sliced live
     * out of Application.php. The deleted portal extractor read a wider key set the
     * dispatcher never served on that path; the spec row is trimmed to the closure's
     * ten live keys. The same derive-from-source law, one file over.
     */
    public function testMediaQueryParametersMatchTheLiveExtractor(): void
    {
        $extractor = new \ReflectionMethod(WebPortalRouter::class, 'extractMediaQueryParams');
        $lines = (array) file((string) $extractor->getFileName());
        $body = implode('', \array_slice(
            $lines,
            $extractor->getStartLine() - 1,
            $extractor->getEndLine() - $extractor->getStartLine() + 1
        ));

        self::assertMatchesRegularExpression(
            "/\\\$params\\['search'\\] *=/",
            $body,
            'extractMediaQueryParams must assign $params[\'search\'] for this leg to mean anything'
        );

        $extractorKeys = [];
        if (preg_match_all("/\\\$params\\['([a-zA-Z]+)'\\] *=/", $body, $matches) > 0) {
            $extractorKeys = array_values(array_unique($matches[1]));
        }
        self::assertNotEmpty(
            $extractorKeys,
            'the extractor source yielded zero parameter keys — the regex or the handler moved'
        );

        // Every direct $request->queryString('key') literal the handler itself reads.
        $directReads = static function (string $method) use ($lines): array {
            $reflection = new \ReflectionMethod(WebPortalRouter::class, $method);
            $body = implode('', \array_slice(
                $lines,
                $reflection->getStartLine() - 1,
                $reflection->getEndLine() - $reflection->getStartLine() + 1
            ));
            $keys = [];
            if (preg_match_all("/queryString\\('([a-zA-Z]+)'/", $body, $matches) > 0) {
                $keys = array_values(array_unique($matches[1]));
            }

            return $keys;
        };

        // Spec path => [live handler, routes through the shared extractor?]
        $consumers = [
            '/api/v1/media' => ['getMedia', true],
            '/api/v1/media/facets' => ['getMediaFacets', false],
            '/api/v1/media/letter-index' => ['getLetterIndex', true],
        ];

        $committed = Yaml::parseFile(self::SPEC);

        foreach ($consumers as $path => $consumer) {
            [$handler, $viaExtractor] = $consumer;
            $expected = $viaExtractor ? $extractorKeys : [];
            foreach ($directReads($handler) as $key) {
                if (!\in_array($key, $expected, true)) {
                    $expected[] = $key;
                }
            }
            self::assertNotEmpty($expected, "no expected query keys derived for {$path}");

            $declared = [];
            foreach (($committed['paths'][$path]['get']['parameters'] ?? []) as $parameter) {
                self::assertIsArray($parameter, "{$path} parameters must be mappings");
                self::assertSame('query', $parameter['in'] ?? null, 'the media legs guard query parameters only');
                $declared[] = (string) $parameter['name'];
            }

            sort($expected);
            sort($declared);
            self::assertSame(
                $expected,
                $declared,
                "GET {$path} must document exactly the query keys the live handler reads"
            );
        }

        // GET /api/v1/media/index (S-server-once-24): the serving handler is the
        // Application closure, so the expectation derives from ITS source — sliced
        // out of Application.php live. Anti-vacuity anchors pin the slice shape
        // first; a refactor that moves the closure trips THIS assert, not a
        // silently-passing leg.
        $appSource = file_get_contents(
            (new \ReflectionClass(\Phlix\Server\Core\Application::class))->getFileName()
        );
        self::assertIsString($appSource);
        $start = mb_strpos($appSource, "get('/api/v1/media/index'");
        self::assertIsInt($start, 'the media/index registration anchor moved — re-anchor this leg');
        $stop = mb_strpos($appSource, '[new \\Phlix\\Server\\Http\\Middleware\\AuthMiddleware()]', $start);
        self::assertIsInt($stop, 'the media/index middleware-group close moved — re-anchor this leg');
        $closure = mb_substr($appSource, $start, $stop - $start);

        $servedKeys = [];
        if (preg_match_all("/queryString\\('([a-zA-Z]+)'/", $closure, $matches) > 0) {
            foreach ($matches[1] as $key) {
                $servedKeys[$key] = true;
            }
        }
        if (preg_match_all("/->query\\['([a-zA-Z]+)'/", $closure, $matches) > 0) {
            foreach ($matches[1] as $key) {
                $servedKeys[$key] = true;
            }
        }
        $served = array_keys($servedKeys);
        self::assertNotEmpty($served, 'the index closure leg derived zero query keys — the reads moved');
        sort($served);

        $declaredIndex = [];
        foreach (($committed['paths']['/api/v1/media/index']['get']['parameters'] ?? []) as $parameter) {
            self::assertSame('query', $parameter['in'] ?? null, 'the media legs guard query parameters only');
            $declaredIndex[] = (string) $parameter['name'];
        }
        sort($declaredIndex);
        self::assertSame(
            $served,
            $declaredIndex,
            'GET /api/v1/media/index must document exactly the query keys the serving closure reads'
        );
    }

    /**
     * @param array<string, mixed> $doc
     *
     * @return list<string>
     */
    private function cookieCarrierReport(array $doc): array
    {
        $problems = [];

        /** @var mixed $schemes */
        $schemes = $doc['components']['securitySchemes'] ?? null;
        /** @var mixed $scheme */
        $scheme = is_array($schemes) ? ($schemes['sessionCookie'] ?? null) : null;
        if (!is_array($scheme)) {
            $problems[] = 'components.securitySchemes.sessionCookie is missing (CP-002 declares it).';
        } else {
            if (($scheme['type'] ?? null) !== 'apiKey') {
                $problems[] = 'sessionCookie scheme must be type apiKey.';
            }
            if (($scheme['in'] ?? null) !== 'cookie') {
                $problems[] = 'sessionCookie scheme must be in: cookie.';
            }
            if (($scheme['name'] ?? null) !== 'phlix_session') {
                $problems[] = 'sessionCookie scheme must carry name phlix_session (AuthController::SESSION_COOKIE).';
            }
        }

        /** @var array<string, mixed> $paths */
        $paths = is_array($doc['paths'] ?? null) ? $doc['paths'] : [];
        $bearerOps = 0;

        foreach ($paths as $path => $item) {
            if (!is_array($item)) {
                continue;
            }
            foreach ($item as $verb => $op) {
                if (!in_array($verb, self::HTTP_VERBS, true) || !is_array($op)) {
                    continue;
                }

                /** @var mixed $security */
                $security = $op['security'] ?? null;
                if (!is_array($security)) {
                    continue;
                }

                $usesBearer = false;
                $usesCookie = false;
                foreach ($security as $requirement) {
                    if (is_array($requirement) && array_key_exists('bearerAuth', $requirement)) {
                        $usesBearer = true;
                    }
                    if (is_array($requirement) && array_key_exists('sessionCookie', $requirement)) {
                        $usesCookie = true;
                    }
                }
                if (!$usesBearer) {
                    continue;
                }
                $bearerOps++;

                $key = strtoupper($verb) . ' ' . $path;
                if (!$usesCookie) {
                    $problems[] = sprintf('%s uses bearerAuth but lacks the sessionCookie alternative.', $key);
                    continue;
                }

                // Canonical shape: two ALTERNATIVE requirements (OR), bearer first —
                // not one AND-combined requirement carrying both keys.
                if ($security !== [['bearerAuth' => []], ['sessionCookie' => []]]) {
                    $problems[] = sprintf('%s declares a non-canonical bearer/cookie alternative shape.', $key);
                }
            }
        }

        if ($bearerOps !== 380) {
            $problems[] = sprintf(
                'expected 380 bearer-authenticated operations, saw %d — re-measure on a red and rotate '
                    . '(CP-002); 380 after S-server-once-37b registered the member series-rule read '
                    . 'pair — GET /api/v1/livetv/series-rules + /{id} (both bearer+cookie ops); '
                    . '378 after S-server-once-37 registered the seven member LiveTV read/play '
                    . 'ops (bearer+cookie); 371 after S-server-once-34 registered GET /api/v1/people and '
                    . 'GET /api/v1/people/{id}/items (the people browse pair, both bearer+cookie ops); '
                    . '369 after S-server-once-33 registered POST /api/v1/auth/me/password '
                    . '(the authenticated self-change rail, a bearer+cookie op); was 368 after '
                    . 'S-server-once-35c registered GET /api/v1/music/{id}/lyrics '
                    . '(the embedded-lyrics surface, a bearer+cookie op); 367 after S-server-once-32 '
                    . 'registered the playlist export/import pair (both bearer+cookie ops).',
                $bearerOps
            );
        }

        foreach (['/api/v1/auth/login', '/api/v1/auth/register', '/api/v1/auth/refresh'] as $publicPath) {
            $op = is_array($paths[$publicPath] ?? null) ? ($paths[$publicPath]['post'] ?? null) : null;
            if (is_array($op) && $op['security'] !== []) {
                $problems[] = sprintf('POST %s is auth-establishment and must keep security: [].', $publicPath);
            }
        }

        return $problems;
    }

    /**
     * Mutation helper: remove every `sessionCookie` alternative from the parsed
     * document, returning the mutated doc and how many operations it touched.
     *
     * @param array<string, mixed> $doc
     *
     * @return array{0: array<string, mixed>, 1: int}
     */
    private function stripCookieAlternatives(array $doc): array
    {
        $count = 0;
        foreach ($doc['paths'] ?? [] as $path => $item) {
            if (!is_array($item)) {
                continue;
            }
            foreach ($item as $verb => $op) {
                if (!in_array($verb, self::HTTP_VERBS, true) || !is_array($op) || !is_array($op['security'] ?? null)) {
                    continue;
                }
                $touched = false;
                foreach ($op['security'] as $index => $requirement) {
                    if (is_array($requirement) && array_key_exists('sessionCookie', $requirement)) {
                        unset($op['security'][$index]);
                        $touched = true;
                    }
                }
                if ($touched) {
                    $count++;
                    $doc['paths'][$path][$verb]['security'] = array_values($op['security']);
                }
            }
        }

        return [$doc, $count];
    }

    /**
     * @param array<string, mixed> $doc
     *
     * @return list<string>
     */
    private function successCodeReport(array $doc): array
    {
        $problems = [];

        foreach (self::adjudicatedSuccessCodes() as [$verb, $path, $code, $emitter]) {
            $key = strtoupper($verb) . ' ' . $path;

            $op = $doc['paths'][$path][$verb] ?? null;
            if (!is_array($op)) {
                $problems[] = sprintf('%s vanished from the spec (adjudicated success code %s).', $key, $code);
                continue;
            }

            /** @var array<string, mixed> $responses */
            $responses = is_array($op['responses'] ?? null) ? $op['responses'] : [];

            if (!array_key_exists($code, $responses)) {
                $problems[] = sprintf(
                    '%s does not declare adjudicated success code %s (declared [%s]).',
                    $key,
                    $code,
                    implode(', ', array_map('strval', array_keys($responses)))
                );
            } else {
                // Psalm note: the fetch goes through this local, not a second literal
                // offset — YAML success codes are numeric strings that PHP coerces to
                // int keys, and re-indexing $responses by a narrowed literal trips
                // InvalidArrayOffset while the declared-code check itself must stay.
                /** @var mixed $declared */
                $declared = $responses[$code];

                if ($code === '204' && is_array($declared) && array_key_exists('content', $declared)) {
                    $problems[] = sprintf('%s declares a body for 204; No Content is empty on the wire.', $key);
                }

                if ($code === '302' && !(is_array($declared) && isset($declared['headers']['Location']['schema']))) {
                    $problems[] = sprintf('%s declares 302 without a Location header contract.', $key);
                }
            }

            // None of the 34 adjudicated operations may carry a "200" success key:
            // each either never had one or the one it had was the fiction M-24 removed.
            if (array_key_exists('200', $responses)) {
                $problems[] = sprintf('%s declares a ghost "200" on top of the adjudicated %s.', $key, $code);
            }

            $emitterFile = self::REPO . '/' . $emitter;
            if (!is_file($emitterFile)) {
                $problems[] = sprintf('%s emitter %s no longer exists — re-adjudicate the pair.', $key, $emitter);
            } elseif (!str_contains((string) file_get_contents($emitterFile), '->status(' . $code . ')')) {
                $problems[] = sprintf(
                    '%s emitter %s no longer carries the literal ->status(%s) the spec now declares.',
                    $key,
                    $emitter,
                    $code
                );
            }
        }

        sort($problems);

        return $problems;
    }

    /**
     * Rewrite the probe operation's adjudicated "201" key back to a "200" — the exact
     * reversion class this leg exists to catch.
     */
    private function revertSessionsProbeToGhostTwoZeroZero(): string
    {
        $lines = explode("\n", $this->specContents());
        $anchor = '      operationId: "post_api_v1_sessions"';
        $start = array_search($anchor, $lines, true);
        $this->assertIsInt(
            $start,
            'mutation anchor vanished: POST /api/v1/sessions lost its operationId — the leg fixture shape changed.'
        );

        $mutated = false;
        for ($i = $start + 1; $i < count($lines); $i++) {
            if (str_starts_with($lines[$i], '      operationId: "') || preg_match('/^  "/', $lines[$i]) === 1) {
                break;
            }
            if ($lines[$i] === '        "201":') {
                $lines[$i] = '        "200":';
                $mutated = true;
                break;
            }
        }

        $this->assertTrue(
            $mutated,
            'planted regression did not apply: no "201" key found within POST /api/v1/sessions'
            . ' — the adjudicated spec shape this mutation guard assumes has changed.'
        );

        return implode("\n", $lines);
    }

    // -----------------------------------------------------------------
    // Mutation helpers (spec-content only; the registry is always live)
    // -----------------------------------------------------------------

    private function tempFile(string $contents): string
    {
        $path = $this->tempDir . '/mutated-' . uniqid('', true) . '.yaml';
        file_put_contents($path, $contents);

        return $path;
    }

    /**
     * @param list<string> $report
     */
    private function reportMentions(array $report, string $needle): bool
    {
        foreach ($report as $line) {
            if (str_starts_with($line, $needle)) {
                return true;
            }
        }

        return false;
    }

    private function specContents(): string
    {
        return (string) file_get_contents(self::SPEC);
    }

    /**
     * Append a phantom path (documented but never registered) just before `components:`.
     * Its `[AuthMiddleware]`/`security: []` pairing is deliberately incoherent: the
     * line-wise currency reader only inspects `x-phlix-middleware`, so the pair keeps the
     * fixture minimal, and this string is a throwaway in-memory mutation that is never
     * written back to the real spec — do NOT copy-adapt it into a committed operation.
     */
    private function withPhantomPath(): string
    {
        $insertion = "  \"/api/v1/s65-planted-phantom\":\n"
            . "    get:\n"
            . "      operationId: \"get_api_v1_s65_planted_phantom\"\n"
            . "      tags: [\"System\"]\n"
            . "      summary: \"Planted phantom (drift proof only)\"\n"
            . "      x-phlix-middleware: [AuthMiddleware]\n"
            . "      security: []\n"
            . "      responses:\n"
            . "        \"200\":\n"
            . "          description: \"Success.\"\n"
            . "\n";

        return str_replace("\ncomponents:\n", "\n" . $insertion . "components:\n", $this->specContents());
    }

    /**
     * Remove a whole path item (its key line through the line before the next path key or
     * the closing section key), so the served route it documented vanishes from the spec.
     */
    private function withoutPath(string $path): string
    {
        $lines = explode("\n", $this->specContents());
        $keyLine = '  "' . $path . '":';
        $start = array_search($keyLine, $lines, true);
        $this->assertIsInt($start, "mutation target path {$path} is not present in the spec");

        $end = $start + 1;
        $total = count($lines);
        while ($end < $total) {
            $candidate = $lines[$end];
            $isNextPath = preg_match('/^  "(\/[^"]*)":$/', $candidate) === 1;
            $isClosingKey = preg_match('/^[A-Za-z_][A-Za-z0-9_.-]*:/', $candidate) === 1;
            if ($isNextPath || $isClosingKey) {
                break;
            }
            $end++;
        }

        array_splice($lines, $start, $end - $start);

        return implode("\n", $lines);
    }

    /**
     * Rewrite the probe path's operation to claim a DIFFERENT middleware chain than the
     * registry actually composes for it.
     */
    private function regateProbe(): string
    {
        $lines = explode("\n", $this->specContents());
        $keyLine = '  "' . self::PROBE_PATH . '":';
        $start = array_search($keyLine, $lines, true);
        $this->assertIsInt($start);

        $total = count($lines);
        $mutated = false;
        for ($i = $start + 1; $i < $total; $i++) {
            // Stay inside the probe path item: stop at the next path key or section key,
            // so a probe missing its own middleware line can never mutate a sibling.
            $isNextPath = preg_match('/^  "(\/[^"]*)":$/', $lines[$i]) === 1;
            $isClosingKey = preg_match('/^[A-Za-z_][A-Za-z0-9_.-]*:/', $lines[$i]) === 1;
            if ($isNextPath || $isClosingKey) {
                break;
            }
            if (preg_match('/^      x-phlix-middleware: \[.*\]$/', $lines[$i]) === 1) {
                $lines[$i] = '      x-phlix-middleware: [AuthMiddleware, AdminMiddleware]';
                $mutated = true;
                break;
            }
        }

        $this->assertTrue(
            $mutated,
            'planted drift did not apply: no x-phlix-middleware line found within '
            . self::PROBE_PATH . ' — the fixture shape the mutation guard assumes has changed.'
        );

        return implode("\n", $lines);
    }
}
