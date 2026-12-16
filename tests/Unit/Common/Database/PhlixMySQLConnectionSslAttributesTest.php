<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Common\Database;

use Phlix\Common\Database\PhlixMySQLConnection;
use PHPUnit\Framework\TestCase;

/**
 * TLS option surface of {@see PhlixMySQLConnection} (S-server-platform-16,
 * finding phlix-server-platform-025).
 *
 * Two laws pinned here:
 *  1. `sslAttributes()` maps the DB_SSL_* env keys onto the PDO::MYSQL_ATTR_SSL_*
 *     constructor attributes — per-key blank skip, empty map when no material
 *     (a lone DB_SSL_VERIFY_SERVER_CERT must NOT half-apply), and the verify
 *     boolean rides along only WITH material.
 *  2. Those attributes actually REACH the PDO construct call: the construct
 *     line inside `connectWithAttributes()` hands its FINAL merged option
 *     array to the `newPdo()` factory seam, so the recording-subclass tests
 *     below run the real mirror body (merge included) and capture exactly
 *     what `new PDO` receives — the options-capture acceptance (r1
 *     vacuity law: the capture must sit at the construction site, not at a
 *     pre-merge override of `connectWithAttributes()`, or dropping the TLS
 *     attrs on the construct line would survive green).
 *
 * `mergePdoOptions()` keeps the vendor init-command shape byte-identical for
 * the non-TLS path and appends SET NAMES from the settings charset.
 */
final class PhlixMySQLConnectionSslAttributesTest extends TestCase
{
    /** @var list<string> Every env knob the TLS reader touches. */
    private const SSL_KEYS = [
        'DB_SSL_CA',
        'DB_SSL_CAPATH',
        'DB_SSL_CERT',
        'DB_SSL_KEY',
        'DB_SSL_CIPHER',
        'DB_SSL_VERIFY_SERVER_CERT',
    ];

    /** @var array<string, string|false> env values captured before each test */
    private array $envBackup = [];

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->envBackup as $name => $value) {
            if ($value === false) {
                putenv($name);
            } else {
                putenv($name . '=' . $value);
            }
        }
        $this->envBackup = [];
    }

    private function env(string $name, ?string $value): void
    {
        if (!array_key_exists($name, $this->envBackup)) {
            $this->envBackup[$name] = getenv($name);
        }
        if ($value === null) {
            putenv($name);
        } else {
            putenv($name . '=' . $value);
        }
    }

    private function clearSslEnv(): void
    {
        foreach (self::SSL_KEYS as $key) {
            $this->env($key, null);
        }
    }

    public function test_no_material_yields_the_empty_map(): void
    {
        $this->clearSslEnv();

        self::assertSame([], PhlixMySQLConnection::sslAttributes());
    }

    public function test_lone_verify_knob_is_not_half_applied(): void
    {
        // Without CA/CAPATH/CERT/KEY/CIPHER mysqlnd never encrypts, so the
        // verify flag must not ride alone into the option array.
        $this->clearSslEnv();
        $this->env('DB_SSL_VERIFY_SERVER_CERT', 'false');

        self::assertSame([], PhlixMySQLConnection::sslAttributes());
    }

    public function test_ca_maps_onto_the_pdo_ssl_ca_attribute(): void
    {
        $this->clearSslEnv();
        $this->env('DB_SSL_CA', '/etc/ssl/certs/db-ca.pem');

        self::assertSame(
            [\PDO::MYSQL_ATTR_SSL_CA => '/etc/ssl/certs/db-ca.pem'],
            PhlixMySQLConnection::sslAttributes()
        );
    }

    public function test_blank_values_are_skipped_per_key(): void
    {
        // Explicit '' skips its key; unset skips; a whitespace path is NOT a
        // blank sentinel (it passes through verbatim — the operator's file
        // either exists for mysqlnd or the connect fails loudly).
        $this->clearSslEnv();
        $this->env('DB_SSL_CA', '/ca.pem');
        $this->env('DB_SSL_CERT', '');
        $this->env('DB_SSL_KEY', ' ');

        self::assertSame(
            [
                \PDO::MYSQL_ATTR_SSL_CA => '/ca.pem',
                \PDO::MYSQL_ATTR_SSL_KEY => ' ',
            ],
            PhlixMySQLConnection::sslAttributes()
        );
    }

    public function test_full_material_set_maps_every_key(): void
    {
        $this->clearSslEnv();
        $this->env('DB_SSL_CA', '/ca.pem');
        $this->env('DB_SSL_CAPATH', '/etc/ssl/db');
        $this->env('DB_SSL_CERT', '/client.pem');
        $this->env('DB_SSL_KEY', '/client-key.pem');
        $this->env('DB_SSL_CIPHER', 'ECDHE-RSA-AES256-GCM-SHA384');

        self::assertSame(
            [
                \PDO::MYSQL_ATTR_SSL_CA => '/ca.pem',
                \PDO::MYSQL_ATTR_SSL_CAPATH => '/etc/ssl/db',
                \PDO::MYSQL_ATTR_SSL_CERT => '/client.pem',
                \PDO::MYSQL_ATTR_SSL_KEY => '/client-key.pem',
                \PDO::MYSQL_ATTR_SSL_CIPHER => 'ECDHE-RSA-AES256-GCM-SHA384',
            ],
            PhlixMySQLConnection::sslAttributes()
        );
    }

    public function test_verify_boolean_rides_only_with_material(): void
    {
        $this->clearSslEnv();
        $this->env('DB_SSL_CA', '/ca.pem');

        // Unset verify knob: absent from the map — mysqlnd strict default.
        self::assertSame(
            [\PDO::MYSQL_ATTR_SSL_CA => '/ca.pem'],
            PhlixMySQLConnection::sslAttributes()
        );

        $this->env('DB_SSL_VERIFY_SERVER_CERT', '0');
        self::assertSame(
            [
                \PDO::MYSQL_ATTR_SSL_CA => '/ca.pem',
                \PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => false,
            ],
            PhlixMySQLConnection::sslAttributes()
        );

        $this->env('DB_SSL_VERIFY_SERVER_CERT', 'true');
        self::assertSame(
            [
                \PDO::MYSQL_ATTR_SSL_CA => '/ca.pem',
                \PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => true,
            ],
            PhlixMySQLConnection::sslAttributes()
        );
    }

    public function test_merge_keeps_the_vendor_init_command_shape(): void
    {
        self::assertSame(
            [\PDO::MYSQL_ATTR_INIT_COMMAND => 'SET NAMES utf8mb4'],
            PhlixMySQLConnection::mergePdoOptions(['charset' => 'utf8mb4'], [])
        );
        self::assertSame(
            [\PDO::MYSQL_ATTR_INIT_COMMAND => 'SET NAMES utf8'],
            PhlixMySQLConnection::mergePdoOptions(['charset' => ''], [])
        );
        self::assertSame(
            [\PDO::MYSQL_ATTR_INIT_COMMAND => 'SET NAMES utf8'],
            PhlixMySQLConnection::mergePdoOptions([], [])
        );
    }

    public function test_merge_layers_ssl_attrs_under_the_init_command(): void
    {
        $attrs = [
            \PDO::MYSQL_ATTR_SSL_CA => '/ca.pem',
            \PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => false,
        ];

        self::assertSame(
            [
                \PDO::MYSQL_ATTR_SSL_CA => '/ca.pem',
                \PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => false,
                \PDO::MYSQL_ATTR_INIT_COMMAND => 'SET NAMES utf8mb4',
            ],
            PhlixMySQLConnection::mergePdoOptions(['charset' => 'utf8mb4'], $attrs)
        );
    }

    public function test_ssl_attributes_reach_the_pdo_construct_call(): void
    {
        // Options-capture acceptance pin at the construction site itself
        // (r1 vacuity law). The recording subclass does NOT override
        // connectWithAttributes() — the real mirror body runs, and the seam
        // it observes is the overridable newPdo() factory the construct line
        // calls: what is captured here IS the FINAL merged option array
        // `new PDO` receives (SSL attrs + the vendor init-command), not a
        // pre-merge map. Stripping the dispatch (back to the bare
        // parent::connect()) or dropping the attributes on the construct
        // line reddens this test.
        $this->clearSslEnv();
        $this->env('DB_SSL_CA', '/ca.pem');
        $this->env('DB_SSL_CERT', '/client.pem');
        $this->env('DB_SSL_VERIFY_SERVER_CERT', 'false');

        $pdo = $this->createMock(\PDO::class);
        $pdo->method('setAttribute')->willReturn(true);
        $pdo->method('query')->willReturn(false);

        $connection = new class (
            '127.0.0.1',
            3306,
            'user',
            'pass',
            'db',
            'utf8mb4',
            $pdo
        ) extends PhlixMySQLConnection {
            /** @var array<int, mixed>|null final merged options captured at the newPdo() seam */
            public ?array $capturedOptions = null;
            /** @var string|null DSN captured at the same seam */
            public ?string $capturedDsn = null;
            private \PDO $substitute;

            /**
             * @param string $host
             * @param int    $port
             */
            public function __construct(
                $host,
                $port,
                string $user,
                string $password,
                string $db_name,
                string $charset,
                \PDO $substitute
            ) {
                // Assigned before parent::__construct(), which dials eagerly:
                // the constructor chain reaches newPdo() inside this call.
                $this->substitute = $substitute;
                parent::__construct($host, $port, $user, $password, $db_name, $charset);
            }

            #[\Override]
            protected function newPdo(string $dsn, string $user, string $password, array $options): \PDO
            {
                $this->capturedOptions = $options;
                $this->capturedDsn = $dsn;

                return $this->substitute;
            }
        };

        self::assertSame('mysql:dbname=db;host=127.0.0.1;port=3306', $connection->capturedDsn);
        self::assertSame(
            [
                \PDO::MYSQL_ATTR_SSL_CA => '/ca.pem',
                \PDO::MYSQL_ATTR_SSL_CERT => '/client.pem',
                \PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => false,
                \PDO::MYSQL_ATTR_INIT_COMMAND => 'SET NAMES utf8mb4',
            ],
            $connection->capturedOptions
        );
    }

    public function test_cleartext_path_reaches_the_pdo_construct_with_no_ssl_attrs(): void
    {
        // Two-sided at the same newPdo() seam: with no material the FINAL
        // merged array the constructor receives is EXACTLY the vendor's
        // pre-existing shape (init-command only), so the non-TLS default
        // stays byte-faithful to the old behavior.
        $this->clearSslEnv();

        $pdo = $this->createMock(\PDO::class);
        $pdo->method('setAttribute')->willReturn(true);
        $pdo->method('query')->willReturn(false);

        $connection = new class (
            '127.0.0.1',
            3306,
            'user',
            'pass',
            'db',
            'utf8mb4',
            $pdo
        ) extends PhlixMySQLConnection {
            /** @var array<int, mixed>|null */
            public ?array $capturedOptions = null;
            private \PDO $substitute;

            /**
             * @param string $host
             * @param int    $port
             */
            public function __construct(
                $host,
                $port,
                string $user,
                string $password,
                string $db_name,
                string $charset,
                \PDO $substitute
            ) {
                $this->substitute = $substitute;
                parent::__construct($host, $port, $user, $password, $db_name, $charset);
            }

            #[\Override]
            protected function newPdo(string $dsn, string $user, string $password, array $options): \PDO
            {
                $this->capturedOptions = $options;

                return $this->substitute;
            }
        };

        self::assertSame(
            [\PDO::MYSQL_ATTR_INIT_COMMAND => 'SET NAMES utf8mb4'],
            $connection->capturedOptions
        );
    }
}
