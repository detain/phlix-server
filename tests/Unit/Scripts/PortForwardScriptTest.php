<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Scripts;

use PHPUnit\Framework\TestCase;

/**
 * CLI-surface tests for scripts/port-forward.php.
 *
 * S-server-devices-23 (phlix-server-devices-022, owner ruling option A):
 * the exposure knobs ship DEFAULT-DENY. Both posture arms are pinned here
 * at script level (subprocess `exec` with the knobs absent/armed — no live
 * network is ever attempted: the disabled short-circuit returns before any
 * router contact, and `status` only reads config + persisted state), plus
 * the shipped config values themselves.
 */
class PortForwardScriptTest extends TestCase
{
    /** @var list<string> Env knobs the posture depends on (restored in tearDown). */
    private const TOUCHED_ENV = [
        'PHLIX_PORT_FORWARD_AUTO',
        'PHLIX_UPNP_ENABLED',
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

    private function scriptPath(): string
    {
        return dirname(__DIR__, 3) . '/scripts/port-forward.php';
    }

    /**
     * Run the CLI with the current process environment (which setUp has just
     * scrubbed of the posture knobs); exec() children inherit putenv changes.
     *
     * @return array{output: string, exitCode: int}
     */
    private function runScript(string $command): array
    {
        $output = [];
        $exitCode = 0;
        exec('php ' . escapeshellarg($this->scriptPath()) . ' ' . $command . ' 2>&1', $output, $exitCode);

        return ['output' => implode("\n", $output), 'exitCode' => $exitCode];
    }

    public function testScriptFileExists(): void
    {
        $this->assertFileExists($this->scriptPath());
    }

    public function testScriptIsValidPhp(): void
    {
        $output = [];
        $exitCode = 0;
        exec('php -l ' . escapeshellarg($this->scriptPath()) . ' 2>&1', $output, $exitCode);
        $this->assertStringContainsString('No syntax errors', implode("\n", $output));
    }

    public function testScriptRespondsToHelpCommand(): void
    {
        $result = $this->runScript('help');
        $this->assertStringContainsString('Usage:', $result['output']);
        $this->assertStringContainsString('status', $result['output']);
        $this->assertStringContainsString('enable', $result['output']);
        $this->assertStringContainsString('disable', $result['output']);
        $this->assertStringContainsString('info', $result['output']);
        // Posture disclosure in the usage text (guided enable flow).
        $this->assertStringContainsString('default-deny', $result['output']);
    }

    public function testScriptRespondsToStatusCommand(): void
    {
        $result = $this->runScript('status');
        $this->assertStringContainsString('Port Forwarding Status', $result['output']);
        $this->assertStringContainsString('Enabled:', $result['output']);
    }

    public function testScriptRespondsToInfoCommand(): void
    {
        $result = $this->runScript('info');
        $this->assertStringContainsString('Network Information', $result['output']);
    }

    // ------------------------------------------------------------------
    // S-server-devices-23 — default-deny posture, both arms pinned.
    // ------------------------------------------------------------------

    /**
     * Fresh-config arm: with the env knobs unset, the shipped config answers
     * FALSE for both exposure keys — nothing can create a mapping.
     */
    public function test_shipped_config_defaults_to_default_deny(): void
    {
        $config = require dirname(__DIR__, 3) . '/config/port-forward.php';
        $this->assertIsArray($config);
        $section = $config['port_forwarding'] ?? null;
        $this->assertIsArray($section);

        $this->assertFalse($section['auto'] ?? null, 'auto must ship OFF (default-deny, S-server-devices-23).');
        $this->assertFalse($section['upnp_enabled'] ?? null, 'upnp_enabled must ship OFF (default-deny).');
    }

    /**
     * Source-level posture pin (S-server-devices-23 r1): the CLI's `auto`
     * fallback must read false at the source, so a stripped or absent config
     * section can never silently re-arm exposure. Mirrors the source-law
     * idiom of PortForwardEnvFlagsTest::test_config_file_reads_no_superglobals
     * (neither token appears inside the script's comments, so raw text is the
     * honest surface).
     */
    public function test_script_auto_fallback_reads_false_at_source(): void
    {
        $raw = file_get_contents(dirname(__DIR__, 3) . '/scripts/port-forward.php');
        $this->assertIsString($raw);

        $this->assertStringContainsString("'auto'] ?? false", $raw);
        $this->assertStringNotContainsString("'auto'] ?? true", $raw);
    }

    /**
     * Fresh-config arm at the CLI: `enable` under the shipped default refuses
     * BEFORE any router contact and names the opt-in door (no live network —
     * the disabled short-circuit is deterministic).
     */
    public function test_enable_under_default_deny_reports_disabled_guidance(): void
    {
        $result = $this->runScript('enable');

        // Guidance refusal is an ORDINARY exit (S-server-devices-23 r1-info):
        // the informative non-error path must not exit non-zero — the
        // cascade-failure FAILED branch is what signals a real problem.
        $this->assertSame(0, $result['exitCode'], 'disabled-guidance output: ' . $result['output']);
        $this->assertStringContainsString(
            'DISABLED: automatic port forwarding is off (default-deny posture).',
            $result['output']
        );
        $this->assertStringContainsString('PHLIX_PORT_FORWARD_AUTO=true', $result['output']);
        $this->assertStringNotContainsString('SUCCESS', $result['output']);
        // The generic cascade-failure report (which implies a network attempt)
        // must NOT appear — the run short-circuited on the posture guard.
        $this->assertStringNotContainsString('FAILED', $result['output']);
    }

    /**
     * Fresh-config arm on the status readout: posture line shows DISABLED.
     */
    public function test_status_shows_default_deny_posture(): void
    {
        $result = $this->runScript('status');

        // The readout is a success path in both postures (same r1-info cure).
        $this->assertSame(0, $result['exitCode'], 'posture readout: ' . $result['output']);
        $this->assertStringContainsString('Automatic: DISABLED', $result['output']);
        $this->assertStringNotContainsString('Automatic: ENABLED', $result['output']);
    }

    /**
     * Opt-in arm: an explicit true word arms the posture — the config section
     * answers TRUE and the status readout says ENABLED. `status` only reads
     * config and persisted state, so arming it here creates no mapping and
     * touches no network.
     */
    public function test_opt_in_env_arms_the_posture(): void
    {
        putenv('PHLIX_PORT_FORWARD_AUTO=true');

        $config = require dirname(__DIR__, 3) . '/config/port-forward.php';
        $section = $config['port_forwarding'] ?? null;
        $this->assertIsArray($section);
        $this->assertTrue($section['auto'] ?? null, 'explicit opt-in must arm auto.');

        $result = $this->runScript('status');
        $this->assertStringContainsString('Automatic: ENABLED', $result['output']);
    }

    /**
     * Opt-in arm for the second knob only: PHLIX_UPNP_ENABLED arms the UPnP
     * leg without touching `auto` (the two doors are independent).
     */
    public function test_upnp_opt_in_env_arms_only_its_own_knob(): void
    {
        putenv('PHLIX_UPNP_ENABLED=yes');

        $config = require dirname(__DIR__, 3) . '/config/port-forward.php';
        $section = $config['port_forwarding'] ?? null;
        $this->assertIsArray($section);
        $this->assertTrue($section['upnp_enabled'] ?? null, 'explicit opt-in must arm upnp_enabled.');
        $this->assertFalse($section['auto'] ?? null, 'UPnP opt-in must not arm auto.');
    }
}
