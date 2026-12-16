<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Catalog;

use DateTimeImmutable;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use Phlix\Admin\SettingsRepository;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Net\SsrfGuard;
use Phlix\Plugins\Catalog\PluginCatalogService;
use Phlix\Plugins\Catalog\PluginUpdateService;
use Phlix\Plugins\InstalledPlugin;
use Phlix\Plugins\Manifest;
use Phlix\Plugins\PluginLoader;
use Phlix\Tests\Unit\Plugins\MockeryExpectationTrait;
use PHPUnit\Framework\TestCase;

final class PluginUpdateServiceTest extends TestCase
{
    use MockeryPHPUnitIntegration;
    use MockeryExpectationTrait;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // Catalog fetch now SSRF-guards the resolved URL. Inject a deterministic
        // public resolver so the suite never performs a real DNS lookup.
        SsrfGuard::setResolver(static fn (string $host): array => ['93.184.216.34']);
    }

    #[\Override]
    protected function tearDown(): void
    {
        SsrfGuard::reset();
        foreach ($this->capturedLoggerDirs as $dir) {
            foreach (glob($dir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
        $this->capturedLoggerDirs = [];
        LoggerFactory::reset();
        // PHPUnit 12.5.50 captures error_log per test: leave the factory
        // configured (repo handlers) instead of bare, so a later resolve in
        // this child never fires the once-014 belt notice as test output.
        \Phlix\Common\Logger\LoggerFactory::init(dirname(__DIR__, 4) . '/config/logger.php');
        parent::tearDown();
    }

    private const DEFAULT_SOURCE = 'https://github.com/detain/phlix-plugins';
    // SV-S2b: the official catalog now resolves to a PINNED ref, not HEAD.
    private const CATALOG_RAW = 'https://raw.githubusercontent.com/detain/phlix-plugins/'
        . \Phlix\Plugins\Catalog\CatalogSourceResolver::OFFICIAL_PINNED_REF . '/plugins.json';
    private const ANIDB_REPO = 'https://github.com/detain/phlix-plugin-anidb';
    private const ANIDB_MANIFEST_RAW = 'https://raw.githubusercontent.com/detain/phlix-plugin-anidb/HEAD/plugin.json';

    /** @var list<string> Captured-logger scratch dirs (INFO-SERVER-62 log pins). */
    private array $capturedLoggerDirs = [];

    /**
     * Planted transport prose for the INFO-SERVER-62 pins: shaped like the real
     * thing (cURL failure embedding the upstream URL) and carrying one unique
     * marker string — the whole laundering law is that this prose reaches the
     * PLUGINS log and NEVER a client-visible string.
     */
    private const TRANSPORT_PROSE = 'cURL error 7: Failed to connect to the catalog repository '
        . '[S62-LAUNDER-MARKER-9f3c] at ' . self::ANIDB_MANIFEST_RAW;

    /**
     * The byte-identical client-facing string for a transport failure:
     * checkUpdates' own row prefix + the service's fixed curated copy. Any
     * rewording of either half must be a DELIBERATE contract change that
     * rotates this pin — that is the point (the estate's pin-a-cure law).
     */
    private const CURATED_ROW_ERROR = 'Could not read the latest version: '
        . 'The plugin manifest could not be fetched from its catalog repository.';

    /** A catalog listing one plugin (anidb). */
    private function catalogBody(): string
    {
        return json_encode([
            'name' => 'Official',
            'plugins' => [
                ['name' => 'phlix-plugin-anidb', 'repo' => self::ANIDB_REPO],
            ],
        ], JSON_THROW_ON_ERROR);
    }

    private function catalogService(): PluginCatalogService
    {
        $settings = $this->createMock(SettingsRepository::class);
        $settings->method('getEffective')->willReturnCallback(
            fn (string $key): mixed => $key === PluginCatalogService::KEY_DEFAULT_SOURCE ? self::DEFAULT_SOURCE : null,
        );
        return new PluginCatalogService(
            $settings,
            fn (string $url, int $t): string => $url === self::CATALOG_RAW
                ? $this->catalogBody()
                : throw new \RuntimeException("unexpected catalog fetch: $url"),
        );
    }

    /**
     * @param array<string,string> $manifests Map of manifest-raw-url → body.
     */
    private function service(PluginLoader $loader, array $manifests): PluginUpdateService
    {
        return new PluginUpdateService(
            $loader,
            $this->catalogService(),
            function (string $url, int $t) use ($manifests): string {
                if (!array_key_exists($url, $manifests)) {
                    throw new \RuntimeException("HTTP 404: $url");
                }
                return $manifests[$url];
            },
        );
    }

    private function installed(string $name, string $version): InstalledPlugin
    {
        return new InstalledPlugin(
            id: 'id-' . $name,
            manifest: Manifest::fromArray([
                'name' => $name,
                'version' => $version,
                'phlix_min_server_version' => '0.10.0',
                'type' => 'metadata-provider',
                'entry' => 'Demo\\Plugin',
            ]),
            enabled: true,
            installedAt: new DateTimeImmutable('2024-01-01 00:00:00'),
            settings: [],
            directory: '/tmp/' . $name,
        );
    }

    public function test_reports_an_available_update(): void
    {
        /** @var PluginLoader&MockInterface $loader */
        $loader = Mockery::mock(PluginLoader::class);
        $this->expect($loader, 'listInstalled')->andReturn([$this->installed('phlix-plugin-anidb', '0.1.0')]);

        $svc = $this->service($loader, [
            self::ANIDB_MANIFEST_RAW => json_encode(['version' => '0.2.0'], JSON_THROW_ON_ERROR),
        ]);

        $result = $svc->checkUpdates();
        self::assertSame(1, $result['available']);
        $row = $result['updates'][0];
        self::assertSame('phlix-plugin-anidb', $row['name']);
        self::assertSame('0.1.0', $row['installed_version']);
        self::assertSame('0.2.0', $row['latest_version']);
        self::assertTrue($row['update_available']);
        self::assertTrue($row['checkable']);
        self::assertSame(self::ANIDB_REPO, $row['repo']);
    }

    public function test_reports_up_to_date(): void
    {
        /** @var PluginLoader&MockInterface $loader */
        $loader = Mockery::mock(PluginLoader::class);
        $this->expect($loader, 'listInstalled')->andReturn([$this->installed('phlix-plugin-anidb', '0.2.0')]);

        $svc = $this->service($loader, [
            self::ANIDB_MANIFEST_RAW => json_encode(['version' => '0.2.0'], JSON_THROW_ON_ERROR),
        ]);

        $result = $svc->checkUpdates();
        self::assertSame(0, $result['available']);
        self::assertFalse($result['updates'][0]['update_available']);
    }

    public function test_marks_not_in_catalog_as_uncheckable(): void
    {
        /** @var PluginLoader&MockInterface $loader */
        $loader = Mockery::mock(PluginLoader::class);
        $this->expect($loader, 'listInstalled')->andReturn([$this->installed('phlix-plugin-orphan', '1.0.0')]);

        $result = $this->service($loader, [])->checkUpdates();
        $row = $result['updates'][0];
        self::assertFalse($row['checkable']);
        self::assertFalse($row['update_available']);
        self::assertNotNull($row['error']);
    }

    public function test_manifest_fetch_failure_is_isolated(): void
    {
        /** @var PluginLoader&MockInterface $loader */
        $loader = Mockery::mock(PluginLoader::class);
        $this->expect($loader, 'listInstalled')->andReturn([$this->installed('phlix-plugin-anidb', '0.1.0')]);

        // No manifest body for the repo → the fetch throws, captured per-row.
        $result = $this->service($loader, [])->checkUpdates();
        $row = $result['updates'][0];
        self::assertTrue($row['checkable']);
        self::assertNull($row['latest_version']);
        self::assertFalse($row['update_available']);
        self::assertNotNull($row['error']);
    }

    public function test_update_reinstalls_from_the_catalog_repo(): void
    {
        /** @var PluginLoader&MockInterface $loader */
        $loader = Mockery::mock(PluginLoader::class);
        $this->expect($loader, 'listInstalled')->andReturn([$this->installed('phlix-plugin-anidb', '0.1.0')]);
        $manifest = Manifest::fromArray([
            'name' => 'phlix-plugin-anidb',
            'version' => '0.2.0',
            'phlix_min_server_version' => '0.10.0',
            'type' => 'metadata-provider',
            'entry' => 'Demo\\Plugin',
        ]);
        // SV-B2: the un-pinned catalog entry resolves to [null, null], so the
        // reinstall threads a null pin (stays on the SV-S2b default-deny path).
        $this->expect($loader, 'install')->once()->with(self::ANIDB_REPO, null, null, true)->andReturn($manifest);

        $result = $this->service($loader, [])->update('phlix-plugin-anidb');
        self::assertSame('0.2.0', $result->version);
    }

    public function test_update_threads_the_catalog_pin_for_a_pinned_entry(): void
    {
        // SV-B2: when the catalog entry is pinned (schemaVersion 2), update()
        // must forward [artifactSha256, ref] into PluginLoader::install so the
        // reinstall clears the SV-S2b default-deny.
        $sha = str_repeat('a', 64);
        $ref = str_repeat('b', 40);

        $settings = $this->createMock(SettingsRepository::class);
        $settings->method('getEffective')->willReturnCallback(
            fn (string $key): mixed => $key === PluginCatalogService::KEY_DEFAULT_SOURCE
                ? self::DEFAULT_SOURCE
                : null,
        );
        $catalogBody = json_encode([
            'name' => 'Official',
            'plugins' => [
                [
                    'name' => 'phlix-plugin-anidb',
                    'repo' => self::ANIDB_REPO,
                    'ref' => $ref,
                    'artifactSha256' => $sha,
                ],
            ],
        ], JSON_THROW_ON_ERROR);
        $catalog = new PluginCatalogService(
            $settings,
            fn (string $url, int $t): string => $url === self::CATALOG_RAW
                ? $catalogBody
                : throw new \RuntimeException("unexpected catalog fetch: $url"),
        );

        /** @var PluginLoader&MockInterface $loader */
        $loader = Mockery::mock(PluginLoader::class);
        $this->expect($loader, 'listInstalled')->andReturn([$this->installed('phlix-plugin-anidb', '0.1.0')]);
        $manifest = Manifest::fromArray([
            'name' => 'phlix-plugin-anidb',
            'version' => '0.2.0',
            'phlix_min_server_version' => '0.10.0',
            'type' => 'metadata-provider',
            'entry' => 'Demo\\Plugin',
        ]);
        $this->expect($loader, 'install')->once()->with(self::ANIDB_REPO, $sha, $ref, true)->andReturn($manifest);

        $svc = new PluginUpdateService(
            $loader,
            $catalog,
            static function (string $u, int $t) {
                throw new \RuntimeException('no manifest fetch');
            },
        );
        $result = $svc->update('phlix-plugin-anidb');
        self::assertSame('0.2.0', $result->version);
    }

    public function test_update_throws_when_not_in_catalog(): void
    {
        /** @var PluginLoader&MockInterface $loader */
        $loader = Mockery::mock(PluginLoader::class);
        $this->expect($loader, 'listInstalled')->andReturn([]);
        $loader->shouldNotReceive('install');

        $this->expectException(\RuntimeException::class);
        $this->service($loader, [])->update('phlix-plugin-orphan');
    }

    public function test_update_all_updates_only_outdated_plugins(): void
    {
        /** @var PluginLoader&MockInterface $loader */
        $loader = Mockery::mock(PluginLoader::class);
        $this->expect($loader, 'listInstalled')->andReturn([$this->installed('phlix-plugin-anidb', '0.1.0')]);
        $manifest = Manifest::fromArray([
            'name' => 'phlix-plugin-anidb',
            'version' => '0.2.0',
            'phlix_min_server_version' => '0.10.0',
            'type' => 'metadata-provider',
            'entry' => 'Demo\\Plugin',
        ]);
        // SV-B2: the un-pinned catalog entry resolves to [null, null], so the
        // reinstall threads a null pin (stays on the SV-S2b default-deny path).
        $this->expect($loader, 'install')->once()->with(self::ANIDB_REPO, null, null, true)->andReturn($manifest);

        $svc = $this->service($loader, [
            self::ANIDB_MANIFEST_RAW => json_encode(['version' => '0.2.0'], JSON_THROW_ON_ERROR),
        ]);
        $result = $svc->updateAll();
        self::assertCount(1, $result['updated']);
        self::assertSame('phlix-plugin-anidb', $result['updated'][0]['name']);
        self::assertSame([], $result['failed']);
    }

    /**
     * S-server-plugins-09: every catalog read of the update service
     * (checkUpdates, and the update() legs' repoByName + pinFor) fans out
     * through ONE aggregate fetch per TTL window — the counting fetcher must
     * see the catalog URL exactly once across three cache-consuming legs,
     * while the per-repo manifest fetches (a separate transport with no
     * cache obligation) still run each time.
     */
    public function test_catalog_reads_fan_out_once_per_ttl_window(): void
    {
        $catalogCalls = 0;
        $settings = $this->createMock(SettingsRepository::class);
        $settings->method('getEffective')->willReturnCallback(
            fn (string $key): mixed => $key === PluginCatalogService::KEY_DEFAULT_SOURCE
                ? self::DEFAULT_SOURCE
                : null,
        );
        $catalog = new PluginCatalogService(
            $settings,
            function (string $url, int $t) use (&$catalogCalls): string {
                $catalogCalls++;

                return $url === self::CATALOG_RAW
                    ? $this->catalogBody()
                    : throw new \RuntimeException("unexpected catalog fetch: $url");
            },
        );

        /** @var PluginLoader&MockInterface $loader */
        $loader = Mockery::mock(PluginLoader::class);
        $this->expect($loader, 'listInstalled')->andReturn([$this->installed('phlix-plugin-anidb', '0.1.0')]);
        $manifest = Manifest::fromArray([
            'name' => 'phlix-plugin-anidb',
            'version' => '0.2.0',
            'phlix_min_server_version' => '0.10.0',
            'type' => 'metadata-provider',
            'entry' => 'Demo\\Plugin',
        ]);
        $this->expect($loader, 'install')->once()->with(self::ANIDB_REPO, null, null, true)->andReturn($manifest);

        $svc = new PluginUpdateService(
            $loader,
            $catalog,
            fn (string $url, int $t): string => $url === self::ANIDB_MANIFEST_RAW
                ? json_encode(['version' => '0.2.0'], JSON_THROW_ON_ERROR)
                : throw new \RuntimeException("unexpected manifest fetch: $url"),
        );

        self::assertSame(1, $svc->checkUpdates()['available']);
        self::assertSame(1, $catalogCalls, 'the first aggregate is the only fan-out');

        self::assertSame(1, $svc->checkUpdates()['available']);
        self::assertSame(1, $catalogCalls, 'a second check within the TTL must not re-fan the catalog');

        self::assertSame('0.2.0', $svc->update('phlix-plugin-anidb')->version);
        self::assertSame(1, $catalogCalls, 'the update legs (repoByName + pinFor) read the cached aggregate too');
    }

    // ------------------------------------------------------------------
    // INFO-SERVER-62 teeth (review server__secaudit / srvtail-R1, 2026-11-04):
    // fetchLatestVersion()'s transport-failure rethrow used to carry
    // $e->getMessage() — upstream-URL prose — which checkUpdates() echoed into
    // the row a client reads. The cure answers the byte-identical curated copy
    // and routes the REAL prose to the PLUGINS log only. Red at the parent arm
    // BOTH directions (prose in row / no log record); the pre-existing pins
    // (assertNotNull($row['error'])) could not see either direction — which is
    // why the R1 review filed this as a Major.
    // ------------------------------------------------------------------

    /**
     * Service whose manifest fetcher fails with the planted transport prose
     * while the catalog itself resolves (so the row is `checkable`).
     */
    private function launderingService(PluginLoader $loader): PluginUpdateService
    {
        return new PluginUpdateService(
            $loader,
            $this->catalogService(),
            static function (string $url, int $timeout): string {
                throw new \RuntimeException(self::TRANSPORT_PROSE);
            },
        );
    }

    /**
     * Estate captured-logger seam (the aa57aaca/87616b0f idiom): a temp logger
     * config routed to a stream file so the test asserts exactly what the
     * PLUGINS channel received. Scratch dir tracked for tearDown cleanup.
     */
    private function capturePluginsLog(): string
    {
        LoggerFactory::reset();
        // PHPUnit 12.5.50 captures error_log per test: leave the factory
        // configured (repo handlers) instead of bare, so a later resolve in
        // this child never fires the once-014 belt notice as test output.
        \Phlix\Common\Logger\LoggerFactory::init(dirname(__DIR__, 4) . '/config/logger.php');
        $dir = sys_get_temp_dir() . '/phlix_s62_log_' . uniqid('', true);
        mkdir($dir, 0700, true);
        $this->capturedLoggerDirs[] = $dir;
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

        return $logPath;
    }

    public function test_transport_failure_row_carries_the_curated_copy_and_never_the_exception_prose(): void
    {
        /** @var PluginLoader&MockInterface $loader */
        $loader = Mockery::mock(PluginLoader::class);
        $this->expect($loader, 'listInstalled')->andReturn([$this->installed('phlix-plugin-anidb', '0.1.0')]);

        $result = $this->launderingService($loader)->checkUpdates();
        $row = $result['updates'][0];

        self::assertTrue($row['checkable']);
        self::assertNull($row['latest_version']);
        self::assertFalse($row['update_available']);
        // The whole laundering law in one line: the row carries the byte-
        // identical curated copy — NEVER the transport exception's prose.
        self::assertSame(self::CURATED_ROW_ERROR, $row['error']);
        self::assertStringNotContainsString('S62-LAUNDER-MARKER-9f3c', (string) $row['error']);
    }

    public function test_transport_failure_routes_the_real_prose_to_the_plugins_log_only(): void
    {
        $logPath = $this->capturePluginsLog();

        /** @var PluginLoader&MockInterface $loader */
        $loader = Mockery::mock(PluginLoader::class);
        $this->expect($loader, 'listInstalled')->andReturn([$this->installed('phlix-plugin-anidb', '0.1.0')]);

        $result = $this->launderingService($loader)->checkUpdates();
        $row = $result['updates'][0];

        // Log half of the law: the real cause (message + class + repo) is
        // preserved on the PLUGINS channel — a cure that silently deleted the
        // diagnostic would stay invisible to the row-only pin, so both halves
        // need teeth.
        self::assertFileExists($logPath, 'the transport failure logged nothing at all');
        $log = (string) file_get_contents($logPath);
        self::assertStringContainsString('plugins.ERROR: Plugin manifest fetch failed', $log);
        self::assertStringContainsString('S62-LAUNDER-MARKER-9f3c', $log);
        self::assertStringContainsString('phlix-plugin-anidb', $log);
        // And it stays log-ONLY: the client-facing row never carries it.
        self::assertStringNotContainsString('S62-LAUNDER-MARKER-9f3c', (string) $row['error']);
    }

    /**
     * phlix-server-plugins-002: a hostile catalog entry whose repo resolves to
     * the cloud-metadata link-local address is refused at the guard BEFORE the
     * fetcher is even invoked — no socket opens — the row carries only the
     * curated copy while the refusal detail stays on the PLUGINS log.
     */
    public function test_check_updates_refuses_link_local_catalog_repo_before_any_fetch(): void
    {
        $logPath = $this->capturePluginsLog();

        /** @var PluginLoader&MockInterface $loader */
        $loader = Mockery::mock(PluginLoader::class);
        $this->expect($loader, 'listInstalled')->andReturn([$this->installed('phlix-plugin-anidb', '0.1.0')]);

        $settings = $this->createMock(SettingsRepository::class);
        $settings->method('getEffective')->willReturnCallback(
            fn (string $key): mixed => $key === PluginCatalogService::KEY_DEFAULT_SOURCE ? self::DEFAULT_SOURCE : null,
        );
        $catalogBody = json_encode([
            'name' => 'Hostile',
            'plugins' => [
                ['name' => 'phlix-plugin-anidb', 'repo' => 'http://169.254.169.254/latest.zip'],
            ],
        ], JSON_THROW_ON_ERROR);
        $catalog = new PluginCatalogService(
            $settings,
            fn (string $url, int $t): string => $url === self::CATALOG_RAW
                ? $catalogBody
                : throw new \RuntimeException("unexpected catalog fetch: $url"),
        );

        $fetcherInvoked = false;
        $svc = new PluginUpdateService(
            $loader,
            $catalog,
            function (string $url, int $t) use (&$fetcherInvoked): string {
                $fetcherInvoked = true;

                throw new \RuntimeException("must never fetch: $url");
            },
        );

        $result = $svc->checkUpdates();
        $row = $result['updates'][0];

        self::assertFalse($fetcherInvoked, 'the catalog guard must refuse before the fetcher is invoked');
        self::assertSame(self::CURATED_ROW_ERROR, $row['error']);
        self::assertStringNotContainsString('169.254.169.254', (string) $row['error']);

        $log = (string) file_get_contents($logPath);
        self::assertStringContainsString('plugins.ERROR: Plugin catalog source refused', $log);
        self::assertStringContainsString('169.254.169.254', $log);
    }

    /**
     * phlix-server-plugins-002: a catalog entry using a LOCAL scheme (file://)
     * for its repo is refused outright — catalog content never reads the
     * server's filesystem.
     */
    public function test_check_updates_refuses_file_scheme_catalog_repo(): void
    {
        $logPath = $this->capturePluginsLog();

        /** @var PluginLoader&MockInterface $loader */
        $loader = Mockery::mock(PluginLoader::class);
        $this->expect($loader, 'listInstalled')->andReturn([$this->installed('phlix-plugin-anidb', '0.1.0')]);

        $settings = $this->createMock(SettingsRepository::class);
        $settings->method('getEffective')->willReturnCallback(
            fn (string $key): mixed => $key === PluginCatalogService::KEY_DEFAULT_SOURCE ? self::DEFAULT_SOURCE : null,
        );
        $catalogBody = json_encode([
            'name' => 'Hostile',
            'plugins' => [
                ['name' => 'phlix-plugin-anidb', 'repo' => 'file:///tmp/evil-catalog.zip'],
            ],
        ], JSON_THROW_ON_ERROR);
        $catalog = new PluginCatalogService(
            $settings,
            fn (string $url, int $t): string => $url === self::CATALOG_RAW
                ? $catalogBody
                : throw new \RuntimeException("unexpected catalog fetch: $url"),
        );

        $fetcherInvoked = false;
        $svc = new PluginUpdateService(
            $loader,
            $catalog,
            function (string $url, int $t) use (&$fetcherInvoked): string {
                $fetcherInvoked = true;

                throw new \RuntimeException("must never fetch: $url");
            },
        );

        $result = $svc->checkUpdates();
        $row = $result['updates'][0];

        self::assertFalse($fetcherInvoked, 'a local scheme must be refused before the fetcher is invoked');
        self::assertSame(self::CURATED_ROW_ERROR, $row['error']);

        $log = (string) file_get_contents($logPath);
        self::assertStringContainsString('plugins.ERROR: Plugin catalog source refused', $log);
        self::assertStringContainsString('local or unsupported scheme: file', $log);
    }

    // ------------------------------------------------------------------
    // phlix-server-plugins-006 teeth: version parity between the check and the
    // install for catalog-PINNED entries. The historic check compared the repo
    // HEAD's plugin.json while the install ran at the pinned ref, so a repo
    // whose HEAD moved past the pin produced (a) a permanent phantom "update
    // available" that never cleared, (b) a same-bytes reinstall on every poll,
    // and (c) an updateAll row recording a version no install ever produced.
    // The fix: a pinned entry is checked against the version the catalog
    // declares at that ref (no fetch at all); 'to' comes from the manifest
    // install() returned; an equal pin short-circuits to zero reinstall.
    // ------------------------------------------------------------------

    /** Pin the check-leg and the install-leg must agree on (pinFor semantics). */
    private const PIN_SHA = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';
    private const PIN_REF = 'bbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb';

    /**
     * Catalog body whose anidb entry is PINNED (ref + artifactSha256) and
     * declares $declaredVersion at that ref. Pass null to omit the version key
     * entirely — the honest pin-without-declared-version shape.
     */
    private function pinnedCatalogBody(?string $declaredVersion): string
    {
        $entry = [
            'name' => 'phlix-plugin-anidb',
            'repo' => self::ANIDB_REPO,
            'ref' => self::PIN_REF,
            'artifactSha256' => self::PIN_SHA,
        ];
        if ($declaredVersion !== null) {
            $entry['version'] = $declaredVersion;
        }
        return json_encode(['name' => 'Official', 'plugins' => [$entry]], JSON_THROW_ON_ERROR);
    }

    private function manifestNamed(string $version): Manifest
    {
        return Manifest::fromArray([
            'name' => 'phlix-plugin-anidb',
            'version' => $version,
            'phlix_min_server_version' => '0.10.0',
            'type' => 'metadata-provider',
            'entry' => 'Demo\\Plugin',
        ]);
    }

    /**
     * Update service over a PINNED catalog declaring $declaredVersion. The
     * manifest fetcher defaults to one that THROWS — a pinned check must never
     * touch the network, and every test that needs to witness a HEAD call
     * passes its own recording fetcher.
     */
    private function pinnedService(
        PluginLoader $loader,
        ?string $declaredVersion,
        ?callable $fetcher = null,
    ): PluginUpdateService {
        $settings = $this->createMock(SettingsRepository::class);
        $settings->method('getEffective')->willReturnCallback(
            fn (string $key): mixed => $key === PluginCatalogService::KEY_DEFAULT_SOURCE ? self::DEFAULT_SOURCE : null,
        );
        $body = $this->pinnedCatalogBody($declaredVersion);
        $catalog = new PluginCatalogService(
            $settings,
            fn (string $url, int $t): string => $url === self::CATALOG_RAW
                ? $body
                : throw new \RuntimeException("unexpected catalog fetch: $url"),
        );

        return new PluginUpdateService(
            $loader,
            $catalog,
            $fetcher ?? static function (string $url, int $t): string {
                throw new \RuntimeException("pinned entries must never fetch a manifest: $url");
            },
        );
    }

    public function test_pinned_entry_check_uses_the_declared_version_and_never_fetches_head(): void
    {
        /** @var PluginLoader&MockInterface $loader */
        $loader = Mockery::mock(PluginLoader::class);
        $this->expect($loader, 'listInstalled')->andReturn([$this->installed('phlix-plugin-anidb', '0.1.0')]);

        // The catalog pins 0.2.0; repo HEAD has already moved to 0.3.0. The
        // advertised version must be the PIN's 0.2.0 — an update installs the
        // pin, never HEAD — and no manifest fetch may run at all.
        $headFetches = [];
        $svc = $this->pinnedService($loader, '0.2.0', function (string $url, int $t) use (&$headFetches): string {
            $headFetches[] = $url;

            return json_encode(['version' => '0.3.0'], JSON_THROW_ON_ERROR);
        });

        $result = $svc->checkUpdates();
        $row = $result['updates'][0];

        self::assertSame([], $headFetches, 'a pinned entry is checked against the catalog pin, never a HEAD fetch');
        self::assertTrue($row['checkable']);
        self::assertSame('0.2.0', $row['latest_version']);
        self::assertTrue($row['update_available']);
        self::assertSame(1, $result['available']);
        self::assertNull($row['error']);
    }

    public function test_pinned_entry_at_the_pinned_version_is_not_phantom_outdated(): void
    {
        /** @var PluginLoader&MockInterface $loader */
        $loader = Mockery::mock(PluginLoader::class);
        // Installed AT the pin while HEAD drifted to 0.3.0: the historic check
        // reported an update forever; the parity law says the install target
        // (the pin) already equals what is installed.
        $this->expect($loader, 'listInstalled')->andReturn([$this->installed('phlix-plugin-anidb', '0.2.0')]);

        $svc = $this->pinnedService($loader, '0.2.0', static function (string $u, int $t): string {
            throw new \RuntimeException('no fetch');
        });

        $result = $svc->checkUpdates();
        $row = $result['updates'][0];

        self::assertSame(0, $result['available']);
        self::assertFalse($row['update_available']);
        self::assertSame('0.2.0', $row['latest_version']);
    }

    public function test_phantom_update_clears_after_one_update(): void
    {
        /** @var PluginLoader&MockInterface $loader */
        $loader = Mockery::mock(PluginLoader::class);

        $state = [$this->installed('phlix-plugin-anidb', '0.1.0')];
        $this->expect($loader, 'listInstalled')->andReturnUsing(static function () use (&$state): array {
            return $state;
        });
        $this->expect($loader, 'install')->once()
            ->with(self::ANIDB_REPO, self::PIN_SHA, self::PIN_REF, true)
            ->andReturnUsing(function () use (&$state): Manifest {
                $state = [$this->installed('phlix-plugin-anidb', '0.2.0')];

                return $this->manifestNamed('0.2.0');
            });

        // HEAD is at 0.3.0 — unreachable by a pinned update by construction.
        $svc = $this->pinnedService($loader, '0.2.0', static function (string $u, int $t): string {
            throw new \RuntimeException('no fetch');
        });

        $before = $svc->checkUpdates();
        self::assertSame(1, $before['available']);
        self::assertTrue($before['updates'][0]['update_available']);

        $result = $svc->updateAll();
        self::assertSame(
            [['name' => 'phlix-plugin-anidb', 'from' => '0.1.0', 'to' => '0.2.0']],
            $result['updated'],
        );
        self::assertSame([], $result['failed']);

        $after = $svc->checkUpdates();
        self::assertSame(0, $after['available'], 'the update-available flag must clear once the pin is installed');
        self::assertFalse($after['updates'][0]['update_available']);
        self::assertNull($after['updates'][0]['error']);
    }

    public function test_updated_row_records_the_actually_installed_version(): void
    {
        /** @var PluginLoader&MockInterface $loader */
        $loader = Mockery::mock(PluginLoader::class);
        $this->expect($loader, 'listInstalled')->andReturn([$this->installed('phlix-plugin-anidb', '0.1.0')]);
        // The catalog DECLARES 0.2.0 at the pin but the bytes that install
        // report 0.2.1: the audit row must carry what landed, never what the
        // check merely advertised (the historic row echoed latest_version).
        $this->expect($loader, 'install')->once()
            ->with(self::ANIDB_REPO, self::PIN_SHA, self::PIN_REF, true)
            ->andReturn($this->manifestNamed('0.2.1'));

        $result = $this->pinnedService($loader, '0.2.0')->updateAll();

        self::assertSame('0.2.1', $result['updated'][0]['to']);
        self::assertSame('0.1.0', $result['updated'][0]['from']);
        self::assertSame([], $result['failed']);
    }

    public function test_equal_pinned_version_short_circuits_to_zero_reinstall(): void
    {
        /** @var PluginLoader&MockInterface $loader */
        $loader = Mockery::mock(PluginLoader::class);
        $this->expect($loader, 'listInstalled')->andReturn([$this->installed('phlix-plugin-anidb', '0.2.0')]);
        // The acceptance clause: an equal pinned version reinstalls NOTHING —
        // neither via updateAll (check finds nothing) nor via a direct update()
        // (the pinned artifact is digest-immutable, so it can bring no change).
        $loader->shouldNotReceive('install');

        $svc = $this->pinnedService($loader, '0.2.0');

        self::assertSame(0, $svc->checkUpdates()['available']);

        $all = $svc->updateAll();
        self::assertSame([], $all['updated']);
        self::assertSame([], $all['failed']);

        $manifest = $svc->update('phlix-plugin-anidb');
        self::assertSame('0.2.0', $manifest->version);
    }

    public function test_unpinned_entry_never_short_circuits_an_explicit_update(): void
    {
        /** @var PluginLoader&MockInterface $loader */
        $loader = Mockery::mock(PluginLoader::class);
        $this->expect($loader, 'listInstalled')->andReturn([$this->installed('phlix-plugin-anidb', '0.2.0')]);
        // Un-pinned entries install a MOVING HEAD: equal version strings do not
        // short-circuit an operator-requested refresh (the churn the fix
        // removes is the PINNED same-bytes reinstall, not deliberate refresh).
        $this->expect($loader, 'install')->once()
            ->with(self::ANIDB_REPO, null, null, true)
            ->andReturn($this->manifestNamed('0.2.0'));

        $svc = $this->service($loader, [
            self::ANIDB_MANIFEST_RAW => json_encode(['version' => '0.2.0'], JSON_THROW_ON_ERROR),
        ]);

        self::assertSame(0, $svc->checkUpdates()['available']);
        self::assertSame('0.2.0', $svc->update('phlix-plugin-anidb')->version);
    }

    public function test_pinned_entry_without_a_declared_version_reports_the_gap_honestly(): void
    {
        /** @var PluginLoader&MockInterface $loader */
        $loader = Mockery::mock(PluginLoader::class);
        $this->expect($loader, 'listInstalled')->andReturn([$this->installed('phlix-plugin-anidb', '0.1.0')]);

        // Catalog omits the version at the pin: no honest comparison exists, so
        // the row ERRORS the check — it never falls back to a HEAD lie, and it
        // never flags an update the install could not satisfy.
        $svc = $this->pinnedService($loader, null);

        $result = $svc->checkUpdates();
        $row = $result['updates'][0];

        self::assertTrue($row['checkable']);
        self::assertNull($row['latest_version']);
        self::assertFalse($row['update_available']);
        self::assertSame(0, $result['available']);
        self::assertSame(
            'Could not read the latest version: the catalog pins this plugin to a ref but declares no version for it.',
            $row['error'],
        );
    }
}
