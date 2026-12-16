<?php

declare(strict_types=1);

namespace Phlix\Tests\Integration\Container;

use DI\ContainerBuilder;
use Phlix\Common\Container\ContainerFactory;
use Phlix\Common\Container\ServiceProviderInterface;
use Phlix\Common\Database\ConnectionPool;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Server\Core\Application;
use Phlix\Tests\Support\Database\RequiresRealDatabase;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Workerman\MySQL\Connection;

use function DI\factory;

/**
 * Bootstrap integration: exercise the public/index.php replacement logic
 * against an in-memory configuration to confirm Application can stand up
 * without throwing.
 *
 * The test does NOT depend on a live database; the Workerman Connection is
 * rebound to a PHPUnit mock through an extra provider, matching the
 * pattern used by the unit tests.
 */
final class BootstrapTest extends TestCase
{
    use RequiresRealDatabase;

    private string $tempDir = '';
    private string $loggerConfigPath = '';
    private string $serverConfigPath = '';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // PHPUnit 12.5.50 captures error_log per test (TestCase.php:2537): a bare
        // factory at this boundary would belt-notice into whichever file logs next
        // in this paraunit chunk — restore the configured state instead of leaving
        // the process uninitialized, and stale cached loggers keep writing to
        // deleted paths (migration law, dep-wave 2026-12-16).
        LoggerFactory::reset();
        LoggerFactory::init(dirname(__DIR__, 3) . '/config/logger.php');

        $this->tempDir = sys_get_temp_dir() . '/phlix_bootstrap_' . uniqid('', true);
        mkdir($this->tempDir, 0775, true);

        // 2026-12-09 CI-greening: the queue stores mint their directories at
        // the PRODUCTION default (repo var/jobs/) which every paraunit worker
        // shares — one worker's tearDown rmdir raced another's freshly-queued
        // files and raised 'Directory not empty' at CI (BootstrapTest red x2,
        // clean serially). JobQueuePaths honors PHLIX_JOB_QUEUE_ROOT at call
        // time, so this whole test process funnels through a per-instance
        // salted root under $tempDir; the S439 zero-residue sweep below then
        // only ever touches directories this test itself created.
        putenv(\Phlix\Config\JobQueuePaths::ROOT_ENV . '=' . $this->tempDir . '/jobs_root');

        $loggerConfig = "<?php\nreturn [\n"
            . "    'default' => 'file',\n"
            . "    'handlers' => [\n"
            . "        'file' => [\n"
            . "            'type' => 'stream',\n"
            . "            'path' => " . var_export($this->tempDir . '/app.log', true) . ",\n"
            . "            'level' => 'debug',\n"
            . "        ],\n"
            . "    ],\n"
            . "];\n";
        $this->loggerConfigPath = $this->tempDir . '/logger.php';
        file_put_contents($this->loggerConfigPath, $loggerConfig);

        // Point db_config_path at the real config/database.php so the
        // CoreServicesProvider's Connection factory can initialise the
        // ConnectionPool. The config file is fully env-driven, so the
        // phpunit.xml <env> block (DB_USER=root / DB_DATABASE=phlix_test
        // / DB_PASSWORD=root) provides the actual credentials used to
        // talk to CI's MySQL service container.
        $dbConfigPath = dirname(__DIR__, 3) . '/config/database.php';

        // Explicitly (re)initialise the process-wide ConnectionPool singleton
        // HERE rather than relying on it having been lazily initialised by
        // some earlier-run test elsewhere in the suite.
        //
        // `Application::loadRoutes()` (invoked by both test methods below)
        // eagerly builds several controllers — e.g. `getTraktOAuthController()`
        // — that call `ConnectionPool::getConnection('mysql')` DIRECTLY,
        // bypassing the DI container entirely (see that method's own comment
        // on `test_container_resolves_application_with_mocked_connection()`
        // below). `ConnectionPool::getConnection()` only lazily calls
        // `ConnectionPool::init()` itself via `CoreServicesProvider`'s
        // `Connection::class` factory — a path `test_container_resolves_...`
        // never exercises because it REPLACES that container binding with a
        // mock. With PHPUnit's `executionOrder="random"` (phpunit.xml), this
        // test previously passed ONLY BY LUCK — whenever some unrelated
        // earlier-run test in the whole suite happened to initialise the same
        // static `ConnectionPool` singleton first (e.g. `ConnectionPoolTest`)
        // — and threw `ConnectionPool has no database config path` whenever
        // it did not, as CI's own random seed once did. `ConnectionPool::init()`
        // only assigns static properties (no connection is opened), so
        // calling it unconditionally here is cheap and makes this test
        // self-contained/order-independent regardless of what else in the
        // suite has or hasn't run first.
        ConnectionPool::init($dbConfigPath);

        $serverConfig = "<?php\nreturn [\n"
            . "    'server' => ['name' => 'Test Server'],\n"
            . "    'logger_config_path' => " . var_export($this->loggerConfigPath, true) . ",\n"
            . "    'db_config_path' => " . var_export($dbConfigPath, true) . ",\n"
            . "];\n";
        $this->serverConfigPath = $this->tempDir . '/server.php';
        file_put_contents($this->serverConfigPath, $serverConfig);
    }

    #[\Override]
    protected function tearDown(): void
    {
        // S439: the container graph this test resolves constructs MediaAssetJobStore
        // and SimilarityJobStore through MediaServicesProvider's factories, and their
        // constructors mint the shared queue directories. Since the 2026-12-09
        // salted-root setUp those directories live under this test's own
        // jobs_root (never the repo var/jobs/ namespace); sweep them so the suite
        // still leaves zero residue, now without racing a sibling worker.
        foreach (['media_asset', 'similarity'] as $sharedQueueName) {
            $sharedDir = \Phlix\Config\JobQueuePaths::dir($sharedQueueName);
            if (is_dir($sharedDir)) {
                foreach (glob($sharedDir . '/*') ?: [] as $queued) {
                    @unlink($queued);
                }
                @rmdir($sharedDir);
            }
        }
        $jobsRoot = $this->tempDir . '/jobs_root';
        if (is_dir($jobsRoot)) {
            @rmdir($jobsRoot);
        }
        putenv(\Phlix\Config\JobQueuePaths::ROOT_ENV);
        parent::tearDown();
        // PHPUnit 12.5.50 captures error_log per test (TestCase.php:2537): a bare
        // factory at this boundary would belt-notice into whichever file logs next
        // in this paraunit chunk — restore the configured state instead of leaving
        // the process uninitialized, and stale cached loggers keep writing to
        // deleted paths (migration law, dep-wave 2026-12-16).
        LoggerFactory::reset();
        LoggerFactory::init(dirname(__DIR__, 3) . '/config/logger.php');
        $entries = glob($this->tempDir . '/*') ?: [];
        foreach ($entries as $entry) {
            @unlink($entry);
        }
        @rmdir($this->tempDir);
    }

    public function test_container_resolves_application_with_mocked_connection(): void
    {
        // The Application constructor eagerly resolves controller factories
        // (e.g. getMusicController -> createDatabaseConnection), which build a
        // real Workerman\MySQL\Connection that connects in its constructor —
        // bypassing the container-bound mock below. So this smoke test still
        // needs a reachable MySQL. CI provides one as a service container;
        // skip locally when the host doesn't.
        //
        // ⚠ The probe target is pinned to the literal `127.0.0.1:3306` this test has
        // always used rather than to DB_HOST/DB_PORT — deliberately UNCHANGED by S126.
        //
        // ⚠ That pin is a KNOWN, MEASURED gap, not a claim of equivalence. Since S126's
        // review, IntegrationDbGuard defaults its probe to `config/database.php`'s own
        // resolved host/port, so an un-pinned call site can no longer probe a different
        // address than it connects to. This one still can: measured with `DB_PORT=33306`
        // aimed at a listener that accepts-and-closes, this file reports `Skipped: 2` —
        // a green skip against a provably unusable configured database — while the
        // non-pinned files correctly error. Under `phpunit.xml`'s `<env>` block
        // (`DB_HOST=127.0.0.1`, `DB_PORT=3306`) and `.github/workflows/phpunit.yml`'s
        // MySQL service the two addresses are identical, so the pin costs nothing there;
        // dropping the two literals is a deliberate follow-up, not an oversight.
        $this->requireHealthyDatabase(
            'skipping Application bootstrap test. Run in docker-compose for integration testing.',
            '127.0.0.1',
            3306,
        );

        $mockConnection = $this->createMock(Connection::class);

        $providers = ContainerFactory::defaultProviders();
        $providers[] = new class ($mockConnection) implements ServiceProviderInterface {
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

        $config = include $this->serverConfigPath;
        $container = ContainerFactory::create($config, $providers);

        $this->assertInstanceOf(ContainerInterface::class, $container);

        $application = new Application($container, $config, $container->get(ConnectionPool::class));
        $this->assertSame($container, $application->getContainer());

        // Resolving a few canonical bindings end-to-end should not throw.
        $this->assertSame($mockConnection, $container->get(Connection::class));
        $this->assertNotNull($container->get(\Phlix\Auth\AuthManager::class));
        $this->assertNotNull($container->get(\Phlix\Media\Library\LibraryManager::class));
        $this->assertNotNull($container->get(\Phlix\Session\PlaybackController::class));
    }

    public function test_fromConfigPath_constructs_application(): void
    {
        // fromConfigPath wires the real DB stack; the Application constructor
        // eagerly resolves controller factories that open a live connection.
        // Needs a reachable MySQL (CI service container); skip otherwise.
        // Probe target pinned to the historical literal for the same reason as in
        // {@see test_container_resolves_application_with_mocked_connection()}.
        $this->requireHealthyDatabase(
            'skipping Application bootstrap test. Run in docker-compose for integration testing.',
            '127.0.0.1',
            3306,
        );

        // We can't supply a mock connection through fromConfigPath, but we
        // can verify it doesn't blow up before lazy-resolving the DB.
        $app = Application::fromConfigPath($this->serverConfigPath);
        $this->assertNotNull($app->getContainer());
    }
}
