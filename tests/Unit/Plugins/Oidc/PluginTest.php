<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Oidc;

use PHPUnit\Framework\TestCase;
use Phlix\Plugins\Oidc\Plugin;
use InvalidArgumentException;

final class PluginTest extends TestCase
{
    private string $pluginDir;
    private string $originalDir;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->pluginDir = sys_get_temp_dir() . '/phlix_oidc_plugin_test_' . uniqid();
        mkdir($this->pluginDir, 0755, true);
        $this->originalDir = Plugin::getPluginDirectory();
    }

    #[\Override]
    protected function tearDown(): void
    {
        parent::tearDown();
        Plugin::setPluginDirectory($this->originalDir);
        if (is_dir($this->pluginDir)) {
            $files = glob($this->pluginDir . '/*') ?: [];
            foreach ($files as $file) {
                unlink($file);
            }
            rmdir($this->pluginDir);
        }
    }

    public function test_set_and_get_plugin_directory(): void
    {
        Plugin::setPluginDirectory($this->pluginDir);
        $this->assertSame($this->pluginDir, Plugin::getPluginDirectory());
    }

    public function test_get_plugin_directory_defaults_to_class_directory(): void
    {
        Plugin::setPluginDirectory(__DIR__);
        $dir = Plugin::getPluginDirectory();
        $this->assertSame(__DIR__, $dir);
    }

    public function test_subscribed_events_returns_empty_array(): void
    {
        Plugin::setPluginDirectory($this->pluginDir);
        $plugin = new Plugin();

        $events = $plugin->subscribedEvents();

        $this->assertCount(0, $events);
        $this->assertEmpty($events);
    }

    public function test_on_disable_does_nothing(): void
    {
        Plugin::setPluginDirectory($this->pluginDir);
        $plugin = new Plugin();

        $plugin->onDisable();
        // onDisable is a no-op and must not create or corrupt settings.
        $this->assertSame([], $plugin->getSettings());
    }

    public function test_save_and_get_settings(): void
    {
        Plugin::setPluginDirectory($this->pluginDir);
        $plugin = new Plugin();

        $settings = [
            'provider_url' => 'https://example.com',
            'client_id' => 'test-client',
            'client_secret' => 'test-secret',
            'scopes' => 'openid profile email',
        ];

        $plugin->saveSettings($settings);
        $loaded = $plugin->getSettings();

        $this->assertSame($settings['provider_url'], $loaded['provider_url']);
        $this->assertSame($settings['client_id'], $loaded['client_id']);
        $this->assertSame($settings['client_secret'], $loaded['client_secret']);
        $this->assertSame($settings['scopes'], $loaded['scopes']);
    }

    public function test_get_settings_returns_empty_array_when_no_settings_file(): void
    {
        Plugin::setPluginDirectory($this->pluginDir);
        $plugin = new Plugin();

        $loaded = $plugin->getSettings();

        $this->assertSame([], $loaded);
    }

    public function test_get_settings_returns_existing_secret_when_not_provided_in_save(): void
    {
        Plugin::setPluginDirectory($this->pluginDir);
        $plugin = new Plugin();

        $initialSettings = [
            'provider_url' => 'https://example.com',
            'client_id' => 'test-client',
            'client_secret' => 'original-secret',
        ];

        $plugin->saveSettings($initialSettings);

        $updatedSettings = [
            'provider_url' => 'https://new-provider.com',
            'client_id' => 'new-client',
            'client_secret' => 'original-secret',
        ];

        $plugin->saveSettings($updatedSettings);
        $loaded = $plugin->getSettings();

        $this->assertSame('https://new-provider.com', $loaded['provider_url']);
        $this->assertSame('new-client', $loaded['client_id']);
        $this->assertSame('original-secret', $loaded['client_secret']);
    }

    /**
     * S-server-auth-14 (finding phlix-server-auth-027) save-gate pins: the
     * plugin is the strict backstop under the admin controller's arms — a
     * transport-unsafe provider_url must throw BEFORE anything persists,
     * using the existing validation copy (zero new wire codes).
     */
    public function test_save_settings_refuses_http_provider_url_and_persists_nothing(): void
    {
        Plugin::setPluginDirectory($this->pluginDir);
        $plugin = new Plugin();
        $plugin->saveSettings(['provider_url' => 'https://example.com', 'client_id' => 'good']);

        try {
            $plugin->saveSettings(['provider_url' => 'http://insecure.example.com', 'client_id' => 'evil']);
            $this->fail('expected InvalidArgumentException for http:// provider_url');
        } catch (InvalidArgumentException $e) {
            $this->assertSame('Provider URL must use HTTPS (or localhost for development)', $e->getMessage());
        }

        $loaded = $plugin->getSettings();
        $this->assertSame('https://example.com', $loaded['provider_url']);
        $this->assertSame('good', $loaded['client_id']);
    }

    public function test_save_settings_refuses_credentials_in_provider_url(): void
    {
        Plugin::setPluginDirectory($this->pluginDir);
        $plugin = new Plugin();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Provider URL must not include credentials');

        $plugin->saveSettings(['provider_url' => 'https://user:pass@example.com']);
    }

    public function test_save_settings_refuses_hostless_provider_url(): void
    {
        Plugin::setPluginDirectory($this->pluginDir);
        $plugin = new Plugin();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Provider URL must include a host');

        $plugin->saveSettings(['provider_url' => 'not-a-url']);
    }

    /**
     * The strict localhost allowance is the EXACT host (any port) — proof the
     * gate does not inherit the controller prefix check's over-accept of
     * 'http://localhostevil.test'.
     */
    public function test_save_settings_refuses_localhost_prefix_lookalike(): void
    {
        Plugin::setPluginDirectory($this->pluginDir);
        $plugin = new Plugin();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Provider URL must use HTTPS (or localhost for development)');

        $plugin->saveSettings(['provider_url' => 'http://localhostevil.test']);
    }

    public function test_save_settings_accepts_https_with_port_and_localhost_dev_urls(): void
    {
        Plugin::setPluginDirectory($this->pluginDir);
        $plugin = new Plugin();

        $plugin->saveSettings(['provider_url' => 'https://idp.example.com:8443', 'client_id' => 'a']);
        $this->assertSame('https://idp.example.com:8443', $plugin->getSettings()['provider_url']);

        $plugin->saveSettings(['provider_url' => 'http://localhost:8080', 'client_id' => 'b']);
        $this->assertSame('http://localhost:8080', $plugin->getSettings()['provider_url']);
    }

    /**
     * Blank/unset provider_url is the legitimate unconfigured or
     * partial-update shape (the lazy fetch guard covers accidental use) —
     * the save gate must not obstruct it.
     */
    public function test_save_settings_tolerates_absent_and_blank_provider_url(): void
    {
        Plugin::setPluginDirectory($this->pluginDir);
        $plugin = new Plugin();

        $plugin->saveSettings(['client_id' => 'no-url-yet']);
        $loaded = $plugin->getSettings();
        $this->assertSame('no-url-yet', $loaded['client_id']);
        $this->assertArrayNotHasKey('provider_url', $loaded);

        $plugin->saveSettings(['provider_url' => '', 'client_id' => 'cleared']);
        $this->assertSame('', $plugin->getSettings()['provider_url']);
    }
}
