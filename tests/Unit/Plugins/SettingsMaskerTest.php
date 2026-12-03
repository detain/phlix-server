<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins;

use DateTimeImmutable;
use Phlix\Plugins\InstalledPlugin;
use Phlix\Plugins\Manifest;
use Phlix\Plugins\SettingsMasker;
use PHPUnit\Framework\TestCase;

final class SettingsMaskerTest extends TestCase
{
    public function test_mask_replaces_secret_values_with_placeholder(): void
    {
        $plugin = $this->plugin(
            ['api_key' => 'topsecret', 'public_flag' => true],
            [
                'api_key'     => ['type' => 'string', 'secret' => true],
                'public_flag' => ['type' => 'bool'],
            ],
        );

        $masked = SettingsMasker::mask($plugin);

        $this->assertSame(SettingsMasker::MASK, $masked['api_key']);
        $this->assertTrue($masked['public_flag']);
    }

    public function test_mask_leaves_non_secret_values_alone(): void
    {
        $plugin = $this->plugin(
            ['url' => 'https://example.test', 'verbose' => false],
            [
                'url'     => ['type' => 'string'],
                'verbose' => ['type' => 'bool', 'secret' => false],
            ],
        );

        $masked = SettingsMasker::mask($plugin);

        $this->assertSame('https://example.test', $masked['url']);
        $this->assertFalse($masked['verbose']);
    }

    public function test_mask_skips_keys_with_no_persisted_value(): void
    {
        // Manifest declares a secret key but the plugin has no value
        // stored for it yet; the masker must not invent a key.
        $plugin = $this->plugin(
            [],
            ['api_key' => ['type' => 'string', 'secret' => true]],
        );

        $masked = SettingsMasker::mask($plugin);

        $this->assertArrayNotHasKey('api_key', $masked);
    }

    public function test_mask_redacts_secret_value_on_typeless_descriptor(): void
    {
        // phlix-shared v0.54.0 narrowed the typed `$settings` view to
        // descriptors carrying a string `type`; a typeless `secret: true`
        // descriptor must STILL be redacted — being dropped from the typed
        // view must never make a secret leak through the API mask.
        $plugin = $this->plugin(
            ['token' => 'topsecret'],
            ['token' => ['secret' => true]], // no 'type' key
        );

        $masked = SettingsMasker::mask($plugin);

        $this->assertSame(SettingsMasker::MASK, $masked['token']);
    }

    public function test_secret_status_counts_secret_on_typeless_descriptor(): void
    {
        $plugin = $this->plugin(
            ['token' => 'abc123'],
            ['token' => ['secret' => true]], // no 'type' key
        );

        $status = SettingsMasker::secretStatus($plugin);

        $this->assertArrayHasKey('token', $status);
        $this->assertTrue($status['token']['set']);
        // Finding phlix-server-plugins-037: the exact length is pure disclosure
        // — it only buckets a secret toward brute force. 'set' is the whole answer.
        $this->assertArrayNotHasKey('length', $status['token']);
    }

    public function test_view_returns_rows_for_every_manifest_setting(): void
    {
        $plugin = $this->plugin(
            ['api_key' => 'topsecret', 'verbose' => true],
            [
                'api_key' => ['type' => 'string', 'secret' => true],
                'verbose' => ['type' => 'bool'],
                'unset'   => ['type' => 'int'],
            ],
        );

        $rows = SettingsMasker::view($plugin);

        $this->assertCount(3, $rows);
        $byKey = [];
        foreach ($rows as $row) {
            $byKey[$row['key']] = $row;
        }

        $this->assertSame(SettingsMasker::MASK, $byKey['api_key']['value']);
        $this->assertTrue($byKey['api_key']['secret']);
        $this->assertSame('string', $byKey['api_key']['type']);

        $this->assertTrue($byKey['verbose']['value']);
        $this->assertFalse($byKey['verbose']['secret']);

        // Missing values surface as null, not masked.
        $this->assertNull($byKey['unset']['value']);
        $this->assertFalse($byKey['unset']['secret']);
        $this->assertSame('int', $byKey['unset']['type']);
    }

    public function test_view_does_not_mask_null_secret_values(): void
    {
        // Spec: only stored secrets are redacted; missing-secret keys
        // surface as null in the row so the UI can show "(not set)".
        $plugin = $this->plugin(
            [],
            ['api_key' => ['type' => 'string', 'secret' => true]],
        );

        $rows = SettingsMasker::view($plugin);
        $this->assertCount(1, $rows);
        $this->assertNull($rows[0]['value']);
        $this->assertTrue($rows[0]['secret']);
    }

    public function test_view_falls_back_to_mixed_when_type_missing(): void
    {
        $plugin = $this->plugin(
            ['x' => 1],
            ['x' => []], // no type at all
        );

        $rows = SettingsMasker::view($plugin);

        $this->assertSame('mixed', $rows[0]['type']);
    }

    public function test_schema_projects_descriptors_with_defaults(): void
    {
        $plugin = $this->plugin(
            [],
            [
                'username' => ['type' => 'string', 'required' => true, 'label' => 'User', 'description' => 'd'],
                'api_key'  => ['type' => 'string', 'required' => true, 'secret' => true],
                'use_dump' => ['type' => 'boolean', 'default' => true],
                'bare'     => [],
            ],
        );

        $schema = SettingsMasker::schema($plugin);

        $this->assertSame('string', $schema['username']['type']);
        $this->assertTrue($schema['username']['required']);
        $this->assertFalse($schema['username']['secret']);
        $this->assertSame('User', $schema['username']['label']);
        $this->assertSame('d', $schema['username']['description']);
        $this->assertArrayNotHasKey('default', $schema['username']);

        $this->assertTrue($schema['api_key']['secret']);

        // default present only when declared.
        /** @var array<string, mixed> $useDumpSchema */
        $useDumpSchema = $schema['use_dump'];
        $this->assertArrayHasKey('default', $useDumpSchema);
        $this->assertSame(true, $useDumpSchema['default']);

        // missing descriptors default sanely.
        $this->assertSame('mixed', $schema['bare']['type']);
        $this->assertFalse($schema['bare']['required']);
        $this->assertSame('', $schema['bare']['label']);
    }

    public function test_secret_status_reports_set_without_leaking_value_or_length(): void
    {
        $plugin = $this->plugin(
            ['api_key' => 'topsecret', 'empty_secret' => '', 'username' => 'joe'],
            [
                'api_key'      => ['type' => 'string', 'secret' => true],
                'empty_secret' => ['type' => 'string', 'secret' => true],
                'username'     => ['type' => 'string'],
            ],
        );

        $status = SettingsMasker::secretStatus($plugin);

        // Only secret keys appear.
        $this->assertSame(['api_key', 'empty_secret'], array_keys($status));
        // A set secret reports SET and nothing else (finding phlix-server-plugins-037).
        $this->assertTrue($status['api_key']['set']);
        $this->assertSame(['set'], array_keys($status['api_key']));
        // An empty-string secret is "not set" — also length-free.
        $this->assertFalse($status['empty_secret']['set']);
        $this->assertSame(['set'], array_keys($status['empty_secret']));
    }

    public function test_secret_status_treats_missing_value_as_unset(): void
    {
        $plugin = $this->plugin(
            [],
            ['api_key' => ['type' => 'string', 'secret' => true]],
        );

        $status = SettingsMasker::secretStatus($plugin);

        $this->assertFalse($status['api_key']['set']);
        $this->assertArrayNotHasKey('length', $status['api_key']);
    }

    public function test_schema_passes_through_link_and_link_text(): void
    {
        $plugin = $this->plugin(
            [],
            [
                'api_key' => [
                    'type'      => 'string',
                    'secret'    => true,
                    'link'      => 'https://example.test/key',
                    'link_text' => 'Get a key',
                ],
                'plain' => ['type' => 'string'],
            ],
        );

        $schema = SettingsMasker::schema($plugin);

        $this->assertSame('https://example.test/key', $schema['api_key']['link']);
        $this->assertSame('Get a key', $schema['api_key']['link_text']);
        // A field without a link carries neither key.
        $this->assertArrayNotHasKey('link', $schema['plain']);
        $this->assertArrayNotHasKey('link_text', $schema['plain']);
    }

    /**
     * CONSEQUENCE: a field with no declared tier is VISIBLE by default.
     *
     * Every manifest in the fleet predates `tier`. If the projection defaulted
     * to `advanced`, adding tier support would hide every existing plugin
     * field behind the Advanced toggle in one release.
     *
     * Mutation-verified: changing DEFAULT_TIER to 'advanced' fails this.
     */
    public function test_schema_defaults_a_tierless_field_to_standard(): void
    {
        $plugin = $this->plugin([], ['legacy' => ['type' => 'string']]);

        $schema = SettingsMasker::schema($plugin);

        $this->assertSame('standard', $schema['legacy']['tier']);
    }

    /**
     * CONSEQUENCE: a declared advanced tier is actually carried through.
     *
     * Mutation-verified: dropping the 'tier' entry from schema() fails this.
     */
    public function test_schema_passes_through_a_declared_advanced_tier(): void
    {
        $plugin = $this->plugin([], [
            'expert' => ['type' => 'string', 'tier' => 'advanced'],
        ]);

        $schema = SettingsMasker::schema($plugin);

        $this->assertSame('advanced', $schema['expert']['tier']);
    }

    /**
     * CONSEQUENCE: a REQUIRED field is never hidden, even if it asks to be.
     *
     * PluginAdminController::configure() validates types and unknown keys but
     * does NOT enforce `required`. So a required field filed as `advanced`
     * would be invisible by default AND produce no validation error: the admin
     * saves an apparently-complete form and the plugin silently never works.
     *
     * Mutation-verified: removing the `if ($required)` early return in
     * normaliseTier() fails this test.
     */
    public function test_schema_forces_a_required_field_to_standard(): void
    {
        $plugin = $this->plugin([], [
            'api_key' => ['type' => 'string', 'required' => true, 'tier' => 'advanced'],
        ]);

        $schema = SettingsMasker::schema($plugin);

        $this->assertSame(
            'standard',
            $schema['api_key']['tier'],
            'A required field must never be hidden behind the Advanced toggle: '
            . 'nothing enforces `required` on save, so the plugin would just '
            . 'silently not work.'
        );
    }

    /**
     * CONSEQUENCE: an unrecognised tier fails VISIBLE, not hidden.
     *
     * A typo must not remove a control from the form.
     *
     * Mutation-verified: making normaliseTier() return the raw declared value
     * fails this test.
     */
    public function test_schema_folds_an_unknown_tier_to_standard(): void
    {
        $plugin = $this->plugin([], [
            'typo'    => ['type' => 'string', 'tier' => 'advnaced'],
            'notastr' => ['type' => 'string', 'tier' => 42],
        ]);

        $schema = SettingsMasker::schema($plugin);

        $this->assertSame('standard', $schema['typo']['tier']);
        $this->assertSame('standard', $schema['notastr']['tier']);
    }

    /**
     * CONSEQUENCE: every projected field carries a tier the UI can trust.
     *
     * The UI treats `tier` as optional, so a missing key silently means
     * "standard" there too — which makes an omission invisible. Emitting it
     * unconditionally keeps the contract explicit.
     *
     * Mutation-verified: making the 'tier' entry conditional on the manifest
     * declaring one fails this test.
     */
    public function test_schema_emits_a_tier_for_every_field(): void
    {
        $plugin = $this->plugin([], [
            'a' => ['type' => 'string'],
            'b' => ['type' => 'bool', 'tier' => 'advanced'],
            'c' => ['type' => 'string', 'required' => true],
        ]);

        $schema = SettingsMasker::schema($plugin);

        foreach (['a', 'b', 'c'] as $key) {
            $this->assertArrayHasKey('tier', $schema[$key]);
            $this->assertContains($schema[$key]['tier'], SettingsMasker::TIERS);
        }
    }

    // ------------------------------------------------------------------
    // Monotonic secret verdict (finding phlix-server-plugins-037):
    // current manifest flag ∪ ever-secret region ∪ name heuristic.
    // ------------------------------------------------------------------

    /**
     * ACCEPTANCE of the finding: the secret is stored under a key the manifest
     * renamed to something innocuous and no longer flags. Without the region
     * marker the first plain read hands the credential to the browser; with it
     * the key stays masked for as long as it holds a value.
     *
     * NOT the exclusive mutation catcher for the region leg: the marked key
     * here is `api_key`, which also matches SECRET_NAME_FRAGMENTS, so the
     * heuristic leg shadows the marker check — removing the
     * `isset($markers[$key])` leg from isSecretSetting() leaves this test
     * green (review R1 probe). The fixture that actually convicts the region
     * leg is test_region_marker_alone_convicts_non_secret_looking_keys below.
     */
    public function test_renamed_secret_stays_masked_through_the_region_marker(): void
    {
        $plugin = $this->plugin(
            [
                'api_key'      => 'topsecret',   // the credential, stored under its OLD key
                'report_label' => 'quarterly',   // the rename: new key, no secret flag
                SettingsMasker::EVER_SECRET_KEY => ['api_key' => true],
            ],
            [
                // Current manifest only knows the renamed key and does NOT flag it.
                'report_label' => ['type' => 'string'],
            ],
        );

        $masked = SettingsMasker::mask($plugin);

        $this->assertSame(
            SettingsMasker::MASK,
            $masked['api_key'],
            'A marked key must stay masked after the manifest stopped flagging it.'
        );
        $this->assertSame('quarterly', $masked['report_label']);
        $this->assertArrayNotHasKey(
            SettingsMasker::EVER_SECRET_KEY,
            $masked,
            'The region is bookkeeping; it must never surface as a setting value.'
        );

        $status = SettingsMasker::secretStatus($plugin);
        $this->assertArrayHasKey('api_key', $status, 'secretStatus must still report the renamed-away credential.');
        $this->assertTrue($status['api_key']['set']);
        $this->assertArrayNotHasKey('length', $status['api_key']);
        $this->assertArrayNotHasKey(SettingsMasker::EVER_SECRET_KEY, $status);

        $rows = SettingsMasker::view($plugin);
        foreach ($rows as $row) {
            $this->assertNotSame(SettingsMasker::EVER_SECRET_KEY, $row['key']);
        }
    }

    /**
     * Exclusive coverage of the region leg (review R1 of finding
     * phlix-server-plugins-037): the marked keys' NAMES are clean of
     * SECRET_NAME_FRAGMENTS (premise pinned below), so every verdict here
     * can only come from `isset($markers[$key])` — the declared key
     * `report_label` covers the isSecretSetting() leg (SettingsMasker.php
     * :270, reached by mask()/secretStatus() loop 1/schema()/view()) and the
     * UNDECLARED key `feed_digest` covers the secretStatus() extra loop
     * (:474), which nothing else with a clean name reaches.
     *
     * Mutation-verified: removing the `isset($markers[$key])` leg at :270
     * fails the mask() asserts here; removing the region leg at :474 fails
     * the secretStatus() assert for `feed_digest`; removing both (the review
     * probe) fails both groups.
     */
    public function test_region_marker_alone_convicts_non_secret_looking_keys(): void
    {
        // Fixture premise: neither key trips the name heuristic, so a green
        // run below can never be the safety net doing the work.
        $this->assertFalse(
            SettingsMasker::looksSecretName('report_label'),
            'report_label must not trip the heuristic — it is the rename shape.'
        );
        $this->assertFalse(
            SettingsMasker::looksSecretName('feed_digest'),
            'feed_digest must not trip the heuristic — same shape, undeclared leg.'
        );

        $plugin = $this->plugin(
            [
                'report_label' => 'topsecret',   // declared, no secret flag, remembered
                'feed_digest'  => 'alsosecret',  // not declared at all, remembered
                SettingsMasker::EVER_SECRET_KEY => ['report_label' => true, 'feed_digest' => true],
            ],
            [
                // Current manifest declares report_label WITHOUT any secret flag.
                'report_label' => ['type' => 'string'],
            ],
        );

        $masked = SettingsMasker::mask($plugin);
        $this->assertSame(
            SettingsMasker::MASK,
            $masked['report_label'],
            'A marker on a non-secret-looking declared name must mask the value (:270 leg alone).'
        );
        $this->assertSame(
            SettingsMasker::MASK,
            $masked['feed_digest'],
            'A marker on a non-secret-looking undeclared name must mask the value (:270 leg alone).'
        );
        $this->assertArrayNotHasKey(SettingsMasker::EVER_SECRET_KEY, $masked);

        $status = SettingsMasker::secretStatus($plugin);
        $this->assertArrayHasKey(
            'report_label',
            $status,
            'secretStatus must report the marked declared key (loop 1 via :270).'
        );
        $this->assertTrue($status['report_label']['set']);
        $this->assertSame(['set'], array_keys($status['report_label']));
        $this->assertArrayHasKey(
            'feed_digest',
            $status,
            'secretStatus must report the marked UNdeclared key (:474 extra loop alone).'
        );
        $this->assertTrue($status['feed_digest']['set']);
        $this->assertSame(['set'], array_keys($status['feed_digest']));
        $this->assertArrayNotHasKey(SettingsMasker::EVER_SECRET_KEY, $status);

        // Form doors: the configure form renders the key as a secret field.
        $schema = SettingsMasker::schema($plugin);
        $this->assertTrue(
            $schema['report_label']['secret'],
            'schema() must carry the monotonic secret verdict on the region marker alone.'
        );

        $rows = SettingsMasker::view($plugin);
        $byKey = [];
        foreach ($rows as $row) {
            $byKey[$row['key']] = $row;
        }
        $this->assertTrue($byKey['report_label']['secret']);
        $this->assertSame(SettingsMasker::MASK, $byKey['report_label']['value']);
    }

    /**
     * The name-heuristic safety net: an undeclared, unmarked key whose NAME
     * looks like a credential is masked anyway — it covers documents whose
     * markers predate (or never passed through) the stamp door.
     *
     * Mutation-verified: removing the looksSecretName() leg from
     * isSecretSetting() fails the mask() assert here.
     */
    public function test_name_heuristic_masks_undeclared_unmarked_secret_keys(): void
    {
        $plugin = $this->plugin(
            ['session_token' => 'abc123', 'client_secret' => 'zzz', 'url' => 'https://example.test'],
            [], // nothing declared at all
        );

        $masked = SettingsMasker::mask($plugin);

        $this->assertSame(SettingsMasker::MASK, $masked['session_token']);
        $this->assertSame(SettingsMasker::MASK, $masked['client_secret']);
        $this->assertSame('https://example.test', $masked['url']);

        $status = SettingsMasker::secretStatus($plugin);
        $this->assertSame(['session_token', 'client_secret'], array_keys($status));
    }

    /**
     * The heuristic must not be a broadbrush: ordinary config names that the
     * fleet actually uses must survive unmasked.
     */
    public function test_name_heuristic_leaves_ordinary_config_names_alone(): void
    {
        $ordinaryNames = [
            'client_id', 'redirect_uri', 'url', 'username', 'verbose',
            'public_flag', 'use_dump', 'report_label', 'domain',
        ];
        foreach ($ordinaryNames as $key) {
            $this->assertFalse(SettingsMasker::looksSecretName($key), $key . ' must not trip the heuristic');

            $plugin = $this->plugin([$key => 'plain-value'], []);
            $masked = SettingsMasker::mask($plugin);
            $this->assertSame('plain-value', $masked[$key]);
        }

        $this->assertFalse(
            SettingsMasker::looksSecretName(SettingsMasker::EVER_SECRET_KEY),
            'The reserved region key is bookkeeping, never a heuristic hit.',
        );
    }

    /**
     * The verdict is monotonic: re-flagging a descriptor to secret:false does
     * NOT unmask a key the region remembers (only key-by-key forgetting when
     * the value itself is overwritten/removed, which the region never does).
     */
    public function test_declared_flag_flipped_off_stays_masked_via_marker(): void
    {
        $plugin = $this->plugin(
            ['api_key' => 'topsecret', SettingsMasker::EVER_SECRET_KEY => ['api_key' => true]],
            ['api_key' => ['type' => 'string', 'secret' => false]],
        );

        $this->assertSame(SettingsMasker::MASK, SettingsMasker::mask($plugin)['api_key']);
    }

    /**
     * record() is the stamp door: it adds the region ONLY when something is
     * secret-with-a-storable-value, unions the legs, and is byte-identical
     * (idempotent) for non-secret documents — so provider documents that carry
     * no secrets never change shape at all.
     */
    public function test_record_stamps_only_secret_bearing_documents_and_is_idempotent(): void
    {
        // Non-secret document: no region key added.
        $manifest = $this->plugin([], ['url' => ['type' => 'string']])->manifest;
        $plain = ['url' => 'https://example.test'];
        $this->assertSame($plain, SettingsMasker::record($plain, $manifest));

        // Declared secret WITH a storable value: stamped.
        $secretManifest = $this->plugin([], ['api_key' => ['type' => 'string', 'secret' => true]])->manifest;
        $stamped = SettingsMasker::record(['api_key' => 'topsecret'], $secretManifest);
        $this->assertSame(
            ['api_key' => 'topsecret', SettingsMasker::EVER_SECRET_KEY => ['api_key' => true]],
            $stamped,
        );

        // Declared secret WITHOUT a storable value (null/''): nothing to remember.
        $this->assertSame(['api_key' => null], SettingsMasker::record(['api_key' => null], $secretManifest));
        $this->assertSame(['api_key' => ''], SettingsMasker::record(['api_key' => ''], $secretManifest));

        // Name leg: undeclared but secret-looking key with a value gets stamped.
        $emptyManifest = $this->plugin([], [])->manifest;
        $nameStamped = SettingsMasker::record(['session_token' => 'abc123'], $emptyManifest);
        $this->assertSame(
            ['session_token' => 'abc123', SettingsMasker::EVER_SECRET_KEY => ['session_token' => true]],
            $nameStamped,
        );

        // Union preserves existing markers; re-recording is idempotent.
        $again = SettingsMasker::record($nameStamped, $emptyManifest);
        $this->assertSame($nameStamped, $again);
        $union = SettingsMasker::record(
            ['report_label' => 'v', SettingsMasker::EVER_SECRET_KEY => ['old_key' => true]],
            $emptyManifest,
        );
        $this->assertSame(['old_key' => true], $union[SettingsMasker::EVER_SECRET_KEY]);
    }

    /**
     * Defensive region parse: junk shapes yield what survives filtering, never
     * an error (bookkeeping must never take a read path down).
     */
    public function test_ever_secret_markers_is_defensive(): void
    {
        $this->assertSame([], SettingsMasker::everSecretMarkers([]));
        $region = SettingsMasker::EVER_SECRET_KEY;
        $this->assertSame([], SettingsMasker::everSecretMarkers([$region => 'junk']));
        $this->assertSame([], SettingsMasker::everSecretMarkers([$region => [1 => 'no', 'k' => false]]));
        $this->assertSame(
            ['ok' => true],
            SettingsMasker::everSecretMarkers([$region => [1 => 'no', 'k' => false, 'ok' => true]])
        );
        $this->assertSame(['ok' => true], SettingsMasker::everSecretMarkers([$region => ['ok' => true]]));
    }

    private function plugin(array $values, array $manifestSettings): InstalledPlugin
    {
        return new InstalledPlugin(
            id: 'id-test',
            manifest: Manifest::fromArray([
                'name'                     => 'phlix-plugin-mask',
                'version'                  => '1.0.0',
                'phlix_min_server_version' => '0.10.0',
                'type'                     => 'notifier',
                'entry'                    => 'X\\Y',
                'settings'                 => $manifestSettings,
            ]),
            enabled: true,
            installedAt: new DateTimeImmutable('2024-01-01 00:00:00'),
            settings: $values,
            directory: '/tmp/mask-test',
        );
    }
}
