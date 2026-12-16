<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Auth;

use DateTimeImmutable;
use Phlix\Auth\UserRepository;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Plugins\InstalledPlugin;
use Phlix\Plugins\Manifest;
use Phlix\Plugins\PluginLoader;
use Phlix\Plugins\ThemeRegistryFleetSync;
use Phlix\Shared\Database\UpsertSyntax;
use Phlix\Theming\ThemeSourceInterface;
use Phlix\Theming\ThemeSourceRegistry;
use PHPUnit\Framework\Attributes\After;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Workerman\MySQL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Verifies the SQL built by {@see UserRepository::updateSettings()} is a valid
 * upsert. The previous implementation spliced "col = ?" fragments into the
 * INSERT column list, producing invalid SQL that threw on a first-ever save.
 *
 * Also pins the theme-key contract: a submitted theme must name a LIVE theme
 * ({@see \Phlix\Theming\BuiltInThemes::IDS} ∪ ids registered in the wired
 * ThemeSourceRegistry) or updateSettings() throws BEFORE any write — the
 * pre-S85 fossil whitelist silently dropped every theme while answering 200.
 *
 * And since the 2026-11-06 settings-path cure it pins the write-path fleet
 * reconciliation: a payload carrying `theme` first reconciles this worker's
 * registry through the S498 {@see ThemeRegistryFleetSync} (so a theme enabled
 * on a PEER worker validates even when this worker never served a themes GET
 * since), while a payload without `theme` never touches the plugin arm, and a
 * reconciliation that itself fails degrades to the stale registry with an
 * channel trace instead of crashing the settings write.
 */
final class UserRepositorySettingsTest extends TestCase
{
    public function test_update_settings_builds_valid_upsert_sql(): void
    {
        $capturedSql = null;
        $capturedBindings = null;

        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->willReturnCallback(function (string $sql, array $bindings = []) use (&$capturedSql, &$capturedBindings) {
                $capturedSql = $sql;
                $capturedBindings = $bindings;
                return [];
            });

        $repo = new UserRepository($db);
        $repo->updateSettings('user-1', [
            'max_streams' => 5,
            'preferred_audio_language' => 'fr',
        ]);

        $this->assertIsString($capturedSql);

        // Column list must be plain identifiers — never "col = ?" fragments.
        $this->assertStringContainsString(
            'INSERT INTO user_settings (user_id, max_streams, preferred_audio_language)',
            $capturedSql
        );
        $this->assertStringContainsString('VALUES (?, ?, ?)', $capturedSql);
        $this->assertStringNotContainsString('= ?,', $capturedSql, 'INSERT column list must not contain assignment fragments');

        // Upsert clause keeps the existing-row path correct. W2-UPSERT: the unit
        // thread defaults to the kernel's row-alias arm; the MariaDB VALUES() arm
        // is pinned by test_update_settings_emits_flavor_specific_upsert_sql.
        $this->assertStringContainsString('ON DUPLICATE KEY UPDATE', $capturedSql);
        $this->assertStringContainsString('max_streams = new_row.max_streams', $capturedSql);
        $this->assertStringContainsString(
            'preferred_audio_language = new_row.preferred_audio_language',
            $capturedSql
        );

        // Bind order: user_id first, then column values (no duplicated user_id).
        $this->assertSame(['user-1', 5, 'fr'], $capturedBindings);
    }

    /**
     * The W2-UPSERT adoption made this builder flavor-aware: the shared kernel
     * decides which upsert grammar goes on the wire. Both arms are pinned
     * against the REAL builder (not a re-render): modern MySQL keeps the
     * row-alias form, MariaDB gets the VALUES() form byte-for-byte as the
     * pre-wave code emitted. Corpus + real-MySQL effect parity:
     * UpsertSyntaxAdoptionTest / UpsertSyntaxAdoptionRealDbTest.
     */
    public function test_update_settings_emits_flavor_specific_upsert_sql(): void
    {
        $build = function (): string {
            $capturedSql = null;
            $db = $this->createMock(Connection::class);
            $db->expects($this->once())
                ->method('query')
                ->willReturnCallback(function (string $sql, array $bindings = []) use (&$capturedSql) {
                    $capturedSql = $sql;
                    return [];
                });

            $repo = new UserRepository($db);
            $repo->updateSettings('user-1', [
                'max_streams' => 5,
                'preferred_audio_language' => 'fr',
            ]);

            $this->assertIsString($capturedSql);

            return $capturedSql;
        };

        $aliasArm = 'INSERT INTO user_settings (user_id, max_streams, preferred_audio_language)'
            . ' VALUES (?, ?, ?) AS new_row'
            . ' ON DUPLICATE KEY UPDATE max_streams = new_row.max_streams,'
            . ' preferred_audio_language = new_row.preferred_audio_language';
        $legacyArm = 'INSERT INTO user_settings (user_id, max_streams, preferred_audio_language)'
            . ' VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE max_streams = VALUES(max_streams),'
            . ' preferred_audio_language = VALUES(preferred_audio_language)';

        UpsertSyntax::reset();
        $this->assertSame($aliasArm, $build(), 'modern MySQL keeps the row-alias form');

        UpsertSyntax::detect('10.11.8-MariaDB-1:10.11.8');
        $this->assertSame(
            $legacyArm,
            $build(),
            'MariaDB renders the VALUES() form exactly as the pre-wave wire did'
        );
    }

    #[After]
    protected function restoreKernelFlavor(): void
    {
        // The kernel flavor flag is process-global; never bleed into later tests.
        UpsertSyntax::reset();
    }

    public function test_update_settings_encodes_transcoding_preferences(): void
    {
        $capturedSql = null;
        $capturedBindings = null;

        $db = $this->createMock(Connection::class);
        $db->expects($this->once())
            ->method('query')
            ->willReturnCallback(function (string $sql, array $bindings = []) use (&$capturedSql, &$capturedBindings) {
                $capturedSql = $sql;
                $capturedBindings = $bindings;
                return [];
            });

        $repo = new UserRepository($db);
        $repo->updateSettings('user-1', [
            'transcoding_preferences' => ['codec' => 'h264'],
        ]);

        $this->assertIsString($capturedSql);
        $this->assertStringContainsString('(user_id, transcoding_preferences)', $capturedSql);
        $this->assertNotNull($capturedBindings);
        $this->assertSame('user-1', $capturedBindings[0]);
        $this->assertSame('{"codec":"h264"}', $capturedBindings[1]);
    }

    public function test_update_settings_with_no_known_fields_is_noop(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->never())->method('query');

        $repo = new UserRepository($db);
        $repo->updateSettings('user-1', ['unknown_field' => 'x']);
    }

    /**
     * A real ThemeSourceRegistry with one enabled plugin theme, built the same
     * way tests/Unit/Theming/ThemeSourceRegistryTest.php builds its fixture —
     * the payload token subset passes ThemeTokenValidator, so register()
     * lands the id exactly like PluginLoader::enable() does in production.
     */
    private function registryWithPluginTheme(string $id): ThemeSourceRegistry
    {
        $source = new class ('acme-themes', [[
            'id' => $id,
            'name' => ucfirst($id),
            'dark' => true,
            'extends' => null,
            'tokens' => ['--bg' => '#000'],
        ]]) implements ThemeSourceInterface {
            /**
             * @param list<array<array-key, mixed>> $themes
             */
            public function __construct(private string $name, private array $themes)
            {
            }

            #[\Override]
            public function themeSourceName(): string
            {
                return $this->name;
            }

            /**
             * @return list<array<array-key, mixed>>
             */
            #[\Override]
            public function providedThemes(): array
            {
                return $this->themes;
            }
        };

        $registry = new ThemeSourceRegistry();
        $registry->register($source);

        return $registry;
    }

    /**
     * Mock Connection that records every (sql, bindings) pair it is asked to run.
     *
     * @param list<array{0: string, 1: array<int, mixed>}> $captured
     */
    private function recordingDb(array &$captured): Connection
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')
            ->willReturnCallback(function (string $sql, array $bindings = []) use (&$captured): array {
                $captured[] = [$sql, $bindings];
                return [];
            });

        return $db;
    }

    public function test_update_settings_persists_builtin_theme_to_user_profiles(): void
    {
        $captured = [];
        $db = $this->recordingDb($captured);

        // No registry wired: built-ins must still persist (fallback law).
        $repo = new UserRepository($db);
        $repo->updateSettings('user-1', ['theme' => 'nocturne']);

        // theme lives on user_profiles, not user_settings — a theme-only
        // payload must produce exactly one statement, the profile UPDATE.
        $this->assertCount(1, $captured);
        $this->assertStringContainsString('UPDATE user_profiles SET active_theme_id = ?', $captured[0][0]);
        $this->assertSame(['nocturne', 'user-1'], $captured[0][1]);
    }

    public function test_update_settings_persists_registered_plugin_theme(): void
    {
        $captured = [];
        $db = $this->recordingDb($captured);

        $repo = new UserRepository($db, $this->registryWithPluginTheme('acme-noir'));
        $repo->updateSettings('user-1', ['theme' => 'acme-noir']);

        $this->assertCount(1, $captured);
        $this->assertStringContainsString('UPDATE user_profiles SET active_theme_id = ?', $captured[0][0]);
        $this->assertSame(['acme-noir', 'user-1'], $captured[0][1]);
    }

    public function test_update_settings_writes_upsert_before_theme_update(): void
    {
        $captured = [];
        $db = $this->recordingDb($captured);

        $repo = new UserRepository($db);
        $repo->updateSettings('user-1', ['max_streams' => 3, 'theme' => 'midnight']);

        // Statement order mirrors the historical code shape: settings upsert
        // first, then the user_profiles theme write — pinned so a refactor
        // that reorders or merges them is caught.
        $this->assertCount(2, $captured);
        $this->assertStringContainsString('INSERT INTO user_settings', $captured[0][0]);
        $this->assertStringContainsString('ON DUPLICATE KEY UPDATE', $captured[0][0]);
        $this->assertStringContainsString('UPDATE user_profiles SET active_theme_id = ?', $captured[1][0]);
        $this->assertSame(['midnight', 'user-1'], $captured[1][1]);
    }

    public function test_update_settings_rejects_fossil_theme_id_with_zero_writes(): void
    {
        // 'phlix-dark' was valid ONLY against the deleted pre-S85 fossil
        // whitelist. It names no live theme, so it must now fail loudly —
        // the intentional behavior change that turns silent-drop-200 into 400.
        $db = $this->createMock(Connection::class);
        $db->expects($this->never())->method('query');

        $repo = new UserRepository($db);

        try {
            $repo->updateSettings('user-1', ['theme' => 'phlix-dark']);
            $this->fail('Expected InvalidArgumentException for a fossil theme id');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Unknown theme "phlix-dark"', $e->getMessage());
        }
    }

    public function test_update_settings_rejects_unknown_theme_before_any_write(): void
    {
        // Mixed payload: the otherwise-valid max_streams must NOT be persisted
        // when the theme fails — validation precedes every query.
        $captured = [];
        $db = $this->recordingDb($captured);

        $repo = new UserRepository($db);

        try {
            $repo->updateSettings('user-1', ['max_streams' => 5, 'theme' => 'nope']);
            $this->fail('Expected InvalidArgumentException before any write');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('nope', $e->getMessage());
        }

        $this->assertSame([], $captured, 'a rejected payload must change zero rows');
    }

    /**
     * @return array<string, array{0: mixed}>
     */
    public static function provide_invalid_theme_values(): array
    {
        return [
            'null' => [null],
            'integer' => [42],
            'array' => [['nocturne']],
            'empty string' => [''],
        ];
    }

    /**
     * @param mixed $theme
     */
    #[DataProvider('provide_invalid_theme_values')]
    public function test_update_settings_rejects_non_string_theme(mixed $theme): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->never())->method('query');

        $repo = new UserRepository($db);

        $this->expectException(\InvalidArgumentException::class);
        $repo->updateSettings('user-1', ['theme' => $theme]);
    }

    public function test_update_settings_without_registry_wired_rejects_plugin_theme(): void
    {
        // Fallback law: an unwired registry means built-ins only — plugin ids
        // are unknown territory and must throw, never be silently dropped.
        $captured = [];
        $db = $this->recordingDb($captured);

        $repo = new UserRepository($db);

        try {
            $repo->updateSettings('user-1', ['theme' => 'acme-noir']);
            $this->fail('Expected InvalidArgumentException for a plugin theme without registry');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Unknown theme "acme-noir"', $e->getMessage());
            $this->assertStringContainsString('nocturne, daylight, midnight', $e->getMessage());
        }

        $this->assertSame([], $captured);
    }

    public function test_update_settings_error_message_lists_builtin_and_plugin_ids(): void
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);

        $repo = new UserRepository($db, $this->registryWithPluginTheme('acme-noir'));

        try {
            $repo->updateSettings('user-1', ['theme' => 'ghost']);
            $this->fail('Expected InvalidArgumentException for an unknown theme');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('nocturne', $e->getMessage());
            $this->assertStringContainsString('acme-noir', $e->getMessage());
        }
    }

    // -----------------------------------------------------------------
    // Settings-path fleet reconciliation (2026-11-06 cure): a theme enabled on
    // a peer worker must be writable on THIS worker even when this process has
    // never served a themes GET since the enable. The write path reconciles
    // through the same S498 ThemeRegistryFleetSync the read path uses — never a
    // duplicated stamp/rebuild implementation.
    // -----------------------------------------------------------------

    /**
     * One durable `plugins` row, built exactly like the S498 guard's fixture
     * (tests/Unit/Plugins/ThemeRegistryFleetSyncTest.php) so the stamp fold and
     * the rebuild loop consume it identically to production.
     */
    private function pluginRow(string $name, bool $enabled, string $version = '1.0.0'): InstalledPlugin
    {
        return new InstalledPlugin(
            id: 'id-' . $name,
            manifest: Manifest::fromArray([
                'name' => $name,
                'version' => $version,
                'phlix_min_server_version' => '0.10.0',
                'type' => 'ui-theme',
                'entry' => 'Phlix\\TestEntry\\' . preg_replace('/[^A-Za-z]/', '', $name),
                'events' => [],
            ]),
            enabled: $enabled,
            installedAt: new DateTimeImmutable(),
            settings: [],
            directory: sys_get_temp_dir() . '/phlix_settings_reconcile_' . $name,
        );
    }

    private function themeSource(string $sourceName, string $themeId): ThemeSourceInterface
    {
        return new class ($sourceName, $themeId) implements ThemeSourceInterface {
            public function __construct(
                private readonly string $source,
                private readonly string $theme,
            ) {
            }

            #[\Override]
            public function themeSourceName(): string
            {
                return $this->source;
            }

            /** @return list<array<array-key, mixed>> */
            #[\Override]
            public function providedThemes(): array
            {
                return [[
                    'id' => $this->theme,
                    'name' => ucfirst($this->theme),
                    'dark' => true,
                    'extends' => null,
                    'tokens' => ['--bg' => '#08070a'],
                ]];
            }
        };
    }

    /**
     * Fleet sync bound to $registry, over a loader whose durable truth is
     * exactly $enabledRows, each row's entry providing the theme named by
     * $themeById[plugin name].
     *
     * @param list<InstalledPlugin> $enabledRows
     * @param array<string, string> $themeById plugin name => theme id
     */
    private function syncOver(
        ThemeSourceRegistry $registry,
        array $enabledRows,
        array $themeById
    ): ThemeRegistryFleetSync {
        $loader = $this->createMock(PluginLoader::class);
        $loader->method('stampRows')->willReturn(array_map(
            static fn (InstalledPlugin $row): array => [
                'name' => $row->name(),
                'enabled' => $row->enabled,
                'version' => $row->manifest->version,
            ],
            $enabledRows,
        ));
        $loader->method('reconcileWorkerWiring')->willReturn(['wired' => 0, 'unwired' => 0]);
        $loader->method('getEnabled')->willReturn($enabledRows);
        $loader->method('getEntryInstance')->willReturnCallback(
            fn (string $name): ThemeSourceInterface => $this->themeSource($name . '-source', $themeById[$name])
        );

        return new ThemeRegistryFleetSync($loader, $registry, $this->createMock(StructuredLogger::class));
    }

    public function test_theme_enabled_on_a_peer_worker_persists_on_a_never_flushed_worker(): void
    {
        // The defect: this worker's registry is its stale boot generation
        // (empty here) because a peer served the enable and this worker has
        // not run a themes GET since. Pre-cure, validateThemeId() consults
        // this stale registry and throws "Unknown theme" → a spurious 400
        // whose message lists only the OLD live ids.
        $registry = new ThemeSourceRegistry();
        $durable = [$this->pluginRow('phlix-plugin-acme', true)];

        $loader = $this->createMock(PluginLoader::class);
        $loader->method('stampRows')->willReturn([[
            'name' => 'phlix-plugin-acme',
            'enabled' => true,
            'version' => '1.0.0',
        ]]);
        $loader->method('reconcileWorkerWiring')->willReturn(['wired' => 0, 'unwired' => 0]);
        $loader->method('getEnabled')->willReturn($durable);
        $loader->method('getEntryInstance')->willReturn(
            $this->themeSource('acme-themes', 'acme-noir')
        );
        $sync = new ThemeRegistryFleetSync($loader, $registry, $this->createMock(StructuredLogger::class));

        $captured = [];
        $db = $this->recordingDb($captured);

        $repo = new UserRepository($db, $registry, $sync);
        $repo->updateSettings('user-1', ['theme' => 'acme-noir']);

        $this->assertTrue($registry->has('acme-noir'), 'reconcile adopted the peer enable');
        $this->assertCount(1, $captured);
        $this->assertStringContainsString('UPDATE user_profiles SET active_theme_id = ?', $captured[0][0]);
        $this->assertSame(['acme-noir', 'user-1'], $captured[0][1]);
    }

    public function test_reconciliation_runs_before_validation_not_after(): void
    {
        // Ordering proof the first test cannot give alone: the submitted id is
        // durable-only, so a validate-first flip throws here, and a
        // reconcile-after-write flip breaks the marker order — both directions
        // of the reconcile-before-validate law are pinned by this one test.
        $sequence = [];
        $durable = [$this->pluginRow('phlix-plugin-acme', true)];

        $loader = $this->createMock(PluginLoader::class);
        $loader->method('stampRows')->willReturnCallback(
            function () use (&$sequence, $durable): array {
                $sequence[] = 'stamp-read';
                return array_map(
                    static fn (InstalledPlugin $row): array => [
                        'name' => $row->name(),
                        'enabled' => $row->enabled,
                        'version' => $row->manifest->version,
                    ],
                    $durable,
                );
            }
        );
        $loader->method('reconcileWorkerWiring')->willReturnCallback(
            function () use (&$sequence): array {
                $sequence[] = 'reconcile-wiring';
                return ['wired' => 0, 'unwired' => 0];
            }
        );
        $loader->method('getEnabled')->willReturnCallback(
            function () use (&$sequence, $durable): array {
                $sequence[] = 'rebuild';
                return $durable;
            }
        );
        $loader->method('getEntryInstance')->willReturn(
            $this->themeSource('acme-themes', 'acme-new')
        );

        $registry = $this->registryWithPluginTheme('acme-noir');
        $sync = new ThemeRegistryFleetSync($loader, $registry, $this->createMock(StructuredLogger::class));

        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, array $bindings = []) use (&$sequence): array {
                $sequence[] = 'settings-write';
                return [];
            }
        );

        // The submitted id is durable-only (absent from the stale registry):
        // with validation flipped ahead of the reconcile this throws, so the
        // marker sequence is only reachable under reconcile-before-validate.
        $repo = new UserRepository($db, $registry, $sync);
        $repo->updateSettings('user-1', ['theme' => 'acme-new']);

        $this->assertSame(
            ['stamp-read', 'reconcile-wiring', 'rebuild', 'settings-write'],
            $sequence,
            'the durable stamp must be read, the dispatch wiring reconciled, and the registry rebuilt BEFORE '
            . 'the theme is validated and before any settings write',
        );
    }

    public function test_rejection_message_names_ids_live_only_after_reconciliation(): void
    {
        // After reconcile the reject envelope (flat {error} in the router; the
        // exception message here) lists the CURRENT live ids — including a
        // slug that only durable truth knows about.
        $registry = $this->registryWithPluginTheme('acme-noir');
        $durable = [
            $this->pluginRow('phlix-plugin-acme', true),
            $this->pluginRow('phlix-plugin-second', true),
        ];
        $sync = $this->syncOver($registry, $durable, [
            'phlix-plugin-acme' => 'acme-noir',
            'phlix-plugin-second' => 'acme-bright',
        ]);

        $captured = [];
        $db = $this->recordingDb($captured);

        $repo = new UserRepository($db, $registry, $sync);

        try {
            $repo->updateSettings('user-1', ['theme' => 'ghost']);
            $this->fail('Expected InvalidArgumentException for an unknown theme');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Unknown theme "ghost"', $e->getMessage());
            $this->assertStringContainsString(
                'acme-bright',
                $e->getMessage(),
                'the valid-ids list must be rebuilt from durable truth, not the stale registry',
            );
        }

        $this->assertSame([], $captured, 'a rejected payload changes zero rows');
    }

    public function test_non_theme_settings_put_never_touches_the_plugin_arm(): void
    {
        // Zero extra work for the overwhelmingly common PUT: the loader must
        // not be consulted at all when no `theme` key is present.
        $loader = $this->createMock(PluginLoader::class);
        $loader->expects($this->never())->method('stampRows');
        $loader->expects($this->never())->method('reconcileWorkerWiring');
        $loader->expects($this->never())->method('getEnabled');
        $loader->expects($this->never())->method('getEntryInstance');

        $registry = new ThemeSourceRegistry();
        $sync = new ThemeRegistryFleetSync($loader, $registry, $this->createMock(StructuredLogger::class));

        $captured = [];
        $db = $this->recordingDb($captured);

        $repo = new UserRepository($db, $registry, $sync);
        $repo->updateSettings('user-1', ['max_streams' => 5]);

        $this->assertCount(1, $captured, 'the settings upsert itself still runs');
        $this->assertStringContainsString('INSERT INTO user_settings', $captured[0][0]);
    }

    public function test_a_failing_reconcile_degrades_to_the_stale_registry_and_still_writes(): void
    {
        // Fail-safe law: the settings write must never crash because the
        // reconciliation's own durable read failed. Validation proceeds
        // against the process registry (pre-cure behavior) and the failure
        // leaves an APPLICATION-channel trace — no wire change either way.
        // S-server-once-26: capture points the shared factory at a scratch
        // stream handler (DashControllerTest::captureHttpLog shape).
        $logDir = sys_get_temp_dir() . '/phlix-once26-ure-' . uniqid('', true);
        mkdir($logDir, 0775, true);
        $errorLogFile = $logDir . '/channel.log';
        file_put_contents(
            $logDir . '/logger.php',
            "<?php\nreturn [\n"
            . "    'default' => 'file',\n"
            . "    'handlers' => [\n"
            . "        'file' => [\n"
            . "            'type' => 'stream',\n"
            . "            'path' => " . var_export($errorLogFile, true) . ",\n"
            . "            'level' => 'debug',\n"
            . "        ],\n"
            . "    ],\n"
            . "];\n",
        );
        LoggerFactory::reset();
        LoggerFactory::init($logDir . '/logger.php');

        try {
            $loader = $this->createMock(PluginLoader::class);
            $loader->method('stampRows')->willThrowException(
                new RuntimeException('simulated durable read failure')
            );
            $loader->expects($this->never())->method('reconcileWorkerWiring');

            $registry = $this->registryWithPluginTheme('acme-noir');
            $sync = new ThemeRegistryFleetSync($loader, $registry, $this->createMock(StructuredLogger::class));

            $captured = [];
            $db = $this->recordingDb($captured);

            $repo = new UserRepository($db, $registry, $sync);
            $repo->updateSettings('user-1', ['theme' => 'acme-noir']);

            $this->assertCount(1, $captured);
            $this->assertStringContainsString('UPDATE user_profiles SET active_theme_id = ?', $captured[0][0]);

            $this->assertFileExists($errorLogFile, 'the skipped reconcile must leave a trace');
            $this->assertStringContainsString(
                'theme registry reconcile skipped',
                (string) file_get_contents($errorLogFile),
            );
        } finally {
            LoggerFactory::reset();
            // PHPUnit 12.5.50 captures error_log per test: leave the factory
            // configured (repo handlers) instead of bare, so a later resolve in
            // this child never fires the once-014 belt notice as test output.
            \Phlix\Common\Logger\LoggerFactory::init(dirname(__DIR__, 3) . '/config/logger.php');
            foreach ([$errorLogFile, $logDir . '/logger.php'] as $scratch) {
                if (is_file($scratch)) {
                    unlink($scratch);
                }
            }
            @rmdir($logDir);
        }
    }

    public function test_a_failing_reconcile_still_rejects_unknown_themes_against_the_stale_registry(): void
    {
        // The degrade is to yesterday's behavior, not to a rubber stamp: with
        // the plugin arm down, an id the process registry does not know still
        // throws with the stale live-id list, before any write.
        $loader = $this->createMock(PluginLoader::class);
        $loader->method('stampRows')->willThrowException(
            new RuntimeException('simulated durable read failure')
        );
        $loader->expects($this->never())->method('reconcileWorkerWiring');

        $registry = $this->registryWithPluginTheme('acme-noir');
        $sync = new ThemeRegistryFleetSync($loader, $registry, $this->createMock(StructuredLogger::class));

        $captured = [];
        $db = $this->recordingDb($captured);

        $repo = new UserRepository($db, $registry, $sync);

        try {
            $repo->updateSettings('user-1', ['theme' => 'ghost']);
            $this->fail('Expected InvalidArgumentException despite the degraded reconcile');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Unknown theme "ghost"', $e->getMessage());
            $this->assertStringContainsString('acme-noir', $e->getMessage());
        }

        $this->assertSame([], $captured);
    }

    public function test_repository_without_a_wired_fleet_sync_keeps_the_old_validation_law(): void
    {
        // Unwired harnesses (unit constructions, partial containers) keep the
        // pre-cure behavior byte-identically: built-ins ∪ current registry.
        $captured = [];
        $db = $this->recordingDb($captured);

        $repo = new UserRepository($db, $this->registryWithPluginTheme('acme-noir'));
        $repo->updateSettings('user-1', ['theme' => 'acme-noir']);

        $this->assertCount(1, $captured);
        $this->assertStringContainsString('UPDATE user_profiles SET active_theme_id = ?', $captured[0][0]);
    }
}
