<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Contracts;

use DI\ContainerBuilder;
use Phlix\Common\Container\ContainerFactory;
use Phlix\Common\Container\ServiceProviderInterface;
use Phlix\Common\Database\ConnectionPool;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Server\Core\Application;
use Phlix\Server\Http\RequestContext;
use Phlix\Server\Http\Router;
use Phlix\Server\WebPortal\WebPortalRouter;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use Symfony\Component\Yaml\Yaml;
use Workerman\MySQL\Connection;

use function DI\factory;

/**
 * S-once-21 — the openapi.yaml SECURITY-SURFACE guard (finding phlix-server-once-003).
 *
 * ## The defect this guard closes
 *
 * `openapi.yaml` rode `security: []` on ~100 operations. Most are genuinely anonymous
 * by design (auth ceremonies, SignedUrl stream routes, health probes, public discovery).
 * But forty-six of them — the whole `/api/v1/libraries*` family, `/api/v1/admin/webhooks*`,
 * `/api/v1/admin/sync/*`, the playback-session family, `me/webauthn/credentials`,
 * `me/continue-watching`, `media/{id}/poster(s)`, `media/{id}/match/*`, `auth/me`, the
 * Trakt OAuth callback (admin-gated in-handler before any state handling), and the
 * AuthMiddleware-gated chapters-thumbnail/trickplay pair — enforce authentication for
 * real (route-level `AuthMiddleware`, or `requireAuth()`/`requireAdmin()` guards inside
 * the handler emitting a 401 `auth.required`). A consumer reading the spec believed those
 * endpoints were public: the exact "documentation lies about the security surface" class.
 * This step flips them to the canonical bearer + sessionCookie advertising; this file is
 * the tripwire that keeps them honest.
 *
 * ## Why the verdicts are derived, not listed
 *
 * There is no hand-maintained table of "which ops must advertise security" — a table
 * rots exactly the way the spec rotted. Both legs recompose the LIVE served surface from
 * the production container (identical harness to {@see OpenapiSpecCurrencyTest}: portal
 * table first, `Application` winning every overlap, 404-fall-through dispatch law), then:
 *
 *  - LEG A (chain-gated): an operation whose real middleware chain carries `AuthMiddleware`
 *    or `AdminMiddleware` while the spec advertises nothing is a lie — the route itself
 *    refuses the anonymous caller.
 *  - LEG B (handler-enforced): an operation whose registered `[controller, method]` handler
 *    body actually enforces identity — a `requireAuth()`/`requireAdmin()` call, an
 *    `auth.required` refusal, or a `$request->userId` entry-read paired with a 401 — while
 *    the spec advertises nothing. This leg is what catches the library/posters families:
 *    they are registered at route level with an EMPTY chain (Application wins the overlap,
 *    {@see OpenapiSpecCurrencyTest} class docblock), so only the handler's own guard calls
 *    prove they are authenticated.
 *
 * The spec side is parsed straight from the committed YAML on every assertion. Both legs
 * fail with the offending `"<VERB> <path>"` keys NAMED (plus, for Leg B, the enforcing
 * `class::method`), never with a bare count, so a regression points at the operation to fix.
 *
 * ## Anti-vacuity
 *
 * {@see self::ANONYMOUS_OPERATIONS} pins the measured size of the `security: []` set — a
 * mass-deletion of the key (or a walker that stops seeing operations) cannot pass silently.
 * The floor on walked ops mirrors the currency test so a collapsed container cannot make
 * either leg vacuously green, and the planted-reversion test re-convicts one known-gated
 * operation per leg from the pristine committed bytes (proving each leg's teeth, and — for
 * `GET /api/v1/libraries` — proving Leg B detects handler enforcement with Leg A silent, so
 * the two legs are not the same detector wearing two hats).
 */
final class OpenapiSecuritySurfaceTest extends TestCase
{
    private const REPO = __DIR__ . '/../../../..';

    private const SPEC = self::REPO . '/openapi.yaml';

    /** Same anti-collapse floor as the sibling currency test (S164). */
    private const MINIMUM_OPERATIONS = 350;

    /**
     * @var list<string>
     */
    private const HTTP_VERBS = ['get', 'put', 'post', 'delete', 'options', 'head', 'patch', 'trace'];

    /**
     * Route middleware whose presence means "the route refuses anonymous callers" — the
     * set whose operations must never advertise `security: []`.
     *
     * @var list<string>
     */
    private const GATING_MIDDLEWARE = ['AuthMiddleware', 'AdminMiddleware'];

    /**
     * Measured size of the committed `security: []` set after the S-once-21 honest-security
     * flip (101 ops to 45+1 flipped to 55 remaining); 56 after S-server-once-33 registered the
     * public redeem op POST /api/v1/auth/reset-password. Rotate ONLY from a measured red, in the
     * commit that moves the set — the same law as the bearer-carrier pin next door.
     */
    private const ANONYMOUS_OPERATIONS = 56;

    private string $tempDir = '';

    private string $loggerConfigPath = '';

    private ?ContainerInterface $sharedContainer = null;

    private ?Application $sharedApplication = null;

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

        // Identical hygiene to OpenapiSpecCurrencyTest: process-static identity must not
        // leak into (or from) the recomposed container, and the temp logger keeps the
        // boot paths writing to scratch, never to the repo.
        RequestContext::setUserId(null);
        RequestContext::setProfileId(null);

        $this->tempDir = sys_get_temp_dir() . '/phlix_once21_' . uniqid('', true);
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
    // Legs
    // -----------------------------------------------------------------

    public function testNoChainGatedOperationAdvertisesItselfAnonymous(): void
    {
        $problems = $this->chainLegReport($this->committedSpec(), $this->composedRegistry());

        $this->assertSame(
            [],
            $problems,
            "operations gated by AuthMiddleware/AdminMiddleware at route level must not carry security: []:\n"
            . implode("\n", $problems)
        );
    }

    public function testNoHandlerEnforcedOperationAdvertisesItselfAnonymous(): void
    {
        $problems = $this->handlerLegReport($this->committedSpec(), $this->composedRegistry());

        $this->assertSame(
            [],
            $problems,
            "operations whose registered handler enforces identity must not carry security: []:\n"
            . implode("\n", $problems)
        );
    }

    public function testTheAnonymousOperationSetMatchesTheMeasuredCensus(): void
    {
        $anonymous = $this->anonymousKeys($this->committedSpec());

        $this->assertCount(
            self::ANONYMOUS_OPERATIONS,
            $anonymous,
            sprintf(
                'the committed security: [] set holds %d operations, not the measured %d; '
                . 're-measure on a red and rotate ANONYMOUS_OPERATIONS in the same commit that moves the set',
                count($anonymous),
                self::ANONYMOUS_OPERATIONS
            )
        );
    }

    public function testPlantedAnonymousReversionsAreConvictedByName(): void
    {
        $spec = $this->committedSpec();
        $registry = $this->composedRegistry();

        // Control: the committed bytes pass both legs.
        $this->assertSame([], $this->chainLegReport($spec, $registry), 'control: committed spec is chain-clean');
        $this->assertSame([], $this->handlerLegReport($spec, $registry), 'control: committed spec is handler-clean');

        // Plant 1 (Leg A teeth): POST /api/v1/sessions is registered under AuthMiddleware;
        // reverting it to security: [] must be convicted by name.
        $plantedA = $spec;
        $plantedA['paths']['/api/v1/sessions']['post']['security'] = [];
        $this->assertSame(
            ['POST /api/v1/sessions gated by AuthMiddleware at route level yet declares security: []'],
            $this->chainLegReport($plantedA, $registry),
            'the chain leg must convict the planted sessions reversion by operation key'
        );

        // Plant 2 (Leg B teeth, Leg A independence): GET /api/v1/libraries is registered
        // with an EMPTY route chain (Application wins the overlap) yet LibraryController::index
        // itself calls requireAuth(); reverting it to security: [] must be convicted by the
        // handler leg and NOT by the chain leg.
        $plantedB = $spec;
        $plantedB['paths']['/api/v1/libraries']['get']['security'] = [];
        $handlerProblems = $this->handlerLegReport($plantedB, $registry);
        $chainProblems = $this->chainLegReport($plantedB, $registry);

        $this->assertSame(
            $handlerProblems,
            ['GET /api/v1/libraries enforced by Phlix\Server\Http\Controllers\LibraryController::index'],
            'the handler leg must convict the planted libraries reversion by operation key + enforcing method'
        );
        $this->assertSame(
            [],
            $chainProblems,
            'the chain leg must stay silent for a handler-only route'
        );
    }

    // -----------------------------------------------------------------
    // Report builders — pure over (doc, registry) so the planted tests reuse them
    // -----------------------------------------------------------------

    /**
     * @param array<string, mixed>             $doc
     * @param array<string, array{chain: list<string>, handler: mixed}> $registry
     *
     * @return list<string>
     */
    private function chainLegReport(array $doc, array $registry): array
    {
        $problems = [];
        foreach ($this->walkOperations($doc, $registry) as $key => [$operation, $entry]) {
            if ($this->advertisesSecurity($operation)) {
                continue;
            }

            $gates = array_values(array_intersect($entry['chain'], self::GATING_MIDDLEWARE));
            if ($gates !== []) {
                $problems[] = sprintf(
                    '%s gated by %s at route level yet declares security: []',
                    $key,
                    implode('+', $gates)
                );
            }
        }

        return $problems;
    }

    /**
     * @param array<string, mixed>             $doc
     * @param array<string, array{chain: list<string>, handler: mixed}> $registry
     *
     * @return list<string>
     */
    private function handlerLegReport(array $doc, array $registry): array
    {
        $problems = [];
        foreach ($this->walkOperations($doc, $registry) as $key => [$operation, $entry]) {
            if ($this->advertisesSecurity($operation)) {
                continue;
            }

            $enforcer = $this->enforcingHandlerMethod($entry['handler']);
            if ($enforcer !== null) {
                $problems[] = sprintf('%s enforced by %s', $key, $enforcer);
            }
        }

        return $problems;
    }

    /**
     * Every spec operation that also exists in the live registry, paired with its entry.
     * Ops absent from the registry are skipped — the bijection leg in the currency test
     * owns phantom documentation; this guard owns security honesty on the served surface.
     *
     * @param array<string, mixed>                                       $doc
     * @param array<string, array{chain: list<string>, handler: mixed}> $registry
     *
     * @return iterable<string, array{0: array<string, mixed>, 1: array{chain: list<string>, handler: mixed}}>
     */
    private function walkOperations(array $doc, array $registry): iterable
    {
        $walked = 0;

        foreach ((array) ($doc['paths'] ?? []) as $path => $item) {
            $this->assertIsString($path, 'every paths key must be a path template');
            $this->assertIsArray($item, "{$path} must be a path-item mapping");

            foreach (self::HTTP_VERBS as $verb) {
                if (!array_key_exists($verb, $item)) {
                    continue;
                }

                $operation = $item[$verb];
                $this->assertIsArray($operation, "{$verb} {$path} must be an operation mapping");
                $key = strtoupper($verb) . ' ' . $path;
                if (!array_key_exists($key, $registry)) {
                    continue;
                }

                $walked++;
                yield $key => [$operation, $registry[$key]];
            }
        }

        $this->assertGreaterThanOrEqual(
            self::MINIMUM_OPERATIONS,
            $walked,
            sprintf(
                'ANTI-VACUITY: the security-surface walker only saw %d operations (floor %d) — '
                . 'a collapsed registry or a gutted paths: section would make both legs vacuously green.',
                $walked,
                self::MINIMUM_OPERATIONS
            )
        );
    }

    /**
     * True when the operation advertises at least one real security requirement.
     * A missing `security:` key counts as NOT advertising: this spec carries no global
     * `security:` block, so an operation with no key is anonymous exactly like `[]`.
     *
     * @param array<string, mixed> $operation
     */
    private function advertisesSecurity(array $operation): bool
    {
        if (!array_key_exists('security', $operation)) {
            return false;
        }

        $this->assertIsArray($operation['security'], 'operation security must be a list of requirement maps');

        return $operation['security'] !== [];
    }

    /**
     * @param array<string, mixed> $doc
     *
     * @return list<string>
     */
    private function anonymousKeys(array $doc): array
    {
        $keys = [];
        foreach ((array) ($doc['paths'] ?? []) as $path => $item) {
            foreach (self::HTTP_VERBS as $verb) {
                if (!is_array($item) || !array_key_exists($verb, $item)) {
                    continue;
                }

                $operation = $item[$verb];
                $isAnonymous = is_array($operation)
                    && array_key_exists('security', $operation)
                    && $operation['security'] === [];
                if ($isAnonymous) {
                    $keys[] = strtoupper($verb) . ' ' . $path;
                }
            }
        }

        sort($keys);

        return $keys;
    }

    /**
     * Resolve a registered handler to the `Class::method` it enforces, or null when the
     * handler is not a class-method pair (closures are the chain leg's domain) or its
     * body does not enforce identity.
     *
     * @param mixed $handler
     */
    private function enforcingHandlerMethod(mixed $handler): ?string
    {
        if (!is_array($handler) || count($handler) !== 2 || !is_string($handler[1])) {
            return null;
        }

        [$target, $method] = $handler;
        $class = is_object($target) ? get_class($target) : (string) $target;

        if (!class_exists($class) || !method_exists($class, $method)) {
            throw new RuntimeException(
                "registered handler {$class}::{$method} does not resolve — the harness assumed the wrong shape"
            );
        }

        $reflection = new ReflectionMethod($class, $method);
        if (!$this->enforcesAuth($reflection)) {
            return null;
        }

        return $class . '::' . $method;
    }

    private function enforcesAuth(ReflectionMethod $method): bool
    {
        $body = $this->methodSource($method);

        if (preg_match('/\$this->(requireAuth|requireAdmin)\s*\(/', $body) === 1) {
            return true;
        }

        if (str_contains($body, 'auth.required')) {
            return true;
        }

        return str_contains($body, '$request->userId')
            && (str_contains($body, '401') || str_contains($body, 'Unauthorized'));
    }

    /** @var array<string, string> file path => cached contents */
    private array $sourceCache = [];

    private function methodSource(ReflectionMethod $method): string
    {
        $file = (string) $method->getFileName();
        $this->sourceCache[$file] ??= (string) file_get_contents($file);

        $lines = explode("\n", $this->sourceCache[$file]);

        return implode("\n", array_slice(
            $lines,
            $method->getStartLine() - 1,
            $method->getEndLine() - $method->getStartLine() + 1
        ));
    }

    // -----------------------------------------------------------------
    // Spec side
    // -----------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function committedSpec(): array
    {
        $this->assertFileExists(self::SPEC, 'the spec under guard must exist at the repo root');

        $doc = Yaml::parseFile(self::SPEC);
        $this->assertIsArray($doc, 'openapi.yaml must parse to a mapping');
        $this->assertArrayHasKey('paths', $doc, 'the guarded spec must have a paths: section');

        return $doc;
    }

    // -----------------------------------------------------------------
    // Registry side — the production container, MySQL doubled (sibling harness)
    // -----------------------------------------------------------------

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

    /**
     * @return array<string, array{chain: list<string>, handler: mixed}>
     */
    private function composedRegistry(): array
    {
        $appTable = $this->flattenWithHandlers($this->routerOf($this->application()));
        $portalTable = $this->flattenWithHandlers($this->routerOf($this->container()->get(WebPortalRouter::class)));

        $registry = $portalTable;
        foreach ($appTable as $key => $entry) {
            $registry[$key] = $entry;
        }

        ksort($registry);

        if (count($registry) < self::MINIMUM_OPERATIONS) {
            $this->fail(sprintf(
                'ANTI-VACUITY: the composed served surface holds %d operation(s), below the %d floor. '
                . 'Either a loader was hollowed out or this harness stopped reading the production '
                . 'container (a hand-rolled one collapses to 53). The security guard is NOT guarding.',
                count($registry),
                self::MINIMUM_OPERATIONS
            ));
        }

        return $registry;
    }

    /**
     * @return array<string, array<string, array<string, mixed>>>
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

    /**
     * @param array<string, array<string, array<string, mixed>>> $routes
     *
     * @return array<string, array{chain: list<string>, handler: mixed}>
     */
    private function flattenWithHandlers(array $routes): array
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

                $out[strtoupper($method) . ' ' . $path] = [
                    'chain' => $chain,
                    'handler' => $entry['handler'] ?? null,
                ];
            }
        }

        return $out;
    }
}
