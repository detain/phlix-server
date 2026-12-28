<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins;

use DateTimeImmutable;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use Phlix\Common\Events\ListenerRegistry;
use Phlix\Shared\Events\Playback\PlaybackStarted;
use Phlix\Common\Logger\AuditLogger;
use Phlix\Common\Logger\StructuredLogger;
use DI\FactoryInterface;
use Phlix\Shared\Plugin\ConfigurableInterface;
use Phlix\Shared\Plugin\LifecycleInterface;
use Phlix\Plugins\Exception\PluginEnableException;
use Phlix\Plugins\Exception\PluginInstallException;
use Phlix\Plugins\Exception\PluginNotFoundException;
use Phlix\Plugins\Installer\ComposerRunner;
use Phlix\Plugins\Installer\HttpInstaller;
use Phlix\Plugins\InstalledPlugin;
use Phlix\Plugins\Manifest;
use Phlix\Plugins\PluginLoader;
use Phlix\Plugins\Repository\PluginRepository;
use Phlix\Plugins\Signature\SignatureVerifier;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;

final class PluginLoaderTest extends TestCase
{
    use MockeryPHPUnitIntegration;
    use MockeryExpectationTrait;

    private HttpInstaller&MockInterface $installer;
    private ComposerRunner&MockInterface $composer;
    private SignatureVerifier&MockInterface $verifier;
    private PluginRepository&MockInterface $repository;
    private ListenerRegistry $listenerRegistry;
    private ContainerInterface&MockInterface $container;
    private AuditLogger&MockInterface $auditLogger;
    private StructuredLogger&MockInterface $logger;

    private string $stagedDir = '';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->stagedDir = sys_get_temp_dir() . '/phlix_loadertest_' . uniqid('', true);
        mkdir($this->stagedDir, 0775, true);

        /** @var HttpInstaller&MockInterface $installer */
        $installer = Mockery::mock(HttpInstaller::class);
        $this->installer = $installer;
        /** @var ComposerRunner&MockInterface $composer */
        $composer = Mockery::mock(ComposerRunner::class);
        $this->composer = $composer;
        /** @var SignatureVerifier&MockInterface $verifier */
        $verifier = Mockery::mock(SignatureVerifier::class);
        $this->verifier = $verifier;
        /** @var PluginRepository&MockInterface $repository */
        $repository = Mockery::mock(PluginRepository::class);
        $this->repository = $repository;
        /** @var StructuredLogger&MockInterface $registryLogger */
        $registryLogger = Mockery::mock(StructuredLogger::class)->shouldIgnoreMissing();
        $this->listenerRegistry = new ListenerRegistry(
            null,
            $registryLogger,
        );
        /** @var ContainerInterface&MockInterface $container */
        $container = Mockery::mock(ContainerInterface::class);
        $this->container = $container;
        /** @var AuditLogger&MockInterface $auditLogger */
        $auditLogger = Mockery::mock(AuditLogger::class)->shouldIgnoreMissing();
        $this->auditLogger = $auditLogger;
        /** @var StructuredLogger&MockInterface $logger */
        $logger = Mockery::mock(StructuredLogger::class)->shouldIgnoreMissing();
        $this->logger = $logger;
    }

    #[\Override]
    protected function tearDown(): void
    {
        parent::tearDown();
        if (is_dir($this->stagedDir)) {
            @system('rm -rf ' . escapeshellarg($this->stagedDir));
        }
    }

    private function makeLoader(): PluginLoader
    {
        return new PluginLoader(
            $this->installer,
            $this->composer,
            $this->verifier,
            $this->repository,
            $this->listenerRegistry,
            $this->container,
            $this->auditLogger,
            $this->logger,
        );
    }

    private function manifest(string $name = 'phlix-plugin-fixture'): Manifest
    {
        return Manifest::fromArray([
            'name' => $name,
            'version' => '1.0.0',
            'phlix_min_server_version' => '0.10.0',
            'type' => 'metadata-provider',
            'entry' => FakeLifecyclePlugin::class,
            'events' => ['phlix.playback.started'],
        ]);
    }

    private function makeInstalled(
        Manifest $manifest,
        bool $enabled = false,
        ?string $directory = null,
    ): InstalledPlugin {
        return new InstalledPlugin(
            id: 'id',
            manifest: $manifest,
            enabled: $enabled,
            installedAt: new DateTimeImmutable(),
            settings: [],
            directory: $directory ?? $this->stagedDir,
        );
    }

    public function test_install_from_directory_persists_manifest_and_returns_it(): void
    {
        $manifest = $this->manifest();

        $this->expect($this->installer, 'installFromDirectory')
            ->once()
            ->with('/path/to/source')
            ->andReturn([$manifest, $this->stagedDir]);
        $this->expect($this->verifier, 'verify')->andReturn(SignatureVerifier::RESULT_UNSIGNED);
        $this->expect($this->composer, 'install')->once()->with($this->stagedDir);
        $this->expect($this->repository, 'findByName')->andThrow(new PluginNotFoundException('brand-new install: no row'));
        $this->expect($this->repository, 'upsert')
            ->once()
            ->with(Mockery::on(fn ($m) => $m === $manifest), false, [], null);

        $loader = $this->makeLoader();
        $returned = $loader->installFromDirectory('/path/to/source');

        $this->assertSame($manifest, $returned);
    }

    /**
     * CONSEQUENCE: re-installing over an existing plugin keeps its settings.
     *
     * This is the production incident, pinned. `finalizeInstall()` used to
     * delete the row and re-insert with manifest DEFAULTS, so every update
     * destroyed the entire settings blob — on the live box that meant Trakt's
     * OAuth access and refresh tokens, recovered only from a nightly backup.
     *
     * It hid for months because auto-update never actually ran; the first real
     * update cycle after that timer was fixed destroyed three plugins' state.
     *
     * Mutation-verified: restoring `insert($manifest, false, $defaults)` fails
     * this test.
     */
    public function test_updating_an_installed_plugin_preserves_its_settings(): void
    {
        // The manifest DECLARES defaults that differ from what is stored, and
        // also declares one key the stored settings have never seen. Without
        // that the test cannot discriminate: with an empty defaults array both
        // array_merge() orders behave identically, so flipping them would pass.
        $manifest = Manifest::fromArray([
            'name' => 'phlix-plugin-fixture',
            'version' => '1.0.0',
            'phlix_min_server_version' => '0.10.0',
            'type' => 'metadata-provider',
            'entry' => FakeLifecyclePlugin::class,
            'settings' => [
                'access_token' => ['type' => 'string', 'default' => null],
                'username'     => ['type' => 'string', 'default' => ''],
                'new_option'   => ['type' => 'boolean', 'default' => true],
            ],
        ]);
        $stored = [
            'access_token'  => 'secret-access',
            'refresh_token' => 'secret-refresh',
            'username'      => 'detain',
        ];

        $this->expect($this->installer, 'installFromDirectory')
            ->once()
            ->andReturn([$manifest, $this->stagedDir]);
        $this->expect($this->verifier, 'verify')->andReturn(SignatureVerifier::RESULT_UNSIGNED);
        $this->expect($this->composer, 'install')->once();
        $this->expect($this->repository, 'findByName')
            ->andReturn(new InstalledPlugin(
                id: 'id',
                manifest: $manifest,
                enabled: true,
                installedAt: new DateTimeImmutable(),
                settings: $stored,
                directory: $this->stagedDir,
            ));

        $captured = null;
        // phlix-server-plugins-026: one upsert, no delete leg; the existing
        // row id rides along so the update lands on the same row.
        $this->expect($this->repository, 'upsert')
            ->once()
            ->with(
                Mockery::on(fn ($m) => $m === $manifest),
                Mockery::any(),
                Mockery::on(function ($settings) use (&$captured) {
                    $captured = $settings;
                    return true;
                }),
                'id',
            );

        $this->makeLoader()->installFromDirectory('/path/to/source');

        self::assertSame(
            'secret-access',
            $captured['access_token'] ?? null,
            'An update must not destroy stored credentials.'
        );
        self::assertSame(
            'secret-refresh',
            $captured['refresh_token'] ?? null,
            'An update must not destroy stored credentials.'
        );
        self::assertSame(
            'detain',
            $captured['username'] ?? null,
            'A stored value must beat the manifest default, not the other way round.'
        );

        // A key the manifest newly declares must still arrive with its default,
        // so an upgrade that adds a setting is not left with it missing.
        self::assertTrue(
            $captured['new_option'] ?? null,
            'A newly declared manifest setting must pick up its default.'
        );
    }

    /**
     * CONSEQUENCE: re-installing keeps the plugin ENABLED.
     *
     * The live symptom that exposed the bug: an auto-update silently switched
     * off every plugin it updated. "Install disabled" is a first-install
     * default, not something an upgrade should impose on an operator.
     *
     * Mutation-verified: passing a hardcoded `false` to insert() fails this.
     */
    public function test_updating_an_installed_plugin_preserves_the_enabled_flag(): void
    {
        $manifest = $this->manifest();

        $this->expect($this->installer, 'installFromDirectory')
            ->once()
            ->andReturn([$manifest, $this->stagedDir]);
        $this->expect($this->verifier, 'verify')->andReturn(SignatureVerifier::RESULT_UNSIGNED);
        $this->expect($this->composer, 'install')->once();
        $this->expect($this->repository, 'findByName')
            ->andReturn($this->makeInstalled($manifest, enabled: true));
        $captured = null;
        // phlix-server-plugins-026: upsert only — the delete leg is gone.
        $this->expect($this->repository, 'upsert')
            ->once()
            ->with(
                Mockery::any(),
                Mockery::on(function ($enabled) use (&$captured) {
                    $captured = $enabled;
                    return true;
                }),
                Mockery::any(),
                'id',
            );

        $this->makeLoader()->installFromDirectory('/path/to/source');

        self::assertTrue($captured, 'An update must not silently disable the plugin.');
    }

    /**
     * CONSEQUENCE: a genuinely NEW plugin still installs disabled.
     *
     * The preservation fix must not turn into "everything installs enabled".
     * A newly installed plugin has no prior state, so the safe default stands.
     *
     * Mutation-verified: defaulting $enabled to true fails this.
     */
    public function test_a_brand_new_plugin_still_installs_disabled(): void
    {
        $manifest = $this->manifest();

        $this->expect($this->installer, 'installFromDirectory')
            ->once()
            ->andReturn([$manifest, $this->stagedDir]);
        $this->expect($this->verifier, 'verify')->andReturn(SignatureVerifier::RESULT_UNSIGNED);
        $this->expect($this->composer, 'install')->once();
        // phlix-server-plugins-046: "no prior row" is now signalled by
        // findByName() throwing, not by an existsByName() pre-probe.
        $this->expect($this->repository, 'findByName')
            ->andThrow(new PluginNotFoundException('brand-new install: no row'));

        $captured = null;
        $this->expect($this->repository, 'upsert')
            ->once()
            ->with(
                Mockery::any(),
                Mockery::on(function ($enabled) use (&$captured) {
                    $captured = $enabled;
                    return true;
                }),
                Mockery::any(),
                // Brand-new install: no existing row, so no id to carry.
                null,
            );

        $this->makeLoader()->installFromDirectory('/path/to/source');

        self::assertFalse($captured, 'A brand-new plugin must install disabled.');
    }

    /**
     * phlix-server-plugins-041 (finding phlix-server-plugins-046): the
     * carry-the-state leg of finalizeInstall() is ONE round trip. The old
     * existsByName() pre-probe in front of findByName() cost a second SELECT
     * on every re-install and told the loader nothing findByName() would not
     * — PluginNotFoundException already means "no row". This pins the count:
     * existsByName() is never reached, findByName() runs exactly once, and
     * the stored state still rides into the upsert unchanged.
     */
    public function test_finalize_install_carries_state_with_a_single_round_trip(): void
    {
        $manifest = $this->manifest();
        $stored = ['api_key' => 'secret'];

        $this->expect($this->installer, 'installFromDirectory')
            ->once()
            ->andReturn([$manifest, $this->stagedDir]);
        $this->expect($this->verifier, 'verify')->andReturn(SignatureVerifier::RESULT_VALID);
        $this->expect($this->composer, 'install')->once();
        $this->repository->shouldNotReceive('existsByName');
        $this->expect($this->repository, 'findByName')
            ->once()
            ->with($manifest->name)
            ->andReturn(new InstalledPlugin(
                id: 'row-id',
                manifest: $manifest,
                enabled: true,
                installedAt: new DateTimeImmutable(),
                settings: $stored,
                directory: $this->stagedDir,
            ));

        $captured = null;
        $this->expect($this->repository, 'upsert')
            ->once()
            ->with(
                Mockery::any(),
                true,
                Mockery::on(function ($settings) use (&$captured): bool {
                    $captured = $settings;
                    return true;
                }),
                'row-id',
            );

        $this->makeLoader()->installFromDirectory('/x');

        self::assertSame(
            $stored,
            $captured,
            'The single lookup must carry the stored settings unchanged.',
        );
    }

    public function test_install_rejects_invalid_manifest_with_install_exception(): void
    {
        $this->expect($this->installer, 'installFromDirectory')
            ->andThrow(new PluginInstallException('bad manifest', []));
        $this->composer->shouldNotReceive('install');
        $this->repository->shouldNotReceive('upsert');

        $this->expectException(PluginInstallException::class);
        $this->makeLoader()->installFromDirectory('/bad');
    }

    public function test_install_rejects_unsupported_phlix_min_server_version(): void
    {
        $manifest = Manifest::fromArray([
            'name' => 'phlix-plugin-future',
            'version' => '1.0.0',
            'phlix_min_server_version' => '99.99.0',
            'type' => 'notifier',
            'entry' => FakeLifecyclePlugin::class,
        ]);

        $this->expect($this->installer, 'installFromDirectory')->andReturn([$manifest, $this->stagedDir]);
        $this->composer->shouldNotReceive('install');
        $this->repository->shouldNotReceive('upsert');

        $this->expectException(PluginInstallException::class);
        $this->expectExceptionMessage('requires Phlix >= 99.99.0');

        $this->makeLoader()->installFromDirectory('/x');
    }

    public function test_install_writes_to_var_plugins_subdir_named_after_plugin(): void
    {
        $manifest = $this->manifest('phlix-plugin-bar');

        $this->expect($this->installer, 'installFromDirectory')
            ->once()
            ->andReturn([$manifest, $this->stagedDir]);
        $this->expect($this->verifier, 'verify')->andReturn(SignatureVerifier::RESULT_VALID);
        $this->expect($this->repository, 'findByName')->andThrow(new PluginNotFoundException('no row'));
        $this->expect($this->repository, 'upsert')->once();
        $this->expect($this->composer, 'install')->once()->with($this->stagedDir);

        $this->makeLoader()->installFromDirectory('/anywhere');
    }

    public function test_install_logs_warning_for_unsigned_plugins(): void
    {
        $manifest = $this->manifest();

        $this->expect($this->installer, 'installFromDirectory')->andReturn([$manifest, $this->stagedDir]);
        $this->expect($this->verifier, 'verify')->andReturn(SignatureVerifier::RESULT_UNSIGNED);
        $this->expect($this->composer, 'install')->once();
        $this->expect($this->repository, 'findByName')->andThrow(new PluginNotFoundException('no row'));
        $this->expect($this->repository, 'upsert')->once();

        $this->expect($this->logger, 'warning')
            ->atLeast()->once()
            ->with(Mockery::on(fn ($m) => str_contains($m, 'unsigned plugin')), Mockery::any());
        $this->expect($this->logger, 'info')->withAnyArgs();

        $this->makeLoader()->installFromDirectory('/x');
    }

    public function test_install_rejects_when_signature_invalid(): void
    {
        $manifest = $this->manifest();

        $this->expect($this->installer, 'installFromDirectory')->andReturn([$manifest, $this->stagedDir]);
        $this->expect($this->verifier, 'verify')->andReturn(SignatureVerifier::RESULT_INVALID);
        $this->composer->shouldNotReceive('install');

        $this->expectException(PluginInstallException::class);
        $this->expectExceptionMessage('signature did not verify');

        $this->makeLoader()->installFromDirectory('/x');
    }

    public function test_install_via_url_delegates_to_http_installer_with_pin(): void
    {
        // SV-S1b/SV-S2b: a remote install carries the catalog entry's pinned
        // sha256 + commit ref, which the loader threads down to the installer.
        $manifest = $this->manifest();
        $sha = str_repeat('a', 64);
        $ref = str_repeat('b', 40);
        $this->expect($this->installer, 'install')
            ->once()
            ->with('https://example.test/plugin.tar.gz', $sha, $ref, false)
            ->andReturn([$manifest, $this->stagedDir]);
        $this->expect($this->verifier, 'verify')->andReturn(SignatureVerifier::RESULT_VALID);
        $this->expect($this->composer, 'install')->once();
        $this->expect($this->repository, 'findByName')->andThrow(new PluginNotFoundException('no row'));
        $this->expect($this->repository, 'upsert')->once();

        $returned = $this->makeLoader()->install('https://example.test/plugin.tar.gz', $sha, $ref);
        $this->assertSame($manifest, $returned);
    }

    public function test_install_via_url_default_denies_unpinned_remote_source(): void
    {
        // SV-S2b default-deny: an un-pinned (schemaVersion 1 / third-party)
        // remote source is refused before any bytes are fetched. The installer
        // must never be reached.
        $this->installer->shouldNotReceive('install');
        $this->composer->shouldNotReceive('install');

        $this->expectException(PluginInstallException::class);
        $this->expectExceptionMessage('Refusing to install unverified plugin source');

        $this->makeLoader()->install('https://example.test/plugin.tar.gz');
    }

    public function test_install_via_url_unpinned_succeeds_with_override_env(): void
    {
        // With PHLIX_PLUGINS_ALLOW_UNVERIFIED=1 the operator opts back into
        // un-pinned installs (transition window for v1 catalogs).
        $manifest = $this->manifest();
        putenv('PHLIX_PLUGINS_ALLOW_UNVERIFIED=1');
        try {
            $this->expect($this->installer, 'install')
                ->once()
                ->with('https://example.test/plugin.tar.gz', null, null, false)
                ->andReturn([$manifest, $this->stagedDir]);
            $this->expect($this->verifier, 'verify')->andReturn(SignatureVerifier::RESULT_VALID);
            $this->expect($this->composer, 'install')->once();
            $this->expect($this->repository, 'findByName')->andThrow(new PluginNotFoundException('no row'));
            $this->expect($this->repository, 'upsert')->once();

            $returned = $this->makeLoader()->install('https://example.test/plugin.tar.gz');
            $this->assertSame($manifest, $returned);
        } finally {
            putenv('PHLIX_PLUGINS_ALLOW_UNVERIFIED');
        }
    }

    public function test_install_via_file_url_is_exempt_from_default_deny(): void
    {
        // Local file:// sources (dev checkouts / fixtures) are operator-local
        // bytes, not a remote catalog artifact — the supply-chain pin does not
        // apply, so they install un-pinned without the override.
        $manifest = $this->manifest();
        $this->expect($this->installer, 'install')
            ->once()
            ->with('file:///tmp/plugin.tar.gz', null, null, false)
            ->andReturn([$manifest, $this->stagedDir]);
        $this->expect($this->verifier, 'verify')->andReturn(SignatureVerifier::RESULT_VALID);
        $this->expect($this->composer, 'install')->once();
        $this->expect($this->repository, 'findByName')->andThrow(new PluginNotFoundException('no row'));
        $this->expect($this->repository, 'upsert')->once();

        $returned = $this->makeLoader()->install('file:///tmp/plugin.tar.gz');
        $this->assertSame($manifest, $returned);
    }

    public function test_enable_requires_lifecycle_interface_or_throws(): void
    {
        $manifest = Manifest::fromArray([
            'name' => 'phlix-plugin-bad',
            'version' => '1.0.0',
            'phlix_min_server_version' => '0.10.0',
            'type' => 'notifier',
            'entry' => \stdClass::class,
        ]);

        $this->expect($this->repository, 'findByName')->andReturn($this->makeInstalled($manifest));
        $this->expect($this->container, 'get')->with(\stdClass::class)->andReturn(new \stdClass());

        $this->expectException(PluginEnableException::class);
        $this->expectExceptionMessage('must implement');

        $this->makeLoader()->enable('phlix-plugin-bad');
    }

    /**
     * Regression for the prod incident where every enabled plugin reported its
     * entry class as "does not exist (forgot composer install?)" when the real
     * cause was a root-owned (0750 root:root) plugin directory the non-root
     * worker could not traverse. wire() now distinguishes an UNREADABLE
     * directory from a genuinely-missing class, so the failure self-diagnoses.
     *
     * Reproduces the exact condition: the plugin directory itself is
     * untraversable, so `is_file(vendor/autoload.php)` is false (autoload is
     * skipped) and the entry class cannot be found — but the directory exists.
     */
    public function test_enable_reports_unreadable_directory_distinctly_from_missing_class(): void
    {
        if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
            self::markTestSkipped('root bypasses filesystem permission bits; cannot simulate EACCES as root.');
        }

        $dir = sys_get_temp_dir() . '/phlix_wire_perm_' . uniqid('', true);
        mkdir($dir . '/vendor', 0755, true);
        file_put_contents($dir . '/vendor/autoload.php', '<?php');
        // Make the plugin directory itself untraversable — the real incident's
        // shape (a root-owned 0750 dir the phlix user cannot enter).
        chmod($dir, 0000);

        $manifest = Manifest::fromArray([
            'name' => 'phlix-plugin-unreadable',
            'version' => '1.0.0',
            'phlix_min_server_version' => '0.10.0',
            'type' => 'metadata-provider',
            'entry' => 'Phlix\\Tests\\Ghost\\DefinitelyMissingEntryClass',
        ]);

        $this->expect($this->repository, 'findByName')
            ->andReturn($this->makeInstalled($manifest, directory: $dir));

        try {
            $this->expectException(PluginEnableException::class);
            $this->expectExceptionMessage('not readable by the server user');
            $this->makeLoader()->enable('phlix-plugin-unreadable');
        } finally {
            @chmod($dir, 0755);
            @system('rm -rf ' . escapeshellarg($dir));
        }
    }

    public function test_enable_subscribes_each_declared_event_to_listener_registry(): void
    {
        $manifest = $this->manifest();
        $plugin = new FakeLifecyclePlugin();

        $this->expect($this->repository, 'findByName')->andReturn($this->makeInstalled($manifest));
        $this->expect($this->container, 'get')->with(FakeLifecyclePlugin::class)->andReturn($plugin);
        $this->expect($this->repository, 'setEnabled')->once()->with('phlix-plugin-fixture', true);

        $this->makeLoader()->enable('phlix-plugin-fixture');

        $this->assertTrue($plugin->onEnableCalled);
    }

    public function test_enable_translates_manifest_alias_to_event_fqcn(): void
    {
        // The translation is implicit: we assert the listener actually
        // fires when the FQCN form of the event is dispatched.
        $manifest = $this->manifest();
        $plugin = new FakeLifecyclePlugin();

        $this->expect($this->repository, 'findByName')->andReturn($this->makeInstalled($manifest));
        $this->expect($this->container, 'get')->andReturn($plugin);
        $this->expect($this->repository, 'setEnabled')->once();

        $loader = $this->makeLoader();
        $loader->enable('phlix-plugin-fixture');

        $event = new PlaybackStarted('sess', 'user', 'item', 'dev', 0);
        foreach ($this->listenerRegistry->provider()->getListenersForEvent($event) as $listener) {
            $listener($event);
        }

        $this->assertSame(1, $plugin->fired);
    }

    public function test_enable_throws_when_subscribed_event_class_missing(): void
    {
        $manifest = Manifest::fromArray([
            'name' => 'phlix-plugin-bad-event',
            'version' => '1.0.0',
            'phlix_min_server_version' => '0.10.0',
            'type' => 'notifier',
            'entry' => FakeLifecyclePluginMissingEvent::class,
        ]);

        $this->expect($this->repository, 'findByName')->andReturn($this->makeInstalled($manifest));
        $this->expect($this->container, 'get')->andReturn(new FakeLifecyclePluginMissingEvent());

        $this->expectException(PluginEnableException::class);
        $this->expectExceptionMessage('non-existent event class');

        $this->makeLoader()->enable('phlix-plugin-bad-event');
    }

    public function test_enable_persists_enabled_true(): void
    {
        $manifest = $this->manifest();
        $plugin = new FakeLifecyclePlugin();

        $this->expect($this->repository, 'findByName')->andReturn($this->makeInstalled($manifest));
        $this->expect($this->container, 'get')->andReturn($plugin);
        $this->expect($this->repository, 'setEnabled')->once()->with('phlix-plugin-fixture', true);

        $this->makeLoader()->enable('phlix-plugin-fixture');
    }

    /**
     * F1 CONSEQUENCE: {@see PluginLoader::bootstrapEnabled()} (called from every
     * resident worker's `onWorkerStart`) re-attaches an already-enabled plugin
     * into THIS worker — running `onEnable()` and subscribing its events — but
     * must NOT re-persist the enabled flag or write an `enable` audit row. Those
     * side-effects belong only to the operator-initiated {@see PluginLoader::enable()};
     * doing them here would fire once per worker across the 14+ HTTP workers plus
     * the scan worker on every single boot.
     *
     * Mutation-verified: reverting `bootstrapEnabled()` to call `enable()` (the
     * pre-F1 behaviour) invokes `setEnabled()` + `logPluginAction()`, tripping the
     * `shouldNotReceive()` gates below.
     */
    public function test_bootstrapEnabled_wires_without_persisting_or_auditing(): void
    {
        $manifest = $this->manifest();
        $plugin = new FakeLifecyclePlugin();

        $this->expect($this->repository, 'listEnabled')
            ->once()
            ->andReturn([$this->makeInstalled($manifest, enabled: true)]);
        $this->expect($this->container, 'get')->with(FakeLifecyclePlugin::class)->andReturn($plugin);
        $this->repository->shouldNotReceive('setEnabled');
        $this->auditLogger->shouldNotReceive('logPluginAction');

        $this->makeLoader()->bootstrapEnabled();

        $this->assertTrue($plugin->onEnableCalled, 'onEnable() must run during boot re-attach');

        // Prove the subscription actually landed in THIS worker's registry.
        $event = new PlaybackStarted('sess', 'user', 'item', 'dev', 0);
        foreach ($this->listenerRegistry->provider()->getListenersForEvent($event) as $listener) {
            $listener($event);
        }
        $this->assertSame(1, $plugin->fired, 'the dispatched event must reach the re-attached plugin');
    }

    /**
     * F1 CONSEQUENCE: `bootstrapEnabled()` is idempotent within a worker. A
     * plugin already wired in this process is skipped, so `onEnable()` runs
     * exactly once and its listener is subscribed exactly once (no double
     * dispatch). Mutation-verified: dropping the `entryInstances` guard re-runs
     * `onEnable()` and double-subscribes, so `onEnableCount`/`fired` become 2.
     */
    public function test_bootstrapEnabled_is_idempotent_within_a_worker(): void
    {
        $manifest = $this->manifest();
        $plugin = new FakeLifecyclePlugin();

        $this->expect($this->repository, 'listEnabled')
            ->twice()
            ->andReturn([$this->makeInstalled($manifest, enabled: true)]);
        // Resolved exactly ONCE across both passes — the second pass sees it
        // already wired and skips before touching the container.
        $this->expect($this->container, 'get')
            ->with(FakeLifecyclePlugin::class)
            ->once()
            ->andReturn($plugin);

        $loader = $this->makeLoader();
        $loader->bootstrapEnabled();
        $loader->bootstrapEnabled();

        $this->assertSame(1, $plugin->onEnableCount, 'onEnable() must run exactly once across repeated boot passes');

        $event = new PlaybackStarted('sess', 'user', 'item', 'dev', 0);
        foreach ($this->listenerRegistry->provider()->getListenersForEvent($event) as $listener) {
            $listener($event);
        }
        $this->assertSame(1, $plugin->fired, 'the handler must be subscribed exactly once');
    }

    /**
     * F1 CONSEQUENCE: one broken plugin must not stop the rest from coming
     * online at boot — a throwing wire is logged and the loop continues to the
     * next plugin. Mutation-verified: letting the exception bubble out of
     * `bootstrapEnabled()` leaves the good plugin unwired (`fired === 0`).
     */
    public function test_bootstrapEnabled_continues_past_a_failing_plugin(): void
    {
        $badManifest = Manifest::fromArray([
            'name' => 'phlix-plugin-bad',
            'version' => '1.0.0',
            'phlix_min_server_version' => '0.10.0',
            'type' => 'notifier',
            'entry' => \stdClass::class,
        ]);
        $goodManifest = $this->manifest();
        $good = new FakeLifecyclePlugin();

        $this->expect($this->repository, 'listEnabled')->once()->andReturn([
            $this->makeInstalled($badManifest, enabled: true),
            $this->makeInstalled($goodManifest, enabled: true),
        ]);
        $this->expect($this->container, 'get')->with(\stdClass::class)->andReturn(new \stdClass());
        $this->expect($this->container, 'get')->with(FakeLifecyclePlugin::class)->andReturn($good);

        $this->makeLoader()->bootstrapEnabled();

        $event = new PlaybackStarted('sess', 'user', 'item', 'dev', 0);
        foreach ($this->listenerRegistry->provider()->getListenersForEvent($event) as $listener) {
            $listener($event);
        }
        $this->assertSame(1, $good->fired, 'the good plugin must still be wired after the bad one threw');
    }

    public function test_enable_is_no_op_when_already_enabled_in_process(): void
    {
        $manifest = $this->manifest();
        $plugin = new FakeLifecyclePlugin();

        $this->expect($this->repository, 'findByName')->andReturn($this->makeInstalled($manifest));
        $this->expect($this->container, 'get')->andReturn($plugin);
        $this->expect($this->repository, 'setEnabled')->once()->with('phlix-plugin-fixture', true);

        $loader = $this->makeLoader();
        $loader->enable('phlix-plugin-fixture');
        $loader->enable('phlix-plugin-fixture'); // 2nd call should bail before re-subscribing.
        $this->assertSame(1, $plugin->onEnableCount);
    }

    public function test_disable_unsubscribes_all_previously_subscribed_listeners(): void
    {
        $manifest = $this->manifest();
        $plugin = new FakeLifecyclePlugin();

        $this->expect($this->repository, 'findByName')->andReturn($this->makeInstalled($manifest));
        $this->expect($this->container, 'get')->andReturn($plugin);
        $this->expect($this->repository, 'setEnabled')->with('phlix-plugin-fixture', true)->once();
        $this->expect($this->repository, 'setEnabled')->with('phlix-plugin-fixture', false)->once();

        $loader = $this->makeLoader();
        $loader->enable('phlix-plugin-fixture');
        $loader->disable('phlix-plugin-fixture');

        $event = new PlaybackStarted('sess', 'user', 'item', 'dev', 0);
        foreach ($this->listenerRegistry->provider()->getListenersForEvent($event) as $listener) {
            $listener($event);
        }
        $this->assertSame(0, $plugin->fired, 'Listener should not fire after disable().');
    }

    public function test_disable_calls_on_disable_on_plugin_entry_class(): void
    {
        $manifest = $this->manifest();
        $plugin = new FakeLifecyclePlugin();

        $this->expect($this->repository, 'findByName')->andReturn($this->makeInstalled($manifest));
        $this->expect($this->container, 'get')->andReturn($plugin);
        $this->expect($this->repository, 'setEnabled')->with('phlix-plugin-fixture', true)->once();
        $this->expect($this->repository, 'setEnabled')->with('phlix-plugin-fixture', false)->once();

        $loader = $this->makeLoader();
        $loader->enable('phlix-plugin-fixture');
        $loader->disable('phlix-plugin-fixture');

        $this->assertTrue($plugin->onDisableCalled);
    }

    public function test_uninstall_calls_disable_first_when_currently_enabled(): void
    {
        $manifest = $this->manifest();
        $plugin = new FakeLifecyclePlugin();

        $tempDir = sys_get_temp_dir() . '/phlix_uninst_' . uniqid('', true);
        mkdir($tempDir, 0775, true);

        $installed = $this->makeInstalled($manifest, enabled: true, directory: $tempDir);
        $this->expect($this->repository, 'findByName')->andReturn($installed);
        $this->expect($this->container, 'get')->andReturn($plugin);
        $this->expect($this->repository, 'setEnabled')->with('phlix-plugin-fixture', false)->once();
        $this->expect($this->repository, 'delete')->once()->with('phlix-plugin-fixture');

        $this->makeLoader()->uninstall('phlix-plugin-fixture');

        $this->assertDirectoryDoesNotExist($tempDir);
    }

    public function test_uninstall_removes_var_plugins_subdir_and_db_row(): void
    {
        $manifest = $this->manifest();
        $tempDir = sys_get_temp_dir() . '/phlix_uninst2_' . uniqid('', true);
        mkdir($tempDir . '/sub', 0775, true);
        file_put_contents($tempDir . '/sub/file.txt', 'x');

        $this->expect($this->repository, 'findByName')->andReturn($this->makeInstalled($manifest, directory: $tempDir));
        $this->expect($this->repository, 'delete')->once()->with('phlix-plugin-fixture');

        $this->makeLoader()->uninstall('phlix-plugin-fixture');

        $this->assertDirectoryDoesNotExist($tempDir);
    }

    public function test_uninstall_throws_when_plugin_not_found(): void
    {
        $this->expect($this->repository, 'findByName')
            ->andThrow(new PluginNotFoundException('missing'));

        $this->expectException(PluginNotFoundException::class);
        $this->makeLoader()->uninstall('phlix-plugin-missing');
    }

    public function test_listInstalled_returns_dtos_with_settings_hydrated(): void
    {
        $manifest = $this->manifest();
        $dto = new InstalledPlugin(
            id: 'id',
            manifest: $manifest,
            enabled: false,
            installedAt: new DateTimeImmutable(),
            settings: ['k' => 'v'],
            directory: $this->stagedDir,
        );
        $this->expect($this->repository, 'listAll')->andReturn([$dto]);

        $result = $this->makeLoader()->listInstalled();
        $this->assertSame([$dto], $result);
    }

    public function test_getEnabled_delegates_to_repository(): void
    {
        $this->expect($this->repository, 'listEnabled')->andReturn([]);
        $this->assertSame([], $this->makeLoader()->getEnabled());
    }

    public function test_bootstrapEnabled_enables_each_persisted_plugin(): void
    {
        $manifest = $this->manifest();
        $plugin = new FakeLifecyclePlugin();
        $installed = $this->makeInstalled($manifest, enabled: true);

        $this->expect($this->repository, 'listEnabled')->andReturn([$installed]);
        $this->expect($this->repository, 'findByName')->andReturn($installed);
        $this->expect($this->repository, 'setEnabled')->with('phlix-plugin-fixture', true);
        $this->expect($this->container, 'get')->andReturn($plugin);

        $this->makeLoader()->bootstrapEnabled();
        $this->assertTrue($plugin->onEnableCalled);
    }

    public function test_install_removes_directory_when_composer_fails(): void
    {
        $manifest = $this->manifest();
        $stagedDir = sys_get_temp_dir() . '/phlix_loader_failure_' . uniqid('', true);
        mkdir($stagedDir, 0775, true);

        $this->expect($this->installer, 'installFromDirectory')->andReturn([$manifest, $stagedDir]);
        $this->expect($this->verifier, 'verify')->andReturn(SignatureVerifier::RESULT_VALID);
        $this->expect($this->composer, 'install')->andThrow(new PluginInstallException('boom'));
        $this->repository->shouldNotReceive('upsert');

        try {
            $this->makeLoader()->installFromDirectory('/x');
            $this->fail('Expected PluginInstallException');
        } catch (PluginInstallException $e) {
            $this->assertSame('boom', $e->getMessage());
        }

        $this->assertDirectoryDoesNotExist($stagedDir);
    }

    /**
     * NOTE: this asserts the row is REPLACED, not what it is replaced WITH.
     *
     * That is precisely why the state-destroying update went unnoticed for so
     * long: `insert()` was asserted `->once()` with no argument matcher, so a
     * call that wiped every stored setting and disabled the plugin satisfied it
     * exactly as well as a correct one. The consequence assertions live in
     * test_updating_an_installed_plugin_preserves_* above; this one is kept
     * for the replace-in-place contract — since phlix-server-plugins-026 a
     * single upsert (no delete leg) is the whole write.
     */
    public function test_install_replaces_existing_db_row(): void
    {
        $manifest = $this->manifest();

        $this->expect($this->installer, 'installFromDirectory')->andReturn([$manifest, $this->stagedDir]);
        $this->expect($this->verifier, 'verify')->andReturn(SignatureVerifier::RESULT_VALID);
        $this->expect($this->composer, 'install')->once();
        $this->expect($this->repository, 'findByName')->andReturn($this->makeInstalled($manifest));
        // phlix-server-plugins-026: the DELETE leg is gone entirely — the
        // crash window between it and the INSERT used to lose the row. The
        // upsert carries the existing id so the row is replaced in place.
        $this->repository->shouldNotReceive('delete');
        $this->expect($this->repository, 'upsert')
            ->once()
            ->with(Mockery::any(), Mockery::any(), Mockery::any(), 'id');

        $this->makeLoader()->installFromDirectory('/x');
    }

    public function test_install_validationErrors_attached_to_exception(): void
    {
        $this->expect($this->installer, 'installFromDirectory')
            ->andThrow(new PluginInstallException('bad', [new \Phlix\Shared\Plugin\ManifestValidationError('x', 'y', 'z')]));

        try {
            $this->makeLoader()->installFromDirectory('/x');
            $this->fail('Expected exception');
        } catch (PluginInstallException $e) {
            $this->assertCount(1, $e->validationErrors());
        }
    }

    public function test_enable_throws_when_entry_class_does_not_exist(): void
    {
        $manifest = Manifest::fromArray([
            'name' => 'phlix-plugin-noexist',
            'version' => '1.0.0',
            'phlix_min_server_version' => '0.10.0',
            'type' => 'notifier',
            'entry' => 'Phlix\\Definitely\\Not\\Real\\Plugin',
        ]);

        $this->expect($this->repository, 'findByName')->andReturn($this->makeInstalled($manifest));

        $this->expectException(PluginEnableException::class);
        $this->expectExceptionMessage('does not exist');

        $this->makeLoader()->enable('phlix-plugin-noexist');
    }

    public function test_enable_throws_when_container_throws(): void
    {
        $manifest = $this->manifest();

        $this->expect($this->repository, 'findByName')->andReturn($this->makeInstalled($manifest));
        $this->expect($this->container, 'get')->andThrow(new \RuntimeException('cannot resolve'));

        $this->expectException(PluginEnableException::class);
        $this->expectExceptionMessage('could not be resolved');

        $this->makeLoader()->enable('phlix-plugin-fixture');
    }

    public function test_enable_throws_when_onEnable_throws(): void
    {
        $manifest = $this->manifest();
        $plugin = new ThrowingOnEnablePlugin();

        $this->expect($this->repository, 'findByName')->andReturn($this->makeInstalled($manifest));
        $this->expect($this->container, 'get')->andReturn($plugin);

        $this->expectException(PluginEnableException::class);
        $this->expectExceptionMessage('onEnable() threw');

        $this->makeLoader()->enable('phlix-plugin-fixture');
    }

    /**
     * A test installed plugin carrying a specific entry class and settings map.
     */
    private function installedWith(string $name, string $entry, array $settings): InstalledPlugin
    {
        return new InstalledPlugin(
            id: 'id',
            manifest: Manifest::fromArray([
                'name' => $name,
                'version' => '1.0.0',
                'phlix_min_server_version' => '0.10.0',
                'type' => 'metadata-provider',
                'entry' => $entry,
                'events' => [],
            ]),
            enabled: false,
            installedAt: new DateTimeImmutable(),
            settings: $settings,
            directory: $this->stagedDir,
        );
    }

    public function test_enable_delivers_settings_via_configurable_interface_before_onEnable(): void
    {
        $plugin = new ConfigurableFakePlugin();
        $settings = ['api_key' => 'secret123', 'enabled' => true];

        $this->expect($this->repository, 'findByName')
            ->andReturn($this->installedWith('phlix-plugin-cfg', ConfigurableFakePlugin::class, $settings));
        $this->expect($this->container, 'get')->with(ConfigurableFakePlugin::class)->andReturn($plugin);
        $this->expect($this->repository, 'setEnabled')->once()->with('phlix-plugin-cfg', true);

        $this->makeLoader()->enable('phlix-plugin-cfg');

        $this->assertSame($settings, $plugin->configuredWith, 'configure() must receive the persisted settings');
        $this->assertTrue($plugin->configuredBeforeOnEnable, 'configure() must run BEFORE onEnable()');
        $this->assertTrue($plugin->onEnableCalled);
    }

    public function test_enable_delivers_settings_via_duck_typed_configure_method(): void
    {
        $plugin = new DuckConfigureFakePlugin();
        $settings = ['token' => 'abc'];

        $this->expect($this->repository, 'findByName')
            ->andReturn($this->installedWith('phlix-plugin-duck', DuckConfigureFakePlugin::class, $settings));
        $this->expect($this->container, 'get')->andReturn($plugin);
        $this->expect($this->repository, 'setEnabled')->once();

        $this->makeLoader()->enable('phlix-plugin-duck');

        $this->assertSame($settings, $plugin->configuredWith);
        $this->assertTrue($plugin->onEnableCalled);
    }

    public function test_enable_does_not_call_no_arg_configure_method(): void
    {
        $plugin = new NoArgConfigureFakePlugin();

        $this->expect($this->repository, 'findByName')
            ->andReturn($this->installedWith('phlix-plugin-noarg', NoArgConfigureFakePlugin::class, ['x' => 1]));
        $this->expect($this->container, 'get')->andReturn($plugin);
        $this->expect($this->repository, 'setEnabled')->once();

        $this->makeLoader()->enable('phlix-plugin-noarg');

        $this->assertFalse($plugin->configureCalled, 'a no-arg configure() is not the settings hook and must not be called');
        $this->assertTrue($plugin->onEnableCalled);
    }

    public function test_enable_throws_when_configure_throws(): void
    {
        $plugin = new ThrowingConfigureFakePlugin();

        $this->expect($this->repository, 'findByName')
            ->andReturn($this->installedWith('phlix-plugin-badcfg', ThrowingConfigureFakePlugin::class, ['k' => 'v']));
        $this->expect($this->container, 'get')->andReturn($plugin);
        $this->repository->shouldNotReceive('setEnabled');

        $this->expectException(PluginEnableException::class);
        $this->expectExceptionMessage('configure() threw');

        $this->makeLoader()->enable('phlix-plugin-badcfg');
    }

    public function test_enable_builds_legacy_settings_constructor_plugin_via_factory_fallback(): void
    {
        $settings = ['api_key' => 'k', 'username' => 'u'];
        $built = null;

        /** @var ContainerInterface&FactoryInterface&MockInterface $container */
        $container = Mockery::mock(ContainerInterface::class, FactoryInterface::class);
        // Autowiring the array-settings constructor fails, exactly as PHP-DI does.
        // S128: Mockery::shouldReceive() is declared ExpectationInterface|
        // HigherOrderMessage, and ->with()/->andThrow() live only on the concrete
        // Expectation arm. assert() satisfies PHPStan and Psalm alike and keeps the
        // runtime check, so a future Mockery that returns something else fails loudly
        // at the arm instead of silently retyping the call site.
        $expectsGet = $container->shouldReceive('get');
        assert($expectsGet instanceof \Mockery\Expectation);
        $expectsGet
            ->with(SettingsCtorFakePlugin::class)
            ->andThrow(new \RuntimeException('Parameter $settings has no value defined or guessable'));
        // The fallback binds the persisted settings to the `settings` parameter.
        // See above — narrow the shouldReceive() union at the arm.
        $expectsMake = $container->shouldReceive('make');
        assert($expectsMake instanceof \Mockery\Expectation);
        $expectsMake
            ->with(SettingsCtorFakePlugin::class, ['settings' => $settings])
            ->andReturnUsing(function (string $cls, array $params) use (&$built): object {
                $built = new SettingsCtorFakePlugin($params['settings']);
                return $built;
            });

        $this->expect($this->repository, 'findByName')
            ->andReturn($this->installedWith('phlix-plugin-legacy', SettingsCtorFakePlugin::class, $settings));
        $this->expect($this->repository, 'setEnabled')->once()->with('phlix-plugin-legacy', true);

        $loader = new PluginLoader(
            $this->installer,
            $this->composer,
            $this->verifier,
            $this->repository,
            $this->listenerRegistry,
            $container,
            $this->auditLogger,
            $this->logger,
        );
        $loader->enable('phlix-plugin-legacy');

        $this->assertInstanceOf(SettingsCtorFakePlugin::class, $built);
        $this->assertSame($settings, $built->ctorSettings, 'settings must be injected via the constructor fallback');
        $this->assertTrue($built->onEnableCalled);
    }

    public function test_enable_surfaces_resolution_error_when_fallback_does_not_apply(): void
    {
        // A scalar-first constructor (like opensubtitles' `string $apiKey`) cannot
        // be filled by the array fallback → the clean resolution error is surfaced.
        /** @var ContainerInterface&FactoryInterface&MockInterface $container */
        $container = Mockery::mock(ContainerInterface::class, FactoryInterface::class);
        // See above — narrow the shouldReceive() union at the arm.
        $expectsFail = $container->shouldReceive('get');
        assert($expectsFail instanceof \Mockery\Expectation);
        $expectsFail
            ->andThrow(new \RuntimeException('Parameter $apiKey has no value defined or guessable'));
        $container->shouldNotReceive('make');

        $this->expect($this->repository, 'findByName')
            ->andReturn($this->installedWith('phlix-plugin-scalar', ScalarCtorFakePlugin::class, ['api_key' => 'k']));

        $loader = new PluginLoader(
            $this->installer,
            $this->composer,
            $this->verifier,
            $this->repository,
            $this->listenerRegistry,
            $container,
            $this->auditLogger,
            $this->logger,
        );

        $this->expectException(PluginEnableException::class);
        $this->expectExceptionMessage('could not be resolved');

        $loader->enable('phlix-plugin-scalar');
    }

    public function test_enable_throws_when_manifest_alias_unknown(): void
    {
        $manifest = Manifest::fromArray([
            'name' => 'phlix-plugin-badalias',
            'version' => '1.0.0',
            'phlix_min_server_version' => '0.10.0',
            'type' => 'notifier',
            'entry' => FakeLifecyclePlugin::class,
            'events' => ['phlix.not.a.real.event'],
        ]);

        $this->expect($this->repository, 'findByName')->andReturn($this->makeInstalled($manifest));
        $this->expect($this->container, 'get')->andReturn(new FakeLifecyclePlugin());

        $this->expectException(PluginEnableException::class);
        $this->expectExceptionMessage('unknown event alias');

        $this->makeLoader()->enable('phlix-plugin-badalias');
    }

    public function test_enable_throws_when_subscribed_method_missing(): void
    {
        $manifest = $this->manifest();
        $plugin = new MissingMethodPlugin();

        $this->expect($this->repository, 'findByName')->andReturn($this->makeInstalled($manifest));
        $this->expect($this->container, 'get')->andReturn($plugin);

        $this->expectException(PluginEnableException::class);
        $this->expectExceptionMessage('the entry class does not implement it');

        $this->makeLoader()->enable('phlix-plugin-fixture');
    }

    public function test_enable_accepts_closure_handler(): void
    {
        $manifest = $this->manifest();
        $plugin = new ClosureHandlerPlugin();

        $this->expect($this->repository, 'findByName')->andReturn($this->makeInstalled($manifest));
        $this->expect($this->container, 'get')->andReturn($plugin);
        $this->expect($this->repository, 'setEnabled')->once();

        $this->makeLoader()->enable('phlix-plugin-fixture');
        // A closure handler is a valid subscription target; the plugin exposes it.
        $this->assertNotEmpty($plugin->subscribedEvents());
    }

    public function test_enable_throws_when_subscribed_handler_is_garbage(): void
    {
        $manifest = $this->manifest();
        $plugin = new GarbageHandlerPlugin();

        $this->expect($this->repository, 'findByName')->andReturn($this->makeInstalled($manifest));
        $this->expect($this->container, 'get')->andReturn($plugin);

        $this->expectException(PluginEnableException::class);
        $this->expectExceptionMessage('must be a method name or callable');

        $this->makeLoader()->enable('phlix-plugin-fixture');
    }

    public function test_disable_continues_when_onDisable_throws(): void
    {
        $manifest = $this->manifest();
        $plugin = new ThrowingOnDisablePlugin();

        $this->expect($this->repository, 'findByName')->andReturn($this->makeInstalled($manifest));
        $this->expect($this->container, 'get')->andReturn($plugin);
        $this->expect($this->repository, 'setEnabled')->with('phlix-plugin-fixture', true)->once();
        $this->expect($this->repository, 'setEnabled')->with('phlix-plugin-fixture', false)->once();

        $this->expect($this->logger, 'warning')->atLeast()->once();

        $loader = $this->makeLoader();
        $loader->enable('phlix-plugin-fixture');
        $loader->disable('phlix-plugin-fixture');
    }

    public function test_install_hydrates_default_settings_from_manifest(): void
    {
        $manifest = Manifest::fromArray([
            'name' => 'phlix-plugin-defaults',
            'version' => '1.0.0',
            'phlix_min_server_version' => '0.10.0',
            'type' => 'notifier',
            'entry' => FakeLifecyclePlugin::class,
            'settings' => [
                'retries' => ['type' => 'int', 'required' => false, 'default' => 5],
                'host' => ['type' => 'string', 'required' => true],
            ],
        ]);

        $this->expect($this->installer, 'installFromDirectory')->andReturn([$manifest, $this->stagedDir]);
        $this->expect($this->verifier, 'verify')->andReturn(SignatureVerifier::RESULT_VALID);
        $this->expect($this->composer, 'install')->once();
        $this->expect($this->repository, 'findByName')->andThrow(new PluginNotFoundException('no row'));
        // `host` is required: true with NO default — it is materialised as a
        // `null` slot (Option (b) null-fill), NOT dropped. `required` is
        // advisory metadata for the settings UI, not a load-time rejection.
        $this->expect($this->repository, 'upsert')
            ->once()
            ->with(Mockery::any(), false, ['retries' => 5, 'host' => null], null);

        $this->makeLoader()->installFromDirectory('/x');
    }

    public function test_install_null_fills_every_declared_setting_without_a_default(): void
    {
        // Covers all three slot shapes:
        //  - `with_default`    : keeps its declared default.
        //  - `required_no_def` : required:true but no default → null slot (a slot still exists).
        //  - `optional_no_def` : non-required, no default → null slot.
        $manifest = Manifest::fromArray([
            'name' => 'phlix-plugin-nullfill',
            'version' => '1.0.0',
            'phlix_min_server_version' => '0.10.0',
            'type' => 'notifier',
            'entry' => FakeLifecyclePlugin::class,
            'settings' => [
                'with_default'    => ['type' => 'string', 'required' => false, 'default' => 'keep-me'],
                'required_no_def' => ['type' => 'string', 'required' => true],
                'optional_no_def' => ['type' => 'int', 'required' => false],
            ],
        ]);

        $this->expect($this->installer, 'installFromDirectory')->andReturn([$manifest, $this->stagedDir]);
        $this->expect($this->verifier, 'verify')->andReturn(SignatureVerifier::RESULT_VALID);
        $this->expect($this->composer, 'install')->once();
        $this->expect($this->repository, 'findByName')->andThrow(new PluginNotFoundException('no row'));

        $captured = null;
        $this->expect($this->repository, 'upsert')
            ->once()
            ->with(
                Mockery::any(),
                false,
                Mockery::on(function ($defaults) use (&$captured): bool {
                    $captured = $defaults;
                    return is_array($defaults);
                }),
                null,
            );

        $this->makeLoader()->installFromDirectory('/x');

        // Every declared key has a slot (key-set === manifest key-set).
        self::assertSame(
            ['with_default', 'required_no_def', 'optional_no_def'],
            array_keys((array) $captured),
        );
        self::assertSame('keep-me', $captured['with_default']);
        // Required-but-defaultless and optional-but-defaultless both null-fill.
        self::assertArrayHasKey('required_no_def', (array) $captured);
        self::assertNull($captured['required_no_def']);
        self::assertArrayHasKey('optional_no_def', (array) $captured);
        self::assertNull($captured['optional_no_def']);
    }

    public function test_install_materialises_typeless_declared_settings(): void
    {
        // w24L2-R2 unconvicted-leg pin (REVIEW-w24L2server.md Major):
        // phlix-shared v0.54.0 narrowed the typed `$settings` view to
        // descriptors carrying a string `type`, silently dropping typeless
        // declarations from it. defaultSettings() must therefore read
        // through SettingsMasker::declaredSettings() — the AGENTS.md
        // key-set contract ("the materialised array's key-set is always
        // identical to the manifest's declared key-set") holds for
        // typeless declarations too, or their keys vanish from the
        // install-time settings array. Mutation-verified: stripping the
        // adapter call back to the raw typed view fails THIS test only
        // (the typeless keys disappear from the materialised key-set).
        $manifest = Manifest::fromArray([
            'name' => 'phlix-plugin-typeless',
            'version' => '1.0.0',
            'phlix_min_server_version' => '0.10.0',
            'type' => 'notifier',
            'entry' => FakeLifecyclePlugin::class,
            'settings' => [
                'retries' => ['type' => 'int', 'default' => 5],
                'note'    => ['label' => 'Note'],   // no 'type' — typed view drops it
                'apiKey'  => ['secret' => true],    // no 'type' — secret flag lives raw
            ],
        ]);

        $this->expect($this->installer, 'installFromDirectory')->andReturn([$manifest, $this->stagedDir]);
        $this->expect($this->verifier, 'verify')->andReturn(SignatureVerifier::RESULT_VALID);
        $this->expect($this->composer, 'install')->once();
        $this->expect($this->repository, 'findByName')->andThrow(new PluginNotFoundException('no row'));

        $captured = null;
        $this->expect($this->repository, 'upsert')
            ->once()
            ->with(
                Mockery::any(),
                false,
                Mockery::on(function ($defaults) use (&$captured): bool {
                    $captured = $defaults;
                    return is_array($defaults);
                }),
                null,
            );

        $this->makeLoader()->installFromDirectory('/x');

        // Declared key-set parity INCLUDES typeless keys, in manifest order.
        self::assertSame(
            ['retries', 'note', 'apiKey'],
            array_keys((array) $captured),
        );
        self::assertSame(5, $captured['retries']);
        self::assertArrayHasKey('note', (array) $captured);
        self::assertNull($captured['note']);
        // The typeless SECRET key gets its slot too: a plugin may hold a
        // credential the operator has not filled in yet — hiding the key
        // from the materialised set would also hide it from the settings UI.
        self::assertArrayHasKey('apiKey', (array) $captured);
        self::assertNull($captured['apiKey']);
    }

    public function test_bootstrapEnabled_logs_errors_for_broken_plugins_and_continues(): void
    {
        $manifest = $this->manifest();
        $installed = $this->makeInstalled($manifest, enabled: true);
        $this->expect($this->repository, 'listEnabled')->andReturn([$installed]);
        $this->expect($this->repository, 'findByName')->andReturn($installed);
        $this->expect($this->container, 'get')->andThrow(new \RuntimeException('boom'));

        $this->expect($this->logger, 'error')
            ->atLeast()->once()
            ->with(Mockery::on(fn ($m) => str_contains($m, 'failed to bootstrap')), Mockery::any());

        $this->makeLoader()->bootstrapEnabled();
    }

    /**
     * phlix-server-plugins-011: every operator-visible lifecycle mutation
     * (install/update, enable, disable, uninstall) must log the loud restart
     * caveat, because the 13 peer residents keep their loaded classes until a
     * restart no matter how well the fleet stamp converges their wiring.
     * Mutation-verified: deleting any one notice() call drops the count to 3.
     */
    public function test_every_lifecycle_mutation_logs_the_restart_notice(): void
    {
        $manifest = $this->manifest();
        $plugin = new FakeLifecyclePlugin();
        $tempDir = sys_get_temp_dir() . '/phlix_notice_' . uniqid('', true);
        mkdir($tempDir, 0775, true);

        $this->expect($this->logger, 'notice')
            ->times(4)
            ->with(
                Mockery::on(fn ($m) => is_string($m) && str_contains($m, 'restart required for full effect')),
                Mockery::any(),
            );

        $this->expect($this->installer, 'installFromDirectory')
            ->once()
            ->with('/src')
            ->andReturn([$manifest, $this->stagedDir]);
        $this->expect($this->verifier, 'verify')->andReturn(SignatureVerifier::RESULT_UNSIGNED);
        $this->expect($this->composer, 'install')->once();
        // Install leg: brand-new row, so the single nullable lookup throws.
        // Declared FIRST so Mockery serves this expectation to the install's
        // findByName() call; the return stub below serves the enable/disable/
        // uninstall legs.
        $this->expect($this->repository, 'findByName')
            ->once()
            ->andThrow(new PluginNotFoundException('brand-new install: no row'));
        $this->expect($this->repository, 'upsert')->once();
        // The uninstall leg reads the row back disabled so it does not re-run
        // the disable path (the enable/disable legs above already did).
        $this->expect($this->repository, 'findByName')
            ->andReturn($this->makeInstalled($manifest, enabled: false, directory: $tempDir));
        $this->expect($this->container, 'get')->andReturn($plugin);
        $this->expect($this->repository, 'setEnabled')->with('phlix-plugin-fixture', true)->once();
        $this->expect($this->repository, 'setEnabled')->with('phlix-plugin-fixture', false)->once();
        $this->expect($this->repository, 'delete')->once()->with('phlix-plugin-fixture');

        $loader = $this->makeLoader();
        $loader->installFromDirectory('/src');
        $loader->enable('phlix-plugin-fixture');
        $loader->disable('phlix-plugin-fixture');
        $loader->uninstall('phlix-plugin-fixture');

        $this->assertDirectoryDoesNotExist($tempDir);
    }

    /**
     * phlix-server-plugins-011: when the fleet stamp shows a plugin the peer
     * worker still has wired, reconcileWorkerWiring() detaches it locally —
     * WITHOUT persisting or auditing (those belong to the acting worker's
     * enable/disable; a peer re-doing them would fire 13 extra audit rows per
     * mutation). Mutation-verified: dropping the setEnabled shouldNotReceive
     * gate is inert, but letting reconcile call enable()/disable()'s
     * persistence arms throws on the strict mock's argument mismatch.
     */
    public function test_reconcile_worker_wiring_detaches_a_stale_plugin_without_persisting_or_auditing(): void
    {
        $manifest = $this->manifest();
        $plugin = new FakeLifecyclePlugin();

        $this->expect($this->repository, 'findByName')->andReturn($this->makeInstalled($manifest));
        $this->expect($this->container, 'get')->andReturn($plugin);
        $this->expect($this->repository, 'setEnabled')->with('phlix-plugin-fixture', true)->once();

        $loader = $this->makeLoader();
        $loader->enable('phlix-plugin-fixture');

        // Durable state now says disabled (a peer ran disable()).
        $this->expect($this->repository, 'stampRows')
            ->once()
            ->andReturn([['name' => 'phlix-plugin-fixture', 'enabled' => false, 'version' => '1.0.0']]);
        $this->auditLogger->shouldNotReceive('logPluginAction');

        $counts = $loader->reconcileWorkerWiring();

        $this->assertSame(['wired' => 0, 'unwired' => 1], $counts);
        $this->assertTrue($plugin->onDisableCalled, 'the host contract onDisable() must run on peer detach');

        $event = new PlaybackStarted('sess', 'user', 'item', 'dev', 0);
        foreach ($this->listenerRegistry->provider()->getListenersForEvent($event) as $listener) {
            $listener($event);
        }
        $this->assertSame(0, $plugin->fired, 'the stale listener must be gone from this worker');
    }

    /**
     * phlix-server-plugins-011: symmetric arm — a plugin a peer ENABLED gets
     * wired into this worker on the next stamp (onEnable() + subscriptions),
     * again with zero persistence or audit. Mutation-verified: removing the
     * wire() leg leaves wired===0 and fired===0; adding setEnabled/audit to
     * the peer path trips the shouldNotReceive gates.
     */
    public function test_reconcile_worker_wiring_wires_a_peer_enabled_plugin_without_persisting_or_auditing(): void
    {
        $manifest = $this->manifest();
        $plugin = new FakeLifecyclePlugin();

        $this->expect($this->repository, 'stampRows')
            ->once()
            ->andReturn([['name' => 'phlix-plugin-fixture', 'enabled' => true, 'version' => '1.0.0']]);
        $this->expect($this->repository, 'findByName')
            ->once()
            ->andReturn($this->makeInstalled($manifest, enabled: true));
        $this->expect($this->container, 'get')->with(FakeLifecyclePlugin::class)->andReturn($plugin);
        $this->repository->shouldNotReceive('setEnabled');
        $this->auditLogger->shouldNotReceive('logPluginAction');

        $counts = $this->makeLoader()->reconcileWorkerWiring();

        $this->assertSame(['wired' => 1, 'unwired' => 0], $counts);
        $this->assertTrue($plugin->onEnableCalled, 'the host contract onEnable() must run on peer attach');

        $event = new PlaybackStarted('sess', 'user', 'item', 'dev', 0);
        foreach ($this->listenerRegistry->provider()->getListenersForEvent($event) as $listener) {
            $listener($event);
        }
        $this->assertSame(1, $plugin->fired, 'the newly enabled plugin must receive events in this worker');
    }

    /**
     * phlix-server-plugins-011 register-before-release: when THIS worker holds
     * live wiring for a plugin, an over-install must put the new tree's
     * autoloader on the chain BEFORE the durable row flips. The pin asserts
     * INSIDE the upsert arm: move the finalizeInstall loadPluginAutoloader
     * call below the upsert (the half-swap window) and the marker class is
     * still undefined at flip time — this test reddens (mutation-proven).
     */
    public function test_an_update_install_on_a_wired_loader_registers_the_new_tree_before_the_row_flips(): void
    {
        $manifest = $this->manifest();
        $plugin = new FakeLifecyclePlugin();
        $markerClass = 'PhlixPlugins20MarkerRegisterBeforeRelease';

        $this->expect($this->installer, 'installFromDirectory')
            ->twice()
            ->with('/src')
            ->andReturn([$manifest, $this->stagedDir]);
        $this->expect($this->verifier, 'verify')
            ->twice()
            ->andReturn(SignatureVerifier::RESULT_UNSIGNED);
        $this->expect($this->composer, 'install')
            ->twice()
            ->with($this->stagedDir);
        // First install is brand-new (lookup throws = no prior row); the
        // enable leg and the update leg get the hydrated row back. Declaring
        // the throwing expectation first routes the install's call to it.
        $this->expect($this->repository, 'findByName')
            ->once()
            ->andThrow(new PluginNotFoundException('brand-new install: no row'));
        $this->expect($this->repository, 'findByName')
            ->andReturn($this->makeInstalled($manifest, enabled: true));
        $this->expect($this->container, 'get')
            ->with(FakeLifecyclePlugin::class)
            ->andReturn($plugin);
        $this->expect($this->repository, 'setEnabled')
            ->once()
            ->with('phlix-plugin-fixture', true);
        $this->expect($this->repository, 'upsert')
            ->once()
            ->with(Mockery::on(fn (Manifest $m): bool => $m === $manifest), false, [], null);

        $loader = $this->makeLoader();
        $loader->installFromDirectory('/src');
        $loader->enable('phlix-plugin-fixture');

        // The "new tree": a composer-regenerated autoload.php minted only
        // now — nothing required it during the first install or enable.
        mkdir($this->stagedDir . '/vendor', 0775, true);
        $autoload = "<?php\n"
            . "class {$markerClass}\n{\n}\n"
            . "spl_autoload_register(static function (string \$class): void {\n});\n";
        file_put_contents($this->stagedDir . '/vendor/autoload.php', $autoload);

        $newTreeLiveAtFlip = null;
        $this->expect($this->repository, 'upsert')
            ->once()
            ->with(Mockery::any(), true, [], 'id')
            ->andReturnUsing(
                function (
                    Manifest $m,
                    bool $enabled,
                    array $settings,
                    ?string $id
                ) use (
                    $markerClass,
                    &$newTreeLiveAtFlip
                ): string {
                    $newTreeLiveAtFlip = class_exists($markerClass, true);

                    return $id ?? 'id';
                },
            );

        $loader->installFromDirectory('/src');

        $this->assertTrue(
            (bool) $newTreeLiveAtFlip,
            'the new tree must already be registered when the durable row flips',
        );

        // Converge the spl chain back: disable() runs the process-local
        // teardown, including detaching the captured marker autoloader.
        $this->expect($this->repository, 'setEnabled')
            ->once()
            ->with('phlix-plugin-fixture', false);
        $loader->disable('phlix-plugin-fixture');
    }

    /**
     * phlix-server-plugins-003/036 REPAIR: the three local-source gate tests
     * below existed in this file already, but they had been appended INSIDE
     * the GarbageHandlerPlugin fixture class beneath the real class close —
     * dead code that PHPUnit could never list or run (the file tail anchor
     * made lane additions land there silently). They are restored verbatim in
     * the test class proper, where they execute as first-class gates.
     */
    public function test_install_catalog_sourced_refuses_local_source_even_when_pinned(): void
    {
        $this->installer->shouldNotReceive('install');
        $this->composer->shouldNotReceive('install');

        $this->expectException(PluginInstallException::class);
        $this->expectExceptionMessage('local file sources are never allowed');

        $this->makeLoader()->install('file:///tmp/evil.tar.gz', str_repeat('a', 64), null, true);
    }

    public function test_install_local_source_outside_configured_roots_is_refused(): void
    {
        $other = sys_get_temp_dir() . '/phlix_loader_roots_' . uniqid('', true);
        mkdir($other, 0700, true);

        try {
            HttpInstaller::setLocalSourcesRoots([$other]);

            $this->installer->shouldNotReceive('install');
            $this->composer->shouldNotReceive('install');

            $this->expectException(PluginInstallException::class);
            $this->expectExceptionMessage('outside the configured local plugin source roots');

            $this->makeLoader()->install('file:///tmp/evil.tar.gz', str_repeat('a', 64));
        } finally {
            HttpInstaller::setLocalSourcesRoots(null);
            @rmdir($other);
        }
    }

    public function test_install_local_source_inside_configured_roots_still_installs(): void
    {
        $root = sys_get_temp_dir() . '/phlix_loader_inside_' . uniqid('', true);
        mkdir($root, 0700, true);
        $file = $root . '/plugin.tar.gz';
        touch($file);

        try {
            HttpInstaller::setLocalSourcesRoots([$root]);

            $manifest = $this->manifest();
            $this->expect($this->installer, 'install')
                ->once()
                ->with('file://' . $file, null, null, false)
                ->andReturn([$manifest, $this->stagedDir]);
            $this->expect($this->verifier, 'verify')->andReturn(SignatureVerifier::RESULT_VALID);
            $this->expect($this->composer, 'install')->once();
            $this->expect($this->repository, 'findByName')->andThrow(new PluginNotFoundException('no row'));
            $this->expect($this->repository, 'upsert')
                ->once()
                ->with(Mockery::on(fn ($m) => $m === $manifest), false, [], null);

            $returned = $this->makeLoader()->install('file://' . $file);
            $this->assertSame($manifest, $returned);
        } finally {
            HttpInstaller::setLocalSourcesRoots(null);
            @unlink($file);
            @rmdir($root);
        }
    }

    /**
     * phlix-server-plugins-047: pins the DirectoryOwnership::matchToParent()
     * miss INSIDE the install path as a warn-and-CONTINUE policy — a soft
     * ownership miss must not fail a good install ("Best-effort — a soft
     * ownership miss must not fail a good install"). The miss is forced
     * deterministically with a directory that does not exist, so the pin
     * never depends on who runs the suite: root CI normalises real trees, an
     * unprivileged dev box cannot chown out of /tmp at all.
     * Mutating the warn arm into a throw reddens this test.
     */
    public function test_install_warns_and_continues_when_ownership_cannot_be_normalized(): void
    {
        $manifest = $this->manifest();
        $missing = $this->stagedDir . '/never-created';

        $this->expect($this->installer, 'installFromDirectory')->andReturn([$manifest, $missing]);
        $this->expect($this->verifier, 'verify')->andReturn(SignatureVerifier::RESULT_VALID);
        $this->expect($this->composer, 'install')->once()->with($missing);
        $this->expect($this->repository, 'findByName')->andThrow(new PluginNotFoundException('no row'));
        $this->expect($this->repository, 'upsert')
            ->once()
            ->with(Mockery::on(fn ($m) => $m === $manifest), false, [], null);

        $this->expect($this->logger, 'warning')
            ->atLeast()->once()
            ->with(
                Mockery::on(fn ($m) => is_string($m) && str_contains($m, 'ownership could not be normalized')),
                Mockery::on(fn ($c) => is_array($c) && ($c['directory'] ?? null) === $missing),
            );
        $this->expect($this->logger, 'info')->withAnyArgs();

        $returned = $this->makeLoader()->installFromDirectory('/x');
        $this->assertSame($manifest, $returned);
    }

    /**
     * phlix-server-plugins-047: the other half of the warn-vs-fail policy —
     * when ownership DOES match the parent (a tree under a freshly created
     * dir sharing its uid+gid: the normal in-worker install shape, and
     * deterministic for root or unprivileged user alike) the install stays
     * SILENT about ownership. An inverted guard or an unconditional warning
     * reddens this pin.
     */
    public function test_install_is_silent_about_ownership_when_it_matches_parent(): void
    {
        $parent = sys_get_temp_dir() . '/phlix_loader_owner_' . uniqid('', true);
        $staged = $parent . '/plugin';
        mkdir($staged, 0775, true);

        $ownershipNotices = [];
        $this->expect($this->logger, 'warning')
            ->zeroOrMoreTimes()
            ->withArgs(function ($message) use (&$ownershipNotices): bool {
                if (is_string($message) && str_contains($message, 'ownership could not be normalized')) {
                    $ownershipNotices[] = $message;
                }

                return true;
            });

        try {
            $manifest = $this->manifest();
            $this->expect($this->installer, 'installFromDirectory')->andReturn([$manifest, $staged]);
            $this->expect($this->verifier, 'verify')->andReturn(SignatureVerifier::RESULT_VALID);
            $this->expect($this->composer, 'install')->once()->with($staged);
            $this->expect($this->repository, 'findByName')->andThrow(new PluginNotFoundException('no row'));
            $this->expect($this->repository, 'upsert')
                ->once()
                ->with(Mockery::on(fn ($m) => $m === $manifest), false, [], null);

            $returned = $this->makeLoader()->installFromDirectory('/x');
            $this->assertSame($manifest, $returned);
            $this->assertSame([], $ownershipNotices);
        } finally {
            @rmdir($staged);
            @rmdir($parent);
        }
    }

    /**
     * Dataset for the three HARD-FAIL arms that sit beside the ownership warn
     * arm, making the warn-vs-fail classification explicit in one place:
     * integrity, version and composer failures stop the install AND clean the
     * staged tree via RecursiveDelete; ownership misses degrade to a warning.
     *
     * @return array<string, array{0: string, 1: string}>
     */
    public static function hardFailArmsProvider(): array
    {
        return [
            'unsupported_server_version' => ['unsupported_server_version', 'requires Phlix >= 99.99.0'],
            'signature_invalid' => ['signature_invalid', 'signature did not verify'],
            'composer_failure' => ['composer_failure', 'boom'],
        ];
    }

    /**
     * phlix-server-plugins-047: every hard-fail arm must throw AND remove the
     * staged directory. The composer arm already pinned its cleanup; the
     * version and signature arms removed the tree without any test asserting
     * it — dropping the delete from either arm (throw kept, cleanup lost)
     * leaves a half-installed plugin tree on disk, which these rows redden on.
     */
    #[DataProvider('hardFailArmsProvider')]
    public function test_install_hard_fails_and_removes_the_staged_directory(string $arm, string $messageFragment): void
    {
        $manifest = $arm === 'unsupported_server_version'
            ? Manifest::fromArray([
                'name' => 'phlix-plugin-future',
                'version' => '1.0.0',
                'phlix_min_server_version' => '99.99.0',
                'type' => 'notifier',
                'entry' => FakeLifecyclePlugin::class,
            ])
            : $this->manifest();

        $stagedDir = sys_get_temp_dir() . '/phlix_loader_hardfail_' . uniqid('', true);
        mkdir($stagedDir, 0775, true);

        $this->expect($this->installer, 'installFromDirectory')->andReturn([$manifest, $stagedDir]);

        if ($arm === 'unsupported_server_version') {
            $this->verifier->shouldNotReceive('verify');
        } else {
            $this->expect($this->verifier, 'verify')->andReturn(
                $arm === 'signature_invalid'
                    ? SignatureVerifier::RESULT_INVALID
                    : SignatureVerifier::RESULT_VALID,
            );
        }

        if ($arm === 'composer_failure') {
            $this->expect($this->composer, 'install')->andThrow(new PluginInstallException('boom'));
        } else {
            $this->composer->shouldNotReceive('install');
        }
        $this->repository->shouldNotReceive('upsert');

        try {
            $this->makeLoader()->installFromDirectory('/x');
            $this->fail('Expected PluginInstallException for hard-fail arm: ' . $arm);
        } catch (PluginInstallException $e) {
            $this->assertStringContainsString($messageFragment, $e->getMessage());
        }

        $this->assertDirectoryDoesNotExist($stagedDir);
    }
}

/**
 * @internal Test-only entry class used by PluginLoaderTest.
 */
final class FakeLifecyclePlugin implements LifecycleInterface
{
    public bool $onEnableCalled = false;
    public bool $onDisableCalled = false;
    public int $onEnableCount = 0;
    public int $fired = 0;

    #[\Override]
    public function onEnable(ContainerInterface $container): void
    {
        $this->onEnableCalled = true;
        $this->onEnableCount++;
    }

    #[\Override]
    public function onDisable(): void
    {
        $this->onDisableCalled = true;
    }

    #[\Override]
    public function subscribedEvents(): array
    {
        return [
            PlaybackStarted::class => 'handle',
        ];
    }

    public function handle(PlaybackStarted $event): void
    {
        $this->fired++;
    }
}

/**
 * @internal Entry class implementing ConfigurableInterface; records the
 * settings it was configured with and whether configure() ran before onEnable().
 */
final class ConfigurableFakePlugin implements LifecycleInterface, ConfigurableInterface
{
    /** @var array<string, mixed> */
    public array $configuredWith = [];
    public bool $configured = false;
    public bool $configuredBeforeOnEnable = false;
    public bool $onEnableCalled = false;

    #[\Override]
    public function configure(array $settings): void
    {
        $this->configured = true;
        $this->configuredWith = $settings;
    }

    #[\Override]
    public function onEnable(ContainerInterface $container): void
    {
        $this->onEnableCalled = true;
        $this->configuredBeforeOnEnable = $this->configured;
    }

    #[\Override]
    public function onDisable(): void
    {
    }

    #[\Override]
    public function subscribedEvents(): array
    {
        return [];
    }
}

/**
 * @internal Entry class that predates ConfigurableInterface but exposes a
 * public `configure(array)` settings hook (duck-typed).
 */
final class DuckConfigureFakePlugin implements LifecycleInterface
{
    /** @var array<string, mixed> */
    public array $configuredWith = [];
    public bool $onEnableCalled = false;

    public function configure(array $settings): void
    {
        $this->configuredWith = $settings;
    }

    #[\Override]
    public function onEnable(ContainerInterface $container): void
    {
        $this->onEnableCalled = true;
    }

    #[\Override]
    public function onDisable(): void
    {
    }

    #[\Override]
    public function subscribedEvents(): array
    {
        return [];
    }
}

/**
 * @internal Entry class with an unrelated no-arg `configure()` that must NOT
 * be treated as the settings hook.
 */
final class NoArgConfigureFakePlugin implements LifecycleInterface
{
    public bool $configureCalled = false;
    public bool $onEnableCalled = false;

    public function configure(): void
    {
        $this->configureCalled = true;
    }

    #[\Override]
    public function onEnable(ContainerInterface $container): void
    {
        $this->onEnableCalled = true;
    }

    #[\Override]
    public function onDisable(): void
    {
    }

    #[\Override]
    public function subscribedEvents(): array
    {
        return [];
    }
}

/**
 * @internal Entry class whose configure() throws — the loader must surface it
 * as a PluginEnableException and not enable the plugin.
 */
final class ThrowingConfigureFakePlugin implements LifecycleInterface, ConfigurableInterface
{
    #[\Override]
    public function configure(array $settings): void
    {
        throw new \RuntimeException('bad config');
    }

    #[\Override]
    public function onEnable(ContainerInterface $container): void
    {
    }

    #[\Override]
    public function onDisable(): void
    {
    }

    #[\Override]
    public function subscribedEvents(): array
    {
        return [];
    }
}

/**
 * @internal Legacy entry class whose constructor REQUIRES the settings array
 * (the anidb/myanimelist shape) — exercises the settings-constructor fallback.
 */
final class SettingsCtorFakePlugin implements LifecycleInterface
{
    /** @var array<string, mixed> */
    public array $ctorSettings;
    public bool $onEnableCalled = false;

    /** @param array<string, mixed> $settings */
    public function __construct(array $settings)
    {
        $this->ctorSettings = $settings;
    }

    #[\Override]
    public function onEnable(ContainerInterface $container): void
    {
        $this->onEnableCalled = true;
    }

    #[\Override]
    public function onDisable(): void
    {
    }

    #[\Override]
    public function subscribedEvents(): array
    {
        return [];
    }
}

/**
 * @internal Legacy entry class whose first required constructor parameter is a
 * scalar (the opensubtitles shape) — the array fallback cannot fill it.
 */
final class ScalarCtorFakePlugin implements LifecycleInterface
{
    // S128: promoted rather than deleted. A required SCALAR first parameter is the
    // whole point of this fixture (the opensubtitles shape the array fallback cannot
    // fill), so the parameter must stay; promotion is what makes it read as used.
    public function __construct(public readonly string $apiKey)
    {
    }

    #[\Override]
    public function onEnable(ContainerInterface $container): void
    {
    }

    #[\Override]
    public function onDisable(): void
    {
    }

    #[\Override]
    public function subscribedEvents(): array
    {
        return [];
    }
}

/**
 * @internal Test-only plugin that subscribes to a non-existent event class.
 */
final class FakeLifecyclePluginMissingEvent implements LifecycleInterface
{
    #[\Override]
    public function onEnable(ContainerInterface $container): void
    {
    }

    #[\Override]
    public function onDisable(): void
    {
    }

    #[\Override]
    public function subscribedEvents(): array
    {
        /** @var array<class-string, string|callable> $events */
        $events = $this->malformedSubscriptions();

        return $events;
    }

    /**
     * Intentionally malformed subscriptions: the key is not a real event
     * class, which exercises the loader's rejection path. Typed `mixed` so the
     * deliberately-invalid shape stays out of the interface's return contract.
     */
    private function malformedSubscriptions(): mixed
    {
        return [
            'Phlix\\Definitely\\Not\\AnEvent' => 'handle',
        ];
    }

    public function handle(object $event): void
    {
    }
}

/**
 * @internal
 */
final class ThrowingOnEnablePlugin implements LifecycleInterface
{
    #[\Override]
    public function onEnable(ContainerInterface $container): void
    {
        throw new \RuntimeException('boom');
    }
    #[\Override]
    public function onDisable(): void
    {
    }
    #[\Override]
    public function subscribedEvents(): array
    {
        return [];
    }
}

/**
 * @internal
 */
final class ThrowingOnDisablePlugin implements LifecycleInterface
{
    #[\Override]
    public function onEnable(ContainerInterface $container): void
    {
    }
    #[\Override]
    public function onDisable(): void
    {
        throw new \RuntimeException('disable kaboom');
    }
    #[\Override]
    public function subscribedEvents(): array
    {
        return [PlaybackStarted::class => 'handle'];
    }
    public function handle(PlaybackStarted $event): void
    {
    }
}

/**
 * @internal
 */
final class MissingMethodPlugin implements LifecycleInterface
{
    #[\Override]
    public function onEnable(ContainerInterface $container): void
    {
    }
    #[\Override]
    public function onDisable(): void
    {
    }
    #[\Override]
    public function subscribedEvents(): array
    {
        return [PlaybackStarted::class => 'doesNotExistOnMe'];
    }
}

/**
 * @internal
 */
final class ClosureHandlerPlugin implements LifecycleInterface
{
    #[\Override]
    public function onEnable(ContainerInterface $container): void
    {
    }
    #[\Override]
    public function onDisable(): void
    {
    }
    #[\Override]
    public function subscribedEvents(): array
    {
        return [PlaybackStarted::class => static fn (PlaybackStarted $event): null => null];
    }
}

/**
 * @internal
 */
final class GarbageHandlerPlugin implements LifecycleInterface
{
    #[\Override]
    public function onEnable(ContainerInterface $container): void
    {
    }
    #[\Override]
    public function onDisable(): void
    {
    }
    #[\Override]
    public function subscribedEvents(): array
    {
        /** @var array<class-string, string|callable> $events */
        $events = $this->malformedSubscriptions();

        return $events;
    }

    /**
     * Intentionally malformed subscriptions: the handler value is neither a
     * method name nor a callable, which exercises the loader's rejection path.
     * Typed `mixed` so the deliberately-invalid shape stays out of the
     * interface's return contract.
     */
    private function malformedSubscriptions(): mixed
    {
        return [PlaybackStarted::class => 12345];
    }
}
