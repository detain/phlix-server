<?php

/**
 * Phlix media server component: Oidc.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Plugins\Oidc;

use RuntimeException;

/**
 * Fetches and caches OIDC Discovery documents for 24 hours.
 *
 * The discovery document contains endpoints and capabilities of the OIDC
 * provider, including authorization, token, userinfo, and JWKS endpoints.
 *
 * @package Phlix\Plugins\Oidc
 * @since 0.11.0
 */
final class DiscoveryDocument
{
    private const CACHE_TTL = 86400;
    private const DISCOVERY_PATH = '/.well-known/openid-configuration';

    /**
     * The plain-HTTP dev allowance (S-auth-007, finding phlix-server-auth-049):
     * EXACT host equality against the loopback trio — never a string prefix.
     * IPv6 is stored unbracketed; {@see self::normalisedHost()} folds the
     * bracketed form parse_url() yields for `http://[::1]…` URLs.
     */
    private const array HTTP_LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '::1'];

    /** @var array<string, mixed>|null Cached discovery data */
    private static ?array $memoryCache = null;

    /** @var int|null Cache timestamp */
    private static ?int $cacheTimestamp = null;

    /** @var string The provider base URL */
    private string $providerUrl;

    /** @var string Path to file cache directory */
    private string $cacheDir;

    /** @var array<string, mixed>|null The parsed discovery document */
    private ?array $document = null;

    /** @var OidcHttpClient Non-blocking HTTP client for the discovery fetch. */
    private OidcHttpClient $httpClient;

    public function __construct(string $providerUrl, ?string $cacheDir = null, ?OidcHttpClient $httpClient = null)
    {
        $this->providerUrl = rtrim($providerUrl, '/');
        $this->cacheDir = $cacheDir ?? sys_get_temp_dir() . '/phlix_oidc_cache';
        if (!is_dir($this->cacheDir)) {
            mkdir($this->cacheDir, 0755, true);
        }
        $this->httpClient = $httpClient ?? new OidcHttpClient();
    }

    /**
     * Get a value from the discovery document.
     *
     * @param string $key The key to look up
     * @return mixed The value or null if not found
     */
    public function get(string $key): mixed
    {
        $doc = $this->getDocument();

        return $doc[$key] ?? null;
    }

    /**
     * Get the issuer identifier from the discovery document.
     *
     * @return string The issuer URL
     * @throws RuntimeException When issuer is not found
     */
    public function issuer(): string
    {
        $issuer = $this->get('issuer');
        if ($issuer === null) {
            throw new RuntimeException('OIDC discovery document missing issuer');
        }
        if (!is_string($issuer)) {
            throw new RuntimeException('OIDC discovery document issuer is not a string');
        }
        return $issuer;
    }

    /**
     * Get the authorization endpoint URL.
     *
     * @return string The authorization endpoint URL
     * @throws RuntimeException When endpoint is not found
     */
    public function authorizationEndpoint(): string
    {
        $endpoint = $this->get('authorization_endpoint');
        if ($endpoint === null) {
            throw new RuntimeException('OIDC discovery document missing authorization_endpoint');
        }
        if (!is_string($endpoint)) {
            throw new RuntimeException('OIDC discovery document authorization_endpoint is not a string');
        }
        return $endpoint;
    }

    /**
     * Get the token endpoint URL.
     *
     * @return string The token endpoint URL
     * @throws RuntimeException When endpoint is not found
     */
    public function tokenEndpoint(): string
    {
        $endpoint = $this->get('token_endpoint');
        if ($endpoint === null) {
            throw new RuntimeException('OIDC discovery document missing token_endpoint');
        }
        if (!is_string($endpoint)) {
            throw new RuntimeException('OIDC discovery document token_endpoint is not a string');
        }
        return $endpoint;
    }

    /**
     * Get the userinfo endpoint URL.
     *
     * @return string|null The userinfo endpoint URL or null if not available
     */
    public function userinfoEndpoint(): ?string
    {
        $value = $this->get('userinfo_endpoint');
        if ($value === null) {
            return null;
        }
        return is_string($value) ? $value : null;
    }

    /**
     * Get the JWKS URI for token verification.
     *
     * @return string The JWKS URI
     * @throws RuntimeException When JWKS URI is not found
     */
    public function jwksUri(): string
    {
        $uri = $this->get('jwks_uri');
        if ($uri === null) {
            throw new RuntimeException('OIDC discovery document missing jwks_uri');
        }
        if (!is_string($uri)) {
            throw new RuntimeException('OIDC discovery document jwks_uri is not a string');
        }
        return $uri;
    }

    /**
     * Get the full discovery document, fetching and caching if necessary.
     *
     * @return array<string, mixed> The discovery document
     */
    public function getDocument(): array
    {
        if ($this->document !== null) {
            return $this->document;
        }

        $this->document = $this->loadFromCache();
        if ($this->document !== null) {
            return $this->document;
        }

        /** @var array<string, mixed> $fetched */
        $fetched = $this->fetchDiscoveryDocument();
        $this->document = $fetched;
        $this->saveToCache($this->document);

        /** @var array<string, mixed> */
        return $this->document;
    }

    /**
     * Get the provider URL.
     *
     * @return string The provider URL
     */
    public function getProviderUrl(): string
    {
        return $this->providerUrl;
    }

    /**
     * Transport-safety policy for a provider URL (S-server-auth-14, finding
     * phlix-server-auth-027).
     *
     * provider_url is not display metadata: the discovery document, jwks_uri
     * and token_endpoint are fetched SERVER-SIDE from it on every login, so
     * an http:// IdP silently downgrades token confidentiality and a
     * credentials-bearing or malformed URL turns the admin setting into a
     * server-side fetch target. This is the single strict rule shared by the
     * plugin save gate ({@see Plugin::saveSettings()}), the admin
     * controller's 400 arm ({@see \Phlix\Plugins\Oidc\Controller\OidcAdminController::saveSettings()},
     * which delegates here since S-auth-007) and the lazy fetch guard
     * below. The plain-HTTP allowance is the EXACT parse_url host ∈
     * {@see self::HTTP_LOOPBACK_HOSTS} (any port) — never a string prefix:
     * the pre-fix controller check `str_starts_with($url,
     * 'http://localhost')` over-accepted 'http://localhostevil.test'
     * (finding phlix-server-auth-049).
     *
     * @return string|null Human-readable refusal reason, or null when the
     *                      URL is transport-acceptable. Callers decide how a
     *                      refusal surfaces (400 at the admin controller,
     *                      InvalidArgumentException at save time,
     *                      RuntimeException at fetch time).
     */
    public static function providerUrlRefusal(string $providerUrl): ?string
    {
        $parts = parse_url($providerUrl);
        if ($parts === false) {
            return 'Provider URL must be a valid URL';
        }

        if (($parts['user'] ?? '') !== '' || ($parts['pass'] ?? '') !== '') {
            return 'Provider URL must not include credentials';
        }

        $host = $parts['host'] ?? '';
        if ($host === '') {
            return 'Provider URL must include a host';
        }

        $scheme = $parts['scheme'] ?? '';
        if ($scheme === 'https') {
            return null;
        }

        if (
            $scheme === 'http'
            && in_array(strtolower(trim($host, '[]')), self::HTTP_LOOPBACK_HOSTS, true)
        ) {
            return null;
        }

        return 'Provider URL must use HTTPS (or localhost for development)';
    }

    /**
     * Fetch the discovery document from the OIDC provider.
     *
     * @return array<string, mixed> The discovery document
     * @throws RuntimeException When fetch fails, or when the provider URL
     *                          violates the transport policy (S-server-auth-14)
     */
    private function fetchDiscoveryDocument(): array
    {
        // S-server-auth-14 (finding phlix-server-auth-027): refuse to open a
        // socket for a transport the save gate would reject — the guard is
        // LAZY (at fetch, not construction: an unconfigured plugin
        // legitimately builds this object with '' at onEnable, and cached
        // documents keep serving) so legacy-imported or directly-seeded
        // insecure values never reach the HTTP client. The RuntimeException
        // rides the S-server-auth-05 'oidc_unavailable' failure rail.
        if ($this->providerUrl === '') {
            throw new RuntimeException('OIDC discovery fetch refused: Provider URL is not configured');
        }
        $refusal = self::providerUrlRefusal($this->providerUrl);
        if ($refusal !== null) {
            throw new RuntimeException('OIDC discovery fetch refused: ' . $refusal);
        }

        $url = $this->providerUrl . self::DISCOVERY_PATH;

        // Non-blocking: yields to the event loop while in flight instead of
        // stalling the resident worker with file_get_contents(). TLS peer +
        // host verification is enforced inside OidcHttpClient.
        $response = $this->httpClient->get($url, ['Accept' => 'application/json']);
        if ($response === null) {
            throw new RuntimeException('Failed to fetch OIDC discovery document from: ' . $url);
        }

        $content = (string) $response->getBody();
        $decoded = json_decode($content, true);
        if (!is_array($decoded)) {
            throw new RuntimeException('OIDC discovery document is not valid JSON');
        }

        /** @var array<string, mixed> */
        return $decoded;
    }

    /**
     * Try to load the discovery document from cache.
     *
     * @return array<string, mixed>|null The cached document or null if cache is stale/missing
     */
    private function loadFromCache(): ?array
    {
        if (self::$memoryCache !== null && self::$cacheTimestamp !== null) {
            if ((time() - self::$cacheTimestamp) < self::CACHE_TTL) {
                return self::$memoryCache;
            }
        }

        $cacheFile = $this->getCacheFilePath();
        if (!is_file($cacheFile)) {
            return null;
        }

        $cacheData = @file_get_contents($cacheFile);
        if ($cacheData === false) {
            return null;
        }

        $cached = json_decode($cacheData, true);
        if (!is_array($cached)) {
            return null;
        }

        $cachedAt = $cached['_cached_at'] ?? 0;
        if (!is_int($cachedAt) && !(is_string($cachedAt) && is_numeric($cachedAt))) {
            return null;
        }
        $cachedAtInt = is_string($cachedAt) ? (int) $cachedAt : $cachedAt;
        if ((time() - $cachedAtInt) > self::CACHE_TTL) {
            return null;
        }

        /** @var array<string, mixed> $cached */
        self::$memoryCache = $cached;
        self::$cacheTimestamp = $cachedAtInt;

        return $cached;
    }

    /**
     * Save the discovery document to cache.
     *
     * @param array<string, mixed> $document The document to cache
     */
    private function saveToCache(array $document): void
    {
        $document['_cached_at'] = time();
        self::$memoryCache = $document;
        self::$cacheTimestamp = time();

        $cacheFile = $this->getCacheFilePath();
        file_put_contents($cacheFile, json_encode($document));
    }

    /**
     * Get the cache file path for this provider.
     *
     * @return string The cache file path
     */
    private function getCacheFilePath(): string
    {
        $hash = md5($this->providerUrl);
        return $this->cacheDir . '/discovery_' . $hash . '.json';
    }

    /**
     * Clear the in-memory cache (for testing purposes).
     */
    public static function clearMemoryCache(): void
    {
        self::$memoryCache = null;
        self::$cacheTimestamp = null;
    }
}
