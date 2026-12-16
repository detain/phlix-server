<?php

/**
 * Phlix media server component: Oidc.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Plugins\Oidc;

use Jose\Component\Core\JWKSet;
use Phlix\Shared\Auth\AuthResult;
use Phlix\Shared\Auth\ProviderInterface;
use Phlix\Shared\Auth\UserInfo;
use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Token;
use Phlix\Plugins\Oidc\DiscoveryDocument;
use Phlix\Plugins\Oidc\IdTokenValidator;
use Phlix\Plugins\Oidc\OidcUserInfo;
use Phlix\Plugins\Oidc\OidcValidationException;
use Phlix\Plugins\OAuth2\Pkce;
use RuntimeException;

/**
 * OIDC/OAuth2 authentication provider.
 *
 * Supports two flows:
 * - Authorization Code flow: exchanges authorization code for tokens
 * - Direct API token: validates bearer token and fetches userinfo
 *
 * @package Phlix\Plugins\Oidc
 * @since 0.11.0
 */
final class OidcProvider implements ProviderInterface
{
    private DiscoveryDocument $discovery;
    private string $clientId;
    private string $clientSecret;
    private string $scopes;
    private ?JWKSet $jwkSet = null;
    private OidcHttpClient $httpClient;

    public function __construct(
        DiscoveryDocument $discovery,
        string $clientId,
        string $clientSecret,
        string $scopes = 'openid profile email',
        ?OidcHttpClient $httpClient = null,
    ) {
        $this->discovery = $discovery;
        $this->clientId = $clientId;
        $this->clientSecret = $clientSecret;
        $this->scopes = $scopes;
        $this->httpClient = $httpClient ?? new OidcHttpClient();
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function name(): string
    {
        return 'oidc';
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function supportsAuthentication(array $credentials): bool
    {
        return isset($credentials['code']) || isset($credentials['access_token']);
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function authenticate(array $credentials): AuthResult
    {
        if (isset($credentials['code'])) {
            return $this->authenticateWithCode($credentials);
        }

        if (isset($credentials['access_token'])) {
            $token = is_string($credentials['access_token']) ? $credentials['access_token'] : '';
            return $this->authenticateWithAccessToken($token);
        }

        return new AuthResult(
            success: false,
            error: 'no_supported_credentials',
        );
    }

    /**
     * Authenticate using an authorization code.
     *
     * @param array $credentials Must contain 'code' and 'redirect_uri'
     * @return AuthResult
     */
    /**
     * @param array<string, mixed> $credentials
     */
    private function authenticateWithCode(array $credentials): AuthResult
    {
        $code = is_string($credentials['code'] ?? null) ? $credentials['code'] : '';
        $redirectUri = is_string($credentials['redirect_uri'] ?? null) ? $credentials['redirect_uri'] : '';
        $nonce = is_string($credentials['nonce'] ?? null) ? $credentials['nonce'] : '';
        $codeVerifier = is_string($credentials['code_verifier'] ?? null) ? $credentials['code_verifier'] : '';

        try {
            $tokenResponse = $this->exchangeCode($code, $redirectUri, $codeVerifier);

            if (!isset($tokenResponse['id_token'])) {
                return new AuthResult(
                    success: false,
                    error: 'missing_id_token',
                );
            }

            $idTokenRaw = $tokenResponse['id_token'];
            $idToken = is_string($idTokenRaw) ? $idTokenRaw : '';

            $validator = $this->createValidator();
            $claims = $validator->validate($idToken, $this->clientId, $nonce);

            $userInfo = OidcUserInfo::fromIdTokenClaims($claims);

            $externalId = 'oidc.' . $claims->sub;

            // S-server-auth-14 (finding phlix-server-auth-028): the parsed
            // emailVerified flag was carried but inert — the email attribute
            // flowed regardless. An EXPLICIT assertion of non-verification
            // (claim present, not strict true) now blanks the email; an
            // ABSENT claim is tolerated (many IdPs omit it — verification is
            // unknown, not denied). Identity anchors on sub either way.
            $emailDenied = $claims->hasClaim('email_verified') && !$claims->emailVerified;

            $attributes = [
                'email' => $emailDenied ? null : $claims->email,
                'name' => $claims->name ?? $userInfo->getDisplayName(),
                'avatarUrl' => $claims->picture,
                'provider' => 'oidc',
            ];

            return new AuthResult(
                success: true,
                externalId: $externalId,
                attributes: $attributes,
            );
        } catch (OidcValidationException $e) {
            // S-server-auth-05 (finding phlix-server-auth-047): validation prose
            // (issuer/claims/expected-vs-actual) is server-side detail — the
            // full message goes to the AUTH log, only the stable snake token
            // rides the wire/audit (and the OIDC callback's ?error= redirect).
            LoggerFactory::get(LogChannels::AUTH)->error(
                'OIDC token validation failed',
                ['exception' => get_class($e), 'message' => $e->getMessage()]
            );
            return new AuthResult(
                success: false,
                error: 'token_validation_failed',
            );
        } catch (RuntimeException $e) {
            // S-server-auth-05: transport errors embed endpoints and provider
            // prose — log the full detail, emit the stable availability token.
            LoggerFactory::get(LogChannels::AUTH)->error(
                'OIDC provider authentication failed',
                ['exception' => get_class($e), 'message' => $e->getMessage()]
            );
            return new AuthResult(
                success: false,
                error: 'oidc_unavailable',
            );
        }
    }

    /**
     * Authenticate using an access token directly.
     *
     * @param string $accessToken
     * @return AuthResult
     */
    private function authenticateWithAccessToken(string $accessToken): AuthResult
    {
        try {
            $validator = $this->createValidator();
            $jwks = $this->getJwks();

            $userinfoEndpoint = $this->discovery->userinfoEndpoint();
            if ($userinfoEndpoint === null) {
                return new AuthResult(
                    success: false,
                    error: 'userinfo_endpoint_not_supported',
                );
            }

            // Non-blocking userinfo fetch — yields to the event loop instead of
            // stalling the worker with file_get_contents().
            $response = $this->httpClient->get($userinfoEndpoint, [
                'Authorization' => 'Bearer ' . $accessToken,
                'Accept' => 'application/json',
            ]);
            if ($response === null) {
                return new AuthResult(
                    success: false,
                    error: 'userinfo_request_failed',
                );
            }

            $content = (string) $response->getBody();
            $userinfo = json_decode($content, true);
            if (!is_array($userinfo)) {
                return new AuthResult(
                    success: false,
                    error: 'invalid_userinfo_response',
                );
            }

            $sub = $userinfo['sub'] ?? null;
            if ($sub === null || !is_string($sub)) {
                return new AuthResult(
                    success: false,
                    error: 'missing_sub_in_userinfo',
                );
            }

            $externalId = 'oidc.' . $sub;

            /** @var array<string, mixed> $userinfo */
            $attributes = [
                'email' => $userinfo['email'] ?? null,
                'name' => $userinfo['name'] ?? null,
                'avatarUrl' => $userinfo['picture'] ?? null,
                'provider' => 'oidc',
            ];

            return new AuthResult(
                success: true,
                externalId: $externalId,
                attributes: $attributes,
            );
        } catch (OidcValidationException $e) {
            // S-server-auth-05 (finding phlix-server-auth-047): validation prose
            // (issuer/claims/expected-vs-actual) is server-side detail — the
            // full message goes to the AUTH log, only the stable snake token
            // rides the wire/audit (and the OIDC callback's ?error= redirect).
            LoggerFactory::get(LogChannels::AUTH)->error(
                'OIDC token validation failed',
                ['exception' => get_class($e), 'message' => $e->getMessage()]
            );
            return new AuthResult(
                success: false,
                error: 'token_validation_failed',
            );
        } catch (RuntimeException $e) {
            // S-server-auth-05: transport errors embed endpoints and provider
            // prose — log the full detail, emit the stable availability token.
            LoggerFactory::get(LogChannels::AUTH)->error(
                'OIDC provider authentication failed',
                ['exception' => get_class($e), 'message' => $e->getMessage()]
            );
            return new AuthResult(
                success: false,
                error: 'oidc_unavailable',
            );
        }
    }

    /**
     * Exchange an authorization code for tokens.
     *
     * @param string $code
     * @param string $redirectUri
     * @param string $codeVerifier RFC 7636 PKCE verifier — sent when the
     *     authorize step issued a `code_challenge`. Empty string disables
     *     the PKCE parameter (kept for backwards compatibility with
     *     providers that do not support PKCE).
     * @return array<string, mixed>
     * @throws RuntimeException
     */
    private function exchangeCode(string $code, string $redirectUri, string $codeVerifier = ''): array
    {
        $tokenEndpoint = $this->discovery->tokenEndpoint();

        $postParams = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $redirectUri,
            'client_id' => $this->clientId,
            'client_secret' => $this->clientSecret,
        ];
        if ($codeVerifier !== '') {
            $postParams['code_verifier'] = $codeVerifier;
        }
        $postData = http_build_query($postParams);

        // Non-blocking token exchange — yields to the event loop instead of
        // stalling the worker with file_get_contents(). TLS verification is
        // enforced inside OidcHttpClient.
        $httpResponse = $this->httpClient->post($tokenEndpoint, $postData, [
            'Content-Type' => 'application/x-www-form-urlencoded',
            'Accept' => 'application/json',
        ]);
        if ($httpResponse === null) {
            throw new RuntimeException('Failed to connect to token endpoint: ' . $tokenEndpoint);
        }

        $content = (string) $httpResponse->getBody();
        $response = json_decode($content, true);
        if (!is_array($response)) {
            throw new RuntimeException('Invalid token response');
        }

        if (isset($response['error'])) {
            $error = is_string($response['error']) ? $response['error'] : 'unknown_error';
            $errorDesc = is_string($response['error_description'] ?? null) ? $response['error_description'] : '';
            throw new RuntimeException("Token endpoint error: {$error} - {$errorDesc}");
        }

        /** @var array<string, mixed> */
        return $response;
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function getUserInfo(string $externalId): ?UserInfo
    {
        if (!str_starts_with($externalId, 'oidc.')) {
            return null;
        }

        return null;
    }

    /**
     * {@inheritdoc}
     */
    #[\Override]
    public function linkAccount(string $localUserId, array $externalIds): void
    {
    }

    /**
     * Get the discovery document.
     *
     * @return DiscoveryDocument
     */
    public function getDiscovery(): DiscoveryDocument
    {
        return $this->discovery;
    }

    /**
     * Get the client ID.
     *
     * @return string
     */
    public function getClientId(): string
    {
        return $this->clientId;
    }

    /**
     * Create an ID token validator.
     *
     * @return IdTokenValidator
     */
    private function createValidator(): IdTokenValidator
    {
        $jwks = $this->getJwks();

        return new IdTokenValidator($this->discovery, $jwks, $this->httpClient);
    }

    /**
     * Get or fetch the JWKS.
     *
     * @return JWKSet
     */
    private function getJwks(): JWKSet
    {
        if ($this->jwkSet === null) {
            $this->jwkSet = IdTokenValidator::fetchJwks($this->discovery, $this->httpClient);
        }
        return $this->jwkSet;
    }

    /**
     * Build the authorization URL.
     *
     * @param string $redirectUri
     * @param string|null $state CSRF protection state token
     * @param string|null $nonce ID-token replay protection nonce
     * @param string|null $codeChallenge RFC 7636 S256 challenge. When
     *     supplied the URL includes `code_challenge` and
     *     `code_challenge_method=S256` to enforce PKCE.
     * @return string
     */
    public function buildAuthorizationUrl(
        string $redirectUri,
        ?string $state = null,
        ?string $nonce = null,
        ?string $codeChallenge = null,
    ): string {
        $authEndpoint = $this->discovery->authorizationEndpoint();
        $nonceValue = $nonce ?? Token::state();

        $paramArray = [
            'client_id' => $this->clientId,
            'redirect_uri' => $redirectUri,
            'response_type' => 'code',
            'scope' => $this->scopes,
            'state' => $state,
            'nonce' => $nonceValue,
        ];
        if ($codeChallenge !== null && $codeChallenge !== '') {
            $paramArray['code_challenge'] = $codeChallenge;
            $paramArray['code_challenge_method'] = 'S256';
        }
        $params = http_build_query($paramArray);

        return $authEndpoint . '?' . $params;
    }

    /**
     * Generate a cryptographically-random RFC 7636 PKCE `code_verifier`.
     *
     * Delegates to the shared {@see Pkce} helper (extracted in S48 so the
     * OAuth2 base + GitHub reuse the same, already-tested implementation). The
     * public signature is preserved for existing callers (OidcCallbackController,
     * OidcPkceTest).
     */
    public static function generateCodeVerifier(): string
    {
        return Pkce::generateCodeVerifier();
    }

    /**
     * Compute the RFC 7636 S256 `code_challenge` for a verifier.
     *
     * Delegates to the shared {@see Pkce} helper.
     */
    public static function computeCodeChallenge(string $codeVerifier): string
    {
        return Pkce::computeCodeChallenge($codeVerifier);
    }
}
