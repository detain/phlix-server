<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Oidc;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Plugins\Oidc\DiscoveryDocument;
use Phlix\Plugins\Oidc\IdTokenValidator;
use Phlix\Plugins\Oidc\OidcHttpClient;
use Phlix\Plugins\Oidc\OidcProvider;
use Phlix\Shared\Auth\ProviderInterface;
use Jose\Component\Core\AlgorithmManager;
use Jose\Component\KeyManagement\JWKFactory;
use Jose\Component\Signature\Algorithm\RS256;
use Jose\Component\Signature\JWSBuilder;
use Jose\Component\Signature\Serializer\CompactSerializer as JwsCompactSerializer;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Workerman\Http\Response as WorkermanResponse;

final class OidcProviderTest extends TestCase
{
    private string $cacheDir;
    /** @var list<string> temp logger dirs created by the S-server-auth-05 pins */
    private array $capturedLoggerDirs = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->cacheDir = sys_get_temp_dir() . '/phlix_oidc_provider_test_' . uniqid();
        mkdir($this->cacheDir, 0755, true);
        DiscoveryDocument::clearMemoryCache();
    }

    #[\Override]
    protected function tearDown(): void
    {
        parent::tearDown();
        if (is_dir($this->cacheDir)) {
            $files = glob($this->cacheDir . '/*') ?: [];
            foreach ($files as $file) {
                unlink($file);
            }
            rmdir($this->cacheDir);
        }
        DiscoveryDocument::clearMemoryCache();
        // S-server-auth-05 pins: release captured-logger state + the static
        // JWKS cache so nothing leaks into sibling tests in the battery.
        IdTokenValidator::clearJwksCache();
        foreach ($this->capturedLoggerDirs as $dir) {
            foreach (glob($dir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
        $this->capturedLoggerDirs = [];
        LoggerFactory::reset();
        // PHPUnit 12.5.50 captures error_log per test: leave the factory
        // configured (repo handlers) instead of bare, so a later resolve in
        // this child never fires the once-014 belt notice as test output.
        \Phlix\Common\Logger\LoggerFactory::init(dirname(__DIR__, 4) . '/config/logger.php');
    }

    public function test_implements_provider_interface(): void
    {
        $discovery = new DiscoveryDocument('https://example.com', $this->cacheDir);
        $provider = new OidcProvider($discovery, 'client-id', 'client-secret');

        $this->assertInstanceOf(ProviderInterface::class, $provider);
    }

    public function test_name_returns_oidc(): void
    {
        $discovery = new DiscoveryDocument('https://example.com', $this->cacheDir);
        $provider = new OidcProvider($discovery, 'client-id', 'client-secret');

        $this->assertSame('oidc', $provider->name());
    }

    public function test_supports_authentication_with_code(): void
    {
        $discovery = new DiscoveryDocument('https://example.com', $this->cacheDir);
        $provider = new OidcProvider($discovery, 'client-id', 'client-secret');

        $this->assertTrue($provider->supportsAuthentication(['code' => 'abc123']));
        $this->assertTrue($provider->supportsAuthentication(['code' => 'xyz', 'redirect_uri' => 'http://example.com']));
    }

    public function test_supports_authentication_with_access_token(): void
    {
        $discovery = new DiscoveryDocument('https://example.com', $this->cacheDir);
        $provider = new OidcProvider($discovery, 'client-id', 'client-secret');

        $this->assertTrue($provider->supportsAuthentication(['access_token' => 'abc123']));
    }

    public function test_does_not_support_authentication_without_credentials(): void
    {
        $discovery = new DiscoveryDocument('https://example.com', $this->cacheDir);
        $provider = new OidcProvider($discovery, 'client-id', 'client-secret');

        $this->assertFalse($provider->supportsAuthentication([]));
        $this->assertFalse($provider->supportsAuthentication(['other' => 'value']));
    }

    public function test_authenticate_with_invalid_code_throws(): void
    {
        $discovery = new DiscoveryDocument('https://invalid.example.com', $this->cacheDir);
        $provider = new OidcProvider($discovery, 'client-id', 'client-secret');

        $result = $provider->authenticate([
            'code' => 'invalid-code',
            'redirect_uri' => 'http://localhost/callback',
        ]);

        $this->assertFalse($result->isSuccess());
        $this->assertNotNull($result->error);
    }

    public function test_authenticate_with_empty_credentials_returns_failure(): void
    {
        $discovery = new DiscoveryDocument('https://example.com', $this->cacheDir);
        $provider = new OidcProvider($discovery, 'client-id', 'client-secret');

        $result = $provider->authenticate([]);

        $this->assertFalse($result->isSuccess());
        $this->assertSame('no_supported_credentials', $result->error);
    }

    public function test_get_user_info_returns_null(): void
    {
        $discovery = new DiscoveryDocument('https://example.com', $this->cacheDir);
        $provider = new OidcProvider($discovery, 'client-id', 'client-secret');

        $this->assertNull($provider->getUserInfo('oidc.user123'));
        $this->assertNull($provider->getUserInfo('invalid-prefix.user123'));
    }

    public function test_link_account_does_nothing(): void
    {
        $discovery = new DiscoveryDocument('https://example.com', $this->cacheDir);
        $provider = new OidcProvider($discovery, 'client-id', 'client-secret');

        $provider->linkAccount('local-user-id', ['oidc' => 'external-id']);
        // linkAccount is a no-op; the provider stays intact and configured.
        $this->assertSame('client-id', $provider->getClientId());
    }

    public function test_get_discovery(): void
    {
        $discovery = new DiscoveryDocument('https://example.com', $this->cacheDir);
        $provider = new OidcProvider($discovery, 'client-id', 'client-secret');

        $this->assertSame($discovery, $provider->getDiscovery());
    }

    public function test_get_client_id(): void
    {
        $discovery = new DiscoveryDocument('https://example.com', $this->cacheDir);
        $provider = new OidcProvider($discovery, 'my-client-id', 'client-secret');

        $this->assertSame('my-client-id', $provider->getClientId());
    }

    public function test_build_authorization_url(): void
    {
        $cachedData = [
            'issuer' => 'https://example.com',
            'authorization_endpoint' => 'https://example.com/authorize',
            'token_endpoint' => 'https://example.com/token',
            'jwks_uri' => 'https://example.com/jwks',
            '_cached_at' => time(),
        ];
        $cacheFile = $this->cacheDir . '/discovery_' . md5('https://example.com') . '.json';
        file_put_contents($cacheFile, json_encode($cachedData));

        $discovery = new DiscoveryDocument('https://example.com', $this->cacheDir);
        $provider = new OidcProvider($discovery, 'client-id', 'client-secret', 'openid profile email');

        $url = $provider->buildAuthorizationUrl('http://localhost/callback');

        $this->assertStringContainsString('https://example.com/authorize', $url);
        $this->assertStringContainsString('client_id=client-id', $url);
        $this->assertStringContainsString('redirect_uri=http%3A%2F%2Flocalhost%2Fcallback', $url);
        $this->assertStringContainsString('response_type=code', $url);
        $this->assertStringContainsString('scope=openid+profile+email', $url);
        $this->assertStringContainsString('nonce=', $url);
    }

    public function test_build_authorization_url_with_custom_state_and_nonce(): void
    {
        $cachedData = [
            'issuer' => 'https://example.com',
            'authorization_endpoint' => 'https://example.com/authorize',
            'token_endpoint' => 'https://example.com/token',
            'jwks_uri' => 'https://example.com/jwks',
            '_cached_at' => time(),
        ];
        $cacheFile = $this->cacheDir . '/discovery_' . md5('https://example.com') . '.json';
        file_put_contents($cacheFile, json_encode($cachedData));

        $discovery = new DiscoveryDocument('https://example.com', $this->cacheDir);
        $provider = new OidcProvider($discovery, 'client-id', 'client-secret');

        $url = $provider->buildAuthorizationUrl(
            'http://localhost/callback',
            'custom-state-value',
            'custom-nonce-value'
        );

        $this->assertStringContainsString('state=custom-state-value', $url);
        $this->assertStringContainsString('nonce=custom-nonce-value', $url);
    }

    public function test_auth_result_failure_with_no_supported_credentials(): void
    {
        $discovery = new DiscoveryDocument('https://example.com', $this->cacheDir);
        $provider = new OidcProvider($discovery, 'client-id', 'client-secret');

        $result = $provider->authenticate(['unsupported' => 'credential']);

        $this->assertFalse($result->isSuccess());
        $this->assertSame('no_supported_credentials', $result->error);
    }

    public function test_authenticate_unknown_provider_returns_false(): void
    {
        $discovery = new DiscoveryDocument('https://unknown.example.com', $this->cacheDir);
        $provider = new OidcProvider($discovery, 'client-id', 'client-secret');

        $result = $provider->authenticate(['unknown' => 'credentials']);

        $this->assertFalse($result->isSuccess());
        $this->assertNotNull($result->error);
    }

    /**
     * S-server-auth-05 pins (finding phlix-server-auth-047): provider failures
     * whose exception carries sensitive detail must return the STABLE snake
     * token (no appended prose) and log the full message to the AUTH channel.
     * Uses the estate captured-logger seam (PluginUpdateServiceTest idiom) and
     * the createMock(OidcHttpClient) double from the S44 async-path tests.
     */
    public function test_validation_failure_returns_stable_token_and_logs_full_detail(): void
    {
        $providerUrl = 'https://tokfail.s05.test';
        $this->seedS05Discovery($providerUrl, [
            'issuer' => $providerUrl,
            'token_endpoint' => $providerUrl . '/token',
            'jwks_uri' => $providerUrl . '/keys',
        ]);
        $discovery = new DiscoveryDocument($providerUrl, $this->cacheDir);

        $logPath = $this->captureAuthLog();

        $jwksJson = json_encode([
            'keys' => [['kty' => 'oct', 'k' => 'c2VjcmV0LWtleS1tYXRlcmlhbA']],
        ], JSON_THROW_ON_ERROR);
        // Structurally-valid compact JWS with the 'none' alg: passes the
        // serializer, is rejected by the protected-header/algorithm check, and
        // raises OidcValidationException('Token header rejected: ...') — the
        // prose that once rode the wire.
        $b64 = static fn (string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
        $jws = $b64(json_encode(['alg' => 'none', 'typ' => 'JWT'], JSON_THROW_ON_ERROR))
            . '.' . $b64(json_encode(['sub' => 'x'], JSON_THROW_ON_ERROR))
            . '.' . $b64('sig-bytes');
        $client = $this->createMock(OidcHttpClient::class);
        $client->method('post')->willReturn($this->s05Response(
            json_encode(['id_token' => $jws, 'access_token' => 'at'], JSON_THROW_ON_ERROR)
        ));
        $client->method('get')->willReturn($this->s05Response($jwksJson));

        $provider = new OidcProvider($discovery, 'client-id', 'client-secret', 'openid profile email', $client);
        $result = $provider->authenticate(['code' => 'c', 'redirect_uri' => 'https://app.test/cb']);

        $this->assertFalse($result->isSuccess());
        $this->assertSame('token_validation_failed', $result->error);

        $log = (string) file_get_contents($logPath);
        $this->assertStringContainsString('OIDC token validation failed', $log);
        $this->assertStringContainsString('OidcValidationException', $log);
        // The normalized context carries the exception message key — proof the
        // full validation detail (not just the class name) reached the log.
        $this->assertMatchesRegularExpression('/"message":"[^"]+/', $log);
    }

    public function test_transport_failure_returns_stable_token_and_logs_full_detail(): void
    {
        $providerUrl = 'https://downfail.s05.test';
        $this->seedS05Discovery($providerUrl, [
            'issuer' => $providerUrl,
            'token_endpoint' => $providerUrl . '/token',
            'jwks_uri' => $providerUrl . '/keys',
        ]);
        $discovery = new DiscoveryDocument($providerUrl, $this->cacheDir);

        $marker = 'connect refused to idp.corp.internal:8443 SEC-DETAIL-9';
        $logPath = $this->captureAuthLog();

        $client = $this->createMock(OidcHttpClient::class);
        $client->method('post')->willThrowException(new RuntimeException($marker));

        $provider = new OidcProvider($discovery, 'client-id', 'client-secret', 'openid profile email', $client);
        $result = $provider->authenticate(['code' => 'c', 'redirect_uri' => 'https://app.test/cb']);

        $this->assertFalse($result->isSuccess());
        $this->assertSame('oidc_unavailable', $result->error);
        $this->assertStringNotContainsString('SEC-DETAIL-9', (string) $result->error);

        $log = (string) file_get_contents($logPath);
        $this->assertStringContainsString('OIDC provider authentication failed', $log);
        $this->assertStringContainsString($marker, $log);
    }

    /**
     * S-server-auth-14 (finding phlix-server-auth-027) fetch-guard pins: a
     * transport-unsafe provider URL must be refused BEFORE any socket opens
     * (the save gate can be bypassed by legacy-imported or directly-seeded
     * values), and the refusal rides the S-server-auth-05 stable rail —
     * 'oidc_unavailable' on the wire, the full reason only in the AUTH log.
     */
    #[DataProvider('transportUnsafeProviderUrlCases')]
    public function test_insecure_provider_url_is_refused_at_fetch_before_network(string $providerUrl): void
    {
        $discovery = new DiscoveryDocument($providerUrl, $this->cacheDir);
        $logPath = $this->captureAuthLog();

        $client = $this->createMock(OidcHttpClient::class);
        $client->expects(self::never())->method('post');
        $client->expects(self::never())->method('get');

        $provider = new OidcProvider($discovery, 'client-id', 'client-secret', 'openid profile email', $client);
        $result = $provider->authenticate(['code' => 'c', 'redirect_uri' => 'https://app.test/cb']);

        $this->assertFalse($result->isSuccess());
        $this->assertSame('oidc_unavailable', $result->error);

        $log = (string) file_get_contents($logPath);
        $this->assertStringContainsString('OIDC discovery fetch refused', $log);
        $this->assertStringContainsString('OIDC provider authentication failed', $log);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function transportUnsafeProviderUrlCases(): array
    {
        return [
            'plain http' => ['http://insecure.auth14.test'],
            'credentials-bearing https' => ['https://user:pass@auth14.test'],
            'localhost prefix lookalike' => ['http://localhostevil.auth14.test'],
            'unconfigured blank' => [''],
        ];
    }

    /**
     * S-server-auth-14 (finding phlix-server-auth-028): the email attribute
     * flows when email_verified is absent (tolerated — many IdPs omit it) or
     * strictly true, and is blanked only on an EXPLICIT non-true assertion.
     * Full RS256 success path: seeded discovery, mocked token exchange and
     * JWKS — nothing touches real DNS.
     */
    #[DataProvider('emailVerifiedPolicyCases')]
    public function test_email_attribute_follows_email_verified_claim(
        bool|string $emailVerifiedClaim,
        ?string $expectedEmail
    ): void {
        $providerUrl = 'https://auth14.example.com';
        $this->seedS05Discovery($providerUrl, [
            'issuer' => $providerUrl,
            'token_endpoint' => $providerUrl . '/token',
            'jwks_uri' => $providerUrl . '/keys',
        ]);
        $discovery = new DiscoveryDocument($providerUrl, $this->cacheDir);

        $claims = [
            'iss' => $providerUrl,
            'aud' => 'client-id',
            'sub' => 'auth14-user',
            'exp' => time() + 3600,
            'iat' => time(),
            'email' => 'user@example.com',
            'name' => 'Auth Fourteen',
        ];
        if ($emailVerifiedClaim !== 'absent') {
            $claims['email_verified'] = $emailVerifiedClaim;
        }

        $key = JWKFactory::createRSAKey(2048, ['alg' => 'RS256', 'use' => 'sig', 'kid' => 'auth14-kid']);
        $jws = (new JWSBuilder(new AlgorithmManager([new RS256()])))
            ->create()
            ->withPayload(json_encode($claims, JSON_THROW_ON_ERROR))
            ->addSignature($key, ['alg' => 'RS256', 'kid' => 'auth14-kid'])
            ->build();
        $idToken = (new JwsCompactSerializer())->serialize($jws, 0);

        $jwksJson = json_encode(['keys' => [$key->toPublic()->jsonSerialize()]], JSON_THROW_ON_ERROR);
        $client = $this->createMock(OidcHttpClient::class);
        $client->method('post')->willReturn($this->s05Response(json_encode([
            'id_token' => $idToken,
            'access_token' => 'at',
            'token_type' => 'Bearer',
        ], JSON_THROW_ON_ERROR)));
        $client->method('get')->willReturn($this->s05Response($jwksJson));

        $provider = new OidcProvider($discovery, 'client-id', 'client-secret', 'openid profile email', $client);
        $result = $provider->authenticate(['code' => 'c', 'redirect_uri' => 'https://app.test/cb']);

        $this->assertTrue($result->isSuccess());
        $this->assertSame('oidc.auth14-user', $result->externalId);
        $this->assertSame($expectedEmail, $result->attributes['email']);
    }

    /**
     * @return array<string, array{bool|string, string|null}>
     */
    public static function emailVerifiedPolicyCases(): array
    {
        return [
            'absent claim tolerated' => ['absent', 'user@example.com'],
            'explicit true flows' => [true, 'user@example.com'],
            'explicit false blanks' => [false, null],
            'non-strict truthy assertion blanks' => ['true', null],
        ];
    }

    /**
     * Estate captured-logger seam: temp AUTH-channel stream handler so the pin
     * asserts exactly what the logger received (PluginUpdateServiceTest idiom).
     */
    private function captureAuthLog(): string
    {
        LoggerFactory::reset();
        // PHPUnit 12.5.50 captures error_log per test: leave the factory
        // configured (repo handlers) instead of bare, so a later resolve in
        // this child never fires the once-014 belt notice as test output.
        \Phlix\Common\Logger\LoggerFactory::init(dirname(__DIR__, 4) . '/config/logger.php');
        $dir = sys_get_temp_dir() . '/phlix_s05_oidc_log_' . uniqid('', true);
        mkdir($dir, 0700, true);
        $this->capturedLoggerDirs[] = $dir;
        $logPath = $dir . '/app.log';
        file_put_contents(
            $dir . '/logger.php',
            "<?php\nreturn [\n"
            . "    'default' => 'file',\n"
            . "    'handlers' => [\n"
            . "        'file' => [\n"
            . "            'type' => 'stream',\n"
            . "            'path' => " . var_export($logPath, true) . ",\n"
            . "            'level' => 'debug',\n"
            . "        ],\n"
            . "    ],\n"
            . "];\n"
        );
        LoggerFactory::init($dir . '/logger.php');

        return $logPath;
    }

    /** Seed a discovery cache file so no test touches real DNS. */
    private function seedS05Discovery(string $providerUrl, array $document): void
    {
        $document['_cached_at'] = time();
        $cacheFile = $this->cacheDir . '/discovery_' . md5(rtrim($providerUrl, '/')) . '.json';
        file_put_contents($cacheFile, json_encode($document, JSON_THROW_ON_ERROR));
    }

    private function s05Response(string $body): ResponseInterface
    {
        return new WorkermanResponse(200, [], $body);
    }
}
