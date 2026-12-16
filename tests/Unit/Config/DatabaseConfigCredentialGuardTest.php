<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Config;

use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * Boot-time DB-credential law of `config/database.php` (minors M-SERVER-38,
 * W-min107 part 3; posture FLIPPED by S-server-platform-16, finding
 * phlix-server-platform-037).
 *
 * Current law: production-tier boots (PHLIX_ENV=production) with UNSET or
 * explicitly-empty DB_PASSWORD are REFUSED outright — the historic warn-only
 * default left zero-credential installs silent. Two documented knobs shape
 * the seam: PHLIX_ALLOW_EMPTY_DB_PASSWORD=1 is the opt-out restoring the old
 * soft posture (one-time E_USER_WARNING when unset; silence for the explicit
 * empty string), and the older opt-in PHLIX_REQUIRE_DB_CREDENTIALS=1 stays
 * accepted as an explicit strictness ALIAS that OUTRANKS the opt-out. Dev/test
 * tiers stay silent — the silent empty default remains a deliberate LOCAL
 * choice. The TLS material passthrough keys (DB_SSL_*, finding
 * phlix-server-platform-025) are censused here too: the config array carries
 * them for documentation, while PhlixMySQLConnection::sslAttributes() (pinned
 * in its own suite) is the authoritative per-connect reader.
 *
 * The suite drives the guard by re-including the config file with controlled
 * env and resetting the once-per-process latch
 * ($GLOBALS['__phlix_db_credentials_guard']) — the documented test seam in
 * the config file's own comment.
 */
final class DatabaseConfigCredentialGuardTest extends TestCase
{
    private const CONFIG = __DIR__ . '/../../../config/database.php';

    /** @var list<string> TLS knobs reset to unset unless a test sets them. */
    private const SSL_KEYS = [
        'DB_SSL_CA',
        'DB_SSL_CAPATH',
        'DB_SSL_CERT',
        'DB_SSL_KEY',
        'DB_SSL_CIPHER',
        'DB_SSL_VERIFY_SERVER_CERT',
        'PHLIX_ALLOW_EMPTY_DB_PASSWORD',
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
        unset($GLOBALS['__phlix_db_credentials_guard']);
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

    /** Unset every posture/TLS knob so a test sees the bare default law. */
    private function clearKnobs(): void
    {
        $this->env('PHLIX_REQUIRE_DB_CREDENTIALS', null);
        foreach (self::SSL_KEYS as $key) {
            $this->env($key, null);
        }
    }

    /**
     * Include the config with a fresh latch and capture any user warning.
     *
     * @return array{0: array<string,mixed>|null, 1: list<string>, 2: string|null}
     *               [config-or-null, warnings, thrown-message-or-null]
     */
    private function boot(): array
    {
        unset($GLOBALS['__phlix_db_credentials_guard']);
        $warnings = [];
        $thrown = null;
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        }, E_USER_WARNING);
        try {
            $config = include self::CONFIG;
        } catch (RuntimeException $e) {
            $thrown = $e->getMessage();
            $config = null;
        } finally {
            restore_error_handler();
        }

        return [$config, $warnings, $thrown];
    }

    public function test_production_with_unset_password_refuses_the_boot(): void
    {
        // The platform-037 flip: what once warned now halts.
        $this->env('PHLIX_ENV', 'production');
        $this->env('DB_PASSWORD', null);
        $this->clearKnobs();

        [$config, $warnings, $thrown] = $this->boot();

        self::assertNull($config, 'the refused boot must not return a config');
        self::assertSame([], $warnings, 'a refused boot never also warns');
        self::assertNotNull($thrown, 'the production default must refuse the boot');
        self::assertStringContainsString('refusing to boot', $thrown);
        self::assertStringContainsString('PHLIX_ALLOW_EMPTY_DB_PASSWORD', $thrown, 'the message must name the opt-out');

        // The latch is set BEFORE the throw: a second include in the same
        // process is past the guard entirely (the refusal is boot-time law,
        // not a per-read one — reachable again only via a fresh process).
        $again = include self::CONFIG;
        self::assertIsArray($again);
    }

    public function test_production_with_explicitly_empty_password_refuses_the_boot(): void
    {
        $this->env('PHLIX_ENV', 'production');
        $this->env('DB_PASSWORD', '');
        $this->clearKnobs();

        [, $warnings, $thrown] = $this->boot();

        self::assertNotNull($thrown);
        self::assertStringContainsString('unset or empty', $thrown);
        self::assertSame([], $warnings);
    }

    public function test_opt_out_restores_the_warn_once_boot(): void
    {
        $this->env('PHLIX_ENV', 'production');
        $this->env('DB_PASSWORD', null);
        $this->clearKnobs();
        $this->env('PHLIX_ALLOW_EMPTY_DB_PASSWORD', '1');

        [$config, $warnings, $thrown] = $this->boot();

        self::assertIsArray($config);
        self::assertNull($thrown);
        self::assertCount(1, $warnings);
        self::assertStringContainsString('DB_PASSWORD is unset', $warnings[0]);
        self::assertStringContainsString(
            'PHLIX_ALLOW_EMPTY_DB_PASSWORD',
            $warnings[0],
            'the warning must say it is the opt-out'
        );
        self::assertSame('', $config['connections']['mysql']['password']);
    }

    public function test_opt_out_with_explicitly_empty_password_boots_silent(): void
    {
        // Historic silence for the explicit '' (vs warning for unset) is kept
        // exactly as-is on the opted-out path.
        $this->env('PHLIX_ENV', 'production');
        $this->env('DB_PASSWORD', '');
        $this->clearKnobs();
        $this->env('PHLIX_ALLOW_EMPTY_DB_PASSWORD', 'true');

        [$config, $warnings, $thrown] = $this->boot();

        self::assertIsArray($config);
        self::assertSame([], $warnings);
        self::assertNull($thrown);
    }

    public function test_opt_out_zero_does_not_disable_the_refusal(): void
    {
        // The `=== false ? '0' : ...` idiom (same law as DB_POOL_ENABLED, but
        // inverted default): an explicit '0' must NOT disarm the refusal.
        $this->env('PHLIX_ENV', 'production');
        $this->env('DB_PASSWORD', null);
        $this->clearKnobs();
        $this->env('PHLIX_ALLOW_EMPTY_DB_PASSWORD', '0');

        [, $warnings, $thrown] = $this->boot();

        self::assertNotNull($thrown);
        self::assertSame([], $warnings);
    }

    public function test_strict_alias_still_refuses_missing_password(): void
    {
        $this->env('PHLIX_ENV', 'production');
        $this->env('DB_PASSWORD', null);
        $this->clearKnobs();
        $this->env('PHLIX_REQUIRE_DB_CREDENTIALS', '1');

        [, $warnings, $thrown] = $this->boot();

        self::assertNotNull($thrown, 'the strictness alias must keep refusing');
        self::assertStringContainsString('PHLIX_REQUIRE_DB_CREDENTIALS', $thrown);
        self::assertSame([], $warnings, 'a refused boot never also warns');
    }

    public function test_strict_alias_outranks_the_opt_out(): void
    {
        // Both knobs set: explicit strictness WINS — opting out cannot undo a
        // deliberate PHLIX_REQUIRE_DB_CREDENTIALS=1 pin.
        $this->env('PHLIX_ENV', 'production');
        $this->env('DB_PASSWORD', '');
        $this->clearKnobs();
        $this->env('PHLIX_REQUIRE_DB_CREDENTIALS', 'on');
        $this->env('PHLIX_ALLOW_EMPTY_DB_PASSWORD', '1');

        [, $warnings, $thrown] = $this->boot();

        self::assertNotNull($thrown);
        self::assertSame([], $warnings);
    }

    public function test_production_with_password_set_is_silent(): void
    {
        $this->env('PHLIX_ENV', 'production');
        $this->env('DB_PASSWORD', 's3cret');
        $this->clearKnobs();

        [$config, $warnings, $thrown] = $this->boot();

        self::assertIsArray($config);
        self::assertSame([], $warnings);
        self::assertNull($thrown);
        self::assertSame('s3cret', $config['connections']['mysql']['password']);
    }

    public function test_dev_tier_without_password_stays_silent(): void
    {
        $this->env('PHLIX_ENV', 'development');
        $this->env('DB_PASSWORD', null);
        $this->clearKnobs();

        [$config, $warnings, $thrown] = $this->boot();

        self::assertIsArray($config);
        self::assertSame([], $warnings);
        self::assertNull($thrown);
    }

    public function test_untyped_env_tier_without_password_stays_silent(): void
    {
        // PHLIX_ENV completely unset (manual `php start.php` dev boot).
        $this->env('PHLIX_ENV', null);
        $this->env('DB_PASSWORD', null);
        $this->clearKnobs();

        [$config, $warnings, $thrown] = $this->boot();

        self::assertIsArray($config);
        self::assertSame([], $warnings);
        self::assertNull($thrown);
    }

    public function test_knobs_outside_production_do_not_arm_anything(): void
    {
        // The guard's own scope law: production-context only — refusal and
        // opt-out alike stay inert on the dev tier.
        $this->env('PHLIX_ENV', 'development');
        $this->env('DB_PASSWORD', null);
        $this->clearKnobs();
        $this->env('PHLIX_REQUIRE_DB_CREDENTIALS', '1');
        $this->env('PHLIX_ALLOW_EMPTY_DB_PASSWORD', '1');

        [$config, $warnings, $thrown] = $this->boot();

        self::assertIsArray($config);
        self::assertSame([], $warnings);
        self::assertNull($thrown);
    }

    public function test_ssl_census_keys_pass_through_the_config(): void
    {
        // Documentation-side census (finding phlix-server-platform-025): the
        // config array mirrors the DB_SSL_* knobs. The authoritative read is
        // PhlixMySQLConnection::sslAttributes(), pinned in its own suite.
        $this->env('PHLIX_ENV', 'production');
        $this->env('DB_PASSWORD', 's3cret');
        $this->clearKnobs();
        $this->env('DB_SSL_CA', '/etc/ssl/certs/db-ca.pem');
        $this->env('DB_SSL_CERT', '/etc/ssl/client.pem');
        $this->env('DB_SSL_VERIFY_SERVER_CERT', 'false');

        [$config, $warnings, $thrown] = $this->boot();

        self::assertIsArray($config);
        self::assertSame([], $warnings);
        self::assertNull($thrown);
        self::assertSame(
            [
                'ca' => '/etc/ssl/certs/db-ca.pem',
                'capath' => '',
                'cert' => '/etc/ssl/client.pem',
                'key' => '',
                'cipher' => '',
                'verify_server_cert' => false,
            ],
            $config['connections']['mysql']['ssl']
        );
    }

    public function test_ssl_census_defaults_when_unset(): void
    {
        $this->env('PHLIX_ENV', 'production');
        $this->env('DB_PASSWORD', 's3cret');
        $this->clearKnobs();

        [$config] = $this->boot();

        self::assertIsArray($config);
        self::assertSame(
            [
                'ca' => '',
                'capath' => '',
                'cert' => '',
                'key' => '',
                'cipher' => '',
                'verify_server_cert' => null,
            ],
            $config['connections']['mysql']['ssl'],
            'absent knobs census as empty; unset verify as null (mysqlnd strict default)'
        );
    }
}
