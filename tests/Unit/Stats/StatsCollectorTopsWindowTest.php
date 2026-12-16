<?php

/**
 * Phlix media server component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Stats;

use DateTime;
use Phlix\Config\EffectiveConfig;
use Phlix\Plugins\Util\RecursiveDelete;
use Phlix\Stats\StatsCollector;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

/**
 * S-metadata-12 unit pins for the bounded all-time-tops scan.
 *
 * The finding: getTopUsers()/getTopMedia() ran a full-table GROUP BY over
 * stats_playback_events — the one stats table sweepRetention() deliberately
 * never sweeps — whenever no explicit window was passed, and the admin
 * controllers called exactly that way. The shipped design makes the DEFAULT
 * path bounded and the all-time aggregate an explicit opt-in. Pinned here
 * with a mocked Connection (no database needed):
 *
 *  - Bounded default: null $since && !$allTime appends
 *    `WHERE e.started_at >= DATE_SUB(NOW(), INTERVAL ? DAY)` with the
 *    configured window (DB-clock law, same as the R19-03 retention sweep)
 *    and the S14 orphan-guard INNER JOINs survive untouched.
 *  - Explicit opt-in: $allTime = true rebuilds the pre-fix query
 *    byte-identically — no WHERE clause at all, params are just [limit].
 *  - Precedence: an explicit $since keeps its exact pre-fix
 *    `WHERE e.started_at >= ?` form and outranks the flag (no DATE_SUB).
 *  - topsWindowDays() fail-safe coercion: missing/junk/non-positive values
 *    fall back to DEFAULT_TOPS_WINDOW_DAYS (90); absurd highs clamp 36500;
 *    a configured value flows into the real query params end to end.
 */
final class StatsCollectorTopsWindowTest extends TestCase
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
     * Point EffectiveConfig at a throwaway config dir holding only stats.php
     * (absent when $stats is null), with zero server_settings overrides.
     *
     * @param array<string, mixed>|null $stats contents of stats.php, or null to omit the file
     */
    private function bootstrapStatsConfig(?array $stats): void
    {
        $dir = sys_get_temp_dir() . '/phlix_stats_tops_' . uniqid('', true) . '/config';
        mkdir($dir, 0o777, true);
        $this->mintedConfigRoots[] = dirname($dir);
        if ($stats !== null) {
            file_put_contents($dir . '/stats.php', '<?php return ' . var_export($stats, true) . ";\n");
        }

        $settingsDb = $this->createMock(Connection::class);
        $settingsDb->method('query')->willReturnCallback(
            static fn(): array => []
        );

        EffectiveConfig::bootstrap($settingsDb, null, $dir);
    }

    /**
     * A collector over a Connection double that records every query($sql, $params)
     * call and answers with an empty row set.
     *
     * @param list<array{sql: string, params: array<int, mixed>}> $captured
     */
    private function recordingCollector(array &$captured): StatsCollector
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /** @param array<int, mixed> $params */
            static function (string $sql, array $params) use (&$captured): array {
                $captured[] = ['sql' => $sql, 'params' => $params];
                return [];
            }
        );

        return new StatsCollector($db);
    }

    public function test_default_call_on_top_users_is_window_bounded(): void
    {
        $this->bootstrapStatsConfig(null);
        $captured = [];

        $this->recordingCollector($captured)->getTopUsers(10);

        $this->assertCount(1, $captured);
        $this->assertStringContainsString('WHERE e.started_at >= DATE_SUB(NOW(), INTERVAL ? DAY)', $captured[0]['sql']);
        // S14 orphan guard survives the new WHERE unchanged.
        $this->assertStringContainsString('INNER JOIN users u ON e.user_id = u.id', $captured[0]['sql']);
        $this->assertSame([90, 10], $captured[0]['params']);
    }

    public function test_default_call_on_top_media_is_window_bounded(): void
    {
        $this->bootstrapStatsConfig(null);
        $captured = [];

        $this->recordingCollector($captured)->getTopMedia(10);

        $this->assertCount(1, $captured);
        $this->assertStringContainsString('WHERE e.started_at >= DATE_SUB(NOW(), INTERVAL ? DAY)', $captured[0]['sql']);
        $this->assertStringContainsString('INNER JOIN media_items mi ON e.media_item_id = mi.id', $captured[0]['sql']);
        $this->assertSame([90, 10], $captured[0]['params']);
    }

    public function test_all_time_opt_in_rebuilds_the_pre_fix_query_byte_identically(): void
    {
        $this->bootstrapStatsConfig(null);
        $captured = [];
        $collector = $this->recordingCollector($captured);

        $collector->getTopUsers(10, null, true);
        $collector->getTopMedia(10, null, true);

        $this->assertCount(2, $captured);
        foreach ($captured as $call) {
            // Pre-fix form had NO WHERE clause of any kind.
            $this->assertStringNotContainsString('WHERE', $call['sql']);
            $this->assertStringNotContainsString('DATE_SUB', $call['sql']);
            // Aggregate/GROUP BY/ORDER BY/LIMIT tail and join are untouched.
            $this->assertStringContainsString('GROUP BY', $call['sql']);
            $this->assertStringContainsString('INNER JOIN', $call['sql']);
            $this->assertSame([10], $call['params']);
        }
    }

    public function test_explicit_since_keeps_the_pre_fix_form_and_outranks_the_flag(): void
    {
        $this->bootstrapStatsConfig(null);
        $captured = [];
        $collector = $this->recordingCollector($captured);
        $since = new DateTime('2024-01-01 00:00:00');

        $collector->getTopUsers(10, $since, true);
        $collector->getTopMedia(10, $since, true);

        $this->assertCount(2, $captured);
        foreach ($captured as $call) {
            $this->assertStringContainsString('WHERE e.started_at >= ?', $call['sql']);
            $this->assertStringNotContainsString('DATE_SUB', $call['sql']);
            $this->assertSame(['2024-01-01 00:00:00', 10], $call['params']);
        }
    }

    public function test_configured_window_flows_into_the_query_params(): void
    {
        $this->bootstrapStatsConfig(['enabled' => true, 'retention_days' => 90, 'tops_window_days' => 14]);
        $captured = [];

        $this->recordingCollector($captured)->getTopUsers(5);

        $this->assertCount(1, $captured);
        $this->assertStringContainsString('DATE_SUB(NOW(), INTERVAL ? DAY)', $captured[0]['sql']);
        $this->assertSame([14, 5], $captured[0]['params']);
    }

    /**
     * @return array<string, array{0: array<string, mixed>|null, 1: int}>
     */
    public static function windowCoercionProvider(): array
    {
        return [
            'absent config file falls back to the default' => [null, 90],
            'missing key falls back to the default' => [['enabled' => true], 90],
            'null falls back to the default' => [['tops_window_days' => null], 90],
            'non-numeric string falls back to the default' => [['tops_window_days' => 'junk'], 90],
            'zero falls back to the default' => [['tops_window_days' => 0], 90],
            'negative falls back to the default' => [['tops_window_days' => -5], 90],
            'configured int is honored' => [['tops_window_days' => 14], 14],
            'numeric string parses' => [['tops_window_days' => '30'], 30],
            'minimum one day is honored' => [['tops_window_days' => 1], 1],
            'upper bound 36500 is honored' => [['tops_window_days' => 36500], 36500],
            'absurd high clamps to 36500' => [['tops_window_days' => 999999], 36500],
        ];
    }

    #[DataProvider('windowCoercionProvider')]
    public function test_tops_window_days_coercion_table(?array $stats, int $expected): void
    {
        $this->bootstrapStatsConfig($stats);
        $this->assertSame($expected, StatsCollector::topsWindowDays());
    }

    public function test_default_tops_window_days_constant_is_ninety(): void
    {
        $this->assertSame(90, StatsCollector::DEFAULT_TOPS_WINDOW_DAYS);
    }
}
