<?php

/**
 * S-shared-019 — the dual-mint/verify parity proof.
 *
 * Phlix phlix-server used to carry its own HS256 kernel (self-hash encode() /
 * decode()) while phlix-hub already delegated both arms to phlix-shared
 * `Security\Jwt`. This file pins the two kernels' agreement BEFORE the flip
 * so the flip is a proof-carrying change, not a hope: every token the server
 * mints must verify under shared, and every token shared mints in the
 * server's claim shape must verify under the server's pipeline — on the same
 * fixtures, including the adversarial arms. Sections A and B are green on
 * BOTH sides of the cutover (they are the parity law itself); Section C (in
 * JwtHandlerTest, rewritten by the flip commit) pins the three measured
 * divergences and names which side wins and why.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Auth;

use Phlix\Auth\JwtHandler;
use Phlix\Shared\Auth\JwtClaims;
use Phlix\Shared\Security\Jwt;
use Phlix\Shared\Security\JwtException;
use PHPUnit\Framework\TestCase;

class JwtKernelParityTest extends TestCase
{
    /** ≥32 bytes: legal under both kernels' law, so the parity arms never trip the shared floor. */
    private const SECRET = 's019-parity-kernel-secret-32bytes-min!!';

    private JwtHandler $server;

    #[\Override]
    protected function setUp(): void
    {
        $this->server = new JwtHandler(self::SECRET, 'HS256', 3600, 604800);
    }

    // =====================================================================
    // Section A — cross-kernel mint/verify equivalence (green pre AND post
    // flip: this is the acceptance's "server-minted == shared-verified and
    // vice versa").
    // =====================================================================

    public function testServerMintedAccessTokenVerifiesUnderSharedKernel(): void
    {
        $token = $this->server->createAccessToken('user-parity-1', ['profile_id' => 'prof-9']);

        $parts = Jwt::verify($token, self::SECRET);

        $this->assertSame('phlix', $parts->payload['iss']);
        $this->assertSame(JwtClaims::AUD_SERVER, $parts->payload['aud']);
        $this->assertSame('user-parity-1', $parts->payload['sub']);
        $this->assertSame('access', $parts->payload['type']);
        $this->assertSame('prof-9', $parts->payload['profile_id']);
        $this->assertIsInt($parts->payload['iat']);
        $this->assertIsInt($parts->payload['exp']);
        $this->assertSame('HS256', $parts->header['alg']);
        $this->assertSame('JWT', $parts->header['typ']);
    }

    public function testServerMintedRefreshTokenVerifiesUnderSharedKernel(): void
    {
        $token = $this->server->createRefreshToken('user-parity-2');

        $parts = Jwt::verify($token, self::SECRET);

        $this->assertSame('refresh', $parts->payload['type']);
        $this->assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $parts->payload['jti']);
    }

    public function testSharedMintedServerShapeTokenVerifiesUnderServerPipeline(): void
    {
        $now = time();
        $token = Jwt::create([
            'iss' => 'phlix',
            'aud' => JwtClaims::AUD_SERVER,
            'sub' => 'user-parity-3',
            'iat' => $now,
            'exp' => $now + 3600,
            'type' => 'access',
        ], self::SECRET);

        $payload = $this->server->validateToken($token);

        $this->assertIsArray($payload);
        $this->assertSame('user-parity-3', $this->server->getUserIdFromToken($token));
        $this->assertTrue($this->server->isAccessToken($token));
        $this->assertFalse($this->server->isRefreshToken($token));
    }

    public function testServerMintedTokenIsByteIdenticalToSharedCreateRoundTrip(): void
    {
        // The strongest form of "same kernel": re-minting the signature-
        // verified payload through shared byte-for-byte reproduces the
        // server's token — header serialization, claim order, HMAC chain and
        // base64url spelling all agree exactly.
        $token = $this->server->createAccessToken('user-parity-4', ['role' => 'admin']);

        $parts = Jwt::verify($token, self::SECRET);

        $this->assertSame($token, Jwt::create($parts->payload, self::SECRET));
    }

    public function testHeaderWireBytesAreTheEstateLiteral(): void
    {
        // Cross-repo wire fence (hub validates the same header bytes): the
        // minted header must decode to exactly the estate literal.
        $token = $this->server->createAccessToken('user-parity-5');
        $headerEncoded = explode('.', $token)[0];

        $this->assertSame('{"alg":"HS256","typ":"JWT"}', base64_decode(strtr($headerEncoded, '-_', '+/'), true));
    }

    public function testSignatureChainIsTheEstateExpression(): void
    {
        // Independent golden law: base64url(HMAC-SHA256 over the dotted
        // segment pair) — recomputed here in raw PHP, naming NEITHER kernel,
        // so a future edit to one arm cannot silently invalidate the other.
        $token = $this->server->createAccessToken('user-parity-6');
        [$headerEncoded, $payloadEncoded, $signatureEncoded] = explode('.', $token);

        $hmacRaw = hash_hmac('sha256', "{$headerEncoded}.{$payloadEncoded}", self::SECRET, true);
        $recomputed = rtrim(strtr(base64_encode($hmacRaw), '+/', '-_'), '=');

        $this->assertSame($recomputed, $signatureEncoded);
    }

    public function testKidHeaderExtensionIsTransparentToBothKernels(): void
    {
        // shared create() supports extra header members (hub stamps `kid`
        // for rotation); the server has no kid wiring today, and a kid-
        // bearing token must still pass the server's pipeline — additive
        // header members are neither kernel's business.
        $now = time();
        $token = Jwt::create([
            'iss' => 'phlix',
            'aud' => JwtClaims::AUD_SERVER,
            'sub' => 'user-parity-7',
            'iat' => $now,
            'exp' => $now + 3600,
            'type' => 'access',
        ], self::SECRET, ['kid' => 'v1']);

        $parts = Jwt::verify($token, self::SECRET);
        $this->assertSame('v1', $parts->header['kid']);

        $payload = $this->server->validateToken($token);
        $this->assertIsArray($payload);
        $this->assertSame('user-parity-7', $payload['sub']);
    }

    // =====================================================================
    // Section B — adversarial parity: every attack fixture is refused by
    // BOTH kernels (server observable: validateToken → null). Where the
    // internal reason labels differ (the server's pipeline collapses every
    // rejection to null anyway) the shared reason is pinned at the kernel.
    // =====================================================================

    public function testAlgNoneForgeryRejectedByBothKernelsEvenWithHonestHmac(): void
    {
        $token = $this->mintRaw(['alg' => 'none', 'typ' => 'JWT'], $this->serverClaims(), self::SECRET, 'sha256');

        $this->assertNull($this->server->validateToken($token));
        $this->expectSharedRejection($token, JwtException::REASON_ALG_UNEXPECTED);
    }

    public function testAlgSwapToHs512LabelRejectedByBothKernelsEvenWithHonestSha512(): void
    {
        $token = $this->mintRaw(['alg' => 'HS512', 'typ' => 'JWT'], $this->serverClaims(), self::SECRET, 'sha512');

        $this->assertNull($this->server->validateToken($token));
        $this->expectSharedRejection($token, JwtException::REASON_ALG_UNEXPECTED);
    }

    public function testTamperedSignatureRejectedByBothKernels(): void
    {
        $token = $this->server->createAccessToken('user-parity-8');
        [$h, $p, $s] = explode('.', $token);
        // Flip within the base64url alphabet so the shape stays well-formed
        // and only the signature's truth changes.
        $tamperedChar = $s[0] === 'A' ? 'B' : 'A';
        $tampered = "{$h}.{$p}.{$tamperedChar}" . substr($s, 1);

        $this->assertNull($this->server->validateToken($tampered));
        $this->expectSharedRejection($tampered, JwtException::REASON_SIGNATURE_MISMATCH);
    }

    public function testForeignSecretSignatureRejectedByBothKernels(): void
    {
        // Same honest shape, signed under a DIFFERENT secret: both kernels
        // must refuse it — the server's pipeline as null, shared as a
        // signature-mismatch JwtException.
        $token = $this->mintRaw(
            ['alg' => 'HS256', 'typ' => 'JWT'],
            $this->serverClaims(),
            'a-completely-different-secret-32-bytes!!',
            'sha256'
        );

        $this->assertNull($this->server->validateToken($token));
        $this->expectSharedRejection($token, JwtException::REASON_SIGNATURE_MISMATCH);
    }

    public function testWrongSegmentCountsRejectedByBothKernels(): void
    {
        foreach (['', 'a.b', 'a.b.c.d', 'only-one-segment'] as $shape) {
            $this->assertNull($this->server->validateToken($shape), "shape '{$shape}' must die");
            try {
                Jwt::verify($shape, self::SECRET);
                $this->fail("shared must reject shape '{$shape}'");
            } catch (JwtException $e) {
                $this->assertSame(JwtException::REASON_MALFORMED, $e->reason);
            }
        }
    }

    public function testNonJsonHeaderRejectedByBothKernels(): void
    {
        $token = $this->mintRaw('not json at all', $this->serverClaims(), self::SECRET, 'sha256');

        $this->assertNull($this->server->validateToken($token));
        $this->expectSharedRejection($token, JwtException::REASON_MALFORMED);
    }

    public function testListShapedHeaderRejectedByBothKernels(): void
    {
        // shared-031 law: a LIST header is `malformed`, never the mislabeling
        // alg-unexpected. The server's pipeline collapses both to null — the
        // observable parity is "refused", the reason is pinned at shared.
        $token = $this->mintRaw([1, 2, 3], $this->serverClaims(), self::SECRET, 'sha256');

        $this->assertNull($this->server->validateToken($token));
        $this->expectSharedRejection($token, JwtException::REASON_MALFORMED);
    }

    public function testEmptyObjectHeaderRejectedByBothKernels(): void
    {
        $token = $this->mintRaw(new \stdClass(), $this->serverClaims(), self::SECRET, 'sha256');

        $this->assertNull($this->server->validateToken($token));
        $this->expectSharedRejection($token, JwtException::REASON_MALFORMED);
    }

    public function testListShapedPayloadRejectedByBothKernels(): void
    {
        // Pre-flip server: the signed list payload stripped to an empty claim
        // set and died at the missing-exp gate; shared: `malformed` outright.
        // Observable on both sides of the flip: refused.
        $token = $this->mintRaw(['alg' => 'HS256', 'typ' => 'JWT'], [7, 8, 9], self::SECRET, 'sha256');

        $this->assertNull($this->server->validateToken($token));
        $this->expectSharedRejection($token, JwtException::REASON_MALFORMED);
    }

    public function testContradictoryTypRejectedByBothKernels(): void
    {
        $token = $this->mintRaw(
            ['alg' => 'HS256', 'typ' => 'JWT;alg=none'],
            $this->serverClaims(),
            self::SECRET,
            'sha256'
        );

        $this->assertNull($this->server->validateToken($token));
        $this->expectSharedRejection($token, JwtException::REASON_ALG_UNEXPECTED);
    }

    public function testNonStringAlgShapeRejectedByBothKernels(): void
    {
        foreach ([5, ['HS256'], true, null] as $shape) {
            $token = $this->mintRaw(['alg' => $shape, 'typ' => 'JWT'], $this->serverClaims(), self::SECRET, 'sha256');

            $this->assertNull($this->server->validateToken($token), 'alg shape ' . json_encode($shape) . ' must die');
            $this->expectSharedRejection($token, JwtException::REASON_ALG_UNEXPECTED);
        }
    }

    // =====================================================================
    // Section C — layering law: the kernel never judges claims; the server
    // pipeline's claim gates (L-2 exp law, iss, aud grace/strictness) are
    // preserved UNMOVED by the cutover. Green both sides of the flip.
    // =====================================================================

    public function testKernelAcceptsExpiredBytesWhileServerPipelineRefusesThem(): void
    {
        // Proof that exp/iss/aud semantics stay consumer-side after the flip:
        // shared's verify PROVES the signature of an expired token (that is
        // not its job to judge) while validateToken refuses it.
        $now = time();
        $token = Jwt::create([
            'iss' => 'phlix',
            'aud' => JwtClaims::AUD_SERVER,
            'sub' => 'user-parity-10',
            'iat' => $now - 7200,
            'exp' => $now - 3600,
            'type' => 'access',
        ], self::SECRET);

        $parts = Jwt::verify($token, self::SECRET);
        $this->assertSame('user-parity-10', $parts->payload['sub']);

        $this->assertNull($this->server->validateToken($token));
    }

    public function testServerHasNoNbfLawBeforeOrAfterTheFlip(): void
    {
        // Measured and preserved: the server pipeline never checked nbf
        // (the hub's own pipeline does — claim policy is per-consumer).
        $now = time();
        $token = Jwt::create([
            'iss' => 'phlix',
            'aud' => JwtClaims::AUD_SERVER,
            'sub' => 'user-parity-11',
            'iat' => $now,
            'exp' => $now + 7200,
            'nbf' => $now + 3600,
            'type' => 'access',
        ], self::SECRET);

        $payload = $this->server->validateToken($token);
        $this->assertIsArray($payload);
        $this->assertSame('user-parity-11', $payload['sub']);
    }

    public function testForeignIssuerAndForeignAudienceDieInServerPipelineNotKernel(): void
    {
        $alienIss = Jwt::create($this->serverClaims(['iss' => 'not-phlix']), self::SECRET);
        $alienAud = Jwt::create($this->serverClaims(['aud' => JwtClaims::AUD_HUB]), self::SECRET);

        // Both pass the kernel — they are honestly signed — and die at the
        // server's claim gates.
        Jwt::verify($alienIss, self::SECRET);
        Jwt::verify($alienAud, self::SECRET);

        $this->assertNull($this->server->validateToken($alienIss));
        $this->assertNull($this->server->validateToken($alienAud));
    }

    public function testLegacyAudGraceAndStrictPostureSurviveTheFlip(): void
    {
        $legacy = Jwt::create($this->serverClaims(omit: ['aud']), self::SECRET);
        $stamped = Jwt::create($this->serverClaims(), self::SECRET);

        $lenient = $this->server;
        $strict = new JwtHandler(self::SECRET, 'HS256', 3600, 604800, null, true);

        $this->assertIsArray($lenient->validateToken($legacy), 'flag-off accepts a missing aud (the grace)');
        $this->assertNull($strict->validateToken($legacy), 'flag-on refuses a missing aud');
        $this->assertIsArray($strict->validateToken($stamped), 'flag-on accepts a stamped aud');
    }

    public function testDigitStringExpLeniencySurvivesTheFlip(): void
    {
        // L-2 leniency lives in validateToken's pipeline, not the kernel:
        // the kernel passes the claim value through untouched.
        $token = Jwt::create($this->serverClaims(expAsString: true), self::SECRET);

        $payload = $this->server->validateToken($token);
        $this->assertIsArray($payload);
        $this->assertSame('user-parity-12', $payload['sub']);
    }

    public function testValidateClaimsDtoPathIsUnmoved(): void
    {
        // The typed entry point (LW-079-a) rides the same pipeline.
        $token = $this->server->createAccessToken('user-parity-13');

        $claims = $this->server->validateClaims($token);

        $this->assertInstanceOf(JwtClaims::class, $claims);
        $this->assertSame('user-parity-13', $claims->sub);
        $this->assertSame('phlix', $claims->iss);
        $this->assertSame(JwtClaims::AUD_SERVER, $claims->aud);
        $this->assertSame('access', $claims->type);
    }

    // =====================================================================
    // Helpers
    // =====================================================================

    /**
     * @param array<string, mixed> $overrides
     * @param list<string> $omit
     * @return array<string, mixed>
     */
    private function serverClaims(array $overrides = [], array $omit = [], bool $expAsString = false): array
    {
        $now = time();
        $claims = array_merge([
            'iss' => 'phlix',
            'aud' => JwtClaims::AUD_SERVER,
            'sub' => 'user-parity-12',
            'iat' => $now,
            'exp' => $now + 3600,
            'type' => 'access',
        ], $overrides);
        if ($expAsString) {
            $claims['exp'] = (string) $claims['exp'];
        }
        foreach ($omit as $key) {
            unset($claims[$key]);
        }

        return $claims;
    }

    /**
     * Mint a token with a CALLER-SUPPLIED header/payload shape and a
     * genuinely correct HMAC over the bytes presented — isolating the shape
     * under test as the only reason a token could be rejected.
     *
     * @param array<string, mixed>|list<int>|string|\stdClass $header
     * @param array<string, mixed>|list<int> $payload
     */
    private function mintRaw(array|string|\stdClass $header, array $payload, string $secret, string $hashAlgo): string
    {
        $headerJson = is_string($header) ? $header : json_encode($header, JSON_THROW_ON_ERROR);
        $payloadJson = json_encode($payload, JSON_THROW_ON_ERROR);
        $headerEncoded = $this->b64($headerJson);
        $payloadEncoded = $this->b64($payloadJson);
        $signature = $this->b64(hash_hmac($hashAlgo, "{$headerEncoded}.{$payloadEncoded}", $secret, true));

        return "{$headerEncoded}.{$payloadEncoded}.{$signature}";
    }

    private function b64(string $raw): string
    {
        return rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
    }

    private function expectSharedRejection(string $token, string $expectedReason): void
    {
        try {
            Jwt::verify($token, self::SECRET);
            $this->fail('shared kernel must reject this token');
        } catch (JwtException $e) {
            $this->assertSame($expectedReason, $e->reason);
        }
    }
}
