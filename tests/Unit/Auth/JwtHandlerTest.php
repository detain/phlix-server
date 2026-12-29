<?php

namespace Phlix\Tests\Unit\Auth;

use PHPUnit\Framework\TestCase;
use Phlix\Auth\JwtHandler;
use Phlix\Common\Token;
use Phlix\Shared\Auth\JwtClaims;

class JwtHandlerTest extends TestCase
{
    private JwtHandler $jwtHandler;

    #[\Override]
    protected function setUp(): void
    {
        $this->jwtHandler = new JwtHandler('test-secret-key-12345-32bytes-min!!', 'HS256', 3600, 604800);
    }

    public function testCreateAccessToken(): void
    {
        $token = $this->jwtHandler->createAccessToken('user-123');

        $this->assertNotEmpty($token);
        $this->assertCount(3, explode('.', $token));
    }

    public function testValidateValidToken(): void
    {
        $token = $this->jwtHandler->createAccessToken('user-123');
        $payload = $this->jwtHandler->validateToken($token);

        $this->assertIsArray($payload);
        $this->assertEquals('user-123', $payload['sub']);
        $this->assertEquals('access', $payload['type']);
    }

    public function testValidateInvalidToken(): void
    {
        $payload = $this->jwtHandler->validateToken('invalid.token.here');

        $this->assertNull($payload);
    }

    public function testIsAccessToken(): void
    {
        $accessToken = $this->jwtHandler->createAccessToken('user-123');
        $refreshToken = $this->jwtHandler->createRefreshToken('user-123');

        $this->assertTrue($this->jwtHandler->isAccessToken($accessToken));
        $this->assertFalse($this->jwtHandler->isAccessToken($refreshToken));
    }

    public function testIsRefreshToken(): void
    {
        $accessToken = $this->jwtHandler->createAccessToken('user-123');
        $refreshToken = $this->jwtHandler->createRefreshToken('user-123');

        $this->assertFalse($this->jwtHandler->isRefreshToken($accessToken));
        $this->assertTrue($this->jwtHandler->isRefreshToken($refreshToken));
    }

    public function testGetUserIdFromToken(): void
    {
        $token = $this->jwtHandler->createAccessToken('user-456');
        $userId = $this->jwtHandler->getUserIdFromToken($token);

        $this->assertEquals('user-456', $userId);
    }

    public function testRefreshTokenHasJti(): void
    {
        $refreshToken = $this->jwtHandler->createRefreshToken('user-123');
        $payload = $this->jwtHandler->validateToken($refreshToken);

        $this->assertIsArray($payload);
        $this->assertEquals('refresh', $payload['type']);
        $this->assertArrayHasKey('jti', $payload);
        $jti = $payload['jti'];
        $this->assertIsString($jti);
        $this->assertEquals(32, strlen($jti)); // 16 bytes = 32 hex chars
    }

    /**
     * SRV-TINIES item-1 (ruling (ii)) — WIDTH LAW for the delegated mint: the
     * refresh `jti` is minted by {@see Token::jti()} and must stay exactly
     * 32 lowercase hex chars. auth_refresh_grants.jti is a CHAR(32) PRIMARY
     * KEY (migration 127), so a wider shape (e.g. a prefixed mint) overflows
     * the column under MySQL strict mode — this pin is what forbids that at
     * the wire boundary. Green before AND after the swap: the delegation
     * itself is census-proven (TokenMintCensusTest allowlist retirement).
     */
    public function testRefreshTokenJtiKeepsTheChar32WireShapeOfTokenJti(): void
    {
        $first = $this->jwtHandler->validateToken($this->jwtHandler->createRefreshToken('user-123'));
        $second = $this->jwtHandler->validateToken($this->jwtHandler->createRefreshToken('user-123'));

        $jti = $first['jti'];
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $jti);

        // Equivalence class with the policy generator itself.
        $policy = Token::jti();
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $policy);
        $this->assertSame(strlen($policy), strlen($jti));

        // Uniqueness: two mints never collide on the grant primary key.
        $this->assertNotSame($jti, $second['jti']);
    }

    public function testTokenWithCustomClaims(): void
    {
        $token = $this->jwtHandler->createAccessToken('user-123', ['role' => 'admin']);
        $payload = $this->jwtHandler->validateToken($token);

        $this->assertNotNull($payload);
        $this->assertEquals('admin', $payload['role']);
    }

    public function testExpiredTokenReturnsNull(): void
    {
        // Create a handler with very short TTL
        $shortLivedHandler = new JwtHandler('test-secret-key-12345-32bytes-min!!', 'HS256', -10, 604800);
        $token = $shortLivedHandler->createAccessToken('user-123');

        // Token should be expired
        $payload = $shortLivedHandler->validateToken($token);
        $this->assertNull($payload);
    }

    public function testInvalidIssuerReturnsNull(): void
    {
        // Manually craft a token with wrong issuer by decoding and re-encoding
        $token = $this->jwtHandler->createAccessToken('user-123');
        /** @var array<string, mixed> $payload */
        $payload = $this->decodePayload($token);
        $payload['iss'] = 'wrong-issuer';

        $result = $this->jwtHandler->validateToken($this->resign($payload));
        $this->assertNull($result);
    }

    /**
     * L-2 (security audit 2026-09-29): a MISSING exp used to mean "valid
     * forever" — the expiration check short-circuited on isset(). Every
     * malformed-exp shape must now die in validateToken even when the HS256
     * signature is perfectly correct.
     */
    public function testMissingExpIsRejectedEvenWithValidSignature(): void
    {
        $payload = $this->decodePayload($this->jwtHandler->createAccessToken('user-123'));
        unset($payload['exp']);

        $this->assertNull($this->jwtHandler->validateToken($this->resign($payload)));
    }

    public function testNonNumericExpIsRejected(): void
    {
        foreach (['far-future', [], true, null, -1, 0] as $shape) {
            $payload = $this->decodePayload($this->jwtHandler->createAccessToken('user-123'));
            $payload['exp'] = $shape;

            $this->assertNull(
                $this->jwtHandler->validateToken($this->resign($payload)),
                'exp shape ' . json_encode($shape) . ' must be rejected'
            );
        }
    }

    public function testDigitStringExpStillValidates(): void
    {
        // Numeric-string exp (some hand-rolled minters json_encode ints as
        // strings) stays accepted — L-2 rejects SHAPE, not lenient numerics.
        $payload = $this->decodePayload($this->jwtHandler->createAccessToken('user-123'));
        $payload['exp'] = (string) (time() + 3600);

        $validated = $this->jwtHandler->validateToken($this->resign($payload));
        $this->assertNotNull($validated);
        $this->assertSame('user-123', $validated['sub']);
    }

    /**
     * B-01/G-08 alg-confusion pin (server half; mirrors the hub's
     * `JwtHandler::decode()` header posture at phlix-hub
     * src/Auth/JwtHandler.php:461-472): the header must honestly declare
     * THIS handler's algorithm — and a `typ`, when present, `JWT` — BEFORE
     * any signature work. A lying header whose HMAC is perfectly correct is
     * still rejected: this class only ever signs with the algorithm its
     * constructor resolved (header label and HMAC call share one map since
     * S-server-auth-03), so a label that disagrees with the configured
     * algorithm is a forged or downgraded token, never a variant this server
     * minted on this handler. (The hub shipped this pin long ago; the
     * server decoded the header and `unset()` it — the delta B-01 names.)
     *
     * Every arm below is RED at the unfixed HEAD: the forged tokens carry a
     * valid HMAC signature under the real secret and a garbage header, and
     * the old `decode()` never looked at that header.
     */
    public function testForgedAlgNoneIsRejectedEvenWithValidSignature(): void
    {
        $token = $this->mintWithHonestHmac(['alg' => 'none', 'typ' => 'JWT']);

        $this->assertNull(
            $this->jwtHandler->validateToken($token),
            'alg=none must die at the header pin, even with a correct HMAC'
        );
    }

    public function testAlgSwapToAnotherNameIsRejectedEvenWithValidSignature(): void
    {
        foreach (['HS384', 'HS512', 'RS256', 'ES256', 'none ', ''] as $lies) {
            $token = $this->mintWithHonestHmac(['alg' => $lies, 'typ' => 'JWT']);

            $this->assertNull(
                $this->jwtHandler->validateToken($token),
                "alg '" . $lies . "' must die at the header pin"
            );
        }
    }

    public function testNonStringAlgIsRejectedEvenWithValidSignature(): void
    {
        // A header whose alg is a number/array/null cannot name HS256; the
        // pin is strict about shape before it compares value.
        foreach ([5, [ 'HS256' ], true, null] as $shape) {
            $token = $this->mintWithHonestHmac(['alg' => $shape, 'typ' => 'JWT']);

            $this->assertNull(
                $this->jwtHandler->validateToken($token),
                'alg shape ' . json_encode($shape) . ' must be rejected'
            );
        }
    }

    public function testGarbageTypIsRejectedEvenWithValidSignature(): void
    {
        // typ is OPTIONAL (hub parity: `isset()`-gated) but never contradictory.
        $this->assertNull($this->jwtHandler->validateToken(
            $this->mintWithHonestHmac(['alg' => 'HS256', 'typ' => 'JWT;alg=none'])
        ), 'downgrade-shaped typ must be rejected');
        $this->assertNull($this->jwtHandler->validateToken(
            $this->mintWithHonestHmac(['alg' => 'HS256', 'typ' => 11])
        ), 'non-string typ must be rejected');
    }

    public function testHonestHeadersStillValidate(): void
    {
        // Control arms for the pin: exactly what encode() stamps (alg HS256 +
        // typ JWT) and the typ-less shape keep validating — the pin rejects
        // LIES, not old or minimal-but-honest headers.
        $this->assertNotNull($this->jwtHandler->validateToken(
            $this->mintWithHonestHmac(['alg' => 'HS256', 'typ' => 'JWT'])
        ));
        $this->assertNotNull($this->jwtHandler->validateToken(
            $this->mintWithHonestHmac(['alg' => 'HS256'])
        ));
    }

    // -----------------------------------------------------------------
    // S-shared-019 single-kernel law. The shared Jwt codec is the estate's
    // ONE algorithm pin (HS256): the old HMAC_ALGORITHMS map and its
    // HS384/HS512 arms are retired with the self-hash kernel. Production
    // never minted through them — `config/server.php` has never composed a
    // `jwt` key and AuthServicesProvider defaults the label to HS256 ("The
    // algorithm is NOT exposed as a setting ... stays boot-only"), so no
    // live token rides a non-HS256 label and the cutover breaks nothing in
    // flight. The arms below pin what replaced the retired HS512/HS384
    // mint proofs.
    // -----------------------------------------------------------------

    public function testConstructorRefusesEveryLabelOutsideTheHs256Pin(): void
    {
        // Fail-loud at the boundary (code-philosophy Law 4), now INCLUDING
        // HS384/HS512: the shared kernel cannot honor them, so a label
        // outside the pin must never reach minting.
        foreach (['HS384', 'HS512', 'HS256x', 'none', 'RS256', 'hs256', ''] as $lie) {
            try {
                new JwtHandler('test-secret-key-12345-32bytes-min!!', $lie);
                $this->fail("algorithm label '{$lie}' must fail loud at the constructor");
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('Unsupported JWT algorithm', $e->getMessage());
            }
        }
    }

    public function testForeignAlgorithmTokenIsRefusedAtTheLabelPin(): void
    {
        // The surviving half of the retired auth-030 HS512 proof: an
        // honestly HMAC-SHA512-signed token under an HS512 label — exactly
        // the bytes the old HS512 arm minted — is FOREIGN to this handler.
        // It dies at the shared kernel's alg pin (validateToken → null),
        // never as a variant of this server.
        $secret = 'test-secret-key-12345-32bytes-min!!';
        $headerEncoded = $this->base64Url(json_encode(['alg' => 'HS512', 'typ' => 'JWT'], JSON_THROW_ON_ERROR));
        $payload = [
            'iss' => 'phlix',
            'aud' => JwtClaims::AUD_SERVER,
            'sub' => 'user-123',
            'iat' => time(),
            'exp' => time() + 3600,
            'type' => 'access',
        ];
        $payloadEncoded = $this->base64Url(json_encode($payload, JSON_THROW_ON_ERROR));
        $token = "{$headerEncoded}.{$payloadEncoded}." . $this->base64Url(
            hash_hmac('sha512', "{$headerEncoded}.{$payloadEncoded}", $secret, true)
        );

        $this->assertNull($this->jwtHandler->validateToken($token));
    }

    public function testSubFloorSecretConstructsButTheKernelRefusesToMint(): void
    {
        // Measured divergence #1 (documented, not papered): the old self-hash
        // kernel signed with an ANY-length secret — the L-4 length policy
        // lived only in the boot guard, deliberately, so the container's
        // sentinel/test paths keep constructing. The shared kernel carries
        // the 32-byte HS256 floor IN the primitive. Post-flip the
        // constructor STILL does not validate (L-4 preserved), but the first
        // mint trips the kernel's floor with the hub's exact message.
        // Production is unmoved: every boot carrier guards >= 32 outside dev
        // (AuthServicesProvider tier 4); the dev-tier relaxation now bites at
        // first mint instead of signing forgeable bytes — disclosed in the
        // S-shared-019 landing commit body.
        $handler = new JwtHandler('short-secret', 'HS256', 3600, 604800);

        try {
            $handler->createAccessToken('user-123');
            $this->fail('the shared kernel must refuse a sub-32-byte secret at mint');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('JWT secret must be at least 32 bytes for HS256.', $e->getMessage());
        }

        // Validation refuses under a sub-floor secret too — validateToken
        // collapses the kernel throw to its null verdict, the same shape the
        // retired kernel's InvalidArgumentException sites produced.
        $this->assertNull($handler->validateToken($this->jwtHandler->createAccessToken('user-123')));
    }

    public function testMalleableBase64urlSegmentIsRefusedByTheKernel(): void
    {
        // Measured divergence #2 (tightening-only): the retired decode used
        // the lax Base64Url::decode for segments, so a byte-distinct
        // equivalent spelling (padded base64 of the same bytes) still reached
        // the signature comparison — where it died as `Invalid signature`,
        // because the recomputation runs over the PRESENTED bytes. The shared
        // kernel refuses the non-canonical spelling as `malformed` up front
        // (phlix-shared-007). Observable on both sides of the flip: refused.
        // No token either kernel ever MINTED rides this shape (both encode
        // canonical unpadded), so no live credential is affected.
        // The header carries a `kid` so its JSON length is not a multiple of
        // 3 — the bare 24-byte estate header base64s to exactly 32 chars and
        // has no padded spelling to test.
        $secret = 'test-secret-key-12345-32bytes-min!!';
        $canonicalHeader = $this->base64Url(json_encode(
            ['alg' => 'HS256', 'typ' => 'JWT', 'kid' => 'v1'],
            JSON_THROW_ON_ERROR
        ));
        $paddedHeader = base64_encode(base64_decode(strtr($canonicalHeader, '-_', '+/'), true));

        $this->assertNotSame($canonicalHeader, $paddedHeader, 'the padded spelling must differ from the canonical one');

        $payload = [
            'iss' => 'phlix',
            'aud' => JwtClaims::AUD_SERVER,
            'sub' => 'user-123',
            'iat' => time(),
            'exp' => time() + 3600,
            'type' => 'access',
        ];
        $payloadEncoded = $this->base64Url(json_encode($payload, JSON_THROW_ON_ERROR));
        $signature = $this->base64Url(hash_hmac('sha256', "{$canonicalHeader}.{$payloadEncoded}", $secret, true));

        // Honest signature over the CANONICAL bytes; only the header spelling
        // is malleated. Refused on both sides of the flip.
        $this->assertNull($this->jwtHandler->validateToken("{$paddedHeader}.{$payloadEncoded}.{$signature}"));
    }

    public function testHs256WireBytesAreUnmovedByTheKernelFlip(): void
    {
        // Cross-repo wire fence: the hub validates the same HS256 header
        // shape, so the default handler's header bytes must stay exactly the
        // legacy literal now that the shared kernel mints them.
        $token = $this->jwtHandler->createAccessToken('user-123');
        $headerEncoded = explode('.', $token)[0];

        $this->assertSame(
            '{"alg":"HS256","typ":"JWT"}',
            base64_decode(strtr($headerEncoded, '-_', '+/'), true)
        );
    }

    // -----------------------------------------------------------------
    // S-server-auth-03 / phlix-server-auth-049: the mint stamps `aud`
    // (JwtClaims::AUD_SERVER); validation refuses foreign audiences on
    // every posture and refuses absent audiences only once
    // PHLIX_JWT_REQUIRE_AUD flips (owner-gated hub-cascade wave).
    // -----------------------------------------------------------------

    public function testMintStampsTheServerAudienceClaim(): void
    {
        $access = $this->jwtHandler->validateToken($this->jwtHandler->createAccessToken('user-123'));
        $refresh = $this->jwtHandler->validateToken($this->jwtHandler->createRefreshToken('user-123'));

        $this->assertIsArray($access);
        $this->assertIsArray($refresh);
        $this->assertSame(JwtClaims::AUD_SERVER, $access['aud']);
        $this->assertSame(JwtClaims::AUD_SERVER, $refresh['aud']);
    }

    public function testCallerSuppliedAudClaimCannotOverrideTheMint(): void
    {
        // `aud` is a reserved claim: array_merge puts the mint last.
        $payload = $this->jwtHandler->validateToken(
            $this->jwtHandler->createAccessToken('user-123', ['aud' => 'anything'])
        );

        $this->assertIsArray($payload);
        $this->assertSame(JwtClaims::AUD_SERVER, $payload['aud']);
    }

    public function testLegacyTokenWithoutAudStillValidatesDuringTheGrace(): void
    {
        // Tokens minted before S-server-auth-03 carry no aud. With
        // PHLIX_JWT_REQUIRE_AUD off (the shipped default) they must keep
        // validating — the migration grace the plan mandates.
        $payload = $this->decodePayload($this->jwtHandler->createAccessToken('user-123'));
        unset($payload['aud']);

        $this->assertNotNull($this->jwtHandler->validateToken($this->resign($payload)));
    }

    public function testStrictPostureRefusesMissingAudButAcceptsStamped(): void
    {
        // Injected posture seam: the ctor's final ?bool overrides the env
        // read exactly as PHLIX_JWT_REQUIRE_AUD would at deploy time.
        $strict = new JwtHandler('test-secret-key-12345-32bytes-min!!', 'HS256', 3600, 604800, null, true);

        $legacy = $this->decodePayload($this->jwtHandler->createAccessToken('user-123'));
        unset($legacy['aud']);
        $legacyToken = $this->resign($legacy);

        $this->assertNotNull(
            $this->jwtHandler->validateToken($legacyToken),
            'flag-off accepts a missing aud (the grace)'
        );
        $this->assertNull(
            $strict->validateToken($legacyToken),
            'flag-on refuses a missing aud'
        );
        $this->assertNotNull(
            $strict->validateToken($strict->createAccessToken('user-123')),
            'flag-on accepts a stamped aud'
        );
    }

    public function testForeignAudienceIsRefusedRegardlessOfFlag(): void
    {
        // The grace covers the ABSENCE of aud, never a foreign or mistyped
        // one: a hub/client token arriving on a shared PHLIX_JWT_SECRET is
        // the auth-049 misconfig vector, and the allowlist closes it on
        // both postures.
        $strict = new JwtHandler('test-secret-key-12345-32bytes-min!!', 'HS256', 3600, 604800, null, true);

        foreach ([JwtClaims::AUD_HUB, 'client', 'phlix-server', ['server'], ''] as $alien) {
            $payload = $this->decodePayload($this->jwtHandler->createAccessToken('user-123'));
            $payload['aud'] = $alien;
            $token = $this->resign($payload);

            $this->assertNull(
                $this->jwtHandler->validateToken($token),
                'aud ' . json_encode($alien) . ' must be refused with the flag off'
            );
            $this->assertNull(
                $strict->validateToken($token),
                'aud ' . json_encode($alien) . ' must be refused with the flag on'
            );
        }
    }

    /**
     * Mint a token with a CALLER-SUPPLIED header but a genuinely correct
     * HMAC-SHA256 signature under the real test secret — isolating the
     * header-lie as the only reason a token could be rejected.
     *
     * @param array<string, mixed> $header
     */
    private function mintWithHonestHmac(array $header): string
    {
        $payload = [
            'iss' => 'phlix',
            'sub' => 'user-123',
            'iat' => time(),
            'exp' => time() + 3600,
            'type' => 'access',
        ];
        $headerEncoded = $this->base64Url(json_encode($header, JSON_THROW_ON_ERROR));
        $payloadEncoded = $this->base64Url(json_encode($payload, JSON_THROW_ON_ERROR));
        $signature = hash_hmac(
            'sha256',
            "{$headerEncoded}.{$payloadEncoded}",
            'test-secret-key-12345-32bytes-min!!',
            true
        );

        return "{$headerEncoded}.{$payloadEncoded}." . $this->base64Url($signature);
    }

    private function base64Url(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    /**
     * @return array<string, mixed>
     */
    private function decodePayload(string $token): array
    {
        $parts = explode('.', $token);
        $payload = json_decode(base64_decode(strtr($parts[1], '-_', '+/'), true), true);
        $this->assertIsArray($payload);

        return $payload;
    }

    /**
     * Re-sign a payload with the legit test secret so only the CLAIM shape
     * (never the signature) causes rejection.
     *
     * @param array<string, mixed> $payload
     */
    private function resign(array $payload): string
    {
        $header = ['alg' => 'HS256', 'typ' => 'JWT'];
        $headerEncoded = rtrim(strtr(base64_encode(json_encode($header, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        $payloadEncoded = rtrim(strtr(base64_encode(json_encode($payload, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        $signature = hash_hmac(
            'sha256',
            "{$headerEncoded}.{$payloadEncoded}",
            'test-secret-key-12345-32bytes-min!!',
            true
        );
        $signatureEncoded = rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');

        return "{$headerEncoded}.{$payloadEncoded}.{$signatureEncoded}";
    }
}
