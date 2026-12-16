<?php

/**
 * Phlix media server component: Database.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Common\Database;

use PHPUnit\Framework\TestCase;
use Phlix\Common\Database\ConnectionPool;
use Phlix\Common\Database\PhlixMySQLConnection;
use Phlix\Common\Database\PooledMySQLConnection;
use Phlix\Tests\Support\Database\IntegrationDbGuard;
use RuntimeException;
use Workerman\MySQL\Connection;

class ConnectionPoolTest extends TestCase
{
    private const REAL_CONFIG = __DIR__ . '/../../../../config/database.php';

    /** @var list<string> paths created by this test, removed in tearDown */
    private array $tempFiles = [];

    /** @var array<string, Connection> */
    private array $savedConnections = [];
    private string $savedConfigPath = '';
    private ?ConnectionPool $savedInstance = null;

    #[\Override]
    protected function setUp(): void
    {
        [$this->savedConnections, $this->savedConfigPath, $this->savedInstance] = $this->readPoolState();
        $this->writePoolState([], '', null);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->writePoolState($this->savedConnections, $this->savedConfigPath, $this->savedInstance);
        foreach ($this->tempFiles as $path) {
            unlink($path);
        }
        $this->tempFiles = [];
    }

    public function testConnectionPoolCanBeInitialized(): void
    {
        $configPath = __DIR__ . '/../../../../config/database.php';

        $this->expectNotToPerformAssertions();

        // This should not throw
        ConnectionPool::init($configPath);
    }

    public function testGetInstanceReturnsPoolInstance(): void
    {
        $configPath = __DIR__ . '/../../../../config/database.php';
        ConnectionPool::init($configPath);

        $instance = ConnectionPool::getInstance();
        $this->assertInstanceOf(ConnectionPool::class, $instance);
    }

    /**
     * Regression: PhlixMySQLConnection must default its charset to utf8mb4,
     * NOT the parent's legacy 'utf8' (utf8mb3). With native prepared
     * statements a utf8mb3 connection makes MySQL 8 reject INSERTs into the
     * utf8mb4_unicode_ci schema with error 3988 ("Conversion from collation
     * utf8mb3_general_ci into utf8mb4_unicode_ci impossible for parameter").
     * Reflection only — does not open a connection.
     */
    public function testPhlixConnectionDefaultsCharsetToUtf8mb4(): void
    {
        $ctor = new \ReflectionMethod(\Phlix\Common\Database\PhlixMySQLConnection::class, '__construct');
        $params = $ctor->getParameters();
        $charset = $params[5] ?? null;

        $this->assertNotNull($charset, 'constructor must declare a $charset parameter');
        $this->assertSame('charset', $charset->getName());
        $this->assertTrue($charset->isDefaultValueAvailable());
        $this->assertSame('utf8mb4', $charset->getDefaultValue());
    }

    public function testConfiguredCharsetIsUtf8mb4(): void
    {
        /** @var array{connections: array<string, array<string, mixed>>} $config */
        $config = require __DIR__ . '/../../../../config/database.php';
        $mysql = $config['connections']['mysql'] ?? [];
        $this->assertSame('utf8mb4', $mysql['charset'] ?? null);
    }

    /**
     * S-server-platform-10 — branch identity pins.
     *
     * pool_enabled resolves to the coroutine pool (PooledMySQLConnection).
     * Construction is deliberately socket-free (the class never calls the
     * vendor connect path in __construct), so this leg is hermetic even when
     * MySQL is absent. The static map is the cache: a second resolution is
     * the same object, and the instance proxy getPooledConnection() shares
     * that static pool — the DI-injection seam must not fork a private copy.
     */
    public function testPooledBranchResolvesPooledConnectionAndCachesIt(): void
    {
        ConnectionPool::init($this->writeTempConfig(['pool_enabled' => true]));

        $connection = ConnectionPool::getConnection('mysql');

        $this->assertSame(PooledMySQLConnection::class, get_class($connection));
        $this->assertInstanceOf(Connection::class, $connection);
        $this->assertSame($connection, ConnectionPool::getConnection('mysql'), 'second call must hit the cache');

        $instance = ConnectionPool::getInstance();
        $this->assertInstanceOf(ConnectionPool::class, $instance);
        $this->assertSame(
            $connection,
            $instance->getPooledConnection('mysql'),
            'instance proxy shares the static pool'
        );
    }

    /**
     * The inverse arm: pool_enabled false is the shipping fallback (the
     * DB_POOL_ENABLED opt-out, and the pre-S339 default) — the single
     * mutex-serialised PhlixMySQLConnection. The vendor parent connects
     * EAGERLY in __construct, so this leg needs the same round-trip gate the
     * rest of the Unit corpus uses (IntegrationDbGuard; here via its public
     * static so this file stays outside the trait-adoption census). With no
     * usable MySQL the guard skips honestly. The guard probe leaves the real
     * config's pooled 'mysql' cached in the shared static map (name-keyed,
     * init() never evicts), so the leg clears the map before arming its temp
     * config — the temp config still copies the real one and overrides only
     * the branch flag, so the connection is built exactly as production's
     * would be on the same box.
     */
    public function testSingleBranchResolvesPhlixConnection(): void
    {
        IntegrationDbGuard::requireHealthyDatabase(
            'ConnectionPool single-connection branch opens PDO eagerly at construction'
        );

        // The guard's health probe itself arms ConnectionPool (init + get of
        // 'mysql' against the real config, which resolves pool_enabled ON in
        // the test env) and leaves its connection cached — the static map
        // keys by NAME and init() deliberately never evicts (see the guard's
        // class docblock on the same quirk). Evict before resolving so the
        // branch below is driven by the temp config, not the warm entry.
        $this->writePoolState([], '', null);

        ConnectionPool::init($this->writeTempConfig(['pool_enabled' => false]));

        $connection = ConnectionPool::getConnection('mysql');

        $this->assertSame(PhlixMySQLConnection::class, get_class($connection));
        $this->assertSame($connection, ConnectionPool::getConnection('mysql'), 'second call must hit the cache');

        $connection->closeConnection();
    }

    /**
     * Fail-loud arm 1: no config path has ever been armed — resolving must
     * throw, never silently fall back to a guessed host or the default MySQL
     * socket. setUp reset configPath to ''.
     */
    public function testThrowsWhenNoConfigPathIsArmed(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('ConnectionPool has no database config path');

        ConnectionPool::getConnection('mysql');
    }

    /**
     * Fail-loud arm 1b: a configured path that is not a file takes the same
     * throw (is_file gate) rather than a require-error.
     */
    public function testThrowsWhenConfigPathIsNotAFile(): void
    {
        ConnectionPool::init('/phlix-server-does-not-exist/database.php');

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('ConnectionPool has no database config path');

        ConnectionPool::getConnection('mysql');
    }

    /**
     * Fail-loud arm 2: the file exists but does not return the array shape —
     * a corrupt/half-written config must never degrade into defaults.
     */
    public function testThrowsWhenConfigFileIsNotValidShape(): void
    {
        $path = $this->writeTempFile("<?php\n\nreturn 'not-an-array';\n");
        ConnectionPool::init($path);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Invalid database config at ' . $path);

        ConnectionPool::getConnection('mysql');
    }

    /**
     * Fail-loud arm 3: a well-formed config that does not carry the requested
     * connection name throws naming it, instead of building a connection from
     * empty-string credentials.
     */
    public function testThrowsWhenRequestedConnectionNameIsNotConfigured(): void
    {
        ConnectionPool::init($this->writeTempConfig([]));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Connection "nope" not configured');

        ConnectionPool::getConnection('nope');
    }

    /**
     * Write a copy of the real resolved config with the given per-connection
     * overrides merged into connections.mysql, and return its path.
     *
     * @param array<string, mixed> $overrides
     */
    private function writeTempConfig(array $overrides): string
    {
        /** @var array<string, mixed> $base */
        $base = require self::REAL_CONFIG;
        $mysql = $base['connections']['mysql'] ?? null;
        $base['connections']['mysql'] = array_merge(
            is_array($mysql) ? $mysql : [],
            $overrides
        );

        return $this->writeTempFile("<?php\n\nreturn " . var_export($base, true) . ";\n");
    }

    private function writeTempFile(string $contents): string
    {
        $path = sys_get_temp_dir() . '/phlix-connectionpool-test-' . bin2hex(random_bytes(6)) . '.php';
        file_put_contents($path, $contents);
        $this->tempFiles[] = $path;

        return $path;
    }

    /**
     * Read ConnectionPool's private static state (snapshot for restore).
     *
     * @return array{0: array<string, Connection>, 1: string, 2: ?ConnectionPool}
     */
    private function readPoolState(): array
    {
        /** @var array<string, Connection> $connections */
        $connections = (new \ReflectionProperty(ConnectionPool::class, 'connections'))->getValue();
        /** @var string $configPath */
        $configPath = (new \ReflectionProperty(ConnectionPool::class, 'configPath'))->getValue();
        /** @var ConnectionPool|null $instance */
        $instance = (new \ReflectionProperty(ConnectionPool::class, 'instance'))->getValue();

        return [$connections, $configPath, $instance];
    }

    /**
     * @param array<string, Connection> $connections
     */
    private function writePoolState(array $connections, string $configPath, ?ConnectionPool $instance): void
    {
        (new \ReflectionProperty(ConnectionPool::class, 'connections'))->setValue(null, $connections);
        (new \ReflectionProperty(ConnectionPool::class, 'configPath'))->setValue(null, $configPath);
        (new \ReflectionProperty(ConnectionPool::class, 'instance'))->setValue(null, $instance);
    }
}
