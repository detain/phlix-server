<?php

/**
 * Phlix media server component: Repository.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Plugins\Repository;

use Phlix\Common\Time\StampClock;
use Phlix\Common\Util\RowMap;
use DateTimeImmutable;
use Phlix\Common\Uuid;
use Phlix\Plugins\Exception\PluginNotFoundException;
use Phlix\Plugins\InstalledPlugin;
use Phlix\Plugins\Manifest;
use Phlix\Shared\Database\UpsertSyntax;
use Workerman\MySQL\Connection;

/**
 * Workerman\MySQL-backed CRUD for the `plugins` table created in
 * migration `003_plugins.sql`.
 *
 * All queries are parameterized — never interpolate user input into the
 * SQL string. The repository hands back fully-hydrated
 * {@see InstalledPlugin} DTOs so the loader doesn't deal in raw rows.
 *
 * @package Phlix\Plugins\Repository
 * @since 0.10.0
 */
class PluginRepository
{
    /**
     * Absolute base directory under which every plugin's install
     * subdirectory lives. Injected so unit tests can swap in a tmpdir.
     */
    private string $pluginsBaseDir;

    public function __construct(
        private readonly Connection $db,
        string $pluginsBaseDir,
    ) {
        $this->pluginsBaseDir = rtrim($pluginsBaseDir, DIRECTORY_SEPARATOR);
    }

    /**
     * Persist (or refresh) a plugin row — ONE atomic statement.
     *
     * Replaces the old delete-then-insert pair of {@see self::insert()}
     * (phlix-server-plugins-026): a crash between the two statements used
     * to lose the row — and with it the plugin's settings (OAuth tokens).
     * The row's UNIQUE `name` key makes a single INSERT ... ON DUPLICATE
     * KEY UPDATE the honest shape of "replace this plugin's record".
     *
     * On conflict the UPDATE arm refreshes version/type/entry/enabled and
     * both JSON blobs but deliberately does NOT touch `id`, `name`, or
     * `installed_at`: a re-install keeps the row's original identity and
     * its first-install date (the old pair reset both).
     *
     * @param Manifest             $manifest   Parsed manifest of the plugin.
     * @param bool                 $enabled    Enabled flag to persist.
     * @param array<string, mixed> $settings   Full settings map to store.
     * @param string|null          $existingId Id of the row being replaced
     *                                         (null on a brand-new install;
     *                                         the conflicting row's id is
     *                                         kept either way).
     *
     * @return string The id the row now holds.
     *
     * @throws \JsonException When settings or the manifest cannot be
     *                        JSON-encoded (phlix-server-plugins-017). Both
     *                        blobs are encoded BEFORE the statement is
     *                        issued, so an unencodable map fails loudly
     *                        instead of writing a silent '' blob into
     *                        settings_json/manifest_json.
     */
    public function upsert(
        Manifest $manifest,
        bool $enabled,
        array $settings,
        ?string $existingId = null
    ): string {
        $id = $existingId ?? self::generateUuid();
        $this->db->query(
            UpsertSyntax::adapt(
                'INSERT INTO plugins '
                . '(id, name, version, type, entry, enabled, installed_at, settings_json, manifest_json) '
                . 'VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?) '
                . 'AS new_row '
                . 'ON DUPLICATE KEY UPDATE '
                . 'version = new_row.version, type = new_row.type, entry = new_row.entry, '
                . 'enabled = new_row.enabled, settings_json = new_row.settings_json, '
                . 'manifest_json = new_row.manifest_json'
            ),
            [
                $id,
                $manifest->name,
                $manifest->version,
                $manifest->type,
                $manifest->entry,
                $enabled ? 1 : 0,
                // S-server-plugins-25: the ONE php-mint stamp idiom (UTC axis).
                StampClock::stamp(),
                json_encode($settings, JSON_THROW_ON_ERROR),
                json_encode($manifest->toArray(), JSON_THROW_ON_ERROR),
            ],
        );
        return $id;
    }

    /**
     * Look up an installed plugin by manifest name.
     *
     * @param string $name Manifest `name` field, e.g. `phlix-plugin-lastfm`.
     *
     * @return InstalledPlugin Fully hydrated DTO.
     *
     * @throws PluginNotFoundException When no row matches the name.
     *
     * @since 0.10.0
     */
    public function findByName(string $name): InstalledPlugin
    {
        $rows = $this->db->query(
            'SELECT id, name, version, type, entry, enabled, installed_at, settings_json, manifest_json '
            . 'FROM plugins WHERE name = ? LIMIT 1',
            [$name],
        );

        if (!is_array($rows) || count($rows) === 0) {
            throw new PluginNotFoundException(sprintf('No installed plugin named "%s".', $name));
        }

        $row = $rows[0];
        if (!is_array($row)) {
            throw new PluginNotFoundException(sprintf('No installed plugin named "%s".', $name));
        }

        return $this->hydrate(\Phlix\Common\Util\RowMap::fromMixed($row));
    }

    /**
     * Whether a plugin with the given name is installed.
     *
     * @param string $name Manifest name.
     *
     * @since 0.10.0
     */
    public function existsByName(string $name): bool
    {
        $rows = $this->db->query('SELECT 1 FROM plugins WHERE name = ? LIMIT 1', [$name]);
        return is_array($rows) && count($rows) > 0;
    }

    /**
     * Update the enabled flag for a plugin.
     *
     * @param string $name    Manifest name.
     * @param bool   $enabled New enabled value.
     *
     * @since 0.10.0
     */
    public function setEnabled(string $name, bool $enabled): void
    {
        $this->db->query(
            'UPDATE plugins SET enabled = ? WHERE name = ?',
            [$enabled ? 1 : 0, $name],
        );
    }

    /**
     * Replace the settings JSON blob for a plugin.
     *
     * @param string               $name     Manifest name.
     * @param array<string, mixed> $settings New settings map.
     *
     * @throws \JsonException When the settings map cannot be JSON-encoded
     *                        (phlix-server-plugins-017) — thrown before the
     *                        UPDATE is issued, so settings_json is never
     *                        blanked with a silent '' blob.
     *
     * @since 0.10.0
     */
    public function updateSettings(string $name, array $settings): void
    {
        $this->db->query(
            'UPDATE plugins SET settings_json = ? WHERE name = ?',
            [json_encode($settings, JSON_THROW_ON_ERROR), $name],
        );
    }

    /**
     * Delete the plugin row.
     *
     * @param string $name Manifest name.
     *
     * @since 0.10.0
     */
    public function delete(string $name): void
    {
        $this->db->query('DELETE FROM plugins WHERE name = ?', [$name]);
    }

    /**
     * Lean stamp rows for the fleet-convergence read (phlix-server-plugins-041).
     *
     * Exactly ONE SELECT of the three columns every lifecycle mutation
     * writes — `name`, `enabled`, `version` — row-mapped WITHOUT hydrating
     * DTOs: the per-request stamp path must not json_decode two blobs and
     * build a DateTimeImmutable + Manifest per installed row. Full hydration
     * stays where a caller actually consumes the DTO ({@see listAll()},
     * {@see listEnabled()}, {@see findByName()}).
     *
     * @return list<array{name:string,enabled:bool,version:string}>
     */
    public function stampRows(): array
    {
        $rows = $this->db->query('SELECT name,enabled,version FROM plugins ORDER BY name');

        $out = [];
        foreach (\Phlix\Common\Util\RowMap::listFromMixed($rows) as $row) {
            $enabledRaw = $row['enabled'] ?? 0;
            $out[] = [
                'name' => \Phlix\Common\Util\RowMap::str($row, 'name', ''),
                'enabled' => is_scalar($enabledRaw) && (int) $enabledRaw === 1,
                'version' => \Phlix\Common\Util\RowMap::str($row, 'version', ''),
            ];
        }

        return $out;
    }

    /**
     * List every installed plugin.
     *
     * @return list<InstalledPlugin>
     *
     * @since 0.10.0
     */
    public function listAll(): array
    {
        $rows = $this->db->query(
            'SELECT id, name, version, type, entry, enabled, installed_at, settings_json, manifest_json '
            . 'FROM plugins ORDER BY name ASC',
        );

        return $this->mapToPlugins($rows);
    }

    /**
     * List every enabled plugin.
     *
     * @return list<InstalledPlugin>
     *
     * @since 0.10.0
     */
    public function listEnabled(): array
    {
        $rows = $this->db->query(
            'SELECT id, name, version, type, entry, enabled, installed_at, settings_json, manifest_json '
            . 'FROM plugins WHERE enabled = 1 ORDER BY name ASC',
        );

        return $this->mapToPlugins($rows);
    }

    /**
     * Hydrate a mixed result-set into a list of InstalledPlugin objects.
     *
     * @param mixed $rows Raw `$db->query()` result.
     * @return list<InstalledPlugin>
     */
    private function mapToPlugins(mixed $rows): array
    {
        $out = [];
        foreach (\Phlix\Common\Util\RowMap::listFromMixed($rows) as $row) {
            $out[] = $this->hydrate($row);
        }
        return $out;
    }

    /**
     * Absolute filesystem path of the plugin's install directory.
     *
     * @param string $name Manifest name.
     *
     * @since 0.10.0
     */
    public function directoryFor(string $name): string
    {
        return $this->pluginsBaseDir . DIRECTORY_SEPARATOR . $name;
    }

    /**
     * Construct an {@see InstalledPlugin} from a raw DB row.
     *
     * @param array<string, mixed> $row
     */
    private function hydrate(array $row): InstalledPlugin
    {
        // E-09 cohort 5a: RowMap folds (defaults transcribed verbatim; the
        // json walkers, the try/catch epoch arm below and the is_scalar legs
        // are pre-fold shapes kept as-is). Byte-identity pinned by the
        // legacy-oracle vectors in tests/Unit/Plugins/Repository/PluginRepositoryTest.php.
        $manifestJson = RowMap::str($row, 'manifest_json', '{}');
        /** @var mixed $decodedManifest */
        $decodedManifest = json_decode($manifestJson, true);
        $manifest = Manifest::fromArray(is_array($decodedManifest) ? $decodedManifest : []);

        $settingsJson = RowMap::str($row, 'settings_json', '');
        $settings = [];
        if ($settingsJson !== '') {
            /** @var mixed $decoded */
            $decoded = json_decode($settingsJson, true);
            if (is_array($decoded)) {
                /** @var array<string, mixed> $decoded */
                $settings = $decoded;
            }
        }

        // T1H half-fold: missing/NULL/non-string defaults to the epoch literal;
        // a garbage string still lands in the kept try/catch epoch arm —
        // exactly the pre-fold shape (nullableDateTime here would swallow the
        // ctor differently, so the raw handling stays).
        $installedAtRaw = RowMap::str($row, 'installed_at', '1970-01-01 00:00:00');
        try {
            $installedAt = new DateTimeImmutable($installedAtRaw);
        } catch (\Exception) {
            $installedAt = new DateTimeImmutable('1970-01-01 00:00:00');
        }

        $name = RowMap::str($row, 'name', $manifest->name);
        $idRaw = $row['id'] ?? '';
        $id = is_scalar($idRaw) ? (string) $idRaw : '';
        $enabledRaw = $row['enabled'] ?? 0;
        $enabled = is_scalar($enabledRaw) ? (int) $enabledRaw : 0;

        return new InstalledPlugin(
            id: $id,
            manifest: $manifest,
            enabled: $enabled === 1,
            installedAt: $installedAt,
            settings: $settings,
            directory: $this->directoryFor($name),
        );
    }

    /**
     * Generate a UUIDv4-style identifier matching the local helper
     * pattern duplicated across the codebase. Public so callers (the
     * loader) can reuse the same flavour for transient identifiers.
     *
     * @since 0.10.0
     */
    public static function generateUuid(): string
    {
        return Uuid::v4();
    }
}
