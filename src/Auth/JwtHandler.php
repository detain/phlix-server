<?php

/**
 * Phlix media server component: Auth.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Auth;

use Phlix\Common\Env\EnvConfig;
use Phlix\Common\Token;
use Phlix\Shared\Auth\JwtClaims;
use Phlix\Shared\Auth\SessionFamily;
use Phlix\Shared\Security\Jwt;

/**
 * JWT token handler for creating and validating JSON Web Tokens.
 *
 * ## Single-kernel law (S-shared-019)
 *
 * The signing/verification kernel is the shared {@see \Phlix\Shared\Security\Jwt}
 * codec — the same one `phlix-hub`'s `Auth\JwtHandler` has delegated to since
 * wave S2. This class used to keep its own `hash_hmac()` encode/decode pair
 * (the estate's second signing kernel, finding shared-026); that kernel is
 * removed, and with it the HS384/HS512 arms of the old algorithm map: shared
 * `Jwt` is the estate's SINGLE algorithm pin (HS256), so this handler now
 * mints and accepts HS256 only. The claim pipeline layered on top of the
 * kernel (L-2 exp law, `iss`/`aud` gates, the `PHLIX_JWT_REQUIRE_AUD` grace
 * posture, the {@see self::validateClaims()} DTO view) is UNMOVED — the
 * cutover was pinned by a dual-mint/verify parity proof before the flip
 * (`tests/Unit/Auth/JwtKernelParityTest.php`) and the three measured
 * divergences it exposed are documented at their tests in
 * `tests/Unit/Auth/JwtHandlerTest.php`.
 *
 * This class provides secure JWT token generation and validation services
 * with support for access tokens and refresh tokens with configurable TTLs.
 *
 * @author Phlix Team
 * @version 1.0.0
 * @description Handles JWT token creation, validation, and claims extraction
 *              for secure stateless authentication in the Phlix Media Server.
 * @see AuthManager For high-level authentication operations
 *
 * JWT Token Structure:
 * --------------------
 * Access Token Claims:
 *   - iss: Issuer identifier ('phlix')
 *   - aud: Audience identifier ('server' — JwtClaims::AUD_SERVER, stamped
 *          at mint since S-server-auth-03; see the validateToken gate below)
 *   - sub: User ID (subject)
 *   - iat: Issued at timestamp
 *   - exp: Expiration timestamp
 *   - type: Token type ('access')
 *
 * Refresh Token Claims:
 *   - iss: Issuer identifier ('phlix')
 *   - aud: Audience identifier ('server' — JwtClaims::AUD_SERVER)
 *   - sub: User ID (subject)
 *   - iat: Issued at timestamp
 *   - exp: Expiration timestamp
 *   - type: Token type ('refresh')
 *   - jti: Unique token ID for revocation support
 */
class JwtHandler
{
    /**
     * Claim carrying the profile a token was minted for (S80).
     *
     * ## Why the JWT and not `sessions.profile_id`
     *
     * The step offered two mechanisms. `sessions.profile_id` has existed since
     * migration 002 and is DEAD SCHEMA — it is never written and never read (see
     * {@see \Phlix\Auth\WatchHistory}, which documents scoping by `user_id`
     * precisely because "profile_id is always NULL"). Reviving it would mean
     * threading a session id into every request, and the hub RELAY path does not
     * carry one. A JWT claim travels on every authenticated request through both
     * live entry points — the Workerman handler and the relay (S171 deleted the
     * pre-S171 CGI front controller) — and
     * two devices holding two tokens naturally hold two different active profiles,
     * which is exactly the concurrency the step asks for. `is_active` in the
     * database stays as the account-wide DEFAULT for a session that has not
     * chosen; it is no longer the thing that decides a live request.
     *
     * ⚠ Signed does not mean current. See {@see self::profileIdClaim()}.
     *
     * @var string
     */
    public const CLAIM_PROFILE_ID = SessionFamily::CLAIM_PROFILE_ID;

    /**
     * Claim carrying the login-family id behind a token (CP-029 / D-1a).
     *
     * ## What it is
     *
     * The primary key of one `auth_token_sessions` row — one LOGIN ceremony.
     * Every access/refresh pair minted from that ceremony (and every refresh
     * rotation of the same chain) carries it, which is what makes per-device
     * revocation and refresh-token REUSE detection expressible at all: without
     * a lineage handle, the only revocation this server could speak of was the
     * account-wide watermark.
     *
     * ## What it is NOT
     *
     *  - Not a credential. Possession of a valid signature already proves the
     *    claim was minted here; the claim's only job is to NAME which family to
     *    look up in the store.
     *  - Not always present. Tokens minted BEFORE migration 127 carry no `sid`
     *    (there was nothing to name), and every read path treats "absent" as
     *    "pre-D-1a token": the watermark path decides those, unchanged. The
     *    claim's presence is the version marker, not a schema flag.
     *  - Not the legacy `sessions.id` device registry (migration 001). Same
     *    UUID shape, entirely different table and lifecycle — see
     *    {@see \Phlix\Auth\TokenSessionRepository} for why they stay separate.
     *
     * @var string
     *
     * @since CP-029 (D-1a session-family revocation)
     */
    public const CLAIM_SESSION_ID = SessionFamily::CLAIM_SESSION_ID;

    /** @var string Secret key for HMAC signature */
    private string $secretKey;

    /** @var int Fallback access token TTL used when no policy is wired */
    private int $ttl;

    /** @var int Fallback refresh token TTL used when no policy is wired */
    private int $refreshTtl;

    /**
     * Effective-lifetime policy behind `auth.access_ttl` / `auth.refresh_ttl`.
     *
     * When present it OVERRIDES the constructor's `$ttl`/`$refreshTtl`, which
     * then serve only as the no-container fallback. This handler is the single
     * source both the auth response (`expires_in`) and the auth cookies
     * (`Max-Age`) read their lifetimes from — see {@see TokenTtlPolicy} for why
     * that matters.
     *
     * @var TokenTtlPolicy|null
     */
    private ?TokenTtlPolicy $ttlPolicy;

    /**
     * Strict-audience posture (phlix-server-auth-049).
     *
     * When true, a token carrying NO `aud` claim is refused at validation.
     * Resolved once per construction from `PHLIX_JWT_REQUIRE_AUD` (default
     * OFF) unless the constructor injects it — this is a deploy-time posture
     * like every other boot-gated env flag, never a hot-path getenv.
     * The flip is owner-gated: enforcement turns on only after the hub
     * cascade wave, because the hub validates the same HS256 shape and must
     * accept missing-aud legacy tokens while old server builds still mint
     * them. Note this flag governs ABSENCE only — a PRESENT audience that is
     * not this server's own is refused regardless of posture (see
     * {@see self::validateToken()}).
     *
     * @var bool
     *
     * @since S-server-auth-03
     */
    private bool $requireAud;

    /**
     * Create a new JwtHandler instance.
     *
     * @param string $secretKey Secret key for HMAC signature (min 32 bytes
     *                          enforced by the shared kernel at sign/verify —
     *                          see the L-4 note below)
     * @param string $algorithm JWT algorithm label; must be the literal
     *                          'HS256' — the shared kernel's single
     *                          algorithm pin (S-shared-019 retired the old
     *                          HS384/HS512 arms, which never had a mint
     *                          path outside tests)
     * @param int $ttl Access token time-to-live in seconds (default: 3600)
     * @param int $refreshTtl Refresh token time-to-live in seconds (default: 604800)
     * @param TokenTtlPolicy|null $ttlPolicy Effective-lifetime policy (see the
     *                                       property docblock; overrides both TTLs)
     * @param bool|null $requireAud Strict-audience override: null resolves the
     *                              `PHLIX_JWT_REQUIRE_AUD` environment flag
     *                              (default off); an explicit bool is the test
     *                              seam, mirroring how $ttlPolicy injects policy.
     *
     * @throws \InvalidArgumentException If $algorithm is not the shared
     *         kernel's HS256 pin (fail-loud at the boundary — an
     *         un-honorable label must never reach minting; every shipped
     *         construction passes HS256).
     *
     * NOTE (L-4, security audit 2026-09-29): this constructor does NOT validate
     * secret strength and never did — the `@throws If secret key is too short`
     * this docblock used to claim was fiction. The real enforcement is the boot
     * guard {@see \Phlix\Common\Container\Providers\AuthServicesProvider::assertSecretConfigured()},
     * which refuses empty, placeholder, and sub-32-byte secrets outside dev.
     * Length policy belongs at the composition root so existing (test) handlers
     * with short secrets keep constructing. Since S-shared-019 the mint/verify
     * kernel is the shared {@see Jwt} codec, which enforces the same 32-byte
     * HS256 floor at every sign/verify call — a sub-floor secret now explodes
     * at first USE (one notch later than the hub's ctor-time check, with the
     * same message) instead of signing forgeable bytes.
     *
     * @example
     * ```php
     * $handler = new JwtHandler(
     *     'your-256-bit-secret-key-here',
     *     'HS256',
     *     3600,      // 1 hour access token
     *     604800     // 7 day refresh token
     * );
     * ```
     */
    public function __construct(
        string $secretKey,
        string $algorithm = 'HS256',
        int $ttl = 3600,
        int $refreshTtl = 604800,
        ?TokenTtlPolicy $ttlPolicy = null,
        ?bool $requireAud = null
    ) {
        if ($algorithm !== Jwt::ALGORITHM) {
            throw new \InvalidArgumentException(
                "Unsupported JWT algorithm: {$algorithm} (this handler signs with "
                . Jwt::ALGORITHM
                . ' only — the estate single-kernel law of S-shared-019: the mint/verify'
                . ' kernel is the shared \\Phlix\\Shared\\Security\\Jwt codec, whose header'
                . ' label and HMAC call share one algorithm pin, so any other label cannot be honored)'
            );
        }

        $this->secretKey = $secretKey;
        $this->ttl = $ttl;
        $this->refreshTtl = $refreshTtl;
        $this->ttlPolicy = $ttlPolicy;
        $this->requireAud = $requireAud ?? EnvConfig::bool('PHLIX_JWT_REQUIRE_AUD', false);
    }

    /**
     * The effective access-token lifetime in seconds.
     *
     * Every consumer that needs to know how long an access token lives — the
     * `exp` claim, the `expires_in` field of the auth response, and the session
     * cookie's `Max-Age` — MUST read it from here rather than from its own
     * constant, or the three disagree the moment the setting changes.
     *
     * @return int Seconds.
     *
     * @since 1.3.0
     */
    public function accessTtl(): int
    {
        return $this->ttlPolicy?->accessTtl() ?? $this->ttl;
    }

    /**
     * The effective refresh-token lifetime in seconds.
     *
     * @return int Seconds.
     *
     * @since 1.3.0
     *
     * @see self::accessTtl() for why this is read rather than re-declared.
     */
    public function refreshTtl(): int
    {
        return $this->ttlPolicy?->refreshTtl() ?? $this->refreshTtl;
    }

    /**
     * Create a new access token for a user.
     *
     * Access tokens are short-lived tokens used for API authentication.
     * They contain the user ID as the subject and standard JWT claims.
     *
     * @param string $userId Unique user identifier to include as subject
     * @param array<string, mixed> $claims Additional custom claims to include
     *
     * @return string Signed JWT access token string
     *
     * @example
     * ```php
     * $token = $handler->createAccessToken('user-123');
     * // Returns: 'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJzdWIiOiJ1c2VyLTEyMy4uLn0.signature'
     * ```
     */
    public function createAccessToken(string $userId, array $claims = []): string
    {
        $now = time();
        $payload = array_merge($claims, [
            'iss' => 'phlix',
            'aud' => JwtClaims::AUD_SERVER,
            'sub' => $userId,
            'iat' => $now,
            'exp' => $now + $this->accessTtl(),
            'type' => 'access',
        ]);

        return $this->encode($payload);
    }

    /**
     * Create a new refresh token for a user.
     *
     * Refresh tokens are long-lived tokens used to obtain new access tokens
     * without requiring the user to re-authenticate. Each refresh token
     * has a unique JTI (JWT ID) for potential revocation support.
     *
     * @param string               $userId Unique user identifier to include as subject
     * @param array<string, mixed> $claims Additional custom claims to include. S80
     *                                     passes {@see self::CLAIM_PROFILE_ID} so the
     *                                     session's profile survives a refresh — without
     *                                     it, refreshing silently drops a device back to
     *                                     the account-wide default profile after an hour.
     *                                     Reserved claims below always win.
     *
     * @return string Signed JWT refresh token string
     *
     * @example
     * ```php
     * $token = $handler->createRefreshToken('user-123');
     * // Returns: 'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJzdWIiOiJ1c2VyLTEyMy4uLn0.signature'
     * ```
     */
    public function createRefreshToken(string $userId, array $claims = []): string
    {
        $now = time();
        $payload = array_merge($claims, [
            'iss' => 'phlix',
            'aud' => JwtClaims::AUD_SERVER,
            'sub' => $userId,
            'iat' => $now,
            'exp' => $now + $this->refreshTtl(),
            'type' => 'refresh',
            'jti' => Token::jti(),
        ]);

        return $this->encode($payload);
    }

    /**
     * Read the {@see self::CLAIM_PROFILE_ID} claim out of a decoded payload.
     *
     * ⚠ The value is the profile the token was MINTED for. It is signed, so it
     * cannot be forged, but it can be STALE — the profile may have been renamed,
     * deleted, or (after an account transfer) no longer be owned by the subject
     * by the time the token is presented. Callers must therefore still put it
     * through {@see UserProfileManager::resolveProfileIdForUser()} rather than
     * using it directly to scope a query.
     *
     * @param array<string, mixed>|null $payload A payload from {@see self::validateToken()}.
     *
     * @return string|null The claimed profile UUID, or null when the token
     *                     carries no profile (every token minted before S80).
     *
     * @since S80 (profile-context propagation)
     */
    public static function profileIdClaim(?array $payload): ?string
    {
        if ($payload === null) {
            return null;
        }

        $value = $payload[self::CLAIM_PROFILE_ID] ?? null;
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * Read the {@see self::CLAIM_SESSION_ID} family claim out of a decoded payload.
     *
     * The reader is null-tolerant by law: payloads from BEFORE migration 127
     * (and payloads from any token this server minted while no
     * {@see \Phlix\Auth\TokenSessionRepository} was wired) carry no `sid`, and
     * "no claim" must route to the legacy watermark decision path — never to a
     * fail-closed rejection of a perfectly good old token. Presence means the
     * OPPOSITE: a `sid` here was signed by this server, so a store miss on it
     * is a genuine anomaly the caller must fail closed on.
     *
     * ⚠ Signed does not mean ALIVE. The family can be revoked at any moment;
     * it is the caller's duty to consult the store per decision (live-read
     * law, CP-024 lineage) — never to cache this value's liveness.
     *
     * @param array<string, mixed>|null $payload Decoded JWT payload (null pass-through).
     *
     * @return string|null The family UUID, or null when the claim is absent,
     *                     non-string, or blank.
     *
     * @since CP-029 (D-1a session-family revocation)
     */
    public static function sessionIdClaim(?array $payload): ?string
    {
        if ($payload === null) {
            return null;
        }

        $value = $payload[self::CLAIM_SESSION_ID] ?? null;
        if (!is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : $value;
    }

    /**
     * Validate a JWT token and return its payload.
     *
     * The return stays the decoded ARRAY (custom-claim transport — see
     * {@see self::validateClaims()} for why the shared-DTO flip is additive
     * here rather than in place, and for the typed entry point).
     *
     * Performs full validation including signature verification, expiration
     * check, and issuer validation. Returns the decoded payload if valid,
     * or null if the token is invalid, expired, or malformed.
     *
     * @param string $token JWT token string to validate
     *
     * @return array<string, mixed>|null Decoded token payload if valid, null if invalid
     *
     * @throws \InvalidArgumentException If token format is invalid
     *
     * @example
     * ```php
     * $payload = $handler->validateToken($token);
     * if ($payload !== null) {
     *     $userId = $payload['sub'];
     *     $expiry = $payload['exp'];
     * }
     * ```
     */
    public function validateToken(string $token): ?array
    {
        try {
            $payload = $this->decode($token);

            // Verify expiration (L-2, security audit 2026-09-29). Three holes
            // closed at once: a MISSING exp used to mean "valid forever" (the
            // old check short-circuited on isset); a non-numeric exp made PHP
            // compare string-vs-int with coercion; a non-positive exp is not a
            // lifetime any mint path produces. Every token this server signs
            // carries an integer exp, so anything else is a forged or corrupt
            // payload and dies here — the signature alone is not acceptance.
            $exp = $payload['exp'] ?? null;
            if (!is_int($exp) && !(is_string($exp) && $exp !== '' && ctype_digit($exp))) {
                return null;
            }
            $exp = (int) $exp;
            if ($exp <= 0 || $exp < time()) {
                return null;
            }

            // Verify issuer
            if (($payload['iss'] ?? '') !== 'phlix') {
                return null;
            }

            // Audience gate (phlix-server-auth-049). The mint stamps
            // `aud === JwtClaims::AUD_SERVER` since S-server-auth-03, so this
            // is an ALLOWLIST close first: a token that CARRIES an audience
            // this server never mints — a hub token under a mis-shared
            // PHLIX_JWT_SECRET, a hand-forged shape, a non-string value —
            // dies here regardless of posture. A MISSING `aud` is the legacy
            // shape: accepted during the migration grace and refused only
            // once the operator flips PHLIX_JWT_REQUIRE_AUD (enforcement
            // lands after the hub-cascade wave — the hub validates the same
            // HS256 shape and must keep accepting old server tokens meanwhile).
            $aud = $payload['aud'] ?? null;
            if ($aud === null) {
                if ($this->requireAud) {
                    return null;
                }
            } elseif (!is_string($aud) || !hash_equals(JwtClaims::AUD_SERVER, $aud)) {
                return null;
            }

            return $payload;
        } catch (\Exception $e) {
            return null;
        }
    }

    /**
     * Validate a token and return it as the shared {@see JwtClaims} DTO.
     *
     * This is the server half of the Phase C.5 promise in the shared class
     * docblock (`phlix-shared` `Auth/JwtClaims.php`: "`JwtHandler::validateToken()`
     * [is to be] wired to deserialize the decoded payload into this DTO so
     * server and hub share one definition of what's in a Phlix JWT"). The hub
     * shipped the promise literally — its `validateToken()` returns
     * `?JwtClaims` outright. The server cannot flip its `validateToken()`
     * return in place for two measured reasons:
     *
     *  1. **Custom-claim transport.** Server tokens carry the S80
     *     {@see self::CLAIM_PROFILE_ID} custom claim; the DTO models only the
     *     standard Phlix shape and `toPayload()` deliberately omits anything
     *     else. `AuthManager::refresh()` reads the profile back out of the
     *     ARRAY payload — converting the return type would silently drop
     *     profile scoping on every refresh (the exact bug S80 fixed).
     *  2. **Acceptance-set delta.** `validateToken()` documents a numeric-string
     *     `exp` leniency (L-2 — pinned by `JwtHandlerTest::testDigitStringExpStillValidates`);
     *     the DTO's required-field checks demand real ints. Flipping the
     *     return in place would narrow a shipped acceptance set silently.
     *
     * So this method is the typed entry point, and it is VERIFICATION-FIRST:
     * a payload only reaches `JwtClaims::fromPayload()` after it has passed
     * the full signature / expiry / issuer gauntlet of
     * {@see self::validateToken()} — the DTO performs no verification of its
     * own (its class docblock says so in CAPITALS). Tokens the DTO cannot
     * model (missing/mistyped `iat`/`exp`, …) legitimately yield null from
     * this view while the legacy array view keeps its documented tolerance.
     *
     * Migration track: the mint stamps `aud` on every token since
     * S-server-auth-03, so the remaining track is flipping
     * `PHLIX_JWT_REQUIRE_AUD` (owner-gated until the hub-cascade enforcement
     * wave), after which consumers move from `validateToken()` arrays to
     * `fromPayloadStrict()`-backed claims and the legacy default-`AUD_SERVER`
     * shim retires.
     *
     * @param string $token JWT token string to validate
     *
     * @return JwtClaims|null Hydrated claims when the token verifies AND the
     *                        payload fits the shared DTO shape; null otherwise.
     *
     * @see https://github.com/detain/phlix-shared Auth/JwtClaims.php (the DTO)
     * @since 1.4.0 (LW-079-a server half)
     */
    public function validateClaims(string $token): ?JwtClaims
    {
        $payload = $this->validateToken($token);
        if ($payload === null) {
            return null;
        }

        try {
            return JwtClaims::fromPayload($payload);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /**
     * Extract user ID from a token.
     *
     * @param string $token JWT token to extract user from
     *
     * @return string|null User ID if token valid, null otherwise
     *
     * @example
     * ```php
     * $userId = $handler->getUserIdFromToken($token);
     * ```
     */
    public function getUserIdFromToken(string $token): ?string
    {
        $payload = $this->validateToken($token);
        $sub = $payload['sub'] ?? null;
        return is_string($sub) ? $sub : null;
    }

    /**
     * Answer the access-type law on an ALREADY-VERIFIED payload.
     *
     * Single-verification companion to {@see self::isAccessToken()} for
     * callers that are going to read the payload anyway: verify once with
     * {@see self::validateToken()}, then ask the type question here. Pairing
     * isAccessToken() with a later validateToken() on the same string decodes
     * and HMAC-verifies the token TWICE per request — the hot-path defect
     * phlix-server-auth-003 cured at the server's single busiest
     * authentication site (AuthManager::validateAccessToken()).
     *
     * Null-tolerant by shape: a null payload (the verification already
     * failed) is never an access payload — identical to what isAccessToken()
     * answered for a rejected token before.
     *
     * @param array<string, mixed>|null $payload A payload from
     *                                           {@see self::validateToken()}
     *                                           (null pass-through = false).
     *
     * @return bool True only when the payload carries the signed
     *              `type === 'access'` claim.
     */
    public static function isAccessPayload(?array $payload): bool
    {
        return ($payload['type'] ?? '') === 'access';
    }

    /**
     * Check if a token is an access token.
     *
     * ⚠ HOT-PATH TRAP: this answers by running the COMPLETE
     * {@see self::validateToken()} internally. A caller that follows it with
     * its own validateToken() pays the full decode + HMAC verification twice.
     * Payload-reading callers must verify once and answer the type question
     * with {@see self::isAccessPayload()} on the result instead.
     *
     * @param string $token JWT token to check
     *
     * @return bool True if token is a valid access token, false otherwise
     *
     * @example
     * ```php
     * if ($handler->isAccessToken($token)) {
     *     // Use for API authentication
     * }
     * ```
     */
    public function isAccessToken(string $token): bool
    {
        return self::isAccessPayload($this->validateToken($token));
    }

    /**
     * Check if a token is a refresh token.
     *
     * @param string $token JWT token to check
     *
     * @return bool True if token is a valid refresh token, false otherwise
     *
     * @example
     * ```php
     * if ($handler->isRefreshToken($token)) {
     *     // Use for token refresh endpoint
     * }
     * ```
     */
    public function isRefreshToken(string $token): bool
    {
        $payload = $this->validateToken($token);
        return ($payload['type'] ?? '') === 'refresh';
    }

    /**
     * Encode payload to JWT token format.
     *
     * Delegates to the shared {@see Jwt::create()} kernel (S-shared-019):
     * the mint header is the fixed `{"alg":"HS256","typ":"JWT"}` pair in
     * that key order, serialized exactly as this method's retired hand-rolled
     * body did, so minted tokens are byte-identical to the pre-delegation
     * shape — the equivalence is pinned by `JwtKernelParityTest`.
     *
     * @param array<string, mixed> $payload Token claims to encode (never empty:
     *                                      both public mint paths stamp the
     *                                      reserved claims before arriving here,
     *                                      and the kernel refuses an empty set)
     *
     * @return string Encoded JWT token
     *
     * @example
     * ```php
     * $token = $this->encode(['sub' => 'user-123', 'exp' => time() + 3600]);
     * ```
     */
    private function encode(array $payload): string
    {
        return Jwt::create($payload, $this->secretKey);
    }

    /**
     * Decode and validate JWT token.
     *
     * Delegates to the shared {@see Jwt::verify()} kernel — the canonical
     * decode order (segment count → header JSON with `JSON_THROW_ON_ERROR`
     * and canonical-unpadded base64url → alg/typ pin BEFORE any signature
     * work → `hash_equals` HMAC check → payload object, string keys only)
     * now lives there once for the whole estate, shared verbatim with
     * phlix-hub. Rejections arrive as
     * {@see \Phlix\Shared\Security\JwtException} (reasons `malformed`,
     * `alg-unexpected`, `signature-mismatch`); the only caller,
     * {@see self::validateToken()}, catches `\Exception` and maps every
     * rejection to null exactly as it did for the retired kernel's
     * `\InvalidArgumentException` sites, so the observable validation
     * behavior is unmoved.
     *
     * The kernel is stricter than the retired self-hash body on two axes,
     * both tightening-only and both pinned by `JwtHandlerTest`:
     *  - non-canonical segment spellings (`=`, `+`, `/` malleable
     *    equivalents — phlix-shared-007) are refused instead of decoded;
     *  - list-shaped and empty `{}`/`[]` header/payload segments are refused
     *    as `malformed` (phlix-shared-031) instead of dying at the claim
     *    gates downstream.
     * No token this server or the hub ever MINTED rides either shape
     * (both always encode canonical unpadded base64url objects), so live
     * credentials are unaffected — verified by the pre-flip parity proof.
     *
     * @param string $token JWT token string to decode
     *
     * @return array<string, mixed> Decoded token payload
     *
     * @throws \Phlix\Shared\Security\JwtException When the token is malformed,
     *         the header lies about alg/typ, or the signature does not verify
     *
     * @example
     * ```php
     * $payload = $this->decode($token);
     * ```
     */
    private function decode(string $token): array
    {
        return Jwt::verify($token, $this->secretKey)->payload;
    }
}
