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
use Phlix\Plugins\SettingsMasker;
use Phlix\Shared\Database\UpsertSyntax;
use Phlix\Shared\Database\WriteResult;
use Workerman\MySQL\Connection;

/**
 * Workerman\MySQL-backed key/value settings store for the bundled auth-provider
 * plugins (migration `093_plugin_settings.sql`).
 *
 * S48 moves each bundled provider's configuration (OIDC issuer/client-id/secret,
 * LDAP host/base-dn/bind, GitHub client-id/secret/scopes) off its hand-rolled
 * `settings.json` file and into the `plugin_settings` DB table so the config
 * persists in the database, is visible to every resident worker, and survives a
 * read-only/ephemeral filesystem. One row per plugin, keyed by manifest name.
 *
 * This is intentionally SEPARATE from {@see PluginRepository} (the catalog
 * `plugins` table): the bundled auth providers are enabled through
 * {@see \Phlix\Auth\AuthProviderBootstrapper}, not the PluginLoader pipeline, so
 * they must never appear as catalog rows (see migration 093's header comment).
 *
 * All queries are parameterized — never interpolate input into the SQL string.
 *
 * ## THE WRITE CONTRACT: {@see self::save()} is a WHOLESALE REPLACE
 *
 * This store has no per-key update. `save()` overwrites the whole
 * `settings_json` document, so **preserving a key the caller did not send is the
 * CALLER's job** — see {@see \Phlix\Plugins\Github\Controller\GithubAdminController::saveSettings()}
 * and {@see \Phlix\Plugins\Oidc\Controller\OidcAdminController::saveSettings()},
 * which read the existing map first and re-emit any key absent from the request
 * body. An absent key must always be PRESERVED; only an explicitly empty value
 * clears it.
 *
 * That is not a stylistic preference. Dropping keys that were merely absent from a
 * request payload is the exact shape that **wiped live Trakt OAuth tokens on
 * production** during a plugin update, and post-S48 a lost `redirect_uri` makes
 * every GitHub/OIDC login answer `503 callback_url_not_configured`. It is a live
 * scenario, not a theoretical one: the shipped admin SPA's OIDC form posts only
 * `provider_url`/`client_id`/`client_secret`/`scopes`, so without the caller-side
 * preservation a single click on Save would wipe a `redirect_uri` that was set
 * through the API. `AuthProviderSettingsPreservationRealDbIntegrationTest` drives
 * both real controllers through this repository against real MySQL and reads the
 * column back directly; reverting either controller to a wholesale replace turns it
 * RED with a message naming the incident.
 *
 * ## MySQL normalises `json` object key ORDER (real-DB behaviour the mocks hide)
 *
 * `settings_json` is a native MySQL `json` column, so the server stores a parsed
 * binary document and re-serialises it on read with its own key ordering —
 * shortest key first, then lexicographic — NOT the insertion order that was
 * written. Every value, scalar type, list order, nested structure and multi-byte
 * character survives byte-identically; only the key order of OBJECTS changes.
 *
 * There is **no production impact** — every consumer reads by key — but it is
 * invisible to the in-memory test double, which hands the same PHP array back. So
 * do not assert a round-trip with a whole-map `assertSame()`: it will fail on key
 * order and look exactly like data loss. Compare per key, or use
 * `PluginSettingsRealDbIntegrationTest`'s recursive key-sorted-but-type-STRICT
 * helper (pinned by `testMysqlJsonNormalisesObjectKeyOrder`).
 *
 * ## The CAS door: {@see self::saveIfCurrent()} closes the stale-writer loss
 *
 * A wholesale replace made by a writer whose read went stale still drops the
 * keys whoever won in between held (finding phlix-server-plugins-010). The
 * store's `updated_at` DATETIME is the revision token: readers pair
 * {@see self::get()} with {@see self::revision()}, writers hand the observed
 * stamp to `saveIfCurrent()` and get a typed
 * {@see PluginSettingsSaveVerdict} instead of silent loss. `save()` itself is
 * left byte-identical — every existing caller (the bundled providers via
 * `PluginDbSettings`, the legacy import, the real-DB preservation test) keeps
 * its unconditional semantics; the CAS door is the one new callers opt into.
 *
 * ## The one key that survives a wholesale replace ANYWAY: the ever-secret region
 *
 * {@see SettingsMasker::EVER_SECRET_KEY} is masking bookkeeping, not a setting
 * (finding phlix-server-plugins-037): every write door — `save()` and
 * `saveIfCurrent()` — re-stamps the stored region under the caller's document,
 * and {@see self::get()} strips it from the returned map. Markers can therefore
 * never be forgotten through this store, and a caller that knows nothing about
 * the scheme still round-trips byte-identical documents while the region is
 * empty (which is every document today: providers carry no markers until the
 * stamp door {@see SettingsMasker::record()} is wired onto their path).
 *
 * @package Phlix\Plugins\Repository
 * @since 0.102.0
 */
class PluginSettingsRepository implements PluginSettingsStore
{
    public function __construct(private readonly Connection $db)
    {
    }

    /**
     * Read a plugin's persisted settings map.
     *
     * The three-state return is deliberate: `null` (no row) and `[]` (row present,
     * empty document) mean different things to
     * {@see \Phlix\Plugins\PluginDbSettings::getSettings()} — only `null` triggers
     * the one-time legacy `settings.json` import, so a row that was deliberately
     * saved empty is never re-seeded from a stale file.
     *
     * Object key order is NOT preserved across a round-trip (MySQL re-serialises
     * `json` documents in its own order — see the class docblock); read by key.
     *
     * The ever-secret region key is stripped from the returned map: it is
     * masking bookkeeping preserved by the write doors, never a setting value
     * a consumer should see.
     *
     * @param string $pluginName Bundled-plugin key (e.g. `oidc`, `ldap`, `github`).
     *
     * @return array<string, mixed>|null The decoded settings map, an empty array
     *         when the row exists but holds no/blank JSON, or NULL when there is
     *         no row at all (the caller uses NULL to trigger a one-time legacy
     *         settings.json import).
     */
    #[\Override]
    public function get(string $pluginName): ?array
    {
        $rows = $this->db->query(
            'SELECT settings_json FROM plugin_settings WHERE plugin_name = ? LIMIT 1',
            [$pluginName],
        );

        if (!is_array($rows) || !isset($rows[0]) || !is_array($rows[0])) {
            return null;
        }

        $json = is_string($rows[0]['settings_json'] ?? null) ? (string) $rows[0]['settings_json'] : '';
        if ($json === '') {
            return [];
        }

        /** @var mixed $decoded */
        $decoded = json_decode($json, true);

        $map = is_array($decoded) ? $decoded : [];
        unset($map[SettingsMasker::EVER_SECRET_KEY]);

        /** @var array<string, mixed> */
        return $map;
    }

    /**
     * Upsert a plugin's settings map (WHOLESALE REPLACE).
     *
     * Whatever map is passed becomes the entire stored document — any key not in
     * `$settings` is GONE. There is no merge and no per-key update, so the caller
     * MUST re-emit every key it wants to keep: read the current map with
     * {@see self::get()} first and preserve any key absent from the request payload
     * (an absent key is never a deletion). See the class docblock for why —
     * dropping absent keys is the shape that wiped live Trakt OAuth tokens on
     * production, and a lost `redirect_uri` now 503s every GitHub/OIDC login.
     *
     * This door is UNCONDITIONAL: last writer wins outright. When the caller
     * read the map earlier and a concurrent save could have landed in between,
     * use the compare-and-swap door {@see self::saveIfCurrent()} instead, which
     * answers with a typed {@see PluginSettingsSaveVerdict} rather than losing
     * the loser's keys in silence.
     *
     * @param string               $pluginName Bundled-plugin key.
     * @param array<string, mixed> $settings   Full settings map to store — the
     *                                         COMPLETE document, not a patch.
     *
     * @return void
     */
    #[\Override]
    public function save(string $pluginName, array $settings): void
    {
        $now = StampClock::stamp(); // S-server-plugins-25: ONE php-mint stamp idiom (UTC axis).

        $this->db->query(
            UpsertSyntax::adapt('INSERT INTO plugin_settings (plugin_name, settings_json, updated_at) '
            . 'VALUES (?, ?, ?) AS new_row '
            . 'ON DUPLICATE KEY UPDATE settings_json = new_row.settings_json, updated_at = new_row.updated_at'),
            [$pluginName, (string) json_encode($this->preservedDocument($pluginName, $settings)), $now],
        );
    }

    /**
     * The current revision stamp of a plugin's settings row, or null.
     *
     * Pairs with {@see self::get()}: read the map and this stamp together, hand
     * the map to the merge of your choice, then pass the stamp as the expected
     * revision of {@see self::saveIfCurrent()}. A null return means no row
     * exists yet — a write anchored on null is create-only.
     *
     * Granularity is the DATETIME's one second: two writes inside the same
     * second share a stamp, so an anchor that went stale within a single second
     * is not detectable. Accepted in-lane with the no-migration decision — a
     * second-resolution lost-update window on an admin-settings door is orders
     * of magnitude narrower than the unbounded last-writer-wins window this
     * replaces, and closing it fully would need a version column (migration).
     *
     * @param string $pluginName Bundled-plugin key.
     *
     * @return string|null The `updated_at` stamp in StampClock grammar (UTC axis), or null
     *                     when there is no row (or the column shape is
     *                     unrecognisable — never guessed at).
     */
    public function revision(string $pluginName): ?string
    {
        $rows = $this->db->query(
            'SELECT updated_at FROM plugin_settings WHERE plugin_name = ? LIMIT 1',
            [$pluginName],
        );

        if (!is_array($rows) || !isset($rows[0]) || !is_array($rows[0])) {
            return null;
        }

        $stamp = $rows[0]['updated_at'] ?? null;

        return is_string($stamp) && $stamp !== '' ? $stamp : null;
    }

    /**
     * Compare-and-swap save: write the document only while the row still holds
     * the revision the caller observed (finding phlix-server-plugins-010).
     *
     * Protocol: (1) read with {@see self::get()} and {@see self::revision()};
     * (2) re-emit every key the caller wants kept — THE WRITE CONTRACT above
     * still governs the document, CAS only anchors the write; (3) call this
     * with the observed stamp. Same-second coalescing of identical re-saves
     * makes step (2) safe to repeat: a re-save of the bytes already stored
     * verdicts Saved, not Conflict.
     *
     * Arms, per the measured {@see WriteResult} contract:
     *  - non-null anchor: anchored conditional UPDATE. rowCount >= 1 landed.
     *    rowCount 0 is ambiguous under MySQL (a matched-but-unchanged row
     *    reports 0 — the same-second identical re-save; a non-matching anchor
     *    ALSO reports 0 — the lost race), so the arm re-reads the stamp: still
     *    equal to the anchor means the stored document is already what the
     *    caller sent (benign, Saved); anything else — moved or gone — is a
     *    lost race (Conflict). A result this client cannot measure at all
     *    (`wroteNothing` on an UPDATE is unreachable today) is conservatively
     *    Conflict: a false conflict costs one re-read, a false save loses keys.
     *  - null anchor: create-only `INSERT IGNORE`, which turns the losing
     *    concurrent create into the driver's zero-row insert shape instead of
     *    a duplicate-key throw; wrote-nothing is then Conflict, and success is
     *    the string `'0'` lastInsertId this table always answers with —
     *    identity-tested, NEVER truthiness-tested (WriteResult trap 2: `'0'`
     *    is falsy but IS a successful insert; the unit pins convict exactly
     *    that simplification).
     *
     * All parameters stay bound; nothing is interpolated into the SQL.
     *
     * @param string               $pluginName       Bundled-plugin key.
     * @param array<string, mixed> $settings         Full settings map to store —
     *                                               the COMPLETE document, not a patch.
     * @param string|null          $expectedRevision The stamp observed at read
     *                                               time; null means "no row existed
     *                                               when I read", making this a
     *                                               create-only.
     */
    public function saveIfCurrent(
        string $pluginName,
        array $settings,
        ?string $expectedRevision
    ): PluginSettingsSaveVerdict {
        $now = StampClock::stamp(); // S-server-plugins-25: ONE php-mint stamp idiom (UTC axis).
        $json = (string) json_encode($this->preservedDocument($pluginName, $settings));

        if ($expectedRevision === null) {
            $result = $this->db->query(
                'INSERT IGNORE INTO plugin_settings (plugin_name, settings_json, updated_at) VALUES (?, ?, ?)',
                [$pluginName, $json, $now],
            );

            return WriteResult::wroteNothing($result)
                ? PluginSettingsSaveVerdict::Conflict
                : PluginSettingsSaveVerdict::Saved;
        }

        $result = $this->db->query(
            'UPDATE plugin_settings SET settings_json = ?, updated_at = ? WHERE plugin_name = ? AND updated_at = ?',
            [$json, $now, $pluginName, $expectedRevision],
        );

        if (WriteResult::wroteNothing($result)) {
            return PluginSettingsSaveVerdict::Conflict;
        }

        if (WriteResult::affectedRows($result) > 0) {
            return PluginSettingsSaveVerdict::Saved;
        }

        return $this->revision($pluginName) === $expectedRevision
            ? PluginSettingsSaveVerdict::Saved
            : PluginSettingsSaveVerdict::Conflict;
    }

    /**
     * Whether a settings row exists for the given plugin.
     *
     * @param string $pluginName Bundled-plugin key.
     */
    #[\Override]
    public function exists(string $pluginName): bool
    {
        $rows = $this->db->query('SELECT 1 FROM plugin_settings WHERE plugin_name = ? LIMIT 1', [$pluginName]);

        return is_array($rows) && count($rows) > 0;
    }

    /**
     * Re-stamp the stored ever-secret region under a document about to be
     * written, so a wholesale replace can never forget markers
     * (finding phlix-server-plugins-037; see the class docblock).
     *
     * Union semantics, monotonic by construction: stored region ∪ any region
     * key the caller's own document carries (caller wins per-key), each key
     * flagged exactly `true`. When the effective union is EMPTY the region key
     * is not added — documents without secrets stay byte-identical to the
     * pre-region shape, which is every provider document today.
     *
     * @param string               $pluginName Bundled-plugin key (for the stored read).
     * @param array<string, mixed> $settings   Caller's complete document.
     *
     * @return array<string, mixed> Document with the preserved (or absent) region.
     */
    private function preservedDocument(string $pluginName, array $settings): array
    {
        $ownRegion = SettingsMasker::everSecretMarkers($settings);
        $document = $settings;
        unset($document[SettingsMasker::EVER_SECRET_KEY]);

        $markers = array_merge($this->storedMarkers($pluginName), $ownRegion);
        if ($markers !== []) {
            ksort($markers);
            $document[SettingsMasker::EVER_SECRET_KEY] = $markers;
        }

        return $document;
    }

    /**
     * Read the stored document's region markers, defensively (no row / blank /
     * junk JSON all yield an empty set — bookkeeping must never break a save).
     *
     * @return array<string, true>
     */
    private function storedMarkers(string $pluginName): array
    {
        $rows = $this->db->query(
            'SELECT settings_json FROM plugin_settings WHERE plugin_name = ? LIMIT 1',
            [$pluginName],
        );

        if (!is_array($rows) || !isset($rows[0]) || !is_array($rows[0])) {
            return [];
        }

        $json = is_string($rows[0]['settings_json'] ?? null) ? (string) $rows[0]['settings_json'] : '';
        if ($json === '') {
            return [];
        }

        /** @var mixed $decoded */
        $decoded = json_decode($json, true);

        return is_array($decoded) ? SettingsMasker::everSecretMarkers($decoded) : [];
    }
}
