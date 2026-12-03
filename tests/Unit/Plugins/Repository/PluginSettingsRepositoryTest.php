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
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->stringContains('ON DUPLICATE KEY UPDATE'),
                $this->callback(function (array $params): bool {
                    return $params[0] === 'github'
                        && is_string($params[1])
                        && str_contains($params[1], 'client_id');
                }),
            )
            ->willReturn(true);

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
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->callback(function (string $sql): bool {
                    return str_starts_with($sql, 'UPDATE plugin_settings')
                        && str_contains($sql, 'WHERE plugin_name = ? AND updated_at = ?');
                }),
                $this->callback(function (array $params): bool {
                    return is_string($params[0])
                        && str_contains($params[0], 'client_id')
                        && is_string($params[1])
                        && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $params[1]) === 1
                        && $params[2] === 'github'
                        && $params[3] === '2026-12-01 09:00:00';
                }),
            )
            ->willReturn(1);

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
        $db->expects($this->exactly(2))
            ->method('query')
            ->willReturnOnConsecutiveCalls(
                0,
                [['updated_at' => '2026-12-01 09:00:00']],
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
                0,
                [['updated_at' => '2026-12-01 09:00:05']],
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
                0,
                [],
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
        $db->expects($this->once())
            ->method('query')
            ->willReturn(null);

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
        $db->expects($this->once())
            ->method('query')
            ->with(
                $this->callback(function (string $sql): bool {
                    return str_starts_with($sql, 'INSERT IGNORE INTO plugin_settings');
                }),
                $this->callback(function (array $params): bool {
                    return $params[0] === 'github'
                        && is_string($params[1])
                        && str_contains($params[1], 'client_id')
                        && is_string($params[2]);
                }),
            )
            ->willReturn('0');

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
        $db->expects($this->once())
            ->method('query')
            ->willReturn(null);

        $verdict = (new PluginSettingsRepository($db))
            ->saveIfCurrent('github', ['client_id' => 'abc'], null);

        $this->assertSame(PluginSettingsSaveVerdict::Conflict, $verdict);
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
