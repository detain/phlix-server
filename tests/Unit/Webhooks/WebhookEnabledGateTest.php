<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Webhooks;

use Phlix\Plugins\Util\RecursiveDelete;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Config\EffectiveConfig;
use Phlix\Webhooks\WebhookEvent;
use Phlix\Webhooks\WebhookDispatcher;
use Workerman\MySQL\Connection;
use InvalidArgumentException;

/**
 * Consequence tests for the dispatcher's policy surfaces:
 *
 * 1. The `webhooks.enabled` master kill-switch (S-plugins-13 half:
 *    phlix-server-plugins-030).
 * 2. update() config-time honesty — SSRF guard on a changed url and loud
 *    refusal of keys the update path cannot honour, `secret` included
 *    (S-plugins-13 half: phlix-server-plugins-034).
 *
 * ## What was wrong before
 *
 * `config/webhooks.php` shipped `'enabled' => true` with **no consumer at all**.
 * The literal appeared only inside the fallback array `getConfig()` returns when
 * the config file is MISSING, and was never read on any path — a config toggle
 * that did nothing. `getConfig()` additionally did a raw `include` of the file
 * (read-path class (d) NOT REACHABLE), so even once something read it, an admin
 * override could not have reached it.
 *
 * Both halves had to ship together for the setting to be honest, so these tests
 * assert the OBSERVABLE BEHAVIOUR — is a webhook delivered? — rather than that a
 * config value was read.
 *
 * Once the switch was finally read, it was read with `!== false` — fail-OPEN on
 * raw non-bool values: a config/env `enabled = 0` or `'false'` is not the
 * boolean false and kept delivering. The normalisation dataset below pins the
 * strict reading. And update() would happily persist a link-local url and drop
 * unrecognised keys like `secret` on the floor; both are now typed refusals
 * BEFORE any write, pinned here as well.
 *
 * Each test is mutation-verified; see the individual docblocks.
 */
final class WebhookEnabledGateTest extends TestCase
{
    /** @var list<string> minted config roots removed in tearDown (S439 zero-residue). */
    private array $mintedConfigRoots = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        EffectiveConfig::reset();
    }

    #[\Override]
    protected function tearDown(): void
    {
        EffectiveConfig::reset();
        foreach ($this->mintedConfigRoots as $root) {
            RecursiveDelete::remove($root);
        }
        $this->mintedConfigRoots = [];
        parent::tearDown();
    }

    /**
     * A settings-store double returning the given `key => [value, type]` rows,
     * matching the convention in EffectiveConfigTest.
     *
     * @param array<string, array{0: string, 1: string}> $rows
     */
    private function fakeSettingsDb(array $rows): Connection
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function ($query = '', $params = null) use ($rows): array {
                $sql = is_string($query) ? $query : '';
                if (str_contains($sql, 'SELECT setting_key,')) {
                    $out = [];
                    foreach ($rows as $key => [$value, $type]) {
                        $out[] = [
                            'setting_key'   => $key,
                            'setting_value' => $value,
                            'value_type'    => $type,
                        ];
                    }
                    return $out;
                }
                return [];
            }
        );
        return $db;
    }

    /**
     * Write a throwaway config dir containing only `webhooks.php`.
     *
     * @param array<string, mixed> $webhooks
     */
    private function configDirWith(array $webhooks): string
    {
        $dir = sys_get_temp_dir() . '/phlix_wh_' . uniqid('', true) . '/config';
        mkdir($dir, 0o777, true);
        file_put_contents($dir . '/webhooks.php', '<?php return ' . var_export($webhooks, true) . ";\n");
        $this->mintedConfigRoots[] = dirname($dir);
        return $dir;
    }

    /**
     * Point EffectiveConfig at a throwaway config dir containing only
     * `webhooks.php` with the given `enabled` value.
     */
    private function withEnabled(bool $enabled): void
    {
        EffectiveConfig::bootstrap(
            $this->fakeSettingsDb([]),
            null,
            $this->configDirWith(['enabled' => $enabled, 'timeout' => 5]),
        );
    }

    private function event(): WebhookEvent
    {
        return new WebhookEvent('media.added', ['id' => 'x'], new \DateTimeImmutable());
    }

    /**
     * CONSEQUENCE: with the switch OFF, nothing is delivered AND no query runs.
     *
     * The guard sits before `getMatchingWebhooks()`, so a mock connection that is
     * never asked for rows proves the short-circuit — not merely that the result
     * was empty, which an all-webhooks-inactive DB would also produce.
     *
     * Mutation-verified: removing the `if (!$this->isEnabled())` block makes the
     * dispatcher query the DB and fails this test.
     */
    public function test_disabling_webhooks_stops_delivery_before_any_db_lookup(): void
    {
        $this->withEnabled(false);

        $db = $this->createMock(Connection::class);
        $db->expects($this->never())->method('query');

        $result = (new WebhookDispatcher($db))->dispatch($this->event());

        self::assertSame(0, $result->successCount);
        self::assertSame(0, $result->failureCount);
    }

    /**
     * CONSEQUENCE: with the switch ON, dispatch proceeds to look webhooks up.
     *
     * A disable-only test would pass against an implementation that blocks
     * everything unconditionally, so the enabled path must be shown to get
     * FURTHER — here, as far as the matching-webhooks query.
     *
     * Mutation-verified: hardcoding `isEnabled()` to return false fails this.
     */
    public function test_enabled_webhooks_proceed_to_the_lookup(): void
    {
        $this->withEnabled(true);

        $db = $this->createMock(Connection::class);
        $db->expects($this->atLeastOnce())->method('query')->willReturn([]);

        (new WebhookDispatcher($db))->dispatch($this->event());
    }

    /**
     * CONSEQUENCE: an absent key keeps delivering.
     *
     * Existing installs have no `webhooks.enabled` override and some have no
     * config file at all. The kill-switch must fail OPEN — defaulting to "off"
     * would silently stop every integration on upgrade.
     *
     * Mutation-verified: changing the `?? true` default to `?? false` fails this.
     */
    public function test_an_absent_setting_keeps_webhooks_delivering(): void
    {
        EffectiveConfig::bootstrap(
            $this->fakeSettingsDb([]),
            null,
            $this->configDirWith(['timeout' => 5]),
        );

        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);

        self::assertTrue((new WebhookDispatcher($db))->isEnabled());
    }

    /**
     * CONSEQUENCE: the value is read through EffectiveConfig, so an ADMIN
     * OVERRIDE reaches it — not just the config file.
     *
     * This is the half that the old raw `include` made impossible, and it is the
     * difference between "the file works" and "the setting works". The override
     * says false while the file on disk says true; the override must win.
     *
     * Mutation-verified: reverting getConfig() to `include $configFile` makes the
     * dispatcher see the file's `true` and fails this test.
     */
    public function test_an_admin_override_reaches_the_dispatcher(): void
    {
        // File says ENABLED, override says DISABLED.
        EffectiveConfig::bootstrap(
            $this->fakeSettingsDb(['webhooks.enabled' => ['0', 'bool']]),
            null,
            $this->configDirWith(['enabled' => true, 'timeout' => 5]),
        );

        $db = $this->createMock(Connection::class);
        $db->expects($this->never())->method('query');

        self::assertFalse(
            (new WebhookDispatcher($db))->isEnabled(),
            'A webhooks.enabled override must reach WebhookDispatcher. If this fails, '
            . 'getConfig() is bypassing EffectiveConfig again (read-path class (d)).'
        );

        (new WebhookDispatcher($db))->dispatch($this->event());
    }

    /**
     * Raw `webhooks.enabled` values as a config file / env can deliver them,
     * with the decision each must produce after normalisation.
     *
     * @return array<string, array{0: mixed, 1: bool}>
     */
    public static function enabledValueDataset(): array
    {
        return [
            'bool true'        => [true, true],
            'bool false'       => [false, false],
            'int 0'            => [0, false],
            'int 1'            => [1, true],
            'float 0.0'        => [0.0, false],
            'string "0"'       => ['0', false],
            'string "false"'   => ['false', false],
            'empty string'     => ['', false],
            'string "off"'     => ['off', false],
            'string "no"'      => ['no', false],
            'string "true"'    => ['true', true],
            'string "1"'       => ['1', true],
            'string "yes"'     => ['yes', true],
            'string "on"'      => ['on', true],
            'garbage string'   => ['maybe', false],
            'array'            => [[], false],
        ];
    }

    /**
     * CONSEQUENCE (plugins-030): the kill-switch reads non-bool values
     * STRICTLY — every falsy-shaped row disables delivery, only truthy
     * shapes keep it.
     *
     * The old `!== false` comparison delivered for `0`, `'false'`, `''`,
     * `'off'`, `'no'`, `0.0`: the operator turned webhooks off that way and
     * nothing stopped. `never()`/`atLeastOnce()` on the DB query keeps the
     * assertion observable (delivered-with or without the lookup), not just
     * a truth table.
     *
     * Mutation-verified: reverting isEnabled() to `!== false` reddens the
     * falsy non-bool rows; hardcoding false reddens the truthy rows.
     */
    #[DataProvider('enabledValueDataset')]
    public function test_the_kill_switch_reads_non_bool_values_strictly(mixed $value, bool $expectedEnabled): void
    {
        EffectiveConfig::bootstrap(
            $this->fakeSettingsDb([]),
            null,
            $this->configDirWith(['enabled' => $value, 'timeout' => 5]),
        );

        $db = $this->createMock(Connection::class);
        if ($expectedEnabled) {
            $db->expects($this->atLeastOnce())->method('query')->willReturn([]);
        } else {
            $db->expects($this->never())->method('query');
        }

        $dispatcher = new WebhookDispatcher($db, $this->createMock(StructuredLogger::class));

        self::assertSame($expectedEnabled, $dispatcher->isEnabled());

        $dispatcher->dispatch($this->event());
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function overrideValueDataset(): array
    {
        return [
            // value_type `bool` was already decoded to false by the settings
            // store and worked; these rows are the shapes that USED to leak
            // through the strict comparison as "enabled".
            'string-typed false' => ['false', 'string'],
            'int-typed zero'     => ['0', 'int'],
            'raw-text no'        => ['no', 'string'],
        ];
    }

    /**
     * CONSEQUENCE (plugins-030, override leg): non-bool overrides typed
     * `string`/`int` arrive RAW from the settings store and must still be
     * normalised to DISABLED — an admin flipping the switch through any
     * surface other than the bool-typed schema row used to fail open too.
     *
     * Mutation-verified: `!== false` sees the raw string and delivers,
     * reddening the never-query expectation.
     */
    #[DataProvider('overrideValueDataset')]
    public function test_non_bool_admin_overrides_also_kill_the_switch(string $raw, string $type): void
    {
        // File says ENABLED, the override says off in a non-bool shape.
        EffectiveConfig::bootstrap(
            $this->fakeSettingsDb(['webhooks.enabled' => [$raw, $type]]),
            null,
            $this->configDirWith(['enabled' => true, 'timeout' => 5]),
        );

        $db = $this->createMock(Connection::class);
        $db->expects($this->never())->method('query');

        $dispatcher = new WebhookDispatcher($db, $this->createMock(StructuredLogger::class));

        self::assertFalse($dispatcher->isEnabled());

        $dispatcher->dispatch($this->event());
    }

    /**
     * CONSEQUENCE (plugins-030): a non-bool value ANNOUNCES itself loudly —
     * the normalisation is never silent — and uninterpretable values fail
     * CLOSED. The warning fires once per worker: isEnabled() runs per event,
     * so re-firing it on every dispatch would bury the log while adding no
     * information the operator did not already get.
     *
     * Mutation-verified: dropping the warning call, or logging it per
     * evaluation (expects(exactly 1) vs 3 reads), reddens this test; making
     * `'maybe'` fail open reddens the assertion.
     */
    public function test_a_non_bool_switch_announces_itself_loudly_once(): void
    {
        EffectiveConfig::bootstrap(
            $this->fakeSettingsDb([]),
            null,
            $this->configDirWith(['enabled' => 'maybe', 'timeout' => 5]),
        );

        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects($this->once())->method('warning')->with(
            $this->matchesRegularExpression('/webhooks\.enabled is not a boolean/'),
            $this->callback(static function (array $context): bool {
                return $context['value_type'] === 'string'
                    && $context['interpreted_as'] === false
                    && $context['failed_closed'] === true;
            }),
        );

        $db = $this->createMock(Connection::class);
        $db->expects($this->never())->method('query');

        $dispatcher = new WebhookDispatcher($db, $logger);

        self::assertFalse($dispatcher->isEnabled());
        $dispatcher->dispatch($this->event());
        $dispatcher->dispatch($this->event());
    }

    /**
     * URL edits update() must refuse, and the typed-error fragment each
     * refuses with (address-family denials vs scheme denials).
     *
     * @return array<string, array{0: array<string, mixed>, 1: string}>
     */
    public static function refusedUpdateUrlDataset(): array
    {
        return [
            'link-local metadata ip' => [['url' => 'http://169.254.169.254/latest/meta-data/'], 'non-public'],
            'loopback literal'       => [['url' => 'http://127.0.0.1:8097/hook'], 'non-public'],
            'private net literal'    => [['url' => 'http://10.5.0.9/hook'], 'non-public'],
            'cgnat literal'          => [['url' => 'http://100.64.0.1/hook'], 'non-public'],
            'non-http scheme'        => [['url' => 'ftp://example.invalid/hook'], 'scheme'],
            // A numeric "url" collapses through stringFromMixed to a bare
            // host-less string — the guard's own typed rejection, proving
            // the validated string is the stored string, not the raw mixed.
            'numeric url cast'       => [['url' => 12345], 'scheme'],
        ];
    }

    /**
     * CONSEQUENCE (plugins-034, guard leg): a changed url in update() is
     * guarded by the SAME SsrfGuard::assertPublicUrl() register() applies —
     * and it throws BEFORE any write. `never()` on the DB query is the
     * load-bearing half: the old flow persisted link-local/metadata urls
     * happily and only the dispatch-time re-guard noticed, long after the
     * poisoned row existed for every other reader of the table.
     *
     * Mutation-verified: removing the assertPublicUrl call lets the query
     * run and turns the typed throw into a return — red twice over.
     */
    #[DataProvider('refusedUpdateUrlDataset')]
    public function test_update_guards_a_changed_url_like_register_does(
        array $updateData,
        string $messageFragment,
    ): void {
        $db = $this->createMock(Connection::class);
        $db->expects($this->never())->method('query');

        $dispatcher = new WebhookDispatcher($db, $this->createMock(StructuredLogger::class));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/' . $messageFragment . '/');

        $dispatcher->update('wh-1', $updateData);
    }

    /**
     * @return array<string, array{0: array<string, mixed>}>
     */
    public static function refusedUpdateKeysDataset(): array
    {
        return [
            'secret alone'          => [['secret' => 'whsec_rotated']],
            'secret among valid'    => [['name' => 'ok', 'secret' => 'whsec_rotated']],
            'unknown among valid'   => [['name' => 'ok', 'token' => 't']],
        ];
    }

    /**
     * CONSEQUENCE (plugins-034, honesty leg): keys the update path cannot
     * honour are REFUSED loudly, not silently dropped. `secret` is the named
     * witness — update() has no storage for it, so a caller that "rotated"
     * the signing secret through this API believed a lie. The refusal must
     * also land BEFORE any write, even when mixed in with valid keys.
     *
     * Mutation-verified: removing the unknown-key check lets the valid
     * subset persist and the secret vanish silently — never-query reds it.
     */
    #[DataProvider('refusedUpdateKeysDataset')]
    public function test_update_refuses_keys_it_cannot_honour(array $updateData): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->never())->method('query');

        $dispatcher = new WebhookDispatcher($db, $this->createMock(StructuredLogger::class));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/Unknown webhook update key\(s\): [a-z_, ]+/');

        $dispatcher->update('wh-1', $updateData);
    }

    /**
     * The other direction of the guard: a legitimate update still writes,
     * and it writes EXACTLY the string the guard validated (no
     * validate-X-store-Y divergence). A public literal IP keeps the test
     * hermetic — no DNS on the hot path of the assertion.
     *
     * Mutation-verified: binding the raw $updateData value instead of the
     * guarded string, or flipping the set/param order, reddens the params
     * pin; removing the info log reddens the logger pin.
     */
    public function test_a_public_url_update_is_validated_then_written_verbatim(): void
    {
        /** @var array{0: string, 1: mixed}|null $captured */
        $captured = null;

        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function ($sql = '', $params = null) use (&$captured): array {
                $captured = [is_string($sql) ? $sql : '', $params];
                return [];
            }
        );

        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects($this->once())->method('info')
            ->with($this->identicalTo('Webhook updated'));

        $dispatcher = new WebhookDispatcher($db, $logger);

        self::assertTrue($dispatcher->update('wh-1', [
            'name'   => 'renamed',
            'url'    => 'http://8.8.8.8:9/hook',
            'events' => ['media.added'],
        ]));

        self::assertIsArray($captured);
        self::assertStringContainsString('name = ?', $captured[0]);
        self::assertStringContainsString('url = ?', $captured[0]);
        self::assertStringContainsString('events_json = ?', $captured[0]);
        self::assertSame(
            ['renamed', 'http://8.8.8.8:9/hook', json_encode(['media.added'], JSON_THROW_ON_ERROR), 'wh-1'],
            $captured[1],
            'The stored url must be the byte-identical string that passed the guard.'
        );
    }

    /**
     * A name-only update never touches the url guard (nothing was changed),
     * and an empty update set keeps returning false without writing — both
     * are the "no collateral" side of the guard's scope.
     */
    public function test_update_scope_stays_on_changed_fields(): void
    {
        $writes = [];

        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            static function ($sql = '', $params = null) use (&$writes): array {
                $writes[] = [is_string($sql) ? $sql : '', $params];
                return [];
            }
        );

        $dispatcher = new WebhookDispatcher($db, $this->createMock(StructuredLogger::class));

        self::assertTrue($dispatcher->update('wh-1', ['name' => 'renamed']));
        self::assertCount(1, $writes);
        self::assertStringContainsString('name = ?', $writes[0][0]);
        self::assertStringNotContainsString('url = ?', $writes[0][0]);

        self::assertFalse($dispatcher->update('wh-1', []));
        self::assertCount(1, $writes, 'Nothing-to-update must not issue a write.');
    }
}
