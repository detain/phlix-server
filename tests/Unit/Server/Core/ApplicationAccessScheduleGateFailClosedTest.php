<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Core;

use DI\ContainerBuilder;
use Phlix\Common\Container\ContainerFactory;
use Phlix\Common\Container\ServiceProviderInterface;
use Phlix\Common\Database\ConnectionPool;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Server\Core\Application;
use Phlix\Server\Http\Middleware\AccessScheduleMiddleware;
use Phlix\Server\Http\RequestContext;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Workerman\MySQL\Connection;

use function DI\factory;

/**
 * phlix-server-http-005 — the global access-schedule gate is a boot-time
 * requirement: an Application built over a container that cannot supply
 * AccessScheduleMiddleware must refuse to start, loudly, instead of silently
 * serving with the parental schedule law unenforced.
 *
 * ## The defect this pins shut
 *
 * The constructor registered the gate behind
 * `if ($container->has(AccessScheduleMiddleware::class))` with NO else arm, so
 * a container that could not supply the middleware skipped the whole global
 * middleware — no log, no throw — and every schedule-gated rail served. A
 * misconfigured container degraded a fail-closed parental-control law to
 * fail-open. Same drift class as the S282/S323 admin-gate cures on this file's
 * own controller getters ("the guard was live but always true"); the
 * constructor now error_logs and throws on the absent arm.
 *
 * ## Harness shape
 *
 * The container is the production {@see ContainerFactory} graph (only the
 * socket-opening MySQL {@see Connection} doubled — the sibling guard tests'
 * pattern), wrapped in a decorator that answers the middleware id alone. That
 * decorator is what "the service removed" means here: every other id
 * delegates, so `loadRoutes()` composes normally and the ONLY way the
 * construction can die is the gate's absent arm. The control test hands the
 * same decorator with the id present and demands a clean boot, so the throw
 * can never be the decorator's fault rather than the gate's law.
 *
 * ## Planted-drift proof
 *
 * Restore the bare `if (has()) { ... }` (drop the else arm):
 * {@see self::testConstructionRefusesLoudlyWhenTheScheduleGateIsAbsent()} reds
 * on the missing throw. Keep the throw but drop the error_log: the same test
 * reds on the empty log capture. Both halves of "loud" are pinned.
 */
final class ApplicationAccessScheduleGateFailClosedTest extends TestCase
{
    private string $tempDir = '';
    private string $loggerConfigPath = '';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        LoggerFactory::reset();
        // PHPUnit 12.5.5x captures error_log per test: leave the factory
        // configured (repo handlers) instead of bare, so a later resolve in
        // this child never fires the once-014 belt notice as test output.
        LoggerFactory::init(dirname(__DIR__, 4) . '/config/logger.php');

        // Global AccessScheduleMiddleware reads process-static RequestContext;
        // a leaked id would flip dispatch state between the two tests.
        RequestContext::setUserId(null);
        RequestContext::setProfileId(null);

        $this->tempDir = sys_get_temp_dir() . '/phlix_http005_' . uniqid('', true);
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
        // S439: resolving the production graph constructs MediaAssetJobStore
        // and SimilarityJobStore at the default queue paths; sweep the residue
        // so the suite leaves nothing behind, same as the sibling guards.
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

    public function testConstructionRefusesLoudlyWhenTheScheduleGateIsAbsent(): void
    {
        $errorLogFile = $this->tempDir . '/error_log.txt';
        $previousErrorLog = ini_get('error_log');
        ini_set('error_log', $errorLogFile);

        $caught = null;
        try {
            new Application($this->decorating(false), $this->appConfig(), $this->pool());
        } catch (\RuntimeException $e) {
            $caught = $e;
        } finally {
            if (is_string($previousErrorLog)) {
                ini_set('error_log', $previousErrorLog);
            } else {
                ini_restore('error_log');
            }
        }

        $this->assertInstanceOf(
            \RuntimeException::class,
            $caught,
            'phlix-server-http-005: a container that cannot supply AccessScheduleMiddleware '
            . 'must make construction THROW — the old silent-skip let a misconfigured boot '
            . 'serve every schedule-gated rail with the parental gate disabled.'
        );
        // assertInstanceOf above guarantees non-null (it throws otherwise), so
        // the direct call is the honest form; phpstan-tests narrows the type.
        $message = (string) $caught->getMessage();
        $this->assertStringContainsString(AccessScheduleMiddleware::class, $message);
        $this->assertStringContainsString('access-schedule', $message);

        $logged = is_file($errorLogFile) ? (string) file_get_contents($errorLogFile) : '';
        $this->assertStringContainsString(
            'AccessScheduleMiddleware',
            $logged,
            'the refusal must hit the error log as loudly as it hits the thrown message '
            . '(estate fail-fast idiom) — a silent throw is exactly how this finding hid.'
        );
    }

    public function testConstructionStillSucceedsWhenTheScheduleGateIsPresent(): void
    {
        $application = new Application($this->decorating(true), $this->appConfig(), $this->pool());

        $this->assertInstanceOf(Application::class, $application);
    }

    // -----------------------------------------------------------------
    // Harness
    // -----------------------------------------------------------------

    /**
     * The production container graph with only the socket-opening MySQL
     * Connection doubled (sibling guards' pattern).
     */
    private function productionContainer(): ContainerInterface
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

        return ContainerFactory::create([
            'logger_config_path' => $this->loggerConfigPath,
            'db_config_path' => null,
        ], $providers);
    }

    /**
     * The production graph wrapped so the middleware id alone is present (true)
     * or removed (false). Everything else delegates untouched.
     */
    private function decorating(bool $middlewarePresent): ContainerInterface
    {
        return new class ($this->productionContainer(), $middlewarePresent) implements ContainerInterface {
            public function __construct(
                private readonly ContainerInterface $inner,
                private readonly bool $middlewarePresent,
            ) {
            }

            #[\Override]
            public function get(string $id): mixed
            {
                if ($id === AccessScheduleMiddleware::class && !$this->middlewarePresent) {
                    throw new \RuntimeException('service removed by test: ' . $id);
                }

                return $this->inner->get($id);
            }

            #[\Override]
            public function has(string $id): bool
            {
                if ($id === AccessScheduleMiddleware::class && !$this->middlewarePresent) {
                    return false;
                }

                return $this->inner->has($id);
            }
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function appConfig(): array
    {
        return ['hub' => ['config_dir' => $this->tempDir]];
    }

    private function pool(): ConnectionPool
    {
        $pool = $this->createMock(ConnectionPool::class);
        $pool->method('getPooledConnection')->willReturn($this->createMock(Connection::class));

        return $pool;
    }
}
