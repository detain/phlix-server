<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Common\Container\Providers;

use DI\Container;
use DI\ContainerBuilder;
use DI\Definition\Helper\FactoryDefinitionHelper;
use Phlix\Admin\SettingsRepository;
use Phlix\Common\Container\Providers\PluginsProvider;
use Phlix\Plugins\Catalog\PluginCatalogService;
use PHPUnit\Framework\TestCase;
use ReflectionObject;

use function DI\value;

/**
 * Wiring guard for the PluginCatalogService production binding
 * (finding phlix-server-plugins-050, step phlix-server__plugins::S-plugins-043).
 *
 * ## What the finding claimed, and what PHP-DI 7 actually does
 *
 * The finding read the `factory(...)` binding through a PHP-DI 6 lens: in 6.x a
 * factory was NOT cached by `get()`, so "wrap in singleton()" was a real fix
 * and swapping it back a real regression. This repo ships php-di/php-di 7.1.2,
 * where that distinction no longer exists: there is no `DI\singleton()` helper
 * and no shared/isSingle flag anywhere in the library, and
 * `Container::get()` caches EVERY resolved entry unconditionally
 * (`$this->resolvedEntries[$id] = $value` on every path). Only `make()` mints a
 * fresh instance. So `PluginCatalogService` is ALREADY a per-container
 * (per-worker) singleton whose per-source cache persists across resolutions,
 * and the finding's stated harm ("each get() mints a fresh service ...
 * multiplying catalog fetches and TTL fronts") cannot occur. The provider
 * therefore stays on `factory()` — the correct v7 spelling of a
 * container-shared service — untouched by this step.
 *
 * ## What these pins guard
 *
 * Every production resolution site reaches the service through the cached
 * `get()` path: the catalog/update controllers via constructor injection, the
 * provider's own PluginUpdateService / PluginAutoUpdateWorker factories via
 * `$c->get()`, and the CLI's lazy catalog factory in bin/phlix. No consumer
 * uses `make()`. The container is built once per worker
 * (Application::createFromConfig), so one instance and one warm cache serve a
 * worker's whole life. These legs lock that contract at the PRODUCTION BINDING
 * (a hand-built `new PluginCatalogService($settings)` test proves nothing
 * about it):
 *
 *   1. identity      — two `get()` calls return the SAME instance;
 *   2. cache survival— the real per-source `sourceCache` written during one
 *      resolution is present through the next;
 *   3. shape (reflection) — the provider registers the entry as a `factory`
 *      helper (the v7 container-shared form; an autowire/create/value swap
 *      reddens here even though it is behavior-identical under `get()`);
 *   4. shape (source) — no provider consumer may route the catalog through
 *      `make()` (the one v7 path that WOULD rebuild the cache per call), and
 *      the two known consumers keep the `get()` spelling.
 *
 * Honest teeth record (S-shell-017 law): in 7.1.2 no binding-form edit can
 * make two `get()` calls differ, so legs 1–2 are CONTRACT guards (they redden
 * on a consumer switched to `make()`, a binding rewritten to defeat `get()`
 * caching, or a PHP-DI major migration back to 6.x non-caching factories).
 * The immediate teeth are legs 3–4, mutation-proven in this step: swapping
 * `factory` → `autowire` reddens leg 3 while legs 1–2 stay green, and swapping
 * a consumer's `get` → `make` reddens leg 4.
 */
final class PluginCatalogServiceSingletonWiringTest extends TestCase
{
    /**
     * Build the container through the production provider, replacing the only
     * external dependency (SettingsRepository, whose constructor needs a live
     * MySQL Connection) with a mock so the catalog service resolves offline.
     */
    private function container(): Container
    {
        $settings = $this->createMock(SettingsRepository::class);

        $builder = new ContainerBuilder();
        (new PluginsProvider())->register($builder, []);
        $builder->addDefinitions([
            SettingsRepository::class => value($settings),
        ]);

        return $builder->build();
    }

    public function test_production_binding_yields_one_shared_catalog_instance_per_container(): void
    {
        $container = $this->container();

        $first = $container->get(PluginCatalogService::class);
        $second = $container->get(PluginCatalogService::class);

        self::assertInstanceOf(PluginCatalogService::class, $first);
        self::assertSame(
            $first,
            $second,
            'the production binding must hand every resolution the same catalog '
            . 'instance (PHP-DI 7 shares get()-resolved entries per container = per worker)',
        );
    }

    public function test_per_source_catalog_cache_survives_across_resolutions(): void
    {
        $container = $this->container();

        $first = $container->get(PluginCatalogService::class);

        // The real observable the finding feared losing: the per-source
        // last-good cache (S-server-plugins-09). Seed it the way a completed
        // aggregate() fetch would, then re-resolve through the container and
        // prove the SAME warm cache comes back — not a fresh empty array.
        $cache = (new ReflectionObject($first))->getProperty('sourceCache');
        $seed = [
            'catalog' => [
                'source' => 'https://example.test/acme/phlix-plugins',
                'name' => 'acme',
                'plugins' => [],
                'skipped' => [],
            ],
            'etag' => null,
            'fetchedAt' => 1234.5,
        ];
        $cache->setValue($first, ['https://raw.test/plugins.json' => $seed]);

        $second = $container->get(PluginCatalogService::class);

        self::assertSame($first, $second, 'precondition of this leg: same instance across resolutions');
        $cache2 = (new ReflectionObject($second))->getProperty('sourceCache');
        self::assertSame(
            ['https://raw.test/plugins.json' => $seed],
            $cache2->getValue($second),
            'a memoized catalog read from one resolution must be present in the next — '
            . 'the per-worker cache persistence the finding claimed was lost',
        );
    }

    public function test_registration_shape_is_a_container_shared_factory_entry(): void
    {
        $builder = new ContainerBuilder();
        (new PluginsProvider())->register($builder, []);

        $sources = (new ReflectionObject($builder))->getProperty('definitionSources')->getValue($builder);
        if (!is_array($sources)) {
            self::fail('ContainerBuilder::$definitionSources must be an array (PHP-DI 7 internals)');
        }

        $found = null;
        foreach ($sources as $source) {
            if (is_array($source) && array_key_exists(PluginCatalogService::class, $source)) {
                $found = $source[PluginCatalogService::class];
            }
        }

        self::assertNotNull(
            $found,
            'PluginsProvider must keep registering PluginCatalogService itself (the '
            . 'binding must not move to bare autowiring or another provider)',
        );
        self::assertInstanceOf(
            FactoryDefinitionHelper::class,
            $found,
            'in PHP-DI 7 every get()-resolved entry is container-shared and there is no '
            . 'DI\\singleton() helper, so factory() IS the singleton spelling — an '
            . 'autowire()/create()/value swap is behavior-identical under get() but '
            . 'still changes the registration shape and must redden here',
        );
    }

    public function test_no_provider_consumer_routes_the_catalog_through_make(): void
    {
        $source = file_get_contents(
            dirname(__DIR__, 5) . '/src/Common/Container/Providers/PluginsProvider.php',
        );
        self::assertIsString($source);

        // make() is the one PHP-DI 7 resolution path that bypasses the
        // per-container cache — a consumer switched to it would rebuild the
        // service (and its per-source cache) per call, the finding's real harm.
        self::assertStringNotContainsString(
            '->make(PluginCatalogService::class)',
            $source,
            'no consumer in the provider may resolve the catalog per-call via make()',
        );

        // Positive half: both known consumers (PluginUpdateService,
        // PluginAutoUpdateWorker factories) keep the cached get() spelling.
        self::assertGreaterThanOrEqual(
            2,
            substr_count($source, '$c->get(PluginCatalogService::class)'),
            'the provider\'s catalog consumers must resolve through the cached get() path',
        );
    }
}
