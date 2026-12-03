<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\LiveTv\Tuners\Iptv;

use Phlix\LiveTv\Tuners\Iptv\XmlTvOversizedException;
use Phlix\LiveTv\Tuners\Iptv\XmlTvParser;
use PHPUnit\Framework\TestCase;

/**
 * Bounds the XMLTV remote fetch so a malicious endpoint cannot OOM the
 * worker by serving an arbitrarily large response.
 *
 * Drives the parse URL through the single-hop transport seam with a jail-
 * clean http(s) entry URL, so the bounded-read path runs deterministically
 * without outbound HTTP. (S-server-stream-07 moved the fetch behind the
 * StreamUrlGuard entry gate, which now refuses a `phlixtest://` scheme
 * before it can reach a custom wrapper; the seam is the supported fake.)
 *
 * See post-O.7 wave 1 security audit, finding I.2.
 */
final class XmlTvParserMaxBytesTest extends TestCase
{
    public function test_payload_under_limit_parses_normally(): void
    {
        $payload = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<tv>
  <programme start="20260101120000 +0000" stop="20260101130000 +0000" channel="cnn">
    <title>Lunchtime News</title>
  </programme>
</tv>
XML;

        $parser = new XmlTvParser(
            logger: null,
            maxBytes: 1024,
            hopTransport: static fn (string $u, int $t, int $m): array => [
                'code' => 200,
                'headers' => ['HTTP/1.1 200 OK'],
                'body' => $payload,
            ],
        );

        $programmes = $parser->parseUrl('https://epg.example.com/epg.xml');

        self::assertCount(1, $programmes);
        self::assertSame('cnn', $programmes[0]->channelId);
        self::assertSame('Lunchtime News', $programmes[0]->title);
    }

    public function test_payload_over_limit_throws(): void
    {
        // Cap the parser at 1 KiB; the transport returns maxBytes + 1 so the
        // bounded read sees the payload breach the limit.
        $parser = new XmlTvParser(
            logger: null,
            maxBytes: 1024,
            hopTransport: static fn (string $u, int $t, int $m): array => [
                'code' => 200,
                'headers' => ['HTTP/1.1 200 OK'],
                'body' => str_repeat('A', $m + 1),
            ],
        );

        $this->expectException(XmlTvOversizedException::class);
        $this->expectExceptionMessage('exceeds maximum allowed size');

        $parser->parseUrl('https://epg.example.com/huge.xml');
    }

    public function test_transport_never_reads_past_the_configured_cap_plus_one(): void
    {
        $seenCap = null;
        $payload = str_repeat('B', 4096);
        $parser = new XmlTvParser(
            logger: null,
            maxBytes: 2048,
            hopTransport: static function (string $u, int $t, int $m) use (&$seenCap, $payload): array {
                $seenCap = $m;
                // Emulate a transport that itself bounds the read to $m + 1.
                return [
                    'code' => 200,
                    'headers' => ['HTTP/1.1 200 OK'],
                    'body' => substr($payload, 0, $m + 1),
                ];
            },
        );

        $this->expectException(XmlTvOversizedException::class);

        try {
            $parser->parseUrl('https://epg.example.com/huge.xml');
        } finally {
            self::assertSame(2048, $seenCap, 'The transport is handed exactly maxBytes.');
        }
    }

    public function test_default_max_bytes_constant_is_64_mib(): void
    {
        self::assertSame(64 * 1024 * 1024, XmlTvParser::DEFAULT_MAX_BYTES);
    }
}
