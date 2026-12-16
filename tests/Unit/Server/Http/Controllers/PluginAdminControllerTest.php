<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Http\Controllers;

use DateTimeImmutable;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use Phlix\Admin\SettingsRepository;
use Phlix\Common\Logger\AuditLogger;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Net\SsrfGuard;
use Phlix\Plugins\Catalog\CatalogSourceResolver;
use Phlix\Plugins\Catalog\PluginCatalogService;
use Phlix\Plugins\Catalog\PluginInstallJobRepository;
use Phlix\Plugins\Exception\PluginEnableException;
use Phlix\Plugins\Exception\PluginNotFoundException;
use Phlix\Plugins\InstalledPlugin;
use Phlix\Plugins\Manifest;
use Phlix\Plugins\PluginFieldHelp;
use Phlix\Plugins\PluginLoader;
use Phlix\Server\Http\Controllers\PluginAdminController;
use Phlix\Server\Http\Request;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for {@see PluginAdminController} (Step A.5).
 *
 * {@see PluginLoader} is `final` so PHPUnit can't double it; tests use
 * Mockery (already a project dev-dep) to mock it.
 */
final class PluginAdminControllerTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    private const DEFAULT_SOURCE = 'https://github.com/detain/phlix-plugins';
    private const CATALOG_RAW = 'https://raw.githubusercontent.com/detain/phlix-plugins/'
        . CatalogSourceResolver::OFFICIAL_PINNED_REF . '/plugins.json';

    /** @var PluginLoader&MockInterface */
    private PluginLoader&MockInterface $loader;
    /** @var AuditLogger&MockInterface */
    private AuditLogger&MockInterface $audit;
    /** @var PluginInstallJobRepository&MockInterface */
    private PluginInstallJobRepository&MockInterface $jobs;
    private PluginAdminController $controller;

    /** @var list<string> E2W captured-logger dirs (INFO-SERVER-51 pins). */
    private array $e2wLoggerDirs = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        /** @var PluginLoader&MockInterface $loader */
        $loader = Mockery::mock(PluginLoader::class);
        $this->loader = $loader;
        /** @var AuditLogger&MockInterface $audit */
        $audit = Mockery::mock(AuditLogger::class)->shouldIgnoreMissing();
        $this->audit = $audit;
        /** @var PluginInstallJobRepository&MockInterface $jobs */
        $jobs = Mockery::mock(PluginInstallJobRepository::class);
        $this->jobs = $jobs;
        // Default catalog has no plugins, so pinFor() always returns [null, null]
        // (un-pinned). Tests that assert a pin rebuild the controller with a
        // populated catalog via controllerWithCatalog().
        $this->controller = new PluginAdminController(
            $this->loader,
            $this->audit,
            $this->catalogService([]),
            $this->jobs,
        );

        // install() runs SourceUrlResolver::normalize(), which now applies the
        // SSRF guard to http(s) outputs. Inject a deterministic public resolver.
        SsrfGuard::setResolver(static fn (string $host): array => ['93.184.216.34']);

        // Isolate these unit tests from the production field-help overlay in
        // config/plugin_field_help.php so schema-projection assertions test the
        // manifest only. The dedicated overlay test injects its own map.
        PluginFieldHelp::setMapForTesting([]);
    }

    /**
     * Build a real {@see PluginCatalogService} (it is final, so it cannot be
     * mocked) backed by a stub settings store + offline fetcher that serves a
     * catalog listing the given plugin entries.
     *
     * @param list<array<string, mixed>> $plugins Raw `plugins[]` entries.
     */
    private function catalogService(array $plugins): PluginCatalogService
    {
        $settings = $this->createMock(SettingsRepository::class);
        $settings->method('getEffective')->willReturnCallback(
            static fn (string $key): mixed => $key === PluginCatalogService::KEY_DEFAULT_SOURCE
                ? self::DEFAULT_SOURCE
                : null,
        );
        $body = json_encode(['name' => 'Official', 'plugins' => $plugins], JSON_THROW_ON_ERROR);

        return new PluginCatalogService(
            $settings,
            static fn (string $url, int $t): string => $url === self::CATALOG_RAW
                ? $body
                : throw new \RuntimeException("unexpected catalog fetch: $url"),
        );
    }

    /**
     * Swap in a controller whose catalog lists the given plugin entries.
     *
     * @param list<array<string, mixed>> $plugins
     */
    private function useCatalog(array $plugins): void
    {
        $this->controller = new PluginAdminController(
            $this->loader,
            $this->audit,
            $this->catalogService($plugins),
            $this->jobs,
        );
    }

    #[\Override]
    protected function tearDown(): void
    {
        SsrfGuard::reset();
        PluginFieldHelp::setMapForTesting(null);
        foreach ($this->e2wLoggerDirs as $dir) {
            foreach (glob($dir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
        $this->e2wLoggerDirs = [];
        LoggerFactory::reset();
        // 2026-12-16 (PHPUnit 12, CI-serial Server corpus): a bare reset here left
        // the factory uninitialized; the next LoggerFactory::get() in this one-process
        // run belted its once-014 announcement into that test's captured output.
        // Restore the shipped config at the boundary: deterministic file-start, no fallback.
        LoggerFactory::init(dirname(__DIR__, 5) . '/config/logger.php');
        parent::tearDown();
    }

    public function test_index_returns_plugin_list_as_json(): void
    {
        $this->expectCall($this->loader, 'listInstalled')
            ->once()
            ->andReturn([$this->fixturePlugin('phlix-plugin-demo', enabled: true)]);

        $response = $this->controller->index($this->makeRequest('admin-1'), []);

        $this->assertSame(200, $response->statusCode);
        /** @var array{plugins: array<int, array<string, mixed>>} $body */
        $body = $this->decode($response->body);
        $this->assertArrayHasKey('plugins', $body);
        $this->assertCount(1, $body['plugins']);
        $this->assertSame('phlix-plugin-demo', $body['plugins'][0]['name']);
        $this->assertTrue($body['plugins'][0]['enabled']);
        $this->assertArrayHasKey('settings', $body['plugins'][0]);
    }

    public function test_install_enqueues_a_job_and_answers_202(): void
    {
        // S-server-plugins-06: install is a queue hand-off. The request path
        // performs validations + pinFor + one INSERT; the blocking legs run on
        // the worker seat. The loader must NEVER be touched in-request.
        $this->loader->shouldNotReceive('install');
        $this->expectCall($this->jobs, 'enqueue')
            ->once()
            ->with(PluginInstallJobRepository::KIND_INSTALL, [
                'url' => 'https://example.com/plugin.json',
                'sha' => null,
                'ref' => null,
            ], 'admin-1')
            ->andReturn('job-abc');

        $this->expectCall($this->audit, 'logPluginAction')
            ->once()
            ->with(
                'admin-1',
                'install',
                '*',
                Mockery::on(static function ($ctx): bool {
                    return is_array($ctx)
                        && ($ctx['source'] ?? null) === 'ui'
                        && ($ctx['url'] ?? null) === 'https://example.com/plugin.json'
                        && ($ctx['job_id'] ?? null) === 'job-abc';
                })
            );

        $response = $this->controller->install(
            $this->makeRequest('admin-1', ['url' => 'https://example.com/plugin.json']),
            [],
        );

        $this->assertSame(202, $response->statusCode);
        /** @var array{job: array<string, mixed>} $body */
        $body = $this->decode($response->body);
        $this->assertSame([
            'job' => ['id' => 'job-abc', 'kind' => 'install', 'state' => 'queued'],
        ], $body);
    }

    public function test_install_accepts_a_scheme_less_github_repository_url(): void
    {
        // Regression: a pasted repo URL like `github.com/owner/repo` used to be
        // 400-rejected by the scheme guard. It must now pass through to the
        // JOB PAYLOAD verbatim (the worker hands it to the loader, which
        // rewrites it to a tarball) instead of being 400-rejected or mutated.
        $this->loader->shouldNotReceive('install');
        $this->expectCall($this->jobs, 'enqueue')
            ->once()
            ->with(PluginInstallJobRepository::KIND_INSTALL, [
                'url' => 'github.com/detain/phlix-plugin-anidb',
                'sha' => null,
                'ref' => null,
            ], 'admin-1')
            ->andReturn('job-gh');
        $this->expectCall($this->audit, 'logPluginAction')->once();

        $response = $this->controller->install(
            $this->makeRequest('admin-1', ['url' => 'github.com/detain/phlix-plugin-anidb']),
            [],
        );

        $this->assertSame(202, $response->statusCode);
        /** @var array{job: array<string, mixed>} $body */
        $body = $this->decode($response->body);
        $this->assertSame('job-gh', $body['job']['id']);
    }

    public function test_install_threads_catalog_pin_into_the_job_payload(): void
    {
        // SV-B2 + S-plugins-06: a pinned official catalog entry must forward its
        // artifactSha256 + ref into the JOB PAYLOAD so the worker seat clears the
        // SV-S2b default-deny (no PHLIX_PLUGINS_ALLOW_UNVERIFIED needed).
        $repo = 'https://github.com/detain/phlix-plugin-anidb';
        $sha  = str_repeat('a', 64);
        $ref  = str_repeat('b', 40);

        $this->useCatalog([[
            'name' => 'phlix-plugin-anidb',
            'repo' => $repo,
            'ref' => $ref,
            'artifactSha256' => $sha,
        ]]);

        $this->loader->shouldNotReceive('install');
        $this->expectCall($this->jobs, 'enqueue')
            ->once()
            ->with(PluginInstallJobRepository::KIND_INSTALL, ['url' => $repo, 'sha' => $sha, 'ref' => $ref], 'admin-1')
            ->andReturn('job-pin');

        $this->expectCall($this->audit, 'logPluginAction')->once();

        $response = $this->controller->install(
            $this->makeRequest('admin-1', ['url' => $repo]),
            [],
        );

        $this->assertSame(202, $response->statusCode);
        $this->assertSame('job-pin', $this->decode($response->body)['job']['id']);
    }

    public function test_install_stores_null_pin_for_an_unpinned_operator_url(): void
    {
        // SV-B2: a URL not present in any catalog yields [null, null] from
        // pinFor(), so the job carries a null pin — preserving the SV-S2b
        // default-deny behaviour for operator-added sources at execution time.
        // (The default empty catalog from setUp() never matches this URL.)
        $url = 'https://example.com/operator-plugin.tar.gz';

        $this->loader->shouldNotReceive('install');
        $this->expectCall($this->jobs, 'enqueue')
            ->once()
            ->with(PluginInstallJobRepository::KIND_INSTALL, ['url' => $url, 'sha' => null, 'ref' => null], 'admin-1')
            ->andReturn('job-op');

        $this->expectCall($this->audit, 'logPluginAction')->once();

        $response = $this->controller->install(
            $this->makeRequest('admin-1', ['url' => $url]),
            [],
        );

        $this->assertSame(202, $response->statusCode);
        $this->assertSame('job-op', $this->decode($response->body)['job']['id']);
    }

    public function test_install_returns_400_on_missing_url(): void
    {
        $this->loader->shouldNotReceive('install');
        $this->jobs->shouldNotReceive('enqueue');
        $this->audit->shouldNotReceive('logPluginAction');

        $response = $this->controller->install($this->makeRequest('admin-1', []), []);

        $this->assertSame(400, $response->statusCode);
        $body = $this->decode($response->body);
        $this->assertSame('plugin.url.required', $body['code']);
    }

    public function test_install_returns_400_on_non_https_scheme(): void
    {
        $this->loader->shouldNotReceive('install');
        $this->jobs->shouldNotReceive('enqueue');

        $response = $this->controller->install(
            $this->makeRequest('admin-1', ['url' => 'http://example.com/plugin.json']),
            [],
        );

        $this->assertSame(400, $response->statusCode);
        $body = $this->decode($response->body);
        $this->assertSame('plugin.url.invalid_scheme', $body['code']);
    }

    public function test_install_blocks_private_host_via_ssrf_guard(): void
    {
        SsrfGuard::setResolver(static fn (string $host): array => ['10.0.0.5']);
        $this->loader->shouldNotReceive('install');
        $this->jobs->shouldNotReceive('enqueue');

        $response = $this->controller->install(
            $this->makeRequest('admin-1', ['url' => 'https://internal.example/plugin.tar.gz']),
            [],
        );

        $this->assertSame(400, $response->statusCode);
        $body = $this->decode($response->body);
        $this->assertSame('plugin.url.blocked', $body['code']);
    }

    public function test_job_status_answers_the_full_job_object(): void
    {
        $row = [
            'id'           => 'job-1',
            'kind'         => PluginInstallJobRepository::KIND_INSTALL,
            'state'        => 'done',
            'payload'      => ['url' => 'https://example.com/p.tar.gz', 'sha' => null, 'ref' => null],
            'result'       => ['plugin' => ['name' => 'phlix-plugin-demo', 'version' => '1.0.0']],
            'error'        => null,
            'requested_by' => 'admin-1',
            'queued_at'    => '2026-12-01 10:00:00',
            'started_at'   => '2026-12-01 10:00:04',
            'completed_at' => '2026-12-01 10:01:09',
        ];
        $this->expectCall($this->jobs, 'findById')->once()->with('job-1')->andReturn($row);

        $response = $this->controller->jobStatus($this->makeRequest('admin-1'), ['id' => 'job-1']);

        $this->assertSame(200, $response->statusCode);
        $body = $this->decode($response->body);
        // The payload is execution detail and stays off the wire; everything
        // else is surfaced EXACTLY as stored (byte-shape pin).
        $this->assertSame([
            'job' => [
                'id'           => 'job-1',
                'kind'         => 'install',
                'state'        => 'done',
                'result'       => ['plugin' => ['name' => 'phlix-plugin-demo', 'version' => '1.0.0']],
                'error'        => null,
                'requested_by' => 'admin-1',
                'queued_at'    => '2026-12-01 10:00:00',
                'started_at'   => '2026-12-01 10:00:04',
                'completed_at' => '2026-12-01 10:01:09',
            ],
        ], $body);
        $this->assertStringNotContainsString('p.tar.gz', $response->body);
    }

    public function test_job_status_returns_404_for_unknown_id(): void
    {
        $this->expectCall($this->jobs, 'findById')->once()->with('nope')->andReturnNull();

        $response = $this->controller->jobStatus($this->makeRequest('admin-1'), ['id' => 'nope']);

        $this->assertSame(404, $response->statusCode);
        $body = $this->decode($response->body);
        $this->assertSame('not_found', $body['code']);
    }

    public function test_job_status_returns_400_for_empty_id(): void
    {
        $this->jobs->shouldNotReceive('findById');

        $response = $this->controller->jobStatus($this->makeRequest('admin-1'), ['id' => '  ']);

        $this->assertSame(400, $response->statusCode);
        $body = $this->decode($response->body);
        $this->assertSame('invalid_request', $body['code']);
        $this->assertSame(['id'], $body['fields']);
    }

    public function test_enable_returns_200_and_calls_loader(): void
    {
        $this->expectCall($this->loader, 'enable')->once()->with('phlix-plugin-demo');
        $this->expectCall($this->audit, 'logPluginAction')
            ->once()
            ->with(
                'admin-1',
                'enable',
                'phlix-plugin-demo',
                Mockery::on(static fn ($ctx) => is_array($ctx) && ($ctx['source'] ?? null) === 'ui')
            );

        $response = $this->controller->enable($this->makeRequest('admin-1'), ['name' => 'phlix-plugin-demo']);

        $this->assertSame(200, $response->statusCode);
        /** @var array{plugin: array<string, mixed>} $body */
        $body = $this->decode($response->body);
        $this->assertSame('phlix-plugin-demo', $body['plugin']['name']);
        $this->assertTrue($body['plugin']['enabled']);
    }

    public function test_enable_returns_404_when_plugin_not_found(): void
    {
        $this->expectCall($this->loader, 'enable')->andThrow(
            new PluginNotFoundException('No installed plugin named "missing".'),
        );

        $response = $this->controller->enable($this->makeRequest('admin-1'), ['name' => 'missing']);

        $this->assertSame(404, $response->statusCode);
        $body = $this->decode($response->body);
        $this->assertSame('plugin.not_found', $body['code']);
    }

    public function test_enable_returns_422_when_enable_fails(): void
    {
        $this->expectCall($this->loader, 'enable')->andThrow(new PluginEnableException('entry class missing'));

        $response = $this->controller->enable($this->makeRequest('admin-1'), ['name' => 'broken']);

        $this->assertSame(422, $response->statusCode);
    }

    public function test_disable_returns_200(): void
    {
        $this->expectCall($this->loader, 'disable')->once()->with('phlix-plugin-demo');
        $this->expectCall($this->audit, 'logPluginAction')
            ->once()
            ->with(
                'admin-1',
                'disable',
                'phlix-plugin-demo',
                Mockery::on(static fn ($ctx) => is_array($ctx) && ($ctx['source'] ?? null) === 'ui')
            );

        $response = $this->controller->disable($this->makeRequest('admin-1'), ['name' => 'phlix-plugin-demo']);

        $this->assertSame(200, $response->statusCode);
        /** @var array{plugin: array<string, mixed>} $body */
        $body = $this->decode($response->body);
        $this->assertFalse($body['plugin']['enabled']);
    }

    public function test_disable_returns_404_when_plugin_not_found(): void
    {
        $this->expectCall($this->loader, 'disable')->andThrow(
            new PluginNotFoundException('No installed plugin named "missing".'),
        );

        $response = $this->controller->disable($this->makeRequest('admin-1'), ['name' => 'missing']);

        $this->assertSame(404, $response->statusCode);
    }

    public function test_uninstall_returns_200_with_body(): void
    {
        $this->expectCall($this->loader, 'uninstall')->once()->with('phlix-plugin-demo');
        $this->expectCall($this->audit, 'logPluginAction')
            ->once()
            ->with(
                'admin-1',
                'uninstall',
                'phlix-plugin-demo',
                Mockery::on(static fn ($ctx) => is_array($ctx) && ($ctx['source'] ?? null) === 'ui')
            );

        $response = $this->controller->uninstall($this->makeRequest('admin-1'), ['name' => 'phlix-plugin-demo']);

        // A 200 with a JSON body (not 204) so the SPA fetch client can parse the
        // response and run its post-uninstall refresh instead of throwing on an
        // empty body and leaving the plugin lingering until a page reload.
        $this->assertSame(200, $response->statusCode);
        $this->assertSame(
            ['uninstalled' => true, 'name' => 'phlix-plugin-demo'],
            $this->decode($response->body),
        );
    }

    public function test_uninstall_returns_404_when_plugin_not_found(): void
    {
        $this->expectCall($this->loader, 'uninstall')->andThrow(
            new PluginNotFoundException('No installed plugin named "missing".'),
        );

        $response = $this->controller->uninstall($this->makeRequest('admin-1'), ['name' => 'missing']);

        $this->assertSame(404, $response->statusCode);
    }

    public function test_every_action_logs_to_audit_logger(): void
    {
        $this->expectCall($this->jobs, 'enqueue')->andReturn('job-x');
        $this->expectCall($this->loader, 'enable')->andReturnNull();
        $this->expectCall($this->loader, 'disable')->andReturnNull();
        $this->expectCall($this->loader, 'uninstall')->andReturnNull();

        $this->expectCall($this->audit, 'logPluginAction')->times(4);

        $this->controller->install(
            $this->makeRequest('admin-1', ['url' => 'https://example.com/plugin.json']),
            [],
        );
        $this->controller->enable($this->makeRequest('admin-1'), ['name' => 'phlix-plugin-demo']);
        $this->controller->disable($this->makeRequest('admin-1'), ['name' => 'phlix-plugin-demo']);
        $this->controller->uninstall($this->makeRequest('admin-1'), ['name' => 'phlix-plugin-demo']);
    }

    public function test_action_routes_reject_empty_name(): void
    {
        $this->loader->shouldNotReceive('enable');
        $this->loader->shouldNotReceive('disable');
        $this->loader->shouldNotReceive('uninstall');

        foreach (['enable', 'disable', 'uninstall'] as $action) {
            /** @var \Phlix\Server\Http\Response $resp */
            $resp = $this->controller->{$action}($this->makeRequest('admin-1'), ['name' => '   ']);
            $this->assertSame(400, $resp->statusCode, "action $action should reject blank name");
        }
    }

    public function test_index_masks_secret_settings(): void
    {
        $this->expectCall($this->loader, 'listInstalled')->andReturn([
            $this->fixturePlugin(
                'phlix-plugin-secret',
                enabled: false,
                settings: ['api_key' => 'topsecret', 'verbose' => true],
                manifestSettings: [
                    'api_key' => ['type' => 'string', 'secret' => true],
                    'verbose' => ['type' => 'bool'],
                ],
            ),
        ]);

        $response = $this->controller->index($this->makeRequest('admin-1'), []);

        /** @var array{plugins: array<int, array{settings: array<string, mixed>}>} $body */
        $body = $this->decode($response->body);
        $this->assertSame('***', $body['plugins'][0]['settings']['api_key']);
        $this->assertTrue($body['plugins'][0]['settings']['verbose']);
    }

    // --- S6: detail + settings configure --------------------------------

    public function test_show_returns_404_when_not_found(): void
    {
        $this->expectCall($this->loader, 'getInstalled')->once()->with('missing')->andThrow(
            new PluginNotFoundException('No installed plugin named "missing".'),
        );

        $response = $this->controller->show($this->makeRequest('admin-1'), ['name' => 'missing']);

        $this->assertSame(404, $response->statusCode);
        $this->assertSame('plugin.not_found', $this->decode($response->body)['code']);
    }

    public function test_show_returns_schema_and_masked_values(): void
    {
        $this->expectCall($this->loader, 'getInstalled')->once()->with('phlix-plugin-anidb')->andReturn(
            $this->fixturePlugin(
                'phlix-plugin-anidb',
                enabled: true,
                settings: ['username' => 'joe', 'api_key' => 'topsecret', 'use_title_dump' => true],
                manifestSettings: [
                    'username' => ['type' => 'string', 'required' => true, 'label' => 'User'],
                    'api_key'  => ['type' => 'string', 'required' => true, 'secret' => true],
                    'use_title_dump' => ['type' => 'boolean', 'default' => true],
                ],
            ),
        );

        $response = $this->controller->show($this->makeRequest('admin-1'), ['name' => 'phlix-plugin-anidb']);

        $this->assertSame(200, $response->statusCode);
        /** @var array{name: mixed, enabled: mixed, settings_schema: array<string, array<string, mixed>>, settings: array<string, mixed>} $plugin */
        $plugin = $this->decode($response->body)['plugin'];
        $this->assertSame('phlix-plugin-anidb', $plugin['name']);
        $this->assertTrue($plugin['enabled']);
        // schema projection
        $this->assertTrue($plugin['settings_schema']['username']['required']);
        $this->assertSame('User', $plugin['settings_schema']['username']['label']);
        $this->assertTrue($plugin['settings_schema']['api_key']['secret']);
        $this->assertSame(true, $plugin['settings_schema']['use_title_dump']['default']);
        $this->assertArrayNotHasKey('default', $plugin['settings_schema']['username']);
        // masked values
        $this->assertSame('joe', $plugin['settings']['username']);
        $this->assertSame('***', $plugin['settings']['api_key']);
        $this->assertTrue($plugin['settings']['use_title_dump']);
        // secret_status distinguishes a set secret from an unset one. It
        // carries SET and nothing else: the exact length was pure disclosure
        // (finding phlix-server-plugins-037 retired it).
        /** @var array{secret_status: array<string, array{set: bool}>} $plugin2 */
        $plugin2 = $this->decode($response->body)['plugin'];
        $this->assertTrue($plugin2['secret_status']['api_key']['set']);
        $this->assertSame(['set'], array_keys($plugin2['secret_status']['api_key']));
        $this->assertArrayNotHasKey('username', $plugin2['secret_status'], 'only secret keys appear');
    }

    public function test_show_reports_unset_secret_status(): void
    {
        $this->expectCall($this->loader, 'getInstalled')->once()->with('phlix-plugin-anidb')->andReturn(
            $this->fixturePlugin(
                'phlix-plugin-anidb',
                enabled: false,
                settings: ['api_key' => ''],
                manifestSettings: [
                    'api_key' => ['type' => 'string', 'required' => true, 'secret' => true],
                ],
            ),
        );

        $response = $this->controller->show($this->makeRequest('admin-1'), ['name' => 'phlix-plugin-anidb']);

        /** @var array{secret_status: array<string, array{set: bool}>} $plugin */
        $plugin = $this->decode($response->body)['plugin'];
        $this->assertFalse($plugin['secret_status']['api_key']['set']);
        $this->assertArrayNotHasKey('length', $plugin['secret_status']['api_key']);
    }

    public function test_show_applies_field_help_overlay(): void
    {
        PluginFieldHelp::setMapForTesting([
            'phlix-plugin-anidb' => [
                'api_key' => [
                    'label'       => 'AniDB UDP API Key',
                    'description' => 'Set one in your AniDB profile.',
                    'link'        => 'https://anidb.net/software/api',
                    'link_text'   => 'AniDB API docs',
                ],
            ],
        ]);

        $this->expectCall($this->loader, 'getInstalled')->once()->with('phlix-plugin-anidb')->andReturn(
            $this->fixturePlugin(
                'phlix-plugin-anidb',
                enabled: false,
                settings: ['api_key' => 'x'],
                manifestSettings: [
                    // Terse manifest — the overlay upgrades the human-facing text.
                    'api_key' => ['type' => 'string', 'required' => true, 'secret' => true],
                ],
            ),
        );

        $response = $this->controller->show($this->makeRequest('admin-1'), ['name' => 'phlix-plugin-anidb']);

        /** @var array{settings_schema: array<string, array<string, mixed>>} $plugin */
        $plugin = $this->decode($response->body)['plugin'];
        $field = $plugin['settings_schema']['api_key'];
        $this->assertSame('AniDB UDP API Key', $field['label']);
        $this->assertSame('Set one in your AniDB profile.', $field['description']);
        $this->assertSame('https://anidb.net/software/api', $field['link']);
        $this->assertSame('AniDB API docs', $field['link_text']);
        // Non-overlay keys still come from the manifest.
        $this->assertTrue($field['required']);
        $this->assertTrue($field['secret']);
    }

    public function test_update_settings_returns_404_when_not_found(): void
    {
        $this->expectCall($this->loader, 'getInstalled')->once()->with('missing')->andThrow(
            new PluginNotFoundException('No installed plugin named "missing".'),
        );
        $this->loader->shouldNotReceive('updateSettings');

        $response = $this->controller->updateSettings(
            $this->makeRequest('admin-1', ['settings' => ['x' => 1]]),
            ['name' => 'missing'],
        );

        $this->assertSame(404, $response->statusCode);
    }

    public function test_update_settings_rejects_missing_settings_object(): void
    {
        $this->expectCall($this->loader, 'getInstalled')->once()->andReturn(
            $this->fixturePlugin('phlix-plugin-demo', enabled: false),
        );
        $this->loader->shouldNotReceive('updateSettings');

        $response = $this->controller->updateSettings(
            $this->makeRequest('admin-1', []),
            ['name' => 'phlix-plugin-demo'],
        );

        $this->assertSame(400, $response->statusCode);
        $this->assertSame('plugin.settings.invalid', $this->decode($response->body)['code']);
    }

    public function test_update_settings_rejects_unknown_key(): void
    {
        $this->expectCall($this->loader, 'getInstalled')->once()->andReturn(
            $this->fixturePlugin(
                'phlix-plugin-demo',
                enabled: false,
                manifestSettings: ['username' => ['type' => 'string']],
            ),
        );
        $this->loader->shouldNotReceive('updateSettings');

        $response = $this->controller->updateSettings(
            $this->makeRequest('admin-1', ['settings' => ['username' => 'joe', 'bogus' => 'x']]),
            ['name' => 'phlix-plugin-demo'],
        );

        $this->assertSame(400, $response->statusCode);
        /** @var array{code: mixed, errors: array<string, mixed>} $body */
        $body = $this->decode($response->body);
        $this->assertSame('plugin.settings.validation_failed', $body['code']);
        $this->assertArrayHasKey('bogus', $body['errors']);
    }

    public function test_update_settings_rejects_type_mismatch(): void
    {
        $this->expectCall($this->loader, 'getInstalled')->once()->andReturn(
            $this->fixturePlugin(
                'phlix-plugin-demo',
                enabled: false,
                manifestSettings: ['use_dump' => ['type' => 'boolean']],
            ),
        );
        $this->loader->shouldNotReceive('updateSettings');

        $response = $this->controller->updateSettings(
            $this->makeRequest('admin-1', ['settings' => ['use_dump' => 'banana']]),
            ['name' => 'phlix-plugin-demo'],
        );

        $this->assertSame(400, $response->statusCode);
        /** @var array{errors: array<string, mixed>} $body */
        $body = $this->decode($response->body);
        $this->assertArrayHasKey('use_dump', $body['errors']);
    }

    public function test_update_settings_preserves_secret_when_mask_echoed_back(): void
    {
        $existing = [
            'username' => 'joe',
            'api_key'  => 'realsecret',
            'use_dump' => false,
        ];
        $this->expectCall($this->loader, 'getInstalled')->twice()->andReturn(
            $this->fixturePlugin(
                'phlix-plugin-anidb',
                enabled: true,
                settings: $existing,
                manifestSettings: [
                    'username' => ['type' => 'string'],
                    'api_key'  => ['type' => 'string', 'secret' => true],
                    'use_dump' => ['type' => 'boolean'],
                ],
            ),
        );

        // The UI echoes the masked api_key back unchanged, changes username + use_dump.
        $this->expectCall($this->loader, 'updateSettings')
            ->once()
            ->with('phlix-plugin-anidb', Mockery::on(static function ($settings): bool {
                return is_array($settings)
                    && $settings['api_key'] === 'realsecret'   // secret kept
                    && $settings['username'] === 'jane'        // updated
                    && $settings['use_dump'] === true;         // coerced + updated
            }));

        $this->expectCall($this->audit, 'logPluginAction')
            ->once()
            ->with('admin-1', 'configure', 'phlix-plugin-anidb', Mockery::on(
                static fn ($ctx) => is_array($ctx) && ($ctx['source'] ?? null) === 'ui'
            ));

        $response = $this->controller->updateSettings(
            $this->makeRequest('admin-1', ['settings' => [
                'username' => 'jane',
                'api_key'  => '***',
                'use_dump' => 'true',
            ]]),
            ['name' => 'phlix-plugin-anidb'],
        );

        $this->assertSame(200, $response->statusCode);
        // refreshed detail returned (still the fixture, secret masked)
        /** @var array{plugin: array{settings: array<string, mixed>}} $body */
        $body = $this->decode($response->body);
        $this->assertSame('***', $body['plugin']['settings']['api_key']);
    }

    public function test_update_settings_stamps_the_ever_secret_region_on_the_persisted_document(): void
    {
        // WIRING PROOF for finding phlix-server-plugins-037: the stamp door
        // (SettingsMasker::record()) runs on the production persistence path,
        // so the credential's key is remembered in the stored document even
        // though the admin never sees the region in the response.
        $existing = ['username' => 'joe', 'api_key' => 'realsecret'];
        $this->expectCall($this->loader, 'getInstalled')->twice()->andReturn(
            $this->fixturePlugin(
                'phlix-plugin-anidb',
                enabled: true,
                settings: $existing,
                manifestSettings: [
                    'username' => ['type' => 'string'],
                    'api_key'  => ['type' => 'string', 'secret' => true],
                ],
            ),
        );

        $this->expectCall($this->loader, 'updateSettings')
            ->once()
            ->with('phlix-plugin-anidb', Mockery::on(static function ($settings): bool {
                return is_array($settings)
                    && $settings['username'] === 'jane'
                    && $settings['api_key'] === 'realsecret'
                    && ($settings['_phlix_ever_secret'] ?? null) === ['api_key' => true];
            }));

        $this->expectCall($this->audit, 'logPluginAction')->once();

        $response = $this->controller->updateSettings(
            $this->makeRequest('admin-1', ['settings' => ['username' => 'jane', 'api_key' => '***']]),
            ['name' => 'phlix-plugin-anidb'],
        );

        $this->assertSame(200, $response->statusCode);

        /** @var array{plugin: array{settings: array<string, mixed>}} $body */
        $body = $this->decode($response->body);
        // The response's masked settings never surface the bookkeeping key.
        $this->assertArrayNotHasKey('_phlix_ever_secret', $body['plugin']['settings']);
        $this->assertSame('***', $body['plugin']['settings']['api_key']);
    }

    public function test_update_settings_updates_secret_when_real_value_provided(): void
    {
        $this->expectCall($this->loader, 'getInstalled')->twice()->andReturn(
            $this->fixturePlugin(
                'phlix-plugin-anidb',
                enabled: true,
                settings: ['api_key' => 'oldsecret'],
                manifestSettings: ['api_key' => ['type' => 'string', 'secret' => true]],
            ),
        );

        $this->expectCall($this->loader, 'updateSettings')
            ->once()
            ->with('phlix-plugin-anidb', Mockery::on(static function ($settings): bool {
                return is_array($settings) && $settings['api_key'] === 'newsecret';
            }));
        $this->expectCall($this->audit, 'logPluginAction')->once();

        $response = $this->controller->updateSettings(
            $this->makeRequest('admin-1', ['settings' => ['api_key' => 'newsecret']]),
            ['name' => 'phlix-plugin-anidb'],
        );

        $this->assertSame(200, $response->statusCode);
    }

    public function test_update_settings_merges_over_existing_keys(): void
    {
        $this->expectCall($this->loader, 'getInstalled')->twice()->andReturn(
            $this->fixturePlugin(
                'phlix-plugin-demo',
                enabled: false,
                settings: ['a' => 'keep', 'b' => 'old'],
                manifestSettings: [
                    'a' => ['type' => 'string'],
                    'b' => ['type' => 'string'],
                ],
            ),
        );

        $this->expectCall($this->loader, 'updateSettings')
            ->once()
            ->with('phlix-plugin-demo', Mockery::on(static function ($settings): bool {
                // 'a' not submitted → preserved; 'b' updated.
                return is_array($settings) && $settings['a'] === 'keep' && $settings['b'] === 'new';
            }));
        $this->expectCall($this->audit, 'logPluginAction')->once();

        $response = $this->controller->updateSettings(
            $this->makeRequest('admin-1', ['settings' => ['b' => 'new']]),
            ['name' => 'phlix-plugin-demo'],
        );

        $this->assertSame(200, $response->statusCode);
    }

    public function test_update_settings_handles_typeless_descriptor_without_500(): void
    {
        // A malformed manifest descriptor missing 'type' must be treated as
        // 'mixed' (accept the value) rather than triggering a strict-types 500.
        $this->expectCall($this->loader, 'getInstalled')->twice()->andReturn(
            $this->fixturePlugin(
                'phlix-plugin-demo',
                enabled: false,
                settings: [],
                manifestSettings: [
                    'note' => ['label' => 'Note'], // no 'type' key
                ],
            ),
        );

        $this->expectCall($this->loader, 'updateSettings')
            ->once()
            ->with('phlix-plugin-demo', Mockery::on(static function ($settings): bool {
                return is_array($settings) && ($settings['note'] ?? null) === 'hello';
            }));
        $this->expectCall($this->audit, 'logPluginAction')->once();

        $response = $this->controller->updateSettings(
            $this->makeRequest('admin-1', ['settings' => ['note' => 'hello']]),
            ['name' => 'phlix-plugin-demo'],
        );

        $this->assertSame(200, $response->statusCode);
    }

    /**
     * SRV-M15 (review server__fedev): `redirect_url` on the plugin DETAIL
     * endpoint is offered ONLY when the request host matches the
     * operator-allowlisted PHLIX_DOMAIN; the raw Host header alone never
     * produces a URL the admin is told to register at the provider.
     */
    public function test_show_offers_scrobbler_redirect_url_for_allowlisted_host(): void
    {
        $ambient = getenv('PHLIX_DOMAIN');
        putenv('PHLIX_DOMAIN=phlix.test');

        try {
            $scrobbler = new InstalledPlugin(
                id: 'id-phlix-plugin-lastfm',
                manifest: Manifest::fromArray([
                    'name' => 'phlix-plugin-lastfm',
                    'version' => '1.0.0',
                    'phlix_min_server_version' => '0.10.0',
                    'type' => 'scrobbler',
                    'entry' => 'Demo\\Plugin',
                ]),
                enabled: true,
                installedAt: new DateTimeImmutable('2024-01-01 00:00:00'),
                settings: [],
                directory: '/tmp/phlix-plugin-lastfm',
            );

            $this->expectCall($this->loader, 'getInstalled')
                ->once()
                ->with('phlix-plugin-lastfm')
                ->andReturn($scrobbler);

            $request = $this->makeRequest('admin-1');
            $request->headers = ['HOST' => 'phlix.test', 'X-FORWARDED-PROTO' => 'https'];

            $body = $this->decode($this->controller->show($request, ['name' => 'phlix-plugin-lastfm'])->body);

            $this->assertSame(
                'https://phlix.test/api/v1/oauth/lastfm/callback',
                $body['plugin']['redirect_url'],
            );
        } finally {
            if ($ambient === false) {
                putenv('PHLIX_DOMAIN');
            } else {
                putenv('PHLIX_DOMAIN=' . $ambient);
            }
        }
    }

    /**
     * SRV-M15: an attacker-controlled Host with NO PHLIX_DOMAIN allowlist gets
     * `redirect_url: null` — pre-cure this served
     * `https://evil.test/api/v1/oauth/lastfm/callback` as an actionable
     * provider-registration instruction straight out of a spoofable header.
     */
    public function test_show_omits_redirect_url_for_untrusted_host(): void
    {
        $ambient = getenv('PHLIX_DOMAIN');
        putenv('PHLIX_DOMAIN');

        try {
            $scrobbler = new InstalledPlugin(
                id: 'id-phlix-plugin-lastfm',
                manifest: Manifest::fromArray([
                    'name' => 'phlix-plugin-lastfm',
                    'version' => '1.0.0',
                    'phlix_min_server_version' => '0.10.0',
                    'type' => 'scrobbler',
                    'entry' => 'Demo\\Plugin',
                ]),
                enabled: true,
                installedAt: new DateTimeImmutable('2024-01-01 00:00:00'),
                settings: [],
                directory: '/tmp/phlix-plugin-lastfm',
            );

            $this->expectCall($this->loader, 'getInstalled')
                ->once()
                ->with('phlix-plugin-lastfm')
                ->andReturn($scrobbler);

            $request = $this->makeRequest('admin-1');
            $request->headers = ['HOST' => 'evil.test', 'X-FORWARDED-PROTO' => 'https'];

            $body = $this->decode($this->controller->show($request, ['name' => 'phlix-plugin-lastfm'])->body);

            $this->assertNull($body['plugin']['redirect_url']);
        } finally {
            if ($ambient === false) {
                putenv('PHLIX_DOMAIN');
            } else {
                putenv('PHLIX_DOMAIN=' . $ambient);
            }
        }
    }

    /**
     * @param array<string, array{type?: string, required?: bool, secret?: bool, default?: mixed, label?: string}> $manifestSettings
     * @param array<string, mixed> $settings
     */
    private function fixturePlugin(
        string $name,
        bool $enabled,
        array $settings = [],
        array $manifestSettings = [],
    ): InstalledPlugin {
        return new InstalledPlugin(
            id: 'id-' . $name,
            manifest: Manifest::fromArray([
                'name' => $name,
                'version' => '1.0.0',
                'phlix_min_server_version' => '0.10.0',
                'type' => 'metadata-provider',
                'entry' => 'Demo\\Plugin',
                'settings' => $manifestSettings,
            ]),
            enabled: $enabled,
            installedAt: new DateTimeImmutable('2024-01-01 00:00:00'),
            settings: $settings,
            directory: '/tmp/' . $name,
        );
    }

    /**
     * @param array<string, mixed> $body
     */
    private function makeRequest(?string $userId, array $body = []): Request
    {
        $request           = new Request();
        $request->method   = 'GET';
        $request->path     = '/api/v1/admin/plugins';
        $request->headers  = [];
        $request->query    = [];
        $request->body     = $body;
        $request->files    = [];
        $request->remoteIp = '127.0.0.1';
        $request->remotePort = 0;
        $request->protocol = 'HTTP/1.1';
        $request->queryString = '';
        $request->userId   = $userId;
        return $request;
    }

    /**
     * @return array<string, mixed>
     */
    private function decode(string $json): array
    {
        $decoded = json_decode($json, true);
        $this->assertIsArray($decoded);
        return $decoded;
    }

    /**
     * Set up an expectation, typed as {@see \Mockery\Expectation} so its fluent
     * methods (once/twice/times/with/andReturn/andThrow/...) type-check.
     *
     * Mockery's {@see MockInterface::shouldReceive()} PHPDoc collapses to an
     * interface union that hides those methods; at runtime the returned
     * `CompositeExpectation` forwards the same calls, so the narrowed type is a
     * faithful description of the available fluent surface.
     *
     * @return \Mockery\Expectation
     */
    private function expectCall(MockInterface $mock, string $method)
    {
        /** @var \Mockery\Expectation $expectation */
        $expectation = $mock->shouldReceive($method);

        return $expectation;
    }

    // ------------------------------------------------------------------
    // INFO-SERVER-51 (E2 cluster, 2026-11-04): testCredentials()'s single
    // raw-Throwable arm used to relay the plugin's exception text to the
    // client (redacted only for submitted secrets). The wire now answers the
    // fixed copy in the byte-identical envelope (status stays 200 — the
    // method reports test results, not HTTP errors), and the cause reaches
    // the server-side log STILL SCRUBBED of the just-submitted values: one
    // RequestException would otherwise carry the API key into the log line.
    // Red at the parent arm: the wire carried E2W-PA-MARKER.
    // ------------------------------------------------------------------

    public function test_test_credentials_exception_path_answers_fixed_copy_and_logs_scrubbed_cause(): void
    {
        LoggerFactory::reset();
        $dir = sys_get_temp_dir() . '/phlix_e2w_pa_log_' . uniqid('', true);
        mkdir($dir, 0700, true);
        $this->e2wLoggerDirs[] = $dir;
        $logPath = $dir . '/app.log';
        file_put_contents(
            $dir . '/logger.php',
            "<?php\nreturn [\n"
            . "    'default' => 'file',\n"
            . "    'handlers' => [\n"
            . "        'file' => [\n"
            . "            'type' => 'stream',\n"
            . "            'path' => " . var_export($logPath, true) . ",\n"
            . "            'level' => 'debug',\n"
            . "        ],\n"
            . "    ],\n"
            . "];\n"
        );
        LoggerFactory::init($dir . '/logger.php');

        $secret = 'OMDbkey-E2W-SUPERSECRET-0123456789';
        $marker = 'GET https://api.upstream.test/key=[E2W-PA-MARKER] failed: connection reset';

        $entry = new class ($marker, $secret) {
            public function __construct(private string $marker, private string $secret)
            {
            }

            /** @param array<string, mixed> $settings */
            public function testCredentials(array $settings): string
            {
                // Third-party plugin code: its exception embeds both the
                // upstream detail and — as OMDb-shaped clients really do — the
                // submitted key inside the URL.
                throw new \RuntimeException($this->marker . ' (sent key ' . $this->secret . ')');
            }
        };

        $this->expectCall($this->loader, 'getInstalled')
            ->with('phlix-plugin-demo')
            ->andReturn($this->fixturePlugin(
                'phlix-plugin-demo',
                enabled: true,
                manifestSettings: ['apiKey' => ['type' => 'string', 'secret' => true]],
            ));
        $this->expectCall($this->loader, 'getEntryInstance')
            ->with('phlix-plugin-demo')
            ->andReturn($entry);

        $response = $this->controller->testCredentials(
            $this->makeRequest('admin-1', ['settings' => ['apiKey' => $secret]]),
            ['name' => 'phlix-plugin-demo'],
        );

        self::assertSame(200, $response->statusCode);
        self::assertSame(
            ['success' => false, 'message' => 'Credential test failed.'],
            $this->decode((string) $response->body),
        );
        self::assertStringNotContainsString('E2W-PA-MARKER', (string) $response->body);
        self::assertStringNotContainsString($secret, (string) $response->body);

        $log = (string) file_get_contents($logPath);
        self::assertStringContainsString('Plugin credential test failed: phlix-plugin-demo', $log);
        self::assertStringContainsString('RuntimeException', $log);
        self::assertStringContainsString('[E2W-PA-MARKER]', $log);
        self::assertStringNotContainsString($secret, $log, 'the submitted secret is scrubbed before logging');
    }

    // ------------------------------------------------------------------
    // w24L2-R2 (REVIEW-w24L2server.md Major): redactSubmittedSecrets() must
    // read declared-ness through SettingsMasker::declaredSettings(), NOT
    // shared v0.54.0's narrowed typed `$settings` view. A typeless
    // `secret: true` descriptor is invisible to the typed view, and a short
    // credential (below REDACT_MIN_LENGTH = 8) is invisible to the
    // length floor — the declaredSecret branch is the ONLY thing standing
    // between the just-submitted key and the server-side log. This is the
    // credential-leak face the S51/E2 program exists to close; it was
    // mutation-verified: stripping the adapter call back to the raw typed
    // lookup fails THIS test only (the secret reappears in the log line).
    // ------------------------------------------------------------------

    public function test_test_credentials_scrubs_short_secret_on_typeless_descriptor(): void
    {
        LoggerFactory::reset();
        $dir = sys_get_temp_dir() . '/phlix_e2k_pa_log_' . uniqid('', true);
        mkdir($dir, 0700, true);
        $this->e2wLoggerDirs[] = $dir;
        $logPath = $dir . '/app.log';
        file_put_contents(
            $dir . '/logger.php',
            "<?php\nreturn [\n"
            . "    'default' => 'file',\n"
            . "    'handlers' => [\n"
            . "        'file' => [\n"
            . "            'type' => 'stream',\n"
            . "            'path' => " . var_export($logPath, true) . ",\n"
            . "            'level' => 'debug',\n"
            . "        ],\n"
            . "    ],\n"
            . "];\n"
        );
        LoggerFactory::init($dir . '/logger.php');

        $secret = 'E2K7XQ'; // 6 chars: under REDACT_MIN_LENGTH — length floor can't catch it
        $marker = 'auth failed for key [E2K-PA-MARKER]';

        $entry = new class ($marker, $secret) {
            public function __construct(private string $marker, private string $secret)
            {
            }

            /** @param array<string, mixed> $settings */
            public function testCredentials(array $settings): string
            {
                // Third-party plugin code embedding the submitted key in the
                // exception text, exactly as OMDb-shaped URI-carrying clients
                // do — but with the typeless-manifest shape v0.54.0 hides.
                throw new \RuntimeException($this->marker . ' (sent key ' . $this->secret . ')');
            }
        };

        $this->expectCall($this->loader, 'getInstalled')
            ->with('phlix-plugin-demo')
            ->andReturn($this->fixturePlugin(
                'phlix-plugin-demo',
                enabled: true,
                manifestSettings: ['token' => ['secret' => true]], // no 'type' key
            ));
        $this->expectCall($this->loader, 'getEntryInstance')
            ->with('phlix-plugin-demo')
            ->andReturn($entry);

        $response = $this->controller->testCredentials(
            $this->makeRequest('admin-1', ['settings' => ['token' => $secret]]),
            ['name' => 'phlix-plugin-demo'],
        );

        self::assertSame(200, $response->statusCode);
        self::assertSame(
            ['success' => false, 'message' => 'Credential test failed.'],
            $this->decode((string) $response->body),
        );
        self::assertStringNotContainsString('E2K-PA-MARKER', (string) $response->body);
        self::assertStringNotContainsString($secret, (string) $response->body);

        $log = (string) file_get_contents($logPath);
        self::assertStringContainsString('Plugin credential test failed: phlix-plugin-demo', $log);
        self::assertStringContainsString('[E2K-PA-MARKER]', $log);
        self::assertStringNotContainsString(
            $secret,
            $log,
            'a typeless declared secret below the length floor is still scrubbed',
        );
    }
}
