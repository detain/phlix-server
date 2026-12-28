<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Common\Container\Providers;

use DI\ContainerBuilder;
use Phlix\Common\Container\Providers\CoreServicesProvider;
use Phlix\Common\Logger\AuditLogger;
use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Logger\StructuredLogger;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

/**
 * Smoke test for {@see CoreServicesProvider}.
 */
final class CoreServicesProviderTest extends TestCase
{
    private string $tempDir = '';
    private string $loggerConfigPath = '';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        LoggerFactory::reset();

        $this->tempDir = sys_get_temp_dir() . '/phlix_core_provider_' . uniqid('', true);
        mkdir($this->tempDir, 0775, true);

        $config = "<?php\nreturn [\n"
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
        file_put_contents($this->loggerConfigPath, $config);
    }

    #[\Override]
    protected function tearDown(): void
    {
        parent::tearDown();
        LoggerFactory::reset();
        // Boundary law (tests/bootstrap.php): a file that resets the factory
        // restores the configured state — never leave it bare for the next file.
        LoggerFactory::init(__DIR__ . '/../../../../../config/logger.php');
        @unlink($this->loggerConfigPath);
        $files = glob($this->tempDir . '/*') ?: [];
        foreach ($files as $f) {
            @unlink($f);
        }
        @rmdir($this->tempDir);
    }

    public function test_register_adds_logger_and_db_definitions(): void
    {
        $builder = new ContainerBuilder();
        $builder->useAutowiring(true);

        (new CoreServicesProvider())->register($builder, [
            'logger_config_path' => $this->loggerConfigPath,
            'db_config_path' => null,
        ]);

        $container = $builder->build();

        $this->assertTrue($container->has(LoggerFactory::class));
        $this->assertTrue($container->has(StructuredLogger::class));
        $this->assertTrue($container->has(AuditLogger::class));
        $this->assertTrue($container->has(Connection::class));

        foreach (array_keys(CoreServicesProvider::channels()) as $alias) {
            $this->assertTrue($container->has($alias), "{$alias} should be registered");
        }
    }

    public function test_channels_returns_full_log_channel_map(): void
    {
        $channels = CoreServicesProvider::channels();

        // Each entry must be alias => channel-name with both strings.
        $this->assertNotEmpty($channels);
        foreach ($channels as $alias => $channel) {
            $this->assertIsString($alias);
            $this->assertIsString($channel);
            $this->assertStringStartsWith('logger.', $alias);
        }
    }

    public function test_logger_alias_returns_structured_logger(): void
    {
        $builder = new ContainerBuilder();
        $builder->useAutowiring(true);
        (new CoreServicesProvider())->register($builder, [
            'logger_config_path' => $this->loggerConfigPath,
        ]);
        $container = $builder->build();

        $this->assertInstanceOf(StructuredLogger::class, $container->get('logger.application'));
        $this->assertInstanceOf(StructuredLogger::class, $container->get('logger.auth'));
    }

    /**
     * Completeness guard (phlix-server-platform-052): every channel-name
     * constant declared on {@see LogChannels} must have a `logger.<name>`
     * alias in {@see CoreServicesProvider::channels()}, and the map must
     * carry no other entries. Before this pin, tests iterated channels()
     * itself, so a constant added without its alias (the EVENTS slip) was
     * invisible; LogChannels' header promise is now machine-enforced.
     *
     * The three *_ENV constants are env-var NAMES, not channel names, and
     * are deliberately excluded — that exclusion is exactly what the
     * overbroad "each public constant is a channel" header used to claim.
     *
     * Mutation proof: add `public const TESTPROBE = 'testprobe';` to
     * LogChannels (or drop a channels() entry) and this test goes red.
     */
    public function test_channels_covers_every_log_channel_constant(): void
    {
        $expected = [];
        foreach ((new \ReflectionClass(LogChannels::class))->getConstants() as $name => $value) {
            if (str_ends_with($name, '_ENV')) {
                continue;
            }
            $expected['logger.' . $value] = $value;
        }

        $actual = CoreServicesProvider::channels();
        ksort($expected);
        ksort($actual);

        $this->assertSame(
            $expected,
            $actual,
            'CoreServicesProvider::channels() must pair exactly with the LogChannels channel constants'
        );
    }
}
