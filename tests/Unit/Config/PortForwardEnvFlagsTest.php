<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Config;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * S-server-once-22 (phlix-server-once-006): the port-forward env knobs are read
 * from the REAL process environment — getenv-first via EnvConfig — and every
 * documented word actually means what it says. (S-server-devices-23 later
 * flipped the SHIPPED defaults to default-deny — owner ruling option A — so
 * unset now answers OFF; the true words arm the knobs explicitly.)
 *
 * The former reader went through the `$_ENV` superglobal with `(bool)` casts.
 * Under PHP's common `variables_order = "GPCS"` (CLI, systemd, most images)
 * `$_ENV` is never populated from the process environment, so
 * `PHLIX_PORT_FORWARD_AUTO=1` exported in a unit/container environment was
 * dead — and even where `$_ENV` exists, `(bool) 'false'` is TRUE, so the
 * README/quickstart opt-out copy `PHLIX_PORT_FORWARD_AUTO=false` could never
 * disable forwarding.
 *
 * Every case here sets the environment with `putenv()` only and never touches
 * `$_ENV` — exactly the systemd/docker surface the finding describes. A
 * regression to a superglobal read turns the false-word cases red (the stale
 * startup snapshot answers with the default); a regression to a `(bool)` cast
 * turns the `'false'`/`'no'`/`'off'` cases red; the source-level pin closes
 * the third door so no `$_ENV` reference may reappear in the config file.
 */
final class PortForwardEnvFlagsTest extends TestCase
{
    /** @var list<string> Env keys this suite mutates (restored in tearDown). */
    private const TOUCHED_ENV = [
        'PHLIX_PORT_FORWARD_AUTO',
        'PHLIX_UPNP_ENABLED',
        'PHLIX_EXTERNAL_PORT',
        'PHLIX_STUN_SERVER',
        'PHLIX_STUN_PORT',
    ];

    /** @var array<string, string|false> */
    private array $envBackup = [];

    #[\Override]
    protected function setUp(): void
    {
        foreach (self::TOUCHED_ENV as $key) {
            $this->envBackup[$key] = getenv($key);
            putenv($key);
        }
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->envBackup as $key => $value) {
            putenv($value === false ? $key : $key . '=' . $value);
        }
        $this->envBackup = [];
    }

    /**
     * Include the live config file and return its `port_forwarding` section.
     *
     * @return array<string, mixed>
     */
    private function loadSection(): array
    {
        $config = require dirname(__DIR__, 3) . '/config/port-forward.php';
        $this->assertIsArray($config);
        $section = $config['port_forwarding'] ?? null;
        $this->assertIsArray($section);

        return $section;
    }

    public function test_unset_environment_takes_the_shipped_defaults(): void
    {
        $section = $this->loadSection();

        // Default-deny posture (S-server-devices-23, owner ruling option A):
        // both exposure knobs ship OFF; a fresh install creates no mappings.
        $this->assertFalse($section['auto'] ?? null, 'auto ships OFF (default-deny, opt-in only).');
        $this->assertFalse($section['upnp_enabled'] ?? null, 'upnp_enabled ships OFF (default-deny, opt-in only).');
        $this->assertSame(32400, $section['port'] ?? null);
        $this->assertSame(8080, $section['external_http_port'] ?? null);
        $this->assertSame(8443, $section['external_https_port'] ?? null);
        $this->assertSame('stun.l.google.com', $section['stun_server'] ?? null);
        $this->assertSame(19302, $section['stun_port'] ?? null);
    }

    public function test_true_word_in_the_process_env_arms_forwarding(): void
    {
        putenv('PHLIX_PORT_FORWARD_AUTO=1');

        $this->assertTrue($this->loadSection()['auto'] ?? null);
    }

    public function test_false_words_keep_the_door_closed(): void
    {
        putenv('PHLIX_PORT_FORWARD_AUTO=false');
        putenv('PHLIX_UPNP_ENABLED=false');

        $section = $this->loadSection();

        // A regression to a bare `(bool) 'false'` cast would answer TRUE and
        // silently arm the knob an operator spelled off — this is that
        // conviction pin (the words still mean FALSE under the default-deny
        // posture).
        $this->assertFalse($section['auto'] ?? null);
        $this->assertFalse($section['upnp_enabled'] ?? null);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function falseWords(): array
    {
        return [
            'zero' => ['0'],
            'false' => ['false'],
            'no' => ['no'],
            'off' => ['off'],
            'FALSE' => ['FALSE'],
            'padded off' => ['  Off  '],
        ];
    }

    #[DataProvider('falseWords')]
    public function test_every_false_word_opts_out(string $raw): void
    {
        putenv('PHLIX_PORT_FORWARD_AUTO=' . $raw);

        $this->assertFalse($this->loadSection()['auto'] ?? null);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function trueWords(): array
    {
        return [
            'one' => ['1'],
            'true' => ['true'],
            'yes' => ['yes'],
            'on' => ['on'],
            'TRUE' => ['TRUE'],
        ];
    }

    #[DataProvider('trueWords')]
    public function test_every_true_word_opts_in_to_forwarding(string $raw): void
    {
        putenv('PHLIX_PORT_FORWARD_AUTO=' . $raw);

        $this->assertTrue($this->loadSection()['auto'] ?? null);
    }

    public function test_numeric_knobs_are_alive_in_the_process_env(): void
    {
        putenv('PHLIX_EXTERNAL_PORT=9443');
        putenv('PHLIX_STUN_SERVER=stun.example.net');
        putenv('PHLIX_STUN_PORT=3478');

        $section = $this->loadSection();

        $this->assertSame(9443, $section['port'] ?? null);
        $this->assertSame('stun.example.net', $section['stun_server'] ?? null);
        $this->assertSame(3478, $section['stun_port'] ?? null);
    }

    /**
     * Regression pin: the reader must not fall back to the `$_ENV` superglobal,
     * and the exposure knobs must not regress to the opt-out verb — reading
     * them through `EnvConfig::bool()` (default false) IS the source-level
     * expression of the default-deny posture (S-server-devices-23).
     */
    public function test_config_file_reads_no_superglobals(): void
    {
        $raw = file_get_contents(dirname(__DIR__, 3) . '/config/port-forward.php');
        $this->assertIsString($raw);

        $src = $this->stripComments($raw);

        $this->assertStringNotContainsString('$_ENV', $src);
        $this->assertStringContainsString('EnvConfig::bool(', $src);
        $this->assertStringNotContainsString('boolOptOut', $src);
        $this->assertStringContainsString('EnvConfig::integer', $src);
        $this->assertStringContainsString('EnvConfig::text', $src);
    }

    /**
     * Return $source with all comments removed, so a source-level assertion
     * cannot be satisfied (or defeated) by prose in a docblock.
     */
    private function stripComments(string $source): string
    {
        $out = '';
        foreach (token_get_all($source) as $token) {
            if (is_array($token)) {
                if ($token[0] === T_COMMENT || $token[0] === T_DOC_COMMENT) {
                    continue;
                }
                $out .= $token[1];
                continue;
            }
            $out .= $token;
        }

        return $out;
    }
}
