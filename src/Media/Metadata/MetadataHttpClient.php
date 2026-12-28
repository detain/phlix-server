<?php

/**
 * Phlix media server component: Metadata.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Media\Metadata;

use Phlix\Common\Http\TlsStreamContext;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Logger\LogChannels;
use Psr\Http\Message\ResponseInterface;
use Workerman\Http\Client;
use Workerman\Psr7\Uri;
use Workerman\Psr7\UriResolver;

/**
 * MetadataHttpClient provides HTTP communication with metadata provider APIs.
 *
 * Uses workerman/http-client for non-blocking async HTTP that yields to the
 * event loop instead of blocking with file_get_contents.
 *
 * This client handles HTTP requests to external metadata services with built-in
 * caching, error handling, and API key authentication. It validates JSON responses
 * and logs errors appropriately.
 *
 * **Caching (SV-3.5):** Response cache is bounded on two independent ceilings:
 * entry count ({@see CACHE_MAX}) and approximate serialized bytes
 * ({@see CACHE_BYTE_BUDGET}) — cached bodies are fully decoded provider arrays
 * that can each run to hundreds of KB, so a count-only bound let resident-worker
 * RSS scale with payload size rather than store size. A monotonic-time TTL
 * ({@see CACHE_TTL_MS}) expires entries per key on re-lookup, and expired
 * entries are additionally purged opportunistically whenever an overflow
 * eviction scan walks the store — cold expired keys no longer linger until the
 * count ceiling.
 *
 * **Retry with backoff (SV-3.5):** HTTP 429 and 5xx responses trigger jittered
 * exponential backoff retry ({@see RETRY_MAX_RETRIES}) so rate-limiting and
 * transient server errors are honored instead of silently producing empty
 * results. The delay comes from {@see computeBackoffDelayMs()} and is applied
 * through the {@see sleepBeforeRetry()} seam, so tests can drive multi-attempt
 * flows and observe the backoff without waiting out real wall-clock sleeps.
 * Every wait the loop takes is credited against {@see RETRY_WALL_BUDGET_MS}
 * (finding phlix-server-metadata-001): the total stall of one getResult()
 * call — backoffs plus provider Retry-After credits — is bounded at 30 s.
 * A Retry-After header raises each wait to the provider's own instruction
 * (finding phlix-server-metadata-007). The waits yield cooperatively only
 * because SWOOLE_HOOK_SLEEP is in the curated hook allowlist
 * (src/Server/Runtime/SwooleRuntime.php SAFE_HOOK_NAMES); the cURL transfer
 * itself is the registered blocking cost (docs/dev/BLOCKING_IO_EXCEPTIONS.md
 * Exception 2, at most 10 s per fetch).
 *
 * **Failure visibility:** {@see getResult()} returns a {@see MetadataHttpResult}
 * carrying the HTTP status and any provider-level status code. This exists
 * because the older `?array` return could not express the difference between
 * "the provider returned nothing" and "the provider rejected our API key" —
 * the client read the status code and discarded it, and returned the *error
 * body* of an HTTP 401 as if it were data. Providers consequently logged an
 * estate-wide TMDB auth failure as a routine DEBUG "search miss" for days.
 * Every outcome is also fed to {@see ProviderHealthTracker} so a provider that
 * fails every single call escalates on its own.
 *
 * **Credential transport & identity:** every egress carries the default
 * {@see DEFAULT_USER_AGENT} (caller-overridable) so providers see a named
 * client, and the key itself rides either the legacy `api_key` query param
 * ({@see AUTH_QUERY_PARAM}, the v3-era default) or — for bearer-capable
 * clients ({@see AUTH_BEARER_IF_TOKEN}) holding a TMDB v4 JWT — an
 * `Authorization: Bearer` header, keeping the credential out of the request
 * target entirely. Query-param emissions stay covered by {@see redactUrl()}
 * on every log leg.
 *
 * @author Phlix Development Team
 * @version 1.0.0
 * @description HTTP client for metadata provider API communication with caching
 * @see MetadataHttpResult For the per-request outcome value object
 * @see ProviderHealthTracker For the aggregate health escalation
 */
class MetadataHttpClient
{
    /** @var string Base URL for API requests (without trailing slash) */
    private string $baseUrl;

    /** @var string API key for authentication */
    private string $apiKey;

    /** @var int Request timeout in seconds */
    private int $timeout;

    /** @var string Transport auth mode, one of self::AUTH_* — set at construction. */
    private string $authMode;

    /** @var \Phlix\Common\Logger\StructuredLogger Structured logger instance */
    private \Phlix\Common\Logger\StructuredLogger $logger;

    /**
     * LRU-bound response cache keyed by endpoint+params hash.
     *
     * Each entry is `array{body: array<string, mixed>, expires_at: int, bytes: int}` —
     * the `expires_at` is a monotonic ms clock value so the cache is immune to
     * NTP/DST clock jumps (see the same pattern in {@see ItemRepository::$genreFacetCache}),
     * and `bytes` is the approximate serialized size of the body measured on
     * store, tracked as the running total {@see $cacheBytes}. The
     * unset-then-reassign eviction idiom is identical to that cache's:
     * without the `unset()` a stale-entry recompute would leave the re-refreshed
     * key at its original array position instead of the logical "now it was
     * touched" end, causing array_key_first() to incorrectly evict the freshly
     * used entry on the next overflow.
     *
     * @var array<string, array{body: array<string, mixed>, status: int, expires_at: int, bytes: int}>
     */
    private array $cache = [];

    /**
     * Running total of {@see $cache} entries' approximate serialized bytes.
     *
     * Maintained by the single add/remove helpers ({@see cacheWithLruEviction()},
     * {@see forgetCacheEntry()}) so the byte ceiling check never re-walks the
     * store; every removal path must go through {@see forgetCacheEntry()} or
     * {@see clearCache()} or this drifts.
     */
    private int $cacheBytes = 0;

    /**
     * Short provider label derived from the base URL host, e.g. `tmdb`.
     *
     * Used as the health-tracking key and included in every log line so an
     * operator can tell at a glance which upstream is misbehaving.
     */
    private string $providerLabel;

    /** @var ProviderHealthTracker Aggregate success/failure tracking. */
    private ProviderHealthTracker $health;

    /**
     * Host substring → provider label, longest-match-wins is not needed as the
     * substrings are mutually exclusive.
     *
     * @var array<string, string>
     */
    private const PROVIDER_LABELS = [
        'themoviedb.org' => 'tmdb',
        'thetvdb.com' => 'tvdb',
        // TVDB v4 gateway host (S-14 migration): without this the bearer-era
        // tvdb traffic would health-count under the bare host instead of 'tvdb'.
        'api.plex.tv' => 'tvdb',
        'fanart.tv' => 'fanart',
        'omdbapi.com' => 'omdb',
        'musicbrainz.org' => 'musicbrainz',
    ];

    /** @var int Response cache TTL in milliseconds (1 hour). */
    private const CACHE_TTL_MS = 3_600_000;

    /** @var int Maximum cache entries before LRU eviction kicks in. */
    private const CACHE_MAX = 4096;

    /**
     * Approximate serialized-byte ceiling for the whole response cache.
     *
     * Entries are decoded provider arrays (hundreds of KB each is normal for a
     * search result), so the byte bound, not the count bound, is what actually
     * caps resident RSS. 24 MiB sits in the 16-32 MiB band called for by the
     * metadata cache audit; evictions over this budget are independent of
     * {@see CACHE_MAX} — a full budget trips the scan even at two entries.
     */
    private const CACHE_BYTE_BUDGET = 24 * 1024 * 1024;

    /** @var int Maximum retry attempts for 429/5xx backoff. */
    private const RETRY_MAX_RETRIES = 5;

    /** @var int Base delay for exponential backoff in milliseconds. */
    private const RETRY_BASE_DELAY_MS = 1_000;

    /** @var int Maximum delay cap for exponential backoff in milliseconds. */
    private const RETRY_MAX_DELAY_MS = 32_000;

    /**
     * S-server-metadata-01 (finding phlix-server-metadata-001): the worst-case
     * jittered backoff schedule above could accumulate ~62 s of sleeps per
     * call — far past the per-fetch bound this client registers for its cURL
     * transfers. The retry loop therefore credits every wait (computed backoff
     * raised by any provider Retry-After) against this total: once the next
     * planned wait would cross it, the loop stops retrying and returns the
     * terminal failure WITHOUT sleeping. The waits only yield cooperatively
     * inside a coroutine because SWOOLE_HOOK_SLEEP sits in the curated hook
     * allowlist (src/Server/Runtime/SwooleRuntime.php SAFE_HOOK_NAMES);
     * outside one each sleep freezes the whole worker, which is exactly why
     * the total must be bounded. Pinned by the budget tests in
     * MetadataHttpClientStatusTest.
     */
    private const RETRY_WALL_BUDGET_MS = 30_000;

    /** HTTP status codes that trigger retry with backoff. */
    private const RETRYABLE_STATUS_CODES = [429, 500, 502, 503, 504];

    /**
     * Seconds allowed for the connect phase of one cURL-arm transfer
     * (finding phlix-server-metadata-033).
     *
     * CURLOPT_TIMEOUT bounds the WHOLE transfer, connect included, so without
     * a separate connect bound a black-holed provider IP spends the entire
     * caller-supplied deadline inside the TCP/TLS handshake before anything is
     * reported — and that cost stacks once per retry attempt. Pinning the
     * connect phase decouples the failure latency of an unreachable provider
     * from the transfer budget: at the shipped 10 s default the two bounds
     * coincide (docs/dev/BLOCKING_IO_EXCEPTIONS.md Exception 2 calls
     * CURLOPT_CONNECTTIMEOUT "a narrower duplicate" for exactly that reason),
     * and for any caller that raises $timeout above it the connect phase can
     * no longer consume the whole budget. 10 s is the documented connect
     * budget and the value every sibling client in the family pins beside its
     * transfer timeout: ImdbDatasetImporter::CONNECT_TIMEOUT_SECONDS,
     * ArtworkStorage::CONNECT_TIMEOUT and S3Client.
     */
    private const CONNECT_TIMEOUT_SECONDS = 10;

    /**
     * Grace added to the transport deadline when waiting on the async
     * Channel (finding phlix-server-metadata-047).
     *
     * The vendor client's own timer fires at `timeout`; popping at exactly
     * the same second raced it — a response that arrived a hair after the
     * deadline landed on a channel nobody read, and the caller gave up on a
     * transfer the transport was about to deliver. Popping at
     * timeout + grace lets the callback's push win the race it used to lose;
     * genuinely late arrivals still land on the (never closed) capacity-1
     * channel and are dropped silently.
     */
    private const ASYNC_POP_GRACE_SECONDS = 2.0;

    /**
     * Hop budget for the app-layer redirect following in requestAsync()
     * (finding phlix-server-metadata-021).
     *
     * The vendor auto-follow re-sends the ORIGINAL headers (and, for query
     * credentials, keeps them inside the followed target) on every hop, so
     * the async client is told `allow_redirects.max = 0` and each hop is
     * rebuilt here — the budget mirrors the vendor default of five so
     * legitimate redirect chains still complete while loops cannot run away.
     */
    private const MAX_REDIRECT_HOPS = 5;

    /**
     * Hard ceiling on the bytes this client will buffer from one response.
     *
     * Group-wide response-size law (finding metadata-011): every metadata HTTP
     * transport bounds the body it accepts from a single provider call, so a
     * hostile or misconfigured upstream cannot force an unbounded in-memory
     * read on the resident worker. The value mirrors the estate precedent in
     * phlix-shared's TrashGuidesProvider (MAX_RESPONSE_BYTES = 33_554_432):
     * comfortably above the largest legitimate metadata payload, small enough
     * to cap the damage. An oversized body aborts as a transport-classified
     * failure — it is never truncated into the JSON decoder and never cached.
     */
    private const MAX_RESPONSE_BYTES = 33_554_432;

    /**
     * Transport auth modes for {@see getResult()}'s credential handling.
     *
     * AUTH_QUERY_PARAM (the default, every pre-existing construction site)
     * stamps the key onto the query string as `api_key` — the only interface
     * v3-era providers (fanart, legacy tvdb, omdb) expose.
     * AUTH_BEARER_IF_TOKEN additionally accepts TMDB v4 API tokens: a
     * JWT-shaped key rides an `Authorization: Bearer` header and the request
     * target carries zero credentials, while a legacy v3 key (or an empty
     * one) keeps the query-param transport unchanged — the mode widens what
     * can authenticate, it never breaks what already did.
     */
    public const AUTH_QUERY_PARAM = 'query_param';
    public const AUTH_BEARER_IF_TOKEN = 'bearer_if_token';

    /**
     * Default User-Agent for every metadata egress. Providers (and the CDNs
     * in front of them) see anonymous traffic from this host otherwise; the
     * shape mirrors the Trakt client's 'PhlixMediaServer/1.0' identification.
     * A caller passing any spelling of `User-Agent` in $headers outranks it.
     */
    public const DEFAULT_USER_AGENT = 'PhlixServer/1.x (+https://phlix.local)';

    /** @var Client|null Async HTTP client instance (lazy initialized). */
    private ?Client $asyncClient = null;

    /**
     * Diagnostics from the most recent failed transport call, or null.
     *
     * Written by {@see requestCurl()} / {@see requestAsync()} on every null
     * (no-response) exit — and cleared at the top of each call so a stale
     * reason can never ride into the next request — and read by the single
     * null branch in {@see getResult()}, which runs synchronously right after
     * the transport call returns, so the value read there is always that
     * call's own.
     *
     * @var array{errno: int|null, error: string|null}|null
     */
    private ?array $lastTransportDiagnostic = null;

    /**
     * Constructor for MetadataHttpClient.
     *
     * @param string $baseUrl Base URL for the API (e.g., 'https://api.themoviedb.org/3')
     * @param string $apiKey API key for authentication
     * @param int $timeout Request timeout in seconds (default: 10)
     * @param ProviderHealthTracker|null $health Optional health tracker (injected in tests).
     * @param string $authMode One of self::AUTH_QUERY_PARAM (default, legacy
     *                         `api_key` query transport) or
     *                         self::AUTH_BEARER_IF_TOKEN (TMDB v4 JWT keys ride
     *                         an Authorization header; anything else falls back
     *                         to the query transport unchanged).
     *
     * @throws \InvalidArgumentException on an unknown $authMode — a typo'd mode
     *         must fail loudly at wiring time, not silently downgrade a
     *         credential that was meant to leave the request target.
     */
    public function __construct(
        string $baseUrl,
        string $apiKey,
        int $timeout = 10,
        ?ProviderHealthTracker $health = null,
        string $authMode = self::AUTH_QUERY_PARAM
    ) {
        if ($authMode !== self::AUTH_QUERY_PARAM && $authMode !== self::AUTH_BEARER_IF_TOKEN) {
            throw new \InvalidArgumentException('Unknown metadata auth mode: ' . $authMode);
        }

        $this->baseUrl = rtrim($baseUrl, '/');
        $this->apiKey = $apiKey;
        $this->timeout = $timeout;
        $this->authMode = $authMode;
        $this->logger = LoggerFactory::get(LogChannels::MEDIA);
        $this->providerLabel = self::deriveProviderLabel($this->baseUrl);
        $this->health = $health ?? new ProviderHealthTracker($this->logger);
    }

    /**
     * Derive a short provider label from a base URL.
     *
     * Falls back to the bare host when the URL is not one of the known
     * providers, so an unrecognised upstream is still labelled rather than
     * being lumped into a shared bucket.
     *
     * @param string $baseUrl Base URL, e.g. `https://api.themoviedb.org/3`.
     *
     * @return string Provider label, e.g. `tmdb`.
     */
    private static function deriveProviderLabel(string $baseUrl): string
    {
        $host = parse_url($baseUrl, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return 'unknown';
        }

        foreach (self::PROVIDER_LABELS as $needle => $label) {
            if (str_contains($host, $needle)) {
                return $label;
            }
        }

        return $host;
    }

    /**
     * Replace the API key stamped onto every outgoing request.
     *
     * Exists so a provider whose key resolved EMPTY at construction can adopt a
     * key that became resolvable later without being rebuilt — see
     * {@see TmdbProvider::refreshApiKeyIfEmpty()}. The provider is a per-worker
     * PHP-DI singleton, so without this the client would keep stamping
     * `api_key=` for the worker's entire lifetime.
     *
     * Safe with respect to the response cache: only 2xx responses are cached,
     * and an unauthenticated TMDB request answers 401, so no empty-key result
     * is ever cached under a key a later authenticated request would hit.
     *
     * @param string $apiKey API key for authentication.
     *
     * @return void
     */
    public function setApiKey(string $apiKey): void
    {
        $this->apiKey = $apiKey;
    }

    /**
     * The short provider label this client reports under, e.g. `tmdb`.
     *
     * @return string Provider label.
     */
    public function providerLabel(): string
    {
        return $this->providerLabel;
    }

    /**
     * The health tracker fed by this client.
     *
     * @return ProviderHealthTracker Aggregate health tracker.
     */
    public function health(): ProviderHealthTracker
    {
        return $this->health;
    }

    /**
     * Gets the async HTTP client, lazy initialized.
     *
     * The `context` option is not decoration: `ConnectionPool::create()`
     * defaults its ssl block to verify_peer=false / verify_peer_name=false /
     * allow_self_signed=true, so a client built with only a timeout does TLS
     * without ANY certificate verification (finding phlix-server-metadata-002
     * — on Select-loop workers the async arm is the live transport, which put
     * the TMDB key on a MITM-able wire). The estate's single strict spelling,
     * {@see TlsStreamContext::verified()}, replaces that block wholesale; see
     * the factory docblock for why the dropped `peer_name` is harmless.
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
     * Perform GET request to metadata API with caching, retry, and backoff.
     *
     * Uses async HTTP client with cooperative wait to avoid blocking event loop.
     * Caches successful 2xx JSON responses with a monotonic-time TTL and LRU
     * eviction. Retries 429/5xx responses with jittered exponential backoff.
     *
     * @param string $endpoint API endpoint path (e.g., '/search/movie')
     * @param array<string, mixed> $params Query parameters to include in request
     * @param array<string, string>|null $headers Optional custom headers
     * @return array<string, mixed>|null Decoded JSON response, or null on any failure
     */
    public function get(string $endpoint, array $params = [], ?array $headers = null): ?array
    {
        return $this->getResult($endpoint, $params, $headers)->body();
    }

    /**
     * Perform GET request and return the classified outcome.
     *
     * Prefer this over {@see get()} wherever the caller logs or branches on the
     * result: `get()` flattens every failure to `null`, which cannot be told
     * apart from a legitimately empty response, whereas the returned
     * {@see MetadataHttpResult} carries the HTTP status and any provider-level
     * status code.
     *
     * Note that a non-2xx response never yields a body here. The client
     * previously returned the decoded *error* body for any non-retryable
     * non-2xx status (an HTTP 401 `{"status_code":7,...}` came back looking
     * like an ordinary response, merely uncached), which is how an invalid API
     * key came to be reported as a "search miss".
     *
     * @param string $endpoint API endpoint path (e.g., '/search/movie')
     * @param array<string, mixed> $params Query parameters to include in request
     * @param array<string, string>|null $headers Optional custom headers
     * @return MetadataHttpResult Classified outcome; never null.
     */
    public function getResult(string $endpoint, array $params = [], ?array $headers = null): MetadataHttpResult
    {
        $cacheKey = md5($endpoint . json_encode($params) . json_encode($headers ?? []));
        $now = $this->monotonicMs();

        // LRU cache hit with valid TTL: unset + reassign keeps it at the
        // logical "most recently used" end of the array.
        if (isset($this->cache[$cacheKey])) {
            $entry = $this->cache[$cacheKey];
            if ($entry['expires_at'] > $now) {
                unset($this->cache[$cacheKey]);
                $this->cache[$cacheKey] = $entry;
                // Counted as a success: only 2xx responses are ever cached, so a
                // hit is evidence the provider served us this body inside the
                // TTL. Without this, a provider answering entirely from cache
                // would show zero lifetime successes and the health tracker
                // would wrongly report "NEVER succeeded" at the first failure.
                $this->health->recordSuccess($this->providerLabel);
                return MetadataHttpResult::success($entry['status'], $entry['body']);
            }
            // Expired: drop (byte-accurately) and refetch.
            $this->forgetCacheEntry($cacheKey);
        }

        $requestHeaders = [
            'Accept' => 'application/json',
        ];

        if ($headers !== null) {
            foreach ($headers as $key => $value) {
                $requestHeaders[$key] = $value;
            }
        }

        // Every metadata egress identifies itself (phlix-server-metadata-041);
        // a caller header under ANY spelling of User-Agent outranks the
        // default, and the case-insensitive scan is what stops the client from
        // emitting two UA lines when a caller spells it 'user-agent'.
        $callerSetsUserAgent = false;
        foreach (array_keys($requestHeaders) as $headerName) {
            if (strcasecmp((string) $headerName, 'User-Agent') === 0) {
                $callerSetsUserAgent = true;
                break;
            }
        }
        if (!$callerSetsUserAgent) {
            $requestHeaders['User-Agent'] = self::DEFAULT_USER_AGENT;
        }

        // Credential transport (phlix-server-metadata-020): in bearer mode a
        // TMDB v4 JWT rides a header and the request target carries zero
        // credentials; v3 keys, empty keys, and every default-mode client keep
        // the legacy `api_key` query param exactly as before. The decision is
        // re-made per request, so a key recovered later via setApiKey() adopts
        // bearer without rebuilding the client. redactUrl() legs below stay as
        // the backstop for every query-param emission.
        if ($this->authMode === self::AUTH_BEARER_IF_TOKEN && self::isBearerToken($this->apiKey)) {
            $requestHeaders['Authorization'] = 'Bearer ' . $this->apiKey;
        } else {
            $params['api_key'] = $this->apiKey;
        }

        $query = http_build_query($params);
        $url = $this->baseUrl . '/' . ltrim($endpoint, '/');
        if ($query !== '') {
            $url .= '?' . $query;
        }

        // SV-3.5: retry loop with jittered exponential backoff for rate-limit
        // (429) and server errors (5xx). Loop retries on retryable statuses
        // until success, non-retryable failure, or max retries exhausted.
        // S-server-metadata-01: the loop also stops at RETRY_WALL_BUDGET_MS
        // of total credited wait (finding -001), whether the credit came from
        // its own backoff schedule or a provider Retry-After instruction
        // (finding -007). The ledger counts PLANNED waits so it is exact in
        // tests whose sleeper records instead of sleeps; real elapsed time
        // (transport included) is the other half of the max() below.
        $loopStartMs = $this->monotonicMs();
        $creditedWaitMs = 0.0;
        for ($attempt = 0; $attempt <= self::RETRY_MAX_RETRIES; $attempt++) {
            // SV-0.4: the async path waits on a Swoole\Coroutine\Channel, which
            // is only valid inside a coroutine (getCid() > 0). Outside a
            // coroutine Channel::pop() returns false immediately = a false
            // timeout, so we must use the blocking cURL client there instead.
            // https + Swoole event loop: async TLS reads also stall (see
            // EventLoopTls), so those requests take the blocking cURL path too.
            $isEventLoop = \Phlix\Common\Runtime\WorkerContext::isEventLoopRunning();
            $inCoroutine = \Phlix\Common\Runtime\WorkerContext::inCoroutine();
            $needsBlocking = !$isEventLoop
                || !$inCoroutine
                || \Phlix\Common\Http\EventLoopTls::requiresBlockingCurl($url);
            $response = $needsBlocking
                ? $this->requestCurl($url, $requestHeaders)
                : $this->requestAsync($url, $requestHeaders);

            if ($response === null) {
                return $this->finishFailure(
                    MetadataHttpResult::fromTransportError(
                        $this->lastTransportDiagnostic['errno'] ?? null,
                        $this->lastTransportDiagnostic['error'] ?? null,
                    ),
                    $endpoint,
                    $url
                );
            }

            $statusCode = $response->getStatusCode();
            $body = (string) $response->getBody();

            // Finding phlix-server-metadata-007: a Retry-After header must
            // reach the wait decision and the terminal failure. Absent or
            // unparseable = null = pure computed backoff (pre-existing
            // behavior, unchanged for providers that send no instruction).
            $retryAfterSeconds = self::parseRetryAfterSeconds($response->getHeaderLine('Retry-After'));

            // metadata-011: refuse an oversized body outright before any status
            // or decoder handling. The check lives at the transport-neutral
            // choke (not only inside requestCurl) because the async path hands
            // back a fully-buffered PSR-7 body that bypasses the cURL write
            // seam entirely. Oversized = transport-classified failure, never a
            // truncated decode, never a cache write.
            if (strlen($body) > $this->maxResponseBytes()) {
                return $this->finishFailure(
                    MetadataHttpResult::fromTransportError(
                        null,
                        'response body exceeds ' . $this->maxResponseBytes() . '-byte cap',
                    ),
                    $endpoint,
                    $url
                );
            }

            // SV-3.5: check retryable status before processing body. If we have
            // more attempts left, sleep with jittered backoff and retry.
            if (in_array($statusCode, self::RETRYABLE_STATUS_CODES, true)) {
                if ($attempt < self::RETRY_MAX_RETRIES) {
                    $backoffMs = $this->computeBackoffDelayMs($attempt);
                    // A Retry-After instruction outranks the computed backoff
                    // when it asks for more time (finding -007); it never
                    // shortens the anti-herd jitter floor.
                    $delayMs = $retryAfterSeconds === null
                        ? $backoffMs
                        : max($backoffMs, (float) $retryAfterSeconds * 1_000);

                    // Wall-budget guard (finding -001): the loop may not cross
                    // RETRY_WALL_BUDGET_MS in total credited wait. The stop
                    // reports the CURRENT response as the terminal failure —
                    // the same shape count-exhaustion produced.
                    $spentMs = max($creditedWaitMs, (float) ($this->monotonicMs() - $loopStartMs));
                    if ($spentMs + $delayMs > (float) self::RETRY_WALL_BUDGET_MS) {
                        $decoded = json_decode($body, true);

                        return $this->finishFailure(
                            MetadataHttpResult::failure(
                                $statusCode === 429
                                    ? MetadataFailureKind::RateLimited
                                    : MetadataFailureKind::ServerError,
                                $statusCode,
                                is_array($decoded) ? self::normalizeKeys($decoded) : null,
                                $retryAfterSeconds
                            ),
                            $endpoint,
                            $url,
                            [
                                'attempts' => $attempt + 1,
                                'wall_budget_stop' => true,
                                'credited_wait_ms' => (int) $spentMs,
                                'planned_delay_ms' => (int) $delayMs,
                            ]
                        );
                    }

                    $creditedWaitMs += $delayMs;

                    $retryLogContext = [
                        'provider' => $this->providerLabel,
                        'endpoint' => $endpoint,
                        'url' => self::redactUrl($url),
                        'status' => $statusCode,
                        'attempt' => $attempt + 1,
                        'delay_ms' => $delayMs,
                    ];
                    if ($retryAfterSeconds !== null) {
                        $retryLogContext['retry_after_seconds'] = $retryAfterSeconds;
                    }
                    $this->logger->info('Metadata HTTP retrying after rate-limit/server error', $retryLogContext);

                    // The sleep goes through a seam so tests can record the
                    // backoff and drive multi-attempt flows without wall-clock
                    // waits — same substitution idiom as requestCurl() below.
                    $this->sleepBeforeRetry($delayMs);
                    continue;
                }

                // Exhausted retries (reachable only while the wall budget
                // still fits the schedule; the guard above is the binding
                // bound for full-throttle runs). Decode the body if we can so
                // the provider's own error message survives into the log.
                $decoded = json_decode($body, true);
                return $this->finishFailure(
                    MetadataHttpResult::failure(
                        $statusCode === 429
                            ? MetadataFailureKind::RateLimited
                            : MetadataFailureKind::ServerError,
                        $statusCode,
                        is_array($decoded) ? self::normalizeKeys($decoded) : null,
                        $retryAfterSeconds
                    ),
                    $endpoint,
                    $url,
                    ['attempts' => $attempt + 1]
                );
            }

            // Non-retryable status (including 2xx, 4xx other than 429):
            // parse and return. A 404 "no results" is a normal empty-result.
            $data = json_decode($body, true);

            if (json_last_error() !== JSON_ERROR_NONE) {
                return $this->finishFailure(
                    MetadataHttpResult::failure(MetadataFailureKind::InvalidBody, $statusCode),
                    $endpoint,
                    $url,
                    ['json_error' => json_last_error_msg()]
                );
            }

            if (!is_array($data)) {
                return $this->finishFailure(
                    MetadataHttpResult::failure(MetadataFailureKind::InvalidBody, $statusCode),
                    $endpoint,
                    $url,
                    ['type' => get_debug_type($data)]
                );
            }

            // Top-level key normalization only — see normalizeKeys() for the
            // honest contract: nested arrays keep their decoded (possibly
            // int) keys, and canonical numeric keys stay int at every level.
            $normalized = self::normalizeKeys($data);

            $result = MetadataHttpResult::classify($statusCode, $normalized);

            if (!$result->isSuccess()) {
                return $this->finishFailure($result, $endpoint, $url);
            }

            // Only successful 2xx responses reach the cache.
            $this->cacheWithLruEviction($cacheKey, $normalized, $statusCode, $now);
            $this->health->recordSuccess($this->providerLabel);

            return $result;
        }

        // Unreachable in practice: the loop either returns or continues, and the
        // final attempt always returns. Kept as a typed terminal for safety.
        return $this->finishFailure(
            MetadataHttpResult::failure(MetadataFailureKind::Transport),
            $endpoint,
            $url
        );
    }

    /**
     * Record, log, and return a failure outcome.
     *
     * Centralises the three things every failure path must do, so a new failure
     * branch cannot accidentally skip the health tracking (which is what made
     * the original defect invisible) or log at the wrong level.
     *
     * @param MetadataHttpResult   $result   Classified failure.
     * @param string               $endpoint Endpoint path, for the log context.
     * @param string               $url      Full request URL (redacted before logging).
     * @param array<string, mixed> $extra    Additional log context.
     *
     * @return MetadataHttpResult The same result, for `return`-chaining.
     */
    private function finishFailure(
        MetadataHttpResult $result,
        string $endpoint,
        string $url,
        array $extra = []
    ): MetadataHttpResult {
        $context = array_merge($extra, $result->logContext(), [
            'provider' => $this->providerLabel,
            'endpoint' => $endpoint,
            'url' => self::redactUrl($url),
            'reason' => $result->kind->reason(),
        ]);

        // NotFound is a legitimate negative answer, so it neither escalates nor
        // logs above DEBUG — see MetadataFailureKind::isBenign().
        if ($result->countsAgainstHealth()) {
            $this->health->recordFailure($this->providerLabel, $result->kind, [
                'endpoint' => $endpoint,
            ]);
        }

        $this->logger->log(
            $result->kind->logLevel(),
            'Metadata HTTP request did not return data',
            $context
        );

        return $result;
    }

    /**
     * Assign the top-level JSON object's keys through a string cast.
     *
     * The contract is deliberately SHALLOW and is stated honestly here rather
     * than asserted as more than it is:
     *
     * - Only the top level is walked. Nested arrays keep whatever keys
     *   `json_decode()` gave them; consumers (the MetadataValue accessors)
     *   tolerate integer keys at depth and must keep doing so.
     * - Even at the top level the cast cannot FORCE a string key: PHP
     *   re-coerces canonical decimal-integer keys (the string '7' lands as
     *   int 7 on assignment). Provider payloads are JSON objects whose
     *   top-level keys are non-numeric in practice, so the cast is a
     *   static-analysis affordance for the array<string, mixed> shape, not
     *   a runtime transformation of numeric keys.
     *
     * Recursing was considered and rejected: it would walk every decoded byte
     * of payloads that run to hundreds of KB per request while producing no
     * observable key change (same coercion floor at depth), so the honest
     * resolution is this docblock scoping the contract to what it really
     * guarantees.
     *
     * @param array<array-key, mixed> $data Decoded JSON array.
     *
     * @return array<string, mixed> Same values under top-level string-cast keys
     *                              (canonical numeric keys remain int — PHP's
     *                              key-coercion floor, documented above).
     */
    private static function normalizeKeys(array $data): array
    {
        $normalized = [];
        foreach ($data as $k => $v) {
            $normalized[(string) $k] = $v;
        }

        return $normalized;
    }

    /**
     * Is this credential a bearer-capable TMDB v4 API token?
     *
     * v4 tokens are JWTs — three dot-separated base64url segments whose first
     * chunk encodes '{"', hence the 'eyJ' prefix — and only that shape is
     * accepted in an Authorization header. A v3 key (32 hex chars) sent as
     * Bearer is rejected upstream, so anything not matching keeps the legacy
     * query-param transport. Pure shape test, no network, no key material in
     * the outcome.
     */
    private static function isBearerToken(string $key): bool
    {
        return $key !== '' && str_starts_with($key, 'eyJ') && substr_count($key, '.') === 2;
    }

    /**
     * Strip the API key from a URL before it reaches a log file.
     *
     * These URLs carry `api_key=` in the query string, and the failure paths
     * here log at ERROR — without this, every auth failure would write the
     * provider credential into `.logs/` in plaintext.
     *
     * @param string $url Full request URL.
     *
     * @return string URL with any api_key/apikey/token value replaced.
     */
    private static function redactUrl(string $url): string
    {
        $redacted = preg_replace(
            '/([?&](?:api_key|apikey|api-key|token|access_token)=)[^&]*/i',
            '$1REDACTED',
            $url
        );

        return $redacted ?? $url;
    }

    /**
     * Store a cache entry, enforcing both ceilings with LRU eviction.
     *
     * Uses the same unset-then-reassign pattern as {@see ItemRepository::$genreFacetCache}
     * to ensure freshly-touched entries stay at the logical "end" of the PHP
     * array so array_key_first() correctly identifies the oldest entry for
     * eviction. The stored body's approximate serialized size is measured here
     * and kept on the entry so {@see forgetCacheEntry()} can decrement
     * {@see $cacheBytes} without re-serializing; either ceiling (entry count or
     * bytes) trips the eviction scan.
     *
     * @param string $cacheKey Cache key.
     * @param array<string, mixed> $body Decoded JSON body.
     * @param int $status HTTP status the body was served under (always 2xx).
     * @param int $now Monotonic ms timestamp from {@see monotonicMs()}.
     */
    private function cacheWithLruEviction(string $cacheKey, array $body, int $status, int $now): void
    {
        $this->forgetCacheEntry($cacheKey);
        $bytes = strlen(serialize($body));
        $this->cache[$cacheKey] = [
            'body' => $body,
            'status' => $status,
            'expires_at' => $now + self::CACHE_TTL_MS,
            'bytes' => $bytes,
        ];
        $this->cacheBytes += $bytes;

        if (count($this->cache) > self::CACHE_MAX || $this->cacheBytes > self::CACHE_BYTE_BUDGET) {
            $this->evictCache($now);
        }
    }

    /**
     * Remove one cache entry, keeping {@see $cacheBytes} in step.
     *
     * The single removal path for {@see $cache}: every drop (expiry, eviction,
     * re-store of the same key) must go through here so the running byte total
     * never drifts from the store.
     *
     * @param string $cacheKey Cache key to forget; absent keys are a no-op.
     */
    private function forgetCacheEntry(string $cacheKey): void
    {
        if (!isset($this->cache[$cacheKey])) {
            return;
        }

        $this->cacheBytes -= $this->cache[$cacheKey]['bytes'];
        unset($this->cache[$cacheKey]);
    }

    /**
     * Eviction scan run when either cache ceiling is tripped on store.
     *
     * Phase one purges every entry whose TTL has passed — the keys are already
     * being walked, so expired-but-cold entries that only a same-key re-lookup
     * would ever collect are dropped opportunistically instead of lingering to
     * the count ceiling. Phase two trims oldest-first until both ceilings hold
     * again. The loop breaks on an empty store: a single body larger than the
     * whole budget is therefore not retained even on its own first store — the
     * ceiling wins over caching one oversized payload.
     *
     * @param int $now Monotonic ms timestamp from {@see monotonicMs()}.
     */
    private function evictCache(int $now): void
    {
        foreach ($this->cache as $cacheKey => $entry) {
            if ($entry['expires_at'] <= $now) {
                $this->forgetCacheEntry($cacheKey);
            }
        }

        while (count($this->cache) > self::CACHE_MAX || $this->cacheBytes > self::CACHE_BYTE_BUDGET) {
            $oldest = array_key_first($this->cache);
            if ($oldest === null) {
                break;
            }

            $this->forgetCacheEntry($oldest);
        }
    }

    /**
     * Compute jittered exponential backoff delay for retry attempt $attempt.
     *
     * Delay = min(RETRY_BASE_DELAY_MS * 2^attempt, RETRY_MAX_DELAY_MS) + jitter.
     * Jitter is a random value in [0, delay] to prevent thundering-herd when
     * multiple clients recover from a shared outage simultaneously.
     *
     * @param int $attempt Zero-based attempt index (0 = first retry).
     *
     * @return float Delay in milliseconds (float for usleep compatibility).
     */
    protected function computeBackoffDelayMs(int $attempt): float
    {
        $delay = min(self::RETRY_BASE_DELAY_MS * (2 ** $attempt), self::RETRY_MAX_DELAY_MS);
        // Uniform jitter in [0, delay].
        $jitter = mt_rand(0, (int) $delay);
        return (float) ($delay + $jitter);
    }

    /**
     * Parse a Retry-After header value into whole seconds to wait (RFC 9110
     * allows delta-seconds and an HTTP-date; finding phlix-server-metadata-007).
     *
     * A negative or plus-signed value is refused as null: a provider asking
     * us to wait minus five seconds is not an instruction, and silently
     * clamping it would credit a discount against the computed backoff. A
     * past HTTP-date legitimately parses to zero (the wait already elapsed).
     * Unparseable values are null = no instruction, pure computed backoff.
     *
     * @param string|null $headerValue Raw header value ('' when the header is absent).
     *
     * @return int|null Whole seconds to wait, or null when no usable instruction arrived.
     */
    public static function parseRetryAfterSeconds(?string $headerValue): ?int
    {
        if ($headerValue === null || trim($headerValue) === '') {
            return null;
        }

        $value = trim($headerValue);
        if (str_starts_with($value, '-') || str_starts_with($value, '+')) {
            return null;
        }

        if (ctype_digit($value)) {
            return (int) $value;
        }

        $timestamp = strtotime($value);
        if ($timestamp === false) {
            return null;
        }

        return max(0, $timestamp - time());
    }

    /**
     * Fold one raw cURL response-header line into the carry map — the body of
     * the {@see CURLOPT_HEADERFUNCTION} callback requestCurl() installs
     * (S-server-metadata-01 r2: what lived inline in that closure is now a
     * seam in its own right, so raw wire header blocks feed through the exact
     * production code instead of being observable only behind a transport
     * double that replaced requestCurl wholesale — the missing conviction the
     * round-1 review named for finding phlix-server-metadata-007).
     *
     * A status line carries no colon and is skipped; every other line splits
     * once on ':', both sides trimmed. The return is the byte length cURL
     * demands from a header callback — returning anything short of the full
     * line length aborts the transfer.
     *
     * @param array<string, string> $carry The name=>value response-header map
     *                                       accumulated for one transfer.
     *
     * @return int The full line length, as the cURL header callback contract demands.
     */
    public static function absorbResponseHeaderLine(array &$carry, string $line): int
    {
        $length = strlen($line);
        $parts = explode(':', $line, 2);
        if (count($parts) === 2) {
            $carry[trim($parts[0])] = trim($parts[1]);
        }

        return $length;
    }

    /**
     * Sleep the computed backoff before the next retry attempt.
     *
     * Protected to provide a seam: a test can substitute this to record the
     * delays the real loop chose (and prove the loop reached the sleep at all)
     * without the suite paying tens of seconds of wall-clock time per
     * exhausted-retry scenario — the same substitution idiom as
     * {@see \Phlix\Webhooks\WebhookDispatcher::sleepMilliseconds()} and the
     * {@see requestCurl()} transport seam in this class. In production the
     * usleep only yields cooperatively inside a coroutine because
     * SWOOLE_HOOK_SLEEP is in the curated hook allowlist
     * (src/Server/Runtime/SwooleRuntime.php SAFE_HOOK_NAMES); outside a
     * coroutine it is a real freeze of the worker. That posture is exactly
     * why the loop above credits every wait against RETRY_WALL_BUDGET_MS —
     * the total stall of one call is bounded at 30 s, not the old worst-case
     * ~62 s of sleeping. The cURL transfers themselves are the blocking cost
     * registered in docs/dev/BLOCKING_IO_EXCEPTIONS.md (Exception 2).
     *
     * @param float $delayMs Delay in milliseconds from {@see computeBackoffDelayMs()}.
     */
    protected function sleepBeforeRetry(float $delayMs): void
    {
        usleep((int) ($delayMs * 1_000));
    }

    /**
     * Return a monotonic millisecond timestamp for cache TTL and backoff timing.
     *
     * Uses hrtime(true) which is monotonically increasing and immune to NTP
     * clock steps, DST changes, and manual clock adjustments.
     *
     * @return int Monotonic milliseconds.
     */
    private function monotonicMs(): int
    {
        return (int) (hrtime(true) / 1_000_000);
    }

    /**
     * Perform an async HTTP request with cooperative wait via Channel.
     *
     * Redirects are never followed by the transport (finding
     * phlix-server-metadata-021): every dispatch pins `allow_redirects` to a
     * zero hop budget, and any 3xx carrying a `Location` is rebuilt here —
     * a cross-host hop sheds the credential headers and the query credential
     * family before the next request leaves, so an api_key or bearer token
     * can only ever reach the host the caller actually targeted. A sync
     * throw from the dispatch is contained (finding
     * phlix-server-metadata-047): the contract to the caller stays
     * `?ResponseInterface` — null with a diagnostic, never an exception
     * escaping `getResult()`.
     *
     * @param string $url Full URL to request
     * @param array<string, string> $headers Request headers
     * @return ResponseInterface|null Response or null on error/timeout
     */
    private function requestAsync(string $url, array $headers): ?ResponseInterface
    {
        $this->lastTransportDiagnostic = null;

        $client = $this->getAsyncClient();

        $hopUrl = $url;
        $hopHeaders = $headers;

        for ($hop = 0; $hop <= self::MAX_REDIRECT_HOPS; $hop++) {
            // State shared between callback and channel
            $state = [
                'response' => null,
                'error' => null,
            ];

            // Channel-based wait: push is called by success/error callbacks,
            // and pop() yields to the coroutine scheduler until done or
            // timeout. The channel is deliberately never closed: an arrival
            // that settles after the pop expired (the timeout arm below)
            // pushes into it and is dropped silently — the -047 contract
            // that a late response costs zero warnings.
            $channel = new \Swoole\Coroutine\Channel(1);

            $options = [
                'method' => 'GET',
                'headers' => $hopHeaders,
                // The vendor default ['max' => 5] re-sends these headers
                // across hosts; hop handling moved app-side (-021). The
                // literal must stay the array form — the vendor reads
                // ['max'] off it, and `false` would warn every dispatch.
                'allow_redirects' => ['max' => 0],
                'success' => static function (ResponseInterface $response) use (&$state, $channel): void {
                    $state['response'] = $response;
                    $channel->push(true);
                },
                'error' => static function (\Throwable $error) use (&$state, $channel): void {
                    $state['error'] = $error;
                    $channel->push(true);
                },
            ];

            try {
                // Initiate async request (non-blocking)
                $client->request($hopUrl, $options);
            } catch (\Throwable $exception) {
                // A malformed request target (or any sync throw from the
                // transport) used to escape the ?ResponseInterface contract
                // and crash the coroutine — metadata-047. It is now the
                // same honest transport failure the cURL legs report.
                $this->lastTransportDiagnostic = [
                    'errno' => null,
                    'error' => self::redactUrl($exception->getMessage()),
                ];
                return null;
            }

            // Pop beyond the transport's own deadline: the vendor timer
            // fires at `timeout`, and a response landing in the same tick
            // lost the race to the bare pop (-047). The grace window lets
            // the about-to-complete transfer deliver instead of being
            // abandoned at the finish line.
            $channel->pop((float) ($this->timeout + self::ASYNC_POP_GRACE_SECONDS));

            $error = $state['error'];

            if ($error !== null) {
                // Keep the async path's failure reason as informative as the cURL
                // path's — the error callback contract already receives a
                // Throwable; until now it was dropped on the floor. The errno
                // stays null deliberately: this leg has no cURL handle, so the
                // curl_errno() domain does not apply, and Throwable::getCode()
                // lives in a foreign space (0 decodes as CURLE_OK, socket errnos
                // masquerade as curl codes). The redacted reason carries the
                // diagnosis.
                $this->lastTransportDiagnostic = [
                    'errno' => null,
                    'error' => self::redactUrl($error->getMessage()),
                ];
                return null;
            }

            $response = $state['response'];

            if ($response instanceof ResponseInterface) {
                $statusCode = $response->getStatusCode();
                if ($statusCode < 300 || $statusCode >= 400) {
                    return $response;
                }

                $location = $response->getHeaderLine('Location');
                if ($location === '') {
                    // A 3xx without a target (e.g. 304) is not a hop the
                    // client can take; surface it to status classification.
                    return $response;
                }

                if ($hop === self::MAX_REDIRECT_HOPS) {
                    $this->lastTransportDiagnostic = [
                        'errno' => null,
                        'error' => sprintf('redirect chain exceeded %d hops', self::MAX_REDIRECT_HOPS),
                    ];
                    return null;
                }

                $next = self::resolveRedirectTarget($hopUrl, $location);
                if ($next === null) {
                    // An unparseable Location did not complete as a redirect;
                    // the original 3xx surfaces to the caller's status
                    // classification rather than being re-dispatched blindly.
                    return $response;
                }

                if (self::isCrossHost($hopUrl, $next)) {
                    // The credential firebreak (-021): the next hop leaves
                    // with no Authorization header and no query credentials.
                    $hopHeaders = self::stripCredentialHeaders($hopHeaders);
                    $next = self::stripQueryCredentials($next);
                }

                $hopUrl = $next;
                continue;
            }

            // Neither callback ran before the pop (with grace) timed out (or
            // the pop returned false outside a coroutine — see the SV-0.4
            // guard at the call site).
            $this->lastTransportDiagnostic = [
                'errno' => null,
                'error' => sprintf('no async response within %ds', $this->timeout),
            ];
            return null;
        }

        return null;
    }

    /**
     * Resolve a redirect `Location` against the URL that produced it.
     *
     * Mirrors the vendor's own semantics (`Workerman\Psr7\UriResolver`
     * against the request URI) so relative Locations stay legal; a target
     * without scheme+host is refused — dispatching one would be worse than
     * surfacing the 3xx.
     *
     * @param string $base     The URL just requested (absolute).
     * @param string $location The raw Location header value.
     *
     * @return string|null The absolute next URL, or null when unresolvable.
     */
    private static function resolveRedirectTarget(string $base, string $location): ?string
    {
        try {
            $resolved = UriResolver::resolve(new Uri($base), new Uri($location));
        } catch (\Throwable) {
            return null;
        }

        if ($resolved->getScheme() === '' || $resolved->getHost() === '') {
            return null;
        }

        return (string) $resolved;
    }

    /**
     * Whether a hop changes host — the trust boundary credentials must not
     * cross (finding phlix-server-metadata-021).
     *
     * An unparseable side counts as cross-host (fail-closed on stripping).
     * Same host with a different port keeps credentials: the certificate
     * name the provider proved owns is unchanged.
     */
    private static function isCrossHost(string $from, string $to): bool
    {
        $a = parse_url($from, PHP_URL_HOST);
        $b = parse_url($to, PHP_URL_HOST);
        if (!is_string($a) || !is_string($b)) {
            return true;
        }

        return strcasecmp($a, $b) !== 0;
    }

    /**
     * Drop every credential header (case-insensitively) before a cross-host
     * hop. Metadata egress carries exactly one credential header today;
     * keeping the filter name-keyed (not positional) so future bearer
     * families are covered by the same law.
     *
     * @param array<string, string> $headers
     *
     * @return array<string, string>
     */
    private static function stripCredentialHeaders(array $headers): array
    {
        foreach (array_keys($headers) as $name) {
            if (strtolower((string) $name) === 'authorization') {
                unset($headers[$name]);
            }
        }

        return $headers;
    }

    /**
     * Drop the query credential family from a redirect target, the exact key
     * set {@see redactUrl()} treats as secret.
     *
     * The rebuild only runs when a credential key is actually present in
     * textual form ({@see redactUrl()}'s shape) — URLs without credentials
     * are returned byte-identical, and the rebuilt ones carry only
     * http_build_query-shaped keys by construction at the call site.
     */
    private static function stripQueryCredentials(string $url): string
    {
        if (preg_match('/[?&](?:api_key|apikey|api-key|token|access_token)=/i', $url) !== 1) {
            return $url;
        }

        $parts = parse_url($url);
        if ($parts === false || !isset($parts['query'])) {
            return $url;
        }

        parse_str($parts['query'], $params);
        foreach (['api_key', 'apikey', 'api-key', 'token', 'access_token'] as $key) {
            unset($params[$key]);
        }

        $rebuilt = ($parts['scheme'] ?? 'http') . '://' . ($parts['host'] ?? '')
            . (isset($parts['port']) ? ':' . $parts['port'] : '')
            . ($parts['path'] ?? '');
        if ($params !== []) {
            $rebuilt .= '?' . http_build_query($params);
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
     * stay kilobytes instead of 32 MiB, exercising the real transport code
     * paths without memory theater.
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
     * instant the cap would be crossed — the oversized remainder is never
     * buffered. Pure and public (static) so it is unit-testable without
     * reflection or a live socket. (The old public-static stream-context
     * helper this once cross-referenced was retired with S-metadata-02 —
     * the TLS posture it documented is now pinned at the real
     * construction sites; see MetadataHttpClientTlsTest.)
     *
     * @param string     $chunk  One receive buffer from the transport.
     * @param string     $buffer Accumulated body (by reference).
     * @param int        $cap    Hard byte ceiling for the whole body.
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
     * Fallback synchronous cURL request for CLI/testing contexts where no
     * Workerman event loop is running.
     *
     * Protected rather than private to provide a seam: a test can override just
     * the transport and exercise the real status-handling logic in
     * {@see getResult()}, which is where the 401-body-returned-as-data defect
     * lived.
     *
     * @param array<string, string> $headers Request headers
     * @return ResponseInterface|null Response or null on error
     */
    protected function requestCurl(string $url, array $headers): ?ResponseInterface
    {
        $this->lastTransportDiagnostic = null;

        if ($url === '') {
            $this->lastTransportDiagnostic = ['errno' => null, 'error' => 'empty request URL'];
            return null;
        }

        $ch = curl_init();
        if ($ch === false) {
            $this->lastTransportDiagnostic = ['errno' => null, 'error' => 'curl_init() failed'];
            return null;
        }

        $headerLines = [];
        foreach ($headers as $key => $value) {
            $headerLines[] = "$key: $value";
        }

        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeout);
        // Finding phlix-server-metadata-033: bound the connect phase on its
        // own so a black-holed provider IP cannot consume the whole transfer
        // budget before the first byte is even attempted. Set AFTER TIMEOUT in
        // the same arm — the option-shape test pins the adjacency; see
        // CONNECT_TIMEOUT_SECONDS for why the value is 10.
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, self::CONNECT_TIMEOUT_SECONDS);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headerLines);

        // Finding phlix-server-metadata-009: libcurl verifies peers by
        // default, but defaults are environment-dependent behavior — a
        // global curlrc, a build flag, or a future option shuffle could
        // silently un-verify the leg that carries the provider key. Pin the
        // posture the async arm now inherits from TlsStreamContext, spelled
        // as curl's own strictest pair (peer + hostname).
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

        // Finding phlix-server-metadata-021 counterpart: the async arm now
        // refuses transport-side following outright; the curl legs were
        // already immune only because FOLLOWLOCATION defaults off. Pin the
        // default so a future global option drift cannot turn the curl path
        // into the credential-leak path the async path just lost.
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, false);

        // Finding phlix-server-metadata-007: the curl path used to hand back a
        // Response built with an EMPTY header map, so a provider's Retry-After
        // was unrecoverable on exactly the transport that serves non-coroutine
        // workers. Capture response headers the way the Trakt HttpClient
        // precedent does (CURLOPT_HEADERFUNCTION into a name=>value map).
        $responseHeaders = [];
        curl_setopt(
            $ch,
            CURLOPT_HEADERFUNCTION,
            static function ($handle, string $header) use (&$responseHeaders): int {
                return self::absorbResponseHeaderLine($responseHeaders, $header);
            }
        );

        // metadata-011: accumulate through a bounded write callback instead of
        // RETURNTRANSFER, so an oversized response aborts mid-transfer (the
        // moment cap+1 bytes would exist) rather than after the whole body is
        // already resident in memory.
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
        $statusCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

        if ($overflow) {
            // The transfer died on our own write-error abort: report the cap,
            // not the generic write message, so the log says what happened.
            $this->lastTransportDiagnostic = [
                'errno' => curl_errno($ch),
                'error' => 'response body exceeds ' . $cap . '-byte cap',
            ];
            return null;
        }

        if ($result === false) {
            // The failed transfer's reason (NXDOMAIN vs TLS rejection vs
            // timeout vs refused connect are all operationally different)
            // must survive into the result — a bare null discarded them and
            // made every transport failure log identically.
            $this->lastTransportDiagnostic = [
                'errno' => curl_errno($ch),
                'error' => self::redactUrl(curl_error($ch)),
            ];
            return null;
        }

        return new \Workerman\Http\Response($statusCode, $responseHeaders, $buffer);
    }

    /**
     * Clear the response cache.
     *
     * Resets the running byte total alongside the store; both must move
     * together or the byte ceiling mis-enforces after a clear.
     *
     * @return void
     */
    public function clearCache(): void
    {
        $this->cache = [];
        $this->cacheBytes = 0;
    }
}
