<?php

/**
 * Phlix media server component: Hub.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub;

use InvalidArgumentException;
use Phlix\Common\Env\EnvConfig;
use Phlix\Shared\Security\Base64Url;
use Psr\Log\LoggerInterface;
use Throwable;

/**
 * Validates JWTs issued by the Phlix Hub using the hub's JWKS.
 *
 * This validator:
 * 1. Extracts the `kid` (key ID) from the JWT header.
 * 2. Fetches and caches JWKS from the hub's JWKS URL. Cleartext `http://`
 *    hub URLs to non-loopback hosts are refused by default (the hub's Ed25519
 *    signing keys are trust anchors — an on-path attacker that could swap
 *    them could mint any identity this server accepts). Setting
 *    `PHLIX_HUB_JWKS_REQUIRE_TLS=0` opts back into warn-only, mirroring the
 *    `PHLIX_RELAY_REQUIRE_TLS` posture (phlix-server-devices-013).
 * 3. Finds the signing key matching the `kid`; refetches once on cache miss (handles key rotation),
 *    and rejects any resolved key that does not itself carry that kid (B-08 kid cross-check — a
 *    token signed under key A can never validate by presenting kid B).
 * 4. Verifies the Ed25519 signature using `sodium_crypto_sign_verify_detached`.
 * 5. Validates `iss == 'phlix-hub'`, `aud == 'phlix-server'`, `server_id` matches the server's own ID.
 * 6. Validates the time-window claims: `exp` has passed, `nbf` (when present) is not
 *    future-dated beyond the clock-skew tolerance, and `iat` (when present) lies inside
 *    the freshness window `[now - (max age + skew), now + skew]` — absent or non-integer
 *    `nbf`/`iat` impose no constraint, per JWT semantics and the hub's own token shapes
 *    (phlix-server-devices-039).
 * 7. Returns `HubUserClaims` on success; `null` on any failure.
 *
 * @package Phlix\Hub
 * @since 0.11.0
 */
final class HubJwtValidator implements HubJwtValidatorInterface
{
    private const EXPECTED_ISSUER = 'phlix-hub';

    /**
     * Minimum seconds between JWKS refetch attempts triggered by unknown-kid
     * misses. Without it, a flood of JWTs carrying forged kids amplifies into
     * two synchronous HTTP round-trips to the hub per request (DoS via the
     * validator). During cooldown an unknown kid is resolved from the
     * last-known (even TTL-expired) key set instead.
     */
    private const DEFAULT_JWKS_FETCH_COOLDOWN = 30;

    /**
     * Clock-skew tolerance in seconds for the nbf/iat sanity gates: hub and
     * server clocks are not perfectly synchronised, so a claim a few seconds
     * into the future stays accepted while a far-future nbf/iat (which would
     * otherwise let a pre-dated token sit valid indefinitely before its own
     * issue time, or launder a wrong-clock mint) is rejected.
     */
    private const DEFAULT_CLOCK_SKEW_SECONDS = 60;

    /**
     * How far in the PAST an iat claim may sit and still be accepted (plus
     * the skew tolerance). Sized generously above every legitimate hub token
     * shape observed on disk — the hub's enrollment JWTs live up to 7 days,
     * but they carry aud 'server' and never reach this validator; account-
     * link-shaped tokens here use hour-scale lifetimes — yet the bound is
     * finite, so a stolen not-yet-expired token cannot be replayed forever
     * purely because its `exp` is far out (phlix-server-devices-039).
     */
    private const DEFAULT_IAT_MAX_AGE_SECONDS = 86400;

    private JwksCache $jwksCache;

    /**
     * Creates a new HubJwtValidator.
     *
     * @param string $hubJwksUrl The hub's JWKS URL (e.g. `https://hub.example.com/.well-known/jwks.json`).
     * @param HttpClientFactoryInterface $httpClientFactory Factory for creating HTTP clients to fetch JWKS.
     * @param LoggerInterface  $logger           Logger instance for diagnostic messages.
     * @param string            $serverId         This server's unique ID (used for audience validation).
     * @param JwksCache|null    $jwksCache        Optional JWKS cache instance (creates default if null).
     * @param int               $cacheTtl         JWKS cache TTL in seconds (default 900).
     * @param int               $jwksFetchCooldown Seconds between unknown-kid refetches
     *                                            (default 30; 0 disables rate-limiting).
     */
    public function __construct(
        private readonly string $hubJwksUrl,
        private readonly HttpClientFactoryInterface $httpClientFactory,
        private readonly LoggerInterface $logger,
        private readonly string $serverId,
        ?JwksCache $jwksCache = null,
        int $cacheTtl = 900,
        private readonly int $jwksFetchCooldown = self::DEFAULT_JWKS_FETCH_COOLDOWN,
    ) {
        $this->jwksCache = $jwksCache ?? new JwksCache($cacheTtl);
    }

    /**
     * Validates a hub-issued JWT and returns the extracted claims.
     *
     * @param string $jwt The raw JWT string to validate.
     *
     * @return HubUserClaims|null The validated claims, or null if the token is invalid.
     */
    #[\Override]
    public function validate(string $jwt): ?HubUserClaims
    {
        try {
            $parts = $this->splitJwt($jwt);

            $header = $this->decodeJson($parts[0]);
            $payload = $this->decodeJson($parts[1]);
            $signature = $this->base64UrlDecode($parts[2]);

            $kid = is_string($header['kid'] ?? null) ? $header['kid'] : null;
            if ($kid === null || $kid === '') {
                $this->logger->debug('Hub JWT validation failed: missing kid in header');
                return null;
            }

            $jwk = $this->resolveJwk($kid);
            if ($jwk === null) {
                $this->logger->debug('Hub JWT validation failed: could not resolve JWK', ['kid' => $kid]);
                return null;
            }

            // kid cross-check (B-08, server half of the hub law at
            // phlix-hub src/Hub/EnrollmentJwtService.php:209-211): the key
            // was resolved FROM the header's kid, so the JWK must carry that
            // very identity itself. Without this binding the slot the header
            // names decides what verifies — a token signed under key A would
            // validate by presenting kid B whenever cache slot B held A's
            // material. Fail closed on an anonymous key (no kid of its own):
            // it cannot be bound to anything. hash_equals keeps the identity
            // compare constant-time, same posture as the signature check.
            $jwkKid = is_string($jwk['kid'] ?? null) ? $jwk['kid'] : '';
            if ($jwkKid === '' || !hash_equals($kid, $jwkKid)) {
                $this->logger->debug('Hub JWT validation failed: resolved JWK does not carry the header kid', [
                    'kid' => $kid,
                ]);
                return null;
            }

            $publicKey = $this->jwkToEd25519PublicKey($jwk);
            $signedMessage = $parts[0] . '.' . $parts[1];

            $isValidSignature = $signature !== ''
                && $publicKey !== ''
                && sodium_crypto_sign_verify_detached($signature, $signedMessage, $publicKey);
            if (!$isValidSignature) {
                $this->logger->debug('Hub JWT validation failed: invalid signature');
                return null;
            }

            $payloadIss = is_string($payload['iss'] ?? null) ? $payload['iss'] : '';
            if ($payloadIss !== self::EXPECTED_ISSUER) {
                $this->logger->debug('Hub JWT validation failed: wrong issuer', [
                    'expected' => self::EXPECTED_ISSUER,
                    'actual' => $payloadIss,
                ]);
                return null;
            }

            $payloadAud = is_string($payload['aud'] ?? null) ? $payload['aud'] : '';
            if ($payloadAud !== 'phlix-server') {
                $this->logger->debug('Hub JWT validation failed: wrong audience', [
                    'expected' => 'phlix-server',
                    'actual' => $payloadAud,
                ]);
                return null;
            }

            $payloadServerId = is_string($payload['server_id'] ?? null) ? $payload['server_id'] : '';
            if ($payloadServerId !== $this->serverId) {
                $this->logger->debug('Hub JWT validation failed: wrong server_id', [
                    'expected' => $this->serverId,
                    'actual' => $payloadServerId,
                ]);
                return null;
            }

            $payloadExp = is_int($payload['exp'] ?? null) ? $payload['exp'] : 0;
            if ($payloadExp < time()) {
                $this->logger->debug('Hub JWT validation failed: token expired');
                return null;
            }

            // nbf/iat sanity windows (phlix-server-devices-039). Absent or
            // non-integer claims impose no constraint: the hub's enrollment
            // shape never sets nbf, and every legitimate older token carries
            // an iat whose age stays inside DEFAULT_IAT_MAX_AGE_SECONDS — but
            // a present claim is no longer ignored, so a pre/post-dated token
            // cannot sit indefinitely valid on the strength of exp alone.
            $now = time();
            $skew = self::DEFAULT_CLOCK_SKEW_SECONDS;

            $payloadNbf = is_int($payload['nbf'] ?? null) ? $payload['nbf'] : null;
            if ($payloadNbf !== null && $payloadNbf > $now + $skew) {
                $this->logger->debug('Hub JWT validation failed: token not yet valid', [
                    'nbf' => $payloadNbf,
                ]);
                return null;
            }

            $payloadIat = is_int($payload['iat'] ?? null) ? $payload['iat'] : null;
            if ($payloadIat !== null) {
                if ($payloadIat > $now + $skew) {
                    $this->logger->debug('Hub JWT validation failed: token issued in the future', [
                        'iat' => $payloadIat,
                    ]);
                    return null;
                }

                if ($now - $payloadIat > self::DEFAULT_IAT_MAX_AGE_SECONDS + $skew) {
                    $this->logger->debug('Hub JWT validation failed: token issued too far in the past', [
                        'iat' => $payloadIat,
                    ]);
                    return null;
                }
            }

            /** @var array<string> $scope */
            $scope = is_array($payload['scope'] ?? null) ? array_filter($payload['scope'], 'is_string') : [];

            $hubUserId = is_string($payload['hub_user_id'] ?? null)
                ? $payload['hub_user_id']
                : (is_string($payload['sub'] ?? null) ? $payload['sub'] : '');

            // Extract token or opaque_token claim from the hub JWT
            $token = is_string($payload['token'] ?? null)
                ? $payload['token']
                : (is_string($payload['opaque_token'] ?? null) ? $payload['opaque_token'] : '');

            return new HubUserClaims(
                userId: $hubUserId,
                serverId: $payloadServerId,
                subject: is_string($payload['sub'] ?? null) ? $payload['sub'] : '',
                issuer: $payloadIss,
                expiresAt: $payloadExp,
                scope: $scope,
                token: $token,
            );
        } catch (Throwable $e) {
            $this->logger->debug('Hub JWT validation failed: unexpected error', [
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    /**
     * Forces a refresh of the cached JWKS.
     *
     * @return void
     */
    #[\Override]
    public function refreshJwks(): void
    {
        $this->jwksCache->invalidate();
        $this->fetchHubJwks();
    }

    /**
     * Splits a JWT into its three parts.
     *
     * @param string $jwt The JWT string.
     *
     * @return array{0: string, 1: string, 2: string} The header, payload, and signature as base64url strings.
     *
     * @throws InvalidArgumentException If the JWT does not have exactly 3 parts.
     */
    private function splitJwt(string $jwt): array
    {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            throw new InvalidArgumentException('JWT must have exactly 3 parts');
        }
        return $parts;
    }

    /**
     * Decodes a base64url-encoded JSON string.
     *
     * @param string $data The base64url-encoded data.
     *
     * @return array<string, mixed> The decoded JSON array.
     *
     * @throws InvalidArgumentException If decoding or JSON parsing fails.
     */
    /**
     * @return array<string, mixed>
     */
    private function decodeJson(string $data): array
    {
        $decoded = $this->base64UrlDecode($data);
        $json = json_decode($decoded, true);
        if (!is_array($json)) {
            throw new InvalidArgumentException('Invalid JSON in JWT part');
        }
        /** @var array<string, mixed> */
        return $json;
    }

    /**
     * Decodes a base64url-encoded string — delegated to the shared
     * {@see Base64Url} strict arm (phlix-shared v0.56.0 adoption).
     *
     * The legacy body's `?: ''` coalesce collapsed a decoded literal "0"
     * segment to ""; the shared arm returns "0". Proven inert: both values
     * fail the downstream `json_decode(...) === array` / signature checks
     * identically, and a 1500-vector harness at the parent implementation
     * found zero observable divergence.
     *
     * @param string $data The base64url-encoded data.
     *
     * @return string The raw binary data.
     */
    private function base64UrlDecode(string $data): string
    {
        return Base64Url::decode($data, true);
    }

    /**
     * Resolves a JWK by kid, fetching from the hub at most once per cooldown.
     *
     * Fresh cache hit first. On a miss the full key set is refetched — but
     * only when the {@see DEFAULT_JWKS_FETCH_COOLDOWN|cooldown} since the last
     * attempt has elapsed; the historical invalidate-and-refetch-again second
     * round-trip is gone, because a fetch returns the ENTIRE key set, so if
     * the kid is absent from a just-fetched set, re-fetching within the same
     * request only amplifies attacker-controlled traffic. During cooldown —
     * and after a failed refetch — the last-known entry for the kid (even
     * TTL-expired) is served so legitimate rotation keeps validating.
     *
     * @param string $kid The key ID to resolve.
     *
     * @return array<string, mixed>|null The JWK array, or null if not found.
     */
    private function resolveJwk(string $kid): ?array
    {
        $jwk = $this->jwksCache->get($kid);
        if ($jwk !== null) {
            return $jwk;
        }

        if ($this->jwksCache->isFetchCoolingDown($this->jwksFetchCooldown)) {
            return $this->jwksCache->getStale($kid);
        }

        $this->fetchHubJwks();

        return $this->jwksCache->get($kid) ?? $this->jwksCache->getStale($kid);
    }

    /**
     * Fetches JWKS from the hub and populates the cache.
     *
     * Records the attempt in the cache first (success OR failure) so the
     * unknown-kid cooldown also protects against floods while the hub is down.
     *
     * @return void
     */
    private function fetchHubJwks(): void
    {
        $this->jwksCache->noteFetchAttempt();

        try {
            if (!HubUrlPolicy::isHttpScheme($this->hubJwksUrl)) {
                $this->logger->warning('Refusing to fetch hub JWKS over a non-http(s) scheme', [
                    'url' => $this->hubJwksUrl,
                ]);

                return;
            }
            if (HubUrlPolicy::isCleartextNonLoopback($this->hubJwksUrl)) {
                // phlix-server-devices-053: whichever way THIS leg answers,
                // the pairing knob may have been opted out underneath it (or
                // this one underneath the pairing) — a split pairing. One
                // cross-knob line per process, before this leg's own verdict;
                // the refuse/proceed arms and their warnings are untouched.
                HubTlsPosture::warnIfSplit($this->logger);

                // The JWKS response is this server's trust anchor: whoever can
                // edit it in transit can mint any hub-user identity this server
                // accepts. Default-deny cleartext to a non-loopback host; the
                // operator turns the gate back into the old warn-only posture
                // with the explicit opt-out knob (mirrors PHLIX_RELAY_REQUIRE_TLS,
                // phlix-server-devices-013).
                if (EnvConfig::boolOptOut('PHLIX_HUB_JWKS_REQUIRE_TLS')) {
                    $this->logger->warning(
                        'Refusing to fetch hub JWKS over cleartext http:// to a non-loopback host '
                        . '(set PHLIX_HUB_JWKS_REQUIRE_TLS=0 to allow — not recommended)',
                        ['url' => $this->hubJwksUrl]
                    );

                    return;
                }

                $this->logger->warning(
                    'Fetching hub JWKS over cleartext http:// to a non-loopback host '
                    . '(allowed by PHLIX_HUB_JWKS_REQUIRE_TLS=0 opt-out)',
                    ['url' => $this->hubJwksUrl]
                );
            }

            $scheme = parse_url($this->hubJwksUrl, PHP_URL_SCHEME) ?: 'https';
            $host = parse_url($this->hubJwksUrl, PHP_URL_HOST) ?: '';
            $port = parse_url($this->hubJwksUrl, PHP_URL_PORT);
            $path = parse_url($this->hubJwksUrl, PHP_URL_PATH) ?: '/.well-known/jwks.json';

            $baseUrl = $scheme . '://' . $host . ($port ? ':' . $port : '');

            $client = $this->httpClientFactory->create($baseUrl);
            $response = $client->get($path);

            if (!$response->isSuccess()) {
                $this->logger->warning('Failed to fetch hub JWKS', [
                    'status' => $response->statusCode,
                    'hub_jwks_url' => $this->hubJwksUrl,
                ]);
                return;
            }

            $body = $response->body;
            $keys = is_array($body['keys'] ?? null) ? $body['keys'] : [];

            foreach ($keys as $jwk) {
                if (!is_array($jwk) || !isset($jwk['kid']) || !is_string($jwk['kid'])) {
                    continue;
                }
                /** @var array<string, mixed> $jwkData */
                $jwkData = $jwk;
                $this->jwksCache->set($jwk['kid'], $jwkData);
            }
        } catch (Throwable $e) {
            $this->logger->warning('Exception fetching hub JWKS', [
                'error' => $e->getMessage(),
                'hub_jwks_url' => $this->hubJwksUrl,
            ]);
        }
    }

    /**
     * Converts a JWK to an Ed25519 public key binary string.
     *
     * @param array<string, mixed> $jwk The JWK array with `kty: "OKP"`, `crv: "Ed25519"`, and `x` (base64url pubkey).
     *
     * @return string The 32-byte Ed25519 public key.
     *
     * @throws InvalidArgumentException If the JWK is not a valid Ed25519 key.
     */
    private function jwkToEd25519PublicKey(array $jwk): string
    {
        if (($jwk['kty'] ?? '') !== 'OKP' || ($jwk['crv'] ?? '') !== 'Ed25519') {
            throw new InvalidArgumentException('JWK is not an Ed25519 key');
        }

        $x = is_string($jwk['x'] ?? null) ? $jwk['x'] : '';
        if ($x === '') {
            throw new InvalidArgumentException('JWK missing "x" (public key) component');
        }

        $decoded = $this->base64UrlDecode($x);
        if (strlen($decoded) !== 32) {
            throw new InvalidArgumentException('Ed25519 public key must be 32 bytes');
        }

        return $decoded;
    }
}
