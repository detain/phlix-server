<?php

/**
 * Phlix media server component: Admin.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Admin;

use Phlix\Common\Http\TlsStreamContext;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Workerman\Coroutine;
use Workerman\Http\Client;

/**
 * Minimal S3-compatible object storage client using plain HTTP and AWS Signature V4.
 *
 * Uses workerman/http-client for non-blocking async HTTP that yields to the
 * event loop instead of blocking with cURL.
 *
 * Supports: upload, download, listObjects, deleteObject operations against
 * any S3-compatible service (AWS S3, MinIO, Backblaze B2, etc.).
 *
 * ## Endpoint scheme law (phlix-server-platform-038)
 *
 * An endpoint without a scheme defaults to `https`; a bare `http` endpoint is
 * UPGRADED to `https` unless the operator explicitly opts into cleartext
 * transport with the constructor's `allowInsecure` flag (e.g. a MinIO instance
 * on a private network without certs). A foreign scheme (`ftp://`, `s3://`) is
 * a configuration error and throws. Async legs run over
 * {@see TlsStreamContext::verified()} — the vendor pool otherwise dials with
 * certificate verification OFF.
 *
 * ## SigV4 signing law (phlix-server-platform-002/-008/-011)
 *
 * The canonical URI, the canonical query string and the host authority are
 * produced by the SAME functions that build the wire request
 * ({@see requestPath()}, {@see canonicalQuery()}, {@see endpointAuthority()}):
 * what is signed IS what is sent, structurally. Concretely — object keys are
 * LITERAL names percent-encoded per segment with '/' preserved (the S3
 * "no-normalisation" flavour of SigV4, never a rawurlencode of the whole
 * key), a custom endpoint is path-style so the signed canonical URI carries
 * the bucket SEGMENT, and the Host header (URL and signature alike) carries
 * any non-default port. The three divergences this closes each made requests
 * a SignatureDoesNotMatch on real deployments: slashed keys on every host,
 * every MinIO path-style URL with a port, and list prefixes whose wire query
 * (`http_build_query`) disagreed with the signed one.
 *
 * ## Transport resilience (phlix-server-platform-013/-018/-019/-045/-046)
 *
 * Bodies move as streams, not strings: uploads feed cURL a read callback and
 * downloads stream into a sibling `.part` file that is renamed onto the
 * destination only after a 200 transfer completed (never a partial write over
 * good bytes). cURL handles close in `finally`, every leg has a connect
 * timeout separate from the transfer timeout, and response headers are
 * captured onto the returned PSR-7 response (ETag included — downloads can
 * now be verified). Transient failures run a BOUNDED retry ladder mirroring
 * the {@see \Phlix\Webhooks\WebhookDispatcher} posture — throttles, 5xx and
 * transport errors/timeout retried with exponential backoff + jitter capped at
 * one second per sleep; permanent 4xx answers are returned to the caller
 * unwasted. List pagination follows `IsTruncated`/`NextContinuationToken` so a
 * bucket past 1000 keys is no longer silently truncated. The async leg
 * distinguishes vendor transport errors from its own wait-deadline timeout;
 * workerman/http-client offers no per-request abort handle, so a deadlined
 * request's late callbacks simply find their waiter gone (documented at
 * {@see requestAsync()}), and its string-only body option means the async leg
 * cannot stream an upload — large transfers take the streaming cURL leg.
 *
 * @package Phlix\Admin
 */
class S3Client
{
    /**
     * SHA-256 of the empty payload — S3 requires the hash header on GET and
     * DELETE requests too, where there is no body to hash.
     */
    private const EMPTY_SHA256 = 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855';

    /** Dial budget for one connection attempt (platform-045: a black-holed host must not hold the caller for the full transfer budget). */
    private const CONNECT_TIMEOUT_SECONDS = 10;

    /** Whole-transfer budget for one attempt. */
    private const TRANSFER_TIMEOUT_SECONDS = 60;

    /**
     * Async wait ceiling — one transfer budget plus a grace margin, so the
     * vendor's own pool timeouts surface as ERROR callbacks inside the window
     * and a missed pop is genuinely a TIMEOUT outcome (platform-018).
     */
    private const ASYNC_WAIT_TIMEOUT_SECONDS = 65;

    /**
     * Bounded retry ladder over the dispatcher family (platform-045/-046):
     * transport failures and these statuses are retried, every other status
     * (auth/config 4xx) is a permanent answer the caller must see immediately.
     */
    private const RETRY_MAX_ATTEMPTS = 3;
    private const RETRY_BASE_DELAY_MS = 250;
    private const RETRY_MAX_DELAY_MS = 500;
    private const RETRY_CEILING_MS = 1000;

    /** @var list<int> Statuses worth another attempt — a named subset, deliberately not "all non-2xx". */
    private const RETRYABLE_STATUS_CODES = [429, 500, 502, 503, 504];

    private string $region;
    private string $accessKey;
    private string $secretKey;
    private string $endpoint;

    /** @var Client|null Async HTTP client instance (lazy initialized). */
    private ?Client $asyncClient = null;

    /**
     * Memoised parse of {@see $endpoint} — scheme, host, non-default port and
     * path prefix — shared by the URL builder and the signature so the two
     * can never disagree about the authority. Null until first use; an empty
     * endpoint (AWS default) never parses it.
     *
     * @var array{scheme: string, host: string, port: int|null, path: string}|null
     */
    private ?array $endpointParts = null;

    /**
     * Determinism test seam ONLY: when non-null, {@see doRequest()} routes to
     * this callable instead of the cURL/async transports, so the test suite
     * can capture exactly what would go on the wire. Injected through the
     * constructor's optional argument by tests/Unit/Admin/S3ClientTest.php;
     * always null in production, where the cURL/async fork below is the whole
     * story. The body is a stream resource for uploads on the cURL leg (the
     * seam receives exactly what would be sent, resource included).
     *
     * @var (callable(string, string, string|resource|null, array<string, string>): ?ResponseInterface)|null
     */
    private $transport = null;

    /**
     * @param string $region AWS region (e.g., 'us-east-1')
     * @param string $accessKey AWS access key ID
     * @param string $secretKey AWS secret access key
     * @param string $endpoint S3 endpoint URL (empty for AWS S3, set for MinIO/Backblaze)
     * @param bool $allowInsecure Explicit opt-in to cleartext http transport.
     *        Without it, a bare host gets https and an http:// endpoint is
     *        upgraded to https:// (see the class docblock's endpoint scheme law).
     * @param (callable(string, string, string|resource|null, array<string,string>): ?ResponseInterface)|null $transport
     *        Determinism test seam (see the $transport property); production
     *        callers never pass it.
     */
    public function __construct(
        string $region,
        string $accessKey,
        string $secretKey,
        string $endpoint = '',
        bool $allowInsecure = false,
        ?callable $transport = null,
    ) {
        $this->region = $region;
        $this->accessKey = $accessKey;
        $this->secretKey = $secretKey;
        $this->endpoint = self::normalizeEndpoint($endpoint, $allowInsecure);
        $this->transport = $transport;
    }

    /**
     * Apply the endpoint scheme law (see the class docblock): scheme-less hosts
     * default to https, http stays cleartext only under the explicit
     * allow-insecure flag, and any other scheme is a fail-loud configuration
     * error.
     *
     * @param string $endpoint Raw operator-configured endpoint.
     * @param bool $allowInsecure Whether cleartext transport was opted into.
     *
     * @throws RuntimeException on a foreign (non-http/https) endpoint scheme.
     *
     * @return string The endpoint with a verified-transport scheme enforced.
     */
    private static function normalizeEndpoint(string $endpoint, bool $allowInsecure): string
    {
        $endpoint = rtrim($endpoint, '/');
        if ($endpoint === '') {
            return '';
        }

        // `://` (not just `:`) is the scheme test: a bare `minio:9000` carries
        // a colon but no scheme and must default to https, not parse as one.
        if (preg_match('#^([a-z][a-z0-9+.\-]*)://#i', $endpoint, $m) !== 1) {
            return 'https://' . $endpoint;
        }

        $scheme = strtolower($m[1]);
        if ($scheme === 'https') {
            return $endpoint;
        }

        if ($scheme === 'http') {
            return $allowInsecure ? $endpoint : 'https' . substr($endpoint, 4);
        }

        throw new RuntimeException(
            'S3 endpoint scheme must be https, or http with the allow-insecure'
            . ' flag, or no scheme at all; got ' . $endpoint
        );
    }

    /**
     * Gets the async HTTP client, lazy initialized.
     *
     * Both timeouts are pool/client-level — the vendor Client honours no
     * per-request dial budget — so the connect timeout lives here next to the
     * transfer timeout (platform-045: a black-holed endpoint used to burn the
     * full 60s before the failure surfaced).
     */
    private function getAsyncClient(): Client
    {
        if ($this->asyncClient === null) {
            $this->asyncClient = new Client([
                'timeout' => self::TRANSFER_TIMEOUT_SECONDS,
                'connect_timeout' => self::CONNECT_TIMEOUT_SECONDS,
                'context' => TlsStreamContext::verified(),
            ]);
        }
        return $this->asyncClient;
    }

    /**
     * Upload a file to S3 using PUT Object.
     *
     * The checksum is verified BEFORE anything leaves the process (platform-013
     * also retired the whole-file slurp): the payload travels to the transport
     * as an open stream — the cURL leg reads it through a read callback, so a
     * multi-gigabyte cluster backup never sits in worker memory as a string.
     * doRequest() rewinds the stream between retry attempts, keeping retries
     * byte-identical to the signed body.
     *
     * @param string $bucket S3 bucket name
     * @param string $key Object key (path within bucket)
     * @param string $filePath Local file path to upload
     * @param string $checksum Expected SHA-256 checksum (verified before sending)
     * @return bool True on success
     */
    public function upload(string $bucket, string $key, string $filePath, string $checksum): bool
    {
        if (!file_exists($filePath)) {
            return false;
        }

        $actualChecksum = hash_file('sha256', $filePath);
        if ($actualChecksum === false) {
            return false;
        }
        if (strtolower($actualChecksum) !== strtolower($checksum)) {
            return false;
        }

        $size = filesize($filePath);
        $stream = $size === false ? false : fopen($filePath, 'rb');
        if ($stream === false) {
            return false;
        }

        $url = $this->buildUrl($bucket, $key);
        $headers = $this->buildAuthHeaders('PUT', $bucket, $key, $actualChecksum);
        $headers['Content-Length'] = (string) $size;
        $headers['Content-Type'] = 'application/octet-stream';

        try {
            $response = $this->doRequest('PUT', $url, $stream, $headers);
        } finally {
            fclose($stream);
        }

        return $response !== null && $response->getStatusCode() >= 200 && $response->getStatusCode() < 300;
    }

    /**
     * Download an object from S3.
     *
     * The response body streams into a sibling `.part` file in the destination
     * DIRECTORY (rename is only atomic within one filesystem) and is promoted
     * onto the destination only after the transfer completed with a 200 — a
     * failed pull can never leave a partial file over good bytes, and the temp
     * file is unlinked on every non-success path (platform-013). Note the
     * visible side effect this adds: a failed download may leave the
     * destination directory created (it used to be created only on success).
     *
     * @param string $bucket S3 bucket name
     * @param string $key Object key
     * @param string $destination Local file path to write to
     * @return bool True on success
     */
    public function download(string $bucket, string $key, string $destination): bool
    {
        $url = $this->buildUrl($bucket, $key);
        $headers = $this->buildAuthHeaders('GET', $bucket, $key, self::EMPTY_SHA256);

        $dir = dirname($destination);
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            return false;
        }

        $tempPath = $dir . '/.' . basename($destination) . '.' . bin2hex(random_bytes(8)) . '.part';
        $sink = fopen($tempPath, 'wb');
        if ($sink === false) {
            return false;
        }

        $promoted = false;
        try {
            $response = $this->doRequest('GET', $url, null, $headers, $sink);
            if ($response === null || $response->getStatusCode() !== 200) {
                return false;
            }

            $promoted = rename($tempPath, $destination);
            return $promoted;
        } finally {
            fclose($sink);
            if (!$promoted) {
                @unlink($tempPath);
            }
        }
    }

    /**
     * List objects in a bucket with optional prefix filter.
     *
     * Follows the list-type=2 continuation ladder (platform-019): a bucket past
     * S3's 1000-key page size is walked to completion instead of being silently
     * truncated. Failure is all-or-nothing — any page that errors or answers
     * non-200 returns [] (the method has no partial-result channel), and a page
     * that claims truncation without a token stops with what it collected
     * rather than looping on an empty token. A token this walk has ALREADY
     * requested — replayed or cycled by a spec-violating endpoint (broken
     * MinIO builds serve IsTruncated=true with the same token forever) — stops
     * the same way, so the ladder can never hammer ~60s page fetches without
     * bound or grow the result set unboundedly.
     *
     * @param string $bucket S3 bucket name
     * @param string $prefix Filter objects by prefix
     * @return array<object> List of object metadata
     */
    public function listObjects(string $bucket, string $prefix = ''): array
    {
        $baseParams = ['list-type' => '2'];
        if ($prefix !== '') {
            $baseParams['prefix'] = $prefix;
        }

        $objects = [];
        $continuationToken = null;
        /** @var list<string> $visitedTokens */
        $visitedTokens = [];

        do {
            $queryParams = $baseParams;
            if ($continuationToken !== null) {
                $queryParams['continuation-token'] = $continuationToken;
            }
            // Sort the PARAM SET before it feeds both the URL and the signer
            // (platform-019): a continuation page's parameters can never drift
            // from what was signed. canonicalQuery() sorts again downstream, so
            // single-page lists — and their pinned signatures — stay byte-identical.
            ksort($queryParams);

            // The SAME canonicalQuery() feeds the wire URL and the signature, so
            // the two can no longer disagree (phlix-server-platform-008: the old
            // code signed rawurlencode pairs in insertion order while cURL/vendor
            // sent http_build_query's RFC1738 form — '+' and '*' prefixes hit the
            // bucket as SignatureDoesNotMatch).
            $url = $this->buildUrl($bucket, '/') . '?' . $this->canonicalQuery($queryParams);
            $headers = $this->buildAuthHeaders('GET', $bucket, '/', self::EMPTY_SHA256, $queryParams);

            $response = $this->doRequest('GET', $url, null, $headers);

            if ($response === null || $response->getStatusCode() !== 200) {
                return [];
            }

            $body = (string) $response->getBody();
            $xml = @simplexml_load_string($body);
            if ($xml === false) {
                return [];
            }

            foreach ($xml->Contents as $item) {
                $objects[] = (object) [
                    'key' => (string) $item->Key,
                    'size' => (int) $item->Size,
                    'lastModified' => (string) $item->LastModified,
                    'etag' => trim((string) $item->ETag, '"'),
                ];
            }

            $token = trim((string) $xml->NextContinuationToken);
            $continuationToken = strtolower(trim((string) $xml->IsTruncated)) === 'true' && $token !== ''
                ? $token
                : null;

            if ($continuationToken !== null) {
                if (in_array($continuationToken, $visitedTokens, true)) {
                    // Replayed or cyclic token from a misbehaving endpoint: stop
                    // with what was collected (same shape as the empty-token
                    // stop above) instead of paginating forever (platform-019).
                    $continuationToken = null;
                } else {
                    $visitedTokens[] = $continuationToken;
                }
            }
        } while ($continuationToken !== null);

        return $objects;
    }

    /**
     * Delete an object from S3.
     *
     * @param string $bucket S3 bucket name
     * @param string $key Object key to delete
     * @return bool True on success
     */
    public function deleteObject(string $bucket, string $key): bool
    {
        $url = $this->buildUrl($bucket, $key);
        $headers = $this->buildAuthHeaders('DELETE', $bucket, $key, self::EMPTY_SHA256);

        $response = $this->doRequest('DELETE', $url, null, $headers);

        return $response !== null && $response->getStatusCode() >= 200 && $response->getStatusCode() < 300;
    }

    /**
     * Build AWS v4 authorization headers for a request.
     *
     * The canonical URI is {@see requestPath()} verbatim — the same string
     * {@see buildUrl()} puts on the wire — and the canonical query string is
     * {@see canonicalQuery()} over the same parameter array the wire URL is
     * built from. Host comes from the same endpoint parse as the URL, port
     * included when non-default.
     *
     * @param string $method HTTP method
     * @param string $bucket Bucket name
     * @param string $key Object key (or '/' for bucket-level ops)
     * @param string $payloadHash SHA-256 payload hash
     * @param array<string, string> $queryParams Query parameters for signing
     * @param string|null $dateTime Deterministic signing timestamp
     *        (Ymd\THis\Z); null uses the current UTC time. The date half of the
     *        credential scope is DERIVED from it, so a caller can never pair a
     *        stamped x-amz-date with a scope that crossed UTC midnight.
     * @return array<string, string> Headers array
     */
    private function buildAuthHeaders(
        string $method,
        string $bucket,
        string $key,
        string $payloadHash,
        array $queryParams = [],
        ?string $dateTime = null
    ): array {
        $dateTime = $dateTime ?? gmdate('Ymd\THis\Z');
        $date = substr($dateTime, 0, 8);
        $credentialScope = "{$date}/{$this->region}/s3/aws4_request";

        $host = $this->getHost($bucket);
        $canonicalUri = $this->requestPath($bucket, $key);

        $canonicalHeaders = [
            'host' => $host,
            'x-amz-content-sha256' => $payloadHash,
            'x-amz-date' => $dateTime,
        ];

        $signedHeaders = 'host;x-amz-content-sha256;x-amz-date';
        $canonicalQueryString = $this->canonicalQuery($queryParams);

        $canonicalRequest = implode("\n", [
            $method,
            $canonicalUri,
            $canonicalQueryString,
            implode("\n", array_map(
                fn($k, $v) => strtolower($k) . ':' . trim($v),
                array_keys($canonicalHeaders),
                $canonicalHeaders
            )) . "\n",
            $signedHeaders,
            $payloadHash,
        ]);

        $stringToSign = implode("\n", [
            'AWS4-HMAC-SHA256',
            $dateTime,
            $credentialScope,
            hash('sha256', $canonicalRequest),
        ]);

        $signature = $this->signString($stringToSign, $date);

        return [
            'Host' => $host,
            'x-amz-content-sha256' => $payloadHash,
            'x-amz-date' => $dateTime,
            'Authorization' => "AWS4-HMAC-SHA256 Credential={$this->accessKey}/{$credentialScope}, "
                . "SignedHeaders={$signedHeaders}, Signature={$signature}",
        ];
    }

    /**
     * Dispatch one logical request through the bounded retry ladder
     * (platform-045/-046): a transport failure (null), a throttle (429) or a
     * server error (5xx) earns another attempt with exponential backoff and
     * jitter; every other answer — auth/config 4xx especially — is permanent
     * and returned to the caller as-is, never retried into wasted requests.
     * The ladder is small and every sleep is capped at one second, mirroring
     * the {@see \Phlix\Webhooks\WebhookDispatcher} posture (the long-ladder
     * freeze lesson: no inline wait on a worker path may approach a second).
     *
     * A stream body is rewound and a sink body is truncated before each retry,
     * so attempt N+1 resends identical bytes into a clean temp file. When a
     * $sink is given, the winning response's body is drained into it (the cURL
     * leg already wrote there; async and seam responses arrive as buffers).
     *
     * @param string $method HTTP method
     * @param string $url Full URL
     * @param string|resource|null $body Request body — stream or string
     * @param array<string, string> $headers Request headers
     * @param resource|null $sink Optional handle the response body is written to
     * @return ResponseInterface|null Response or null after a ladder of failures
     */
    private function doRequest(
        string $method,
        string $url,
        $body,
        array $headers,
        $sink = null
    ): ?ResponseInterface {
        $attempt = 1;
        while (true) {
            if ($attempt > 1) {
                $this->resetAttemptState($body, $sink);
            }

            $response = $this->dispatchOnce($method, $url, $body, $headers, $sink);

            if (! $this->isRetryable($response) || $attempt >= self::RETRY_MAX_ATTEMPTS) {
                if ($sink !== null && $response !== null) {
                    $this->drainBodyToSink($response, $sink);
                }

                return $response;
            }

            $this->sleepMilliseconds($this->computeBackoffDelayMs($attempt - 1));
            $attempt++;
        }
    }

    /**
     * One transport attempt — the seam fork first, then the async/cURL fork.
     *
     * `Workerman\Http\Client` (and the `Timer` it uses internally for request
     * timeouts) requires an active Workerman event loop. Under PHPUnit (or any
     * plain CLI invocation) there is no running worker, so the async client
     * throws `RuntimeException: Timer can only be used in workerman running
     * environment`.
     *
     * @param string|resource|null $body
     * @param array<string, string> $headers
     * @param resource|null $sink
     */
    private function dispatchOnce(
        string $method,
        string $url,
        $body,
        array $headers,
        $sink = null
    ): ?ResponseInterface {
        // Determinism seam (class property docblock): captured before the
        // transport fork, so the test sees the exact method/URL/body/headers
        // the wire would carry — signature and request built by the real code.
        if ($this->transport !== null) {
            return ($this->transport)($method, $url, $body, $headers);
        }

        // SV-0.4: requestAsync() waits on a Swoole\Coroutine\Channel, which is
        // only valid inside a coroutine (getCid() > 0); outside one
        // Channel::pop() returns false immediately = a false timeout, so use the
        // blocking cURL client there instead.
        // https + Swoole event loop: async TLS reads also stall (see
        // EventLoopTls), so those requests take the blocking cURL path too.
        $useAsync = \Phlix\Common\Runtime\WorkerContext::isEventLoopRunning()
            && \Phlix\Common\Runtime\WorkerContext::inCoroutine()
            && !\Phlix\Common\Http\EventLoopTls::requiresBlockingCurl($url);

        if ($useAsync) {
            return $this->requestAsync($method, $url, $body, $headers);
        }

        return $this->requestCurl($method, $url, $body, $headers, $sink);
    }

    /**
     * Is this transport answer worth another attempt? null means the request
     * never got an HTTP answer at all (connect refused, timeout, TLS failure)
     * — those retry. Among real answers only the named transient statuses do.
     */
    private function isRetryable(?ResponseInterface $response): bool
    {
        if ($response === null) {
            return true;
        }

        return in_array($response->getStatusCode(), self::RETRYABLE_STATUS_CODES, true);
    }

    /**
     * Make request inputs reusable for another attempt: rewind the upload
     * stream, wipe any bytes a failed streamed download left in the sink.
     *
     * @param string|resource|null $body
     * @param resource|null $sink
     */
    private function resetAttemptState($body, $sink): void
    {
        if (is_resource($body)) {
            rewind($body);
        }

        if (is_resource($sink)) {
            ftruncate($sink, 0);
            rewind($sink);
        }
    }

    /**
     * Copy a buffered PSR-7 body into the download sink (async and seam legs).
     * The cURL streamed leg already wrote the bytes and carries an empty
     * response body, which makes this a no-op there.
     *
     * @param resource $sink
     */
    private function drainBodyToSink(ResponseInterface $response, $sink): void
    {
        $stream = $response->getBody();
        if ($stream->isSeekable()) {
            $stream->rewind();
        }

        while (! $stream->eof()) {
            $chunk = $stream->read(65536);
            if ($chunk === '') {
                break;
            }

            fwrite($sink, $chunk);
        }
    }

    /**
     * Exponential backoff with full jitter for retry attempt $attempt
     * (0-based): 250ms base, 500ms cap on the un-jittered step, whole ladder
     * clamped to {@see RETRY_CEILING_MS} — the dispatcher family's schedule,
     * so no single wait on a worker path approaches a second.
     */
    private function computeBackoffDelayMs(int $attempt): int
    {
        $delay = min(self::RETRY_BASE_DELAY_MS * (2 ** $attempt), self::RETRY_MAX_DELAY_MS);
        $delay += mt_rand(0, $delay);

        return min($delay, self::RETRY_CEILING_MS);
    }

    /**
     * Sleep seam for the retry ladder — protected so suites can capture the
     * schedule instead of burning wall-clock (same shape the WebhookDispatcher
     * family exposes).
     */
    protected function sleepMilliseconds(int $milliseconds): void
    {
        if ($milliseconds <= 0) {
            return;
        }

        usleep($milliseconds * 1000);
    }

    /**
     * Fallback synchronous cURL request for CLI/testing contexts where no
     * Workerman event loop is running.
     *
     * platform-018 anatomy: the handle is closed in `finally` (every early
     * return used to leak it — a long admin session accumulated dead curl
     * handles), the dial gets its own CONNECTTIMEOUT (a black-holed host used
     * to hold the caller for the full transfer budget), and response headers
     * are folded onto the returned PSR-7 response via HEADERFUNCTION — the
     * ETag included, so a download can now be verified against the server's
     * fingerprint. platform-013: a stream body uploads through a READFUNCTION
     * and a $sink downloads through CURLOPT_FILE, both zero-buffer.
     *
     * @param string|resource|null $body
     * @param array<string, string> $headers
     * @param resource|null $sink
     */
    private function requestCurl(
        string $method,
        string $url,
        $body,
        array $headers,
        $sink = null
    ): ?ResponseInterface {
        if ($url === '' || $method === '') {
            return null;
        }

        $ch = curl_init();
        if ($ch === false) {
            return null;
        }

        $headerLines = [];
        foreach ($headers as $key => $value) {
            $headerLines[] = "$key: $value";
        }

        /** @var array<string, string|list<string>> $responseHeaders */
        $responseHeaders = [];

        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, self::CONNECT_TIMEOUT_SECONDS);
        curl_setopt($ch, CURLOPT_TIMEOUT, self::TRANSFER_TIMEOUT_SECONDS);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headerLines);
        curl_setopt($ch, CURLOPT_HEADERFUNCTION, static function ($ch, string $header) use (&$responseHeaders): int {
            $responseHeaders = self::mergeResponseHeader($responseHeaders, $header);

            return strlen($header);
        });

        if ($sink !== null) {
            curl_setopt($ch, CURLOPT_FILE, $sink);
        } else {
            curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        }

        if ($method !== 'GET') {
            curl_setopt($ch, CURLOPT_CUSTOMREQUEST, $method);
            if (is_resource($body)) {
                curl_setopt($ch, CURLOPT_UPLOAD, true);
                curl_setopt($ch, CURLOPT_INFILE, $body);
                if (isset($headers['Content-Length']) && defined('CURLOPT_INFILESIZE_LARGE')) {
                    curl_setopt($ch, CURLOPT_INFILESIZE_LARGE, (int) $headers['Content-Length']);
                }
                $readCallback = static function ($ch, $stream, int $length): string {
                    if (! is_resource($stream) || $length < 1) {
                        return '';
                    }

                    $chunk = fread($stream, $length);

                    // '' (EOF) must not be smuggled through `?:` — a literal
                    // one-byte "0" read is falsy and would truncate the upload.
                    return $chunk === false ? '' : $chunk;
                };
                curl_setopt($ch, CURLOPT_READFUNCTION, $readCallback);
            } elseif (is_string($body)) {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            }
        }

        try {
            $result = curl_exec($ch);
            $statusCode = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        } finally {
            // PHP 8.5 wave: the handle has been a CurlHandle OBJECT since 8.0 —
            // its destructor closes the connection, and calling curl_close() on
            // it is deprecated since 8.5. unset() keeps the deterministic
            // release point the close call provided (same cure as
            // HookDelivery::probeAgainst(), which documents why the notice is
            // load-bearing here: coroutine-stack frames make PHPUnit resolve
            // the trigger to no TestCase at all).
            unset($ch);
        }

        if ($result === false) {
            return null;
        }

        $responseBody = is_string($result) ? $result : '';

        return new \Workerman\Http\Response($statusCode, $responseHeaders, $responseBody);
    }

    /**
     * Fold one raw response header line into the carry map: status lines,
     * empty separators and non-`name:` continuations are skipped; a repeated
     * name collects its values into a list so multi-valued headers survive.
     *
     * @param array<string, string|list<string>> $carry
     * @return array<string, string|list<string>>
     */
    private static function mergeResponseHeader(array $carry, string $line): array
    {
        $line = rtrim($line, "\r\n");
        if ($line === '' || str_starts_with($line, 'HTTP/') || ! str_contains($line, ':')) {
            return $carry;
        }

        [$name, $value] = explode(':', $line, 2);
        $name = trim($name);
        if ($name === '') {
            return $carry;
        }

        if (array_key_exists($name, $carry)) {
            $existing = $carry[$name];
            $carry[$name] = is_array($existing) ? [...$existing, trim($value)] : [$existing, trim($value)];
        } else {
            $carry[$name] = trim($value);
        }

        return $carry;
    }

    /**
     * Perform an async HTTP request with cooperative wait.
     *
     * The vendor Client offers no per-request timeout knob and no abort handle
     * (Client/Request/ConnectionPool expose neither), so the wait deadline
     * below is the caller-side bound: a missed pop with no callback is a
     * TIMEOUT outcome, a delivered error callback an ERROR outcome — the two
     * are no longer collapsed into one indistinguishable null (platform-018).
     * A request whose deadline lapsed keeps its connection until the vendor
     * pool times it out; its late callbacks find a dead waiter and are dropped.
     *
     * The async leg cannot stream: workerman/http-client accepts string/array
     * request data only and serialises the whole request in one write, so a
     * resource body is materialised here. The memory-critical transfers (the
     * admin backup paths, platform-013) ride the streaming cURL leg — under
     * https on Swoole that is the default leg anyway (SV-0.4/EventLoopTls).
     *
     * @param string|resource|null $body
     * @param array<string, string> $headers
     */
    private function requestAsync(
        string $method,
        string $url,
        $body,
        array $headers
    ): ?ResponseInterface {
        $client = $this->getAsyncClient();

        $options = [
            'method' => $method,
            'headers' => $headers,
        ];

        if ($body !== null) {
            $options['data'] = self::stringifyBody($body);
        }

        // Channel-based wait: push is called by success/error callbacks,
        // and pop() yields to the coroutine scheduler until done or timeout.
        $channel = new \Swoole\Coroutine\Channel(1);

        // State shared between callback and channel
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

        // Initiate async request (non-blocking)
        $client->request($url, $options);

        // Yield to event loop via Channel pop with the async wait ceiling —
        // strictly above the pool's own transfer timeout so vendor errors land
        // as callbacks inside the window and a false pop is a genuine timeout.
        $woke = $channel->pop((float) self::ASYNC_WAIT_TIMEOUT_SECONDS);

        if ($woke === false && $state['error'] === null && $state['response'] === null) {
            // TIMEOUT outcome: the wait budget lapsed with no callback.
            return null;
        }

        if ($state['error'] !== null) {
            // ERROR outcome: the vendor transport reported a failure.
            return null;
        }

        return $state['response'];
    }

    /**
     * Materialise a request body for the async leg, which accepts strings only
     * (see {@see requestAsync()}). The stream is rewound first so a retried
     * upload still sends its full content here.
     *
     * @param string|resource|null $body
     */
    private static function stringifyBody($body): string
    {
        if (is_resource($body)) {
            rewind($body);
            $contents = stream_get_contents($body);

            return $contents === false ? '' : $contents;
        }

        return is_string($body) ? $body : '';
    }

    /**
     * Sign a string with AWS Signature V4.
     */
    private function signString(string $stringToSign, string $date): string
    {
        $kDate = $this->hmacSha256('AWS4' . $this->secretKey, $date);
        $kRegion = $this->hmacSha256($kDate, $this->region);
        $kService = $this->hmacSha256($kRegion, 's3');
        $kSigning = $this->hmacSha256($kService, 'aws4_request');

        return hash_hmac('sha256', $stringToSign, $kSigning);
    }

    /**
     * Compute HMAC-SHA256.
     */
    private function hmacSha256(string $key, string $data): string
    {
        return hash_hmac('sha256', $data, $key, true);
    }

    /**
     * Build the S3 request URL — authority plus {@see requestPath()}, the
     * exact string the signature canonises. No query: callers append
     * {@see canonicalQuery()} so every consumer sends what it signs.
     */
    private function buildUrl(string $bucket, string $key): string
    {
        $authority = $this->endpoint === ''
            ? 'https://' . $bucket . '.s3.' . $this->region . '.amazonaws.com'
            : $this->endpointAuthority();

        return $authority . $this->requestPath($bucket, $key);
    }

    /**
     * Get the Host header value — identical to the URL authority minus the
     * scheme, non-default port included (phlix-server-platform-011: the old
     * parse dropped ':9000', so every path-style MinIO request signed a host
     * it never sent).
     */
    private function getHost(string $bucket): string
    {
        if ($this->endpoint === '') {
            return $bucket . '.s3.' . $this->region . '.amazonaws.com';
        }

        return $this->hostAuthority();
    }

    /**
     * Parse the normalised endpoint once, fail-loud on an unparseable value.
     *
     * @return array{scheme: string, host: string, port: int|null, path: string}
     */
    private function endpointParts(): array
    {
        if ($this->endpointParts !== null) {
            return $this->endpointParts;
        }

        $parsed = parse_url($this->endpoint);
        if ($parsed === false || !isset($parsed['scheme'], $parsed['host'])) {
            throw new RuntimeException('S3 endpoint is not a parseable absolute URL: ' . $this->endpoint);
        }

        $this->endpointParts = [
            'scheme' => strtolower($parsed['scheme']),
            'host' => $parsed['host'],
            'port' => isset($parsed['port']) ? (int) $parsed['port'] : null,
            'path' => $parsed['path'] ?? '',
        ];

        return $this->endpointParts;
    }

    /**
     * Host[:port] for the endpoint — default ports omitted, bare IPv6 hosts
     * bracketed.
     */
    private function hostAuthority(): string
    {
        $parts = $this->endpointParts();
        $host = str_contains($parts['host'], ':') ? '[' . $parts['host'] . ']' : $parts['host'];

        if ($parts['port'] === null || self::isDefaultPort($parts['scheme'], $parts['port'])) {
            return $host;
        }

        return $host . ':' . $parts['port'];
    }

    /**
     * scheme://Host[:port] for the endpoint, sharing {@see hostAuthority()}
     * with the signature.
     */
    private function endpointAuthority(): string
    {
        return $this->endpointParts()['scheme'] . '://' . $this->hostAuthority();
    }

    private static function isDefaultPort(string $scheme, int $port): bool
    {
        return ($scheme === 'https' && $port === 443) || ($scheme === 'http' && $port === 80);
    }

    /**
     * The request-target path every consumer sends AND the canonical URI the
     * signature covers — one function, no drift.
     *
     * AWS uses virtual-host style (bucket lives in the hostname, the path is
     * the key); a custom endpoint is path-style, so the bucket is the first
     * path segment of the signed URI (phlix-server-platform-002/-011: the old
     * signature omitted the bucket segment entirely, which no server accepts).
     * An endpoint path prefix (a gateway mount like '/s3') rides in both.
     */
    private function requestPath(string $bucket, string $key): string
    {
        if ($this->endpoint === '') {
            return '/' . self::encodeKeyPath($key);
        }

        $prefix = rtrim($this->endpointParts()['path'], '/');

        return $prefix . '/' . rawurlencode($bucket) . '/' . self::encodeKeyPath($key);
    }

    /**
     * Percent-encode an object key per path segment, preserving the '/'
     * separators (S3's no-normalisation SigV4 flavour) — never a wholesale
     * rawurlencode, which would sign '%2F' where the wire carries '/'. The
     * bucket-level listing key ('' or '/') encodes to '' so the path keeps
     * exactly one trailing slash.
     */
    private static function encodeKeyPath(string $key): string
    {
        if ($key === '' || $key === '/') {
            return '';
        }

        return implode('/', array_map(rawurlencode(...), explode('/', ltrim($key, '/'))));
    }

    /**
     * Canonical (and, by construction, on-the-wire) query string: each pair
     * strictly RFC 3986 percent-encoded, pairs sorted bytewise — SigV4 order.
     *
     * @param array<string, string> $queryParams
     */
    private function canonicalQuery(array $queryParams): string
    {
        $pairs = [];
        foreach ($queryParams as $name => $value) {
            $pairs[] = rawurlencode((string) $name) . '=' . rawurlencode($value);
        }

        sort($pairs, SORT_STRING);

        return implode('&', $pairs);
    }
}
