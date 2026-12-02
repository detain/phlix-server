<?php

namespace Phlix\Tests\Unit\Server\Http;

use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\TestCase;
use Phlix\Server\Http\Response;

/**
 * Unit tests for Response class.
 */
class ResponseTest extends TestCase
{
    public function testCanCreateJsonResponse(): void
    {
        $response = (new Response())->json(['key' => 'value']);

        $this->assertEquals(200, $response->statusCode);
        $this->assertEquals('application/json', $response->headers['Content-Type']);
        $this->assertStringContainsString('"key"', $response->body);
    }

    /**
     * Deferred-item #2 (fedev minor m2): the API's JSON surface is per-user
     * dynamic data and shipped NO Cache-Control at all, so browsers and
     * intermediaries retained it by date heuristics. json() now seeds
     * `no-store` by default, the same seed-don't-overwrite pattern html()
     * uses for its `no-cache`.
     */
    public function testJsonSeedsNoStoreCacheControlByDefault(): void
    {
        $response = (new Response())->json(['key' => 'value']);

        $this->assertSame('no-store', $response->headers['Cache-Control']);
    }

    /**
     * error() is json() under the envelope, so every canonical error reply
     * inherits the no-store seed (the 404/401/503 bodies the review cited as
     * heuristic-cacheable are all json() shapes).
     */
    public function testCanonicalErrorInheritsTheNoStoreSeed(): void
    {
        $response = (new Response())->error(401, 'auth.required', 'Authentication required');

        $this->assertSame('no-store', $response->headers['Cache-Control']);
    }

    /**
     * The seed must not steamroller a deliberate caller policy — neither a
     * header set BEFORE json() (DLNA/CDS sites) nor one set AFTER it (artwork
     * rails shipping public max-age). Last intentional write wins; the seed
     * only fills the hole. The BEFORE recognition is case-insensitive per the
     * L-7 guard doctrine (RFC 9110 §4.2): a lowercase 'cache-control' from a
     * caller must SUPPRESS the seed, not sit beside it as a duplicate.
     */
    public function testCallerSuppliedCacheControlWinsInBothDirections(): void
    {
        $before = (new Response())
            ->header('Cache-Control', 'no-cache, must-revalidate')
            ->json(['key' => 'value']);
        $this->assertSame('no-cache, must-revalidate', $before->headers['Cache-Control']);

        $lowercaseBefore = (new Response())
            ->header('cache-control', 'public, max-age=31536000, immutable')
            ->json(['key' => 'value']);
        $this->assertSame(
            ['cache-control'],
            array_values(array_filter(
                array_keys($lowercaseBefore->headers),
                static fn (string $key): bool => strcasecmp($key, 'Cache-Control') === 0
            )),
            'L-7: a lowercase caller-set Cache-Control must suppress the seed, '
            . 'never coexist beside it as a contradictory duplicate'
        );
        $this->assertSame(
            'public, max-age=31536000, immutable',
            $lowercaseBefore->headers['cache-control']
        );

        $after = (new Response())
            ->json(['key' => 'value'])
            ->header('Cache-Control', 'public, max-age=86400');
        $this->assertSame('public, max-age=86400', $after->headers['Cache-Control']);
    }

    public function testCanChainMethods(): void
    {
        $response = (new Response())
            ->status(201)
            ->header('X-Custom', 'value')
            ->json(['created' => true]);

        $this->assertEquals(201, $response->statusCode);
        $this->assertEquals('value', $response->headers['X-Custom']);
    }

    public function testCanCreateHtmlResponse(): void
    {
        $response = (new Response())->html('<h1>Hello</h1>');

        $this->assertEquals('text/html; charset=utf-8', $response->headers['Content-Type']);
    }

    /**
     * SH-013 (review server__fedev #3): json() honours the L-7 doctrine
     * (RFC 9110 §4.2 — header field names are case-insensitive) through the
     * case-insensitive hasHeader() dig, but html() used a case-SENSITIVE
     * isset() dig. A caller that pre-set a lowercase 'cache-control' got the
     * 'no-cache' seed emitted BESIDE its own value — duplicate
     * Cache-Control headers with conflicting directives on the wire.
     */
    public function testHtmlSeedsNoCacheOnlyWhenNoCaseVariantIsPreSet(): void
    {
        $default = (new Response())->html('<p>hi</p>');
        $this->assertSame('no-cache', $default->headers['Cache-Control']);

        $canonical = (new Response())
            ->header('Cache-Control', 'public, max-age=60')
            ->html('<p>hi</p>');
        $cacheKeys = array_values(array_filter(
            array_keys($canonical->headers),
            static fn (string $key): bool => strcasecmp($key, 'Cache-Control') === 0
        ));
        $this->assertSame(['Cache-Control'], $cacheKeys);
        $this->assertSame('public, max-age=60', $canonical->headers['Cache-Control']);

        $lowercase = (new Response())
            ->header('cache-control', 'private, max-age=30')
            ->html('<p>hi</p>');
        $lowercaseKeys = array_values(array_filter(
            array_keys($lowercase->headers),
            static fn (string $key): bool => strcasecmp($key, 'Cache-Control') === 0
        ));
        $this->assertSame(
            ['cache-control'],
            $lowercaseKeys,
            'L-7: a lowercase caller-set Cache-Control must suppress the seed, '
            . 'not sit beside a second case-variant of the same header'
        );
        $this->assertSame('private, max-age=30', $lowercase->headers['cache-control']);
    }

    public function testCanRedirect(): void
    {
        $response = (new Response())->redirect('https://example.com', 301);

        $this->assertEquals(301, $response->statusCode);
        $this->assertEquals('https://example.com', $response->headers['Location']);
    }

    public function testNoContentResponse(): void
    {
        $response = (new Response())->noContent();

        $this->assertEquals(204, $response->statusCode);
        $this->assertEquals('', $response->body);
    }

    public function testWithFileRecordsPathOffsetAndLength(): void
    {
        $response = (new Response())->status(206)->withFile('/tmp/seg.ts', 10, 20);

        $this->assertSame('/tmp/seg.ts', $response->filePath);
        $this->assertSame(10, $response->fileOffset);
        $this->assertSame(20, $response->fileLength);
        $this->assertSame(206, $response->statusCode);
        // Streaming a file must not also buffer a body.
        $this->assertSame('', $response->body);
    }

    public function testToWorkermanResponseCarriesFileToWithFile(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'phlix_resp_');
        $this->assertIsString($tmp);
        file_put_contents($tmp, 'ABCDEFGHIJ');

        try {
            $wr = (new Response())
                ->status(206)
                ->header('Content-Type', 'video/mp2t')
                ->withFile($tmp, 2, 4)
                ->toWorkermanResponse();

            // Workerman records the file it will stream on its public `$file`
            // property; a non-null value proves withFile() was invoked (the body is
            // never read into memory here).
            $this->assertNotNull($wr->file);
            $this->assertSame($tmp, $wr->file['file']);
            $this->assertSame(2, $wr->file['offset']);
            $this->assertSame(4, $wr->file['length']);
        } finally {
            unlink($tmp);
        }
    }

    /**
     * CGI/FPM fallback: a partial (Range) file-backed response streams only the
     * requested window and computes the same `Content-Length` / `Accept-Ranges` /
     * `Content-Range` headers (plus a forced 206) that Workerman's event-loop
     * `withFile()` path emits automatically — kept in sync so both entrypoints
     * answer a Range request identically (Reviewer S3 round 1, finding 3).
     *
     * Runs in a separate process because {@see Response::send()} calls
     * `header()` / `http_response_code()`, which must not leak process-global
     * header state into other tests.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSendCgiFallbackEmitsRangeHeadersAndStreamsWindow(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'phlix_resp_');
        $this->assertIsString($tmp);
        file_put_contents($tmp, 'ABCDEFGHIJ');

        try {
            // Caller doesn't set status(206) explicitly here (mirroring what a
            // consumer that forgot to would produce) — finalizeFileHeaders() must
            // still force it, exactly like Workerman's native withFile() does.
            $response = (new Response())
                ->header('Content-Type', 'video/mp2t')
                ->withFile($tmp, 2, 4);

            ob_start();
            $response->send();
            $out = ob_get_clean();

            $this->assertSame('CDEF', $out);
            $this->assertSame(206, $response->statusCode);
            $this->assertSame('4', $response->headers['Content-Length']);
            $this->assertSame('bytes', $response->headers['Accept-Ranges']);
            $this->assertSame('bytes 2-5/10', $response->headers['Content-Range']);
        } finally {
            unlink($tmp);
        }
    }

    /**
     * CGI/FPM fallback: a whole-file (no Range) file-backed response streams the
     * entire file and computes `Content-Length` / `Accept-Ranges` without forcing
     * 206 or emitting `Content-Range` — mirroring Workerman's `withFile()` with a
     * zero offset/length.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSendCgiFallbackEmitsContentLengthForWholeFile(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'phlix_resp_');
        $this->assertIsString($tmp);
        file_put_contents($tmp, 'ABCDEFGHIJ');

        try {
            $response = (new Response())->withFile($tmp);

            ob_start();
            $response->send();
            $out = ob_get_clean();

            $this->assertSame('ABCDEFGHIJ', $out);
            $this->assertSame(200, $response->statusCode);
            $this->assertSame('10', $response->headers['Content-Length']);
            $this->assertSame('bytes', $response->headers['Accept-Ranges']);
            $this->assertArrayNotHasKey('Content-Range', $response->headers);
        } finally {
            unlink($tmp);
        }
    }

    /**
     * CGI/FPM fallback: a file-backed response whose backing file has vanished
     * (e.g. a TOCTOU race between {@see TranscodeFileServer::serveJobFile()}'s
     * `is_file()` check and {@see Response::send()}) degrades gracefully:
     * {@see Response::finalizeFileHeaders()} no-ops (its `!is_file()` guard) so no
     * Content-Length/Content-Range/206 is fabricated for a file that isn't there,
     * and {@see Response::streamFileToOutput()} no-ops (its `fopen()` failure guard)
     * so nothing is streamed — the response completes cleanly with the caller's
     * original status and no body rather than throwing or emitting bogus headers.
     */
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function testSendCgiFallbackWithMissingFileDegradesGracefully(): void
    {
        $tmp = tempnam(sys_get_temp_dir(), 'phlix_resp_');
        $this->assertIsString($tmp);
        // Prime a valid file then delete it, so the Response points at a path the
        // withFile() caller believed existed but that has since disappeared.
        file_put_contents($tmp, 'ABCDEFGHIJ');
        $response = (new Response())->status(206)->withFile($tmp, 2, 4);
        unlink($tmp);

        ob_start();
        $response->send();
        $out = ob_get_clean();

        // finalizeFileHeaders() bailed → no fabricated Content-Length/Content-Range;
        // streamFileToOutput()'s fopen() failed → empty body; the caller's status
        // is left untouched (not forced to 206 for a file that isn't there).
        $this->assertSame('', $out);
        $this->assertSame(206, $response->statusCode);
        $this->assertArrayNotHasKey('Content-Length', $response->headers);
        $this->assertArrayNotHasKey('Content-Range', $response->headers);
        $this->assertArrayNotHasKey('Accept-Ranges', $response->headers);
    }

    // ------------------------------------------------------------------
    // S-http-07 — header() CRLF boundary law (finding phlix-server-http-010)
    //
    // send()/toString() interpolate "Name: value\r\n" verbatim onto the wire,
    // so CR, LF, or NUL in caller-supplied name or value is a response-
    // splitting primitive (the classic "\r\nX-Injected: 1" smuggles a second
    // header — or, with a blank line, a whole body — into the reply). The law
    // is FAIL-LOUD: an InvalidArgumentException naming the offending header.
    // Silent strip-repair was rejected: a repaired header still emits a line
    // the caller never meant, and half-spared injection is the worst outcome.
    // ------------------------------------------------------------------

    public function test_header_rejects_value_containing_crlf_injection_sequence(): void
    {
        try {
            (new Response())->header('X-Test-Header', "safe\r\nX-Injected: 1");
            $this->fail('Response::header() accepted a value containing a CRLF injection sequence');
        } catch (\InvalidArgumentException $e) {
            // The boundary law's whole point is that the fault reaches the
            // developer as text — but the exception message itself must not
            // smuggle the raw control bytes onward into whatever log prints it.
            $this->assertStringContainsString('X-Test-Header', $e->getMessage());
            $this->assertStringNotContainsString("\r", $e->getMessage());
            $this->assertStringNotContainsString("\n", $e->getMessage());
        }
    }

    public function test_header_rejects_value_containing_lone_line_feed(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new Response())->header('X-Test-Header', "value\nwith-lone-LF");
    }

    public function test_header_rejects_value_containing_nul_byte(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new Response())->header('X-Test-Header', "value\x00with-NUL");
    }

    public function test_header_rejects_name_containing_crlf(): void
    {
        try {
            (new Response())->header("X-Bad\r\nName", 'value');
            $this->fail('Response::header() accepted a name containing a CRLF sequence');
        } catch (\InvalidArgumentException $e) {
            // Same message-hygiene law for the name side: the guilty name is
            // quoted escaped, never raw (addcslashes output is expected).
            $this->assertStringNotContainsString("\r", $e->getMessage());
            $this->assertStringNotContainsString("\n", $e->getMessage());
        }
    }

    /**
     * The guard must be narrow: ordinary legal header text (spaces, colons,
     * semicolons, commas, '=', long tokens) still passes. An over-broad
     * sanitizer that reddened legitimate values would be its own defect.
     */
    public function test_header_accepts_legal_values(): void
    {
        $response = (new Response())
            ->header('Content-Type', 'text/html; charset=utf-8')
            ->header('Cache-Control', 'public, max-age=31536000, immutable')
            ->header('Location', 'https://example.com/a/b?c=d&e=f#g');

        $this->assertSame('text/html; charset=utf-8', $response->headers['Content-Type']);
        $this->assertSame('public, max-age=31536000, immutable', $response->headers['Cache-Control']);
        $this->assertSame('https://example.com/a/b?c=d&e=f#g', $response->headers['Location']);
    }

    /**
     * withHeaders() is the second public write seam into $headers; routing it
     * through header() keeps the boundary law universal (a guard with a
     * bypass door is documentation, not enforcement).
     */
    public function test_with_headers_routes_through_the_header_guard(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new Response())->withHeaders(['X-Test-Header' => "ok\r\nX-Injected: 1"]);
    }

    /**
     * redirect() is a third public write seam into $headers (it writes
     * Location). Routing it through header() keeps the boundary law
     * universal rather than leaving a bypass door that contradicts the
     * law the withHeaders()/header() pins establish.
     */
    public function test_redirect_refuses_location_containing_crlf_injection(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new Response())->redirect("http://x\r\nInjected: 1");
    }

    public function test_redirect_writes_location_through_the_header_guard(): void
    {
        $response = (new Response())->redirect('https://example.com/new-location', 301);

        $this->assertSame(301, $response->statusCode);
        $this->assertSame('https://example.com/new-location', $response->headers['Location']);
    }

    // ------------------------------------------------------------------
    // S-http-07 — compact-by-default JSON wire shape (finding
    // phlix-server-http-033): json() dropped its unconditional
    // JSON_PRETTY_PRINT. Production bytes are compact on both hosts,
    // harmonizing with the hub; pretty output survives only as an opt-in
    // debug knob (PHLIX_JSON_PRETTY, EnvConfig bool grammar) so
    // curl-and-eye debugging keeps its affordance.
    // ------------------------------------------------------------------

    public function test_json_body_is_compact_by_default(): void
    {
        $response = (new Response())->json([
            'key' => 'value',
            'nested' => ['a' => 1, 'b' => true],
        ]);

        $this->assertSame('{"key":"value","nested":{"a":1,"b":true}}', $response->body);
        $this->assertStringNotContainsString("\n", $response->body);
    }

    /**
     * JSON_UNESCAPED_SLASHES carries over unchanged: URLs are the bulk of
     * this API's payloads and \/ noise would itself be a wire move.
     */
    public function test_json_body_keeps_unescaped_slashes(): void
    {
        $response = (new Response())->json(['url' => 'https://example.com/a/b']);

        $this->assertSame('{"url":"https://example.com/a/b"}', $response->body);
    }

    public function test_json_body_pretty_prints_only_under_the_debug_knob(): void
    {
        $previous = getenv('PHLIX_JSON_PRETTY');

        try {
            putenv('PHLIX_JSON_PRETTY=1');
            $pretty = (new Response())->json(['key' => 'value']);
            $this->assertSame("{\n    \"key\": \"value\"\n}", $pretty->body);

            // Explicit false word answers compact (EnvConfig grammar, not a
            // mere isset() check — "0" must be a deliberate OFF).
            putenv('PHLIX_JSON_PRETTY=0');
            $off = (new Response())->json(['key' => 'value']);
            $this->assertSame('{"key":"value"}', $off->body);
        } finally {
            if ($previous === false) {
                putenv('PHLIX_JSON_PRETTY=');
            } else {
                putenv('PHLIX_JSON_PRETTY=' . $previous);
            }
        }
    }
}
