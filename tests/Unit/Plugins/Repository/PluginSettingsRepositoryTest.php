<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Repository;

use Phlix\Plugins\Repository\PluginSettingsRepository;
use Phlix\Plugins\Repository\PluginSettingsSaveVerdict;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

final class PluginSettingsRepositoryTest extends TestCase
{
    public function test_get_returns_decoded_settings_when_row_present(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([
            ['settings_json' => '{"client_id":"abc","scopes":"read:user user:email"}'],
        ]);

        $repo = new PluginSettingsRepository($db);
        $settings = $repo->get('github');

        $this->assertSame('abc', $settings['client_id'] ?? null);
        $this->assertSame('read:user user:email', $settings['scopes'] ?? null);
    }

    public function test_get_returns_null_when_no_row(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);

        $repo = new PluginSettingsRepository($db);

        $this->assertNull($repo->get('github'));
    }

    public function test_get_returns_empty_array_when_settings_json_blank(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([['settings_json' => null]]);

        $repo = new PluginSettingsRepository($db);

        $this->assertSame([], $repo->get('github'));
    }

    public function test_save_issues_an_upsert(): void
    {
        $db = $this->createMock(Connection::class);
        // The write door first reads the stored document to preserve the
        // ever-secret region (finding phlix-server-plugins-037), then upserts.
        $db->expects($this->exactly(2))
            ->method('query')
            ->willReturnCallback(
                /**
                 * @param array<int|string, mixed> $params
                 */
                function (string $sql, array $params): mixed {
                    if (str_starts_with($sql, 'SELECT settings_json')) {
                        return []; // no row yet: nothing to preserve
                    }
                    $this->assertStringContainsString('ON DUPLICATE KEY UPDATE', $sql);
                    $this->assertSame('github', $params[0]);
                    $this->assertIsString($params[1]);
                    $this->assertStringContainsString('client_id', $params[1]);
                    $this->assertIsString($params[2]);

                    return true;
                },
            );

        $repo = new PluginSettingsRepository($db);
        $repo->save('github', ['client_id' => 'abc']);
    }

    public function test_exists_reflects_row_presence(): void
    {
        $dbYes = $this->createMock(Connection::class);
        $dbYes->method('query')->willReturn([['1' => 1]]);
        $this->assertTrue((new PluginSettingsRepository($dbYes))->exists('github'));

        $dbNo = $this->createMock(Connection::class);
        $dbNo->method('query')->willReturn([]);
        $this->assertFalse((new PluginSettingsRepository($dbNo))->exists('github'));
    }

    public function test_revision_returns_the_updated_at_stamp(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')
            ->with($this->stringContains('SELECT updated_at FROM plugin_settings'))
            ->willReturn([['updated_at' => '2026-12-01 09:00:00']]);

        $this->assertSame(
            '2026-12-01 09:00:00',
            (new PluginSettingsRepository($db))->revision('github'),
        );
    }

    public function test_revision_returns_null_when_no_row(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);

        $this->assertNull((new PluginSettingsRepository($db))->revision('github'));
    }

    public function test_revision_returns_null_on_an_unrecognisable_stamp_shape(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([['updated_at' => 1764579600]]);

        $this->assertNull((new PluginSettingsRepository($db))->revision('github'));
    }

    public function test_save_if_current_update_is_anchored_on_name_and_revision(): void
    {
        $db = $this->createMock(Connection::class);
        // Stored-region read, then the anchored UPDATE (see test above).
        $db->expects($this->exactly(2))
            ->method('query')
            ->willReturnCallback(
                /**
                 * @param array<int|string, mixed> $params
                 */
                function (string $sql, array $params): mixed {
                    if (str_starts_with($sql, 'SELECT settings_json')) {
                        return [];
                    }
                    $this->assertTrue(
                        str_starts_with($sql, 'UPDATE plugin_settings')
                        && str_contains($sql, 'WHERE plugin_name = ? AND updated_at = ?'),
                    );
                    $this->assertIsString($params[0]);
                    $this->assertStringContainsString('client_id', $params[0]);
                    $this->assertMatchesRegularExpression(
                        '/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/',
                        (string) $params[1]
                    );
                    $this->assertSame('github', $params[2]);
                    $this->assertSame('2026-12-01 09:00:00', $params[3]);

                    return 1;
                },
            );

        $verdict = (new PluginSettingsRepository($db))
            ->saveIfCurrent('github', ['client_id' => 'abc'], '2026-12-01 09:00:00');

        $this->assertSame(PluginSettingsSaveVerdict::Saved, $verdict);
    }

    public function test_stacked_saves_with_a_stale_revision_second_gets_the_conflict_not_silent_loss(): void
    {
        $db = $this->storeBackedConnection([
            'settings_json' => '{"client_id":"orig"}',
            'updated_at' => '2026-12-01 09:00:00',
        ]);
        $repo = new PluginSettingsRepository($db);

        // Two admins read the same document at the same revision stamp.
        $anchor = $repo->revision('github');
        $this->assertSame('2026-12-01 09:00:00', $anchor);

        // Admin A saves first — anchored, lands, document and stamp move.
        $this->assertSame(
            PluginSettingsSaveVerdict::Saved,
            $repo->saveIfCurrent('github', ['client_id' => 'adminA'], $anchor),
        );

        // Admin B saves second on the now-stale anchor: the write must be
        // REFUSED with the typed conflict predicate — not silently applied
        // (that is the finding), and A's document must survive untouched.
        $this->assertSame(
            PluginSettingsSaveVerdict::Conflict,
            $repo->saveIfCurrent('github', ['client_id' => 'adminB'], $anchor),
        );

        $this->assertSame(['client_id' => 'adminA'], $repo->get('github'));
    }

    public function test_zero_affected_with_unchanged_revision_is_the_benign_identical_resave(): void
    {
        // MySQL reports an UPDATE that matched but changed nothing as rowCount
        // 0 — the same-double-click-on-Save re-save within the DATETIME's one
        // second. The re-read shows the anchor unmoved, so the caller's write
        // IS what is stored: Saved, not a conflict.
        $db = $this->createMock(Connection::class);
        $db->expects($this->exactly(3))
            ->method('query')
            ->willReturnOnConsecutiveCalls(
                [], // stored-region read: no markers yet
                0, // UPDATE matched-but-unchanged reports rowCount 0
                [['updated_at' => '2026-12-01 09:00:00']], // re-read: anchor unmoved
            );

        $verdict = (new PluginSettingsRepository($db))
            ->saveIfCurrent('github', ['client_id' => 'abc'], '2026-12-01 09:00:00');

        $this->assertSame(PluginSettingsSaveVerdict::Saved, $verdict);
    }

    public function test_zero_affected_with_a_moved_revision_is_conflict(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')
            ->willReturnOnConsecutiveCalls(
                [], // stored-region read
                0, // UPDATE: anchor did not match
                [['updated_at' => '2026-12-01 09:00:05']], // re-read: stamp moved
            );

        $verdict = (new PluginSettingsRepository($db))
            ->saveIfCurrent('github', ['client_id' => 'abc'], '2026-12-01 09:00:00');

        $this->assertSame(PluginSettingsSaveVerdict::Conflict, $verdict);
    }

    public function test_zero_affected_with_a_vanished_row_is_conflict(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')
            ->willReturnOnConsecutiveCalls(
                [], // stored-region read
                0, // UPDATE: anchor did not match
                [], // re-read: row gone
            );

        $verdict = (new PluginSettingsRepository($db))
            ->saveIfCurrent('github', ['client_id' => 'abc'], '2026-12-01 09:00:00');

        $this->assertSame(PluginSettingsSaveVerdict::Conflict, $verdict);
    }

    public function test_an_unmeasurable_update_result_is_conservatively_conflict_with_no_re_read(): void
    {
        // WriteResult law pin: `wroteNothing()` is the identity test against
        // null/false, and an UPDATE has no legitimate null/false answer under
        // the measured contract — so this arm is defensive breadth only. It
        // must verdict CONFLICT and must not fall through into a re-read: a
        // write this client cannot measure is never reported as success.
        $db = $this->createMock(Connection::class);
        // SELECT settings_json (region read, defensive null→none), then the
        // UPDATE answers null. The revision SELECT (3rd seat) must NEVER be
        // reached: a false save is worse than an unmeasured one.
        $db->expects($this->exactly(2))
            ->method('query')
            ->willReturnCallback(
                /**
                 * @param array<int|string, mixed> $params
                 */
                function (string $sql, array $params): mixed {
                    if (str_starts_with($sql, 'SELECT updated_at')) {
                        $this->fail('unmeasurable UPDATE must not fall through into a re-read');
                    }

                    return null;
                },
            );

        $verdict = (new PluginSettingsRepository($db))
            ->saveIfCurrent('github', ['client_id' => 'abc'], '2026-12-01 09:00:00');

        $this->assertSame(PluginSettingsSaveVerdict::Conflict, $verdict);
    }

    public function test_create_only_save_lands_on_the_string_zero_last_insert_id(): void
    {
        // WriteResult trap 2, convicted against this door: a successful INSERT
        // here returns PDO::lastInsertId() === the string '0' (no AUTO_INCREMENT
        // column exists to make it nonzero), which is FALSY. The CAS arm tests
        // identity via wroteNothing(), so '0' verdicts Saved — "simplifying" the
        // check to truthiness turns this test red while the row really wrote.
        $db = $this->createMock(Connection::class);
        $db->expects($this->exactly(2))
            ->method('query')
            ->willReturnCallback(
                /**
                 * @param array<int|string, mixed> $params
                 */
                function (string $sql, array $params): mixed {
                    if (str_starts_with($sql, 'SELECT settings_json')) {
                        return []; // stored-region read: no markers yet
                    }
                    $this->assertStringStartsWith('INSERT IGNORE INTO plugin_settings', $sql);
                    $this->assertSame('github', $params[0]);
                    $this->assertIsString($params[1]);
                    $this->assertStringContainsString('client_id', $params[1]);
                    $this->assertIsString($params[2]);

                    return '0';
                },
            );

        $verdict = (new PluginSettingsRepository($db))
            ->saveIfCurrent('github', ['client_id' => 'abc'], null);

        $this->assertSame(PluginSettingsSaveVerdict::Saved, $verdict);
    }

    public function test_create_only_save_loses_a_concurrent_create_without_clobbering(): void
    {
        // The duplicate swallowed by INSERT IGNORE surfaces as the driver's
        // zero-row insert shape (null → wroteNothing): the caller's create is
        // refused as a conflict — whoever inserted first keeps their row; the
        // loser gets the typed predicate instead of a duplicate-key throw or a
        // silent overwrite.
        $db = $this->createMock(Connection::class);
        $db->expects($this->exactly(2))
            ->method('query')
            ->willReturnCallback(
                /**
                 * @param array<int|string, mixed> $params
                 */
                function (string $sql, array $params): mixed {
                    if (str_starts_with($sql, 'SELECT settings_json')) {
                        return []; // stored-region read
                    }
                    $this->assertStringStartsWith('INSERT IGNORE INTO plugin_settings', $sql);

                    // The duplicate swallowed by INSERT IGNORE.
                    return null;
                },
            );

        $verdict = (new PluginSettingsRepository($db))
            ->saveIfCurrent('github', ['client_id' => 'abc'], null);

        $this->assertSame(PluginSettingsSaveVerdict::Conflict, $verdict);
    }

    // ------------------------------------------------------------------
    // Ever-secret region preservation (finding phlix-server-plugins-037):
    // the region is masking bookkeeping that rides the document through
    // BOTH write doors and is never surfaced by the read door.
    // ------------------------------------------------------------------

    public function test_get_strips_the_ever_secret_region_from_the_returned_map(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([[
            'settings_json' => '{"api_key":"topsecret","_phlix_ever_secret":{"api_key":true}}',
        ]]);

        $repo = new PluginSettingsRepository($db);

        $this->assertSame(['api_key' => 'topsecret'], $repo->get('github'));
    }

    public function test_save_preserves_stored_markers_across_a_wholesale_replace(): void
    {
        $db = $this->storeBackedConnection([
            'settings_json' => '{"api_key":"topsecret","_phlix_ever_secret":{"api_key":true}}',
            'updated_at' => '2026-12-01 09:00:00',
        ]);
        $repo = new PluginSettingsRepository($db);

        // A caller that knows NOTHING about the region replaces the settings
        // map; the credential stays remembered, so the masker keeps masking it.
        $repo->save('github', ['url' => 'https://example.test']);

        $stored = $db->query(
            'SELECT settings_json FROM plugin_settings WHERE plugin_name = ? LIMIT 1',
            ['github'],
        );
        $this->assertSame(
            ['url' => 'https://example.test', '_phlix_ever_secret' => ['api_key' => true]],
            json_decode((string) $stored[0]['settings_json'], true),
        );

        // Read path: the region never surfaces as a setting value.
        $this->assertSame(['url' => 'https://example.test'], $repo->get('github'));
    }

    public function test_save_leaves_marker_free_documents_byte_identical(): void
    {
        $db = $this->storeBackedConnection([
            'settings_json' => '{"client_id":"abc","redirect_uri":"https://x.test/cb"}',
            'updated_at' => '2026-12-01 09:00:00',
        ]);
        $repo = new PluginSettingsRepository($db);

        // The provider flow today: no secrets, no region, no marker union to
        // write — the stored document keeps its exact pre-region shape.
        $repo->save('github', ['client_id' => 'def', 'redirect_uri' => 'https://x.test/cb']);

        $stored = $db->query(
            'SELECT settings_json FROM plugin_settings WHERE plugin_name = ? LIMIT 1',
            ['github'],
        );
        $this->assertSame(
            '{"client_id":"def","redirect_uri":"https:\\/\\/x.test\\/cb"}',
            (string) $stored[0]['settings_json'],
            'A marker-free replace must not invent a region key (zero-churn law for provider documents).',
        );
    }

    public function test_save_unions_caller_and_stored_regions_without_losing_keys(): void
    {
        $db = $this->storeBackedConnection([
            'settings_json' => '{"api_key":"x","_phlix_ever_secret":{"api_key":true}}',
            'updated_at' => '2026-12-01 09:00:00',
        ]);
        $repo = new PluginSettingsRepository($db);

        // A stamp-aware caller adds its own marker; the stored one survives.
        $repo->save('github', [
            'report_label' => 'v',
            '_phlix_ever_secret' => ['report_label' => true],
        ]);

        $stored = $db->query(
            'SELECT settings_json FROM plugin_settings WHERE plugin_name = ? LIMIT 1',
            ['github'],
        );
        $decoded = json_decode((string) $stored[0]['settings_json'], true);
        $this->assertSame(
            ['api_key' => true, 'report_label' => true],
            $decoded['_phlix_ever_secret'] ?? null,
        );
        $this->assertSame(['report_label' => 'v'], $repo->get('github'));
    }

    public function test_save_if_current_also_preserves_the_region(): void
    {
        $db = $this->storeBackedConnection([
            'settings_json' => '{"api_key":"topsecret","_phlix_ever_secret":{"api_key":true}}',
            'updated_at' => '2026-12-01 09:00:00',
        ]);
        $repo = new PluginSettingsRepository($db);

        $verdict = $repo->saveIfCurrent('github', ['url' => 'https://example.test'], '2026-12-01 09:00:00');

        $this->assertSame(PluginSettingsSaveVerdict::Saved, $verdict);

        $stored = $db->query(
            'SELECT settings_json FROM plugin_settings WHERE plugin_name = ? LIMIT 1',
            ['github'],
        );
        $this->assertSame(
            ['url' => 'https://example.test', '_phlix_ever_secret' => ['api_key' => true]],
            json_decode((string) $stored[0]['settings_json'], true),
            'The CAS door must preserve markers exactly like the unconditional door.',
        );
    }

    /**
     * A mini in-memory plugin_settings table honouring the MEASURED workerman
     * driver contract: SELECT answers with rows, UPDATE answers with an int
     * rowCount that is 0 both when the anchor does not match AND when the row
     * matched but nothing changed, INSERT IGNORE answers with the string '0' on
     * success and null on the swallowed duplicate.
     *
     * @param array{settings_json:string,updated_at:string}|null $row
     */
    private function storeBackedConnection(?array $row): Connection
    {
        $state = $row;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /**
             * @param array<int|string, mixed> $params
             *
             * @return mixed
             */
            function (string $sql, array $params) use (&$state): mixed {
                if (str_starts_with($sql, 'SELECT updated_at')) {
                    return $state === null ? [] : [['updated_at' => $state['updated_at']]];
                }

                if (str_starts_with($sql, 'SELECT settings_json')) {
                    return $state === null ? [] : [['settings_json' => $state['settings_json']]];
                }

                if (str_starts_with($sql, 'INSERT IGNORE INTO plugin_settings')) {
                    if ($state !== null) {
                        return null; // swallowed duplicate: the driver's zero-row shape
                    }
                    $state = ['settings_json' => (string) $params[1], 'updated_at' => (string) $params[2]];

                    return '0';
                }

                if (str_starts_with($sql, 'INSERT INTO plugin_settings')) {
                    // The unconditional upsert door; save() ignores the answer.
                    $state = ['settings_json' => (string) $params[1], 'updated_at' => (string) $params[2]];

                    return 1;
                }

                if (str_starts_with($sql, 'UPDATE plugin_settings')) {
                    if ($state === null || $state['updated_at'] !== (string) $params[3]) {
                        return 0;
                    }

                    if (
                        $state['settings_json'] === (string) $params[0]
                        && $state['updated_at'] === (string) $params[1]
                    ) {
                        return 0;
                    }

                    $state = ['settings_json' => (string) $params[0], 'updated_at' => (string) $params[1]];

                    return 1;
                }

                $this->fail('Unclassified statement reached the plugin_settings fake: ' . $sql);
            }
        );

        return $db;
    }
}
