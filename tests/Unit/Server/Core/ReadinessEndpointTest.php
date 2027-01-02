<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Core;

use DI\ContainerBuilder;
use Phlix\Common\Container\ContainerFactory;
use Phlix\Common\Container\ServiceProviderInterface;
use Phlix\Common\Database\ConnectionPool;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Server\Core\Application;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\RequestContext;
use Phlix\Server\Http\Response;
use Phlix\Server\WebSocket\WebSocketServer;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use RuntimeException;
use Workerman\MySQL\Connection;

use function DI\factory;

/**
 * S-server-once-27 — the dependency-aware readiness endpoint (findings once-039
 * + once-040): `GET /readiness` still probes DATABASE and the WEBSOCKET
 * LISTENER on every request and still flips the HTTP code when either is down,
 * while the cheap liveness `GET /health` stays exactly the no-probe answer
 * systemd, Docker HEALTHCHECK and the k8s liveness probes already depend on.
 *
 * ## The defect pair this pins shut
 *
 * - once-039: `/health` answered `status: ok` whenever the HTTP loop was alive,
 *   probing no dependency — a DB the pool cannot lease through was invisible.
 * - once-040: the WS worker is best-effort (start.php's catch only
 *   trigger_error's `Failed to set up WebSocket worker`), so a persistently
 *   dead `:8097` listener was invisible to every shipped HTTP probe.
 *
 * ## Shape of the contract pinned here
 *
 * - 200 + `status: ok` only when BOTH probes pass; 503 + `status: degraded`
 *   otherwise. WHICH probe failed is not on the wire: S-http-040 (finding
 *   http-056, AUTHZ-005) collapsed the anonymous body to that single
 *   aggregate token, because `checks.database.ok` plus
 *   `checks.websocket.ok`/`listening` let any unauthenticated scanner read
 *   which dependency was down and infer the deployment behind it — an
 *   infrastructure oracle. The keys are asserted ABSENT here (the "booleans
 *   gone" pin), and a DB-down response is proven indistinguishable in shape
 *   from a WS-down one.
 * - The DB verdict rides the pooled `SELECT 1` path and is memoized a few
 *   seconds (probe-stampede law) — proven by a twice-dispatch mock-count pin.
 * - Exception detail NEVER reaches the wire (info-disclosure law): the refused
 *   upstream here carries a planted host/port string that must not appear.
 * - The WS verdict is the cross-process heartbeat stamp
 *   (WebSocketServer::isLivenessFresh), NOT a live socket touch: absent or
 *   stale stamp flips the aggregate to degraded while the HTTP process stays
 *   alive — which is the observable that takes a unit out of rotation when the
 *   listener dies.
 * - `/health` is unaffected by dependency failures (liveness separation is
 *   the point): control dispatch stays 200 with a connection whose probe query
 *   throws and the stamp missing, and it must not touch the pool at all
 *   (never() pin).
 *
 * ## Planted-drift proof
 *
 * Delete the `/readiness` registration → route tests red on 404. Force
 * `$database = true` in the handler → dbDown case red on the 503 code. Force
 * `$websocket = true` → wsDown/stale cases red. Re-add a per-dependency key to
 * the payload → the aggregate-shape pin reds on the key list and the
 * indistinguishability test reds on the differing key sets. Drop the memo
 * guard in probeDatabase() → the twice-dispatch mock-count reds with "expected
 * 1 invocation, 2 received". Echo the exception message into the payload → the
 * absence pin reds on the planted substrings. All green on the shipped code.
 */
final class ReadinessEndpointTest extends TestCase
{
    private const READINESS_PATH = '/readiness';
    private const LIVENESS_PATH = '/health';

    /**
     * A realistic pool failure whose text must stay server-side: workerman/mysql
     * surfaces connection refusals verbatim, and this one plants an internal
     * host:port the response must never echo (info-disclosure law).
     */
    private const PLANTED_POOL_ERROR = 'Connection to db-primary.internal.example.com:3307 failed: Connection refused';

    private string $tempDir = '';
    private string $loggerConfigPath = '';
    private string $stampPath = '';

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

        // Global middleware reads process-static RequestContext; a leaked id
        // would flip dispatches. Cleared both ends, mirroring the auth-guard harness.
        RequestContext::setUserId(null);
        RequestContext::setProfileId(null);

        $this->tempDir = sys_get_temp_dir() . '/phlix_once27_' . uniqid('', true);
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

        // Route the heartbeat stamp into this test's temp dir; absent stamp means
        // listener-down by default, and each case that needs UP writes it fresh.
        $this->stampPath = $this->tempDir . '/ws-liveness';
        putenv(WebSocketServer::LIVENESS_FILE_ENV . '=' . $this->stampPath);
    }

    #[\Override]
    protected function tearDown(): void
    {
        // S439 residue sweep (same rationale as HealthRoutesAuthGuardTest): the
        // production container graph mints shared queue dirs at default paths.
        foreach (['media_asset', 'similarity'] as $sharedQueueName) {
            $sharedDir = \Phlix\Config\JobQueuePaths::dir($sharedQueueName);
            if (is_dir($sharedDir)) {
                foreach (glob($sharedDir . '/*') ?: [] as $queued) {
                    @unlink($queued);
                }
                @rmdir($sharedDir);
            }
        }

        putenv(WebSocketServer::LIVENESS_FILE_ENV);
        RequestContext::setUserId(null);
        RequestContext::setProfileId(null);
        LoggerFactory::reset();
        // 2026-12-16 (PHPUnit 12, CI-serial Server corpus): a bare reset here left
        // the factory uninitialized; the next LoggerFactory::get() in this one-process
        // run belted its once-014 announcement into that test's captured output.
        // Restore the shipped config at the boundary: deterministic file-start, no fallback.
        LoggerFactory::init(dirname(__DIR__, 4) . '/config/logger.php');

        // Recursive sweep — some cases mint nested dirs under tempDir, and the
        // estate-wide ZeroResidueCensus complains about any /tmp/phlix_* left
        // behind. Literal tempDir path only; no globs into rm.
        if (is_dir($this->tempDir)) {
            $sweep = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($this->tempDir, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($sweep as $entry) {
                if ($entry->isDir()) {
                    @rmdir($entry->getPathname());
                } else {
                    @unlink($entry->getPathname());
                }
            }
            @rmdir($this->tempDir);
        }

        parent::tearDown();
    }

    // -----------------------------------------------------------------
    // Fixtures
    // -----------------------------------------------------------------

    private function container(): ContainerInterface
    {
        $providers = ContainerFactory::defaultProviders();

        // Bind the MySQL Connection to a plain double: the production provider
        // graph resolves it eagerly at first container get (mirrors the S437
        // guard harness); the readiness probe itself talks only to the pool
        // double injected per-test below.
        $connection = $this->createMock(Connection::class);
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

        return ContainerFactory::create([
            'logger_config_path' => $this->loggerConfigPath,
            'db_config_path' => null,
        ], $providers);
    }

    /**
     * A Connection double whose SELECT 1 succeeds (returns a truthy row set).
     */
    private function liveConnection(): Connection
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('query')->willReturn([['1' => 1]]);

        return $connection;
    }

    /**
     * A Connection double whose queries throw — the readiness probe's SELECT 1
     * meets a dead upstream and must fold into verdict:false, never surface.
     */
    private function deadConnection(): Connection
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('query')->willThrowException(new RuntimeException(self::PLANTED_POOL_ERROR));

        return $connection;
    }

    /**
     * Production Application with a per-test ConnectionPool double handing back
     * the supplied connection double (default: a live SELECT 1). DB-down cases
     * inject a dead connection (probe level) or build their own pool double
     * (lease level) — throwing on every lease is NOT an option because the
     * Application constructor itself leases one while wiring the Trakt routes.
     */
    private function application(?Connection $connection = null): Application
    {
        $pool = $this->createMock(ConnectionPool::class);
        $pool->method('getPooledConnection')->willReturn($connection ?? $this->liveConnection());

        return new Application($this->container(), ['hub' => ['config_dir' => $this->tempDir]], $pool);
    }

    private function writeStamp(int $timestamp): void
    {
        file_put_contents($this->stampPath, (string) $timestamp);
    }

    private function request(string $path): Request
    {
        $request = new Request();
        $request->method = 'GET';
        $request->path = $path;
        $request->remoteIp = '127.0.0.1';

        return $request;
    }

    /**
     * @return array<string, mixed>
     */
    private function body(Response $response): array
    {
        $decoded = json_decode((string) $response->body, true);
        $this->assertIsArray($decoded, 'response body must be a JSON object');

        /** @var array<string, mixed> $decoded */
        return $decoded;
    }

    /**
     * The anonymous readiness body is the aggregate and nothing else (S-http-040,
     * finding http-056): exactly the three top-level keys, `status` carrying the
     * ok/degraded token, and NO boolean anywhere — neither the old
     * `checks.database.ok` / `checks.websocket.ok` / `listening` trio nor any
     * replacement that names which dependency failed.
     */
    private function assertAggregateBodyOnly(Response $served, string $expectedStatus): void
    {
        $body = $this->body($served);

        $this->assertSame(
            ['status', 'timestamp', 'version'],
            array_keys($body),
            'the anonymous body must carry the aggregate token only — a per-dependency key is an oracle',
        );
        $this->assertSame($expectedStatus, $body['status']);
        $this->assertStringNotContainsString('checks', (string) $served->body);
        $this->assertDoesNotMatchRegularExpression(
            '/\b(?:true|false)\b/',
            (string) $served->body,
            'no dependency verdict may be serialised to an anonymous caller',
        );
    }

    // -----------------------------------------------------------------
    // 1. Both dependencies up → 200 + the ok token, aggregate shape only
    // -----------------------------------------------------------------

    public function testBothUpAnswers200WithTheAggregateTokenOnly(): void
    {
        $this->writeStamp(time());

        $served = $this->application()->dispatch($this->request(self::READINESS_PATH));

        $this->assertSame(200, $served->statusCode);
        $this->assertAggregateBodyOnly($served, 'ok');
    }

    // -----------------------------------------------------------------
    // 2. DB down → 503 + degraded, exception text never on the wire, and
    //    the body tells the caller nothing about WHICH probe failed
    // -----------------------------------------------------------------

    public function testDatabaseDownFlipsTheAggregateToDegraded(): void
    {
        $this->writeStamp(time());

        $served = $this->application($this->deadConnection())
            ->dispatch($this->request(self::READINESS_PATH));

        $this->assertSame(503, $served->statusCode);
        $this->assertAggregateBodyOnly($served, 'degraded');

        $this->assertStringNotContainsString('db-primary.internal.example.com', (string) $served->body);
        $this->assertStringNotContainsString('3307', (string) $served->body);
        $this->assertStringNotContainsString('Connection refused', (string) $served->body);
    }

    public function testPoolLeaseFailureCountsAsDown(): void
    {
        $this->writeStamp(time());

        // The constructor leases connections while wiring the Trakt routes, so
        // arming the throwing lease AFTER boot is the honest seam: by dispatch
        // time the probe meets an un-leasable pool, and readiness must report
        // the DB down — never 500, never leak the error text.
        $good = $this->liveConnection();
        $leaseGate = new \stdClass();
        $leaseGate->throwing = false;
        $pool = $this->createMock(ConnectionPool::class);
        $pool->method('getPooledConnection')->willReturnCallback(
            static function () use ($leaseGate, $good): Connection {
                if ($leaseGate->throwing) {
                    throw new RuntimeException(self::PLANTED_POOL_ERROR);
                }

                return $good;
            }
        );

        $application = new Application($this->container(), ['hub' => ['config_dir' => $this->tempDir]], $pool);
        $leaseGate->throwing = true;

        $served = $application->dispatch($this->request(self::READINESS_PATH));

        $this->assertSame(503, $served->statusCode);
        $this->assertAggregateBodyOnly($served, 'degraded');
        $this->assertStringNotContainsString('db-primary.internal.example.com', (string) $served->body);
    }

    // -----------------------------------------------------------------
    // 3. WS listener down → 503 + degraded (once-040 observable preserved;
    //    only its REPORTING collapsed) — and the two failure classes are
    //    byte-shape indistinguishable to an anonymous caller
    // -----------------------------------------------------------------

    public function testWebSocketDownFlipsTheAggregateToDegraded(): void
    {
        // Stamp never written = worker never armed its heartbeat (setup-catch
        // path) or died long enough to exceed the stale window.
        $served = $this->application()->dispatch($this->request(self::READINESS_PATH));

        $this->assertSame(503, $served->statusCode);
        $this->assertAggregateBodyOnly($served, 'degraded');
    }

    public function testStaleHeartbeatCountsAsWebSocketDown(): void
    {
        // Older than the 15s stale window: the process died without a clean
        // stop; readiness flips while the HTTP worker keeps serving.
        $this->writeStamp(time() - 3600);

        $served = $this->application()->dispatch($this->request(self::READINESS_PATH));

        $this->assertSame(503, $served->statusCode);
        $this->assertAggregateBodyOnly($served, 'degraded');
    }

    public function testNeitherFailureClassIsDistinguishableOnTheWire(): void
    {
        // The oracle this step closes: before S-http-040 the two bodies below
        // differed by key (`checks.database.ok` true vs false, and the
        // `listening` flip), so an unauthenticated poller could tell a dead
        // database from a dead WS listener and map the deployment. Same code,
        // same token, same key set — the difference is now server-side only.
        $this->writeStamp(time());
        $databaseDown = $this->application($this->deadConnection())
            ->dispatch($this->request(self::READINESS_PATH));

        // Remove the heartbeat the DB-down case needed: with the stamp gone the
        // WS probe reads DOWN while this fresh Application's DB probe succeeds.
        @unlink($this->stampPath);
        $websocketDown = $this->application()
            ->dispatch($this->request(self::READINESS_PATH));

        $this->assertSame(503, $databaseDown->statusCode);
        $this->assertSame(503, $websocketDown->statusCode);

        $this->assertSame(
            array_keys($this->body($databaseDown)),
            array_keys($this->body($websocketDown)),
            'a DB-down and a WS-down answer must present the same keys to an anonymous caller',
        );
        $this->assertSame(
            $this->body($databaseDown)['status'],
            $this->body($websocketDown)['status'],
            'and the same aggregate token',
        );
    }

    // -----------------------------------------------------------------
    // 4. Probe-stampede law: two dispatches, one SELECT 1
    // -----------------------------------------------------------------

    public function testDatabaseProbeIsMemoizedAcrossDispatches(): void
    {
        $this->writeStamp(time());

        $connection = $this->createMock(Connection::class);
        $connection->expects($this->once())
            ->method('query')
            ->with('SELECT 1')
            ->willReturn([['1' => 1]]);

        $application = $this->application($connection);

        $first = $application->dispatch($this->request(self::READINESS_PATH));
        $second = $application->dispatch($this->request(self::READINESS_PATH));

        $this->assertSame(200, $first->statusCode);
        $this->assertSame(200, $second->statusCode);
    }

    // -----------------------------------------------------------------
    // 5. Liveness separation: /health stays cheap-and-up under BOTH failures
    // -----------------------------------------------------------------

    public function testHealthStaysCheapWhileDependenciesAreDown(): void
    {
        $connection = $this->createMock(Connection::class);
        $connection->expects($this->never())->method('query');

        $application = $this->application($connection);

        // No stamp file (WS down) and the /health handler must still answer 200
        // without ever touching the pool double above.
        $served = $application->dispatch($this->request(self::LIVENESS_PATH));

        $this->assertSame(200, $served->statusCode);
        $this->assertSame('ok', $this->body($served)['status']);
    }

    // -----------------------------------------------------------------
    // 6. Heartbeat helpers (cross-process observable, unit-seamed)
    // -----------------------------------------------------------------

    public function testFreshStampWithinWindowIsListening(): void
    {
        $path = $this->tempDir . '/ws-window';
        file_put_contents($path, (string) (time() - 10));
        $this->assertTrue(WebSocketServer::isLivenessFresh(path: $path));

        file_put_contents($path, (string) (time() - 16));
        $this->assertFalse(WebSocketServer::isLivenessFresh(path: $path));

        // Explicit now/window seam: one second before the bound is fresh,
        // one second past it is not.
        file_put_contents($path, '1000');
        $this->assertTrue(WebSocketServer::isLivenessFresh(1015, 15, $path));
        $this->assertFalse(WebSocketServer::isLivenessFresh(1016, 15, $path));
    }

    public function testMissingOrGarbageStampIsDown(): void
    {
        $this->assertFalse(WebSocketServer::isLivenessFresh(path: $this->tempDir . '/ws-absent'));

        $path = $this->tempDir . '/ws-garbage';
        file_put_contents($path, 'not-a-timestamp');
        $this->assertFalse(WebSocketServer::isLivenessFresh(path: $path));

        file_put_contents($path, '0');
        $this->assertFalse(WebSocketServer::isLivenessFresh(path: $path));
    }

    public function testWriteStampCreatesMissingDirectoriesAtomically(): void
    {
        $path = $this->tempDir . '/nested/deep/ws-liveness';
        $this->assertTrue(WebSocketServer::writeLivenessStamp($path));
        $this->assertMatchesRegularExpression('/\A[1-9][0-9]*\z/', (string) file_get_contents($path));
        $this->assertTrue(WebSocketServer::isLivenessFresh(path: $path));

        // No stray .tmp residue from the atomic rename.
        $this->assertSame([], glob(dirname($path) . '/ws-liveness.*.tmp') ?: []);
    }

    public function testLivenessFilePathHonoursEnvOverrideAndDefaultsInsideRepo(): void
    {
        $this->assertSame($this->stampPath, WebSocketServer::livenessFilePath());

        putenv(WebSocketServer::LIVENESS_FILE_ENV);
        $default = WebSocketServer::livenessFilePath();
        $this->assertStringEndsWith('/ws-liveness', $default);
        // The default must sit in the repo's var/ dir — dirname(__DIR__,3) of
        // src/Server/WebSocket lands on the project root the workers run in.
        $this->assertSame(
            (string) realpath(__DIR__ . '/../../../../var'),
            (string) realpath(dirname($default)),
            'default heartbeat stamp path must resolve to the repo var/ directory'
        );
    }

    public function testHeartbeatConstantsMatchTheDocumentedCadence(): void
    {
        $this->assertSame(5, WebSocketServer::LIVENESS_HEARTBEAT_SECONDS);
        $this->assertSame(15, WebSocketServer::LIVENESS_STALE_SECONDS);
        $this->assertSame('PHLIX_WS_LIVENESS_FILE', WebSocketServer::LIVENESS_FILE_ENV);
    }
}
