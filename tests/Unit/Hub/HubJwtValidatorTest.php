<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Hub;

use PHPUnit\Framework\TestCase;
use Phlix\Hub\HubJwtValidator;
use Phlix\Hub\HubUserClaims;
use Phlix\Hub\HttpClientFactoryInterface;
use Phlix\Hub\HttpClientInterface;
use Phlix\Hub\HttpResponse;
use Phlix\Hub\JwksCache;
use Psr\Log\NullLogger;

class HubJwtValidatorTest extends TestCase
{
    /** @var non-empty-string */
    private string $privateKey;
    private string $publicKey;
    private string $kid;

    protected function setUp(): void
    {
        $keyPair = sodium_crypto_sign_keypair();
        $privateKey = substr($keyPair, 0, 64);
        if ($privateKey === '') {
            self::fail('Failed to derive Ed25519 private key');
        }
        $this->privateKey = $privateKey;
        $this->publicKey = substr($keyPair, 64);
        $this->kid = 'test-key-id-123';
    }

    private function base64UrlEncode(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function createJwt(array $payload, int $exp = null): string
    {
        $header = [
            'alg' => 'EdDSA',
            'typ' => 'JWT',
            'kid' => $this->kid,
        ];

        if ($exp !== null) {
            $payload['exp'] = $exp;
        }

        $headerEncoded = $this->base64UrlEncode(json_encode($header, JSON_THROW_ON_ERROR));
        $payloadEncoded = $this->base64UrlEncode(json_encode($payload, JSON_THROW_ON_ERROR));
        $signedMessage = $headerEncoded . '.' . $payloadEncoded;

        $signature = sodium_crypto_sign_detached($signedMessage, $this->privateKey);
        $signatureEncoded = $this->base64UrlEncode($signature);

        return $signedMessage . '.' . $signatureEncoded;
    }

    /**
     * @param array<int, array<string, mixed>> $additionalKeys
     */
    private function createJwksResponse(array $additionalKeys = []): HttpResponse
    {
        $keys = [[
            'kty' => 'OKP',
            'crv' => 'Ed25519',
            'kid' => $this->kid,
            'x' => $this->base64UrlEncode($this->publicKey),
        ]];

        foreach ($additionalKeys as $key) {
            $keys[] = $key;
        }

        return new HttpResponse(200, [], ['keys' => $keys]);
    }

    private function createValidator(
        HttpClientInterface $httpClient,
        string $serverId = 'test-server',
        ?JwksCache $cache = null,
        int $fetchCooldown = 0,
    ): HubJwtValidator {
        $factory = $this->createMock(HttpClientFactoryInterface::class);
        $factory->method('create')->willReturn($httpClient);

        return new HubJwtValidator(
            'https://hub.example.com/.well-known/jwks.json',
            $factory,
            new NullLogger(),
            $serverId,
            $cache ?? new JwksCache(900),
            900,
            $fetchCooldown,
        );
    }

    /**
     * @param array{iss: string, aud: string, sub: string, hub_user_id: string, server_id: string} $baseClaims
     */
    private function validClaims(array $baseClaims): array
    {
        return $baseClaims + ['exp' => time() + 3600];
    }

    public function testValidJwtReturnsClaims(): void
    {
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('get')->willReturn($this->createJwksResponse());

        $validator = $this->createValidator($httpClient);
        $jwt = $this->createJwt([
            'iss' => 'phlix-hub',
            'aud' => 'phlix-server',
            'sub' => 'hub-user-123',
            'hub_user_id' => 'hub-user-123',
            'server_id' => 'test-server',
        ], time() + 3600);

        $claims = $validator->validate($jwt);

        $this->assertInstanceOf(HubUserClaims::class, $claims);
        $this->assertEquals('hub-user-123', $claims->userId);
        $this->assertEquals('test-server', $claims->serverId);
        $this->assertEquals('phlix-hub', $claims->issuer);
    }

    public function testExpiredJwtReturnsNull(): void
    {
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('get')->willReturn($this->createJwksResponse());

        $validator = $this->createValidator($httpClient);
        $jwt = $this->createJwt([
            'iss' => 'phlix-hub',
            'aud' => 'phlix-server',
            'sub' => 'hub-user-123',
            'hub_user_id' => 'hub-user-123',
            'server_id' => 'test-server',
            'exp' => time() - 3600,
        ]);

        $claims = $validator->validate($jwt);

        $this->assertNull($claims);
    }

    public function testWrongIssuerReturnsNull(): void
    {
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('get')->willReturn($this->createJwksResponse());

        $validator = $this->createValidator($httpClient);
        $jwt = $this->createJwt([
            'iss' => 'wrong-issuer',
            'aud' => 'phlix-server',
            'sub' => 'hub-user-123',
            'hub_user_id' => 'hub-user-123',
            'server_id' => 'test-server',
            'exp' => time() + 3600,
        ]);

        $claims = $validator->validate($jwt);

        $this->assertNull($claims);
    }

    public function testWrongAudienceReturnsNull(): void
    {
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('get')->willReturn($this->createJwksResponse());

        $validator = $this->createValidator($httpClient);
        $jwt = $this->createJwt([
            'iss' => 'phlix-hub',
            'aud' => 'wrong-audience',
            'sub' => 'hub-user-123',
            'hub_user_id' => 'hub-user-123',
            'server_id' => 'test-server',
            'exp' => time() + 3600,
        ]);

        $claims = $validator->validate($jwt);

        $this->assertNull($claims);
    }

    public function testWrongServerIdReturnsNull(): void
    {
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('get')->willReturn($this->createJwksResponse());

        $validator = $this->createValidator($httpClient, 'my-server');
        $jwt = $this->createJwt([
            'iss' => 'phlix-hub',
            'aud' => 'phlix-server',
            'sub' => 'hub-user-123',
            'hub_user_id' => 'hub-user-123',
            'server_id' => 'different-server',
            'exp' => time() + 3600,
        ]);

        $claims = $validator->validate($jwt);

        $this->assertNull($claims);
    }

    public function testInvalidSignatureReturnsNull(): void
    {
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('get')->willReturn($this->createJwksResponse());

        $validator = $this->createValidator($httpClient);

        $keyPair2 = sodium_crypto_sign_keypair();
        $privateKey2 = substr($keyPair2, 0, 64);
        $publicKey2 = substr($keyPair2, 64);

        $header = ['alg' => 'EdDSA', 'typ' => 'JWT', 'kid' => $this->kid];
        $payload = [
            'iss' => 'phlix-hub',
            'aud' => 'phlix-server',
            'sub' => 'hub-user-123',
            'hub_user_id' => 'hub-user-123',
            'server_id' => 'test-server',
            'exp' => time() + 3600,
        ];

        $headerEncoded = $this->base64UrlEncode(json_encode($header, JSON_THROW_ON_ERROR));
        $payloadEncoded = $this->base64UrlEncode(json_encode($payload, JSON_THROW_ON_ERROR));
        $signedMessage = $headerEncoded . '.' . $payloadEncoded;

        $signature = sodium_crypto_sign_detached($signedMessage, $privateKey2);
        $signatureEncoded = $this->base64UrlEncode($signature);
        $jwt = $signedMessage . '.' . $signatureEncoded;

        $claims = $validator->validate($jwt);

        $this->assertNull($claims);
    }

    public function testUnknownKidFetchesJwksOnceAndValidates(): void
    {
        $callCount = 0;
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('get')->willReturnCallback(function ($path) use (&$callCount) {
            $callCount++;
            return $this->createJwksResponse();
        });

        // Cooldown 0 = rate-limiting off (this test pins the fetch itself).
        $validator = $this->createValidator($httpClient, 'test-server', null, 0);
        $jwt = $this->createJwt($this->validClaims([
            'iss' => 'phlix-hub',
            'aud' => 'phlix-server',
            'sub' => 'hub-user-123',
            'hub_user_id' => 'hub-user-123',
            'server_id' => 'test-server',
        ]));

        $claims = $validator->validate($jwt);

        $this->assertInstanceOf(HubUserClaims::class, $claims);
        // M4: a single fetch returns the ENTIRE key set, so the old
        // invalidate-and-refetch second round-trip per request is gone.
        $this->assertEquals(1, $callCount);
    }

    public function testUnknownKidFloodIsRateLimitedByCooldown(): void
    {
        $callCount = 0;
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('get')->willReturnCallback(function ($path) use (&$callCount) {
            $callCount++;
            return new HttpResponse(200, [], ['keys' => []]);
        });

        $validator = $this->createValidator($httpClient, 'test-server', null, 3600);
        // kid is signed by our key but the hub's (empty) key set never holds
        // it: every request is an unknown-kid miss. Five forged-style requests
        // must trigger exactly ONE refetch, not two per request.
        $jwt = $this->createJwt($this->validClaims([
            'iss' => 'phlix-hub',
            'aud' => 'phlix-server',
            'sub' => 'hub-user-123',
            'hub_user_id' => 'hub-user-123',
            'server_id' => 'test-server',
        ]));

        for ($i = 0; $i < 5; $i++) {
            $this->assertNull($validator->validate($jwt));
        }

        $this->assertEquals(1, $callCount);
    }

    public function testCooldownServesStaleKeyForKnownKid(): void
    {
        $callCount = 0;
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('get')->willReturnCallback(function ($path) use (&$callCount) {
            $callCount++;
            return $this->createJwksResponse();
        });

        // TTL 0: every fetched entry is immediately stale, so each validate()
        // is an unknown-kid miss on the FRESH cache but has a stale fallback.
        // The stale ceiling is opened explicitly so the fallback does not
        // depend on a same-second wall-clock tick (default would be ttl*2=0).
        $cache = new JwksCache(0, 900);
        $validator = $this->createValidator($httpClient, 'test-server', $cache, 3600);
        $jwt = $this->createJwt($this->validClaims([
            'iss' => 'phlix-hub',
            'aud' => 'phlix-server',
            'sub' => 'hub-user-123',
            'hub_user_id' => 'hub-user-123',
            'server_id' => 'test-server',
        ]));

        $first = $validator->validate($jwt);
        $second = $validator->validate($jwt);

        // Rotation-already-happened case: stale key still validates…
        $this->assertInstanceOf(HubUserClaims::class, $first);
        $this->assertInstanceOf(HubUserClaims::class, $second);
        // …while the cooldown blocks the second request from refetching.
        $this->assertEquals(1, $callCount);
    }

    public function testJwksFetchFailureReturnsNull(): void
    {
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('get')->willReturn(new HttpResponse(500, [], []));

        $validator = $this->createValidator($httpClient);
        $jwt = $this->createJwt([
            'iss' => 'phlix-hub',
            'aud' => 'phlix-server',
            'sub' => 'hub-user-123',
            'hub_user_id' => 'hub-user-123',
            'server_id' => 'test-server',
            'exp' => time() + 3600,
        ]);

        $claims = $validator->validate($jwt);

        $this->assertNull($claims);
    }

    public function testMissingKidReturnsNull(): void
    {
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('get')->willReturn($this->createJwksResponse());

        $validator = $this->createValidator($httpClient);

        $header = ['alg' => 'EdDSA', 'typ' => 'JWT'];
        $payload = [
            'iss' => 'phlix-hub',
            'aud' => 'phlix-server',
            'sub' => 'hub-user-123',
            'hub_user_id' => 'hub-user-123',
            'server_id' => 'test-server',
            'exp' => time() + 3600,
        ];

        $headerEncoded = $this->base64UrlEncode(json_encode($header, JSON_THROW_ON_ERROR));
        $payloadEncoded = $this->base64UrlEncode(json_encode($payload, JSON_THROW_ON_ERROR));
        $signedMessage = $headerEncoded . '.' . $payloadEncoded;
        $signature = sodium_crypto_sign_detached($signedMessage, $this->privateKey);
        $signatureEncoded = $this->base64UrlEncode($signature);
        $jwt = $signedMessage . '.' . $signatureEncoded;

        $claims = $validator->validate($jwt);

        $this->assertNull($claims);
    }

    /**
     * B-08 kid cross-check (server half of the hub law at
     * phlix-hub src/Hub/EnrollmentJwtService.php:209-211): the header kid is
     * the NAME the key was resolved under, so the resolved key must carry
     * that identity itself. Without the binding, whatever lands in cache
     * slot B — even key A's JWK — happily verifies a token signed under A
     * while the header presents kid B. The first two arms are RED at the
     * unfixed HEAD (signature valid, claims valid — only the identity is
     * wrong); the third is the control arm proving the binding does not
     * tighten honest keys out of acceptance.
     */
    public function testTokenSignedUnderKeyAIsRejectedWhenPresentedWithKidB(): void
    {
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->expects($this->never())->method('get');

        $presentedKid = 'key-b-presented';
        $cache = new JwksCache(900);
        // Cache slot B hands back key A's JWK — the exact shape the hub
        // law exists to make unfalsifiable from the validator side.
        $cache->set($presentedKid, [
            'kty' => 'OKP',
            'crv' => 'Ed25519',
            'kid' => $this->kid,
            'x' => $this->base64UrlEncode($this->publicKey),
        ]);

        $validator = $this->createValidator($httpClient, 'test-server', $cache);

        // Signed under key A (setUp's pair), presenting kid B, everything
        // downstream valid: only the kid identity can reject it.
        $jwt = $this->mintWithHeader(
            ['alg' => 'EdDSA', 'typ' => 'JWT', 'kid' => $presentedKid],
            $this->validClaims([
                'iss' => 'phlix-hub',
                'aud' => 'phlix-server',
                'sub' => 'hub-user-123',
                'hub_user_id' => 'hub-user-123',
                'server_id' => 'test-server',
            ]),
        );

        $this->assertNull(
            $validator->validate($jwt),
            'a token signed under key A must never validate by presenting kid B'
        );
    }

    public function testResolvedKeyWithoutOwnKidIdentityIsRejected(): void
    {
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->expects($this->never())->method('get');

        $cache = new JwksCache(900);
        // Anonymous key: the slot says kid A but the JWK itself carries no
        // identity to cross-check. Fail closed — an unbound key is not the
        // key the header named, it just happens to sit in that slot.
        $cache->set($this->kid, [
            'kty' => 'OKP',
            'crv' => 'Ed25519',
            'x' => $this->base64UrlEncode($this->publicKey),
        ]);

        $validator = $this->createValidator($httpClient, 'test-server', $cache);
        $jwt = $this->createJwt($this->validClaims([
            'iss' => 'phlix-hub',
            'aud' => 'phlix-server',
            'sub' => 'hub-user-123',
            'hub_user_id' => 'hub-user-123',
            'server_id' => 'test-server',
        ]));

        $this->assertNull(
            $validator->validate($jwt),
            'a resolved key that carries no kid of its own cannot be bound to the header'
        );
    }

    public function testKidBoundHonestCacheEntryStillValidates(): void
    {
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->expects($this->never())->method('get');

        $cache = new JwksCache(900);
        $cache->set($this->kid, [
            'kty' => 'OKP',
            'crv' => 'Ed25519',
            'kid' => $this->kid,
            'x' => $this->base64UrlEncode($this->publicKey),
        ]);

        $validator = $this->createValidator($httpClient, 'test-server', $cache);
        $jwt = $this->createJwt($this->validClaims([
            'iss' => 'phlix-hub',
            'aud' => 'phlix-server',
            'sub' => 'hub-user-123',
            'hub_user_id' => 'hub-user-123',
            'server_id' => 'test-server',
        ]));

        $this->assertInstanceOf(HubUserClaims::class, $validator->validate($jwt));
    }

    /**
     * @param array<string, mixed> $header
     * @param array<string, mixed> $payload
     */
    private function mintWithHeader(array $header, array $payload): string
    {
        $headerEncoded = $this->base64UrlEncode(json_encode($header, JSON_THROW_ON_ERROR));
        $payloadEncoded = $this->base64UrlEncode(json_encode($payload, JSON_THROW_ON_ERROR));
        $signedMessage = $headerEncoded . '.' . $payloadEncoded;
        $signature = sodium_crypto_sign_detached($signedMessage, $this->privateKey);

        return $signedMessage . '.' . $this->base64UrlEncode($signature);
    }

    public function testMalformedJwtReturnsNull(): void
    {
        $httpClient = $this->createMock(HttpClientInterface::class);
        $validator = $this->createValidator($httpClient);

        $claims = $validator->validate('not.a.valid.jwt');
        $this->assertNull($claims);

        $claims = $validator->validate('only.two.parts');
        $this->assertNull($claims);

        $claims = $validator->validate('');
        $this->assertNull($claims);
    }

    public function testRefreshJwksInvalidatesAndRefetches(): void
    {
        $callCount = 0;
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('get')->willReturnCallback(function ($path) use (&$callCount) {
            $callCount++;
            return new HttpResponse(200, [], ['keys' => [[
                'kty' => 'OKP',
                'crv' => 'Ed25519',
                'kid' => $this->kid,
                'x' => $this->base64UrlEncode($this->publicKey),
            ]]]);
        });

        $validator = $this->createValidator($httpClient);
        $validator->refreshJwks();

        $this->assertEquals(1, $callCount);
    }

    public function testNonHttpJwksUrlIsNeverFetched(): void
    {
        $factory = $this->createMock(HttpClientFactoryInterface::class);
        $factory->expects($this->never())->method('create');
        $validator = new HubJwtValidator(
            'file:///etc/passwd',
            $factory,
            new NullLogger(),
            'test-server',
            new JwksCache(900),
            900,
            0,
        );

        $jwt = $this->createJwt(['sub' => 'u', 'iss' => 'x'], time() + 600);
        $this->assertNull($validator->validate($jwt));
    }

    /**
     * Drives one refreshJwks() against $jwksUrl and reports both the
     * cleartext-warning count and the HTTP fetch count. A 'cleartext' warning
     * fires on BOTH the default refuse arm and the opt-in warn-only arm —
     * the fetch count is what tells refusal from proceeding.
     *
     * @return array{warnings: int, fetches: int}
     */
    private function cleartextProbe(string $jwksUrl): array
    {
        $records = [];
        $logger = new class ($records) extends \Psr\Log\AbstractLogger {
            /** @param array<int, string> $records */
            public function __construct(
                /** @phpstan-ignore property.onlyWritten */
                private array &$records,
            ) {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                if ($level === 'warning' && str_contains((string) $message, 'cleartext')) {
                    $this->records[] = (string) $message;
                }
            }
        };
        $fetches = 0;
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->method('get')->willReturnCallback(function ($path) use (&$fetches) {
            $fetches++;
            return $this->createJwksResponse();
        });
        $factory = $this->createMock(HttpClientFactoryInterface::class);
        $factory->method('create')->willReturn($httpClient);
        $validator = new HubJwtValidator($jwksUrl, $factory, $logger, 'test-server', new JwksCache(900), 900, 0);
        $validator->refreshJwks();

        return ['warnings' => count($records), 'fetches' => $fetches];
    }

    /**
     * phlix-server-devices-013: cleartext JWKS to a non-loopback host is the
     * trust-anchor swap vector — the key response this server believes the
     * hub is. Default posture is REFUSE WITHOUT FETCHING (mirrors
     * PHLIX_RELAY_REQUIRE_TLS); only an explicit =0 opt-in restores the old
     * warn-and-proceed behavior.
     */
    public function testCleartextNonLoopbackJwksFetchRefusedByDefault(): void
    {
        putenv('PHLIX_HUB_JWKS_REQUIRE_TLS=1');
        try {
            $probe = $this->cleartextProbe('http://hub.example.com/.well-known/jwks.json');
        } finally {
            putenv('PHLIX_HUB_JWKS_REQUIRE_TLS');
        }

        $this->assertSame(0, $probe['fetches']);
        $this->assertSame(1, $probe['warnings']);
    }

    public function testCleartextNonLoopbackJwksFetchProceedsWithEnvOptIn(): void
    {
        putenv('PHLIX_HUB_JWKS_REQUIRE_TLS=0');
        try {
            $probe = $this->cleartextProbe('http://hub.example.com/.well-known/jwks.json');
        } finally {
            putenv('PHLIX_HUB_JWKS_REQUIRE_TLS');
        }

        $this->assertSame(1, $probe['fetches']);
        $this->assertSame(1, $probe['warnings']);
    }

    /**
     * Knob unset (the real default) behaves like =1: refuse. Pinned so an
     * accidental default flip in EnvConfig usage reddens a test.
     */
    public function testCleartextNonLoopbackJwksFetchRefusedWithKnobUnset(): void
    {
        putenv('PHLIX_HUB_JWKS_REQUIRE_TLS');
        $probe = $this->cleartextProbe('http://hub.example.com/.well-known/jwks.json');

        $this->assertSame(0, $probe['fetches']);
        $this->assertSame(1, $probe['warnings']);
    }

    public function testHttpsAndLoopbackJwksFetchDoNotWarn(): void
    {
        $https = $this->cleartextProbe('https://hub.example.com/.well-known/jwks.json');
        $this->assertSame(0, $https['warnings']);
        $this->assertSame(1, $https['fetches']);

        $loopback = $this->cleartextProbe('http://127.0.0.1:9000/.well-known/jwks.json');
        $this->assertSame(0, $loopback['warnings']);
        $this->assertSame(1, $loopback['fetches']);
    }

    /**
     * nbf/iat gates (phlix-server-devices-039). The kid resolves fresh from
     * a pre-seeded honest cache, so no JWKS fetch can happen and every arm
     * tests exactly the claim window (and nothing else) — the mock would
     * shout if resolution ever went to the network.
     */
    private function validatorWithSeededKey(): HubJwtValidator
    {
        $httpClient = $this->createMock(HttpClientInterface::class);
        $httpClient->expects($this->never())->method('get');

        $cache = new JwksCache(900);
        $cache->set($this->kid, [
            'kty' => 'OKP',
            'crv' => 'Ed25519',
            'kid' => $this->kid,
            'x' => $this->base64UrlEncode($this->publicKey),
        ]);

        return $this->createValidator($httpClient, 'test-server', $cache);
    }

    /**
     * @param array<string, int> $timeClaims
     */
    private function honestClaimsPlus(array $timeClaims): array
    {
        return $this->validClaims([
            'iss' => 'phlix-hub',
            'aud' => 'phlix-server',
            'sub' => 'hub-user-123',
            'hub_user_id' => 'hub-user-123',
            'server_id' => 'test-server',
        ] + $timeClaims);
    }

    public function testFutureNbfTokenIsRejected(): void
    {
        $validator = $this->validatorWithSeededKey();
        $jwt = $this->createJwt($this->honestClaimsPlus(['nbf' => time() + 600]));

        $this->assertNull($validator->validate($jwt));
    }

    public function testNbfWithinClockSkewIsAccepted(): void
    {
        $validator = $this->validatorWithSeededKey();
        $jwt = $this->createJwt($this->honestClaimsPlus(['nbf' => time() + 30]));

        $this->assertInstanceOf(HubUserClaims::class, $validator->validate($jwt));
    }

    public function testPastNbfIsAcceptedAsUsual(): void
    {
        $validator = $this->validatorWithSeededKey();
        $jwt = $this->createJwt($this->honestClaimsPlus(['nbf' => time() - 60]));

        $this->assertInstanceOf(HubUserClaims::class, $validator->validate($jwt));
    }

    public function testFutureIatTokenIsRejected(): void
    {
        $validator = $this->validatorWithSeededKey();
        $jwt = $this->createJwt($this->honestClaimsPlus(['iat' => time() + 600]));

        $this->assertNull($validator->validate($jwt));
    }

    /**
     * iat older than the max-age window (+ skew) is rejected even though the
     * token's own exp is still ahead — the replay ceiling devices-039 named.
     */
    public function testPastIatBeyondMaxAgeIsRejected(): void
    {
        $validator = $this->validatorWithSeededKey();
        $jwt = $this->createJwt($this->honestClaimsPlus(['iat' => time() - 90000]));

        $this->assertNull($validator->validate($jwt));
    }

    public function testIatWithinMaxAgeIsAccepted(): void
    {
        $validator = $this->validatorWithSeededKey();
        $jwt = $this->createJwt($this->honestClaimsPlus(['iat' => time() - 7200]));

        $this->assertInstanceOf(HubUserClaims::class, $validator->validate($jwt));
    }

    /**
     * Absent nbf/iat impose NO constraint — the hub's enrollment shape never
     * sets nbf and today's estate fixtures omit both; the whole-file suite
     * run pins this, and this named test guards the law explicitly.
     */
    public function testClaimsWithoutNbfOrIatStillValidate(): void
    {
        $validator = $this->validatorWithSeededKey();
        $jwt = $this->createJwt($this->honestClaimsPlus([]));

        $this->assertInstanceOf(HubUserClaims::class, $validator->validate($jwt));
    }
}
