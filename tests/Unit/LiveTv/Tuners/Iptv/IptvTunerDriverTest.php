<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\LiveTv\Tuners\Iptv;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Phlix\LiveTv\Tuners\Iptv\IptvDevice;
use Phlix\LiveTv\Tuners\Iptv\IptvTunerDriver;
use Phlix\LiveTv\Tuners\Iptv\M3UParser;
use Phlix\LiveTv\Tuners\Iptv\M3UEntry;
use Phlix\LiveTv\Tuners\Iptv\XmlTvParser;
use Phlix\LiveTv\Tuners\Iptv\XmlTvProgramme;
use Psr\Log\LoggerInterface;

class IptvTunerDriverTest extends TestCase
{
    private IptvDevice $device;
    /** @var M3UParser&MockObject */
    private M3UParser $m3uParser;
    /** @var XmlTvParser&MockObject */
    private XmlTvParser $xmlTvParser;

    #[\Override]
    protected function setUp(): void
    {
        $this->device = new IptvDevice(
            sourceId: 'iptv_test',
            name: 'Test IPTV',
            playlistUrl: 'http://example.com/playlist.m3u8',
            epgUrl: 'http://example.com/epg.xml',
            isEnabled: true
        );

        $this->m3uParser = $this->createMock(M3UParser::class);
        $this->xmlTvParser = $this->createMock(XmlTvParser::class);
    }

    public function testGetNameReturnsIptv(): void
    {
        $driver = new IptvTunerDriver(
            $this->m3uParser,
            $this->xmlTvParser,
            $this->device
        );

        $this->assertEquals('iptv', $driver->getName());
    }

    public function testDiscoverDevicesReturnsDeviceWhenEnabled(): void
    {
        $driver = new IptvTunerDriver(
            $this->m3uParser,
            $this->xmlTvParser,
            $this->device
        );

        $devices = $driver->discoverDevices();

        $this->assertCount(1, $devices);
        $this->assertSame($this->device, $devices[0]);
    }

    public function testDiscoverDevicesReturnsEmptyWhenDisabled(): void
    {
        $disabledDevice = new IptvDevice(
            sourceId: 'iptv_disabled',
            name: 'Disabled IPTV',
            playlistUrl: 'http://example.com/playlist.m3u8',
            epgUrl: null,
            isEnabled: false
        );

        $driver = new IptvTunerDriver(
            $this->m3uParser,
            $this->xmlTvParser,
            $disabledDevice
        );

        $devices = $driver->discoverDevices();

        $this->assertEmpty($devices);
    }

    public function testGetChannelLineupParsesM3U(): void
    {
        $entries = [
            new M3UEntry(
                url: 'http://example.com/ch1.m3u8',
                name: 'Channel 1',
                tvgId: 1,
                tvgChno: 1,
                group: 'News',
                logo: 'http://example.com/ch1.png',
                isRadio: false
            ),
            new M3UEntry(
                url: 'http://example.com/ch2.m3u8',
                name: 'Channel 2',
                tvgId: 2,
                tvgChno: 2,
                group: 'Sports',
                logo: 'http://example.com/ch2.png',
                isRadio: false
            ),
        ];

        $this->m3uParser->method('parseUrl')
            ->with('http://example.com/playlist.m3u8')
            ->willReturn($entries);

        $driver = new IptvTunerDriver(
            $this->m3uParser,
            $this->xmlTvParser,
            $this->device
        );

        $lineup = $driver->getChannelLineup($this->device);

        $this->assertCount(2, $lineup);
        $this->assertEquals(1, $lineup[0]['channel_number']);
        $this->assertEquals('Channel 1', $lineup[0]['name']);
        $this->assertEquals('off', $lineup[0]['type']);
        $this->assertEquals(2, $lineup[1]['channel_number']);
        $this->assertEquals('Channel 2', $lineup[1]['name']);
    }

    public function testGetChannelLineupUsesTvgChnoWhenAvailable(): void
    {
        $entries = [
            new M3UEntry(
                url: 'http://example.com/ch1.m3u8',
                name: 'Channel Without Number',
                tvgId: null,
                tvgChno: 10,
                group: null,
                logo: null,
                isRadio: false
            ),
        ];

        $this->m3uParser->method('parseUrl')
            ->willReturn($entries);

        $driver = new IptvTunerDriver(
            $this->m3uParser,
            $this->xmlTvParser,
            $this->device
        );

        $lineup = $driver->getChannelLineup($this->device);

        $this->assertCount(1, $lineup);
        $this->assertEquals(10, $lineup[0]['channel_number']);
    }

    public function testGetChannelLineupFallsBackToIndexWhenNoTvgChno(): void
    {
        $entries = [
            new M3UEntry(
                url: 'http://example.com/ch1.m3u8',
                name: 'Channel Without Number',
                tvgId: null,
                tvgChno: null,
                group: null,
                logo: null,
                isRadio: false
            ),
        ];

        $this->m3uParser->method('parseUrl')
            ->willReturn($entries);

        $driver = new IptvTunerDriver(
            $this->m3uParser,
            $this->xmlTvParser,
            $this->device
        );

        $lineup = $driver->getChannelLineup($this->device);

        $this->assertCount(1, $lineup);
        $this->assertEquals(1, $lineup[0]['channel_number']); // Index + 1
    }

    public function testGetStreamUrlReturnsCorrectUrl(): void
    {
        $entries = [
            new M3UEntry(url: 'http://example.com/ch1.m3u8', name: 'Channel 1', tvgChno: 1),
            new M3UEntry(url: 'http://example.com/ch2.m3u8', name: 'Channel 2', tvgChno: 2),
            new M3UEntry(url: 'http://example.com/ch3.m3u8', name: 'Channel 3', tvgChno: 3),
        ];

        $this->m3uParser->method('parseUrl')
            ->willReturn($entries);

        $driver = new IptvTunerDriver(
            $this->m3uParser,
            $this->xmlTvParser,
            $this->device
        );

        $streamUrl = $driver->getStreamUrl($this->device, 2);

        $this->assertEquals('http://example.com/ch2.m3u8', $streamUrl);
    }

    public function testGetStreamUrlFallsBackToIndexBasedMatching(): void
    {
        $entries = [
            new M3UEntry(url: 'http://example.com/first.m3u8', name: 'First'),
            new M3UEntry(url: 'http://example.com/second.m3u8', name: 'Second'),
        ];

        $this->m3uParser->method('parseUrl')
            ->willReturn($entries);

        $driver = new IptvTunerDriver(
            $this->m3uParser,
            $this->xmlTvParser,
            $this->device
        );

        // Channel number 1 = first entry (index 0 + 1)
        $streamUrl = $driver->getStreamUrl($this->device, 1);
        $this->assertEquals('http://example.com/first.m3u8', $streamUrl);
    }

    public function testGetStreamUrlThrowsWhenNoChannels(): void
    {
        $this->m3uParser->method('parseUrl')
            ->willReturn([]);

        $driver = new IptvTunerDriver(
            $this->m3uParser,
            $this->xmlTvParser,
            $this->device
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No channels available');

        $driver->getStreamUrl($this->device, 1);
    }

    // ---- F-4: TTL parsed-playlist cache ----

    public function testSecondTuneWithinTtlServesCacheWithoutRefetchingPlaylist(): void
    {
        $entries = [
            new M3UEntry(url: 'http://example.com/ch1.m3u8', name: 'One', tvgChno: 1),
            new M3UEntry(url: 'http://example.com/ch2.m3u8', name: 'Two', tvgChno: 2),
        ];

        // The recording seam: exactly ONE playlist fetch for TWO tunes.
        $this->m3uParser->expects($this->once())
            ->method('parseUrl')
            ->with('http://example.com/playlist.m3u8')
            ->willReturn($entries);

        $driver = new IptvTunerDriver(
            $this->m3uParser,
            $this->xmlTvParser,
            $this->device,
            null,
            300
        );

        $this->assertSame('http://example.com/ch1.m3u8', $driver->getStreamUrl($this->device, 1));
        $this->assertSame('http://example.com/ch2.m3u8', $driver->getStreamUrl($this->device, 2));
    }

    public function testClearPlaylistCacheForcesRefetch(): void
    {
        $entries = [new M3UEntry(url: 'http://example.com/ch1.m3u8', name: 'One', tvgChno: 1)];

        $this->m3uParser->expects($this->exactly(2))
            ->method('parseUrl')
            ->willReturn($entries);

        $driver = new IptvTunerDriver($this->m3uParser, $this->xmlTvParser, $this->device, null, 3600);

        $driver->getStreamUrl($this->device, 1);
        $driver->clearPlaylistCache();
        $driver->getStreamUrl($this->device, 1);
    }

    // ---- F-1: tune-time stream jail over STORED entries ----

    public function testTuneOnStoredHostileEntryIsRefusedBeforeFfmpeg(): void
    {
        // A parser double that BYPASSES parse-time filtering (simulating an
        // entry that entered the cache/config before the fix, or a hostile
        // in-process producer): the tune-time gate is the last wall.
        $entries = [new M3UEntry(url: 'file:///etc/passwd', name: 'Exfil', tvgChno: 1)];

        $this->m3uParser->method('parseUrl')->willReturn($entries);

        $driver = new IptvTunerDriver($this->m3uParser, $this->xmlTvParser, $this->device);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('scheme "file" is not allowed');

        $driver->getStreamUrl($this->device, 1);
    }

    public function testTuneOnStoredMetadataIpEntryIsRefused(): void
    {
        $entries = [new M3UEntry(url: 'http://169.254.169.254/latest/meta-data/', name: 'SSRF', tvgChno: 7)];

        $this->m3uParser->method('parseUrl')->willReturn($entries);

        $driver = new IptvTunerDriver($this->m3uParser, $this->xmlTvParser, $this->device);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('loopback/link-local/unspecified');

        $driver->getStreamUrl($this->device, 7);
    }

    public function testTuneOnLegitLanEntryStillWorks(): void
    {
        // The policy's other side: a private IPTV server (the common
        // self-hosted deployment) must tune WITHOUT tripping the jail.
        $entries = [new M3UEntry(url: 'http://192.168.1.20:8000/live/1.ts', name: 'LAN', tvgChno: 1)];

        $this->m3uParser->method('parseUrl')->willReturn($entries);

        $driver = new IptvTunerDriver($this->m3uParser, $this->xmlTvParser, $this->device);

        $this->assertSame('http://192.168.1.20:8000/live/1.ts', $driver->getStreamUrl($this->device, 1));
    }

    public function testScanChannelsFetchesXmltvWhenConfigured(): void
    {
        $entries = [
            new M3UEntry(url: 'http://example.com/ch1.m3u8', name: 'Channel 1', tvgChno: 1),
        ];

        $programmes = [
            new XmlTvProgramme(
                channelId: 'ch1',
                startTime: time(),
                endTime: time() + 3600,
                title: 'Test Show'
            ),
        ];

        $this->m3uParser->method('parseUrl')
            ->willReturn($entries);

        $this->xmlTvParser->method('parseUrl')
            ->with('http://example.com/epg.xml')
            ->willReturn($programmes);

        $driver = new IptvTunerDriver(
            $this->m3uParser,
            $this->xmlTvParser,
            $this->device
        );

        $lineup = $driver->scanChannels($this->device);

        $this->assertCount(1, $lineup);
        $this->assertEquals('Channel 1', $lineup[0]['name']);
    }

    /**
     * phlix-server-stream-022: the EPG fetch log record carries the scrubbed
     * epg_url while the dialed XmlTvParser::parseUrl call keeps the working
     * token — mirror of the stream_url scrub pins
     * (RecorderSpawnLogTest::testSpawnRecordingLogsScrubbedStreamUrl).
     */
    public function testScanChannelsLogsScrubbedEpgUrl(): void
    {
        $device = new IptvDevice(
            sourceId: 'iptv_token',
            name: 'Token IPTV',
            playlistUrl: 'http://example.com/playlist.m3u8',
            epgUrl: 'http://example.com/epg.xml?token=EPGSECRET',
            isEnabled: true
        );

        $this->m3uParser->method('parseUrl')
            ->willReturn([new M3UEntry(url: 'http://example.com/ch1.m3u8', name: 'Channel 1', tvgChno: 1)]);

        /** @var list<array{message: string, context: array<string, mixed>}> $logged */
        $logged = [];
        $logger = $this->createMock(LoggerInterface::class);
        $logger->method('info')
            ->willReturnCallback(
                /** @param array<string, mixed> $context */
                static function (string|\Stringable $message, array $context = []) use (&$logged): void {
                    $logged[] = ['message' => (string) $message, 'context' => $context];
                }
            );

        // Log-only law: the value dialed keeps the working token — the scrub
        // is applied to the log record, never to the URL being fetched.
        $this->xmlTvParser->expects($this->once())
            ->method('parseUrl')
            ->with('http://example.com/epg.xml?token=EPGSECRET')
            ->willReturn([]);

        $driver = new IptvTunerDriver(
            $this->m3uParser,
            $this->xmlTvParser,
            $device,
            $logger
        );

        $driver->scanChannels($device);

        $fetching = array_values(array_filter(
            $logged,
            static fn (array $entry): bool => $entry['message'] === 'IptvTunerDriver: fetching EPG data'
        ));
        $this->assertCount(1, $fetching);
        $this->assertSame(
            'http://example.com/epg.xml?token=[redacted]',
            $fetching[0]['context']['epg_url'],
            'the logged epg_url must be token-scrubbed'
        );
        $this->assertStringNotContainsString(
            'EPGSECRET',
            json_encode($logged, JSON_THROW_ON_ERROR),
            'no log record may carry the raw EPG token'
        );
    }

    public function testIptvDeviceHasEpg(): void
    {
        $deviceWithEpd = new IptvDevice(
            sourceId: 'test',
            name: 'Test',
            playlistUrl: 'http://example.com/playlist.m3u8',
            epgUrl: 'http://example.com/epg.xml',
            isEnabled: true
        );

        $deviceWithoutEpd = new IptvDevice(
            sourceId: 'test',
            name: 'Test',
            playlistUrl: 'http://example.com/playlist.m3u8',
            epgUrl: null,
            isEnabled: true
        );

        $this->assertTrue($deviceWithEpd->hasEpg());
        $this->assertFalse($deviceWithoutEpd->hasEpg());
    }

    /**
     * Pin the deprecated hasEpd() typo alias: external callers that still use
     * the old spelling must keep working through the deprecation cycle and get
     * exactly the answer hasEpg() gives. Without this pin, a later edit could
     * break or delete the forwarding alias silently and turn the advertised
     * compatibility guarantee into a fatal Error for those callers.
     */
    public function testIptvDeviceHasEpdAliasForwardsToHasEpg(): void
    {
        $deviceWithEpd = new IptvDevice(
            sourceId: 'test',
            name: 'Test',
            playlistUrl: 'http://example.com/playlist.m3u8',
            epgUrl: 'http://example.com/epg.xml',
            isEnabled: true
        );

        $deviceWithoutEpd = new IptvDevice(
            sourceId: 'test',
            name: 'Test',
            playlistUrl: 'http://example.com/playlist.m3u8',
            epgUrl: null,
            isEnabled: true
        );

        $this->assertTrue($deviceWithEpd->hasEpd());
        $this->assertFalse($deviceWithoutEpd->hasEpd());
    }

    public function testIptvDeviceToArray(): void
    {
        $array = $this->device->toArray();

        $this->assertEquals('iptv_test', $array['source_id']);
        $this->assertEquals('Test IPTV', $array['name']);
        $this->assertEquals('http://example.com/playlist.m3u8', $array['playlist_url']);
        $this->assertEquals('http://example.com/epg.xml', $array['epg_url']);
        $this->assertTrue($array['is_enabled']);
    }
}
