<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\LiveTv\Tuners\Iptv;

use PHPUnit\Framework\TestCase;
use Phlix\LiveTv\Tuners\Iptv\IptvTunerDriver;
use Phlix\LiveTv\Tuners\Iptv\IptvTunerDriverFactory;
use Phlix\LiveTv\Tuners\Iptv\M3UParser;
use Phlix\LiveTv\Tuners\Iptv\XmlTvParser;
use ReflectionProperty;

/**
 * S-stream-030: the factory seam must fail toward the SHIPPED strict posture.
 *
 * config/livetv.php ships iptv.strict_stream_policy = true, so a config that
 * omits the key (partial override, hand-built array, test fixture) must
 * construct the STRICT StreamUrlGuard posture — the old `?? false` read
 * silently inverted the shipped default for every keyless config, handing
 * the lenient DNS-rebind-tolerant guard to operators who never opted down.
 */
class IptvTunerDriverFactoryTest extends TestCase
{
    /**
     * Minimal enabled IPTV config with one source.
     *
     * @param array<string, mixed> $iptvOverrides Merged into the iptv section.
     * @return array<string, mixed>
     */
    private static function config(array $iptvOverrides = []): array
    {
        return [
            'iptv' => [
                'enabled' => true,
                'sources' => [
                    [
                        'name' => 'Test Source',
                        'playlist_url' => 'http://example.com/playlist.m3u8',
                        'epg_url' => 'http://example.com/epg.xml',
                    ],
                ],
            ] + $iptvOverrides,
        ];
    }

    private static function strictFlag(object $guardHolder): bool
    {
        /** @var bool $flag */
        $flag = (new ReflectionProperty($guardHolder, 'strictStreamPolicy'))->getValue($guardHolder);

        return $flag;
    }

    public function testAbsentStrictStreamPolicyKeyBuildsStrictDriver(): void
    {
        $driver = IptvTunerDriverFactory::build(self::config());

        self::assertInstanceOf(IptvTunerDriver::class, $driver);
        self::assertTrue(
            self::strictFlag($driver),
            'A config without the strict_stream_policy key must build the driver in STRICT posture, matching the shipped config/livetv.php default.'
        );
    }

    public function testAbsentStrictStreamPolicyKeyThreadsStrictToBothParsers(): void
    {
        $driver = IptvTunerDriverFactory::build(self::config());
        self::assertInstanceOf(IptvTunerDriver::class, $driver);

        $m3uParser = (new ReflectionProperty(IptvTunerDriver::class, 'm3uParser'))->getValue($driver);
        $xmlTvParser = (new ReflectionProperty(IptvTunerDriver::class, 'xmlTvParser'))->getValue($driver);

        self::assertInstanceOf(M3UParser::class, $m3uParser);
        self::assertInstanceOf(XmlTvParser::class, $xmlTvParser);
        self::assertTrue(self::strictFlag($m3uParser));
        self::assertTrue(self::strictFlag($xmlTvParser));
    }

    public function testExplicitTrueBuildsStrict(): void
    {
        $driver = IptvTunerDriverFactory::build(self::config(['strict_stream_policy' => true]));

        self::assertInstanceOf(IptvTunerDriver::class, $driver);
        self::assertTrue(self::strictFlag($driver));
    }

    public function testExplicitFalseStillOptsDownToLenient(): void
    {
        $driver = IptvTunerDriverFactory::build(self::config(['strict_stream_policy' => false]));

        self::assertInstanceOf(IptvTunerDriver::class, $driver);
        self::assertFalse(
            self::strictFlag($driver),
            'An explicit false remains the deliberate opt-down; only the ABSENT key changed posture.'
        );
    }

    public function testShippedConfigDefaultsStrictPolicyToTrue(): void
    {
        $config = include dirname(__DIR__, 5) . '/config/livetv.php';

        self::assertIsArray($config);
        self::assertArrayHasKey('strict_stream_policy', $config['iptv']);
        self::assertTrue(
            $config['iptv']['strict_stream_policy'],
            'The factory fail-toward-strict default must mirror the shipped config value.'
        );
    }

    public function testFactorySourceHasNoLenientDefaultRead(): void
    {
        // Grep gate as a test: the `?? false` read on strict_stream_policy is gone.
        $source = file_get_contents(
            dirname(__DIR__, 5) . '/src/LiveTv/Tuners/Iptv/IptvTunerDriverFactory.php'
        );

        self::assertIsString($source);
        self::assertStringNotContainsString("strict_stream_policy'] ?? false", $source);
        self::assertStringContainsString("strict_stream_policy'] ?? true", $source);
    }
}
