<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\LiveTv\Tuners\Iptv;

use Phlix\Common\Net\SsrfGuard;
use Phlix\LiveTv\Tuners\Iptv\StreamUrlGuard;
use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * F-1 regression suite: IPTV stream/playlist URL jail.
 *
 * Pins the two-law policy: (1) http(s) scheme only, (2) loopback/link-local/
 * unspecified LITERAL hosts denied (with IPv4-in-IPv6 smuggling collapsed),
 * while LAN-reachable IPTV targets stay tunable in the LENIENT posture; strict
 * posture adds full SsrfGuard (resolved-address) treatment. "Default mode"
 * below names the guard API's own parameter default (lenient) — the SHIPPED
 * product policy default is strict, pinned by
 * {@see self::testShippedStreamPolicyDefaultIsStrict()}.
 *
 * @since 2.3.0
 */
final class StreamUrlGuardTest extends TestCase
{
    #[\Override]
    protected function tearDown(): void
    {
        SsrfGuard::reset();
        parent::tearDown();
    }

    public static function deniedSchemeProvider(): array
    {
        return [
            'file exfil' => ['file:///etc/passwd'],
            'gopher' => ['gopher://127.0.0.1:70/g'],
            'ftp' => ['ftp://example.com/loop.ts'],
            'udp multicast' => ['udp://@239.0.0.1:1234'],
            'pipe' => ['pipe://ffmpeg'],
            'bare path (no scheme)' => ['/etc/passwd'],
        ];
    }

    #[DataProvider('deniedSchemeProvider')]
    public function testNonHttpSchemeIsRefused(string $url): void
    {
        $this->assertFalse(StreamUrlGuard::isTunable($url));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('is not allowed');

        StreamUrlGuard::assertTunable($url);
    }

    public static function deniedLiteralHostProvider(): array
    {
        return [
            'ipv4 loopback' => ['http://127.0.0.1/live.m3u8'],
            'ipv4 loopback non-1' => ['http://127.53.53.53/live.m3u8'],
            'metadata ip' => ['http://169.254.169.254/latest/meta-data/iam/'],
            'link-local range' => ['http://169.254.1.1/x'],
            'this-network' => ['http://0.0.0.0:8080/x'],
            'ipv6 loopback' => ['http://[::1]:8080/x'],
            'ipv6 unspecified' => ['http://[::]:8080/x'],
            'ipv6 link-local' => ['http://[fe80::1]:8080/x'],
            'mapped ipv4 loopback' => ['http://[::ffff:127.0.0.1]:8080/x'],
            'mapped metadata' => ['http://[::ffff:169.254.169.254]/x'],
        ];
    }

    #[DataProvider('deniedLiteralHostProvider')]
    public function testDangerousLiteralHostIsRefused(string $url): void
    {
        $this->assertFalse(StreamUrlGuard::isTunable($url));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('loopback/link-local/unspecified');

        StreamUrlGuard::assertTunable($url);
    }

    public static function allowedDefaultProvider(): array
    {
        return [
            'public host' => ['http://iptv.example.com/live.m3u8'],
            'https public' => ['https://cdn.example.net:8443/stream'],
            'rfc1918 literal (operator LAN IPTV)' => ['http://192.168.1.50:8000/live/1.ts'],
            'rfc1918 10/8' => ['http://10.20.30.40/playlist'],
            'carrier-grade nat' => ['http://100.64.1.2/x.m3u8'],
            'tailnet hostname' => ['https://iptv.tailnet-xyz.ts.net/live'],
        ];
    }

    #[DataProvider('allowedDefaultProvider')]
    public function testLanAndPublicTargetsTuneInDefaultMode(string $url): void
    {
        $this->assertTrue(StreamUrlGuard::isTunable($url));
        $this->assertNull(StreamUrlGuard::refusalReason($url));
        StreamUrlGuard::assertTunable($url);
    }

    public function testHostlessUrlIsRefused(): void
    {
        // "http:///stream.ts" parses as scheme-less garbage in PHP, so it is
        // refused at the scheme gate; either way it can never be tuned.
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Stream URL rejected');

        StreamUrlGuard::assertTunable('http:///stream.ts');
    }

    public function testStrictModeAddsResolvedAddressDenylist(): void
    {
        // DNS rebinding shape: a PUBLIC hostname resolving to the metadata IP.
        // Default mode cannot see this (no resolution); strict mode must refuse.
        SsrfGuard::setResolver(static fn (string $host): array => $host === 'rebind.example'
            ? ['169.254.169.254']
            : ['93.184.216.34']);

        $this->assertTrue(StreamUrlGuard::isTunable('http://rebind.example/x.m3u8'));
        $this->assertFalse(StreamUrlGuard::isTunable('http://rebind.example/x.m3u8', strict: true));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('strict policy');

        StreamUrlGuard::assertTunable('http://rebind.example/x.m3u8', strict: true);
    }

    public function testStrictModeStillAllowsGenuinelyPublicHosts(): void
    {
        SsrfGuard::setResolver(static fn (string $host): array => ['93.184.216.34']);

        $this->assertTrue(StreamUrlGuard::isTunable('https://iptv.example.com/live', strict: true));
    }

    public function testStrictModeRefusesRfc1918ResolvedHosts(): void
    {
        // The documented consequence of strict mode: LAN names now refuse too.
        SsrfGuard::setResolver(static fn (string $host): array => ['192.168.1.50']);

        $this->assertFalse(StreamUrlGuard::isTunable('http://nas.local/live.ts', strict: true));
    }

    public function testShippedStreamPolicyDefaultIsStrict(): void
    {
        // The product ships strict: M3U content is third-party and rotating,
        // and a public hostname can DNS-rebind to loopback/link-local/
        // metadata between parse and dial — the lenient posture never
        // resolves, so it cannot see the jump. Pin the config default so any
        // future move back to lenient-by-default is a deliberate, reviewed
        // decision (S-server-stream-06). The guard's own two-mode API stays
        // untouched; lenient remains available as an explicit opt-down.
        /** @var array<string, mixed> $config */
        $config = require dirname(__DIR__, 5) . '/config/livetv.php';
        /** @var array<string, mixed> $iptv */
        $iptv = $config['iptv'];

        $this->assertTrue($iptv['strict_stream_policy']);
    }

    // ---- S-server-stream-07: per-hop redirect re-jail ----

    public static function finalResponseHeadersProvider(): array
    {
        return [
            'plain 200' => [['HTTP/1.1 200 OK', 'Content-Type: text/plain']],
            '200 with stray Location' => [['HTTP/1.1 200 OK', 'Location: http://elsewhere.example/x']],
            '304 not modified' => [['HTTP/1.1 304 Not Modified', 'Location: /x']],
            '3xx without Location' => [['HTTP/1.1 302 Found']],
            '1xx prelude then 200' => [
                ['HTTP/1.1 100 Continue', 'HTTP/1.1 200 OK', 'Location: /late'],
            ],
            'empty Location header' => [['HTTP/1.1 302 Found', 'Location: ']],
        ];
    }

    #[DataProvider('finalResponseHeadersProvider')]
    public function testFinalResponsesHaveNoFollowableHop(array $headers): void
    {
        $this->assertNull(StreamUrlGuard::redirectLocationFromResponse($headers));
    }

    public function testResponseStatusReadsTheFinalStatusLine(): void
    {
        // The regression this pins: ignore_errors fetches of 4xx/5xx carry
        // the status ONLY in wrapper_data — $meta['http'] stays unset — so
        // the jail's error surfacing must parse the header itself.
        $this->assertSame(404, StreamUrlGuard::responseStatus(['HTTP/1.1 404 Not Found']));
        $this->assertSame(200, StreamUrlGuard::responseStatus(['HTTP/1.1 100 Continue', 'HTTP/1.1 200 OK']));
        $this->assertSame(302, StreamUrlGuard::responseStatus(['HTTP/1.0 302 Found', 'Location: /x']));
        $this->assertSame(0, StreamUrlGuard::responseStatus(['Content-Type: text/plain']));
        $this->assertSame(0, StreamUrlGuard::responseStatus([]));
    }

    public function testRedirectLocationExtractedForRedirectStatuses(): void
    {
        $this->assertSame(
            '/moved.xml',
            StreamUrlGuard::redirectLocationFromResponse(['HTTP/1.1 302 Found', 'Location: /moved.xml'])
        );
        $this->assertSame(
            'http://cdn.example/x.m3u8',
            StreamUrlGuard::redirectLocationFromResponse([
                'HTTP/1.0 301 Moved Permanently',
                'LOCATION: http://cdn.example/x.m3u8',
            ])
        );
        $this->assertSame(
            '../up.m3u8',
            StreamUrlGuard::redirectLocationFromResponse(['HTTP/1.1 307 Temporary Redirect', 'Location: ../up.m3u8'])
        );
        // A stale Location before the final status line must not be followed.
        $this->assertNull(StreamUrlGuard::redirectLocationFromResponse([
            'HTTP/1.1 302 Found',
            'Location: http://discarded.example/x',
            'HTTP/1.1 200 OK',
        ]));
    }

    public function testRedirectTargetRefusesFileSchemeHop(): void
    {
        // The entry URL is jail-clean; its 302 points at /etc/passwd.
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Redirect hop rejected');

        StreamUrlGuard::assertRedirectTarget('http://epg.example.com/guide.xml', 'file:///etc/passwd');
    }

    public function testRedirectTargetRefusesDeniedLiteralHostHop(): void
    {
        foreach (
            [
                'http://169.254.169.254/latest/meta-data/epg.xml',
                'http://127.0.0.1:9999/admin',
                'http://[::ffff:127.0.0.1]:8080/x',
                'http://0.0.0.0:8080/x',
            ] as $hop
        ) {
            try {
                StreamUrlGuard::assertRedirectTarget('http://epg.example.com/guide.xml', $hop);
                $this->fail("Hop to {$hop} must be refused.");
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('Redirect hop rejected', $e->getMessage());
            }
        }
    }

    public static function malformedLocationProvider(): array
    {
        return [
            'empty' => [''],
            'whitespace only' => ['   '],
            'header injection' => ["/x\r\nInjected: 1"],
            'embedded NUL' => ["http://a.example/\x00x"],
            'tab-only' => ["\t"],
        ];
    }

    #[DataProvider('malformedLocationProvider')]
    public function testRedirectTargetRefusesUnusableLocation(string $hop): void
    {
        try {
            StreamUrlGuard::assertRedirectTarget('http://epg.example.com/guide.xml', $hop);
            $this->fail("Location \"{$hop}\" must be refused.");
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString(
                'Location header is empty or carries control characters',
                $e->getMessage()
            );
        }
    }

    public function testRelativeHopsResolveAgainstTheRedirectingUrl(): void
    {
        // path-absolute keeps origin + port
        $this->assertSame(
            'http://epg.example.com:8080/moved.xml',
            StreamUrlGuard::assertRedirectTarget('http://epg.example.com:8080/guide/old.xml', '/moved.xml')
        );
        // relative against the base directory
        $this->assertSame(
            'http://epg.example.com/guide/new.xml',
            StreamUrlGuard::assertRedirectTarget('http://epg.example.com/guide/old.xml', 'new.xml')
        );
        // dot segments collapse, clamped at the root
        $this->assertSame(
            'http://epg.example.com/etc/passwd.xml',
            StreamUrlGuard::assertRedirectTarget('http://epg.example.com/backup/guide/', '../../etc/passwd.xml')
        );
        // scheme-relative inherits the base scheme
        $this->assertSame(
            'https://cdn.example.net/guide.xml',
            StreamUrlGuard::assertRedirectTarget('https://epg.example.com/guide.xml', '//cdn.example.net/guide.xml')
        );
        // query-only reference keeps the base path, swaps the query
        $this->assertSame(
            'http://epg.example.com/guide.xml?rev=2',
            StreamUrlGuard::assertRedirectTarget('http://epg.example.com/guide.xml?rev=1', '?rev=2')
        );
        // a fragment is a player directive, never part of the dial
        $this->assertSame(
            'http://epg.example.com/guide.xml',
            StreamUrlGuard::assertRedirectTarget('http://epg.example.com/old.xml', 'guide.xml#frag')
        );
        // absolute target passes through untouched
        $this->assertSame(
            'http://other.example/a',
            StreamUrlGuard::assertRedirectTarget('http://epg.example.com/guide.xml', 'http://other.example/a')
        );
        // a LAN hop stays legal in the lenient posture (documented opt-down)
        $this->assertSame(
            'http://192.168.1.50:8000/live.m3u8',
            StreamUrlGuard::assertRedirectTarget('http://epg.example.com/p.m3u8', 'http://192.168.1.50:8000/live.m3u8')
        );
    }

    public function testRedirectHopInheritsStrictPosture(): void
    {
        // DNS-rebinding shape AT THE HOP: a public redirect target that
        // resolves to loopback. Lenient cannot see it; strict must refuse.
        SsrfGuard::setResolver(static fn (string $host): array => $host === 'cdn.example'
            ? ['127.0.0.1']
            : ['93.184.216.34']);

        $this->assertSame(
            'http://cdn.example/epg.xml',
            StreamUrlGuard::assertRedirectTarget('http://epg.example.com/guide.xml', 'http://cdn.example/epg.xml')
        );

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('strict policy');

        StreamUrlGuard::assertRedirectTarget(
            'http://epg.example.com/guide.xml',
            'http://cdn.example/epg.xml',
            strict: true
        );
    }

    public function testRedirectTargetRefusesUnparseableLocation(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('not a parseable URL');

        // PHP's lenient parse_url still accepts 'http://bad host/x' (host
        // with a space) but rejects an invalid port — that is the shape the
        // guard must refuse before any join logic runs.
        StreamUrlGuard::assertRedirectTarget('http://epg.example.com/guide.xml', 'http://a.example:notaport/x');
    }
}
