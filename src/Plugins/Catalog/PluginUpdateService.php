<?php

/**
 * Phlix media server component: Catalog.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Plugins\Catalog;

use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Net\SsrfGuard;
use Phlix\Plugins\InstalledPlugin;
use Phlix\Plugins\Manifest;
use Phlix\Plugins\PluginLoader;

/**
 * Checks installed plugins for newer versions and applies updates.
 *
 * Version parity law (phlix-server-plugins-006): what the check advertises is
 * what the update installs — never repo HEAD while the install runs at a pin.
 * The repository is resolved by matching the installed plugin's name against
 * the configured plugin {@see PluginCatalogService catalogs} — so any catalog
 * plugin can be update-checked without persisting an install URL. A plugin not
 * present in any catalog is reported as "not checkable" rather than erroring
 * the whole sweep.
 *
 *  - A catalog entry carrying a pin (schemaVersion 2: `ref` + `artifactSha256`
 *    — the same pin {@see PluginCatalogService::pinFor()} threads into the
 *    install) is checked against the version the catalog declares AT THAT REF
 *    (`entry->version`), with no manifest fetch at all: the pinned bytes are
 *    immutable, so the declared version is the honest answer. Comparing repo
 *    HEAD against a pinned install produced permanent phantom "update
 *    available" rows and a reinstall of the same bytes on every poll.
 *  - An un-pinned entry (schemaVersion 1 / third-party) installs exactly what
 *    the repository's default branch carries, so its check reads the source
 *    repository's own `plugin.json` manifest at HEAD — check and install
 *    resolve the same ref by construction.
 *
 * The reported `'to'` of an applied update is the version of the manifest
 * `install()` actually returned — the bytes that landed — never the version
 * the check merely advertised.
 *
 * Updating re-runs the normal install from the resolved repo URL, which the
 * installer performs in place (it replaces `var/plugins/<name>/`), so an update
 * is just a fresh install of the latest tarball — except when the pinned
 * version already equals the installed one, which short-circuits to zero
 * reinstall ({@see update()}).
 *
 * The network fetch is injectable for offline tests.
 *
 * SECURITY (phlix-server-plugins-002): a catalog entry's repo URL is
 * attacker-influenced content — third-party catalogs are a supported
 * configuration. Both fetch legs through this service are therefore
 * validated before any socket is opened: the update-check refuses a
 * non-public (link-local/private/loopback) or local-scheme manifest URL,
 * and the update leg installs strictly under the catalog-sourced posture
 * the loader and installer enforce (local schemes never admitted).
 *
 * @package Phlix\Plugins\Catalog
 * @since 0.39.0
 */
final class PluginUpdateService
{
    /** Per-fetch timeout (seconds) for a plugin's manifest. */
    private const FETCH_TIMEOUT = 10;

    /**
     * Fixed curated copy for every manifest-fetch failure surface —
     * transport death and a refused catalog source alike (INFO-SERVER-62:
     * the wire never carries cause prose; repo + reason go to the log).
     */
    private const CURATED_FETCH_FAILURE = 'The plugin manifest could not be fetched from its catalog repository.';

    /** @var callable(string, int): string */
    private $fetcher;

    /**
     * @param PluginLoader         $loader  Installed-plugin list + install engine.
     * @param PluginCatalogService $catalog Catalog source of name → repo URLs.
     * @param (callable(string, int): string)|null $fetcher Network fetcher;
     *        defaults to the catalog service's `file_get_contents` impl.
     */
    public function __construct(
        private readonly PluginLoader $loader,
        private readonly PluginCatalogService $catalog,
        ?callable $fetcher = null,
    ) {
        $this->fetcher = $fetcher ?? PluginCatalogService::defaultFetcher();
    }

    /**
     * Check every installed plugin for a newer version.
     *
     * @return array{
     *     updates: list<array{
     *         name: string, installed_version: string, latest_version: ?string,
     *         update_available: bool, repo: ?string, checkable: bool, error: ?string
     *     }>,
     *     available: int
     * }
     *
     * @since 0.39.0
     */
    public function checkUpdates(): array
    {
        $index = $this->catalogIndex();
        $updates = [];
        $available = 0;

        foreach ($this->loader->listInstalled() as $plugin) {
            $name = $plugin->manifest->name;
            $installed = $plugin->manifest->version;
            $repo = $index['byName'][$name] ?? null;

            $row = [
                'name' => $name,
                'installed_version' => $installed,
                'latest_version' => null,
                'update_available' => false,
                'repo' => $repo,
                'checkable' => $repo !== null,
                'error' => null,
            ];

            if ($repo === null) {
                $row['error'] = 'Not found in any configured catalog — cannot check for updates.';
                $updates[] = $row;
                continue;
            }

            $pin = $index['pins'][$repo] ?? null;
            if ($pin !== null) {
                // phlix-server-plugins-006: the install leg runs at this entry's
                // pinned ref (the same first-verified entry
                // PluginCatalogService::pinFor() resolves), so the advertised
                // version is the one the catalog declares at that ref — the
                // pinned bytes are immutable (artifactSha256-verified), so a
                // HEAD fetch could only LIE about what an update would bring.
                // No network leg runs on this path at all.
                $declared = trim($pin->version);
                if ($declared === '') {
                    $row['error'] = 'Could not read the latest version: the catalog pins this '
                        . 'plugin to a ref but declares no version for it.';
                    $updates[] = $row;
                    continue;
                }
                $row['latest_version'] = $declared;
                $row['update_available'] = version_compare($declared, $installed, '>');
                if ($row['update_available']) {
                    $available++;
                }
                $updates[] = $row;
                continue;
            }

            try {
                $latest = $this->fetchLatestVersion($repo);
            } catch (\Throwable $e) {
                $row['error'] = 'Could not read the latest version: ' . $e->getMessage();
                $updates[] = $row;
                continue;
            }

            $row['latest_version'] = $latest;
            $row['update_available'] = $latest !== null && version_compare($latest, $installed, '>');
            if ($row['update_available']) {
                $available++;
            }
            $updates[] = $row;
        }

        return ['updates' => $updates, 'available' => $available];
    }

    /**
     * Update one installed plugin to the latest version from its catalog repo.
     *
     * @param string $name The installed plugin's manifest name.
     *
     * @return Manifest The freshly-installed manifest — or the already-installed
     *         manifest untouched when the catalog pin already equals the
     *         installed version (zero-reinstall short-circuit, see below).
     *
     * @throws \RuntimeException When the plugin is not in any catalog (no repo
     *         to update from). Install failures propagate from the loader.
     *
     * @since 0.39.0
     */
    public function update(string $name): Manifest
    {
        $index = $this->catalogIndex();
        $repo = $index['byName'][$name] ?? null;
        if ($repo === null) {
            throw new \RuntimeException(sprintf(
                'Plugin "%s" is not in any configured catalog, so it has no source to update from.',
                $name,
            ));
        }
        // SV-B2: thread the catalog pin (artifactSha256 + ref) into the install
        // so a pinned official plugin clears the SV-S2b default-deny. An
        // un-pinned (schemaVersion 1 / third-party) entry yields [null, null]
        // and stays on the default-deny path unchanged.
        [$sha, $ref] = $this->catalog->pinFor($repo);
        // phlix-server-plugins-006 (zero-reinstall short-circuit): when the
        // entry is pinned AND the installed version already equals the version
        // the catalog declares at that ref, an update can bring no newer bytes
        // — the pinned artifact is digest-immutable. Reinstalling the same
        // bytes on every poll was the churn half of the phantom-update bug
        // (it amplifies the plugins-026/027 row-loss and destination-delete
        // windows). Return the installed manifest as the honest "already at the
        // offered version" answer. Un-pinned entries never short-circuit: their
        // install target is a MOVING HEAD, so an explicit update() is a genuine
        // operator refresh even when the version string happens to match.
        if ($ref !== null) {
            $pin = $index['pins'][$repo] ?? null;
            $installedPlugin = $this->installedPlugin($name);
            if (
                $pin !== null
                && $installedPlugin !== null
                && trim($pin->version) !== ''
                && version_compare($installedPlugin->manifest->version, trim($pin->version), '==')
            ) {
                return $installedPlugin->manifest;
            }
        }
        // phlix-server-plugins-002/036: this source URL is catalog content, so
        // the install runs under the catalog-sourced posture — the loader and
        // installer refuse local schemes outright and every http(s) leg faces
        // the SSRF guard before a socket opens.
        return $this->loader->install($repo, $sha, $ref, true);
    }

    /**
     * Update every installed plugin that has a newer version available.
     *
     * The reported `'to'` is the version of the manifest `install()` returned —
     * the bytes that actually landed (phlix-server-plugins-006). It is never
     * the version the check merely advertised: under the old HEAD-vs-pin drift
     * the audit row recorded a version no install ever produced.
     *
     * @return array{
     *     updated: list<array{name: string, from: string, to: string}>,
     *     failed: list<array{name: string, error: string}>
     * }
     *
     * @since 0.39.0
     */
    public function updateAll(): array
    {
        $updated = [];
        $failed = [];

        foreach ($this->checkUpdates()['updates'] as $row) {
            if ($row['update_available'] !== true) {
                continue;
            }
            try {
                // plugins-006: 'to' comes from the manifest that landed, not
                // from the row the check advertised.
                $manifest = $this->update($row['name']);
                $updated[] = [
                    'name' => $row['name'],
                    'from' => $row['installed_version'],
                    'to' => $manifest->version,
                ];
            } catch (\Throwable $e) {
                $failed[] = ['name' => $row['name'], 'error' => $e->getMessage()];
            }
        }

        return ['updated' => $updated, 'failed' => $failed];
    }

    /**
     * Resolve every configured catalog in ONE aggregate pass into the two
     * lookup maps the service needs:
     *
     *  - `byName`: installed-plugin manifest name → repo URL. The first
     *    catalog that lists a name wins (matching the catalog browse de-dup),
     *    exactly as the historic {@see repoByName()} law this replaces.
     *  - `pins`: repo URL → the first catalog entry for that repo that
     *    {@see CatalogEntry::verified()} (carries ref + artifactSha256). This
     *    mirrors {@see PluginCatalogService::pinFor()}'s selection for a repo
     *    needle (same aggregate iteration order, same verified-only gate), so
     *    the entry whose `version` the check compares against is the SAME
     *    entry whose pin the install leg threads — check and install can never
     *    disagree (phlix-server-plugins-006).
     *
     * S-server-plugins-09: aggregate() is now the per-source TTL cache, so
     * this fan-out (and pinFor()'s through the same door) is served from the
     * cached state — a warm process performs zero outbound catalog fetches.
     *
     * @return array{byName: array<string, string>, pins: array<string, CatalogEntry>}
     */
    private function catalogIndex(): array
    {
        $byName = [];
        $pins = [];
        foreach ($this->catalog->aggregate()['catalogs'] as $catalog) {
            foreach ($catalog['plugins'] as $entry) {
                if (!isset($byName[$entry->name]) && $entry->repo !== '') {
                    $byName[$entry->name] = $entry->repo;
                }
                if ($entry->repo !== '' && $entry->verified() && !isset($pins[$entry->repo])) {
                    $pins[$entry->repo] = $entry;
                }
            }
        }
        return ['byName' => $byName, 'pins' => $pins];
    }

    /**
     * The installed plugin registered under `$name`, or null when it is not
     * installed (update() then proceeds to a plain install).
     */
    private function installedPlugin(string $name): ?InstalledPlugin
    {
        foreach ($this->loader->listInstalled() as $plugin) {
            if ($plugin->manifest->name === $name) {
                return $plugin;
            }
        }
        return null;
    }

    /**
     * Fetch a repository's own `plugin.json` and return its `version`, or null
     * when the manifest has no usable version string.
     *
     * @throws \RuntimeException Fixed curated copy on transport failure, a
     *         refused catalog source, or non-JSON response — the real cause is
     *         logged, never carried (INFO-SERVER-62, E2 laundering leg;
     *         plugins-002 guard leg).
     */
    private function fetchLatestVersion(string $repo): ?string
    {
        $url = CatalogSourceResolver::normalize($repo, 'plugin.json');

        // phlix-server-plugins-002: the refusal runs BEFORE the fetcher is
        // even invoked, so a hostile catalog entry (repo resolved to a
        // link-local/private address or a local scheme) opens no socket.
        $this->assertCatalogSourceAllowed($repo, $url);

        try {
            $body = ($this->fetcher)($url, self::FETCH_TIMEOUT);
        } catch (\Throwable $e) {
            // INFO-SERVER-62 (E2 laundering leg): transport errors surface as
            // exception text embedding the upstream URL, and checkUpdates()
            // echoes this rethrow's getMessage() into the row a client reads
            // (HTTP 200 body). The wire carries the fixed curated copy; class
            // + cause go to the log only — the estate E2 law exactly as the
            // E2W wave's internalFailure() ships it. (The update() refusal
            // 404 copy is curated by update() itself; it never reaches this
            // leg. Srvtail-R1 overstatement folded 2026-11-04.) Teeth:
            // PluginUpdateServiceTest::test_transport_failure_* and
            // PluginCatalogControllerTest::test_updates_leg_surfaces_* —
            // all three redden on reverting this block.
            LoggerFactory::get(LogChannels::PLUGINS)->error(
                'Plugin manifest fetch failed',
                ['repo' => $repo, 'exception' => get_class($e), 'message' => $e->getMessage()]
            );

            throw new \RuntimeException(self::CURATED_FETCH_FAILURE, 0, $e);
        }

        /** @var mixed $decoded */
        $decoded = json_decode($body, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException('plugin.json was not valid JSON.');
        }

        $version = $decoded['version'] ?? null;
        return is_string($version) && trim($version) !== '' ? trim($version) : null;
    }

    /**
     * Per-leg source guard for catalog-driven fetches
     * (phlix-server-plugins-002). The manifest URL a catalog entry resolves
     * to must be http(s) and SSRF-public; a local scheme or any non-public
     * resolution (loopback, link-local — the cloud metadata address is the
     * reference attack — private ranges) is refused before a socket opens.
     * Refusal detail goes to the PLUGINS log; the exception carries only
     * the curated copy, so every wire surface a row reaches stays
     * information-free (INFO-SERVER-62 posture).
     *
     * @throws \RuntimeException Carrying {@see self::CURATED_FETCH_FAILURE}.
     */
    private function assertCatalogSourceAllowed(string $repo, string $url): void
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        if ($scheme !== 'http' && $scheme !== 'https') {
            LoggerFactory::get(LogChannels::PLUGINS)->error(
                'Plugin catalog source refused',
                ['repo' => $repo, 'reason' => 'local or unsupported scheme: ' . $scheme]
            );

            throw new \RuntimeException(self::CURATED_FETCH_FAILURE);
        }

        try {
            SsrfGuard::assertPublicUrl($url);
        } catch (\InvalidArgumentException $e) {
            LoggerFactory::get(LogChannels::PLUGINS)->error(
                'Plugin catalog source refused',
                ['repo' => $repo, 'reason' => $e->getMessage()]
            );

            throw new \RuntimeException(self::CURATED_FETCH_FAILURE, 0, $e);
        }
    }
}
