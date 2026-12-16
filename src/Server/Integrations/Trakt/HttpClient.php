<?php

/**
 * Phlix media server component: Trakt.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Server\Integrations\Trakt;

use Phlix\Common\Http\EventLoopTls;
use Phlix\Common\Http\TlsStreamContext;
use Phlix\Common\Runtime\WorkerContext;
use Psr\Http\Message\ResponseInterface;
use Workerman\Http\Client;
use Workerman\Psr7\Uri;
use Workerman\Psr7\UriResolver;

/**
 * HTTP client implementation for Trakt API requests.
 *
 * Uses workerman/http-client for non-blocking async HTTP that yields to the
 * event loop instead of blocking with synchronous cURL. When no coroutine /
 * event loop is running (CLI, PHPUnit, non-coroutine timer callbacks) — or the
 * URL is https under the Swoole event loop, where async TLS reads stall (see
 * {@see EventLoopTls}) — it falls back to a blocking cURL request. This mirrors
 * the de-blocked pattern in {@see \Phlix\Media\Metadata\MetadataHttpClient} and
 * {@see \Phlix\Hub\HttpClient}.
 *
 * @package Phlix\Server\Integrations\Trakt
 * @since 0.14.0
 */
class HttpClient implements HttpClientInterface
{
    /**
     * Hard ceiling on the bytes this client will buffer from one response.
     *
     * Group-wide response-size law (finding metadata-011): every metadata HTTP
     * transport bounds the body it accepts from a single provider call. The
     * value mirrors the estate precedent in phlix-shared's TrashGuidesProvider
     * (MAX_RESPONSE_BYTES = 33_554_432). An oversized body aborts as a
     * transport-classified TraktApiException — never truncated into the JSON
     * decoder, never handed to status handling.
     */
    private const MAX_RESPONSE_BYTES = 33_554_432;

    /**
     * Extra seconds the async wait may linger past the client's own deadline.
     *
     * The vendored client fires its own error callback at `timeout`; popping the
     * channel at exactly that second (finding metadata-047) means a
     * well-behaved transport's final "it failed" verdict can lose the race to
     * our awake-check and the response lands on a channel nobody reads. The
     * grace window lets the client speak first; the caller-visible deadline
     * stays `timeout` — grace only bounds how long we wait to hear about it.
     */
    private const ASYNC_POP_GRACE_SECONDS = 2.0;

    /**
     * Ceiling on app-layer redirect hops for one request (finding metadata-021).
     *
     * The vendored client's automatic following is disabled per request
     * (`allow_redirects => ['max' => 0]`) because it replays the original
     * headers — Trakt's Authorization bearer and trakt-api-key among them — to
     * whatever host a Location names, leaking them to a redirect-target host.
     * The async transport re-dispatches hops itself, stripping credentials on
     * any host change, and refuses a chain longer than this. The value matches
     * the vendored default it replaces, so legitimate redirect flows are
     * unaffected.
     */
    private const MAX_REDIRECT_HOPS = 5;

    /** @var Client|null Async HTTP client instance (lazy initialized). */
    private ?Client $asyncClient = null;

    /**
     * @param int $timeout Request timeout in seconds
     */
    public function __construct(
        private readonly int $timeout = 15,
    ) {
    }

    /**
     * @inheritDoc
     */
    #[\Override]
    public function get(string $url, array $params = [], array $headers = []): array
    {
        if (!empty($params)) {
            $url .= '?' . http_build_query($params);
        }

        return $this->request('GET', $url, [], $headers);
    }

    /**
     * @inheritDoc
     */
    #[\Override]
    public function getWithHeaders(string $url, array $params = [], array $headers = []): array
    {
        if (!empty($params)) {
            $url .= '?' . http_build_query($params);
        }

        return $this->requestWithHeaders('GET', $url, [], $headers);
    }

    /**
     * @inheritDoc
     */
    #[\Override]
    public function post(string $url, array $data = [], array $headers = []): array
    {
        return $this->request('POST', $url, $data, $headers);
    }

    /**
     * Gets the async HTTP client, lazy initialized.
     *
     * The `context` override is load-bearing (finding metadata-002): the
     * vendored connection pool builds its TLS stream context with peer
     * verification OFF by default, and Trakt calls carry the Authorization
     * bearer and trakt-api-key headers. With the verified context every async
     * HTTPS hop — including any redirect target this client re-dispatches to
     * — is certificate- and hostname-verified at the TLS layer.
     *
     * @see \Phlix\Common\Http\TlsStreamContext
     */
    private function getAsyncClient(): Client
    {
        if ($this->asyncClient === null) {
            $this->asyncClient = new Client([
                'timeout' => $this->timeout,
                'context' => TlsStreamContext::verified(),
            ]);
        }

        return $this->asyncClient;
    }

    /**
     * Perform an HTTP request, returning only the decoded body.
     *
     * Thin wrapper over {@see self::requestWithHeaders()} for callers that do
     * not need the response headers (the common case).
     *
     * @param string $method HTTP method
     * @param string $url Full URL
     * @param array<string, mixed> $data Request body
     * @param array<string, string> $headers Additional headers
     *
     * @return array<string, mixed>
     *
     * @throws TraktApiException
     * @throws TraktAuthenticationException
     * @throws TraktRateLimitException
     */
    private function request(string $method, string $url, array $data, array $headers): array
    {
        return $this->requestWithHeaders($method, $url, $data, $headers)['body'];
    }

    /**
     * Perform an HTTP request, de-blocking the transport under the event loop.
     *
     * Selects the async (coroutine cooperative-wait) client when a Workerman
     * worker event loop is running inside a coroutine and the URL is not
     * https-under-Swoole; otherwise falls back to blocking cURL. Status handling
     * (401/429/4xx) is identical regardless of transport.
     *
     * Returns both the decoded body and a lowercased map of response headers so
     * paginated callers can read `X-Pagination-Page-Count` (headers are captured
     * on both transports — the async PSR-7 response and the cURL fallback).
     *
     * @param string $method HTTP method
     * @param string $url Full URL
     * @param array<string, mixed> $data Request body
     * @param array<string, string> $headers Additional headers
     *
     * @return array{body: array<string, mixed>, headers: array<string, string>}
     *
     * @throws TraktApiException
     * @throws TraktAuthenticationException
     * @throws TraktRateLimitException
     */
    private function requestWithHeaders(string $method, string $url, array $data, array $headers): array
    {
        if ($url === '') {
            throw new TraktApiException('URL cannot be empty');
        }

        $requestHeaders = [
            'User-Agent' => 'PhlixMediaServer/1.0',
            'Content-Type' => 'application/json',
            'Accept' => 'application/json',
        ];

        foreach ($headers as $key => $value) {
            $requestHeaders[$key] = $value;
        }

        $body = null;
        if ($method === 'POST' && $data !== []) {
            $encoded = json_encode($data);
            if ($encoded === false) {
                throw new TraktApiException('Failed to encode request body');
            }
            $body = $encoded;
        }

        // SV-3.6b: choose the transport that yields the coroutine instead of
        // stalling the resident worker. The async Channel path is only valid
        // inside a coroutine (getCid() > 0) with a running event loop; outside
        // one (CLI/PHPUnit/non-coroutine timer callback) Channel::pop() returns
        // false immediately (a false timeout), so we must use blocking cURL.
        // https + Swoole event loop: async TLS reads also stall (EventLoopTls),
        // so those requests take the blocking cURL path too. cURL is excluded
        // from the curated hook mask (start.php), so it runs as a plain blocking
        // call — acceptable for these low-frequency control-plane requests.
        $needsBlocking = EventLoopTls::requiresBlockingCurl($url)
            || !WorkerContext::isEventLoopRunning()
            || !WorkerContext::inCoroutine();

        $response = $needsBlocking
            ? $this->requestCurl($method, $url, $body, $requestHeaders)
            : $this->requestAsync($method, $url, $body, $requestHeaders);

        if ($response === null) {
            throw new TraktApiException('Trakt HTTP request failed or timed out');
        }

        $httpCode = $response->getStatusCode();
        $raw = (string) $response->getBody();

        // metadata-011: refuse an oversized body before any status or decode
        // handling. The check sits at the transport-neutral choke (not only in
        // requestCurl) because the async path hands back a fully-buffered
        // PSR-7 body that bypasses the cURL write seam entirely. Oversized is
        // the transport failure family (TraktApiException, no HTTP code),
        // never a 4xx/401 misclassification off a garbage prefix.
        if (strlen($raw) > $this->maxResponseBytes()) {
            throw new TraktApiException(
                'Trakt HTTP response exceeded ' . $this->maxResponseBytes() . '-byte cap'
            );
        }

        if ($httpCode === 401) {
            throw new TraktAuthenticationException('Unauthorized - token invalid or expired');
        }

        // Handle rate limiting with Retry-After header support (case-insensitive
        // via the PSR-7 message trait).
        if ($httpCode === 429) {
            $retryAfter = (int) trim($response->getHeaderLine('Retry-After'));
            throw new TraktRateLimitException(
                'Rate limit exceeded' . ($retryAfter > 0 ? ' - retry after ' . $retryAfter . 's' : ''),
                $retryAfter
            );
        }

        if ($httpCode >= 400) {
            $decoded = json_decode($raw, true);
            if (is_array($decoded)) {
                $message = is_string($decoded['error'] ?? null) ? $decoded['error']
                    : (is_string($decoded['message'] ?? null) ? $decoded['message'] : 'HTTP ' . $httpCode);
            } else {
                $message = 'HTTP ' . $httpCode;
            }
            throw new TraktApiException($message, $httpCode);
        }

        $decoded = json_decode($raw, true);

        return [
            'body' => is_array($decoded) ? $decoded : [],
            'headers' => $this->extractHeaders($response),
        ];
    }

    /**
     * Flatten a PSR-7 response's headers into a lowercased name => value map.
     *
     * Header names are lowercased so callers can look up (case-insensitive)
     * fields such as `x-pagination-page-count` uniformly regardless of the
     * transport's original casing.
     *
     * @param ResponseInterface $response Response to read headers from.
     *
     * @return array<string, string>
     */
    private function extractHeaders(ResponseInterface $response): array
    {
        $map = [];
        foreach (array_keys($response->getHeaders()) as $name) {
            $map[strtolower((string) $name)] = $response->getHeaderLine((string) $name);
        }
        return $map;
    }

    /**
     * Perform an async HTTP request with cooperative wait via a Channel.
     *
     * The success/error callbacks push to the Channel; Channel::pop() yields to
     * the coroutine scheduler until the request completes or the timeout fires,
     * so the worker event loop keeps serving other connections. Non-2xx HTTP
     * responses (401/429/4xx/5xx) arrive via the success callback — only
     * connection/timeout failures hit the error callback (return null).
     *
     * Redirects are handled HERE, not by the vendored client
     * (finding metadata-021): the client's automatic following replays this
     * request's options — Trakt's Authorization bearer and trakt-api-key
     * headers among them — verbatim to whatever host a Location names, so a
     * hostile/compromised redirect target would collect account credentials.
     * Each hop is dispatched with `allow_redirects => ['max' => 0]`, and a 3xx
     * with a Location is re-dispatched app-side: credentials and any auth query
     * params are stripped when the hop changes host (same-host hops keep them),
     * a 303 converts the next hop to GET per RFC 9110, and a request WITH a
     * body refuses to re-dispatch across hosts at all — a cross-host redirect
     * of a POST/PUT/DELETE could otherwise carry the OAuth client_secret form
     * body into the redirect target. The chain is bounded by
     * {@see self::MAX_REDIRECT_HOPS}.
     *
     * The dispatch itself is wrapped so a synchronous throw from the client
     * (bad URI host, closed loop) honors the null failure contract like the
     * error callback does (finding metadata-047), and the channel pop carries
     * a grace window past the client's own deadline so a late transport
     * verdict — or a late response after expiry — lands on a still-waiting,
     * capacity-1 channel instead of warning-flooding a closed one.
     *
     * Protected rather than private to provide a seam: a test can override just
     * the transport and exercise the real status-handling logic in
     * {@see self::requestWithHeaders()} — the sibling law already established
     * by {@see \Phlix\Media\Metadata\MetadataHttpClient::requestCurl()}.
     *
     * @param string $method HTTP method
     * @param string $url Full URL
     * @param string|null $body Encoded request body (null for GET)
     * @param array<string, string> $headers Request headers
     *
     * @return ResponseInterface|null Response, or null on connection error/timeout
     */
    protected function requestAsync(string $method, string $url, ?string $body, array $headers): ?ResponseInterface
    {
        $client = $this->getAsyncClient();

        $hopUrl = $url;
        $hopMethod = $method;
        $hopBody = $body;
        $hopHeaders = $headers;

        for ($hop = 0; $hop <= self::MAX_REDIRECT_HOPS; $hop++) {
            $options = [
                'method' => $hopMethod,
                'headers' => $hopHeaders,
                // The vendor default (max 5) follows redirects with the ORIGINAL
                // headers — the credential leak this hop loop replaces. Delivery
                // of the raw 3xx to the success callback is what lets us rebuild
                // the next hop ourselves.
                'allow_redirects' => ['max' => 0],
            ];

            if ($hopBody !== null) {
                $options['data'] = $hopBody;
            }

            $channel = new \Swoole\Coroutine\Channel(1);

            $state = [
                'response' => null,
                'error' => null,
            ];

            $options['success'] = function (ResponseInterface $response) use (&$state, $channel): void {
                $state['response'] = $response;
                $channel->push(true);
            };

            $options['error'] = function (\Throwable $error) use (&$state, $channel): void {
                $state['error'] = $error;
                $channel->push(true);
            };

            // Initiate async request (non-blocking). A synchronous throw here
            // (malformed URI, dead loop) would escape the "?ResponseInterface"
            // contract as a worker exception; contain it to the null failure
            // leg the error callback already produces.
            try {
                $client->request($hopUrl, $options);
            } catch (\Throwable) {
                return null;
            }

            // Yield until done/timeout. The grace window past the client's own
            // deadline lets its final verdict arrive instead of losing the race.
            $channel->pop((float) ($this->timeout + self::ASYNC_POP_GRACE_SECONDS));

            if ($state['error'] !== null) {
                return null;
            }

            $response = $state['response'];
            if ($response === null) {
                return null;
            }

            $status = $response->getStatusCode();
            if ($status < 300 || $status >= 400) {
                return $response;
            }

            $location = $response->getHeaderLine('Location');
            if ($location === '') {
                return $response;
            }

            if ($hop === self::MAX_REDIRECT_HOPS) {
                return null;
            }

            if ($status === 303) {
                // RFC 9110: a 303 response directs the client to fetch the
                // representation with a GET; the body never rides along.
                $hopMethod = 'GET';
                $hopBody = null;
            }

            $target = self::resolveRedirectTarget($hopUrl, $location);
            if ($target === null) {
                return $response;
            }

            if (self::isCrossHost($hopUrl, $target)) {
                if ($hopBody !== null) {
                    // A body-bearing method must not be re-dispatched to a
                    // foreign origin — the OAuth form body (client_secret)
                    // would leak wholesale. Refuse; honest failure beats leak.
                    return null;
                }

                $hopHeaders = self::stripCredentialHeaders($hopHeaders);
                $target = self::stripQueryCredentials($target);
            }

            $hopUrl = $target;
        }

        return null;
    }

    /**
     * Resolve a redirect Location against the current URL into an absolute
     * target, or null when it is not an http(s) URL we can re-dispatch to.
     *
     * Same resolution library the vendored client itself uses
     * ({@see \Workerman\Http\Request::redirect()}), so relative and
     * absolute-Path Locations behave identically — with one refusal the vendor
     * lacks: a target whose scheme is not http/https (a `file:` or custom
     * scheme) resolves to null and the raw 3xx surfaces to status handling
     * instead of being dialed. A throw from Location parsing (the finding's
     * "bad uri host" class) likewise resolves to null — never escapes.
     *
     * @param string $base     The URL this hop was dispatched to.
     * @param string $location The raw Location header value.
     *
     * @return string|null The absolute target URL, or null if unusable.
     */
    private static function resolveRedirectTarget(string $base, string $location): ?string
    {
        try {
            $resolved = UriResolver::resolve(new Uri($base), new Uri($location));
        } catch (\Throwable) {
            return null;
        }

        $scheme = $resolved->getScheme();
        if ($resolved->getHost() === '' || ($scheme !== 'http' && $scheme !== 'https')) {
            return null;
        }

        return (string) $resolved;
    }

    /**
     * Whether a redirect target names a different host (case-insensitive) than
     * the URL it was issued from. An unparseable side counts as cross-host —
     * strip-first posture: credentials are withheld whenever the hop's
     * destination is not demonstrably the same origin.
     */
    private static function isCrossHost(string $fromUrl, string $toUrl): bool
    {
        $from = parse_url($fromUrl, PHP_URL_HOST);
        $to = parse_url($toUrl, PHP_URL_HOST);
        if (!is_string($from) || !is_string($to)) {
            return true;
        }

        return strcasecmp($from, $to) !== 0;
    }

    /**
     * Drop this client's credential headers (Authorization bearer,
     * trakt-api-key, device-auth pin) for a hop whose host changed — the
     * header set finding metadata-021 names as the leak payload. Matching is
     * case-insensitive on the header name; other headers ride unchanged.
     *
     * @param array<string, string> $headers
     *
     * @return array<string, string>
     */
    private static function stripCredentialHeaders(array $headers): array
    {
        $secrets = ['authorization', 'trakt-api-key', 'pin'];

        foreach (array_keys($headers) as $name) {
            if (in_array(strtolower((string) $name), $secrets, true)) {
                unset($headers[$name]);
            }
        }

        return $headers;
    }

    /**
     * Remove credential query params from a redirect target whose host changed.
     *
     * Trakt never puts credentials in a query today, but a redirect-issued URL
     * is not under our control: the same family {@see
     * \Phlix\Media\Metadata\MetadataHttpClient::redactUrl()} treats as secret
     * (api_key/apikey/api-key/token/access_token) is stripped here so a
     * provider-shaped credential riding in a foreign Location cannot reach its
     * destination. Same-host targets are returned byte-identical; a target
     * with no credential-bearing query costs nothing.
     */
    private static function stripQueryCredentials(string $url): string
    {
        if (!preg_match('/[?&](?:api_key|apikey|api-key|token|access_token)=/i', $url)) {
            return $url;
        }

        $parts = parse_url($url);
        if ($parts === false || !isset($parts['query'])) {
            return $url;
        }

        parse_str($parts['query'], $query);
        foreach (['api_key', 'apikey', 'api-key', 'token', 'access_token'] as $secret) {
            unset($query[$secret]);
        }

        $rebuilt = ($parts['scheme'] ?? 'http') . '://' . ($parts['host'] ?? '')
            . (isset($parts['port']) ? ':' . $parts['port'] : '')
            . ($parts['path'] ?? '');
        if ($query !== []) {
            $rebuilt .= '?' . http_build_query($query);
        }
        if (isset($parts['fragment'])) {
            $rebuilt .= '#' . $parts['fragment'];
        }

        return $rebuilt;
    }

    /**
     * Response-body byte cap in force for this client (metadata-011).
     *
     * Protected seam: a test subclass lowers it so oversized-body fixtures
     * stay kilobytes instead of 32 MiB, exercising the real handling paths
     * without memory theater.
     */
    protected function maxResponseBytes(): int
    {
        return self::MAX_RESPONSE_BYTES;
    }

    /**
     * Append $chunk to $buffer only while the accumulated size stays within
     * $cap bytes; returns the byte count cURL may treat as written.
     *
     * Returning 0 makes cURL abort the transfer with CURLE_WRITE_ERROR the
     * instant the cap would be crossed. Shared, pure write-accounting contract
     * with {@see \Phlix\Media\Metadata\MetadataHttpClient::writeBoundedChunk()};
     * public (static) so it is unit-testable without reflection.
     *
     * @param string $chunk  One receive buffer from the transport.
     * @param string $buffer Accumulated body (by reference).
     * @param int    $cap    Hard byte ceiling for the whole body.
     *
     * @return int strlen($chunk) when accepted, 0 when the cap is crossed.
     */
    public static function writeBoundedChunk(string $chunk, string &$buffer, int $cap): int
    {
        if (strlen($buffer) + strlen($chunk) > $cap) {
            return 0;
        }

        $buffer .= $chunk;

        return strlen($chunk);
    }

    /**
     * Fallback synchronous cURL request for CLI/testing/https-under-Swoole.
     *
     * Captures response headers so Retry-After remains available on 429, and
     * returns a PSR-7 response so the caller's status handling is transport
     * agnostic.
     *
     * Protected rather than private to provide a seam: a test can override just
     * the transport and exercise the real status-handling logic in
     * {@see self::requestWithHeaders()}, which is where the 401/429/5xx mapping
     * and the Retry-After survival onto the exception live — the same seam law
     * {@see \Phlix\Media\Metadata\MetadataHttpClient::requestCurl()} documents.
     *
     * @param string $method HTTP method
     * @param string $url Full URL
     * @param string|null $body Encoded request body (null for GET)
     * @param array<string, string> $headers Request headers
     *
     * @return ResponseInterface
     *
     * @throws TraktApiException On cURL init/transport failure
     */
    protected function requestCurl(string $method, string $url, ?string $body, array $headers): ResponseInterface
    {
        if ($url === '') {
            throw new TraktApiException('URL cannot be empty');
        }

        $ch = curl_init();
        if ($ch === false) {
            throw new TraktApiException('Failed to initialize cURL');
        }

        $headerLines = [];
        foreach ($headers as $key => $value) {
            $headerLines[] = $key . ': ' . $value;
        }

        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeout);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headerLines);

        // Findings phlix-server-metadata-009/-021 (Trakt leg): libcurl verifies
        // peers by default, but defaults are environment-dependent behavior —
        // pin the strict pair (peer + hostname) so this leg verifies exactly
        // like the async arm's TlsStreamContext, and pin FOLLOWLOCATION off so
        // a global option drift cannot turn the curl path into the
        // credential-leak path (Authorization + trakt-api-key ride every
        // request) that the async arm just lost. Same posture as
        // {@see \Phlix\Media\Metadata\MetadataHttpClient::requestCurl()}.
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);

        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            if ($body !== null && $body !== '') {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            }
        }

        // Capture response headers into an associative array so getHeaderLine()
        // (e.g. Retry-After on 429) works on the returned PSR-7 response.
        $responseHeaders = [];
        curl_setopt($ch, CURLOPT_HEADERFUNCTION, function ($ch, string $header) use (&$responseHeaders): int {
            $length = strlen($header);
            $parts = explode(':', $header, 2);
            if (count($parts) === 2) {
                $responseHeaders[trim($parts[0])] = trim($parts[1]);
            }
            return $length;
        });

        // metadata-011: bounded accumulation instead of RETURNTRANSFER, so an
        // oversized response aborts mid-transfer (CURLE_WRITE_ERROR) rather
        // than after the whole body is resident in memory. Same accounting
        // contract as the metadata client family.
        $cap = $this->maxResponseBytes();
        $buffer = '';
        $overflow = false;
        curl_setopt(
            $ch,
            CURLOPT_WRITEFUNCTION,
            static function ($handle, string $chunk) use (&$buffer, $cap, &$overflow): int {
                $written = self::writeBoundedChunk($chunk, $buffer, $cap);
                if ($written === 0) {
                    $overflow = true;
                }

                return $written;
            }
        );

        $result = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);

        if ($overflow) {
            // Our own write abort, not a transport accident: say so.
            throw new TraktApiException('Trakt HTTP response exceeded ' . $cap . '-byte cap');
        }

        if ($result === false) {
            throw new TraktApiException('cURL error: ' . ($curlError !== '' ? $curlError : 'Unknown error'));
        }

        return new \Workerman\Http\Response((int) $httpCode, $responseHeaders, $buffer);
    }
}
