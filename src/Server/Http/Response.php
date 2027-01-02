<?php

/**
 * Phlix media server component: Http.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Server\Http;

use Phlix\Common\Env\EnvConfig;
use Phlix\Server\Workerman\BodylessResponse;
use Workerman\Protocols\Http\Response as WorkermanResponse;

/**
 * Represents an HTTP response in the Phlix Media Server.
 *
 * This class provides a fluent interface for building HTTP responses
 * with various content types, status codes, and headers.
 *
 * @author Phlix Media Server Team
 * @version 1.0.0
 * @description HTTP Response class with fluent builder pattern for content types.
 * @see Request For request representation
 *
 * @property int $statusCode The HTTP status code (200, 404, 500, etc.)
 * @property array<string, string> $headers Response headers as key-value pairs
 * @property string $body The response body content
 * @property string $version HTTP protocol version
 */
class Response
{
    /** @var int The HTTP status code (200, 404, 500, etc.) */
    public int $statusCode = 200;

    /** @var array<string, string> Response headers as key-value pairs */
    public array $headers = [];

    /**
     * @var list<array{
     *     name: string,
     *     value: string,
     *     maxAge: int|null,
     *     path: string,
     *     domain: string,
     *     secure: bool,
     *     httpOnly: bool,
     *     sameSite: string,
     * }>
     */
    public array $cookies = [];

    /** @var string The response body content */
    public string $body = '';

    /**
     * @var string|null Absolute path of a file to stream to the client instead of
     * buffering its bytes into {@see $body}. Null means the body is used. Set via
     * {@see withFile()}; consumed by {@see toWorkermanResponse()} (event-loop file
     * streaming) and, as a CGI fallback, by {@see send()}.
     */
    public ?string $filePath = null;

    /** @var bool If true, suppress body output for HEAD requests (RFC 7231). */
    public bool $headOnly = false;

    /** @var int Byte offset into {@see $filePath} to start streaming from (0 = start). */
    public int $fileOffset = 0;

    /** @var int Number of bytes of {@see $filePath} to stream (0 = to EOF). */
    public int $fileLength = 0;

    /** @var string HTTP protocol version */
    public string $version = '1.1';

    /**
     * Sets the HTTP status code.
     *
     * @param int $code The HTTP status code
     * @return self For method chaining
     *
     * @example
     * ```php
     * (new Response())->status(404)->json(['error' => 'Not found']);
     * ```
     */
    public function status(int $code): self
    {
        $this->statusCode = $code;
        return $this;
    }

    /**
     * Adds a response header.
     *
     * Boundary law (finding phlix-server-http-010, S-http-07): neither the
     * name nor the value may contain CR, LF, or NUL. Both are interpolated
     * verbatim into the wire by send()/toString() as "Name: value\r\n", so
     * any of those three bytes in caller data is a response-splitting /
     * header-injection primitive. Violations fail loud with an
     * InvalidArgumentException naming the offending header — silent
     * strip-repair would still emit a line the caller never meant.
     *
     * @param string $name The header name
     * @param string $value The header value
     * @return self For method chaining
     *
     * @throws \InvalidArgumentException If name or value carries CR, LF, or NUL
     *
     * @example
     * ```php
     * (new Response())->header('X-Custom-Header', 'value')->json(['ok' => true]);
     * ```
     */
    public function header(string $name, string $value): self
    {
        if (preg_match('/[\r\n\x00]/', $name) === 1) {
            throw new \InvalidArgumentException(sprintf(
                'Response::header(): header name "%s" contains a CR, LF, or NUL byte; '
                . 'refusing a header that could split the response',
                self::visible($name)
            ));
        }

        if (preg_match('/[\r\n\x00]/', $value) === 1) {
            throw new \InvalidArgumentException(sprintf(
                'Response::header(): value for header "%s" contains a CR, LF, or NUL byte; '
                . 'refusing a header that could split the response',
                self::visible($name)
            ));
        }

        $this->headers[$name] = $value;
        return $this;
    }

    /**
     * Render control bytes as escapes so a guilty name/value is safe to
     * quote inside the very error that names it — the fault text must not
     * carry the injection onward into whichever log prints it.
     */
    private static function visible(string $text): string
    {
        return addcslashes($text, "\r\n\x00");
    }

    /**
     * True when any stored header key matches $name case-insensitively.
     *
     * HTTP field names are case-insensitive (RFC 9110 §4.2), so every
     * seed-don't-overwrite guard in this class must scan, not key-dig —
     * the L-7 doctrine established by SecurityHeaders::decorate() and
     * Response::asHeadReply().
     */
    private function hasHeader(string $name): bool
    {
        foreach (array_keys($this->headers) as $key) {
            if (strcasecmp($key, $name) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Creates a JSON response.
     *
     * Automatically sets Content-Type to application/json, seeds
     * `Cache-Control: no-store` for the staleness-safe default (see below),
     * and encodes the data COMPACT by default (finding phlix-server-http-033,
     * S-http-07). The old unconditional JSON_PRETTY_PRINT padded every API
     * body ~2x and was the corpus's named "intentional, NOT harmonized"
     * whitespace divergence from the hub; that divergence is now closed in
     * the hub's direction. Pretty output survives as an opt-in debug knob —
     * `PHLIX_JSON_PRETTY` (EnvConfig bool grammar: 1/true/yes/on) — so
     * curl-and-eye debugging keeps its affordance without the production
     * bytes paying for it. No `; charset=utf-8` either way (INFO-SERVER-19).
     *
     * The Content-Type deliberately carries no `; charset=utf-8` parameter
     * (INFO-SERVER-19). RFC 8259 fixes JSON text encoding to UTF-8 and
     * forbids redefining it via charset, so the parameter is inert here; the
     * two raw hand-built early-exit envelopes that bypass this class (the
     * CSRF 403 and the router 500 API fallback in Workerman/HttpHandler)
     * spell it out per their decoration law. Both forms are equivalent to
     * every conforming client — this server itself treats them identically
     * when it strips Content-Type parameters — so the asymmetry is cosmetic
     * by decision, not a wire inconsistency to "fix".
     *
     * @param array<string, mixed> $data The data to encode as JSON
     * @param int|null $statusCode Optional HTTP status code override
     * @return self For method chaining
     *
     * @throws \JsonException If JSON encoding fails
     *
     * @example
     * ```php
     * (new Response())->json(['user' => ['id' => 1, 'name' => 'John']]);
     * ```
     */
    public function json(array $data, ?int $statusCode = null): self
    {
        if ($statusCode !== null) {
            $this->statusCode = $statusCode;
        }
        $this->headers['Content-Type'] = 'application/json';
        // Per-user dynamic JSON must not be retained by any cache: with no
        // explicit Cache-Control, browsers and intermediaries apply date-based
        // heuristics to API GETs (settings, continue-watching, transcode
        // status), so one viewer's body can survive logout/profile switches and
        // status polling re-serves stale answers. Callers that need a
        // different policy (immutable artwork rails, DLNA no-cache) set their
        // own Cache-Control and win — this only seeds the default, exactly
        // like html() seeds no-cache. ETag/304 revalidation is a separate
        // performance note, deliberately not mixed into this correctness fix.
        // The recognition is case-insensitive per the L-7 guard doctrine
        // (HTTP field names are case-insensitive, RFC 9110 §4.2; mirrors
        // SecurityHeaders::decorate() and asHeadReply()): a caller that wrote
        // 'cache-control' in any other case must SUPPRESS this seed, never
        // sit beside it as a contradictory duplicate.
        if (!$this->hasHeader('Cache-Control')) {
            $this->headers['Cache-Control'] = 'no-store';
        }
        // Compact by default (S-http-07): the flags are built here, once, so
        // every envelope produced through this seam (json/error/errorPlain/
        // rateLimitedBody callers) shares one encoder law. JSON_PRETTY_PRINT
        // is debug-opt-in, never the production wire shape.
        $flags = JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR;
        if (EnvConfig::bool('PHLIX_JSON_PRETTY')) {
            $flags |= JSON_PRETTY_PRINT;
        }
        $this->body = json_encode($data, $flags);
        return $this;
    }

    /**
     * Creates a canonical error response per the OpenAPI `Error` schema.
     *
     * Wire shape: `{ "error": <message>, "code": <registered code>, ...extra }`.
     * The `code` MUST be a member of the @phlix/contracts error-code registry
     * (vendored at tests/Fixtures/Contracts/error-codes.json); the
     * ErrorCodesContractTest scans every call site of this method and reddens on
     * an unregistered literal. The `error` field carries the human-readable
     * message — or, at legacy wire sites whose clients still text-match the old
     * machine token, that token verbatim (doctrine: error-code-first, text stays
     * as debug fallback; see StreamLimitMiddleware for the pattern).
     *
     * @param int $status HTTP status code
     * @param string $code registered dotted (or legacy SCREAMING) error code
     * @param string $message value for the OpenAPI `error` field
     * @param array<string, mixed> $extra additional top-level keys (denial_type, message, …)
     * @return self For method chaining
     *
     * @throws \JsonException If JSON encoding fails
     *
     * @example
     * ```php
     * (new Response())->error(429, 'stream.limit_exceeded', 'Too many concurrent streams');
     * ```
     */
    public function error(int $status, string $code, string $message, array $extra = []): self
    {
        return $this->json(['error' => $message, 'code' => $code] + $extra, $status);
    }

    /**
     * Renders the legacy HALF-envelope: `{ "error": <message>, ...extra }` with
     * NO `code` key — byte-identical to the hand-rolled
     * `(new Response())->status(N)->json(['error' => ...])` chains it replaces.
     *
     * This is the single-site rendering seam for batch-1 adoption (E-10/A-05):
     * these wire shapes predate the error-code registry and their clients
     * text-match the bare `error` field, so promoting them to `{error, code}`
     * would be a wire change — deliberately NOT this wave (owner-gated future
     * normalization). Adoption is mechanical: the call site writes the same
     * message and status, the bytes on the wire do not move. The census guard
     * (InlineErrorEnvelopeAdoptionTest) pins this method's output against
     * legacy bytes captured at the pristine base commit.
     *
     * Unlike {@see error()} this method carries no code parameter, so the
     * ErrorCodesContractTest emitter scan never sees it — there is nothing to
     * register. Additive `$extra` follows the same left-biased union law as
     * {@see error()} (the {error, message} chapter sites ride this seam).
     *
     * @param int $status HTTP status code
     * @param string $message value for the `error` field
     * @param array<string, mixed> $extra additional top-level keys (message, …)
     * @return self For method chaining
     *
     * @throws \JsonException If JSON encoding fails
     *
     * @example
     * ```php
     * (new Response())->errorPlain(404, 'Library not found');
     * ```
     */
    public function errorPlain(int $status, string $message, array $extra = []): self
    {
        return $this->json(['error' => $message] + $extra, $status);
    }

    /**
     * The canonical `{error, code}` body for a tripped limiter (W4 PREP /
     * finding A-04, M-16 SSOT): the server's only hand-rolled copy lived in
     * `Application::rateLimitResponse()`; the seam now owns the vocabulary so
     * S1 adoption of the shared Envelope is mechanical.
     *
     * @return array{error: string, code: string}
     */
    private static function rateLimitedBody(): array
    {
        return ['error' => 'Too Many Requests', 'code' => 'rate_limited'];
    }

    /**
     * The single Retry-After formatter (A-04): the limiter layers already
     * clamp non-negative, so the header is the decimal seconds verbatim.
     */
    private static function retryAfterHeader(int $retryAfterSeconds): string
    {
        return (string) $retryAfterSeconds;
    }

    /**
     * Build the canonical HTTP 429 `rate_limited` envelope.
     *
     * Byte-identical to the hand-rolled shape it replaces (verified by
     * `EnvelopeWireCorpusTest` before and after adoption): `Retry-After` is
     * written BEFORE `json()`, so the header order on the wire is
     * Retry-After, Content-Type, Cache-Control. `$extra` merges additively
     * after `error`/`code` (left-biased union, same law as {@see error()}).
     *
     * @param int                  $retryAfterSeconds seconds until the window resets (never negative)
     * @param array<string, mixed> $extra             additive top-level body keys
     */
    public static function rateLimited(int $retryAfterSeconds, array $extra = []): self
    {
        $response = (new self())
            ->status(429)
            ->header('Retry-After', self::retryAfterHeader($retryAfterSeconds));

        return $response->json(self::rateLimitedBody() + $extra);
    }

    /**
     * Creates an HTML response.
     *
     * @param string $html The HTML content
     * @param int|null $statusCode Optional HTTP status code override
     * @return self For method chaining
     *
     * @example
     * ```php
     * (new Response())->html('<h1>Hello World</h1>');
     * ```
     */
    public function html(string $html, ?int $statusCode = null): self
    {
        if ($statusCode !== null) {
            $this->statusCode = $statusCode;
        }
        $this->headers['Content-Type'] = 'text/html; charset=utf-8';
        // Dynamic HTML (the SPA shell in particular) must revalidate on every
        // load: without a Cache-Control header browsers cache it heuristically
        // and keep referencing old hashed asset chunks after a deploy (stale UI
        // until a hard refresh). Hashed assets themselves stay immutable-cached
        // (see HttpHandler). L-7 doctrine (SH-013, RFC 9110 §4.2): header names
        // are case-insensitive, so the pre-set dig is the same case-insensitive
        // hasHeader() json() uses — a caller that pre-set Cache-Control in ANY
        // case suppresses the seed and wins; this only seeds the default.
        if (!$this->hasHeader('Cache-Control')) {
            $this->headers['Cache-Control'] = 'no-cache';
        }
        $this->body = $html;
        return $this;
    }

    /**
     * Creates a plain text response.
     *
     * @param string $text The text content
     * @param int|null $statusCode Optional HTTP status code override
     * @return self For method chaining
     *
     * @example
     * ```php
     * (new Response())->text('Hello, World!');
     * ```
     */
    public function text(string $text, ?int $statusCode = null): self
    {
        if ($statusCode !== null) {
            $this->statusCode = $statusCode;
        }
        $this->headers['Content-Type'] = 'text/plain; charset=utf-8';
        $this->body = $text;
        return $this;
    }

    /**
     * Sets the raw response body content.
     *
     * @param string $content The body content
     * @return self For method chaining
     *
     * @example
     * ```php
     * (new Response())->body('Raw content here');
     * ```
     */
    public function body(string $content): self
    {
        $this->body = $content;
        return $this;
    }

    /**
     * Creates an XML response.
     *
     * @param string $xml The XML content
     * @param int|null $statusCode Optional HTTP status code override
     * @return self For method chaining
     *
     * @example
     * ```php
     * (new Response())->xml('<root><item>value</item></root>');
     * ```
     */
    public function xml(string $xml, ?int $statusCode = null): self
    {
        if ($statusCode !== null) {
            $this->statusCode = $statusCode;
        }
        $this->headers['Content-Type'] = 'application/xml; charset=utf-8';
        $this->body = $xml;
        return $this;
    }

    /**
     * Stream a file from disk instead of buffering its bytes into {@see $body}.
     *
     * When a file is set, {@see toWorkermanResponse()} hands the path to
     * Workerman's native {@see WorkermanResponse::withFile()} so the file streams
     * through the event loop (chunked for bodies ≥ 2 MB) rather than being read
     * into worker memory — essential for the multi-MB HLS/DASH segments served by a
     * resident-memory worker. Workerman emits `Content-Length`, `Accept-Ranges:
     * bytes`, and `Last-Modified` automatically; passing a non-zero `$offset` /
     * `$length` makes it emit `Content-Range` and a 206 automatically (so a caller
     * building a partial-content reply only needs to set status 206 and pass the
     * range window here).
     *
     * The body is left empty; do not mix {@see body()}/{@see json()} with this.
     *
     * @param string $path   Absolute path to the file to stream.
     * @param int    $offset Byte offset to start from (0 = whole file).
     * @param int    $length Number of bytes to send (0 = to EOF).
     * @return self For method chaining.
     */
    public function withFile(string $path, int $offset = 0, int $length = 0): self
    {
        $this->filePath = $path;
        $this->fileOffset = $offset;
        $this->fileLength = $length;
        return $this;
    }

    /**
     * Queue a Set-Cookie header on this response.
     *
     * The cookie is buffered until {@see send()} / {@see toWorkermanResponse()}
     * runs, so the call chains cleanly with `->json()` / `->html()` /
     * `->redirect()`. Pass `maxAge` in seconds; null omits Max-Age. To
     * delete a cookie, send the same name with an empty value and
     * `maxAge: 0`.
     *
     * @param string $name      Cookie name (RFC 6265).
     * @param string $value     Cookie value; URL-encoded by the encoder
     *                          on output.
     * @param int|null $maxAge  Lifetime in seconds; null = session cookie.
     * @param string $path      Default `/` so it applies site-wide.
     * @param string $domain    Default empty (host-only).
     * @param bool $secure      Send only over HTTPS.
     * @param bool $httpOnly    Block JS access via document.cookie.
     * @param string $sameSite  `Strict`, `Lax`, or `None`. Empty omits.
     *
     * @return self For method chaining.
     */
    public function cookie(
        string $name,
        string $value = '',
        ?int $maxAge = null,
        string $path = '/',
        string $domain = '',
        bool $secure = false,
        bool $httpOnly = true,
        string $sameSite = 'Lax',
    ): self {
        $this->cookies[] = [
            'name' => $name,
            'value' => $value,
            'maxAge' => $maxAge,
            'path' => $path,
            'domain' => $domain,
            'secure' => $secure,
            'httpOnly' => $httpOnly,
            'sameSite' => $sameSite,
        ];
        return $this;
    }

    /**
     * Convenience: clear a cookie by setting it empty with Max-Age=0.
     *
     * @param string $name   Cookie name to clear.
     * @param string $path   Must match the path used when setting it.
     * @param string $domain Must match the domain used when setting it.
     *
     * @return self For method chaining.
     */
    public function clearCookie(string $name, string $path = '/', string $domain = ''): self
    {
        return $this->cookie($name, '', 0, $path, $domain);
    }

    /**
     * Creates a redirect response.
     *
     * `Location` is written through {@see header()}, so a URL carrying CR,
     * LF, or NUL fails loud like at every other public write seam into
     * $headers (S-http-07): byte-identical for every current caller — none
     * of them carries control bytes — and future callers inherit the law.
     *
     * @param string $url The URL to redirect to
     * @param int $statusCode The redirect status code (301, 302, 307, 308)
     * @return self For method chaining
     *
     * @throws \InvalidArgumentException If the URL carries CR, LF, or NUL
     *
     * @example
     * ```php
     * (new Response())->redirect('https://example.com/new-location');
     * ```
     */
    public function redirect(string $url, int $statusCode = 302): self
    {
        $this->statusCode = $statusCode;
        $this->header('Location', $url);
        return $this;
    }

    /**
     * Creates a no-content response.
     *
     * Commonly used for successful DELETE operations.
     *
     * @param int $statusCode The status code (default 204 No Content)
     * @return self For method chaining
     *
     * @example
     * ```php
     * (new Response())->noContent();
     * ```
     */
    public function noContent(int $statusCode = 204): self
    {
        $this->statusCode = $statusCode;
        $this->body = '';
        return $this;
    }

    /**
     * Adds multiple headers at once.
     *
     * Each pair is written through {@see header()}, so the CR/LF/NUL
     * boundary law holds at every public write seam into $headers (S-http-07).
     *
     * @param array<string, string> $headers Associative array of header names to values
     * @return self For method chaining
     *
     * @throws \InvalidArgumentException If any name or value carries CR, LF, or NUL
     *
     * @example
     * ```php
     * (new Response())->withHeaders([
     *     'X-Custom-1' => 'value1',
     *     'X-Custom-2' => 'value2',
     * ])->json(['ok' => true]);
     * ```
     */
    public function withHeaders(array $headers): self
    {
        foreach ($headers as $name => $value) {
            $this->header($name, $value);
        }
        return $this;
    }

    /**
     * Sends the response to the client.
     *
     * Outputs the HTTP status, all headers, and the response body.
     * This method should be called after building the response.
     *
     * @return void
     *
     * @example
     * ```php
     * (new Response())->status(200)->json(['success' => true])->send();
     * ```
     */
    public function send(): void
    {
        // A file-backed response relies on the event-loop path (toWorkermanResponse())
        // to derive Content-Length/Accept-Ranges/Content-Range automatically; the CGI
        // fallback has no such runtime, so compute and set the same headers (and force
        // 206 for a partial window) here BEFORE the status/header lines are emitted —
        // keeping both entrypoints' wire behaviour identical.
        if ($this->filePath !== null) {
            $this->finalizeFileHeaders();
        }

        // Set status code header
        http_response_code($this->statusCode);

        // Send headers
        foreach ($this->headers as $name => $value) {
            header("$name: $value");
        }

        // Send queued cookies. setcookie() emits one Set-Cookie header
        // per call; PHP itself handles URL-encoding the value.
        foreach ($this->cookies as $cookie) {
            /** @var array{expires?: int, path?: string, domain?: string, secure?: bool, httponly?: bool, samesite?: 'Lax'|'Strict'|'None'} $options */
            $options = [
                'path'     => $cookie['path'],
                'domain'   => $cookie['domain'],
                'secure'   => $cookie['secure'],
                'httponly' => $cookie['httpOnly'],
            ];
            if ($cookie['maxAge'] !== null) {
                $options['expires'] = $cookie['maxAge'] === 0 ? 0 : time() + $cookie['maxAge'];
            }
            // setcookie()'s `samesite` only accepts the canonical
            // values; normalise here so PHPStan accepts the union and
            // we don't pass through whatever string the caller stored.
            $sameSite = $cookie['sameSite'];
            if ($sameSite === 'Lax' || $sameSite === 'Strict' || $sameSite === 'None') {
                $options['samesite'] = $sameSite;
            }
            setcookie($cookie['name'], $cookie['value'], $options);
        }

        // Send body — stream a file-backed response in bounded chunks, otherwise
        // emit the buffered body.
        if ($this->filePath !== null) {
            if ($this->headOnly) {
                return;
            }
            $this->streamFileToOutput();
            return;
        }
        if ($this->headOnly) {
            return;
        }
        echo $this->body;
    }

    /**
     * Turn this response into a conformant `HEAD` reply: no body on the wire, but
     * still declaring the `Content-Length` the equivalent `GET` would have carried.
     *
     * RFC 9110 §9.3.2 says a `HEAD` response is identical to the `GET` one **minus
     * the content**: the header section — `Content-Length` included — must describe
     * what a `GET` *would* have returned. Setting {@see $headOnly} alone gets only
     * half of that. It suppresses the body on both entrypoints
     * ({@see toWorkermanResponse()} and {@see send()}), but with no explicit
     * `Content-Length` in {@see $headers} the encoder then derives one from the
     * *suppressed* body and the client is told `Content-Length: 0` — conformant in
     * framing, wrong in fact. So the length is pinned here, BEFORE the body is
     * dropped:
     *
     *  - a file-backed response ({@see withFile()}) gets the same
     *    `Content-Length` / `Accept-Ranges` / `Content-Range` (+206) that
     *    {@see finalizeFileHeaders()} derives for the `GET`, which is byte-for-byte
     *    what Workerman's own `withFile()` encode emits;
     *  - a buffered response gets `strlen($body)` — the body it is about to stop
     *    sending.
     *
     * A `Content-Length` the caller already set is authoritative and never
     * overwritten: it is the one the handler measured (a byte window, a gzipped
     * body — {@see \Phlix\Server\Workerman\HttpHandler::compressResponse()} refreshes
     * it — or a DLNA `HEAD` probe), and recomputing it from a body that may already
     * have been replaced would be the regression, not the fix. For the same reason
     * this must run AFTER any body-rewriting decoration.
     *
     * Idempotent: calling it twice is the same as calling it once.
     *
     * Once the length is present, {@see toWorkermanResponse()} renders through
     * {@see BodylessResponse}, so exactly ONE `Content-Length` reaches the wire
     * rather than the caller's followed by Workerman's contradictory
     * `Content-Length: 0` (invalid per RFC 9110 §8.6).
     *
     * @return self For method chaining.
     */
    public function asHeadReply(): self
    {
        $this->headOnly = true;

        foreach (array_keys($this->headers) as $name) {
            if (strcasecmp($name, 'Content-Length') === 0) {
                return $this;
            }
        }

        if ($this->filePath !== null) {
            $this->finalizeFileHeaders();
            return $this;
        }

        $this->headers['Content-Length'] = (string) strlen($this->body);

        return $this;
    }

    /**
     * Computes and sets the `Content-Length` / `Accept-Ranges` / `Content-Range`
     * headers (and forces status 206) for a file-backed response in the CGI/FPM
     * fallback ({@see send()}), mirroring exactly what Workerman's native
     * `withFile()` emits automatically for the event-loop path (see
     * `vendor/workerman/workerman/src/Protocols/Http.php::encode()` and
     * {@see toWorkermanResponse()}) — kept in sync so both entrypoints answer a
     * Range request identically instead of the CGI path silently omitting these
     * headers.
     */
    private function finalizeFileHeaders(): void
    {
        $path = $this->filePath;
        if ($path === null || !is_file($path)) {
            return;
        }

        // phlix-server-http-035 (S-http-027): the (int) cast turned a failed stat
        // into 0, and `Content-Length: 0` (plus a Content-Range built from that 0)
        // over bytes that cannot be counted is a fabrication. is_file() above can
        // answer from PHP's per-process stat cache while the inode is already
        // gone, so measure past the cache — the FileBodySender::send() discipline,
        // with @ silencing the warning for exactly that vanished file — and set no
        // header block at all when the size cannot be measured. send() then falls
        // back to its no-length path instead of lying; the 500 this arm could
        // shout is finding phlix-server-http-034, owned by S-http-026.
        clearstatcache(true, $path);
        $fileSize = @filesize($path);
        if ($fileSize === false) {
            return;
        }

        $bodyLen = $this->fileLength > 0 ? $this->fileLength : $fileSize - $this->fileOffset;

        $this->headers['Content-Length'] = (string) $bodyLen;
        $this->headers['Accept-Ranges'] = 'bytes';

        if ($this->fileOffset > 0 || $this->fileLength > 0) {
            $offsetEnd = $this->fileOffset + $bodyLen - 1;
            $this->headers['Content-Range'] = "bytes {$this->fileOffset}-{$offsetEnd}/{$fileSize}";
            $this->statusCode = 206;
        }
    }

    /**
     * Collapse a file-backed ({@see withFile()}) response into a fully-buffered one
     * whose {@see $statusCode}, {@see $headers} and {@see $body} equal EXACTLY what
     * the deferred emit paths put on the wire: {@see finalizeFileHeaders()} derives
     * `Content-Length` / `Accept-Ranges` / `Content-Range` (and forces 206 for a byte
     * window) identically to Workerman's native `withFile()` encode
     * (`vendor/workerman/workerman/src/Protocols/Http.php::encode()`, mirrored by
     * {@see send()}), and the windowed bytes are read from disk into {@see $body}
     * using the same offset/length window Workerman streams. A non-file response is
     * returned unchanged.
     *
     * Production never calls this — it streams lazily via {@see toWorkermanResponse()}
     * / {@see send()} so multi-MB media never lands in worker heap. It exists so
     * callers and unit tests can assert the true materialized wire output (status +
     * headers + windowed body) without a live socket or event loop. Idempotent: after
     * it runs {@see $filePath} is null and the response behaves like any buffered one.
     *
     * @return self For method chaining.
     */
    public function materializeFileWindow(): self
    {
        $path = $this->filePath;
        if ($path === null) {
            return $this;
        }

        // Derive Content-Length / Accept-Ranges / Content-Range (+ 206) via the
        // exact same private computation the CGI send() path uses.
        $this->finalizeFileHeaders();

        $body = '';
        if (!$this->headOnly && is_file($path)) {
            // phlix-server-http-035 (S-http-027): same arm as finalizeFileHeaders()
            // just above — an unmeasurable size reads no window, so no body bytes
            // are fabricated for a file whose length cannot be counted.
            $fileSize = @filesize($path);
            if ($fileSize !== false) {
                $bodyLen = $this->fileLength > 0 ? $this->fileLength : $fileSize - $this->fileOffset;
                if ($bodyLen > 0) {
                    $read = file_get_contents($path, false, null, $this->fileOffset, $bodyLen);
                    $body = $read === false ? '' : $read;
                }
            }
        }

        $this->body = $body;
        $this->filePath = null;
        $this->fileOffset = 0;
        $this->fileLength = 0;

        return $this;
    }

    /**
     * CGI/FPM fallback for {@see withFile()} responses: stream the file to output
     * in bounded chunks (honouring `$fileOffset`/`$fileLength`) rather than reading
     * it into memory.
     *
     * The streaming routes that use {@see withFile()} are registered ONLY on the
     * Workerman entrypoint (see `Application::loadStreamingRoutes()`), so this path
     * is not reached for HLS/DASH segments in production — it exists so a
     * file-carrying response still degrades gracefully if ever rendered via
     * {@see send()}.
     */
    private function streamFileToOutput(): void
    {
        $path = $this->filePath;
        if ($path === null) {
            return;
        }
        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            return;
        }
        if ($this->fileOffset > 0) {
            fseek($handle, $this->fileOffset);
        }
        $remaining = $this->fileLength > 0 ? $this->fileLength : PHP_INT_MAX;
        while ($remaining > 0 && !feof($handle)) {
            $chunk = fread($handle, (int) min(8192, $remaining));
            if ($chunk === false || $chunk === '') {
                break;
            }
            echo $chunk;
            $remaining -= strlen($chunk);
        }
        fclose($handle);
    }

    /**
     * Convert to a Workerman HTTP response — used when this server runs
     * as a long-running Workerman worker: `start.php` sets the HTTP worker's
     * `onMessage` to {@see \Phlix\Server\Workerman\HttpHandler}, whose
     * `__invoke()` emits this method's result on every served reply.
     *
     * A `HEAD` reply — and ONLY a `HEAD` reply, i.e. {@see $headOnly} — is rendered
     * by {@see BodylessResponse}, which is Workerman's `Response` in every respect
     * EXCEPT that it will not append its own `Content-Length: 0` over a
     * `Content-Length` the caller already set. RFC 9110 §9.3.2 requires a `HEAD`
     * reply to carry the length the equivalent `GET` would have returned while
     * forbidding a body, and Workerman's unconditional append otherwise puts two
     * contradictory `Content-Length` fields on the wire, which RFC 9110 §8.6 makes
     * invalid. See {@see BodylessResponse} for the rendered bytes.
     *
     * ## Why the selector is `headOnly` and not "the body came out empty"
     *
     * Selecting on an empty body would be an order of magnitude wider than the
     * defect. A **GET** that declares a NON-ZERO `Content-Length` and then produces
     * an empty body would have that stale length treated as authoritative, and on a
     * keep-alive connection that is a framing desync: the client blocks waiting for
     * N bytes that never arrive. It is a reachable shape —
     * {@see \Phlix\Server\Http\Controllers\ThemeMusicStreamController}'s
     * `streamFile()` sets `Content-Length` from a `filesize()` taken up front and
     * defers the body to {@see withFile()}, so a file truncated between that stat
     * and the event-loop read yields exactly it (the shape is pinned by
     * `RouterTest::testAGetIsNeverFlaggedHeadOnlyEvenWhenItsBodyCameOutEmpty`) —
     * and for a GET the
     * parent encoder's invalid-but-immediately-rejected message is the better
     * failure mode. Only a `HEAD` is legitimately bodyless-with-a-length, so only a
     * `HEAD` gets the narrowed encoder; every other response, empty-bodied or not,
     * keeps the framework encoder byte for byte.
     */
    public function toWorkermanResponse(): WorkermanResponse
    {
        $body = $this->headOnly ? '' : $this->body;
        $wr = $this->headOnly
            ? new BodylessResponse($this->statusCode, $this->headers, $body)
            : new WorkermanResponse($this->statusCode, $this->headers, $body);

        // Workerman's Response::cookie() builds a proper Set-Cookie
        // header and supports stacking multiple cookies — match the
        // semantics of PHP's setcookie() in CGI mode.
        foreach ($this->cookies as $cookie) {
            $wr->cookie(
                $cookie['name'],
                $cookie['value'],
                $cookie['maxAge'],
                $cookie['path'],
                $cookie['domain'],
                $cookie['secure'],
                $cookie['httpOnly'],
                $cookie['sameSite'],
            );
        }

        // Event-loop file streaming: Workerman sends the file (chunked for bodies
        // ≥ 2 MB) and auto-emits Content-Length / Accept-Ranges / Last-Modified,
        // plus Content-Range + 206 when an offset/length window is given.
        if ($this->filePath !== null && !$this->headOnly) {
            $wr->withFile($this->filePath, $this->fileOffset, $this->fileLength);
        }

        return $wr;
    }

    /**
     * Converts the response to its string representation.
     *
     * Returns the full HTTP response as a string, useful for
     * testing or caching purposes.
     *
     * @return string The full HTTP response string
     */
    public function toString(): string
    {
        $response = "HTTP/{$this->version} {$this->statusCode} {$this->getStatusText()}\r\n";
        foreach ($this->headers as $name => $value) {
            $response .= "$name: $value\r\n";
        }
        $response .= "\r\n";
        $response .= $this->body;
        return $response;
    }

    /**
     * Gets the status text for the current status code.
     *
     * @return string The status text (e.g., "OK", "Not Found")
     */
    private function getStatusText(): string
    {
        $statusTexts = [
            200 => 'OK',
            201 => 'Created',
            204 => 'No Content',
            301 => 'Moved Permanently',
            302 => 'Found',
            304 => 'Not Modified',
            400 => 'Bad Request',
            401 => 'Unauthorized',
            403 => 'Forbidden',
            404 => 'Not Found',
            405 => 'Method Not Allowed',
            409 => 'Conflict',
            422 => 'Unprocessable Entity',
            429 => 'Too Many Requests',
            500 => 'Internal Server Error',
            502 => 'Bad Gateway',
            503 => 'Service Unavailable',
        ];

        return $statusTexts[$this->statusCode] ?? 'Unknown';
    }
}
