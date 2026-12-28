<?php

/**
 * Phlix media server component: OAuth2.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Plugins\OAuth2;

use Phlix\Common\Http\TlsStreamContext;
use Phlix\Common\Runtime\WorkerContext;
use Psr\Http\Message\ResponseInterface;
use Workerman\Http\Client;

/**
 * Non-blocking HTTP client for OAuth2 authorization-code providers (the GitHub
 * flow, and any future non-OIDC OAuth2 provider built on
 * {@see AbstractOAuth2Provider}).
 *
 * It mirrors the SAME proven cooperative-wait pattern as
 * {@see \Phlix\Plugins\Oidc\OidcHttpClient} / {@see \Phlix\Media\Metadata\MetadataHttpClient}
 * / {@see \Phlix\Hub\HttpClient} / {@see \Phlix\Admin\S3Client}: an async
 * {@see Client} request whose success/error callbacks push to a
 * {@see \Swoole\Coroutine\Channel} the caller `pop()`s — yielding to the event
 * loop instead of stalling the resident worker (CLAUDE.md "Async Patterns").
 * (The Channel mechanism is shared; the https routing stated below is stricter
 * than the siblings' loop-class gate.)
 *
 * When there is no running event loop / coroutine (CLI, tests) it transparently
 * falls back to a bounded blocking cURL request. Independent of the runtime
 * context, EVERY https URL takes that cURL path, where peer + hostname
 * verification are enforced via CURLOPT_SSL_VERIFYPEER/VERIFYHOST; the async
 * arm is additionally built on the strict {@see TlsStreamContext} pool
 * (S-plugins-02), so both arms verify — belt-and-braces. An OAuth2
 * token/profile (or OIDC JWKS) response fetched over an unverified channel
 * would let a MITM forge the provider's identity — which is why https never
 * rides the async arm (phlix-server-auth-004), not merely why the pool is
 * pinned strict.
 *
 * Not `final`: the concrete class is injected into the OAuth2 providers so tests
 * can substitute a double and exercise the flow with no real network.
 *
 * @package Phlix\Plugins\OAuth2
 * @since 0.102.0
 */
class OAuth2HttpClient
{
    /** @var int Request timeout in seconds. */
    private int $timeout;

    /** @var Client|null Async HTTP client instance (lazy initialised). */
    private ?Client $asyncClient = null;

    /**
     * @param int $timeout Request timeout in seconds (default 10).
     */
    public function __construct(int $timeout = 10)
    {
        $this->timeout = $timeout;
    }

    /**
     * Perform a non-blocking GET, yielding to the event loop while in flight.
     *
     * @param string                $url     Absolute URL.
     * @param array<string, string> $headers Request headers.
     *
     * @return ResponseInterface|null Response, or null on transport error/timeout.
     */
    public function get(string $url, array $headers = []): ?ResponseInterface
    {
        return $this->send('GET', $url, null, $headers);
    }

    /**
     * Perform a non-blocking POST, yielding to the event loop while in flight.
     *
     * @param string                $url     Absolute URL.
     * @param string                $body    Raw request body (already encoded).
     * @param array<string, string> $headers Request headers.
     *
     * @return ResponseInterface|null Response, or null on transport error/timeout.
     */
    public function post(string $url, string $body, array $headers = []): ?ResponseInterface
    {
        return $this->send('POST', $url, $body, $headers);
    }

    /**
     * Route the request down the async or the blocking-TLS-verifying cURL path
     * per {@see self::usesBlockingPath()}.
     *
     * @param array<string, string> $headers
     */
    private function send(string $method, string $url, ?string $body, array $headers): ?ResponseInterface
    {
        return $this->usesBlockingPath($url)
            ? $this->requestCurl($method, $url, $body, $headers)
            : $this->requestAsync($method, $url, $body, $headers);
    }

    /**
     * The branch decision for {@see self::send()} — public so the guard tests
     * can pin both arms of the decision without a live event loop.
     *
     * Two independent reasons force the blocking cURL arm:
     *
     *  1. The async arm waits on a {@see \Swoole\Coroutine\Channel}, which only
     *     makes progress inside a live worker coroutine — see
     *     {@see self::asyncWaitAvailable()}. Outside that context cURL is the
     *     only working path.
     *  2. URL scheme: ALL https egress takes cURL regardless of context. This
     *     rule was minted (phlix-server-auth-004) when the async pool was
     *     unverified outright — the vendor connection-pool ssl defaults turned
     *     verification off entirely. As of S-plugins-02 the pool is built
     *     strict through {@see TlsStreamContext}, so the routing is now
     *     belt-and-braces: the cURL arm sets CURLOPT_SSL_VERIFYPEER and
     *     CURLOPT_SSL_VERIFYHOST, and an OAuth2 token, userinfo or JWKS
     *     exchange never depends on the async arm's transport at all. The
     *     pre-fix gate asked EventLoopTls::requiresBlockingCurl() instead,
     *     which returned false for https under any event loop class other
     *     than Swoole — silently taking the async arm on non-Swoole loops.
     */
    public function usesBlockingPath(string $url): bool
    {
        return !$this->asyncWaitAvailable() || stripos($url, 'https://') === 0;
    }

    /**
     * True only while the worker event loop is running AND the call site sits
     * inside a coroutine — the sole context where a Channel wait can resume.
     * Tests override this seam to pin the routing decision as if they were a
     * resident worker; nothing else may.
     */
    protected function asyncWaitAvailable(): bool
    {
        return WorkerContext::isEventLoopRunning() && WorkerContext::inCoroutine();
    }

    /**
     * Lazily construct the async client.
     */
    private function getAsyncClient(): Client
    {
        if ($this->asyncClient === null) {
            // S-plugins-02: strict ssl context replaces the vendor pool
            // defaults. Https never reaches this arm (usesBlockingPath()),
            // so the context guards plain-http keepalive reuse and any future
            // routing change — defense-in-depth, pinned by the census guard.
            $this->asyncClient = new Client([
                'timeout' => $this->timeout,
                'context' => TlsStreamContext::verified(),
            ]);
        }
        return $this->asyncClient;
    }

    /**
     * Async request with cooperative wait via Channel.
     *
     * @param array<string, string> $headers
     */
    private function requestAsync(string $method, string $url, ?string $body, array $headers): ?ResponseInterface
    {
        $client = $this->getAsyncClient();

        $options = [
            'method' => $method,
            'headers' => $headers,
        ];
        if ($body !== null) {
            $options['data'] = $body;
        }

        $channel = new \Swoole\Coroutine\Channel(1);
        $state = ['response' => null, 'error' => null];

        $options['success'] = function (ResponseInterface $response) use (&$state, $channel): void {
            $state['response'] = $response;
            $channel->push(true);
        };
        $options['error'] = function (\Throwable $error) use (&$state, $channel): void {
            $state['error'] = $error;
            $channel->push(true);
        };

        // Initiate async request (non-blocking), then yield until done/timeout.
        $client->request($url, $options);
        $channel->pop((float) $this->timeout);

        if ($state['error'] !== null) {
            return null;
        }

        return $state['response'];
    }

    /**
     * Bounded, TLS-verifying blocking cURL path: CLI/test contexts AND every
     * https URL, regardless of runtime context.
     *
     * @param array<string, string> $headers
     */
    private function requestCurl(string $method, string $url, ?string $body, array $headers): ?ResponseInterface
    {
        if ($url === '') {
            return null;
        }

        $ch = curl_init();
        if ($ch === false) {
            return null;
        }

        $headerLines = [];
        foreach ($headers as $key => $value) {
            $headerLines[] = $key . ': ' . $value;
        }

        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_TIMEOUT, $this->timeout);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, $this->timeout);
        curl_setopt($ch, CURLOPT_HTTPHEADER, $headerLines);
        curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, true);
        curl_setopt($ch, CURLOPT_SSL_VERIFYHOST, 2);

        if ($method === 'POST') {
            curl_setopt($ch, CURLOPT_POST, true);
            if ($body !== null && $body !== '') {
                curl_setopt($ch, CURLOPT_POSTFIELDS, $body);
            }
        }

        $raw = curl_exec($ch);
        $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
        // PHP 8.5 wave: CurlHandle objects release on destruct since 8.0;
        // curl_close() is deprecated since 8.5. unset() = same release point.
        unset($ch);

        if (!is_string($raw)) {
            return null;
        }

        return new \Workerman\Http\Response((int) $httpCode, [], $raw);
    }
}
