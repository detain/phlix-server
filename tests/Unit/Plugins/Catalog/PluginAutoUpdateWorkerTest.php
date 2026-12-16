<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Catalog;

use DateTimeImmutable;
use Mockery;
use Mockery\Adapter\Phpunit\MockeryPHPUnitIntegration;
use Mockery\MockInterface;
use Phlix\Admin\SettingsRepository;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Common\Net\SsrfGuard;
use Phlix\Plugins\Catalog\PluginAutoUpdateWorker;
use Phlix\Plugins\Catalog\PluginCatalogService;
use Phlix\Plugins\Catalog\PluginInstallJobRepository;
use Phlix\Plugins\Catalog\PluginUpdateService;
use Phlix\Plugins\InstalledPlugin;
use Phlix\Plugins\Installer\InstallExecutionSeat;
use Phlix\Plugins\Manifest;
use Phlix\Plugins\PluginLoader;
use Phlix\Tests\Unit\Plugins\MockeryExpectationTrait;
use PHPUnit\Framework\TestCase;

final class PluginAutoUpdateWorkerTest extends TestCase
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
        parent::tearDown();
    }

    private const DEFAULT_SOURCE = 'https://github.com/detain/phlix-plugins';
    // SV-S2b: the official catalog now resolves to a PINNED ref, not HEAD.
    private const CATALOG_RAW = 'https://raw.githubusercontent.com/detain/phlix-plugins/'
        . \Phlix\Plugins\Catalog\CatalogSourceResolver::OFFICIAL_PINNED_REF . '/plugins.json';
    private const ANIDB_REPO = 'https://github.com/detain/phlix-plugin-anidb';
    private const ANIDB_MANIFEST_RAW = 'https://raw.githubusercontent.com/detain/phlix-plugin-anidb/HEAD/plugin.json';

    /**
     * @param array<string,string> $catalogBodies
     */
    private function catalog(bool $autoUpdate, array $catalogBodies): PluginCatalogService
    {
        $settings = $this->createMock(SettingsRepository::class);
        $settings->method('getEffective')->willReturnCallback(
            fn (string $key): mixed => match ($key) {
                PluginCatalogService::KEY_AUTO_UPDATE => $autoUpdate,
                PluginCatalogService::KEY_DEFAULT_SOURCE => self::DEFAULT_SOURCE,
                default => null,
            },
        );
        return new PluginCatalogService(
            $settings,
            static function (string $url, int $t) use ($catalogBodies): string {
                if (!array_key_exists($url, $catalogBodies)) {
                    throw new \RuntimeException("HTTP 404: $url");
                }
                return $catalogBodies[$url];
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

    public function test_does_nothing_when_auto_update_is_off(): void
    {
        $catalog = $this->catalog(false, []);
        /** @var PluginLoader&MockInterface $loader */
        $loader = Mockery::mock(PluginLoader::class);
        // updateAll() is never reached, so the installed list is never read.
        $loader->shouldNotReceive('listInstalled');
        $loader->shouldNotReceive('install');

        $updates = new PluginUpdateService(
            $loader,
            $catalog,
            static function (string $u, int $t) {
                throw new \RuntimeException('should not fetch');
            },
        );
        $worker = new PluginAutoUpdateWorker($catalog, $updates, $this->createMock(StructuredLogger::class));

        $this->assertFalse($worker->runOnce());
    }

    public function test_applies_updates_when_enabled(): void
    {
        $catalogBody = json_encode([
            'name' => 'Official',
            'plugins' => [['name' => 'phlix-plugin-anidb', 'repo' => self::ANIDB_REPO]],
        ], JSON_THROW_ON_ERROR);

        $catalog = $this->catalog(true, [self::CATALOG_RAW => $catalogBody]);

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
        // SV-B2: un-pinned catalog entry → update threads a null pin.
        $this->expect($loader, 'install')->once()->with(self::ANIDB_REPO, null, null, true)->andReturn($manifest);

        $updates = new PluginUpdateService(
            $loader,
            $catalog,
            static fn (string $u, int $t): string => $u === self::ANIDB_MANIFEST_RAW
                ? json_encode(['version' => '0.2.0'], JSON_THROW_ON_ERROR)
                : throw new \RuntimeException("unexpected: $u"),
        );
        $worker = new PluginAutoUpdateWorker($catalog, $updates, $this->createMock(StructuredLogger::class));

        $this->assertTrue($worker->runOnce());
    }

    public function test_returns_false_when_enabled_but_all_up_to_date(): void
    {
        $catalogBody = json_encode([
            'name' => 'Official',
            'plugins' => [['name' => 'phlix-plugin-anidb', 'repo' => self::ANIDB_REPO]],
        ], JSON_THROW_ON_ERROR);

        $catalog = $this->catalog(true, [self::CATALOG_RAW => $catalogBody]);

        /** @var PluginLoader&MockInterface $loader */
        $loader = Mockery::mock(PluginLoader::class);
        $this->expect($loader, 'listInstalled')->andReturn([$this->installed('phlix-plugin-anidb', '0.2.0')]);
        $loader->shouldNotReceive('install');

        $updates = new PluginUpdateService(
            $loader,
            $catalog,
            static fn (string $u, int $t): string => json_encode(['version' => '0.2.0'], JSON_THROW_ON_ERROR),
        );
        $worker = new PluginAutoUpdateWorker($catalog, $updates, $this->createMock(StructuredLogger::class));

        $this->assertFalse($worker->runOnce());
    }

    // ------------------------------------------------------------------
    // S-server-plugins-06: queue drain. These jobs are the ONLY path an
    // admin install/update takes now (HTTP answers 202 + job id); the drain
    // is where every blocking leg executes — on this count=1 fork, inside
    // the marked InstallExecutionSeat, never on a serving worker.
    // ------------------------------------------------------------------

    /**
     * @param PluginInstallJobRepository&MockInterface $jobs
     * @param PluginLoader&MockInterface               $loader
     * @param PluginUpdateService                      $updates
     */
    private function drainWorker($jobs, $loader, PluginUpdateService $updates): PluginAutoUpdateWorker
    {
        return new PluginAutoUpdateWorker(
            $this->catalog(false, []),
            $updates,
            $this->createMock(StructuredLogger::class),
            $jobs,
            $loader,
        );
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function queuedJob(string $id, string $kind, array $payload): array
    {
        return ['id' => $id, 'kind' => $kind, 'payload' => $payload];
    }

    private function demoManifest(): Manifest
    {
        return Manifest::fromArray([
            'name' => 'phlix-plugin-demo',
            'version' => '1.0.0',
            'phlix_min_server_version' => '0.10.0',
            'type' => 'metadata-provider',
            'entry' => 'Demo\\Plugin',
        ]);
    }

    /**
     * A claimed install job runs the loader AND proves the seat: the assert
     * inside the leg is exactly what a serving HTTP worker would hit — the
     * drain must be open there or this test goes red.
     */
    public function test_drain_runs_an_install_job_on_the_marked_seat_and_marks_it_done(): void
    {
        /** @var PluginInstallJobRepository&MockInterface $jobs */
        $jobs = Mockery::mock(PluginInstallJobRepository::class);
        $this->expect($jobs, 'claimNext')
            ->andReturn(
                $this->queuedJob('j1', PluginInstallJobRepository::KIND_INSTALL, [
                    'url' => 'https://example.invalid/phlix-plugin-demo.tar.gz',
                    'sha' => 'sha-1',
                    'ref' => 'main',
                ]),
                null,
            );
        $this->expect($jobs, 'markDone')
            ->once()
            ->with('j1', ['plugin' => ['name' => 'phlix-plugin-demo', 'version' => '1.0.0']]);

        /** @var PluginLoader&MockInterface $loader */
        $loader = Mockery::mock(PluginLoader::class);
        $seatAtLeg = [];
        $this->expect($loader, 'install')
            ->once()
            ->with('https://example.invalid/phlix-plugin-demo.tar.gz', 'sha-1', 'main')
            ->andReturnUsing(function () use (&$seatAtLeg): Manifest {
                // S120 cure: RECORD here and assert outside — the old in-leg
                // assertTrue was swallowed by the drain's Throwable catch, the
                // exact escape the Assertion-Escape prober convicts (DEGRADED).
                $seatAtLeg[] = InstallExecutionSeat::isBlockingSeat();

                return $this->demoManifest();
            });

        $updates = new PluginUpdateService(
            $loader,
            $this->catalog(false, []),
            static fn (string $u, int $t): never => throw new \RuntimeException('fetch disabled'),
        );

        self::assertSame(1, $this->drainWorker($jobs, $loader, $updates)->drainQueue());
        self::assertSame(
            [true],
            $seatAtLeg,
            'The drain must open a marked install seat before running a leg.',
        );
    }

    public function test_drain_answers_a_missing_install_payload_without_touching_the_loader(): void
    {
        /** @var PluginInstallJobRepository&MockInterface $jobs */
        $jobs = Mockery::mock(PluginInstallJobRepository::class);
        $this->expect($jobs, 'claimNext')
            ->andReturn($this->queuedJob('j-no-url', PluginInstallJobRepository::KIND_INSTALL, []), null);
        $this->expect($jobs, 'markFailed')
            ->once()
            ->with('j-no-url', 'Plugin installation failed');

        /** @var PluginLoader&MockInterface $loader */
        $loader = Mockery::mock(PluginLoader::class);
        $loader->shouldNotReceive('install');

        $updates = new PluginUpdateService(
            $loader,
            $this->catalog(false, []),
            static fn (string $u, int $t): never => throw new \RuntimeException('fetch disabled'),
        );

        self::assertSame(1, $this->drainWorker($jobs, $loader, $updates)->drainQueue());
    }

    public function test_drain_without_a_loader_answers_the_wiring_error(): void
    {
        /** @var PluginInstallJobRepository&MockInterface $jobs */
        $jobs = Mockery::mock(PluginInstallJobRepository::class);
        $this->expect($jobs, 'claimNext')->andReturn(
            $this->queuedJob('j4', PluginInstallJobRepository::KIND_INSTALL, ['url' => 'https://example.invalid/p.tar.gz']),
            null,
        );
        $this->expect($jobs, 'markFailed')
            ->once()
            ->with('j4', 'Plugin installation failed');

        /** @var PluginLoader&MockInterface $loader */
        $loader = Mockery::mock(PluginLoader::class);
        $loader->shouldNotReceive('install');
        $updates = new PluginUpdateService(
            $loader,
            $this->catalog(false, []),
            static fn (string $u, int $t): never => throw new \RuntimeException('fetch disabled'),
        );

        $worker = new PluginAutoUpdateWorker(
            $this->catalog(false, []),
            $updates,
            $this->createMock(StructuredLogger::class),
            $jobs,
            null,
        );

        self::assertSame(1, $worker->drainQueue());
    }

    /**
     * INFO-SERVER-62 lineage: the byte-identical no-source curated copy proof
     * moved here from the controller suite with the inline 404 path — the job
     * row error must carry update()'s OWN copy, char for char.
     */
    public function test_drain_records_the_curated_no_source_copy_as_the_job_error(): void
    {
        /** @var PluginInstallJobRepository&MockInterface $jobs */
        $jobs = Mockery::mock(PluginInstallJobRepository::class);
        $this->expect($jobs, 'claimNext')
            ->andReturn(
                $this->queuedJob('j2', PluginInstallJobRepository::KIND_UPDATE, ['name' => 'phlix-plugin-orphan']),
                null,
            );
        $this->expect($jobs, 'markFailed')->once()->with(
            'j2',
            'Plugin "phlix-plugin-orphan" is not in any configured catalog, '
                . 'so it has no source to update from.',
        );

        /** @var PluginLoader&MockInterface $loader */
        $loader = Mockery::mock(PluginLoader::class);
        $loader->shouldNotReceive('install');

        $updates = new PluginUpdateService(
            $loader,
            $this->catalog(false, []),
            static fn (string $u, int $t): never => throw new \RuntimeException('fetch disabled'),
        );

        self::assertSame(1, $this->drainWorker($jobs, $loader, $updates)->drainQueue());
    }

    public function test_drain_answers_unknown_kinds_and_completes_update_all_rows(): void
    {
        /** @var PluginInstallJobRepository&MockInterface $jobs */
        $jobs = Mockery::mock(PluginInstallJobRepository::class);
        $this->expect($jobs, 'claimNext')->andReturn(
            $this->queuedJob('j3', 'bogus-kind', []),
            $this->queuedJob('j5', PluginInstallJobRepository::KIND_UPDATE_ALL, []),
            null,
        );
        $this->expect($jobs, 'markFailed')->once()->with('j3', 'Unknown plugin job kind "bogus-kind".');
        $this->expect($jobs, 'markDone')->once()->with('j5', ['updated' => [], 'failed' => []]);

        /** @var PluginLoader&MockInterface $loader */
        $loader = Mockery::mock(PluginLoader::class);
        $this->expect($loader, 'listInstalled')->andReturn([]);
        $loader->shouldNotReceive('install');

        $updates = new PluginUpdateService(
            $loader,
            $this->catalog(false, []),
            static fn (string $u, int $t): never => throw new \RuntimeException('fetch disabled'),
        );

        self::assertSame(2, $this->drainWorker($jobs, $loader, $updates)->drainQueue());
    }

    public function test_a_broken_claim_ends_the_tick_without_processing_anything(): void
    {
        /** @var PluginInstallJobRepository&MockInterface $jobs */
        $jobs = Mockery::mock(PluginInstallJobRepository::class);
        $this->expect($jobs, 'claimNext')
            ->andThrow(new \RuntimeException('plugin queue store unreachable'));
        $jobs->shouldNotReceive('markDone');
        $jobs->shouldNotReceive('markFailed');

        /** @var PluginLoader&MockInterface $loader */
        $loader = Mockery::mock(PluginLoader::class);
        $updates = new PluginUpdateService(
            $loader,
            $this->catalog(false, []),
            static fn (string $u, int $t): never => throw new \RuntimeException('fetch disabled'),
        );

        self::assertSame(0, $this->drainWorker($jobs, $loader, $updates)->drainQueue());
    }

    public function test_drain_is_a_no_op_when_no_queue_is_wired(): void
    {
        $catalog = $this->catalog(false, []);
        /** @var PluginLoader&MockInterface $loader */
        $loader = Mockery::mock(PluginLoader::class);
        $updates = new PluginUpdateService(
            $loader,
            $catalog,
            static fn (string $u, int $t): never => throw new \RuntimeException('fetch disabled'),
        );
        $worker = new PluginAutoUpdateWorker($catalog, $updates, $this->createMock(StructuredLogger::class));

        self::assertSame(0, $worker->drainQueue());
    }

    /**
     * The tick bound (MAX_JOBS_PER_DRAIN) is the worker's starvation defense:
     * a permanently back-fed queue must never pin one drain iteration beyond
     * the declared batch.
     */
    public function test_drain_stops_at_the_per_tick_batch_cap(): void
    {
        $claims = 0;

        /** @var PluginInstallJobRepository&MockInterface $jobs */
        $jobs = Mockery::mock(PluginInstallJobRepository::class);
        $this->expect($jobs, 'claimNext')->andReturnUsing(
            function () use (&$claims): array {
                $claims++;

                return $this->queuedJob('cap-' . $claims, PluginInstallJobRepository::KIND_UPDATE, ['name' => 'x']);
            },
        );
        $this->expect($jobs, 'markFailed')->andReturnNull();

        /** @var PluginLoader&MockInterface $loader */
        $loader = Mockery::mock(PluginLoader::class);
        $updates = new PluginUpdateService(
            $loader,
            $this->catalog(false, []),
            static fn (string $u, int $t): never => throw new \RuntimeException('fetch disabled'),
        );

        self::assertSame(16, $this->drainWorker($jobs, $loader, $updates)->drainQueue()); // mirror of private MAX_JOBS_PER_DRAIN
        self::assertSame(16, $claims);
    }

    /**
     * The whole-fleet sweep keeps its seat too: every leg updateAll() starts
     * inherits the marked seat from runOnce()'s runBlocking wrapper — proven
     * by RECORDING from inside a leg and asserting outside (S120 cure form),
     * the exact place a serving worker would
     * have starved before S-server-plugins-06.
     */
    public function test_the_sweep_runs_update_all_on_the_marked_seat(): void
    {
        $catalog = $this->catalog(true, []);

        /** @var PluginLoader&MockInterface $loader */
        $loader = Mockery::mock(PluginLoader::class);
        $seatAtSweep = [];
        $this->expect($loader, 'listInstalled')->andReturnUsing(
            function () use (&$seatAtSweep): array {
                // S120 cure: RECORD here and assert outside — the old in-leg
                // assertTrue was swallowed by runOnce()'s Throwable catch, the
                // exact escape the Assertion-Escape prober convicts (VACUOUS:
                // tripwire ran, test stayed green).
                $seatAtSweep[] = InstallExecutionSeat::isBlockingSeat();

                return [];
            },
        );

        $updates = new PluginUpdateService(
            $loader,
            $catalog,
            static fn (string $u, int $t): never => throw new \RuntimeException('fetch disabled'),
        );

        $worker = new PluginAutoUpdateWorker($catalog, $updates, $this->createMock(StructuredLogger::class));

        // Zero installed rows -> nothing to update -> false, but only AFTER
        // the in-leg seat recording above has been exercised.
        self::assertFalse($worker->runOnce());
        self::assertSame(
            [true],
            $seatAtSweep,
            'runOnce() must open a marked install seat before the sweep legs run.',
        );
    }

    // ------------------------------------------------------------------
    // S-server-plugins-09: the worker owns the catalog refresh. The sweep
    // and the update job kinds force ONE fresh fan-out even through a warm
    // TTL cache; the update legs themselves (repoByName/pinFor) read back
    // from that same fan-out, so a warm process proves the refresh with
    // exactly +1 catalog fetch. Install jobs never touch the catalog.
    // ------------------------------------------------------------------

    /**
     * A counting catalog double: the fetcher maps CATALOG_RAW → body and
     * tallies every fan, everything else 404s like the base harness.
     *
     * @param array<string,string> $catalogBodies
     * @param-out int $calls
     */
    private function countingCatalog(bool $autoUpdate, array $catalogBodies, int &$calls): PluginCatalogService
    {
        $settings = $this->createMock(SettingsRepository::class);
        $settings->method('getEffective')->willReturnCallback(
            fn (string $key): mixed => match ($key) {
                PluginCatalogService::KEY_AUTO_UPDATE => $autoUpdate,
                PluginCatalogService::KEY_DEFAULT_SOURCE => self::DEFAULT_SOURCE,
                default => null,
            },
        );

        return new PluginCatalogService(
            $settings,
            static function (string $url, int $t) use (&$calls, $catalogBodies): string {
                if (!array_key_exists($url, $catalogBodies)) {
                    throw new \RuntimeException("HTTP 404: $url");
                }
                $calls++;

                return $catalogBodies[$url];
            },
        );
    }

    private function anidbCatalogBody(): string
    {
        return json_encode([
            'name' => 'Official',
            'plugins' => [['name' => 'phlix-plugin-anidb', 'repo' => self::ANIDB_REPO]],
        ], JSON_THROW_ON_ERROR);
    }

    public function test_the_sweep_refreshes_a_warm_cache_exactly_once(): void
    {
        $calls = 0;
        $catalog = $this->countingCatalog(true, [self::CATALOG_RAW => $this->anidbCatalogBody()], $calls);

        // Warm the cache outside the worker: one fan, then pure cache reads.
        $catalog->aggregate();
        self::assertSame(1, $calls);
        $catalog->aggregate();
        self::assertSame(1, $calls, 'a warm TTL cache serves without the network');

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

        $updates = new PluginUpdateService(
            $loader,
            $catalog,
            static fn (string $u, int $t): string => $u === self::ANIDB_MANIFEST_RAW
                ? json_encode(['version' => '0.2.0'], JSON_THROW_ON_ERROR)
                : throw new \RuntimeException("unexpected: $u"),
        );
        $worker = new PluginAutoUpdateWorker($catalog, $updates, $this->createMock(StructuredLogger::class));

        self::assertTrue($worker->runOnce());
        self::assertSame(
            2,
            $calls,
            'the sweep forces exactly ONE refresh fan — every updateAll leg then reads that cache',
        );
    }

    public function test_an_update_job_refreshes_a_warm_cache_before_the_legs(): void
    {
        $calls = 0;
        $catalog = $this->countingCatalog(false, [self::CATALOG_RAW => $this->anidbCatalogBody()], $calls);
        $catalog->aggregate();
        self::assertSame(1, $calls);

        /** @var PluginInstallJobRepository&MockInterface $jobs */
        $jobs = Mockery::mock(PluginInstallJobRepository::class);
        $this->expect($jobs, 'claimNext')
            ->andReturn(
                $this->queuedJob('j-r9', PluginInstallJobRepository::KIND_UPDATE, ['name' => 'phlix-plugin-anidb']),
                null,
            );
        $this->expect($jobs, 'markDone')
            ->once()
            ->with('j-r9', ['plugin' => ['name' => 'phlix-plugin-anidb', 'version' => '0.2.0']]);

        /** @var PluginLoader&MockInterface $loader */
        $loader = Mockery::mock(PluginLoader::class);
        $manifest = Manifest::fromArray([
            'name' => 'phlix-plugin-anidb',
            'version' => '0.2.0',
            'phlix_min_server_version' => '0.10.0',
            'type' => 'metadata-provider',
            'entry' => 'Demo\\Plugin',
        ]);
        $this->expect($loader, 'install')->once()->with(self::ANIDB_REPO, null, null, true)->andReturn($manifest);

        $updates = new PluginUpdateService(
            $loader,
            $catalog,
            static fn (string $u, int $t): never => throw new \RuntimeException('fetch disabled'),
        );

        // Worker and update service SHARE one catalog instance (the container
        // singleton shape) so the cache arithmetic is meaningful.
        $worker = new PluginAutoUpdateWorker(
            $catalog,
            $updates,
            $this->createMock(StructuredLogger::class),
            $jobs,
            $loader,
        );

        self::assertSame(1, $worker->drainQueue());
        self::assertSame(
            2,
            $calls,
            'operator intent = freshness: the job forces ONE refresh fan, the update legs add none',
        );
    }

    public function test_an_install_job_never_touches_the_catalog(): void
    {
        $calls = 0;
        $catalog = $this->countingCatalog(false, [self::CATALOG_RAW => $this->anidbCatalogBody()], $calls);
        $catalog->aggregate();
        self::assertSame(1, $calls);

        /** @var PluginInstallJobRepository&MockInterface $jobs */
        $jobs = Mockery::mock(PluginInstallJobRepository::class);
        $this->expect($jobs, 'claimNext')
            ->andReturn(
                $this->queuedJob('j-i9', PluginInstallJobRepository::KIND_INSTALL, [
                    'url' => 'https://example.invalid/phlix-plugin-demo.tar.gz',
                    'sha' => 'sha-1',
                    'ref' => 'main',
                ]),
                null,
            );
        $this->expect($jobs, 'markDone')->once();

        /** @var PluginLoader&MockInterface $loader */
        $loader = Mockery::mock(PluginLoader::class);
        $this->expect($loader, 'install')
            ->once()
            ->with('https://example.invalid/phlix-plugin-demo.tar.gz', 'sha-1', 'main')
            ->andReturn($this->demoManifest());

        $updates = new PluginUpdateService(
            $loader,
            $catalog,
            static fn (string $u, int $t): never => throw new \RuntimeException('fetch disabled'),
        );
        $worker = new PluginAutoUpdateWorker(
            $catalog,
            $updates,
            $this->createMock(StructuredLogger::class),
            $jobs,
            $loader,
        );

        self::assertSame(1, $worker->drainQueue());
        self::assertSame(1, $calls, 'KIND_INSTALL carries an explicit URL — no catalog fan-out is warranted');
    }
}
