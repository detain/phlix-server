<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\LiveTv\Tuners\Iptv;

use Phlix\Common\Net\SsrfGuard;
use PHPUnit\Framework\TestCase;
use Phlix\LiveTv\Tuners\Iptv\XmlTvParser;
use Phlix\LiveTv\Tuners\Iptv\XmlTvProgramme;

class XmlTvParserTest extends TestCase
{
    private XmlTvParser $parser;

    #[\Override]
    protected function setUp(): void
    {
        $this->parser = new XmlTvParser();
    }

    #[\Override]
    protected function tearDown(): void
    {
        SsrfGuard::reset();
        parent::tearDown();
    }

    public function testParseBasicXmltv(): void
    {
        $xml = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<tv>
  <programme channel="ch1" start="20240101120000" stop="20240101130000">
    <title>News Hour</title>
    <desc>A news programme.</desc>
  </programme>
</tv>
XML;

        $programmes = $this->parser->parse($xml);

        $this->assertCount(1, $programmes);
        $this->assertInstanceOf(XmlTvProgramme::class, $programmes[0]);
        $this->assertEquals('ch1', $programmes[0]->channelId);
        $this->assertEquals('News Hour', $programmes[0]->title);
        $this->assertEquals('A news programme.', $programmes[0]->description);
    }

    public function testParseProgrammeWithAllFields(): void
    {
        $xml = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<tv>
  <programme channel="bbc_one" start="20240101180000" stop="20240101200000">
    <title>Doctor Who</title>
    <desc>The Doctor returns.</desc>
    <category>Science Fiction</category>
    <episode-num system="onscreen">S01E05</episode-num>
    <rating>
      <value>TV-PG</value>
    </rating>
    <date>20240101</date>
  </programme>
</tv>
XML;

        $programmes = $this->parser->parse($xml);

        $this->assertCount(1, $programmes);
        $this->assertEquals('bbc_one', $programmes[0]->channelId);
        $this->assertEquals('Doctor Who', $programmes[0]->title);
        $this->assertEquals('The Doctor returns.', $programmes[0]->description);
        $this->assertEquals('Science Fiction', $programmes[0]->category);
        $this->assertEquals('S01E05', $programmes[0]->episodeNum);
        $this->assertEquals('TV-PG', $programmes[0]->rating);
        $this->assertEquals(2024, $programmes[0]->year);
    }

    public function testParseUrlFetchesAndParses(): void
    {
        // This test would require a mock HTTP server
        // We verify the method exists and throws RuntimeException on failure
        $parser = new XmlTvParser();

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Failed to fetch XMLTV');

        $parser->parseUrl('https://example.com/epg.xml');
    }

    // ---- S-server-stream-07: EPG fetch jail (entry gate + per-hop re-jail) ----

    /**
     * Build a parser whose single-hop transport is a scripted fake: the
     * caller's closure records every dialled URL and answers with a canned
     * hop array, so the redirect re-jail runs without any network.
     *
     * @param callable(string, int, int): array{code:int, headers:array<array-key,mixed>, body:string} $transport
     * @param list<string> $dialled collected dialled URLs (by reference)
     */
    private function jailedParser(callable $transport, array &$dialled, ?int $maxRedirects = null): XmlTvParser
    {
        $recorder = static function (string $u, int $t, int $m) use ($transport, &$dialled): array {
            $dialled[] = $u;
            return $transport($u, $t, $m);
        };

        return new XmlTvParser(maxRedirects: $maxRedirects, hopTransport: $recorder);
    }

    public function testParseUrlRefusesNonHttpEpgBeforeAnyDial(): void
    {
        $dialled = [];
        $parser = $this->jailedParser(
            static fn (string $u, int $t, int $m): array => [
                'code' => 200,
                'headers' => ['HTTP/1.1 200 OK'],
                'body' => '<tv></tv>',
            ],
            $dialled
        );

        try {
            $parser->parseUrl('file:///etc/passwd');
            $this->fail('Expected a stream-policy refusal.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('is not allowed', $e->getMessage());
        }

        $this->assertSame([], $dialled, 'A refused EPG URL must never be dialled.');
    }

    public function testParseUrlRefusesRedirectHopToDeniedCidrBeforeDiallingIt(): void
    {
        $dialled = [];
        $parser = $this->jailedParser(
            static fn (string $u, int $t, int $m): array => [
                'code' => 302,
                'headers' => ['HTTP/1.1 302 Found', 'Location: http://169.254.169.254/latest/meta-data/epg.xml'],
                'body' => '',
            ],
            $dialled
        );

        try {
            $parser->parseUrl('http://epg.example.com/guide.xml');
            $this->fail('Expected the redirect hop to be refused.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Redirect hop rejected', $e->getMessage());
            $this->assertStringContainsString('loopback/link-local/unspecified', $e->getMessage());
        }

        $this->assertSame(
            ['http://epg.example.com/guide.xml'],
            $dialled,
            'The refused hop target must never be dialled.'
        );
    }

    public function testParseUrlRefusesRedirectHopToAnotherDeniedLiteral(): void
    {
        $dialled = [];
        $seen = 0;
        $parser = $this->jailedParser(
            static function (string $u, int $t, int $m) use (&$seen): array {
                $seen++;
                if ($seen === 1) {
                    return [
                        'code' => 302,
                        'headers' => ['HTTP/1.1 302 Found', 'Location: https://cdn.example.net/g.xml'],
                        'body' => '',
                    ];
                }
                return [
                    'code' => 302,
                    'headers' => ['HTTP/1.1 302 Found', 'Location: http://127.0.0.1:9999/admin'],
                    'body' => '',
                ];
            },
            $dialled
        );

        try {
            $parser->parseUrl('http://epg.example.com/guide.xml');
            $this->fail('Expected the second-hop refusal.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('Redirect hop rejected', $e->getMessage());
        }

        $this->assertSame(
            ['http://epg.example.com/guide.xml', 'https://cdn.example.net/g.xml'],
            $dialled,
            'The clean first hop is followed; the loopback second hop is refused before dialling.'
        );
    }

    public function testParseUrlRefusesRedirectHopToFileScheme(): void
    {
        $dialled = [];
        $parser = $this->jailedParser(
            static fn (string $u, int $t, int $m): array => [
                'code' => 301,
                'headers' => ['HTTP/1.1 301 Moved Permanently', 'Location: file:///etc/passwd'],
                'body' => '',
            ],
            $dialled
        );

        try {
            $parser->parseUrl('http://epg.example.com/guide.xml');
            $this->fail('Expected the file:// hop to be refused.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('is not allowed', $e->getMessage());
        }

        $this->assertSame(['http://epg.example.com/guide.xml'], $dialled);
    }

    public function testParseUrlFollowsReJailedRelativeHopChainAndParses(): void
    {
        $xml = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<tv>
  <programme channel="cnn" start="20260101120000 +0000" stop="20260101130000 +0000">
    <title>Lunchtime News</title>
  </programme>
</tv>
XML;
        $dialled = [];
        $parser = $this->jailedParser(
            static function (string $u, int $t, int $m) use ($xml): array {
                if ($u === 'http://epg.example.com/guide.xml') {
                    return [
                        'code' => 302,
                        'headers' => ['HTTP/1.1 302 Found', 'Location: /feeds/g2.xml'],
                        'body' => '',
                    ];
                }
                if ($u === 'http://epg.example.com/feeds/g2.xml') {
                    return [
                        'code' => 303,
                        'headers' => ['HTTP/1.1 303 See Other', 'Location: current.xml'],
                        'body' => '',
                    ];
                }
                return ['code' => 200, 'headers' => ['HTTP/1.1 200 OK'], 'body' => $xml];
            },
            $dialled
        );

        $programmes = $parser->parseUrl('http://epg.example.com/guide.xml');

        $this->assertCount(1, $programmes);
        $this->assertSame('cnn', $programmes[0]->channelId);
        $this->assertSame(
            [
                'http://epg.example.com/guide.xml',
                'http://epg.example.com/feeds/g2.xml',
                'http://epg.example.com/feeds/current.xml',
            ],
            $dialled,
            'Relative hops resolve against the URL that produced them.'
        );
    }

    public function testParseUrlRedirectBudgetExhausted(): void
    {
        $dialled = [];
        $parser = $this->jailedParser(
            static fn (string $u, int $t, int $m): array => [
                'code' => 302,
                'headers' => ['HTTP/1.1 302 Found', 'Location: next.xml'],
                'body' => '',
            ],
            $dialled,
            maxRedirects: 2
        );

        try {
            $parser->parseUrl('http://epg.example.com/loop.xml');
            $this->fail('Expected the redirect budget refusal.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('redirect budget of 2 exhausted', $e->getMessage());
        }

        $this->assertCount(3, $dialled, 'Entry + 2 followed hops dialled, the 3rd redirect is fatal.');
    }

    public function testParseUrlSurfacesHttpErrorStatus(): void
    {
        $dialled = [];
        $parser = $this->jailedParser(
            static fn (string $u, int $t, int $m): array => [
                'code' => 404,
                'headers' => ['HTTP/1.1 404 Not Found'],
                'body' => 'not found',
            ],
            $dialled
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Failed to fetch XMLTV');

        $parser->parseUrl('http://epg.example.com/gone.xml');
    }

    public function testParseUrlStrictPostureReachesTheHopGate(): void
    {
        // A public redirect target resolving to loopback: invisible to the
        // lenient gate, fatal to the strict one (S-server-stream-06 posture
        // now covers EPG hops, not just playlist entries).
        SsrfGuard::setResolver(
            static fn (string $host): array => $host === 'cdn.example' ? ['127.0.0.1'] : ['93.184.216.34']
        );

        $dialled = [];
        $parser = new XmlTvParser(
            strictStreamPolicy: true,
            hopTransport: static function (string $u, int $t, int $m) use (&$dialled): array {
                $dialled[] = $u;
                return [
                    'code' => 302,
                    'headers' => ['HTTP/1.1 302 Found', 'Location: https://cdn.example/second.xml'],
                    'body' => '',
                ];
            },
        );

        try {
            $parser->parseUrl('http://epg.example.com/guide.xml');
            $this->fail('Expected the strict posture to refuse the rebinding hop.');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('strict policy', $e->getMessage());
        }

        $this->assertSame(['http://epg.example.com/guide.xml'], $dialled);
    }

    public function testParseHandlesEmptyXml(): void
    {
        $programmes = $this->parser->parse('');
        $this->assertCount(0, $programmes);
        $this->assertEmpty($programmes);

        $programmes = $this->parser->parse('   ');
        $this->assertCount(0, $programmes);
        $this->assertEmpty($programmes);
    }

    public function testParseInvalidXmlReturnsEmpty(): void
    {
        $programmes = $this->parser->parse('not valid xml at all');
        $this->assertCount(0, $programmes);
        $this->assertEmpty($programmes);
    }

    public function testParseMultipleProgrammes(): void
    {
        $xml = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<tv>
  <programme channel="ch1" start="20240101120000" stop="20240101130000">
    <title>Programme One</title>
  </programme>
  <programme channel="ch1" start="20240101130000" stop="20240101140000">
    <title>Programme Two</title>
  </programme>
  <programme channel="ch2" start="20240101120000" stop="20240101150000">
    <title>Programme Three</title>
  </programme>
</tv>
XML;

        $programmes = $this->parser->parse($xml);

        $this->assertCount(3, $programmes);
        $this->assertEquals('Programme One', $programmes[0]->title);
        $this->assertEquals('Programme Two', $programmes[1]->title);
        $this->assertEquals('Programme Three', $programmes[2]->title);
    }

    public function testParseWithTimezoneOffset(): void
    {
        $xml = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<tv>
  <programme channel="ch1" start="20240101120000 +0000" stop="20240101130000 +0000">
    <title>Timed Programme</title>
  </programme>
</tv>
XML;

        $programmes = $this->parser->parse($xml);

        $this->assertCount(1, $programmes);
        $this->assertEquals('Timed Programme', $programmes[0]->title);
    }

    public function testXmlTvProgrammeIsAiring(): void
    {
        $now = time();
        $programme = new XmlTvProgramme(
            channelId: 'ch1',
            startTime: $now - 3600,
            endTime: $now + 3600,
            title: 'Current Show'
        );

        $this->assertTrue($programme->isAiring());
        $this->assertTrue($programme->isAiring($now));
        $this->assertFalse($programme->isAiring($now - 7200));
        $this->assertFalse($programme->isAiring($now + 7200));
    }

    public function testXmlTvProgrammeGetDuration(): void
    {
        $programme = new XmlTvProgramme(
            channelId: 'ch1',
            startTime: 1000,
            endTime: 4000,
            title: 'Long Show'
        );

        $this->assertEquals(3000, $programme->getDuration());
    }

    public function testXmlTvProgrammeToArray(): void
    {
        $programme = new XmlTvProgramme(
            channelId: 'ch1',
            startTime: 1000,
            endTime: 4000,
            title: 'Test Show',
            description: 'A test show',
            category: 'Drama',
            episodeNum: 'S01E01',
            rating: 'TV-14',
            year: 2024
        );

        $array = $programme->toArray();

        $this->assertEquals('ch1', $array['channel_id']);
        $this->assertEquals(1000, $array['start_time']);
        $this->assertEquals(4000, $array['end_time']);
        $this->assertEquals('Test Show', $array['title']);
        $this->assertEquals('A test show', $array['description']);
        $this->assertEquals('Drama', $array['category']);
        $this->assertEquals('S01E01', $array['episode_num']);
        $this->assertEquals('TV-14', $array['rating']);
        $this->assertEquals(2024, $array['year']);
    }

    public function testParseRefusesBillionLaughsPayload(): void
    {
        // Internal entities declared in the DTD subset are expanded during
        // parsing (XML spec behavior), so a hardening parser must refuse the
        // payload outright rather than load it and inspect the result.
        $xml = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE tv [
<!ENTITY lol "lol">
<!ENTITY lol1 "&lol;&lol;&lol;&lol;&lol;&lol;&lol;&lol;&lol;&lol;">
<!ENTITY lol2 "&lol1;&lol1;&lol1;&lol1;&lol1;&lol1;&lol1;&lol1;&lol1;&lol1;">
<!ENTITY lol3 "&lol2;&lol2;&lol2;&lol2;&lol2;&lol2;&lol2;&lol2;&lol2;&lol2;">
]>
<tv>
  <programme channel="ch1" start="20240101120000" stop="20240101130000">
    <title>&lol3;</title>
  </programme>
</tv>
XML;

        $programmes = $this->parser->parse($xml);

        $this->assertCount(0, $programmes);
    }

    public function testParseAcceptsExternalDtdReferenceWithoutInlineEntities(): void
    {
        // A DOCTYPE that only names an external DTD declares no inline
        // entities; it must keep parsing (external resolution is disabled).
        $xml = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE tv SYSTEM "xmltv.dtd">
<tv>
  <programme channel="ch1" start="20240101120000" stop="20240101130000">
    <title>Dtd Programme</title>
  </programme>
</tv>
XML;

        $programmes = $this->parser->parse($xml);

        $this->assertCount(1, $programmes);
        $this->assertEquals('Dtd Programme', $programmes[0]->title);
    }

    public function testColonTimezoneOffsetIsHonoured(): void
    {
        $xml = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<tv>
  <programme channel="ch1" start="20240101120000 +05:30" stop="20240101130000 +05:30">
    <title>Offset Programme</title>
  </programme>
</tv>
XML;

        $programmes = $this->parser->parse($xml);

        $this->assertCount(1, $programmes);
        // 12:00 at UTC+05:30 is 06:30 UTC.
        $this->assertSame(1704090600, $programmes[0]->startTime);
        $this->assertSame(1704094200, $programmes[0]->endTime);
    }

    public function testCompactTimezoneOffsetsAreHonoured(): void
    {
        $xml = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<tv>
  <programme channel="ch1" start="20240101120000+0530" stop="20240101120000-0500">
    <title>Compact Offsets</title>
  </programme>
</tv>
XML;

        $programmes = $this->parser->parse($xml);

        $this->assertCount(1, $programmes);
        // Same instant as "+05:30"; stop "-0500" is 17:00 UTC.
        $this->assertSame(1704090600, $programmes[0]->startTime);
        $this->assertSame(1704128400, $programmes[0]->endTime);
    }

    public function testUtcDesignatorIsHonoured(): void
    {
        $xml = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<tv>
  <programme channel="ch1" start="20240101120000Z">
    <title>Utc Programme</title>
  </programme>
</tv>
XML;

        $programmes = $this->parser->parse($xml);

        $this->assertCount(1, $programmes);
        $this->assertSame(1704110400, $programmes[0]->startTime);
    }

    public function testZeroOffsetMatchesUtcDesignator(): void
    {
        $xml = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<tv>
  <programme channel="ch1" start="20240101120000 +0000" stop="20240101120000Z">
    <title>Zero Offset</title>
  </programme>
</tv>
XML;

        $programmes = $this->parser->parse($xml);

        $this->assertCount(1, $programmes);
        $this->assertSame(1704110400, $programmes[0]->startTime);
        $this->assertSame(1704110400, $programmes[0]->endTime);
    }

    public function testImpossibleCalendarDatesAreRejected(): void
    {
        $month13 = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<tv>
  <programme channel="ch1" start="20241301120000" stop="20241301130000">
    <title>Month Thirteen</title>
  </programme>
</tv>
XML;

        $feb30 = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<tv>
  <programme channel="ch1" start="20240230120000" stop="20240230130000">
    <title>February Thirty</title>
  </programme>
</tv>
XML;

        $this->assertCount(0, $this->parser->parse($month13));
        $this->assertCount(0, $this->parser->parse($feb30));
    }

    public function testOutOfRangeTimezoneOffsetIsRejected(): void
    {
        // Real-world UTC offsets span -12:00..+14:00; +15:00 is corrupt data.
        $xml = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<tv>
  <programme channel="ch1" start="20240101120000 +1500" stop="20240101130000 +1500">
    <title>Impossible Offset</title>
  </programme>
</tv>
XML;

        $this->assertCount(0, $this->parser->parse($xml));
    }

    public function testNegativeColonTimezoneOffsetIsHonoured(): void
    {
        $xml = <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<tv>
  <programme channel="ch1" start="20240101120000 -05:30">
    <title>Negative Colon Offset</title>
  </programme>
</tv>
XML;

        $programmes = $this->parser->parse($xml);

        $this->assertCount(1, $programmes);
        // 12:00 at UTC-05:30 is 17:30 UTC.
        $this->assertSame(1704130200, $programmes[0]->startTime);
    }

    public function testParseRefusesUtf16BePayloadWithInlineEntities(): void
    {
        // The inline-entity scan is byte-based; a UTF-16BE document with no
        // BOM hides '<!ENTITY' (bytes <\x00!\x00E...) from it while libxml
        // still expands the entities (pre-guard bypass: 600-char title).
        // The encoding="UTF-16" prolog declaration is the refusal signal.
        $ascii = '<?xml version="1.0" encoding="UTF-16"?>'
            . '<!DOCTYPE tv [ <!ENTITY a "' . str_repeat('B', 120) . '"> <!ENTITY b "&a;&a;&a;&a;&a;"> ]>'
            . '<tv><programme channel="ch1" start="20240101120000" stop="20240101130000">'
            . '<title>&b;</title></programme></tv>';
        $utf16be = mb_convert_encoding($ascii, 'UTF-16BE', 'UTF-8');

        $this->assertCount(0, $this->parser->parse($utf16be));
    }

    public function testParseRefusesUtf16LeBomPayloadWithInlineEntities(): void
    {
        // Same attack class carried by a UTF-16LE body behind the FF FE
        // byte-order mark and a plain prolog (no encoding declaration):
        // the BOM bytes themselves must trigger the refusal. libxml
        // auto-detects UTF-16 from the BOM and would expand &b; without
        // the guard.
        $ascii = '<?xml version="1.0"?>'
            . '<!DOCTYPE tv [ <!ENTITY a "' . str_repeat('B', 120) . '"> <!ENTITY b "&a;&a;&a;&a;&a;"> ]>'
            . '<tv><programme channel="ch1" start="20240101120000" stop="20240101130000">'
            . '<title>&b;</title></programme></tv>';
        $utf16le = "\xFF\xFE" . mb_convert_encoding($ascii, 'UTF-16LE', 'UTF-8');

        $this->assertCount(0, $this->parser->parse($utf16le));
    }
}
