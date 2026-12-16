<?php

/**
 * Phlix media server component: Arr.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Server\Arr;

use Closure;
use Phlix\Shared\Arr\Transport\ArrTransportInterface;
use RuntimeException;

/**
 * Non-blocking *arr HTTP transport for the Phlix server's Swoole event loop.
 *
 * ## Why this exists
 *
 * phlix-shared's {@see \Phlix\Shared\Arr\AbstractArrClient} delegates all HTTP I/O
 * to an injected {@see ArrTransportInterface}. When none is injected it falls back
 * to the bundled, **blocking** {@see \Phlix\Shared\Arr\Transport\CurlArrTransport}
 * (documented CLI/test only). The phlix server runs on Swoole's event loop with a
 * deliberately curated coroutine hook mask ({@see \Phlix\Server\Runtime\SwooleRuntime})
 * that EXCLUDES `SWOOLE_HOOK_NATIVE_CURL` (and file IO). A blocking `curl_exec()` is
 * therefore NOT yielded by the scheduler — it stalls every coroutine on the worker
 * until the (potentially slow/unreachable) *arr instance responds.
 *
 * This transport instead uses {@see \Swoole\Coroutine\Http\Client}, a native
 * coroutine HTTP client that yields the current coroutine while waiting on the
 * socket — independent of any `SWOOLE_HOOK_*` flag (it is not a hooked native call,
 * it is coroutine-native by construction). A slow *arr instance therefore parks one
 * coroutine instead of freezing the worker.
 *
 * TLS peer + hostname verification is ON for `https://` targets (matching the
 * server's F2 metadata-TLS posture and the shared transport's default), so a MITM
 * cannot tamper with *arr API responses in transit. The settings that carry this
 * posture are assembled by {@see self::clientSettings()} — a pure method consumed
 * by {@see self::request()} and pinned directly by the unit tests, so flipping a
 * verification flag is a red build, not a silent ship.
 *
 * ## Scheme enforcement
 *
 * Only explicit `http` and `https` URLs are accepted; a missing or foreign scheme
 * is rejected rather than silently defaulted (finding phlix-server-metadata-048:
 * the old default-to-http meant a typo'd URL downgraded to plaintext silently).
 * `http://` to a non-loopback host is refused unless `allow_insecure => true` is
 * set in config/arr.php (or passed to the constructor): *arr API keys travel in
 * the query string, so a plaintext remote target leaks them to the network. The
 * literal loopback hosts (`localhost`, `127.0.0.0/8`, `::1`) stay exempt so the
 * shipped config defaults keep working; names that resolve to loopback addresses
 * cannot be inspected here and are therefore NOT exempt.
 *
 * @package Phlix\Server\Arr
 * @since 0.34.0
 */
final class WorkermanArrTransport implements ArrTransportInterface
{
    /**
     * Default system CA bundle used for TLS peer verification of `https://` targets.
     */
    public const DEFAULT_CA_BUNDLE = '/etc/ssl/certs/ca-certificates.crt';

    /**
     * The only URL schemes this transport will dial; anything else is refused
     * before a client is constructed.
     *
     * @var array<string, true>
     */
    private const ALLOWED_SCHEMES = ['http' => true, 'https' => true];

    /**
     * Overall request timeout in seconds.
     */
    private readonly int $timeout;

    /**
     * CA bundle path used to verify `https://` peers.
     */
    private readonly string $caBundle;

    /**
     * True when non-loopback `http://` targets are permitted (explicit opt-in).
     */
    private readonly bool $allowInsecure;

    /**
     * Test seam: factory producing the coroutine client. Null uses the real
     * {@see \Swoole\Coroutine\Http\Client}.
     *
     * @var (Closure(string $host, int $port, bool $ssl): \Swoole\Coroutine\Http\Client)|null
     */
    private readonly ?\Closure $clientFactory;

    /**
     * @param int $timeout Overall request timeout in seconds.
     * @param string $caBundle CA bundle path used to verify `https://` peers.
     * @param bool|null $allowInsecure Permit non-loopback `http://` targets. Null
     *     (the production default) resolves the top-level `allow_insecure` key of
     *     config/arr.php; the key must be the literal `true` to allow, anything
     *     else — absent, malformed, unreadable config — fails closed to false.
     * @param Closure(string, int, bool): \Swoole\Coroutine\Http\Client|null $clientFactory
     *     Internal test seam; production wiring (the DI autowire in
     *     MediaServicesProvider) never passes it.
     *
     * @since 0.103.0 The allowInsecure/clientFactory parameters.
     */
    public function __construct(
        int $timeout = 30,
        string $caBundle = self::DEFAULT_CA_BUNDLE,
        ?bool $allowInsecure = null,
        ?\Closure $clientFactory = null,
    ) {
        $this->timeout = $timeout;
        $this->caBundle = $caBundle;
        $this->allowInsecure = $allowInsecure ?? self::resolveAllowInsecure();
        $this->clientFactory = $clientFactory;
    }

    /**
     * {@inheritDoc}
     *
     * Executes the request through a {@see \Swoole\Coroutine\Http\Client}, which
     * yields the coroutine while awaiting the response rather than blocking the
     * worker. Returns the HTTP status code and raw response body; status mapping
     * (401/404/4xx) is the caller's concern, per the interface contract.
     *
     * @param array<string> $headers Headers as raw `Name: value` strings.
     * @return array{status:int, body:string}
     * @throws RuntimeException On a transport-level failure (bad URL, refused
     *     scheme, connect error).
     */
    #[\Override]
    public function request(string $method, string $url, array $headers, ?string $body): array
    {
        if ($url === '') {
            throw new RuntimeException('WorkermanArrTransport: empty request URL');
        }
        if ($method === '') {
            throw new RuntimeException('WorkermanArrTransport: empty request method');
        }

        $parts = parse_url($url);
        if ($parts === false || !isset($parts['host'])) {
            throw new RuntimeException('WorkermanArrTransport: malformed request URL: ' . $url);
        }

        $host = is_string($parts['host']) ? $parts['host'] : '';
        if (!isset($parts['scheme']) || !is_string($parts['scheme'])) {
            throw new RuntimeException(
                'WorkermanArrTransport: missing URL scheme (only http and https are allowed): ' . $url
            );
        }
        $scheme = strtolower($parts['scheme']);
        if (!isset(self::ALLOWED_SCHEMES[$scheme])) {
            throw new RuntimeException(
                'WorkermanArrTransport: unsupported URL scheme "' . $scheme
                . '" (only http and https are allowed): ' . $url
            );
        }
        $ssl = $scheme === 'https';
        if (!$ssl && !$this->allowInsecure && !self::isLoopbackHost($host)) {
            throw new RuntimeException(
                'WorkermanArrTransport: refusing plaintext http:// target on non-loopback host '
                . $host . ' — *arr API keys travel in the query string; use https:// or set'
                . " allow_insecure => true in config/arr.php for a trusted private network: " . $url
            );
        }

        $port = isset($parts['port']) && is_int($parts['port'])
            ? $parts['port']
            : ($ssl ? 443 : 80);

        $path = isset($parts['path']) && is_string($parts['path']) ? $parts['path'] : '/';
        if ($path === '') {
            $path = '/';
        }
        if (isset($parts['query']) && is_string($parts['query']) && $parts['query'] !== '') {
            $path .= '?' . $parts['query'];
        }

        $client = $this->newClient($host, $port, $ssl);

        $client->set($this->clientSettings($host, $ssl));

        $client->setMethod($method);
        $client->setHeaders($this->parseHeaders($headers));

        if ($body !== null && $body !== '') {
            $client->setData($body);
        }

        $ok = $client->execute($path);

        $statusCode = is_int($client->statusCode) ? $client->statusCode : 0;
        $errCode = is_int($client->errCode) ? $client->errCode : 0;
        $rawBody = is_string($client->body) ? $client->body : '';

        $client->close();

        if ($ok === false || $statusCode <= 0 || $errCode !== 0) {
            throw new RuntimeException(
                'WorkermanArrTransport: HTTP request to ' . $host . ' failed'
                . ($errCode !== 0 ? ' (errCode ' . $errCode . ')' : ''),
                $errCode
            );
        }

        return ['status' => $statusCode, 'body' => $rawBody];
    }

    /**
     * Assembles the {@see \Swoole\Coroutine\Http\Client::set()} settings for a
     * target. No sockets, no client construction (the only side effect is the
     * is_file stat on the ca-bundle) — so the TLS posture (peer verification ON,
     * hostname pinned to the dial target, self-signed rejected, system bundle
     * honored) is directly testable and mutation-visible.
     *
     * @return array<string, mixed>
     *
     * @since 0.103.0
     */
    private function clientSettings(string $host, bool $ssl): array
    {
        $settings = [
            'timeout' => $this->timeout,
        ];
        if ($ssl) {
            // Verify the peer certificate + hostname; reject self-signed certs.
            $settings['ssl_verify_peer'] = true;
            $settings['ssl_allow_self_signed'] = false;
            $settings['ssl_host_name'] = $host;
            if ($this->caBundle !== '' && is_file($this->caBundle)) {
                $settings['ssl_cafile'] = $this->caBundle;
            }
        }

        return $settings;
    }

    /**
     * Builds the coroutine HTTP client. Production path is the real Swoole client
     * (guarded here, not in request(), so the URL guards stand on any host); the
     * clientFactory seam exists purely for tests.
     *
     * @since 0.103.0
     */
    private function newClient(string $host, int $port, bool $ssl): \Swoole\Coroutine\Http\Client
    {
        if ($this->clientFactory !== null) {
            return ($this->clientFactory)($host, $port, $ssl);
        }
        if (!class_exists(\Swoole\Coroutine\Http\Client::class)) {
            throw new RuntimeException(
                'WorkermanArrTransport requires the Swoole coroutine HTTP client (ext-swoole)'
            );
        }

        return new \Swoole\Coroutine\Http\Client($host, $port, $ssl);
    }

    /**
     * True for the literal loopback host forms: `localhost` (any case), any
     * `127.0.0.0/8` address — validated as a literal IPv4, so registrable
     * hostnames that merely begin with the label "127." are NOT exempt — and
     * IPv6 `::1` (with or without URL brackets).
     * Hostnames that merely resolve to loopback are not detectable here.
     *
     * @since 0.103.0
     */
    private static function isLoopbackHost(string $host): bool
    {
        $normalized = strtolower(trim($host));
        if (str_starts_with($normalized, '[') && str_ends_with($normalized, ']')) {
            $normalized = substr($normalized, 1, -1);
        }

        return $normalized === 'localhost'
            || $normalized === '::1'
            || (
                filter_var($normalized, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
                && str_starts_with($normalized, '127.')
            );
    }

    /**
     * Reads the `allow_insecure` opt-in from the top level of config/arr.php.
     * Fail-closed: only a present file returning an array whose top-level
     * `allow_insecure` is the literal boolean true enables plaintext remote
     * targets; unreadable/missing/malformed config keeps verification strict.
     *
     * @since 0.103.0
     */
    private static function resolveAllowInsecure(?string $configFile = null): bool
    {
        $configFile ??= dirname(__DIR__, 3) . '/config/arr.php';
        if (!is_file($configFile)) {
            return false;
        }

        $config = @include $configFile;

        return is_array($config) && ($config['allow_insecure'] ?? null) === true;
    }

    /**
     * Converts raw `Name: value` header strings into the associative map that
     * {@see \Swoole\Coroutine\Http\Client::setHeaders()} expects.
     *
     * @param array<string> $headers
     * @return array<string, string>
     */
    private function parseHeaders(array $headers): array
    {
        $map = [];
        foreach ($headers as $header) {
            $pos = strpos($header, ':');
            if ($pos === false) {
                continue;
            }
            $name = trim(substr($header, 0, $pos));
            $value = trim(substr($header, $pos + 1));
            if ($name !== '') {
                $map[$name] = $value;
            }
        }

        return $map;
    }
}
