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
 *  2. Those attributes actually REACH the PDO construct call:
 *     `connectWithAttributes()` is the single point where `new PDO` receives
 *     its option array, so the recording-subclass test below captures exactly
 *     what the real constructor call would get (options-capture acceptance).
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
        // Options-capture acceptance pin: connectWithAttributes() is the single
        // point where the option array is handed to `new PDO`. The recording
        // subclass neutralises the real dial at that last step, so what it saw
        // IS what the constructor would receive. connect() dispatches the live
        // sslAttributes() map through it — stripping the dispatch (back to the
        // bare parent::connect()) reddens this test.
        $this->clearSslEnv();
        $this->env('DB_SSL_CA', '/ca.pem');
        $this->env('DB_SSL_CERT', '/client.pem');
        $this->env('DB_SSL_VERIFY_SERVER_CERT', 'false');

        $connection = new class ('127.0.0.1', 3306, 'user', 'pass', 'db', 'utf8mb4') extends PhlixMySQLConnection {
            /** @var array<int, mixed>|null options captured at the PDO construct seam */
            public ?array $capturedOptions = null;

            protected function connectWithAttributes(array $attributes): void
            {
                $this->capturedOptions = $attributes;
            }
        };

        self::assertSame(
            [
                \PDO::MYSQL_ATTR_SSL_CA => '/ca.pem',
                \PDO::MYSQL_ATTR_SSL_CERT => '/client.pem',
                \PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT => false,
            ],
            $connection->capturedOptions
        );
    }

    public function test_cleartext_path_reaches_the_pdo_construct_with_no_ssl_attrs(): void
    {
        // Two-sided: with no material the captured option array is EXACTLY the
        // vendor's pre-existing shape (empty attrs merge to init-command only),
        // so the non-TLS default stays byte-faithful to the old behavior.
        $this->clearSslEnv();

        $connection = new class ('127.0.0.1', 3306, 'user', 'pass', 'db', 'utf8mb4') extends PhlixMySQLConnection {
            /** @var array<int, mixed>|null */
            public ?array $capturedAttributes = null;

            protected function connectWithAttributes(array $attributes): void
            {
                $this->capturedAttributes = $attributes;
            }
        };

        self::assertSame([], $connection->capturedAttributes);
        self::assertSame(
            [\PDO::MYSQL_ATTR_INIT_COMMAND => 'SET NAMES utf8mb4'],
            PhlixMySQLConnection::mergePdoOptions(
                ['charset' => 'utf8mb4'],
                $connection->capturedAttributes ?? []
            )
        );
    }
}
