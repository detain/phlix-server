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
use Phlix\Admin\SettingsRepository;
use Phlix\Common\Container\ServiceProviderInterface;
use Phlix\Common\Env\EnvConfig;
use Phlix\Common\Events\ListenerRegistry;
use Phlix\Common\Logger\AuditLogger;
use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Media\Metadata\Resolution\SourceRegistry;
use Phlix\Media\Subtitles\SubtitleSourceRegistry;
use Phlix\Plugins\Catalog\PluginAutoUpdateWorker;
use Phlix\Plugins\Catalog\PluginCatalogService;
use Phlix\Plugins\Catalog\PluginInstallJobRepository;
use Phlix\Plugins\Catalog\PluginUpdateService;
use Phlix\Plugins\Installer\ComposerRunner;
use Phlix\Plugins\Installer\HttpInstaller;
use Phlix\Plugins\PluginLoader;
use Phlix\Plugins\Repository\PluginRepository;
use Phlix\Plugins\Signature\SignatureVerifier;
use Phlix\Plugins\Signature\TrustedSignaturesConfig;
use Phlix\Plugins\ThemeRegistryFleetSync;
use Phlix\Theming\ThemeSourceRegistry;
use Psr\Container\ContainerInterface;
use Throwable;
use Workerman\MySQL\Connection;

use function DI\autowire;
use function DI\factory;

/**
 * Wires the plugin loader stack into the container.
 *
 * Registers (all singletons by default):
 *
 *  - {@see PluginRepository}     — DB-backed CRUD for `plugins` table.
 *  - {@see HttpInstaller}        — URL + local-dir source staging.
 *  - {@see ComposerRunner}       — per-plugin `composer install`.
 *  - {@see SignatureVerifier}    — trusted-key allowlist verification.
 *    The allowlist comes from {@see TrustedSignaturesConfig::fromEnv()}
 *    (`PHLIX_PLUGINS_TRUSTED_SIGNATURES` / `..._FILE`); unset seams mean
 *    an empty allowlist, i.e. the documented optimistic-accept default
 *    stays byte-for-byte intact. A malformed entry throws at boot —
 *    a broken security config must never quietly un-trust keys.
 *  - {@see PluginLoader}         — public orchestrator that combines
 *    the above with the {@see ListenerRegistry} (from
 *    {@see EventServicesProvider}) and the host container itself.
 *
 * The loader is _registered_ here but NOT auto-enabled — calling
 * {@see PluginLoader::bootstrapEnabled()} is the operator's choice
 * because some bootstrap paths (CLI migrations, unit tests) don't want
 * plugins to come up. The daemon entry point `start.php` is the
 * canonical call site: the HTTP worker and the managed workers each
 * call it during their own startup (non-fatally) before serving.
 *
 * @internal Phlix-internal service provider.
 *
 * @package Phlix\Common\Container\Providers
 * @since 0.10.0
 */
final class PluginsProvider implements ServiceProviderInterface
{
    /**
     * Default subdirectory (relative to the project root) where plugins
     * are installed. Override by setting `plugins_base_dir` in the
     * application config.
     */
    public const DEFAULT_PLUGINS_DIR = 'var/plugins';

    /**
     * Register the plugin-loader bindings.
     *
     * @param ContainerBuilder<\DI\Container> $builder
     * @param array<string, mixed>            $appConfig
     *
     * @since 0.10.0
     */
    #[\Override]
    public function register(ContainerBuilder $builder, array $appConfig): void
    {
        $pluginsBaseDir = is_string($appConfig['plugins_base_dir'] ?? null)
            ? (string) $appConfig['plugins_base_dir']
            : self::resolveDefaultDir();

        $composerTimeout = self::envInt(
            'PHLIX_PLUGINS_COMPOSER_TIMEOUT',
            ComposerRunner::DEFAULT_TIMEOUT_SECONDS,
        );
        // E-04 convergence: the shared bool grammar (trim + case fold, junk
        // answers the default loudly) — formerly this provider's own untrimmed
        // copy, which disagreed with EnvConfig about padded spellings.
        $requireSignature = EnvConfig::bool('PHLIX_PLUGINS_REQUIRE_SIGNATURE', false);
        $trustedSignatures = TrustedSignaturesConfig::fromEnv();
        $loggerConfigPath = $appConfig['logger_config_path'] ?? null;

        $builder->addDefinitions([
            PluginRepository::class => factory(
                static function (ContainerInterface $c) use ($pluginsBaseDir): PluginRepository {
                    /** @var Connection $db */
                    $db = $c->get(Connection::class);
                    return new PluginRepository($db, $pluginsBaseDir);
                }
            ),

            HttpInstaller::class => factory(
                static function () use ($pluginsBaseDir, $loggerConfigPath): HttpInstaller {
                    if (is_string($loggerConfigPath) && $loggerConfigPath !== '') {
                        LoggerFactory::init($loggerConfigPath);
                    }
                    return new HttpInstaller(
                        $pluginsBaseDir,
                        LoggerFactory::get(LogChannels::PLUGINS),
                    );
                }
            ),

            ComposerRunner::class => factory(
                static function () use ($composerTimeout, $loggerConfigPath): ComposerRunner {
                    if (is_string($loggerConfigPath) && $loggerConfigPath !== '') {
                        LoggerFactory::init($loggerConfigPath);
                    }
                    return new ComposerRunner(
                        $composerTimeout,
                        ComposerRunner::DEFAULT_COMPOSER_BIN,
                        LoggerFactory::get(LogChannels::PLUGINS),
                    );
                }
            ),

            SignatureVerifier::class => factory(
                static function () use ($trustedSignatures, $requireSignature): SignatureVerifier {
                    return new SignatureVerifier($trustedSignatures, $requireSignature);
                }
            ),

            PluginLoader::class => factory(
                static function (ContainerInterface $c) use ($loggerConfigPath): PluginLoader {
                    if (is_string($loggerConfigPath) && $loggerConfigPath !== '') {
                        LoggerFactory::init($loggerConfigPath);
                    }
                    /** @var HttpInstaller $installer */
                    $installer = $c->get(HttpInstaller::class);
                    /** @var ComposerRunner $composer */
                    $composer = $c->get(ComposerRunner::class);
                    /** @var SignatureVerifier $verifier */
                    $verifier = $c->get(SignatureVerifier::class);
                    /** @var PluginRepository $repo */
                    $repo = $c->get(PluginRepository::class);
                    /** @var ListenerRegistry $registry */
                    $registry = $c->get(ListenerRegistry::class);
                    /** @var AuditLogger $audit */
                    $audit = $c->get(AuditLogger::class);

                    $logger = null;
                    if ($c->has('logger.plugins')) {
                        $candidate = $c->get('logger.plugins');
                        if ($candidate instanceof StructuredLogger) {
                            $logger = $candidate;
                        }
                    }
                    if ($logger === null) {
                        $logger = LoggerFactory::get(LogChannels::PLUGINS);
                    }

                    // Step 3.5: the process-scoped metadata-source registry the
                    // loader (de)registers plugin MetadataSourceInterface
                    // instances into on enable/disable.
                    /** @var SourceRegistry $sourceRegistry */
                    $sourceRegistry = $c->get(SourceRegistry::class);

                    // F3: the process-scoped subtitle-source registry the loader
                    // (de)registers plugin SubtitleSourceInterface instances into
                    // on enable/disable — the parallel of $sourceRegistry.
                    /** @var SubtitleSourceRegistry $subtitleSourceRegistry */
                    $subtitleSourceRegistry = $c->get(SubtitleSourceRegistry::class);

                    // S84: the process-scoped theme-source registry the
                    // loader (de)registers plugin ThemeSourceInterface
                    // instances into on enable/disable — the third arm of
                    // the same pattern.
                    /** @var ThemeSourceRegistry $themeSourceRegistry */
                    $themeSourceRegistry = $c->get(ThemeSourceRegistry::class);

                    // S87: the process-scoped metadata-writer registry the
                    // loader (de)registers plugin MetadataWriterInterface
                    // instances into on enable/disable — the fourth arm of
                    // the same pattern. The container-scoped instance lives
                    // in MediaServicesProvider so the MetadataWriteWorker
                    // resolves the SAME registry the loader wires into.
                    /** @var \Phlix\Media\Metadata\Writer\MetadataWriterRegistry $metadataWriterRegistry */
                    $metadataWriterRegistry = $c->get(\Phlix\Media\Metadata\Writer\MetadataWriterRegistry::class);

                    return new PluginLoader(
                        $installer,
                        $composer,
                        $verifier,
                        $repo,
                        $registry,
                        $c,
                        $audit,
                        $logger,
                        $sourceRegistry,
                        $subtitleSourceRegistry,
                        $themeSourceRegistry,
                        $metadataWriterRegistry,
                    );
                }
            ),

            // S498: canonical home of the theme-registry reconciler, beside
            // the loader it folds. The themes READ path has built its own
            // instance inline with the controller since S498; this binding is
            // for consumers that need the same convergence on a WRITE path —
            // UserRepository::updateSettings() before validating a submitted
            // theme (2026-11-06 settings-path cure). PHP-DI caches per
            // container, so a worker carries exactly one stamp tracker here.
            // Deliberate degradation to null when the plugin arm cannot be
            // built: a settings write must never fail because of the
            // reconciler's own construction (the repository then keeps the
            // pre-cure validation law, and the skip is traced in error_log).
            ThemeRegistryFleetSync::class => factory(
                static function (ContainerInterface $c): ?ThemeRegistryFleetSync {
                    try {
                        /** @var PluginLoader $loader */
                        $loader = $c->get(PluginLoader::class);
                        /** @var ThemeSourceRegistry $registry */
                        $registry = $c->get(ThemeSourceRegistry::class);

                        return new ThemeRegistryFleetSync(
                            $loader,
                            $registry,
                            LoggerFactory::get(LogChannels::PLUGINS),
                        );
                    } catch (Throwable $e) {
                        LoggerFactory::get(LogChannels::PLUGINS)->error(
                            'plugins: theme fleet sync unavailable; settings theme validation '
                            . "falls back to this process' registry: " . $e->getMessage(),
                        );

                        return null;
                    }
                }
            ),

            PluginCatalogService::class => factory(
                static function (ContainerInterface $c): PluginCatalogService {
                    /** @var SettingsRepository $settings */
                    $settings = $c->get(SettingsRepository::class);
                    return new PluginCatalogService($settings);
                }
            ),

            PluginUpdateService::class => factory(
                static function (ContainerInterface $c): PluginUpdateService {
                    /** @var PluginLoader $loader */
                    $loader = $c->get(PluginLoader::class);
                    /** @var PluginCatalogService $catalog */
                    $catalog = $c->get(PluginCatalogService::class);
                    return new PluginUpdateService($loader, $catalog);
                }
            ),

            PluginAutoUpdateWorker::class => factory(
                static function (ContainerInterface $c) use ($loggerConfigPath): PluginAutoUpdateWorker {
                    if (is_string($loggerConfigPath) && $loggerConfigPath !== '') {
                        LoggerFactory::init($loggerConfigPath);
                    }
                    /** @var PluginCatalogService $catalog */
                    $catalog = $c->get(PluginCatalogService::class);
                    /** @var PluginUpdateService $updates */
                    $updates = $c->get(PluginUpdateService::class);
                    /** @var PluginInstallJobRepository $jobs */
                    $jobs = $c->get(PluginInstallJobRepository::class);
                    /** @var PluginLoader $jobLoader */
                    $jobLoader = $c->get(PluginLoader::class);
                    return new PluginAutoUpdateWorker(
                        $catalog,
                        $updates,
                        LoggerFactory::get(LogChannels::PLUGINS),
                        // S-server-plugins-06: this fork is THE install seat.
                        // It drains the job queue the admin controllers enqueue
                        // and needs the loader to execute install jobs.
                        $jobs,
                        $jobLoader,
                    );
                }
            ),

            // The queue store behind the 202 plugin endpoints; autowired so
            // both the HTTP controllers and this worker resolve the SAME
            // class over the container's Connection binding.
            PluginInstallJobRepository::class => autowire(),
        ]);
    }

    /**
     * Resolve the default `var/plugins/` directory relative to the
     * project root (`src/Common/Container/Providers/PluginsProvider.php`
     * -> up four levels).
     */
    private static function resolveDefaultDir(): string
    {
        return dirname(__DIR__, 4) . DIRECTORY_SEPARATOR . self::DEFAULT_PLUGINS_DIR;
    }

    /**
     * Read an integer env var with a default fallback.
     */
    private static function envInt(string $name, int $default): int
    {
        $value = getenv($name);
        if ($value === false || !is_numeric($value)) {
            return $default;
        }
        return (int) $value;
    }
}
