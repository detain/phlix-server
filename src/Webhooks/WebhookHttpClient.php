<?php

/**
 * Phlix media server component: Webhooks.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Webhooks;

use Phlix\Common\Http\TlsStreamContext;
use Psr\Http\Message\ResponseInterface;
use Throwable;
use Workerman\Http\Client;

/**
 * Async HTTP client for webhook deliveries.
 *
 * Uses workerman/http-client for non-blocking async HTTP that yields to the
 * event loop instead of blocking. Falls back to synchronous cURL when not
 * running in a Workerman context (e.g., CLI, testing).
 *
 * Egress TLS posture (S-plugins-02): the async client is constructed with
 * the strict {@see TlsStreamContext} so the vendor pool's defaults
 * (verify_peer=false / allow_self_signed=true) can never dial a webhook
 * target; under the Swoole deploy https deliveries already route to the
 * cURL arm via EventLoopTls, making the context defense-in-depth for other
 * event loops. The `webhooks.ca_bundle` config now reaches BOTH arms
 * (S-plugins-12 / phlix-server-plugins-016): {@see tlsCurlOptions()}
 * contributes CURLOPT_CAINFO to the blocking cURL leg and
 * {@see asyncTlsContext()} widens the strict context with `ssl.cafile` —
 * each only when the configured path names an existing file, so a missing
 * bundle falls back to the system trust store and never to relaxed
 * verification. The blocking cURL leg no longer leans on PHP >= 8.1 shipping
 * CURLOPT_SSL_VERIFYPEER/CURLOPT_SSL_VERIFYHOST on by default, nor on cURL's
 * own FOLLOWLOCATION=0: {@see curlSecurityOptions()} pins peer + hostname
 * verification and forbids redirects as explicit options on the handle
 * (S-plugins-034 / phlix-server-plugins-040), so the strict posture is a
 * property of this code rather than of a runtime default that could drift.
 *
 * Response-body bound (S-plugins-03 / phlix-server-plugins-013, -014): a
 * receiver answering a webhook with a gigabyte body used to be fully
 * materialized into a PHP string and only truncated for display. Both
 * transports now bound the RESPONSE ITSELF at
 * {@see MAX_RESPONSE_BODY_LENGTH}: the cURL leg carries an aborting
 * CURLOPT_WRITEFUNCTION (an over-cap stream never finishes loading into
 * memory) and the async leg refuses declared-and-actual over-cap bodies
 * before anything is handed to the delivery-log writer. An over-cap
 * receiver is a failed delivery — the byte-identical shape is
 * {@see bodyTooLargeResult()}. The display truncation remains as a final
 * bound and now cuts on a UTF-8 codepoint boundary so a stored body can
 * never carry a split scalar into a later json_encode (the 1366 class).
 *
 * @autowire
 */
class WebhookHttpClient
{
    /** Default timeout for webhook requests in seconds. */
    private const DEFAULT_TIMEOUT = 10;

    /**
     * Default TCP connect timeout in seconds (SV-4.4 / S-F10).
     *
     * Distinct from the total request timeout: a target that never completes
     * a TCP handshake (firewalled/black-holed host) would otherwise hang for
     * the full request timeout on every attempt. Kept shorter than
     * {@see DEFAULT_TIMEOUT} so a dead connection fails fast while a slow-but-
     * reachable server still gets the full request timeout to respond.
     */
    private const DEFAULT_CONNECT_TIMEOUT = 5;

    /**
     * Maximum response body length to store (truncate if longer).
     *
     * S-server-plugins-14 (finding phlix-server-plugins-009): this is the
     * webhook subsystem's stored-body bound — every writer that persists a
     * response body (dispatcher log, service delivery rows) trims to it via
     * {@see self::truncateResponseBody()}, so the cap lives on the class
     * that invented it and is shared, not duplicated.
     */
    public const MAX_RESPONSE_BODY_LENGTH = 65535;

    /** @var int Request timeout in seconds */
    private int $timeout;

    /** @var int TCP connect timeout in seconds */
    private int $connectTimeout;

    /**
     * Configured CA bundle path ('' = none). Applied by both transports only
     * when it names an existing file; an unreadable/nonexistent path must
     * never become a reason to skip verification.
     */
    private string $caBundle;

    /** @var Client|null Async HTTP client instance (lazy initialized) */
    private ?Client $asyncClient = null;

    /**
     * @param int $timeout Request timeout in seconds (default: 10)
     * @param int $connectTimeout TCP connect timeout in seconds (default: 5)
     * @param string $caBundle CA bundle path from `webhooks.ca_bundle`
     *                         (default: '' — use the system trust store)
     */
    public function __construct(
        int $timeout = self::DEFAULT_TIMEOUT,
        int $connectTimeout = self::DEFAULT_CONNECT_TIMEOUT,
        string $caBundle = '',
    ) {
        $this->timeout = $timeout;
        $this->connectTimeout = $connectTimeout;
        $this->caBundle = $caBundle;
    }

    /**
     * The configured TCP connect timeout in seconds. Exposed for tests that
     * verify the connect-timeout is threaded through construction correctly.
     */
    public function getConnectTimeout(): int
    {
        return $this->connectTimeout;
    }

    /**
     * cURL TLS options derived from the configured CA bundle
     * (S-plugins-12 / phlix-server-plugins-016).
     *
     * Returns the CAINFO arm only when the bundle names an existing file:
     * pointing CURLOPT_CAINFO at a nonexistent path fails every transfer
     * outright, which would turn a mis-set knob into an outage. The empty
     * set keeps cURL on the system trust store — verification itself is
     * ON in both cases (PHP >= 8.1 defaults, enforced by the strict floor
     * documented on the class).
     *
     * @return array<int, string>
     */
    public function tlsCurlOptions(): array
    {
        if ($this->caBundle !== '' && is_file($this->caBundle)) {
            return [CURLOPT_CAINFO => $this->caBundle];
        }

        return [];
    }

    /**
     * TLS/redirect posture for the blocking cURL leg, spelled explicitly
     * rather than inherited from a runtime default (S-plugins-034 /
     * phlix-server-plugins-040).
     *
     * Before this step the leg relied on PHP >= 8.1 shipping
     * CURLOPT_SSL_VERIFYPEER/CURLOPT_SSL_VERIFYHOST on, and on cURL's
     * FOLLOWLOCATION=0, to keep it verifying and redirect-free. Those were
     * load-bearing DEFAULTS: a shipped-default change, a global option drift,
     * or a refactor that dropped the reliance would turn this arm into the
     * unverified / redirect-following arm the async leg works to avoid (see
     * postAsync()'s allow_redirects=['max' => 0]). Pinning the three here
     * makes the posture a property of THIS code, matching the estate egress
     * law already spelled in Trakt\HttpClient, MetadataHttpClient and
     * PluginCatalogService.
     *
     * FOLLOWLOCATION is pinned FALSE, so no redirect is ever followed and a
     * CURLOPT_MAXREDIRS budget is deliberately NOT set — with the follow off
     * there is no hop chain to bound.
     *
     * @return array<int, bool|int>
     */
    public function curlSecurityOptions(): array
    {
        return [
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_FOLLOWLOCATION => false,
        ];
    }

    /**
     * The ssl context the async arm dials with: the strict
     * {@see TlsStreamContext::verified()} floor widened (never relaxed) with
     * the configured ca_bundle as `ssl.cafile`. Public seam for unit
     * inspection (S-plugins-12).
     *
     * @return array<string, mixed>
     */
    public function asyncTlsContext(): array
    {
        return $this->withCaBundle(TlsStreamContext::verified());
    }

    /**
     * Merge the configured CA bundle into a stream-context array when it
     * names an existing file; otherwise hand the context back untouched.
     *
     * @param array<string, mixed> $context
     *
     * @return array<string, mixed>
     */
    private function withCaBundle(array $context): array
    {
        if ($this->caBundle === '' || !is_file($this->caBundle)) {
            return $context;
        }

        /** @var array<array-key, mixed> $ssl */
        $ssl = is_array($context['ssl'] ?? null) ? $context['ssl'] : [];
        $ssl['cafile'] = $this->caBundle;
        $context['ssl'] = $ssl;

        return $context;
    }

    /**
     * Performs an async POST request to the webhook URL.
     *
     * @param string $url Target webhook URL
     * @param string $eventType Event type header value
     * @param string $deliveryId Delivery ID header value
     * @param array<string, mixed> $payload JSON-serializable payload
     *
     * @return array{success: bool, response_code: int|null, response_body: string|null, error: string|null}
     */
    public function post(string $url, string $eventType, string $deliveryId, array $payload): array
    {
        $jsonPayload = json_encode($payload, JSON_THROW_ON_ERROR);

        $headers = [
            'Content-Type' => 'application/json',
            'X-Phlix-Event' => $eventType,
            'X-Phlix-Delivery' => $deliveryId,
        ];

        return $this->postWithHeaders($url, $headers, $jsonPayload);
    }

    /**
     * Performs an async POST request with caller-supplied headers and a raw
     * (already-serialized) body.
     *
     * Generalized alongside {@see post()} for callers whose wire format
     * doesn't match post()'s hardcoded X-Phlix-Event/X-Phlix-Delivery headers
     * (e.g. a header-signed raw-body convention) while still going through
     * the same connect-timeout-aware, coroutine/blocking-context-aware
     * dispatch used everywhere else in this class.
     *
     * Since S-server-plugins-16 the domain-event callers here all run on the
     * dedicated delivery seat (WebhookService::sweepDueDeliveries() behind
     * the count=1 webhook-retry-sweep worker): on that seat's main-stack
     * tick this fork lands on the verified blocking cURL arm, and the async
     * arm is the live path wherever a delivery runs inside a coroutine and
     * the loop shape allows it. Serving-worker ticks no longer reach this
     * method at all for domain events — emit is persistence-only.
     *
     * @param string $url Target URL
     * @param array<string, string> $headers Request headers, sent verbatim
     * @param string $body Raw request body, sent verbatim
     *
     * @return array{success: bool, response_code: int|null, response_body: string|null, error: string|null}
     */
    public function postWithHeaders(string $url, array $headers, string $body): array
    {
        // SV-0.4: postAsync() waits on a Swoole\Coroutine\Channel, which is only
        // valid inside a coroutine (getCid() > 0); outside one Channel::pop()
        // returns false immediately = a false timeout. Timer callbacks are NOT
        // coroutines — the delivery seat's main-stack tick therefore takes the
        // blocking arm, while any caller that runs a delivery inside a
        // coroutine (the -019 acceptance harness, future coroutine-native
        // executors) gets the async arm wherever it is legal.
        // https + Swoole event loop: async TLS reads also stall (see
        // EventLoopTls), so those requests take the blocking cURL path too.
        $useAsync = \Phlix\Common\Runtime\WorkerContext::isEventLoopRunning()
            && \Phlix\Common\Runtime\WorkerContext::inCoroutine()
            && !\Phlix\Common\Http\EventLoopTls::requiresBlockingCurl($url);

        return $useAsync
            ? $this->postAsync($url, $headers, $body)
            : $this->postCurl($url, $headers, $body);
    }

    /**
     * Performs an async HTTP POST request with Channel-based cooperative wait.
     *
     * @param string $url Target URL
     * @param array<string, string> $headers Request headers
     * @param string $body Request body
     *
     * @return array{success: bool, response_code: int|null, response_body: string|null, error: string|null}
     */
    private function postAsync(string $url, array $headers, string $body): array
    {
        $client = $this->getAsyncClient();

        // R20-01 (SSRF): workerman/http-client defaults to following up to 5
        // redirects (Request::$options['allow_redirects']['max'] = 5) with NO
        // per-hop re-check against the SsrfGuard that gated the original URL.
        // A public endpoint answering 302 → http://169.254.169.254/ (or any
        // internal host) would be fetched by the worker, and the FINAL body is
        // persisted to the admin-readable webhook delivery log response_body —
        // an exfiltration primitive. The 301/302/303 re-issue also downgrades
        // POST to a GET, turning the webhook sender into an internal GET
        // scanner. Denying redirects outright makes a 3xx land as a failed
        // delivery (success requires 2xx) with the 3xx body only ever read
        // from the originally-guarded host. Shallow array_merge in
        // Request::setOptions() means this top-level key cleanly replaces the
        // vendor default. The cURL fallback path is safe by the same pin, not
        // by cURL's default: curlSecurityOptions() sets CURLOPT_FOLLOWLOCATION
        // false explicitly (S-plugins-034).
        $options = [
            'method' => 'POST',
            'headers' => $headers,
            'body' => $body,
            'allow_redirects' => ['max' => 0],
        ];

        // Channel-based wait: push is called by success/error callbacks,
        // and pop() yields to the coroutine scheduler until done or timeout.
        $channel = new \Swoole\Coroutine\Channel(1);

        $state = [
            'response' => null,
            'error' => null,
        ];

        $options['success'] = function (ResponseInterface $response) use (&$state, $channel): void {
            $state['response'] = $response;
            $channel->push(true);
        };

        $options['error'] = function (Throwable $error) use (&$state, $channel): void {
            $state['error'] = $error;
            $channel->push(true);
        };

        $client->request($url, $options);

        // Yield to event loop via Channel pop with timeout
        $channel->pop((float) $this->timeout);

        if ($state['error'] !== null) {
            return [
                'success' => false,
                'response_code' => null,
                'response_body' => null,
                'error' => $state['error']->getMessage(),
            ];
        }

        if ($state['response'] === null) {
            return [
                'success' => false,
                'response_code' => null,
                'response_body' => null,
                'error' => 'Request timed out',
            ];
        }

        $responseCode = $state['response']->getStatusCode();

        // S-plugins-03 (phlix-server-plugins-013): bound the response body,
        // not just its display. The cURL leg aborts on the wire; this leg
        // cannot (the vendor buffers the whole PSR-7 body before the
        // success callback fires), so it refuses a declared Content-Length
        // past the cap before the body is read, and re-checks the actual
        // materialized length after — a chunked/lying host that never
        // declared its size cannot smuggle an over-cap string into the
        // delivery log either way. Refusal shape is byte-identical on both
        // arms via bodyTooLargeResult().
        $declared = self::declaredBodyLength($state['response']);
        if ($declared !== null && $declared > self::MAX_RESPONSE_BODY_LENGTH) {
            return self::bodyTooLargeResult();
        }

        $responseBody = (string) $state['response']->getBody();

        if (strlen($responseBody) > self::MAX_RESPONSE_BODY_LENGTH) {
            return self::bodyTooLargeResult();
        }

        return [
            'success' => $responseCode >= 200 && $responseCode < 300,
            'response_code' => $responseCode,
            'response_body' => self::truncateResponseBody($responseBody),
            'error' => null,
        ];
    }

    /**
     * Fallback synchronous cURL POST for CLI/testing contexts.
     *
     * @param string $url Target URL
     * @param array<string, string> $headers Request headers
     * @param string $body Request body
     *
     * @return array{success: bool, response_code: int|null, response_body: string|null, error: string|null}
     */
    private function postCurl(string $url, array $headers, string $body): array
    {
        if ($url === '') {
            return [
                'success' => false,
                'response_code' => null,
                'response_body' => null,
                'error' => 'Empty URL',
            ];
        }

        $ch = curl_init();
        if ($ch === false) {
            return [
                'success' => false,
                'response_code' => null,
                'response_body' => null,
                'error' => 'Failed to initialize cURL',
            ];
        }

        $headerLines = [];
        foreach ($headers as $key => $value) {
            $headerLines[] = "$key: $value";
        }

        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_POST, true);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
        // S-plugins-03 (phlix-server-plugins-013): wire-bound response. The
        // write callback accumulates up to MAX_RESPONSE_BODY_LENGTH and
        // aborts the transfer on the first byte past the cap (returning
        // fewer bytes than handed in makes cURL fail the transfer with
        // CURLE_WRITE_ERROR), so a receiver that streams unbounded data can
        // no longer grow this worker's memory before the body is rejected.
        // RETURNTRANSFER is deliberately gone: alongside a write callback it
        // would buffer a second full copy of everything the callback kept.
        $captured = '';
        $overflow = false;
        curl_setopt($ch, CURLOPT_WRITEFUNCTION, static function ($ch, string $chunk) use (&$captured, &$overflow): int {
            if (strlen($captured) + strlen($chunk) > self::MAX_RESPONSE_BODY_LENGTH) {
                $overflow = true;
                return 0;
            }
            $captured .= $chunk;
            return strlen($chunk);
        });
        curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeout);
        // SV-4.4 / S-F10: bound the TCP handshake separately from the total
        // request timeout so an unreachable/black-holed target fails fast
        // instead of hanging for the full request timeout.
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $this->connectTimeout);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headerLines);
        // S-plugins-12 (phlix-server-plugins-016): the ca_bundle knob feeds
        // this handle. Empty when the bundle names no existing file — cURL
        // then verifies against the system trust store, never less.
        foreach ($this->tlsCurlOptions() as $option => $value) {
            curl_setopt($ch, $option, $value);
        }
        // S-plugins-034 (phlix-server-plugins-040): pin the TLS/redirect
        // posture explicitly instead of leaning on cURL/PHP defaults — see
        // curlSecurityOptions().
        foreach ($this->curlSecurityOptions() as $option => $value) {
            curl_setopt($ch, $option, $value);
        }

        $executed = curl_exec($ch);
        $responseCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $curlError = curl_error($ch);

        if ($overflow) {
            // Cap tripped mid-transfer: byte-identical refusal to the async
            // arm. response_code stays null — the transfer was aborted, the
            // same shape the existing transport-failure arm already returns.
            return self::bodyTooLargeResult();
        }

        if ($executed === false) {
            return [
                'success' => false,
                'response_code' => null,
                'response_body' => null,
                'error' => $curlError !== '' ? $curlError : 'cURL request failed',
            ];
        }

        return [
            'success' => $responseCode >= 200 && $responseCode < 300,
            'response_code' => $responseCode,
            'response_body' => self::truncateResponseBody($captured),
            'error' => null,
        ];
    }

    /**
     * Gets the async HTTP client, lazy initialized.
     */
    private function getAsyncClient(): Client
    {
        if ($this->asyncClient === null) {
            $this->asyncClient = new Client([
                'timeout' => $this->timeout,
                // S-plugins-02: replace the vendor pool's unverified ssl
                // defaults with the estate's strict factory spelling.
                // S-plugins-12: withCaBundle() only ever WIDENS that floor
                // (adds ssl.cafile); the literal verified() call stays in
                // this slice because the TLS census pins it.
                'context' => $this->withCaBundle(TlsStreamContext::verified()),
                // SV-4.4 / S-F10: workerman/http-client's ConnectionPool tracks
                // 'connect_timeout' separately from 'timeout' — connections still
                // pending after this many seconds are failed as a connect error
                // rather than waiting the full request timeout.
                'connect_timeout' => $this->connectTimeout,
            ]);
        }
        return $this->asyncClient;
    }

    /**
     * Failed-delivery envelope for an over-cap receiver body (S-plugins-03).
     * Both transports return this byte-identically; it is the existing
     * transport-failure shape (null code, null body, error text), so no
     * caller, log writer, or wire contract gains a new arm or code.
     *
     * @return array{success: bool, response_code: null, response_body: null, error: string}
     */
    private static function bodyTooLargeResult(): array
    {
        return [
            'success' => false,
            'response_code' => null,
            'response_body' => null,
            'error' => 'Webhook response body exceeds the ' . self::MAX_RESPONSE_BODY_LENGTH . '-byte limit',
        ];
    }

    /**
     * Declared body size from Content-Length, or null when the response
     * declares none (chunked streams fall through to the post-read bound).
     */
    private static function declaredBodyLength(ResponseInterface $response): ?int
    {
        $header = $response->getHeaderLine('Content-Length');

        return $header !== '' && ctype_digit($header) ? (int) $header : null;
    }

    /**
     * Truncate response body to maximum allowed length. With the transport
     * bounds shipped in S-plugins-03 this is the final display guard; the
     * byte budget is unchanged from the pre-existing form.
     *
     * S-plugins-03 (phlix-server-plugins-014): the cut lands on a UTF-8
     * codepoint boundary. A raw substr could split a multi-byte scalar, and
     * the stored body would then be invalid UTF-8 — which detonates the
     * later json_encode of the delivery record as a MySQL 1366-class write
     * failure. ASCII-only truncation output is byte-identical to the old
     * substr form; only a window ending mid-scalar loses the partial tail.
     *
     * S-server-plugins-14 (finding phlix-server-plugins-009): widened from a
     * private transport detail to the subsystem's stored-body law — the
     * dispatcher log write and the service's delivery-row writes trim here
     * too, so no persisted webhook_logs.response_body or
     * webhook_deliveries.response_body can exceed the bound at rest.
     */
    public static function truncateResponseBody(string $body): string
    {
        if (strlen($body) <= self::MAX_RESPONSE_BODY_LENGTH) {
            return $body;
        }

        return self::trimToUtf8Boundary(substr($body, 0, self::MAX_RESPONSE_BODY_LENGTH))
            . '... (truncated)';
    }

    /**
     * Drop a trailing partial UTF-8 sequence from a byte window so the
     * remainder is always well-formed for bodies that were well-formed on
     * the wire. A split scalar can only be the LAST sequence, so the scan
     * walks back over continuation bytes (pattern 10xxxxxx) and inspects
     * the lead byte that starts (or should have started) the tail run.
     */
    private static function trimToUtf8Boundary(string $window): string
    {
        $length = strlen($window);
        $run = 0;
        while ($run < $length && (ord($window[$length - 1 - $run]) & 0xC0) === 0x80) {
            $run++;
        }

        if ($run === $length) {
            // The whole window is continuation bytes: no intact codepoint.
            return '';
        }

        $keepThrough = $length - $run - 1;
        $lead = ord($window[$keepThrough]);

        if (($lead & 0x80) === 0x00) {
            // ASCII tail byte (run 0) or orphan continuations behind ASCII
            // (already-malformed input): keep through the ASCII byte.
            return substr($window, 0, $keepThrough + 1);
        }

        $sequence = ($lead & 0xF8) === 0xF0
            ? 4
            : (($lead & 0xF0) === 0xE0
                ? 3
                : (($lead & 0xE0) === 0xC0 ? 2 : 1));

        if ($run >= $sequence - 1) {
            // Tail sequence complete — keep it whole.
            return substr($window, 0, $keepThrough + $sequence);
        }

        // Split by the window edge: drop the lead with its partial tail.
        return substr($window, 0, $keepThrough);
    }
}
