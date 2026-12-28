<?php

/**
 * Phlix media server component: Plugins.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Plugins;

use Phlix\Common\Events\ListenerRegistry;
use Phlix\Common\Env\EnvConfig;
use Phlix\Common\Logger\AuditLogger;
use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Common\Version;
use Phlix\Media\Metadata\Resolution\SourceRegistry;
use Phlix\Media\Metadata\Writer\MetadataWriterInterface;
use Phlix\Media\Metadata\Writer\MetadataWriterRegistry;
use Phlix\Media\Subtitles\SubtitleSourceRegistry;
use Phlix\Shared\Subtitle\SubtitleSourceInterface;
use Phlix\Plugins\Exception\PluginEnableException;
use Phlix\Plugins\Exception\PluginInstallException;
use Phlix\Plugins\Exception\PluginNotFoundException;
use Phlix\Plugins\Installer\ComposerRunner;
use Phlix\Plugins\Installer\HttpInstaller;
use Phlix\Plugins\Repository\PluginRepository;
use Phlix\Plugins\Signature\SignatureVerifier;
use Phlix\Plugins\Util\DirectoryOwnership;
use Phlix\Plugins\Util\RecursiveDelete;
use DI\FactoryInterface;
use Phlix\Shared\Metadata\MetadataSourceInterface;
use Phlix\Shared\Plugin\ConfigurableInterface;
use Phlix\Shared\Plugin\EventNameMap;
use Phlix\Shared\Plugin\LifecycleInterface;
use Phlix\Theming\Exception\InvalidThemeDefinition;
use Phlix\Theming\ThemeSourceInterface;
use Phlix\Theming\ThemeSourceRegistry;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use ReflectionException;
use ReflectionNamedType;
use Throwable;

/**
 * Public-facing orchestrator that exercises the whole Phase A plugin
 * pipeline (install → enable → disable → uninstall).
 *
 * The loader composes one collaborator per concern so each is testable
 * in isolation:
 *
 *  - {@see HttpInstaller}   — downloads sources, validates manifest.
 *  - {@see ComposerRunner}  — resolves per-plugin `vendor/`.
 *  - {@see SignatureVerifier} — checks the manifest's SELF-ASSERTED
 *    `sha256:` content digest against the on-disk bytes and the
 *    operator's pinned allowlist (tamper detection / operator pin —
 *    never publisher identity).
 *  - {@see PluginRepository} — CRUD for the `plugins` table.
 *  - {@see ListenerRegistry} — PSR-14 subscribe / unsubscribe facade.
 *  - {@see ContainerInterface} — resolves the plugin entry class via
 *    autowiring; gives the plugin a handle to the host container.
 *
 * Auto-enable on boot is handled by
 * {@see \Phlix\Common\Container\Providers\PluginsProvider} which calls
 * {@see self::bootstrapEnabled()} once the container is built.
 *
 * CAPABILITY BOUNDARY (phlix-server-plugins-039): an enabled plugin runs
 * in-process as the server user, with the host DI container reachable
 * from its code — database credentials and connections, auth tokens, and
 * every other plugin's persisted settings (the shared `plugin_settings`
 * table). The manifest schema has NO permission or capability field, so
 * trust is all-or-nothing at install: the operator's choice of which
 * artifacts to install (catalog pin / signature allowlist) IS the
 * security boundary; nothing narrows what installed code may touch at
 * runtime. Full model: docs/dev/PLUGIN_TRUST_MODEL.md.
 *
 * @package Phlix\Plugins
 * @since 0.10.0
 */
class PluginLoader
{
    /**
     * Live record of `(pluginName => list<array{eventClass, callable}>)`
     * subscriptions so {@see disable()} can call
     * {@see ListenerRegistry::unsubscribe()} for exactly the callables
     * it registered.
     *
     * @var array<string, list<array{class-string, callable}>>
     */
    private array $activeSubscriptions = [];

    /**
     * Live record of the in-memory plugin entry-class instances. Allows
     * {@see disable()} to call `onDisable()` on the exact instance that
     * was enabled, and `bootstrapEnabled()` to skip plugins that have
     * already been brought up earlier in the same process.
     *
     * @var array<string, LifecycleInterface>
     */
    private array $entryInstances = [];

    /**
     * S166 — per-plugin record of the `spl_autoload` callables that the
     * plugin's generated `vendor/autoload.php` registered, captured by
     * diffing {@see spl_autoload_functions()} around each require.
     *
     * `registered` says whether those exact callables are CURRENTLY on the
     * autoload chain. {@see disable()} and {@see uninstall()} take them off
     * (a dead composer `ClassLoader` left on the chain is consulted on every
     * future class-resolution miss for the life of the resident worker, and
     * after an uninstall points at a deleted directory); the handles are kept
     * so a later `enable()` in the same process can re-attach them — the
     * plugin path's `require_once` cannot re-fire once the file has been
     * included, so the diff would come back empty and the plugin would silently
     * lose autoloading for any class not yet loaded.
     *
     * @var array<string, array{loaders: list<callable>, registered: bool}>
     */
    private array $pluginAutoloaders = [];

    public function __construct(
        private readonly HttpInstaller $installer,
        private readonly ComposerRunner $composer,
        private readonly SignatureVerifier $signatureVerifier,
        private readonly PluginRepository $repository,
        private readonly ListenerRegistry $listenerRegistry,
        private readonly ContainerInterface $container,
        private readonly AuditLogger $auditLogger,
        private ?StructuredLogger $logger = null,
        private readonly ?SourceRegistry $sourceRegistry = null,
        private readonly ?SubtitleSourceRegistry $subtitleSourceRegistry = null,
        private readonly ?ThemeSourceRegistry $themeSourceRegistry = null,
        private readonly ?MetadataWriterRegistry $metadataWriterRegistry = null,
    ) {
    }

    /**
     * Install a plugin from a remote URL (or `file://` URL for tests).
     *
     * Steps:
     *  1. Download + extract via {@see HttpInstaller}.
     *  2. Validate `phlix_min_server_version` against {@see Version::STRING}.
     *  3. Verify the manifest signature (if present) via {@see SignatureVerifier}.
     *  4. Run `composer install --no-dev` via {@see ComposerRunner}.
     *  5. Persist a row in `plugins`.
     *
     * @param string      $sourceUrl HTTPS URL, `file://` URL, or stub `plugin.json` URL.
     * @param string|null $expectedSha256 Pinned artifact sha256 from the catalog
     *        entry (SV-S1b/SV-S2b). `null` = un-pinned install, which is
     *        refused by default-deny unless `PHLIX_PLUGINS_ALLOW_UNVERIFIED=1`.
     * @param string|null $pinnedRef Pinned commit sha to download (SV-S1b).
     * @param bool $catalogSourced Set when the source URL arrives from a
     *        catalog entry: local schemes are then refused outright and every
     *        network leg faces the SSRF guard (phlix-server-plugins-002/036).
     *
     * @return Manifest Parsed manifest of the installed plugin.
     *
     * @throws PluginInstallException
     *
     * @since 0.10.0
     */
    public function install(
        string $sourceUrl,
        ?string $expectedSha256 = null,
        ?string $pinnedRef = null,
        bool $catalogSourced = false,
    ): Manifest {
        // SECURITY (SV-S2b, default-deny): an install with no pinned artifact
        // digest is unverified. Refuse it before we even fetch bytes, unless the
        // operator has explicitly opted into unverified installs. This is
        // checked here (the single install chokepoint) so both the admin UI and
        // the auto-updater inherit it. file:// dev/test sources are exempt — see
        // assertVerifiedOrOverride().
        $this->assertVerifiedOrOverride($sourceUrl, $expectedSha256, $catalogSourced);

        [$manifest, $directory] = $this->installer->install($sourceUrl, $expectedSha256, $pinnedRef, $catalogSourced);
        return $this->finalizeInstall($manifest, $directory, $sourceUrl);
    }

    /**
     * Install a plugin from a local source directory.
     *
     * Mostly used by integration tests and operator-side `dev install`
     * workflows where the plugin already lives on disk.
     *
     * @param string $localPath Absolute path to a directory containing `plugin.json`.
     *
     * @throws PluginInstallException
     *
     * @since 0.10.0
     */
    public function installFromDirectory(string $localPath): Manifest
    {
        [$manifest, $directory] = $this->installer->installFromDirectory($localPath);
        return $this->finalizeInstall($manifest, $directory, $localPath);
    }

    /**
     * Common post-stage steps for {@see install()} and
     * {@see installFromDirectory()}: version check, signature check,
     * composer install, DB insert, audit log.
     */
    private function finalizeInstall(Manifest $manifest, string $directory, string $source): Manifest
    {
        if (!self::satisfiesServerVersion($manifest->phlixMinServerVersion)) {
            RecursiveDelete::remove($directory);
            throw new PluginInstallException(sprintf(
                'Plugin %s requires Phlix >= %s but running server is %s.',
                $manifest->name,
                $manifest->phlixMinServerVersion,
                Version::STRING,
            ));
        }

        $signatureResult = $this->signatureVerifier->verify($manifest, $directory);
        if ($signatureResult === SignatureVerifier::RESULT_INVALID) {
            RecursiveDelete::remove($directory);
            throw new PluginInstallException(sprintf(
                'Plugin %s signature did not verify: the manifest signature is a self-asserted '
                . 'sha256 content digest that must match the on-disk plugin.json, must appear '
                . 'on the configured trusted-signature allowlist when one is set, and is always '
                . 'refused when signature enforcement is enabled with an empty allowlist.',
                $manifest->name,
            ));
        }
        if ($signatureResult === SignatureVerifier::RESULT_UNSIGNED) {
            $this->logger()->warning('installing unsigned plugin', [
                'plugin' => $manifest->name,
                'source' => $source,
            ]);
        }
        if ($signatureResult === SignatureVerifier::RESULT_VALID) {
            // phlix-server-plugins-015 honest vocabulary: RESULT_VALID means a
            // SELF-ASSERTED content digest matched the on-disk manifest (plus
            // operator-allowlist membership when one is configured). It is
            // tamper detection / an operator pin — never publisher-identity
            // verification — so the acceptance log says exactly that.
            $this->logger()->info('plugin manifest content digest matched', [
                'plugin' => $manifest->name,
                'source' => $source,
            ]);
        }

        try {
            $this->composer->install($directory);
        } catch (PluginInstallException $e) {
            RecursiveDelete::remove($directory);
            throw $e;
        }

        // Re-own the freshly written tree (dir + composer's `vendor/`) to the
        // plugins-base-dir owner. An install/update run as root — a deploy-time
        // catalog refresh or an out-of-band `PluginUpdateService::updateAll()`
        // from a root shell — otherwise leaves it root:root 0750, which the
        // NON-root resident worker (User=phlix) cannot traverse: autoload then
        // silently fails and wire() reports every entry class as "does not
        // exist". This normalization keeps the tree readable regardless of who
        // ran the install; it is a no-op on the normal in-worker install path.
        // Best-effort — a soft ownership miss must not fail a good install.
        if (!DirectoryOwnership::matchToParent($directory)) {
            $this->logger()->warning(
                'plugin directory ownership could not be normalized to the plugins-dir owner; '
                . 'the non-root server worker may be unable to read it (chown var/plugins to the service user)',
                ['plugin' => $manifest->name, 'directory' => $directory],
            );
        }

        // Carry the operator's state across a RE-install (i.e. an update).
        //
        // This block used to be a bare delete-then-insert-with-defaults, which
        // silently destroyed two things every time a plugin was updated:
        // the `enabled` flag, and the ENTIRE settings blob — including API keys
        // and OAuth tokens. Same failure family as
        // PluginRepository::updateSettings()'s wholesale replace, but wider.
        //
        // It went unnoticed for so long only because auto-update never actually
        // ran (PluginAutoUpdateWorker armed a bare 86400s timer that a
        // deployed-to box never reached). The moment that was fixed, the first
        // real update cycle disabled three plugins and wiped Trakt's OAuth
        // access + refresh tokens on production. Recovered from the nightly
        // backup; do not reintroduce this.
        //
        // A plugin is still installed DISABLED when it is genuinely new — that
        // default belongs to first install, not to an upgrade an operator never
        // asked to be switched off.
        //
        // phlix-server-plugins-046: ONE nullable lookup. findByName() is a
        // single SELECT that throws PluginNotFoundException when no row
        // matches, so the old existsByName() probe in front of it was a
        // second round trip on every re-install that bought nothing — the
        // answer was always re-fetched. The catch narrows "row absent" to
        // null; the carry/merge semantics below are unchanged.
        try {
            $previous = $this->repository->findByName($manifest->name);
        } catch (PluginNotFoundException) {
            $previous = null;
        }

        $defaults = self::defaultSettings($manifest);
        if ($previous !== null) {
            // Manifest defaults supply any NEWLY-declared setting; the stored
            // values win wherever they exist, so an upgrade neither loses
            // configuration nor misses new keys.
            $settings = array_merge($defaults, $previous->settings);
            $enabled  = $previous->enabled;
        } else {
            $settings = $defaults;
            $enabled  = false;
        }

        // Update leg (phlix-server-plugins-011): an over-install swaps the
        // plugin's files out from under THIS worker's live autoloader.
        // Register the new tree BEFORE the durable row flips, and never
        // release a generation without a replacement: loadPluginAutoloader()
        // detaches old handles only when a fresh require actually produced
        // new callables; when this worker already required this path, the
        // composer static-init guard means a re-require cannot mint a second
        // loader, so the retained handles keep resolving the same paths —
        // whose contents are now the new tree — instead of a half-swap.
        // Classes already LOADED in this process stay stale until restart;
        // the loud notice at the end of this method says so on every path.
        if ($previous !== null && $this->isWiredLocally($manifest->name)) {
            $this->loadPluginAutoloader(
                $manifest->name,
                $directory . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php',
            );
        }

        // One statement (phlix-server-plugins-026): the old delete()-then-
        // insert() pair lost the row — settings, OAuth tokens — if the
        // process died between the two calls. The upsert is atomic on the
        // UNIQUE name key and keeps the row's original id + installed_at.
        $this->repository->upsert($manifest, $enabled, $settings, $previous?->id);

        $this->auditLogger->logPluginAction(
            null,
            'install',
            $manifest->name,
            [
                'version'   => $manifest->version,
                'source'    => $source,
                'directory' => $directory,
            ],
        );
        $this->logger()->info('plugin installed', [
            'plugin' => $manifest->name,
            'version' => $manifest->version,
            'source' => $source,
            'directory' => $directory,
        ]);
        // Loud cross-worker caveat (phlix-server-plugins-011): the durable row
        // flipped here is visible to every worker via the fleet stamp, but
        // resident workers keep their already-loaded classes until restart.
        $this->logger()->notice(self::RESTART_NOTICE, ['plugin' => $manifest->name]);

        return $manifest;
    }

    /**
     * Enable a previously-installed plugin: load `vendor/autoload.php`,
     * instantiate the entry class via the container, call
     * `onEnable()`, subscribe declared listeners, and flip the
     * `enabled` flag in the DB.
     *
     * @param string $name Manifest name (e.g. `phlix-plugin-lastfm`).
     *
     * @throws PluginNotFoundException
     * @throws PluginEnableException
     *
     * @since 0.10.0
     */
    public function enable(string $name): void
    {
        $installed = $this->repository->findByName($name);
        if (isset($this->entryInstances[$name])) {
            $this->logger()->info('plugin already enabled in this process', ['plugin' => $name]);
            return;
        }

        // Operator-initiated enable = wire into THIS worker + PERSIST the
        // enabled flag + write an audit row. The wire step (onEnable +
        // subscribe + register) is shared with the boot re-attach path
        // {@see self::bootstrapEnabled()}, which deliberately does NOT persist
        // or audit (the plugin is already persisted-enabled — re-attaching it
        // in every resident worker at boot must not spam N DB writes / audit
        // rows, once per worker × 14+ workers).
        $registeredSource = $this->wire($installed);

        $this->repository->setEnabled($name, true);

        $this->auditLogger->logPluginAction(
            null,
            'enable',
            $name,
            ['subscriptions' => count($this->activeSubscriptions[$name] ?? [])],
        );
        $this->logger()->info('plugin enabled', [
            'plugin' => $name,
            'subscriptions' => count($this->activeSubscriptions[$name] ?? []),
            'metadata_source' => $registeredSource,
        ]);
        // phlix-server-plugins-011: the 13 peer residents keep their stale
        // wiring until the next fleet stamp or a restart — say so loudly.
        $this->logger()->notice(self::RESTART_NOTICE, ['plugin' => $name]);
    }

    /**
     * Wire an already-loaded, persisted-enabled plugin into THIS worker's
     * dispatch surfaces: run its (de-blocked, boot-safe) `onEnable()`, subscribe
     * its {@see LifecycleInterface::subscribedEvents()} into this worker's
     * {@see ListenerRegistry}, and register any {@see MetadataSourceInterface},
     * {@see SubtitleSourceInterface} or {@see ThemeSourceInterface} into this
     * worker's corresponding capability registry.
     *
     * This is the boot re-attach primitive shared by {@see self::enable()} and
     * {@see self::bootstrapEnabled()}. It performs NO persistence and writes NO
     * audit row — those side-effects belong ONLY to the operator-initiated
     * {@see self::enable()} path. Every plugin's `onEnable()` is required to be
     * a cheap, non-blocking "wire" step (no network / migrations / blocking I/O
     * — deferred to first use); running it across every resident worker at boot
     * must never hang a worker (the item-5c3 landmine).
     *
     * @param InstalledPlugin $installed The persisted plugin record.
     *
     * @return string|null The registered metadata-source name, or null when the
     *                      plugin is not a {@see MetadataSourceInterface}.
     *
     * @throws PluginEnableException On a missing/invalid entry class or a
     *         throwing `onEnable()` / bad subscription — callers that must not
     *         let one bad plugin abort the rest (bootstrapEnabled) catch this.
     */
    /**
     * Best-effort name (or numeric uid) of the OS user this process runs as,
     * for the permission-aware {@see self::wire()} diagnostic. Falls back
     * gracefully when the POSIX extension is absent.
     */
    private static function currentProcessUser(): string
    {
        if (function_exists('posix_geteuid')) {
            $uid = posix_geteuid();
            if (function_exists('posix_getpwuid')) {
                $info = posix_getpwuid($uid);
                if (is_array($info) && $info['name'] !== '') {
                    return $info['name'];
                }
            }
            return 'uid=' . $uid;
        }
        $env = getenv('USER');
        return is_string($env) && $env !== '' ? $env : 'unknown';
    }

    private function wire(InstalledPlugin $installed): ?string
    {
        $name = $installed->name();

        $this->loadPluginAutoloader(
            $name,
            $installed->directory . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php',
        );

        $entryFqcn = $installed->manifest->entry;
        if (!class_exists($entryFqcn)) {
            // Distinguish the two ways this fails. A root-owned plugin tree
            // (from an install/update run as root) is unreadable by the
            // non-root resident worker, so autoload cannot see the class even
            // though it is present on disk. The old generic "forgot composer
            // install?" message masked exactly this — an entire fleet reporting
            // every enabled plugin as missing when the real cause was
            // var/plugins being root:root 0750. Surface the permission cause
            // explicitly so it self-diagnoses instead of sending the next
            // operator hunting for a phantom missing class.
            if (is_dir($installed->directory) && !is_readable($installed->directory)) {
                throw new PluginEnableException(sprintf(
                    'Plugin %s entry class %s is unreadable: directory %s is not readable by the server user "%s" '
                    . '— likely a root-owned plugin directory; chown var/plugins to the service user.',
                    $name,
                    $entryFqcn,
                    $installed->directory,
                    self::currentProcessUser(),
                ));
            }
            throw new PluginEnableException(sprintf(
                'Plugin %s entry class %s does not exist (forgot composer install?).',
                $name,
                $entryFqcn,
            ));
        }

        $instance = $this->instantiateEntry($installed, $entryFqcn);

        if (!$instance instanceof LifecycleInterface) {
            throw new PluginEnableException(sprintf(
                'Plugin %s entry class %s must implement %s.',
                $name,
                $entryFqcn,
                LifecycleInterface::class,
            ));
        }

        // Deliver the persisted settings to the plugin BEFORE onEnable() so
        // onEnable() can rely on them being present. The entry class opts into
        // this by implementing the shared ConfigurableInterface (preferred) or,
        // for plugins that expose a settings hook but have not yet migrated to
        // the interface, by declaring a public `configure(array $settings)`
        // method. This is the ONLY channel by which a plugin receives its
        // configured API keys/options — without it, an enabled plugin would run
        // with empty settings. (Legacy plugins whose constructor REQUIRES the
        // settings array get them injected at construction instead — see
        // {@see self::instantiateEntry()}.)
        $this->applyPersistedSettings($instance, $installed, $name);

        try {
            $instance->onEnable($this->container);
        } catch (Throwable $e) {
            throw new PluginEnableException(sprintf(
                'Plugin %s onEnable() threw: %s',
                $name,
                $e->getMessage(),
            ), 0, $e);
        }

        // Fail fast on unknown manifest event aliases — the actual
        // subscription happens off subscribedEvents() below, but if the
        // manifest names an alias that EventNameMap can't translate the
        // plugin is misconfigured and we'd rather surface that at enable
        // time than at first dispatch.
        $subscriptions = [];
        foreach ($installed->manifest->events as $alias) {
            $fqcn = EventNameMap::fromAlias($alias);
            if ($fqcn === null) {
                throw new PluginEnableException(sprintf(
                    'Plugin %s declared unknown event alias "%s".',
                    $name,
                    $alias,
                ));
            }
        }

        $declared = $instance->subscribedEvents();
        foreach ($declared as $eventClass => $handler) {
            if (!is_string($eventClass) || !class_exists($eventClass)) {
                throw new PluginEnableException(sprintf(
                    'Plugin %s subscribed to non-existent event class "%s".',
                    $name,
                    is_string($eventClass) ? $eventClass : gettype($eventClass),
                ));
            }
            $callable = self::resolveCallable($instance, $handler, $name, $eventClass);
            $this->listenerRegistry->subscribe($eventClass, $callable);
            $subscriptions[] = [$eventClass, $callable];
        }

        $this->activeSubscriptions[$name] = $subscriptions;
        $this->entryInstances[$name] = $instance;

        // First-class metadata-source registration (Step 3.5). Replaces the
        // brittle per-plugin `method_exists($manager,'registerProvider')`/FQCN
        // container-sniffing the anidb/myanimelist plugins used to do in their
        // own onEnable(): if the entry instance implements the shared typed
        // contract, the host registers it here, sniff-free. Deregistered in
        // disable() for a leak-free enable/disable cycle.
        $registeredSource = null;
        if ($this->sourceRegistry !== null && $instance instanceof MetadataSourceInterface) {
            $this->sourceRegistry->register($instance);
            $registeredSource = $instance->sourceName();
        }

        // First-class SUBTITLE-source registration (F3), the exact parallel of
        // the metadata-source branch above: an enabled plugin whose entry
        // instance implements the shared SubtitleSourceInterface is registered
        // into this worker's SubtitleSourceRegistry, sniff-free. F1
        // boot-activation therefore wires enabled subtitle plugins
        // automatically. Deregistered in disable() for a leak-free cycle.
        if ($this->subtitleSourceRegistry !== null && $instance instanceof SubtitleSourceInterface) {
            $this->subtitleSourceRegistry->register($instance);
        }

        // First-class THEME-source registration (S84), the third arm of the
        // same pattern. Replaces the never-called manifest `theme` key path
        // (the pre-S84 registry's registerFromPlugin(), deleted in S227), which
        // took a whole plugin-supplied CSS FILE; this one takes a token map
        // the host validates exhaustively against the @phlix/tokens
        // allowlist. Deregistered in disable() for a leak-free cycle.
        //
        // Unlike the two arms above, this one can REFUSE: a token that fails
        // {@see \Phlix\Theming\ThemeTokenValidator}'s grammar is a CSS
        // injection attempt, and failing the enable is the only honest
        // answer. Because this happens after the listeners were subscribed,
        // unwind them first — a plugin whose enable failed must not be left
        // handling events.
        if ($this->themeSourceRegistry !== null && $instance instanceof ThemeSourceInterface) {
            try {
                $this->themeSourceRegistry->register($instance);
            } catch (InvalidThemeDefinition $e) {
                $this->unwire($name, $instance);
                throw new PluginEnableException(sprintf(
                    'Plugin %s provided an invalid theme: %s',
                    $name,
                    $e->getMessage(),
                ), 0, $e);
            }
        }

        // First-class METADATA-WRITER registration (S87), the fourth arm of the
        // same typed-capability pattern: an enabled plugin whose entry instance
        // implements MetadataWriterInterface is registered into this worker's
        // MetadataWriterRegistry, sniff-free. Deregistered in disable() for a
        // leak-free cycle. Registration itself cannot refuse (unlike the theme
        // arm above) — deciding whether a write is SAFE is the writer's job at
        // drain time in the MetadataWriteWorker process (S88 is_writable()
        // pre-flight, S89 EmbeddedWritePolicy opt-in / MetadataOverwritePolicy
        // / per-file curation), never the host's at enable.
        if ($this->metadataWriterRegistry !== null && $instance instanceof MetadataWriterInterface) {
            $this->metadataWriterRegistry->register($instance);
        }

        return $registeredSource;
    }

    /**
     * Roll a partially-wired plugin back out of THIS worker.
     *
     * Undoes exactly what {@see self::wire()} did before it failed:
     * unsubscribes the listeners it registered, drops the metadata/subtitle
     * source registrations, and forgets the entry instance. Persistence is
     * untouched — `wire()` never writes any, and `enable()` fails before its
     * `setEnabled(true)`.
     *
     * @param string $name     Manifest name of the plugin being unwound.
     * @param object $instance The entry instance `wire()` built.
     */
    private function unwire(string $name, object $instance): void
    {
        foreach ($this->activeSubscriptions[$name] ?? [] as [$eventClass, $callable]) {
            $this->listenerRegistry->unsubscribe($eventClass, $callable);
        }
        unset($this->activeSubscriptions[$name], $this->entryInstances[$name]);

        if ($this->sourceRegistry !== null && $instance instanceof MetadataSourceInterface) {
            $this->sourceRegistry->deregisterInstance($instance);
        }
        if ($this->subtitleSourceRegistry !== null && $instance instanceof SubtitleSourceInterface) {
            $this->subtitleSourceRegistry->deregisterInstance($instance);
        }
        // S87: mirror of the metadata-writer arm in wire() — a failed wire must
        // not leave a half-enabled writer in the registry.
        if ($this->metadataWriterRegistry !== null && $instance instanceof MetadataWriterInterface) {
            $this->metadataWriterRegistry->deregisterInstance($instance);
        }
    }

    /**
     * Instantiate a plugin entry class.
     *
     * Preferred path: resolve via the host container (PHP-DI autowiring).
     * Plugins SHOULD keep an autowirable (all-optional) constructor and
     * receive their persisted settings through
     * {@see ConfigurableInterface::configure()} instead of the constructor.
     *
     * Compatibility fallback: an older plugin whose constructor REQUIRES the
     * settings array (e.g. `__construct(array $settings)`) cannot be
     * autowired — PHP-DI throws because it cannot guess an `array` value.
     * Rather than fail the enable outright, if the host container is a PHP-DI
     * factory we retry with the persisted settings bound to the first
     * `array`-typed (or untyped) required constructor parameter. This keeps
     * such plugins working until they migrate to {@see ConfigurableInterface}.
     * If the fallback is unavailable or does not apply, the original
     * resolution error is surfaced verbatim as a {@see PluginEnableException}
     * so the operator sees the real reason (e.g. "Parameter $apiKey has no
     * value guessable" → the plugin needs an autowirable constructor).
     *
     * @param InstalledPlugin $installed The installed plugin (source of settings).
     * @param string          $entryFqcn The manifest entry class FQCN.
     *
     * @return object The constructed entry instance.
     *
     * @throws PluginEnableException When neither path can build the entry class.
     */
    private function instantiateEntry(InstalledPlugin $installed, string $entryFqcn): object
    {
        try {
            $resolved = $this->container->get($entryFqcn);
        } catch (Throwable $getError) {
            return $this->fallbackOrThrow($installed, $entryFqcn, $getError);
        }
        if (is_object($resolved)) {
            return $resolved;
        }
        return $this->fallbackOrThrow(
            $installed,
            $entryFqcn,
            new \UnexpectedValueException(sprintf(
                'container resolved a non-object (%s)',
                get_debug_type($resolved),
            )),
        );
    }

    /**
     * Try the settings-constructor fallback, or throw a
     * {@see PluginEnableException} carrying the original resolution cause.
     */
    private function fallbackOrThrow(InstalledPlugin $installed, string $entryFqcn, Throwable $cause): object
    {
        $made = $this->makeWithSettings($entryFqcn, $installed->settings);
        if ($made !== null) {
            $this->logger()->info('plugin entry built via settings-constructor fallback', [
                'plugin' => $installed->name(),
                'entry'  => $entryFqcn,
            ]);
            return $made;
        }
        throw new PluginEnableException(sprintf(
            'Plugin %s entry class %s could not be resolved: %s',
            $installed->name(),
            $entryFqcn,
            $cause->getMessage(),
        ), 0, $cause);
    }

    /**
     * Best-effort construction of a legacy entry class whose constructor
     * requires the settings array, binding the persisted settings to that
     * parameter and letting the container autowire the rest.
     *
     * Returns null (so the caller falls back to the clean resolution error)
     * when the container is not a PHP-DI factory, the class is missing, the
     * constructor has no `array`-bindable required parameter, or `make()`
     * still cannot satisfy the remaining parameters.
     *
     * @param array<string, mixed> $settings Persisted settings map.
     */
    private function makeWithSettings(string $entryFqcn, array $settings): ?object
    {
        if (!$this->container instanceof FactoryInterface || !class_exists($entryFqcn)) {
            return null;
        }
        $paramName = self::settingsConstructorParam($entryFqcn);
        if ($paramName === null) {
            return null;
        }
        try {
            $made = $this->container->make($entryFqcn, [$paramName => $settings]);
        } catch (Throwable) {
            return null;
        }
        return is_object($made) ? $made : null;
    }

    /**
     * Name of the first REQUIRED constructor parameter that can accept the
     * settings array (typed `array`, or untyped). Returns null when the
     * constructor is absent, has no required parameters, or its required
     * parameters are all typed as something the settings array cannot fill
     * (a scalar/object) — in which case the settings-constructor fallback
     * does not apply.
     *
     * @param class-string $fqcn
     */
    private static function settingsConstructorParam(string $fqcn): ?string
    {
        try {
            $ctor = (new ReflectionClass($fqcn))->getConstructor();
        } catch (ReflectionException) {
            return null;
        }
        if ($ctor === null) {
            return null;
        }
        foreach ($ctor->getParameters() as $param) {
            if ($param->isOptional()) {
                continue;
            }
            $type = $param->getType();
            if ($type === null || ($type instanceof ReflectionNamedType && $type->getName() === 'array')) {
                return $param->getName();
            }
        }
        return null;
    }

    /**
     * Deliver the plugin's persisted settings to the entry instance via its
     * settings hook, if it exposes one.
     *
     * Prefers the typed {@see ConfigurableInterface}; also accepts a plugin
     * that declares a public `configure(array $settings)` method but has not
     * yet migrated to the interface (duck-typed, guarded so an unrelated
     * `configure()` — e.g. a no-arg one — is never called). A plugin that
     * received its settings through the constructor fallback and exposes no
     * hook is simply skipped.
     *
     * @param string $name Manifest name (for the error message).
     *
     * @throws PluginEnableException When the hook throws.
     */
    private function applyPersistedSettings(object $instance, InstalledPlugin $installed, string $name): void
    {
        if (!($instance instanceof ConfigurableInterface) && !self::hasConfigureHook($instance)) {
            return;
        }
        try {
            /** @var ConfigurableInterface $instance */
            $instance->configure($installed->settings);
        } catch (Throwable $e) {
            throw new PluginEnableException(sprintf(
                'Plugin %s configure() threw: %s',
                $name,
                $e->getMessage(),
            ), 0, $e);
        }
    }

    /**
     * Whether an entry instance exposes a public `configure()` method whose
     * first parameter can receive the settings array (typed `array`, untyped,
     * or variadic). Used to bridge plugins that predate
     * {@see ConfigurableInterface}. A `configure()` with no parameters (or a
     * non-array-compatible first parameter) is rejected so we never call the
     * wrong method.
     */
    private static function hasConfigureHook(object $instance): bool
    {
        if (!method_exists($instance, 'configure')) {
            return false;
        }
        try {
            $method = new \ReflectionMethod($instance, 'configure');
        } catch (ReflectionException) {
            return false;
        }
        if (!$method->isPublic() || $method->isStatic()) {
            return false;
        }
        $params = $method->getParameters();
        if ($params === []) {
            return false;
        }
        $type = $params[0]->getType();
        return $type === null
            || $params[0]->isVariadic()
            || ($type instanceof ReflectionNamedType && $type->getName() === 'array');
    }

    /**
     * Disable a plugin: unsubscribe its listeners, call `onDisable()`,
     * flip the `enabled` flag. The plugin files and per-plugin settings
     * stay on disk so re-enabling later is cheap.
     *
     * @throws PluginNotFoundException
     *
     * @since 0.10.0
     */
    public function disable(string $name): void
    {
        $installed = $this->repository->findByName($name);

        // The process-local teardown lives in unwireLocalProcess() so the
        // peer-worker reconcile (phlix-server-plugins-011) reuses the exact
        // same surfaces — no forked detach logic.
        $this->unwireLocalProcess($name);

        $this->repository->setEnabled($name, false);

        $this->auditLogger->logPluginAction(
            null,
            'disable',
            $name,
            ['directory' => $installed->directory],
        );
        $this->logger()->info('plugin disabled', [
            'plugin' => $name,
            'directory' => $installed->directory,
        ]);
        // phlix-server-plugins-011: loud lifecycle caveat on every mutation.
        $this->logger()->notice(self::RESTART_NOTICE, ['plugin' => $name]);
    }

    /**
     * Uninstall a plugin: disable first if needed, recursively delete
     * the plugin directory, delete the DB row.
     *
     * @throws PluginNotFoundException
     *
     * @since 0.10.0
     */
    public function uninstall(string $name): void
    {
        $installed = $this->repository->findByName($name);
        if ($installed->enabled) {
            $this->disable($name);
        }

        // S166: the enabled path above already detached via disable(); this
        // catches the uninstall-while-disabled case, where a lazy
        // getEntryInstance() (or an enable in a previous lifecycle) may still
        // have the plugin's ClassLoader on the chain about to point at the
        // directory deleted on the next line.
        $this->detachPluginAutoloaders($name);

        RecursiveDelete::remove($installed->directory);
        $this->repository->delete($name);

        $this->auditLogger->logPluginAction(
            null,
            'uninstall',
            $name,
            ['directory' => $installed->directory],
        );
        $this->logger()->info('plugin uninstalled', [
            'plugin' => $name,
            'directory' => $installed->directory,
        ]);
        // phlix-server-plugins-011: loud lifecycle caveat on every mutation.
        $this->logger()->notice(self::RESTART_NOTICE, ['plugin' => $name]);
    }

    /**
     * Require a plugin's generated composer autoloader and record exactly
     * which `spl_autoload` callables that require registered (S166).
     *
     * The require is `require_once`-guarded, so in one process a given plugin
     * path executes at most once: the diff around the require is the only
     * mechanism that can attribute new chain entries to this plugin (the file
     * itself returns nothing usable, and composer caches its loader instance
     * against re-registration). A `require_once` re-entry yields an empty
     * diff — for a plugin whose handles were taken off the chain by a prior
     * {@see disable()}/{@see uninstall()}, the exact captured callables are
     * re-attached instead, since the file cannot fire again here.
     *
     * Callables are tracked by object identity, never by string name: the
     * composer registration is the array callable `[$classLoader, 'loadClass']`
     * and two ClassLoader generations stringify identically.
     */
    private function loadPluginAutoloader(string $pluginName, string $autoloadFile): void
    {
        if (!is_file($autoloadFile)) {
            // Non-composer plugin (no generated vendor/autoload.php): nothing
            // to capture, nothing to unregister — behaviour unchanged.
            return;
        }

        $before = self::autoloadChainIds();
        require_once $autoloadFile;
        $fresh = self::newAutoloadCallables($before);

        if ($fresh !== []) {
            // The file genuinely executed: this generation replaces whatever
            // was recorded for this plugin (retire it off the chain first).
            $this->detachPluginAutoloaders($pluginName);
            $this->pluginAutoloaders[$pluginName] = ['loaders' => $fresh, 'registered' => true];

            return;
        }

        if (!isset($this->pluginAutoloaders[$pluginName]) || $this->pluginAutoloaders[$pluginName]['registered']) {
            // Either an autoload file that registers nothing, or a re-entry
            // whose handles are still attached — nothing to do.
            return;
        }

        foreach ($this->pluginAutoloaders[$pluginName]['loaders'] as $callable) {
            spl_autoload_register($callable);
        }
        $this->pluginAutoloaders[$pluginName]['registered'] = true;
    }

    /**
     * Take a plugin's captured autoloader callables off the `spl_autoload`
     * chain, keeping the handles for a later re-attach by
     * {@see self::loadPluginAutoloader()}. Safe to call repeatedly and safe
     * to call when nothing was captured or already detached.
     */
    private function detachPluginAutoloaders(string $pluginName): void
    {
        $captured = $this->pluginAutoloaders[$pluginName] ?? null;
        if ($captured === null || !$captured['registered']) {
            return;
        }

        foreach ($captured['loaders'] as $callable) {
            // spl_autoload_unregister() returns false for an already-gone
            // callable instead of raising — a double detach must not abort the
            // rest of disable()/uninstall().
            spl_autoload_unregister($callable);
        }
        $this->pluginAutoloaders[$pluginName]['registered'] = false;
    }

    /**
     * Identity keys of every callable currently on the `spl_autoload` chain,
     * in chain order.
     *
     * @return list<string>
     */
    private static function autoloadChainIds(): array
    {
        $ids = [];
        foreach (spl_autoload_functions() ?: [] as $callable) {
            $ids[] = self::autoloadCallableId($callable);
        }

        return $ids;
    }

    /**
     * Chain entries present now that were absent from `$beforeIds`, by
     * object identity.
     *
     * @param list<string> $beforeIds
     *
     * @return list<callable>
     */
    private static function newAutoloadCallables(array $beforeIds): array
    {
        $seen = array_flip($beforeIds);
        $fresh = [];
        foreach (spl_autoload_functions() ?: [] as $callable) {
            if (!isset($seen[self::autoloadCallableId($callable)])) {
                $fresh[] = $callable;
            }
        }

        return $fresh;
    }

    /**
     * Stable identity key for one `spl_autoload` callable: object id for
     * instance callables (two composer ClassLoader generations over the same
     * path are distinct objects but stringified-identical), class name for a
     * static-array callable, plain name otherwise.
     */
    private static function autoloadCallableId(mixed $callable): string
    {
        if (is_string($callable)) {
            return 'function:' . $callable;
        }

        if (is_object($callable)) {
            return 'object:' . spl_object_id($callable);
        }

        if (is_array($callable) && is_string($callable[1] ?? null)) {
            $target = $callable[0] ?? null;

            if (is_object($target)) {
                return 'object:' . spl_object_id($target) . '::' . $callable[1];
            }

            return 'class:' . (is_string($target) ? $target : gettype($target)) . '::' . $callable[1];
        }

        return 'opaque:' . gettype($callable);
    }

    /**
     * Snapshot of every installed plugin.
     *
     * @return list<InstalledPlugin>
     *
     * @since 0.10.0
     */
    public function listInstalled(): array
    {
        return $this->repository->listAll();
    }

    /**
     * Snapshot of every enabled plugin.
     *
     * @return list<InstalledPlugin>
     *
     * @since 0.10.0
     */
    public function getEnabled(): array
    {
        return $this->repository->listEnabled();
    }

    /**
     * Fetch a single installed plugin by manifest name.
     *
     * Thin facade over {@see PluginRepository::findByName()} so the admin
     * controllers (configure/detail endpoints) can read one plugin's
     * manifest + persisted settings without reaching past the loader.
     *
     * @param string $name Manifest name (e.g. `phlix-plugin-anidb`).
     *
     * @return InstalledPlugin Fully hydrated DTO (manifest + settings).
     *
     * @throws PluginNotFoundException When no row matches the name.
     *
     * @since 0.12.0 (S6 — plugin configure endpoint)
     */
    public function getInstalled(string $name): InstalledPlugin
    {
        return $this->repository->findByName($name);
    }

    /**
     * Persist a replacement settings map for an installed plugin.
     *
     * Thin facade over {@see PluginRepository::updateSettings()}. The
     * caller is responsible for validating/merging the map against the
     * manifest schema first; this method only writes the JSON blob.
     *
     * @param string               $name     Manifest name.
     * @param array<string, mixed> $settings Full settings map to store.
     *
     * @since 0.12.0 (S6 — plugin configure endpoint)
     */
    public function updateSettings(string $name, array $settings): void
    {
        $this->repository->updateSettings($name, $settings);
    }

    /**
     * Instantiate a plugin's entry class without calling onEnable().
     *
     * This is used by the admin API to access plugin methods like
     * `testCredentials()` without fully enabling the plugin (which
     * would subscribe event listeners and potentially perform I/O).
     *
     * The entry instance will have its `configure()` called with
     * the persisted settings so it can validate credentials.
     *
     * @param string $name Manifest name (e.g. `phlix-plugin-trakt`).
     *
     * @return object|null The entry instance, or null if the plugin
     *                    could not be instantiated.
     *
     * @throws PluginNotFoundException When no installed plugin matches the name.
     *
     * @since 0.18.0
     */
    public function getEntryInstance(string $name): ?object
    {
        $installed = $this->repository->findByName($name);

        $this->loadPluginAutoloader(
            $name,
            $installed->directory . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php',
        );

        $entryFqcn = $installed->manifest->entry;
        if (!class_exists($entryFqcn)) {
            $this->logger()->warning('plugin entry class does not exist', [
                'plugin' => $name,
                'entry' => $entryFqcn,
            ]);
            return null;
        }

        $instance = $this->instantiateEntry($installed, $entryFqcn);

        // Deliver settings so the plugin can use them for credential testing
        $this->applyPersistedSettings($instance, $installed, $name);

        return $instance;
    }

    /**
     * Re-attach every persisted-as-enabled plugin into THIS worker's dispatch
     * surfaces. Called from each resident worker's `onWorkerStart` (the HTTP
     * workers — playback → scrobble — and the `library-scan` managed worker —
     * `MediaItemAdded` → enrich) so that after any restart every enabled plugin
     * is actually subscribed to events and registered as a metadata source in
     * every worker that dispatches the events it cares about. This is the F1
     * keystone: without it, an admin "enable" only wires the single HTTP worker
     * that served the request and is lost on restart.
     *
     * WIRE-ONLY: uses {@see self::wire()}, which runs each plugin's (de-blocked,
     * boot-safe) `onEnable()` + subscribes + registers, but performs NO
     * persistence and writes NO audit row. It must NOT call {@see self::enable()}
     * — that would re-run `setEnabled()` + an `enable` audit row once per worker
     * (14+ HTTP workers + the managed workers) on every boot. The plugin is
     * already persisted-enabled; boot re-attach only mirrors that state into the
     * live worker.
     *
     * Idempotent: a plugin already wired in this worker (e.g. an admin enabled it
     * in this exact worker before this ran) is skipped. Failures are logged but
     * do not bubble up — one broken plugin must not block the rest from coming
     * online, nor stop the worker from serving.
     *
     * CRASH-ISOLATION-ONLY: that per-plugin catch boundary protects the WORKER
     * from a throwing plugin — it is not a sandbox. There is no resource, state,
     * or memory isolation between plugins, and the ComposerRunner
     * `--no-scripts --no-plugins` bounds stop install-time composer scripts
     * only, never the plugin's runtime code. Trust model:
     * docs/dev/PLUGIN_TRUST_MODEL.md.
     *
     * PREREQUISITE (item-5c3): every plugin's `onEnable()` must be non-blocking
     * (no network / migrations / blocking I/O — deferred to first use). A
     * blocking `onEnable()` here would hang the worker at boot across the whole
     * fleet, which is exactly the outage this call was reverted for in the past.
     *
     * @return void
     *
     * @since 0.10.0
     */
    public function bootstrapEnabled(): void
    {
        foreach ($this->repository->listEnabled() as $installed) {
            $name = $installed->name();
            if (isset($this->entryInstances[$name])) {
                // Already wired in this worker — nothing to do (idempotent).
                continue;
            }
            try {
                $this->wire($installed);
            } catch (Throwable $e) {
                $this->logger()->error('failed to bootstrap enabled plugin', [
                    'plugin' => $name,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Loud lifecycle caveat logged by EVERY plugin lifecycle mutation path
     * (install/update/enable/disable/uninstall, phlix-server-plugins-011).
     *
     * Durable state and the acting worker converge immediately, but a
     * resident peer worker keeps its already-LOADED classes until restart;
     * the fleet-stamp reconcile added by this step converges a peer's
     * listeners, entry instances and registry surfaces on the next request,
     * never its loaded class graph. The notice says so on every path.
     */
    public const RESTART_NOTICE =
        'plugin lifecycle changed: restart required for full effect '
        . '(resident workers keep their loaded classes until then)';

    /**
     * Lean per-row lifecycle snapshot for the fleet stamp and the peer
     * reconcile (phlix-server-plugins-041): exactly ONE indexed SELECT of
     * the three mutation-written columns, row-mapped with no DTO hydration.
     *
     * @return list<array{name:string,enabled:bool,version:string}>
     */
    public function stampRows(): array
    {
        return $this->repository->stampRows();
    }

    /**
     * Converge THIS worker's live plugin wiring with the durable `plugins`
     * rows (phlix-server-plugins-011). The peer counterpart of the operator
     * paths: plugins newly durable-enabled are brought in via
     * {@see self::wire()} — the boot posture, deliberately NO persistence
     * and NO audit row, because the operator path that flipped the flag
     * already did both (same symmetry {@see self::bootstrapEnabled()}
     * honors); plugins durable-disabled or uninstalled are detached via
     * {@see self::unwireLocalProcess()} — the exact surfaces
     * {@see self::disable()} uses.
     *
     * Per-plugin failures are logged and skipped (one broken plugin must not
     * abort the rest), mirroring {@see self::bootstrapEnabled()}.
     *
     * @return array{wired:int,unwired:int} counts for the caller's context.
     */
    public function reconcileWorkerWiring(): array
    {
        $enabledHere = [];
        foreach ($this->repository->stampRows() as $row) {
            if ($row['enabled']) {
                $enabledHere[$row['name']] = true;
            }
        }

        $wired = 0;
        $unwired = 0;

        $localKeys = array_unique(array_merge(
            array_keys($this->entryInstances),
            array_keys($this->activeSubscriptions),
        ));

        foreach ($localKeys as $name) {
            if (isset($enabledHere[$name])) {
                continue;
            }
            // Durable-disabled or the row is gone (peer uninstall): drop
            // this worker's listeners, instance and registry surfaces.
            $this->unwireLocalProcess($name);
            $unwired++;
        }

        foreach (array_keys($enabledHere) as $name) {
            if (isset($this->entryInstances[$name])) {
                continue;
            }
            try {
                $this->wire($this->repository->findByName($name));
                $wired++;
            } catch (Throwable $e) {
                $this->logger()->error('failed to reconcile enabled plugin', [
                    'plugin' => $name,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return ['wired' => $wired, 'unwired' => $unwired];
    }

    /**
     * The process-local detach steps formerly inline in {@see self::disable()}
     * — unsubscribe this worker's listeners, deregister the instance from the
     * capability registries it touched, run onDisable() best-effort, drop the
     * live instance handle, and take the plugin's composer ClassLoader off the
     * spl_autoload chain (S166, AFTER onDisable so shutdown code can still
     * autoload).
     *
     * Performs NO persistence and writes NO audit row: durable state belongs to
     * {@see self::disable()} (operator path), and a peer worker reconciling via
     * {@see self::reconcileWorkerWiring()} must never duplicate either.
     */
    private function unwireLocalProcess(string $name): void
    {
        foreach ($this->activeSubscriptions[$name] ?? [] as [$eventClass, $callable]) {
            $this->listenerRegistry->unsubscribe($eventClass, $callable);
        }
        unset($this->activeSubscriptions[$name]);

        $instance = $this->entryInstances[$name] ?? null;
        if ($instance !== null) {
            // Deregister the metadata source first (Step 3.5) so the registry
            // never holds a reference to a plugin that is on its way down — the
            // mirror of the enable()-time register(). Truly removes the entry
            // (no leak across enable/disable cycles).
            if ($this->sourceRegistry !== null && $instance instanceof MetadataSourceInterface) {
                $this->sourceRegistry->deregisterInstance($instance);
            }
            // Mirror for subtitle sources (F3): truly removes the entry so an
            // enable → disable cycle leaves the registry as it started.
            if ($this->subtitleSourceRegistry !== null && $instance instanceof SubtitleSourceInterface) {
                $this->subtitleSourceRegistry->deregisterInstance($instance);
            }
            // Mirror for theme sources (S84): removes every theme this source
            // contributed, so an enable → disable cycle leaves the theme
            // registry exactly as it started.
            if ($this->themeSourceRegistry !== null && $instance instanceof ThemeSourceInterface) {
                $this->themeSourceRegistry->deregisterInstance($instance);
            }
            // Mirror for metadata writers (S87): truly removes the entry so an
            // enable → disable cycle leaves the writer registry as it started.
            if ($this->metadataWriterRegistry !== null && $instance instanceof MetadataWriterInterface) {
                $this->metadataWriterRegistry->deregisterInstance($instance);
            }
            try {
                $instance->onDisable();
            } catch (Throwable $e) {
                $this->logger()->warning('plugin onDisable() threw — disable continues', [
                    'plugin' => $name,
                    'error' => $e->getMessage(),
                ]);
            }
        }
        unset($this->entryInstances[$name]);

        $this->detachPluginAutoloaders($name);
    }

    /**
     * Whether THIS process currently holds live wiring for the plugin —
     * an instance, subscriptions, or its composer ClassLoader attached.
     */
    private function isWiredLocally(string $name): bool
    {
        return isset($this->entryInstances[$name])
            || isset($this->activeSubscriptions[$name])
            || ($this->pluginAutoloaders[$name]['registered'] ?? false) === true;
    }

    /**
     * Operator override env var that opts back into installing **unverified**
     * (un-pinned) plugin sources. Mirrors the `PHLIX_PLUGINS_ALLOW_HTTP`
     * pattern in {@see HttpInstaller}. Default-deny when unset.
     */
    public const ALLOW_UNVERIFIED_ENV = 'PHLIX_PLUGINS_ALLOW_UNVERIFIED';

    /**
     * Default-deny gate (SV-S2b): refuse an install whose artifact is not
     * pinned by a sha256 digest, unless the operator set
     * {@see self::ALLOW_UNVERIFIED_ENV}.
     *
     * Local sources (`file://` or a bare path) are subject to the
     * phlix-server-plugins-003/036 rules, not the "always allowed" posture
     * this gate once had:
     *  - a CATALOG-SOURCED install never accepts a local source — catalog
     *    content must not be able to steer the server's own filesystem;
     *  - when local source roots are configured
     *    ({@see HttpInstaller::localSourcesRoots()}, non-null), a local
     *    source must resolve inside one of them; outside is refused.
     * With no roots configured the legacy operator-local/dev posture stands
     * (the supply-chain pin does not apply to bytes already on the box).
     *
     * @throws PluginInstallException When the source is catalog-sourced and
     *         local, when a local source is outside the configured roots, or
     *         when the source is remote, un-pinned, and the override is not
     *         enabled.
     */
    private function assertVerifiedOrOverride(string $sourceUrl, ?string $expectedSha256, bool $catalogSourced): void
    {
        $scheme = strtolower((string) parse_url(trim($sourceUrl), PHP_URL_SCHEME));
        $isLocal = $scheme === 'file' || $scheme === '';

        if ($catalogSourced && $isLocal) {
            // phlix-server-plugins-003/036: never let catalog content point at
            // local files — checked before the pinned early-return on purpose.
            throw new PluginInstallException(sprintf(
                'Refusing catalog-sourced plugin install from %s: local file sources are never allowed.',
                $sourceUrl,
            ));
        }

        if ($isLocal && HttpInstaller::localSourcesRoots() !== null) {
            if (!HttpInstaller::pathWithinLocalSourceRoots($sourceUrl)) {
                throw new PluginInstallException(sprintf(
                    'Refusing local plugin source %s: path is outside the configured local plugin source roots '
                    . '(PHLIX_PLUGINS_LOCAL_SOURCES / config local_sources_roots).',
                    $sourceUrl,
                ));
            }
        }

        if ($expectedSha256 !== null && $expectedSha256 !== '') {
            return; // pinned — SV-S1b verifies the bytes against this digest.
        }

        if ($isLocal) {
            return; // local source inside (unconfigured) trust — pin is not applicable.
        }

        if (self::allowUnverifiedInstalls()) {
            $this->logger()->warning('installing UNVERIFIED (un-pinned) plugin source — override is enabled', [
                'source' => $sourceUrl,
            ]);
            return;
        }

        throw new PluginInstallException(sprintf(
            'Refusing to install unverified plugin source %s: the catalog entry has no pinned '
            . 'artifact sha256 (schemaVersion 1 / un-pinned). Set %s=1 to override.',
            $sourceUrl,
            self::ALLOW_UNVERIFIED_ENV,
        ));
    }

    /**
     * Whether the operator has opted into unverified installs via the env var
     * (true words under the estate env-bool law, {@see EnvConfig::bool}, E-04).
     */
    private static function allowUnverifiedInstalls(): bool
    {
        return EnvConfig::bool(self::ALLOW_UNVERIFIED_ENV);
    }

    /**
     * Compare the manifest's `phlix_min_server_version` against
     * {@see Version::STRING} using {@see version_compare()}.
     */
    private static function satisfiesServerVersion(string $minVersion): bool
    {
        if ($minVersion === '') {
            return true;
        }
        return version_compare(Version::STRING, $minVersion, '>=');
    }

    /**
     * Translate a `[eventClass => handler]` entry from
     * {@see LifecycleInterface::subscribedEvents()} into a PHP callable
     * suitable for {@see ListenerRegistry::subscribe()}.
     *
     * @param string|callable $handler
     *
     * @throws PluginEnableException
     */
    private static function resolveCallable(
        LifecycleInterface $instance,
        $handler,
        string $pluginName,
        string $eventClass,
    ): callable {
        if (is_string($handler)) {
            if (!method_exists($instance, $handler)) {
                throw new PluginEnableException(sprintf(
                    'Plugin %s declared method %s for event %s but the entry class does not implement it.',
                    $pluginName,
                    $handler,
                    $eventClass,
                ));
            }
            /** @var callable $callable */
            $callable = [$instance, $handler];
            return $callable;
        }

        if (is_callable($handler)) {
            return $handler;
        }

        throw new PluginEnableException(sprintf(
            'Plugin %s subscribedEvents()[%s] must be a method name or callable.',
            $pluginName,
            $eventClass,
        ));
    }

    /**
     * Materialise default settings from the manifest's `settings`
     * schema, falling back to `null` for keys without a `default`.
     *
     * EVERY declared setting key is always given a slot: the declared
     * `default` when present, otherwise `null`. A `required: true`
     * setting with no `default` is therefore materialised as `null`
     * (a slot is still created) — `required` is **advisory** metadata
     * for the settings UI, not a load-time rejection. This keeps the
     * materialised array's key-set identical to the manifest's
     * declared key-set and avoids silently dropping required-but-
     * defaultless keys.
     *
     * @return array<string, mixed>
     */
    private static function defaultSettings(Manifest $manifest): array
    {
        $defaults = [];
        foreach (SettingsMasker::declaredSettings($manifest) as $key => $schema) {
            $defaults[$key] = $schema['default'] ?? null;
        }
        return $defaults;
    }

    /**
     * Lazy plugins-channel logger.
     */
    private function logger(): StructuredLogger
    {
        if ($this->logger === null) {
            $this->logger = LoggerFactory::get(LogChannels::PLUGINS);
        }
        return $this->logger;
    }
}
