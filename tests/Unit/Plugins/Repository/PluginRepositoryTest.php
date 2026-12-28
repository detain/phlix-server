<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Repository;

use Phlix\Plugins\Exception\PluginNotFoundException;
use Phlix\Plugins\Manifest;
use Phlix\Plugins\Repository\PluginRepository;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

final class PluginRepositoryTest extends TestCase
{
    private Connection&MockObject $db;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->db = $this->createMock(Connection::class);
    }

    public function test_upsert_returns_a_uuid_and_persists_row(): void
    {
        $manifest = $this->buildManifest('phlix-plugin-foo');

        $this->db->expects($this->once())
            ->method('query')
            ->with(
                $this->stringContains('INSERT INTO plugins'),
                $this->callback(function (array $params) {
                    return is_string($params[0]) && strlen($params[0]) === 36
                        && $params[1] === 'phlix-plugin-foo'
                        && $params[5] === 0;
                }),
            );

        $repo = new PluginRepository($this->db, '/tmp/plugins');
        $id = $repo->upsert($manifest, false, []);

        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/',
            $id,
        );
    }

    /**
     * phlix-server-plugins-026: an update path carries the EXISTING row id and
     * the enabled flag through, so the upsert lands on the original row (the
     * primary key never moves, installed_at is deliberately not in the
     * UPDATE list — the install date survives an upgrade).
     */
    public function test_upsert_over_an_existing_row_carries_its_id(): void
    {
        $manifest = $this->buildManifest('phlix-plugin-foo');

        $this->db->expects($this->once())
            ->method('query')
            ->with(
                $this->stringContains('AS new_row'),
                $this->callback(function (array $params) {
                    return ($params[0] ?? null) === 'existing-id'
                        && $params[1] === 'phlix-plugin-foo'
                        && $params[5] === 1;
                }),
            );

        $repo = new PluginRepository($this->db, '/tmp/plugins');
        $id = $repo->upsert($manifest, true, [], 'existing-id');

        $this->assertSame('existing-id', $id);
    }

    /**
     * phlix-server-plugins-026: THE crash-window pin. The old update path was
     * DELETE then INSERT — a worker dying between the two lost the row, its
     * settings and its OAuth tokens (the prod incident the giant state-carry
     * docblock memorializes). A fresh-connection replay of the same name used
     * to insert under a NEW id, orphaning nothing but still resetting
     * installed_at. Now the whole write is ONE statement: the spy sees exactly
     * one query, it is the upsert, and no DELETE leg exists to interleave.
     * Mutation-verified: restoring delete()+insert() makes expects(once())
     * fail, and any DELETE text trips the second assertion.
     */
    public function test_the_update_is_a_single_statement_with_no_delete_leg(): void
    {
        $manifest = $this->buildManifest('phlix-plugin-foo');
        $seen = '';

        $this->db->expects($this->once())
            ->method('query')
            ->with(
                $this->callback(function (string $sql) use (&$seen) {
                    $seen = $sql;
                    return str_contains($sql, 'INSERT INTO plugins');
                }),
            )
            ->willReturn(1);

        $repo = new PluginRepository($this->db, '/tmp/plugins');
        $repo->upsert($manifest, true, [], 'existing-id');

        $this->assertStringContainsString('ON DUPLICATE KEY UPDATE', $seen);
        $this->assertStringNotContainsString('DELETE', strtoupper($seen));
    }

    /**
     * phlix-server-plugins-041: the fleet stamp reader must be ONE lean
     * SELECT of the three columns it folds — never the full DTO hydration
     * listAll() does. The spy pins the exact statement text; the mapping
     * pins the bool coercion of the TINYINT.
     */
    public function test_stamp_rows_uses_one_lean_select(): void
    {
        $this->db->expects($this->once())
            ->method('query')
            ->with(
                'SELECT name,enabled,version FROM plugins ORDER BY name',
            )
            ->willReturn([
                ['name' => 'a', 'enabled' => 1, 'version' => '1.0.0'],
                ['name' => 'b', 'enabled' => 0, 'version' => '2.0.0'],
            ]);

        $repo = new PluginRepository($this->db, '/tmp/plugins');

        $this->assertSame(
            [
                ['name' => 'a', 'enabled' => true, 'version' => '1.0.0'],
                ['name' => 'b', 'enabled' => false, 'version' => '2.0.0'],
            ],
            $repo->stampRows(),
        );
    }

    public function test_findByName_hydrates_installed_plugin(): void
    {
        $manifest = $this->buildManifest('phlix-plugin-bar');

        $this->db->expects($this->once())
            ->method('query')
            ->with(
                $this->stringContains('FROM plugins WHERE name = ?'),
                ['phlix-plugin-bar'],
            )
            ->willReturn([[
                'id' => 'aaaa1111-bbbb-2222-cccc-333344445555',
                'name' => 'phlix-plugin-bar',
                'version' => '1.0.0',
                'type' => 'notifier',
                'entry' => 'Phlix\\Bar\\Plugin',
                'enabled' => 1,
                'installed_at' => '2026-05-01 10:00:00',
                'settings_json' => '{"webhook":"https://example.test"}',
                'manifest_json' => json_encode($manifest->toArray()),
            ]]);

        $repo = new PluginRepository($this->db, '/tmp/plugins');
        $installed = $repo->findByName('phlix-plugin-bar');

        $this->assertSame('phlix-plugin-bar', $installed->manifest->name);
        $this->assertTrue($installed->enabled);
        $this->assertSame(['webhook' => 'https://example.test'], $installed->settings);
        $this->assertSame('/tmp/plugins/phlix-plugin-bar', $installed->directory);
        $this->assertSame('aaaa1111-bbbb-2222-cccc-333344445555', $installed->id);
    }

    public function test_findByName_throws_when_no_row(): void
    {
        $this->db->method('query')->willReturn([]);
        $repo = new PluginRepository($this->db, '/tmp/plugins');

        $this->expectException(PluginNotFoundException::class);
        $repo->findByName('phlix-plugin-missing');
    }

    public function test_existsByName_true_when_row_present(): void
    {
        $this->db->method('query')->willReturn([[1]]);
        $repo = new PluginRepository($this->db, '/tmp/plugins');
        $this->assertTrue($repo->existsByName('phlix-plugin-foo'));
    }

    public function test_existsByName_false_when_no_row(): void
    {
        $this->db->method('query')->willReturn([]);
        $repo = new PluginRepository($this->db, '/tmp/plugins');
        $this->assertFalse($repo->existsByName('phlix-plugin-foo'));
    }

    public function test_setEnabled_persists_flag(): void
    {
        $this->db->expects($this->once())
            ->method('query')
            ->with(
                $this->stringContains('UPDATE plugins SET enabled = ?'),
                [1, 'phlix-plugin-foo'],
            );

        $repo = new PluginRepository($this->db, '/tmp/plugins');
        $repo->setEnabled('phlix-plugin-foo', true);
    }

    public function test_updateSettings_writes_json_blob(): void
    {
        $this->db->expects($this->once())
            ->method('query')
            ->with(
                $this->stringContains('UPDATE plugins SET settings_json = ?'),
                $this->callback(function (array $params) {
                    return $params[0] === '{"api_key":"abc"}'
                        && $params[1] === 'phlix-plugin-foo';
                }),
            );

        $repo = new PluginRepository($this->db, '/tmp/plugins');
        $repo->updateSettings('phlix-plugin-foo', ['api_key' => 'abc']);
    }

    /**
     * phlix-server-plugins-017: an unencodable settings map must throw
     * BEFORE the write is issued. The pre-fix shape was
     * `(string) json_encode($settings)`, which swallows the encode failure
     * into a silent '' blob landing in settings_json. A self-recursive
     * array is the canonical non-encodable input (json_encode's recursion
     * error), and the never()-spy proves the statement was never sent —
     * so no '' blob can reach the row.
     */
    public function test_upsert_throws_on_unencodable_settings_before_any_write(): void
    {
        $manifest = $this->buildManifest('phlix-plugin-foo');

        $this->db->expects($this->never())->method('query');

        /** @var array<string, mixed> $settings */
        $settings = [];
        $settings['self'] = &$settings;

        $repo = new PluginRepository($this->db, '/tmp/plugins');

        $this->expectException(\JsonException::class);
        $repo->upsert($manifest, false, $settings);
    }

    /**
     * phlix-server-plugins-017: same law on the settings-only UPDATE path —
     * the admin save path must fail loudly instead of blanking
     * settings_json with a '' blob.
     */
    public function test_updateSettings_throws_on_unencodable_settings_before_any_write(): void
    {
        $this->db->expects($this->never())->method('query');

        /** @var array<string, mixed> $settings */
        $settings = [];
        $settings['self'] = &$settings;

        $repo = new PluginRepository($this->db, '/tmp/plugins');

        $this->expectException(\JsonException::class);
        $repo->updateSettings('phlix-plugin-foo', $settings);
    }

    public function test_delete_removes_row(): void
    {
        $this->db->expects($this->once())
            ->method('query')
            ->with(
                'DELETE FROM plugins WHERE name = ?',
                ['phlix-plugin-foo'],
            );

        $repo = new PluginRepository($this->db, '/tmp/plugins');
        $repo->delete('phlix-plugin-foo');
    }

    public function test_listAll_returns_hydrated_dtos(): void
    {
        $manifest = $this->buildManifest('phlix-plugin-foo');
        $this->db->method('query')->willReturn([
            [
                'id' => 'id-1',
                'name' => 'phlix-plugin-foo',
                'version' => '1.0.0',
                'type' => 'notifier',
                'entry' => 'Phlix\\Foo\\Plugin',
                'enabled' => 0,
                'installed_at' => '2026-01-01 00:00:00',
                'settings_json' => null,
                'manifest_json' => json_encode($manifest->toArray()),
            ],
            [
                'id' => 'id-2',
                'name' => 'phlix-plugin-bar',
                'version' => '2.0.0',
                'type' => 'scrobbler',
                'entry' => 'Phlix\\Bar\\Plugin',
                'enabled' => 1,
                'installed_at' => '2026-01-02 00:00:00',
                'settings_json' => '{}',
                'manifest_json' => json_encode($this->buildManifest('phlix-plugin-bar')->toArray()),
            ],
        ]);

        $repo = new PluginRepository($this->db, '/tmp/plugins');
        $all = $repo->listAll();
        $this->assertCount(2, $all);
        $this->assertSame('phlix-plugin-foo', $all[0]->manifest->name);
        $this->assertFalse($all[0]->enabled);
        $this->assertTrue($all[1]->enabled);
    }

    public function test_listEnabled_filters_to_enabled_rows(): void
    {
        $manifest = $this->buildManifest('phlix-plugin-on');
        $this->db->expects($this->once())
            ->method('query')
            ->with($this->stringContains('WHERE enabled = 1'))
            ->willReturn([
                [
                    'id' => 'enabled-id',
                    'name' => 'phlix-plugin-on',
                    'version' => '1.0.0',
                    'type' => 'notifier',
                    'entry' => 'Phlix\\On\\Plugin',
                    'enabled' => 1,
                    'installed_at' => '2026-01-01 00:00:00',
                    'settings_json' => null,
                    'manifest_json' => json_encode($manifest->toArray()),
                ],
            ]);

        $repo = new PluginRepository($this->db, '/tmp/plugins');
        $this->assertCount(1, $repo->listEnabled());
    }

    public function test_directoryFor_joins_base_and_name(): void
    {
        $repo = new PluginRepository($this->db, '/tmp/plugins');
        $this->assertSame('/tmp/plugins/phlix-plugin-x', $repo->directoryFor('phlix-plugin-x'));
    }

    public function test_generateUuid_produces_rfc4122_v4_format(): void
    {
        $uuid = PluginRepository::generateUuid();
        $this->assertMatchesRegularExpression(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/',
            $uuid,
        );
    }

    private function buildManifest(string $name): Manifest
    {
        return Manifest::fromArray([
            'name' => $name,
            'version' => '1.0.0',
            'phlix_min_server_version' => '0.10.0',
            'type' => 'notifier',
            'entry' => 'Phlix\\Foo\\Plugin',
        ]);
    }


    public function testHydrateRowDecodeLegsAreByteIdenticalToLegacyAcrossVectors(): void
    {
        $repo = new PluginRepository($this->createMock(Connection::class), '/tmp/plugins');
        $hydrate = new \ReflectionMethod(PluginRepository::class, 'hydrate');

        $manifestJson = json_encode([
            'name' => 'mm',
            'version' => '1.0.0',
            'phlix_min_server_version' => '0.10.0',
            'type' => 'notifier',
            'entry' => 'Phlix\\Foo\\Plugin',
        ]);
        /** @var list<array<string, mixed>> $vectors */
        $vectors = [
            ['id' => 'p-1', 'name' => 'explicit', 'manifest_json' => $manifestJson,
                'settings_json' => '{"a":1}', 'installed_at' => '2020-05-05 05:05:05',
                'enabled' => 1],
            ['id' => 'p-2', 'manifest_json' => 7, 'settings_json' => 'not-json',
                'installed_at' => 'garbage', 'enabled' => 0],
            ['manifest_json' => null, 'settings_json' => null,
                'installed_at' => null, 'enabled' => null],
            ['id' => 5, 'name' => 'db-name', 'manifest_json' => $manifestJson,
                'settings_json' => '', 'installed_at' => '2021-01-01 00:00:00',
                'enabled' => '1'],
        ];

        foreach ($vectors as $row) {
            $decoded = json_decode(
                is_string($row['manifest_json'] ?? null) ? (string) $row['manifest_json'] : '{}',
                true
            );
            $manifest = Manifest::fromArray(is_array($decoded) ? $decoded : []);
            $settingsJson = is_string($row['settings_json'] ?? null)
                ? (string) $row['settings_json']
                : '';
            $settings = [];
            if ($settingsJson !== '') {
                $decodedSettings = json_decode($settingsJson, true);
                if (is_array($decodedSettings)) {
                    $settings = $decodedSettings;
                }
            }
            $installedAtRaw = is_string($row['installed_at'] ?? null)
                ? (string) $row['installed_at']
                : '1970-01-01 00:00:00';
            try {
                $installedAt = new \DateTimeImmutable($installedAtRaw);
            } catch (\Exception) {
                $installedAt = new \DateTimeImmutable('1970-01-01 00:00:00');
            }
            $name = is_string($row['name'] ?? null) ? (string) $row['name'] : $manifest->name;
            $idRaw = $row['id'] ?? '';
            $id = is_scalar($idRaw) ? (string) $idRaw : '';
            $enabledRaw = $row['enabled'] ?? 0;
            $enabled = is_scalar($enabledRaw) ? (int) $enabledRaw : 0;

            $plugin = $hydrate->invoke($repo, $row);
            $this->assertSame($id, $plugin->id);
            $this->assertSame($manifest->name, $plugin->manifest->name);
            $this->assertSame($enabled === 1, $plugin->enabled);
            $this->assertSame(
                $installedAt->format(\DateTimeInterface::ATOM),
                $plugin->installedAt->format(\DateTimeInterface::ATOM)
            );
            $this->assertSame($settings, $plugin->settings);
            $this->assertSame($repo->directoryFor($name), $plugin->directory);
        }
    }
}
