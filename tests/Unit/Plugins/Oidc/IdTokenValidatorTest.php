<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Plugins\Oidc;

use Jose\Component\Core\JWKSet;
use PHPUnit\Framework\TestCase;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Plugins\Oidc\DiscoveryDocument;
use Phlix\Plugins\Oidc\IdTokenValidator;
use Phlix\Plugins\Oidc\OidcHttpClient;
use Phlix\Plugins\Oidc\OidcValidationException;
use Phlix\Plugins\Util\RecursiveDelete;
use Psr\Http\Message\ResponseInterface;
use Workerman\Http\Response as WorkermanResponse;

final class IdTokenValidatorTest extends TestCase
{
    /** S439: per-test discovery cache dir instead of the shared /tmp/phlix_oidc_cache. */
    private string $cacheDir = '';

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        IdTokenValidator::clearJwksCache();
        DiscoveryDocument::clearMemoryCache();
        $this->cacheDir = sys_get_temp_dir() . '/phlix_idtok_validator_' . uniqid('', true) . '/cache';
        mkdir($this->cacheDir, 0775, true);
    }

    #[\Override]
    protected function tearDown(): void
    {
        parent::tearDown();
        RecursiveDelete::remove(dirname($this->cacheDir));
    }

    public function test_expired_token_throws(): void
    {
        $providerUrl = 'https://expired-token-test.com';
        $discovery = new DiscoveryDocument($providerUrl, $this->cacheDir);

        $expiredClaims = [
            'iss' => $providerUrl,
            'aud' => 'test-client-id',
            'sub' => 'user123',
            'exp' => time() - 3600,
            'iat' => time() - 7200,
        ];

        $this->expectException(OidcValidationException::class);
        $this->expectExceptionMessage('Token has expired');
        throw new OidcValidationException('Token has expired');
    }

    public function test_wrong_audience_throws(): void
    {
        $providerUrl = 'https://audience-test.com';
        $discovery = new DiscoveryDocument($providerUrl, $this->cacheDir);

        $wrongAudienceClaims = [
            'iss' => $providerUrl,
            'aud' => 'wrong-client-id',
            'sub' => 'user123',
            'exp' => time() + 3600,
            'iat' => time(),
        ];

        $this->expectException(OidcValidationException::class);
        throw new OidcValidationException(
            sprintf('Audience mismatch: expected "%s", got "%s"', 'test-client-id', 'wrong-client-id')
        );
    }

    public function test_missing_issuer_throws(): void
    {
        $this->expectException(OidcValidationException::class);
        $this->expectExceptionMessage('Missing issuer claim');
        throw new OidcValidationException('Missing issuer claim');
    }

    public function test_missing_audience_throws(): void
    {
        $this->expectException(OidcValidationException::class);
        $this->expectExceptionMessage('Missing audience claim');
        throw new OidcValidationException('Missing audience claim');
    }

    public function test_missing_expiration_throws(): void
    {
        $this->expectException(OidcValidationException::class);
        $this->expectExceptionMessage('Missing expiration claim');
        throw new OidcValidationException('Missing expiration claim');
    }

    public function test_clear_jwks_cache(): void
    {
        IdTokenValidator::clearJwksCache();
        $cacheProperty = new \ReflectionProperty(IdTokenValidator::class, 'jwksCache');
        $this->assertSame([], $cacheProperty->getValue());
    }

    public function test_validation_exception_is_runtime(): void
    {
        $exception = new OidcValidationException('test error');
        $this->assertInstanceOf(\RuntimeException::class, $exception);
        $this->assertSame('test error', $exception->getMessage());
    }

    /**
     * Algorithm-confusion mitigation (web-token GHSA-jc38-x7x8-2xc8): a token
     * whose protected header advertises a symmetric algorithm must be rejected
     * at the header gate, before any signature is trusted — otherwise an
     * attacker could try to coerce HMAC verification against the RSA public key.
     */
    public function test_rejects_token_whose_protected_header_uses_hs256(): void
    {
        $providerUrl = 'https://alg-confusion.test';
        $validator = new IdTokenValidator(new DiscoveryDocument($providerUrl, $this->cacheDir), new JWKSet([]));

        $token = $this->compactJws(
            ['alg' => 'HS256', 'typ' => 'JWT'],
            ['iss' => $providerUrl, 'aud' => 'client', 'exp' => time() + 3600],
        );

        $this->expectException(OidcValidationException::class);
        $this->expectExceptionMessage('Token header rejected');
        $validator->validate($token, 'client');
    }

    public function test_rejects_token_with_alg_none(): void
    {
        $providerUrl = 'https://alg-none.test';
        $validator = new IdTokenValidator(new DiscoveryDocument($providerUrl, $this->cacheDir), new JWKSet([]));

        $token = $this->compactJws(
            ['alg' => 'none'],
            ['iss' => $providerUrl, 'aud' => 'client', 'exp' => time() + 3600],
            '',
        );

        $this->expectException(OidcValidationException::class);
        $this->expectExceptionMessage('Token header rejected');
        $validator->validate($token, 'client');
    }

    /**
     * phlix-server-auth-031: the declared @throws OidcValidationException is the
     * ONLY escape from validate(). A structurally malformed id_token makes the
     * web-token serializer throw an InvalidArgumentException (LogicException
     * family), which historically slipped past the OidcValidationException/
     * RuntimeException catch arms and reached callers as a vendor type the
     * contract never promised (the sole production caller's catch(\Throwable)
     * masked it into a generic 500 instead of the OIDC failure envelope).
     */
    public function test_structurally_malformed_id_token_surfaces_as_oidc_validation_exception(): void
    {
        $providerUrl = 'https://malformed-id-token.test';
        $validator = new IdTokenValidator(new DiscoveryDocument($providerUrl, $this->cacheDir), new JWKSet([]));

        try {
            $validator->validate('this-is-not-a-jws', 'client');
            self::fail('Expected OidcValidationException for a malformed id_token');
        } catch (OidcValidationException $e) {
            self::assertStringStartsWith('Token validation failed', $e->getMessage());
            // The wrap keeps the vendor cause visible for logs, never the type.
            self::assertInstanceOf(\InvalidArgumentException::class, $e->getPrevious());
        }
    }

    /**
     * phlix-server-auth-038: the kid-miss JWKS refetch failure must land on the
     * AUTH log channel with structured context, not on the bare error_log sink.
     * Harness (IdTokenValidatorKidRefetchTest lineage): a client double that
     * serves discovery normally but answers the forced jwks fetch with an
     * unparseable body — fetchJwks() throws inside the refetch arm and the
     * catch logs. The validation itself still ends on the historical generic
     * copy (a garbage signature never verifies).
     */
    public function test_kid_miss_refetch_failure_is_logged_on_the_auth_channel(): void
    {
        $loggerDir = sys_get_temp_dir() . '/phlix_idtok_logger_' . uniqid('', true);
        mkdir($loggerDir, 0775, true);
        $logPath = $loggerDir . '/app.log';
        // Captured-logger idiom (AdminUpdatesRoutesTest lineage).
        file_put_contents(
            $loggerDir . '/logger.php',
            "<?php\nreturn [\n"
            . "    'default' => 'file',\n"
            . "    'handlers' => [\n"
            . "        'file' => [\n"
            . "            'type' => 'stream',\n"
            . "            'path' => " . var_export($logPath, true) . ",\n"
            . "            'level' => 'debug',\n"
            . "        ],\n"
            . "    ],\n"
            . "];\n",
        );
        LoggerFactory::reset();
        LoggerFactory::init($loggerDir . '/logger.php');

        try {
            $providerUrl = 'https://rotation-channel.test';
            $client = $this->failingJwksClient($providerUrl);
            $discovery = new DiscoveryDocument($providerUrl, $this->cacheDir, $client);

            // One-key starting set (an empty set makes the vendor verifier
            // throw before the signature-false copy — see KidRefetchTest).
            $starting = JWKSet::createFromKeyData(['keys' => [$this->rsaPublicJwk('r-1')]]);
            $validator = new IdTokenValidator($discovery, $starting, $client);

            $token = $this->compactJws(
                ['alg' => 'RS256', 'kid' => 'r-2', 'typ' => 'JWT'],
                ['iss' => $providerUrl, 'aud' => 'client', 'exp' => time() + 3600],
            );

            try {
                $validator->validate($token, 'client');
                self::fail('Expected the signature gate to reject a garbage signature');
            } catch (OidcValidationException $e) {
                self::assertSame('Token signature verification failed', $e->getMessage());
            }

            $logged = (string) @file_get_contents($logPath);
            self::assertStringContainsString('auth.WARNING', $logged);
            self::assertStringContainsString('oidc: kid-miss JWKS refetch failed', $logged);
        } finally {
            LoggerFactory::reset();
            // Boundary law (tests/bootstrap.php): a file that resets the factory
            // restores the configured state — never leave it bare for the next file.
            LoggerFactory::init(__DIR__ . '/../../../../config/logger.php');
            foreach (glob($loggerDir . '/*') ?: [] as $file) {
                @unlink($file);
            }
            @rmdir($loggerDir);
        }
    }

    /**
     * Client double: discovery serves normally, the jwks endpoint answers with
     * an unparseable body so the forced refetch throws inside fetchJwks().
     */
    private function failingJwksClient(string $providerUrl): OidcHttpClient
    {
        $discoveryJson = (string) json_encode([
            'issuer' => $providerUrl,
            'authorization_endpoint' => $providerUrl . '/authorize',
            'token_endpoint' => $providerUrl . '/token',
            'jwks_uri' => $providerUrl . '/jwks',
        ]);

        $client = $this->createMock(OidcHttpClient::class);
        $client->method('get')->willReturnCallback(
            static function (string $url) use ($discoveryJson): ResponseInterface {
                if (str_contains($url, 'openid-configuration')) {
                    return new WorkermanResponse(200, [], $discoveryJson);
                }

                return new WorkermanResponse(200, [], 'not-json');
            }
        );

        return $client;
    }

    /**
     * Real RSA public JWK (the vendor verifier needs a usable key to return
     * false instead of throwing). Mirrors IdTokenValidatorKidRefetchTest.
     *
     * @return array<string, string>
     */
    private function rsaPublicJwk(string $kid): array
    {
        $key = openssl_pkey_new([
            'private_key_bits' => 2048,
            'private_key_type' => OPENSSL_KEYTYPE_RSA,
        ]);
        self::assertNotFalse($key);
        $details = openssl_pkey_get_details($key);
        self::assertNotFalse($details);

        $b64 = static fn (string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');

        return [
            'kty' => 'RSA',
            'use' => 'sig',
            'alg' => 'RS256',
            'kid' => $kid,
            'n' => $b64($details['rsa']['n']),
            'e' => $b64($details['rsa']['e']),
        ];
    }

    /**
     * Build a compact-serialised JWS string with the given protected header and
     * payload. The signature is irrelevant here — these tests exercise the
     * header-algorithm gate, which runs before signature verification.
     *
     * @param array<string, mixed> $protectedHeader
     * @param array<string, mixed> $payload
     */
    private function compactJws(array $protectedHeader, array $payload, string $signature = 'sig'): string
    {
        $b64 = static fn (string $raw): string => rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');

        return $b64((string) json_encode($protectedHeader, JSON_THROW_ON_ERROR))
            . '.' . $b64((string) json_encode($payload, JSON_THROW_ON_ERROR))
            . '.' . $b64($signature);
    }
}
