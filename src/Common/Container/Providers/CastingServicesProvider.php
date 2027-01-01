<?php

/**
 * Phlix media server component: Providers.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Common\Container\Providers;

use DI\ContainerBuilder;
use Phlix\AirPlay\AirPlayManager;
use Phlix\Casting\CastingSessionStore;
use Phlix\Chromecast\CastManager;
use Phlix\Common\Container\ServiceProviderInterface;
use Phlix\Dlna\PlayToManager;
use Phlix\Roku\RokuManager;
use Workerman\MySQL\Connection;

use function DI\autowire;
use function DI\get;

/**
 * Wires the DB-backed casting session store into the four device managers
 * (Device-M1).
 *
 * ## Why explicit bindings
 *
 * Every manager now takes the store as a REQUIRED (explicitly-passed)
 * constructor parameter (S-devices-036, closing finding phlix-server-devices-047).
 * It used to be TRAILING-OPTIONAL with a null default, and PHP-DI's autowire()
 * skips optional ctor params — the documented silent-null hazard this repo hits
 * repeatedly (see the Auth provider's limiter note) — so a store-less autowire
 * shipped the very bug this lane exists to fix: per-worker session amnesia with
 * zero startup error. The null default is gone, so a provider that forgets the
 * arg now fails loudly at container resolution instead of degrading.
 *
 * The explicit `->constructorParameter('store', ...)` bindings stay anyway:
 * the parameter is typed against CastingSessionStoreInterface, which autowire
 * cannot resolve to a concrete class, and the binding is what pins all four
 * managers to the ONE store instance the provider builds from the SHARED pooled
 * `Connection::class` that `CoreServicesProvider` binds — the same connection
 * the auth stores and DB rate limiters ride.
 *
 * `Application::load{DlnaRenderer,Roku,Chromecast,AirPlay}Routes()` resolve the
 * managers via `$this->container->get(...)`, so these definitions are what the
 * live HTTP path actually builds.
 *
 * @internal Phlix-internal service provider.
 *
 * @package Phlix\Common\Container\Providers
 * @since 1.5.0
 */
final class CastingServicesProvider implements ServiceProviderInterface
{
    /**
     * Register the casting store and inject it into the managers.
     *
     * @param array<string, mixed> $appConfig Assembled boot config (unused).
     */
    #[\Override]
    public function register(ContainerBuilder $builder, array $appConfig): void
    {
        $builder->addDefinitions([
            CastingSessionStore::class => autowire()
                ->constructorParameter('db', get(Connection::class)),

            PlayToManager::class => autowire()
                ->constructorParameter('store', get(CastingSessionStore::class)),

            RokuManager::class => autowire()
                ->constructorParameter('store', get(CastingSessionStore::class)),

            CastManager::class => autowire()
                ->constructorParameter('store', get(CastingSessionStore::class)),

            AirPlayManager::class => autowire()
                ->constructorParameter('store', get(CastingSessionStore::class)),
        ]);
    }
}
