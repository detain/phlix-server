<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Http\Controllers;

use DateTimeImmutable;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\Expectation;
use Mockery\MockInterface;
use Phlix\Admin\SettingsRepository;
use Phlix\Common\Logger\AuditLogger;
use Phlix\Common\Net\SsrfGuard;
use Phlix\Plugins\Catalog\PluginCatalogService;
use Phlix\Plugins\Catalog\PluginInstallJobRepository;
use Phlix\Plugins\Catalog\PluginUpdateService;
use Phlix\Plugins\InstalledPlugin;
use Phlix\Plugins\Manifest;
use Phlix\Plugins\PluginLoader;
use Phlix\Server\Http\Controllers\PluginCatalogController;
use Phlix\Server\Http\Request;
use PHPUnit\Framework\TestCase;

/**
 * Unit tests for {@see PluginCatalogController}.
 *
 * Uses a real {@see PluginCatalogService} (it is `final`) wired to an
 * in-memory settings double + an injected offline fetcher, so the controller
 * is exercised through the true aggregate path. {@see PluginLoader} and
 * {@see AuditLogger} are `final` → mocked with Mockery.
 */
final class PluginCatalogControllerTest extends TestCase
{
    use MockeryPHPUnitIntegration;

    private const DEFAULT_SOURCE = 'https://github.com/detain/phlix-plugins';
    // SV-S2b: the official catalog resolves to a PINNED ref, not HEAD.
    private const DEFAULT_RAW = 'https://raw.githubusercontent.com/detain/phlix-plugins/'
        . \Phlix\Plugins\Catalog\CatalogSourceResolver::OFFICIAL_PINNED_REF . '/plugins.json';

    /** @var PluginLoader&MockInterface */
    private PluginLoader&MockInterface $loader;
    /** @var AuditLogger&MockInterface */
    private AuditLogger&MockInterface $audit;
    /** @var PluginInstallJobRepository&MockInterface */
    private PluginInstallJobRepository&MockInterface $jobs;
    /** @var array<string, mixed> */
    private array $store;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        /** @var PluginLoader&MockInterface $loader */
        $loader = Mockery::mock(PluginLoader::class);
        $this->loader = $loader;
        /** @var AuditLogger&MockInterface $audit */
        $audit = Mockery::mock(AuditLogger::class)->shouldIgnoreMissing();
        $this->audit  = $audit;
        /** @var PluginInstallJobRepository&MockInterface $jobs */
        $jobs = Mockery::mock(PluginInstallJobRepository::class);
        $this->jobs = $jobs;
        $this->store  = [PluginCatalogService::KEY_DEFAULT_SOURCE => self::DEFAULT_SOURCE];
        // Catalog fetch/add now SSRF-guards URLs. Inject a deterministic public
        // resolver so the suite never performs a real DNS lookup.
        SsrfGuard::setResolver(static fn (string $host): array => ['93.184.216.34']);
    }

    #[\Override]
    protected function tearDown(): void
    {
        SsrfGuard::reset();
        parent::tearDown();
    }

    public function test_index_annotates_install_state(): void
    {
        $body = json_encode([
            'name' => 'Phlix Official Plugins',
            'plugins' => [
                ['name' => 'phlix-plugin-anidb', 'title' => 'AniDB', 'repo' => 'https://github.com/detain/phlix-plugin-anidb'],
                ['name' => 'phlix-plugin-myanimelist', 'title' => 'MyAnimeList', 'repo' => 'https://github.com/detain/phlix-plugin-myanimelist'],
            ],
        ], JSON_THROW_ON_ERROR);

        $this->expect($this->loader, 'listInstalled')
            ->once()
            ->andReturn([$this->fixturePlugin('phlix-plugin-anidb', enabled: true)]);

        $controller = $this->controller([self::DEFAULT_RAW => $body]);
        $response = $controller->index($this->makeRequest('admin-1'), []);

        $this->assertSame(200, $response->statusCode);
        $payload = $this->decode($response->body);

        $this->assertSame(self::DEFAULT_SOURCE, $payload['default_source']);
        $this->assertSame([self::DEFAULT_SOURCE], $payload['sources']);
        /** @var list<array<string, mixed>> $catalogs */
        $catalogs = $payload['catalogs'];
        $this->assertCount(1, $catalogs);

        /** @var list<array<string, mixed>> $plugins */
        $plugins = $catalogs[0]['plugins'];
        $this->assertSame('phlix-plugin-anidb', $plugins[0]['name']);
        $this->assertTrue($plugins[0]['installed']);
        $this->assertTrue($plugins[0]['enabled']);
        $this->assertSame('phlix-plugin-myanimelist', $plugins[1]['name']);
        $this->assertFalse($plugins[1]['installed']);
        $this->assertFalse($plugins[1]['enabled']);
    }

    public function test_index_reports_unreachable_source_as_error(): void
    {
        $this->store[PluginCatalogService::KEY_SOURCES] = ['https://example.com/down.json'];
        $this->expect($this->loader, 'listInstalled')->once()->andReturn([]);

        // No body for either source → both error out, page still 200s.
        $controller = $this->controller([]);
        $response = $controller->index($this->makeRequest('admin-1'), []);

        $this->assertSame(200, $response->statusCode);
        $payload = $this->decode($response->body);
        $this->assertSame([], $payload['catalogs']);
        /** @var list<mixed> $errors */
        $errors = $payload['errors'];
        $this->assertCount(2, $errors);
    }

    /**
     * S-server-plugins-09 acceptance: a warm admin GET must not touch the
     * network at all. The aggregate behind index() is now the TTL cache, so
     * the first GET fans out once per source and every later GET inside the
     * window is served from cache with byte-identical payloads.
     */
    public function test_admin_get_off_the_warm_cache_issues_no_new_fetches(): void
    {
        $calls = 0;
        $body = json_encode([
            'name' => 'Phlix Official Plugins',
            'plugins' => [
                ['name' => 'phlix-plugin-anidb', 'title' => 'AniDB', 'repo' => 'https://github.com/detain/phlix-plugin-anidb'],
            ],
        ], JSON_THROW_ON_ERROR);

        $settings = $this->createMock(SettingsRepository::class);
        $settings->method('getEffective')->willReturnCallback(
            fn (string $key): mixed => $this->store[$key] ?? null,
        );

        $service = new PluginCatalogService(
            $settings,
            static function (string $url, int $timeout) use (&$calls, $body): string {
                if ($url !== self::DEFAULT_RAW) {
                    throw new \RuntimeException('HTTP 404');
                }
                $calls++;

                return $body;
            },
        );
        $updates = new PluginUpdateService(
            $this->loader,
            $service,
            static function (string $url, int $timeout): string {
                throw new \RuntimeException('update fetch disabled');
            },
        );
        $controller = new PluginCatalogController($service, $this->loader, $this->audit, $updates, $this->jobs);

        // index() annotates install state per call; nothing else reaches the loader.
        $this->expect($this->loader, 'listInstalled')->twice()->andReturn([]);

        $first = $controller->index($this->makeRequest('admin-1'), []);
        $second = $controller->index($this->makeRequest('admin-1'), []);

        self::assertSame(200, $first->statusCode);
        self::assertSame(200, $second->statusCode);
        self::assertSame(1, $calls, 'one fan-out per source per TTL window — the second GET must be pure cache');
        self::assertSame($first->body, $second->body, 'the warm GET serves byte-identical state');
        $payload = $this->decode($second->body);
        self::assertCount(1, $payload['catalogs']);
        self::assertSame([], $payload['errors']);
    }

    public function test_add_source_persists_and_audits(): void
    {
        $this->expect($this->audit, 'logPluginAction')
            ->once()
            ->with('admin-1', 'catalog.add_source', 'https://example.com/extra.json', Mockery::type('array'));

        $controller = $this->controller([]);
        $response = $controller->addSource(
            $this->makeRequest('admin-1', ['url' => 'https://example.com/extra.json']),
            [],
        );

        $this->assertSame(200, $response->statusCode);
        $payload = $this->decode($response->body);
        /** @var list<mixed> $sources */
        $sources = $payload['sources'];
        $this->assertContains('https://example.com/extra.json', $sources);
        $this->assertSame(['https://example.com/extra.json'], $this->store[PluginCatalogService::KEY_SOURCES]);
    }

    public function test_add_source_rejects_missing_url(): void
    {
        $controller = $this->controller([]);
        $response = $controller->addSource($this->makeRequest('admin-1', []), []);

        $this->assertSame(400, $response->statusCode);
        $this->assertSame('plugin.catalog.url.required', $this->decode($response->body)['code']);
    }

    public function test_add_source_rejects_invalid_scheme(): void
    {
        $controller = $this->controller([]);
        $response = $controller->addSource(
            $this->makeRequest('admin-1', ['url' => 'file:///etc/passwd']),
            [],
        );

        $this->assertSame(400, $response->statusCode);
        $this->assertSame('plugin.catalog.url.invalid', $this->decode($response->body)['code']);
    }

    public function test_remove_source_drops_extra(): void
    {
        $this->store[PluginCatalogService::KEY_SOURCES] = ['https://example.com/extra.json'];
        $this->expect($this->audit, 'logPluginAction')->once();

        $controller = $this->controller([]);
        $response = $controller->removeSource(
            $this->makeRequest('admin-1', ['url' => 'https://example.com/extra.json']),
            [],
        );

        $this->assertSame(200, $response->statusCode);
        $payload = $this->decode($response->body);
        $this->assertSame([self::DEFAULT_SOURCE], $payload['sources']);
        $this->assertSame([], $this->store[PluginCatalogService::KEY_SOURCES]);
    }

    public function test_remove_source_reads_url_from_query_param(): void
    {
        // The browser's DELETE has no body — the URL arrives on the query string.
        $this->store[PluginCatalogService::KEY_SOURCES] = ['https://example.com/extra.json'];
        $this->expect($this->audit, 'logPluginAction')->once();

        $request = $this->makeRequest('admin-1', []);
        $request->query = ['url' => 'https://example.com/extra.json'];

        $controller = $this->controller([]);
        $response = $controller->removeSource($request, []);

        $this->assertSame(200, $response->statusCode);
        $this->assertSame([self::DEFAULT_SOURCE], $this->decode($response->body)['sources']);
        $this->assertSame([], $this->store[PluginCatalogService::KEY_SOURCES]);
    }

    public function test_channel_get_returns_stable_by_default_with_advanced_dev(): void
    {
        $controller = $this->controller([]);
        $request = $this->makeRequest('admin-1');
        $request->method = 'GET';

        $response = $controller->channel($request, []);

        $this->assertSame(200, $response->statusCode);
        $payload = $this->decode($response->body);
        $this->assertSame('stable', $payload['channel']);
        /** @var list<array<string, mixed>> $options */
        $options = $payload['options'];
        $dev = array_values(array_filter($options, static fn (array $o): bool => $o['value'] === 'dev'));
        $this->assertCount(1, $dev);
        $this->assertTrue($dev[0]['advanced']);
    }

    public function test_channel_put_sets_dev_and_audits(): void
    {
        $this->expect($this->audit, 'logPluginAction')
            ->once()
            ->with('admin-1', 'catalog.channel', '*', Mockery::type('array'));

        $controller = $this->controller([]);
        $request = $this->makeRequest('admin-1', ['channel' => 'dev']);
        $request->method = 'PUT';

        $response = $controller->channel($request, []);

        $this->assertSame(200, $response->statusCode);
        $this->assertSame('dev', $this->decode($response->body)['channel']);
        $this->assertSame('dev', $this->store[PluginCatalogService::KEY_CHANNEL]);
    }

    public function test_channel_put_rejects_invalid_value(): void
    {
        $controller = $this->controller([]);
        $request = $this->makeRequest('admin-1', ['channel' => 'bogus']);
        $request->method = 'PUT';

        $response = $controller->channel($request, []);

        $this->assertSame(400, $response->statusCode);
        $this->assertSame('plugin.catalog.channel.invalid', $this->decode($response->body)['code']);
        $this->assertArrayNotHasKey(PluginCatalogService::KEY_CHANNEL, $this->store);
    }

    // ------------------------------------------------------------------
    // INFO-SERVER-62 teeth at the HTTP boundary (review server__secaudit /
    // srvtail-R1, 2026-11-04): the laundering cure must be visible in the
    // exact bytes a client reads, not only in the service row.
    // ------------------------------------------------------------------

    public function test_updates_leg_surfaces_the_curated_row_never_transport_prose(): void
    {
        $body = json_encode([
            'name' => 'Phlix Official Plugins',
            'plugins' => [
                ['name' => 'phlix-plugin-anidb', 'repo' => 'https://github.com/detain/phlix-plugin-anidb'],
            ],
        ], JSON_THROW_ON_ERROR);

        $this->expect($this->loader, 'listInstalled')
            ->once()
            ->andReturn([$this->fixturePlugin('phlix-plugin-anidb', enabled: true)]);

        $controller = $this->controller(
            [self::DEFAULT_RAW => $body],
            static function (string $url, int $timeout): string {
                throw new \RuntimeException(
                    'cURL error 7: Failed to connect to the catalog repository [S62-LAUNDER-MARKER-9f3c]',
                );
            },
        );

        $response = $controller->updates($this->makeRequest('admin-1'), []);

        $this->assertSame(200, $response->statusCode);
        $payload = $this->decode($response->body);
        $this->assertSame(0, $payload['available']);
        /** @var list<array<string, mixed>> $updates */
        $updates = $payload['updates'];
        $this->assertCount(1, $updates);
        // Byte-identical curated copy in the body the client reads…
        $this->assertSame(
            'Could not read the latest version: '
                . 'The plugin manifest could not be fetched from its catalog repository.',
            $updates[0]['error'],
        );
        // …and the transport exception's prose is absent from EVERY byte.
        $this->assertStringNotContainsString('S62-LAUNDER-MARKER-9f3c', $response->body);
    }

    /**
     * Queue law (S-server-plugins-06): the update endpoint now ONLY enqueues —
     * 202 + job id for ANY name, even one with no catalog source. The old
     * inline 404 `plugin.update.no_source` envelope is gone from the HTTP
     * edge; the refusal now lands on the job row when the worker drain calls
     * update() (byte-identity of that curated copy is pinned in
     * PluginAutoUpdateWorkerTest, keeping the INFO-SERVER-62 lineage). The
     * request must never fetch a manifest either: the planted-prose thrower
     * proves no transport leg runs (its marker stays absent from every byte).
     */
    public function test_update_plugin_enqueues_a_job_and_answers_202(): void
    {
        $this->expect($this->jobs, 'enqueue')
            ->once()
            ->with(PluginInstallJobRepository::KIND_UPDATE, ['name' => 'phlix-plugin-orphan'], 'admin-1')
            ->andReturn('job-upd');
        $this->expect($this->audit, 'logPluginAction')
            ->once()
            ->with('admin-1', 'update', 'phlix-plugin-orphan', ['source' => 'ui', 'job_id' => 'job-upd']);
        $this->expect($this->loader, 'install')->never();

        $controller = $this->controller(
            [],
            static function (string $url, int $timeout): string {
                throw new \RuntimeException('cURL error 7: catalog repository [S62-LAUNDER-MARKER-9f3c]');
            },
        );

        $response = $controller->updatePlugin($this->makeRequest('admin-1'), ['name' => 'phlix-plugin-orphan']);

        $this->assertSame(202, $response->statusCode);
        $this->assertSame([
            'job' => ['id' => 'job-upd', 'kind' => 'update', 'state' => 'queued'],
        ], $this->decode($response->body));
        $this->assertStringNotContainsString('S62-LAUNDER-MARKER-9f3c', $response->body);
        $this->assertStringNotContainsString('could not be fetched', $response->body);
    }

    /**
     * Whole-fleet apply is O(1) request work: one enqueue, no updateAll walk
     * (phlix-server-plugins-017's other inline leg).
     */
    public function test_apply_updates_enqueues_an_update_all_job(): void
    {
        $this->expect($this->jobs, 'enqueue')
            ->once()
            ->with(PluginInstallJobRepository::KIND_UPDATE_ALL, [], 'admin-1')
            ->andReturn('job-all');
        $this->expect($this->audit, 'logPluginAction')
            ->once()
            ->with('admin-1', 'update_all', '*', ['source' => 'ui', 'job_id' => 'job-all']);
        $this->expect($this->loader, 'install')->never();

        $controller = $this->controller(
            [],
            static function (string $url, int $timeout): string {
                throw new \RuntimeException('updateAll must not run inline [S62-LAUNDER-MARKER-9f3c]');
            },
        );

        $response = $controller->applyUpdates($this->makeRequest('admin-1'), []);

        $this->assertSame(202, $response->statusCode);
        $this->assertSame([
            'job' => ['id' => 'job-all', 'kind' => 'update_all', 'state' => 'queued'],
        ], $this->decode($response->body));
        $this->assertStringNotContainsString('S62-LAUNDER-MARKER-9f3c', $response->body);
    }

    /**
     * @param array<string, string> $catalogBodies
     * @param (callable(string, int): string)|null $manifestFetcher Override for the
     *        update-check manifest fetcher (INFO-SERVER-62 pins pass a planted-
     *        prose thrower); defaults to one that fails every fetch.
     */
    private function controller(
        array $catalogBodies,
        ?callable $manifestFetcher = null,
        PluginInstallJobRepository|MockInterface|null $jobs = null,
    ): PluginCatalogController {
        if ($jobs !== null) {
            /** @psalm-suppress InvalidPropertyAssignmentValue -- Mockery return is the intersection at runtime */
            $this->jobs = $jobs;
        }
        $settings = $this->createMock(SettingsRepository::class);
        $settings->method('getEffective')->willReturnCallback(
            fn (string $key): mixed => $this->store[$key] ?? null,
        );
        $settings->method('set')->willReturnCallback(
            function (string $key, mixed $value, string $type): void {
                $this->store[$key] = $value;
            },
        );

        $service = new PluginCatalogService(
            $settings,
            static function (string $url, int $timeout) use ($catalogBodies): string {
                if (!array_key_exists($url, $catalogBodies)) {
                    throw new \RuntimeException('HTTP 404');
                }
                return $catalogBodies[$url];
            },
        );

        $updateFetcher = $manifestFetcher ?? static function (string $url, int $timeout) {
            throw new \RuntimeException('update fetch disabled');
        };

        $updates = new PluginUpdateService($this->loader, $service, $updateFetcher);

        return new PluginCatalogController($service, $this->loader, $this->audit, $updates, $this->jobs);
    }

    private function fixturePlugin(string $name, bool $enabled): InstalledPlugin
    {
        return new InstalledPlugin(
            id: 'id-' . $name,
            manifest: Manifest::fromArray([
                'name' => $name,
                'version' => '1.0.0',
                'phlix_min_server_version' => '0.10.0',
                'type' => 'metadata-provider',
                'entry' => 'Demo\\Plugin',
            ]),
            enabled: $enabled,
            installedAt: new DateTimeImmutable('2024-01-01 00:00:00'),
            settings: [],
            directory: '/tmp/' . $name,
        );
    }

    /**
     * @param array<string, mixed> $body
     */
    private function makeRequest(?string $userId, array $body = []): Request
    {
        $request = new Request();
        $request->method = 'POST';
        $request->path = '/api/v1/admin/plugins/catalog';
        $request->headers = [];
        $request->query = [];
        $request->body = $body;
        $request->files = [];
        $request->remoteIp = '127.0.0.1';
        $request->remotePort = 0;
        $request->protocol = 'HTTP/1.1';
        $request->queryString = '';
        $request->userId = $userId;
        return $request;
    }

    /**
     * Narrow Mockery's loose {@see \Mockery\LegacyMockInterface::shouldReceive()}
     * union return (Expectation|ExpectationInterface|HigherOrderMessage) down to
     * the {@see Expectation} API a single-method expectation exposes, so fluent
     * ->once()/->with() calls type-check under PHPStan. The runtime value is a
     * Mockery\CompositeExpectation that proxies those calls via __call(), hence
     * no native return type (which would reject the concrete runtime class).
     *
     * @return Expectation
     */
    private function expect(MockInterface $mock, string $method)
    {
        /** @var Expectation $expectation */
        $expectation = $mock->shouldReceive($method);

        return $expectation;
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
}
