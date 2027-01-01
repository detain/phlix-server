<?php

/**
 * Phlix media server component: Auth tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Auth\WebAuthn;

use Phlix\Auth\WebAuthn\WebAuthnSettings;
use PHPUnit\Framework\TestCase;

/**
 * phlix-server-auth-069: an unset `webauthn.rp_origin` silently resolves the
 * WebAuthn relying party to the localhost pair. That default is a dev
 * affordance; on a misconfigured production host it is invisible — registration
 * fails closed (no authenticator answers for `localhost` from a real origin),
 * so users see a broken device and admins get no signal.
 *
 * The cure is the CookiePolicy SH-033 prod-loud idiom, not a behaviour change:
 * exactly one loud E_USER_WARNING per process, naming the rpId/rpOrigin
 * actually taken, under the exact-'production' PHLIX_ENV scope. The fallback
 * itself still applies (warning, not gate), dev and untyped tiers stay silent,
 * and a configured origin — string or list — stays silent.
 */
final class WebAuthnRpIdFallbackWarnTest extends TestCase
{
    /** @var array<string, string|false> env values captured before the test */
    private array $envBackup = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // The documented test seam (same idiom as CookiePolicy's
        // __phlix_cookie_insecure_production_warn): re-arm the once-per-process
        // latch so each case observes a fresh process.
        unset($GLOBALS[WebAuthnSettings::RP_FALLBACK_WARN_LATCH]);
        $this->env('PHLIX_ENV', null);
    }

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
        unset($GLOBALS[WebAuthnSettings::RP_FALLBACK_WARN_LATCH]);
        parent::tearDown();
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

    /**
     * Call fromConfig() N times, capturing any E_USER_WARNING it raises.
     *
     * @param array<string, mixed> $config
     *
     * @return array{0: WebAuthnSettings, 1: list<string>} [settings, warnings]
     */
    private function probe(array $config, int $times = 1): array
    {
        $warnings = [];
        set_error_handler(static function (int $level, string $message) use (&$warnings): bool {
            $warnings[] = $message;

            return true;
        }, E_USER_WARNING);
        try {
            $settings = new WebAuthnSettings('x', 'x', 'x');
            for ($i = 0; $i < $times; $i++) {
                $settings = WebAuthnSettings::fromConfig($config);
            }
        } finally {
            restore_error_handler();
        }

        return [$settings, $warnings];
    }

    public function test_production_with_unset_origin_warns_once_naming_the_fallback(): void
    {
        $this->env('PHLIX_ENV', 'production');

        [$settings, $warnings] = $this->probe(['rp_name' => 'Phlix'], 3);

        self::assertCount(1, $warnings, 'the latch must fire exactly once per process');
        self::assertStringContainsString('localhost', $warnings[0]);
        self::assertStringContainsString('rpId', $warnings[0]);
        self::assertStringContainsString('rp_origin', $warnings[0]);
        // The warning is a signal, not a block: the shipped fallback stands.
        self::assertSame('localhost', $settings->rpId);
        self::assertSame('https://localhost', $settings->rpOrigin);
    }

    public function test_production_warning_names_the_configured_rp_id_when_origin_is_unset(): void
    {
        $this->env('PHLIX_ENV', 'production');

        [, $warnings] = $this->probe(['rp_id' => 'phlix.example.com']);

        self::assertCount(1, $warnings);
        self::assertStringContainsString('phlix.example.com', $warnings[0]);
    }

    public function test_production_with_a_configured_string_origin_stays_silent(): void
    {
        $this->env('PHLIX_ENV', 'production');

        [$settings, $warnings] = $this->probe([
            'rp_id' => 'phlix.example.com',
            'rp_origin' => 'https://phlix.example.com',
        ], 2);

        self::assertSame([], $warnings);
        self::assertSame('https://phlix.example.com', $settings->rpOrigin);
    }

    public function test_production_with_a_configured_origin_list_stays_silent(): void
    {
        $this->env('PHLIX_ENV', 'production');

        [$settings, $warnings] = $this->probe([
            'rp_id' => 'phlix.example.com',
            'rp_origin' => ['https://phlix.example.com', 'https://phlix.lan'],
        ]);

        self::assertSame([], $warnings);
        self::assertSame('https://phlix.example.com', $settings->rpOrigin);
    }

    public function test_dev_tier_with_unset_origin_stays_silent(): void
    {
        $this->env('PHLIX_ENV', 'development');

        [, $warnings] = $this->probe([], 2);

        self::assertSame([], $warnings);
    }

    public function test_untyped_env_tier_with_unset_origin_stays_silent(): void
    {
        // PHLIX_ENV completely unset (manual `php start.php` dev boot) — the
        // same exact-'production' scope law as CookiePolicy and the
        // DB-credential guard in config/database.php.
        [, $warnings] = $this->probe([]);

        self::assertSame([], $warnings);
    }

    public function test_the_latch_is_the_documented_globals_key(): void
    {
        // The suite re-arms through this key; a rename that leaves the
        // docblock behind would silently un-test the once-per-process law.
        self::assertSame('__phlix_webauthn_rpid_fallback_warn', WebAuthnSettings::RP_FALLBACK_WARN_LATCH);
    }
}
