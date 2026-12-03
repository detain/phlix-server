<?php

/**
 * Phlix media server component: Plugins.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Plugins;

use Phlix\Shared\Plugin\Manifest as SharedManifest;

/**
 * Shared helper that hides values for secret settings before they are
 * returned to the admin UI (JSON or SSR).
 *
 * {@see \Phlix\Server\Http\Controllers\PluginAdminController} used to carry a
 * private copy of this logic (as did the now-retired Smarty page controller);
 * this class is the single source of truth.
 *
 * Two shapes are exposed because the JSON API and legacy callers need
 * different envelopes:
 *
 *  - {@see self::mask()} returns the raw key/value associative array
 *    expected by the JSON response (`{ "settings": {...} }`).
 *  - {@see self::view()} returns the row form expected by Smarty
 *    (`[ {key, type, value, secret}, ... ]`).
 *
 * ## The secret verdict is a MONOTONIC union — finding phlix-server-plugins-037
 *
 * A key is treated as secret when ANY leg says yes:
 *
 *  1. the CURRENT manifest descriptor flags `secret: true`;
 *  2. the key is listed in the document's ever-secret region
 *     ({@see self::EVER_SECRET_KEY}, stamped by {@see self::record()}) — the
 *     persisted memory that this key WAS a secret at some point;
 *  3. the key name matches the secret-name heuristic
 *     ({@see self::looksSecretName()}) — the safety net for documents whose
 *     markers predate this scheme or never passed through the stamp door.
 *
 * A negative on any leg can never overturn a positive. Renaming a secret
 * setting to an innocuous key, or re-flagging its descriptor to
 * `secret: false`, must NEVER surface a stored credential — the leak shape
 * this finding exists to close: the masked admin view and verbatim stored
 * value make the rename cycle observable, and the first plain read of the
 * new key hands the credential to the browser. One-way by design: forgetting
 * is only ever allowed key-by-key when the value itself has been overwritten
 * or removed, which the region never triggers on its own.
 *
 * The exact stored length is ALSO no longer disclosed ({@see self::secretStatus()}
 * answers `set` only): a length buckets low-entropy secrets toward brute-force
 * territory and is pure disclosure otherwise.
 *
 * @package Phlix\Plugins
 * @since 0.10.1
 */
final class SettingsMasker
{
    /**
     * Placeholder rendered in place of any secret setting's value.
     */
    public const MASK = '***';

    /**
     * The complete disclosure-tier vocabulary, mirroring the server-settings
     * schema's `tier`. Anything else a manifest declares is not a tier we can
     * honour, so {@see self::normaliseTier()} folds it to `standard` — the
     * fail-VISIBLE direction.
     */
    public const TIERS = ['standard', 'advanced'];

    /**
     * Default tier for a field whose manifest omits `tier` (most of them).
     */
    public const DEFAULT_TIER = 'standard';

    /**
     * Reserved key INSIDE a persisted settings document holding the ever-secret
     * region: a map of setting-key => `true` for every key that has ever been
     * judged secret with a storable value present ({@see self::record()}).
     *
     * It rides the document itself (no migration, no new column): the catalog
     * save path re-emits the whole map through
     * {@see \Phlix\Plugins\Repository\PluginRepository::updateSettings()}, and
     * {@see \Phlix\Plugins\Repository\PluginSettingsRepository} preserves it
     * across wholesale replaces. Read surfaces strip it, so it never reaches a
     * client as a setting value.
     */
    public const EVER_SECRET_KEY = '_phlix_ever_secret';

    /**
     * Lowercase name fragments the heuristic leg treats as secret-signal.
     *
     * Deliberately narrow on the false-POSITIVE side's cost (a field the admin
     * sees masked once is recoverable; a leaked credential is not) but the
     * list must not ordinary config names trip: `url`, `username`, `client_id`,
     * `redirect_uri`, `verbose`, `public_flag` all stay clean.
     */
    private const SECRET_NAME_FRAGMENTS = [
        'secret',
        'password',
        'passwd',
        'token',
        'api_key',
        'apikey',
        'credential',
        'private_key',
        'access_key',
    ];

    /**
     * The complete set of settings a manifest DECLARES.
     *
     * Since phlix-shared v0.54.0, `Manifest::fromArray()` drops entries
     * without a string `type` from the typed {@see SharedManifest::$settings}
     * view, retaining them only in the untouched
     * {@see SharedManifest::getRawData()} payload. A typeless descriptor is
     * still a setting the plugin declared: the masker must still honour its
     * `secret` flag, the schema projection must still render it (its `mixed`
     * fallback is the whole point), and the admin update path must still
     * accept its value. Every server consumer of "declared settings"
     * therefore reads through here instead of the typed view: raw-declared
     * entries in manifest order, overlaid by the typed view wherever both
     * exist (they carry identical arrays; the overlay is the belt for
     * manifests built without a raw payload).
     *
     * @param SharedManifest $manifest Manifest whose declared settings to read.
     *
     * @return array<string, array<array-key, mixed>> Keyed by setting name.
     *
     * @since 1.3.0
     */
    public static function declaredSettings(SharedManifest $manifest): array
    {
        $declared = [];

        $raw = $manifest->getRawData()['settings'] ?? null;
        if (is_array($raw)) {
            foreach ($raw as $key => $descriptor) {
                if (is_string($key) && is_array($descriptor)) {
                    $declared[$key] = $descriptor;
                }
            }
        }

        foreach ($manifest->settings as $key => $descriptor) {
            if (is_string($key) && is_array($descriptor)) {
                $declared[$key] = $descriptor;
            }
        }

        return $declared;
    }

    /**
     * Resolve a manifest's declared `tier` to one we will actually render.
     *
     * Two deliberate asymmetries, both erring toward SHOWING a field:
     *
     * 1. An unrecognised or non-string tier becomes `standard`, not `advanced`.
     *    A typo (`"advnaced"`) must never hide a field.
     * 2. A `required` field is ALWAYS `standard`, whatever the manifest says.
     *    `PluginAdminController::configure()` validates types and unknown keys
     *    but does NOT enforce `required`, so a required field hidden behind the
     *    Advanced toggle produces no error at all — the admin saves a form that
     *    looks complete and the plugin silently never works. That is precisely
     *    the "control that lies" failure this settings program exists to remove,
     *    so the invariant is enforced here, in the single projection that both
     *    the read path and the validation path share, rather than in the UI
     *    where a second consumer could forget it.
     *
     * @param mixed $declared  Raw `tier` from the manifest descriptor.
     * @param bool  $required  Whether the field is manifest-required.
     *
     * @return string One of {@see self::TIERS}.
     *
     * @since 1.3.0
     */
    public static function normaliseTier(mixed $declared, bool $required): string
    {
        if ($required) {
            return 'standard';
        }
        return is_string($declared) && in_array($declared, self::TIERS, true)
            ? $declared
            : self::DEFAULT_TIER;
    }

    /**
     * The name-heuristic leg of the secret verdict: does this setting KEY
     * look like it holds a credential?
     *
     * Case-insensitive substring match over
     * {@see self::SECRET_NAME_FRAGMENTS}. The reserved region key itself never
     * matches (it is bookkeeping, not a setting).
     *
     * @param string $key Setting key.
     *
     * @since 1.4.0
     */
    public static function looksSecretName(string $key): bool
    {
        if ($key === self::EVER_SECRET_KEY) {
            return false;
        }

        $lower = strtolower($key);
        foreach (self::SECRET_NAME_FRAGMENTS as $fragment) {
            if (str_contains($lower, $fragment)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Parse the ever-secret region out of a persisted settings document,
     * defensively: only string keys flagged exactly `true` count; anything
     * else (missing, non-array, junk entries) yields what survives the filter,
     * never an error.
     *
     * @param array<array-key, mixed> $settings Raw persisted settings document.
     *
     * @return array<string, true> Region keys.
     *
     * @since 1.4.0
     */
    public static function everSecretMarkers(array $settings): array
    {
        $raw = $settings[self::EVER_SECRET_KEY] ?? null;
        if (!is_array($raw)) {
            return [];
        }

        $markers = [];
        foreach ($raw as $key => $flag) {
            if (is_string($key) && $flag === true) {
                $markers[$key] = true;
            }
        }

        return $markers;
    }

    /**
     * THE verdict call used by every projection: current manifest flag ∪
     * ever-secret region ∪ name heuristic. Monotonic — see the class docblock.
     *
     * @param string                  $key       Setting key.
     * @param array<array-key, mixed>|null $descriptor The manifest descriptor, or
     *                                               null when the key is undeclared.
     * @param array<string, true>     $markers   Region markers from the stored document.
     *
     * @since 1.4.0
     */
    public static function isSecretSetting(string $key, mixed $descriptor, array $markers): bool
    {
        if ($key === self::EVER_SECRET_KEY) {
            return false;
        }

        if (is_array($descriptor) && isset($descriptor['secret']) && $descriptor['secret'] === true) {
            return true;
        }

        return isset($markers[$key]) || self::looksSecretName($key);
    }

    /**
     * Stamp door for the PERSISTENCE side: returns the document to store,
     * with the ever-secret region recomputed as
     * `stored region ∪ declared-secret keys ∪ name-heuristic keys`, each leg
     * only for keys that actually hold a storable value in this document
     * (nothing stored = nothing to remember; a later value lands through the
     * next save's stamp).
     *
     * Callers on every write path that persists a settings document hand the
     * merged document here before storing it. The region key is never added
     * when the union is empty, so documents that hold no secrets stay
     * byte-identical to the pre-region shape.
     *
     * @param array<string, mixed> $settings  Document about to be persisted.
     * @param SharedManifest       $manifest  Current manifest for the declared leg.
     *
     * @return array<string, mixed> Document with the (possibly absent) region stamped.
     *
     * @since 1.4.0
     */
    public static function record(array $settings, SharedManifest $manifest): array
    {
        $document = $settings;
        unset($document[self::EVER_SECRET_KEY]);

        $markers = self::everSecretMarkers($settings);

        foreach (self::declaredSettings($manifest) as $key => $descriptor) {
            if (
                isset($descriptor['secret']) && $descriptor['secret'] === true
                && array_key_exists($key, $document)
                && self::hasStorableValue($document[$key])
            ) {
                $markers[$key] = true;
            }
        }

        foreach ($document as $key => $value) {
            if (is_string($key) && self::looksSecretName($key) && self::hasStorableValue($value)) {
                $markers[$key] = true;
            }
        }

        if ($markers !== []) {
            ksort($markers);
            $document[self::EVER_SECRET_KEY] = $markers;
        }

        return $document;
    }

    /**
     * Does this value count as "something was stored here" for stamping?
     * Null, the empty string, and empty arrays hold nothing to remember;
     * non-empty arrays can carry nested credentials, so they do.
     */
    private static function hasStorableValue(mixed $value): bool
    {
        if ($value === null || $value === '') {
            return false;
        }
        if (is_array($value)) {
            return $value !== [];
        }

        return is_scalar($value);
    }

    /**
     * Mask every setting the secret verdict marks. Returns a copy of the
     * persisted settings array with secret values replaced by
     * {@see self::MASK}; the ever-secret region key is stripped (it is
     * bookkeeping and must never surface as a setting value).
     *
     * @param InstalledPlugin $plugin Installed plugin whose values to mask.
     *
     * @return array<string, mixed> Settings array with secrets redacted.
     *
     * @since 0.10.1
     */
    public static function mask(InstalledPlugin $plugin): array
    {
        $masked = $plugin->settings;
        $markers = self::everSecretMarkers($masked);
        unset($masked[self::EVER_SECRET_KEY]);

        $declared = self::declaredSettings($plugin->manifest);
        foreach ($masked as $key => $value) {
            if (is_string($key) && self::isSecretSetting($key, $declared[$key] ?? null, $markers)) {
                $masked[$key] = self::MASK;
            }
        }

        return $masked;
    }

    /**
     * Project a plugin manifest's `settings` map into the normalised
     * schema shape the admin configure form consumes: per key
     * `{type, required, secret, label, description, default}`.
     *
     * Missing optional descriptors are defaulted (`required`/`secret` →
     * false, `label`/`description` → empty string, `type` → `mixed`).
     * The `default` key is only present when the manifest declares one,
     * so the UI can distinguish "no default" from "default is null".
     *
     * `tier` is ALWAYS emitted, even when the manifest omits it, so the UI
     * never has to re-derive the default and the `required` invariant in
     * {@see self::normaliseTier()} is visible in the payload itself.
     *
     * `secret` carries the monotonic verdict (manifest flag ∪ stored region
     * ∪ name heuristic), so a field that is secret in practice renders as a
     * secret field in the form even after the manifest stopped saying so.
     *
     * @param InstalledPlugin $plugin Installed plugin whose manifest to project.
     *
     * @return array<string, array{type:string, required:bool, secret:bool, label:string,
     *     description:string, tier:string, default?:mixed, link?:string, link_text?:string}>
     *
     * @since 0.12.0 (S6 — plugin configure endpoint)
     */
    public static function schema(InstalledPlugin $plugin): array
    {
        $out = [];
        /**
         * Manifest settings entries genuinely carry `label`, `description`,
         * `tier`, `link` and `link_text`, but the shared DTO
         * (Phlix\Shared\Plugin\Manifest::$settings, in the phlix-shared package)
         * only declares `type`/`required`/`secret`/`default`. Restate the real
         * shape here; widening the shared declaration belongs in that package.
         *
         * @var array<string, array{type?:string, required?:bool, secret?:bool,
         *     default?:mixed, label?:string, description?:string, tier?:string,
         *     link?:string, link_text?:string}> $settings
         */
        $settings = self::declaredSettings($plugin->manifest);
        $markers = self::everSecretMarkers($plugin->settings);
        foreach ($settings as $key => $schema) {
            $required = isset($schema['required']) && $schema['required'] === true;
            $entry = [
                'type'        => is_string($schema['type'] ?? null) ? (string) $schema['type'] : 'mixed',
                'required'    => $required,
                'secret'      => self::isSecretSetting($key, $schema, $markers),
                'label'       => is_string($schema['label'] ?? null) ? (string) $schema['label'] : '',
                'description' => is_string($schema['description'] ?? null) ? (string) $schema['description'] : '',
                'tier'        => self::normaliseTier($schema['tier'] ?? null, $required),
            ];
            // Optional "where to get this value" link a manifest may declare
            // (`link` = URL, `link_text` = anchor label). Passed through so the
            // configure form can render a helper link next to the field.
            if (is_string($schema['link'] ?? null) && $schema['link'] !== '') {
                $entry['link'] = (string) $schema['link'];
            }
            if (is_string($schema['link_text'] ?? null) && $schema['link_text'] !== '') {
                $entry['link_text'] = (string) $schema['link_text'];
            }
            if (array_key_exists('default', $schema)) {
                $entry['default'] = $schema['default'];
            }
            $out[$key] = $entry;
        }
        return $out;
    }

    /**
     * Per-secret "is it set?" status for the configure form, so the admin can
     * tell a set secret from an unset one (both mask to {@see self::MASK} in
     * {@see self::mask()}, which is exactly why they are indistinguishable in
     * the value map). The raw secret is NEVER included, and neither is its
     * length: finding phlix-server-plugins-037 retired the exact-length
     * disclosure — it merely buckets a secret toward brute-force territory
     * without the admin ever needing the count. `set` is the whole answer.
     *
     * Keys covered are the declared settings the verdict marks secret PLUS
     * stored keys the region or the name heuristic marks (the renamed-away
     * case: there is no form row left, but the status map still tells the
     * UI a credential lives under this key).
     *
     * @param InstalledPlugin $plugin Installed plugin whose secrets to summarise.
     *
     * @return array<string, array{set: bool}> Keyed by secret setting key.
     *
     * @since 1.2.0 (shape trimmed in 1.4.0)
     */
    public static function secretStatus(InstalledPlugin $plugin): array
    {
        $markers = self::everSecretMarkers($plugin->settings);
        $out = [];

        foreach (self::declaredSettings($plugin->manifest) as $key => $descriptor) {
            if (!self::isSecretSetting($key, $descriptor, $markers)) {
                continue;
            }
            $value = $plugin->settings[$key] ?? null;
            $out[$key] = ['set' => is_scalar($value) && (string) $value !== ''];
        }

        foreach ($plugin->settings as $key => $value) {
            if (!is_string($key) || array_key_exists($key, $out)) {
                continue;
            }
            if (isset($markers[$key]) || self::looksSecretName($key)) {
                $out[$key] = ['set' => is_scalar($value) && (string) $value !== ''];
            }
        }

        return $out;
    }

    /**
     * Render the masked settings as a flat list of rows suitable for a
     * Smarty `{foreach}`: one row per declared setting key with
     * `{key, type, value, secret}`.
     *
     * @param InstalledPlugin $plugin Installed plugin whose values to mask.
     *
     * @return list<array{key:string, type:string, value:mixed, secret:bool}>
     *
     * @since 0.10.1
     */
    public static function view(InstalledPlugin $plugin): array
    {
        $rows = [];
        $markers = self::everSecretMarkers($plugin->settings);
        foreach (self::declaredSettings($plugin->manifest) as $key => $schema) {
            $isSecret = self::isSecretSetting($key, $schema, $markers);
            $value = $plugin->settings[$key] ?? null;
            if ($isSecret && $value !== null) {
                $value = self::MASK;
            }
            $rows[] = [
                'key'    => $key,
                'type'   => is_string($schema['type'] ?? null) ? (string) $schema['type'] : 'mixed',
                'value'  => $value,
                'secret' => $isSecret,
            ];
        }
        return $rows;
    }
}
