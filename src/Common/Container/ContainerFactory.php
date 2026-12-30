<?php

/**
 * Phlix media server component: Container.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Common\Container;

use DI\ContainerBuilder;
use Phlix\Common\Container\Providers\AdminServicesProvider;
use Phlix\Common\Container\Providers\AuthServicesProvider;
use Phlix\Common\Container\Providers\CastingServicesProvider;
use Phlix\Common\Container\Providers\CoreServicesProvider;
use Phlix\Common\Container\Providers\DlnaServicesProvider;
use Phlix\Common\Container\Providers\EventServicesProvider;
use Phlix\Common\Container\Providers\HubServicesProvider;
use Phlix\Common\Container\Providers\LiveTvServicesProvider;
use Phlix\Common\Container\Providers\MediaServicesProvider;
use Phlix\Common\Container\Providers\MetricsServicesProvider;
use Phlix\Common\Container\Providers\NetworkServicesProvider;
use Phlix\Common\Container\Providers\PluginsProvider;
use Phlix\Common\Container\Providers\SessionServicesProvider;
use Phlix\Common\Container\Providers\ThemingServicesProvider;
use Phlix\Common\Container\Providers\TranscodeServicesProvider;
use Phlix\Common\Container\Providers\WebPortalServicesProvider;
use Phlix\Common\Env\EnvConfig;
use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Psr\Container\ContainerInterface;

/**
 * Builds the application's PSR-11 container.
 *
 * `ContainerFactory::create($config)` composes the canonical service
 * providers ({@see CoreServicesProvider}, {@see AuthServicesProvider},
 * {@see MediaServicesProvider}, {@see SessionServicesProvider}) against
 * a fresh PHP-DI {@see ContainerBuilder} with autowiring and PHP 8
 * attribute parsing enabled, then returns the compiled container.
 *
 * Caching: when the `PHLIX_CONTAINER_COMPILE` env var holds a true word
 * ({@see EnvConfig::bool}), the factory writes compiled definitions to
 * `var/cache/container/` for production deployments. The directory is
 * created at mode 0750 — group-readable, world-blind — and the mode is
 * pinned with an explicit chmod after creation, because `mkdir()`'s mode
 * argument is masked by the process umask (`0750 & ~umask`) and the
 * umask is not part of the deploy contract. A single-user deploy may
 * tighten the created directory to 0700 by hand; nothing outside the
 * web group needs to read compiled PHP. When compilation is requested
 * but the directory cannot be made usable, EXACTLY ONE warning naming
 * both the setting and the path is logged and the container still
 * builds, uncompiled — the misconfiguration is loud, never silent
 * (phlix-server__platform::S-platform-033). Compilation is disabled by
 * default so that local development picks up new definitions without
 * manual cache clears.
 *
 * @package Phlix\Common\Container
 * @since 0.10.0
 */
final class ContainerFactory
{
    /**
     * Default location of the compiled-container cache, relative to the
     * project root. Override by passing `compile_dir` in $appConfig.
     */
    public const DEFAULT_COMPILE_DIR = 'var/cache/container';

    /**
     * Private constructor — the factory is purely static.
     */
    private function __construct()
    {
    }

    /**
     * Build and return a PSR-11 container for the running application.
     *
     * @param array<string, mixed> $appConfig Application configuration
     *        (typically the array returned by config/server.php with
     *        `db_config_path` and `logger_config_path` added by the
     *        bootstrap script). Pass an empty array to build a bare
     *        container suitable for unit tests.
     * @param array<int, ServiceProviderInterface>|null $providers
     *        Override the default provider stack. Mostly useful for
     *        tests that want to register additional fakes.
     *
     * @return ContainerInterface Fully built, PSR-11 compliant container.
     *
     * @throws \Exception When PHP-DI fails to compile the container
     *                   (e.g. circular definitions, unreadable
     *                   compile directory).
     *
     * @since 0.10.0
     */
    public static function create(array $appConfig = [], ?array $providers = null): ContainerInterface
    {
        $builder = new ContainerBuilder();
        $builder->useAutowiring(true);
        $builder->useAttributes(true);

        if (self::shouldCompile()) {
            /** @var mixed $compileDirRaw */
            $compileDirRaw = $appConfig['compile_dir'] ?? self::DEFAULT_COMPILE_DIR;
            $compileDir = is_string($compileDirRaw) ? $compileDirRaw : self::DEFAULT_COMPILE_DIR;
            if ($compileDir !== '' && !is_dir($compileDir) && @mkdir($compileDir, 0750, true)) {
                // mkdir()'s mode argument is masked by the process umask —
                // it yields 0750 & ~umask, not 0750 — so the directory this
                // call created is chmodded to pin the contract
                // independently of the umask the boot runs under. A
                // pre-existing directory is never re-modeled behind its
                // owner's back, so the chmod rides mkdir's return.
                @chmod($compileDir, 0750);
            }
            if ($compileDir !== '' && is_dir($compileDir) && is_writable($compileDir)) {
                $builder->enableCompilation($compileDir);
            } else {
                // S-platform-033: compilation was requested and the dir is
                // unusable (empty, missing-and-uncreatable, or unwritable).
                // ONE disclosure for the whole condition — the mkdir failure
                // and the usability verdict are folded into this single
                // branch, so the double-log shape (a mkdir-fails warning
                // plus a second is_dir/permission warning) cannot happen.
                // The warning names BOTH the setting and the path; the
                // container still builds, uncompiled.
                LoggerFactory::get(LogChannels::APPLICATION)->warning(
                    'PHLIX_CONTAINER_COMPILE is set but the compiled-container cache directory is'
                    . ' unusable (missing or not writable, and could not be created): '
                    . $compileDir
                    . ' — building an uncompiled container',
                    ['setting' => 'PHLIX_CONTAINER_COMPILE', 'compile_dir' => $compileDir]
                );
            }
        }

        foreach ($providers ?? self::defaultProviders() as $provider) {
            $provider->register($builder, $appConfig);
        }

        return $builder->build();
    }

    /**
     * Canonical list of providers wired into a stock Phlix container.
     *
     * Exposed so plugins / tests can prepend or append their own
     * providers without re-implementing the defaults.
     *
     * @return array<int, ServiceProviderInterface>
     *
     * @since 0.10.0
     */
    public static function defaultProviders(): array
    {
        return [
            new CoreServicesProvider(),
            new EventServicesProvider(),
            new AuthServicesProvider(),
            new HubServicesProvider(),
            new MediaServicesProvider(),
            new MetricsServicesProvider(),
            new TranscodeServicesProvider(),
            new NetworkServicesProvider(),
            new SessionServicesProvider(),
            new LiveTvServicesProvider(),
            new WebPortalServicesProvider(),
            new AdminServicesProvider(),
            new PluginsProvider(),
            new ThemingServicesProvider(),
            new DlnaServicesProvider(),
            new CastingServicesProvider(),
        ];
    }

    /**
     * Whether to enable PHP-DI's compiled-container cache.
     *
     * @return bool True when PHLIX_CONTAINER_COMPILE holds a true word under
     *         the estate env-bool law ({@see EnvConfig::bool}, E-04).
     *
     * @since 0.10.0
     */
    private static function shouldCompile(): bool
    {
        return EnvConfig::bool('PHLIX_CONTAINER_COMPILE');
    }
}
