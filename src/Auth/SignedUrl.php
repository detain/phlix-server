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
use Phlix\Shared\Security\Base64Url;

/**
 * Mints and verifies short-lived, HMAC-signed URLs for the byte-serving /
 * streaming endpoints that a `<video>`, `<img>`, `<audio>`, e-reader or native
 * media player requests WITHOUT being able to attach an `Authorization: Bearer`
 * header.
 *
 * Those endpoints (`/media/{id}/stream`, `/hls/**`, `/dash/**`, book
 * read/cover/download, audiobook read/stream, photo thumbnail/full) cannot sit
 * behind the JSON {@see \Phlix\Server\Http\Middleware\AuthMiddleware} because a
 * media element / e-reader supplies no header. They were therefore reachable by
 * anyone who knew the (UUID) id. A signed URL closes that gap: the now-gated
 * JSON detail endpoints — which DO require a signed-in user — mint a URL carrying
 * `?exp=<unix-seconds>&sig=<base64url-hmac>`; {@see \Phlix\Server\Http\Middleware\SignedUrlMiddleware}
 * (and the inline guard in {@see \Phlix\Server\Http\FastPath\PreRouterFastPaths::serveMediaStream()})
 * recompute the HMAC and reject anything missing, tampered, or expired.
 *
 * The signature covers a *canonical resource* (see {@see self::canonicalResource()})
 * plus the expiry, never the runtime query params (image `w`/`h`/`fit`, audiobook
 * `chapter`/`offset`) so a client may vary those freely without re-signing. For
 * HLS/DASH the resource is the per-job directory prefix (`/hls/{job}`), so ONE
 * token authorises the master playlist and every sub-playlist/segment under it.
 *
 * The signing key is read from the environment (so it survives restarts and is
 * shared across both HTTP entry points without DI wiring, mirroring how
 * {@see \Phlix\Common\Container\Providers\AuthServicesProvider} reads
 * `JWT_SECRET`). When `PHLIX_SIGNED_URL_SECRET` is unset it is derived from
 * `JWT_SECRET` via a domain-separated HMAC so a leaked stream token can never be
 * replayed as — or brute-forced against — a real JWT, and vice-versa.
 *
 * S-auth-15: the JWT-derived fallback now REFUSES the shipped default sentinel
 * (`AuthServicesProvider::DEFAULT_JWT_SECRET` — a public value) at the mint
 * site itself, so entry points that never boot the worker (bin/phlix, the
 * scan/match CLI scripts, container builders) fail loud instead of signing
 * publicly-forgeable stream URLs. `start.php`'s boot-time
 * `assertSecretConfigured()` stays the paired serving-process defense. The new
 * env surface is the explicit dev opt-in `PHLIX_SIGNED_URL_ALLOW_DEV_DEFAULT`
 * ({@see self::ALLOW_DEV_DEFAULT_ENV}; bool grammar of
 * {@see \Phlix\Common\Env\EnvConfig::bool()} — unset means default-deny). The
 * test harness keeps the historical fallback, same exemption the boot guard
 * uses (see {@see self::isTestEnvironment()}).
 *
 * @package Phlix\Auth
 * @since 0.44.0
 */
final class SignedUrl
{
    /** Default token lifetime in seconds (6 hours) when none is configured. */
    public const DEFAULT_TTL = 21600;

    /**
     * Version/domain tag baked into every HMAC message. Bump to invalidate all
     * outstanding tokens (e.g. if the scheme ever changes) without rotating the
     * secret.
     */
    private const VERSION = 'phlix-signed-url-v1';

    /**
     * Query parameter that carries the profile a token is bound to. Present only on
     * tokens minted for a profile; its value is covered by the HMAC.
     */
    public const PROFILE_PARAM = 'pid';

    /**
     * Env knob name for the explicit dev opt-in that lets {@see self::fromEnv()}
     * mint from the shipped default sentinel in a real (non-test) process.
     * Read with the repo bool grammar (1/true/yes/on); UNSET means refuse —
     * default-deny. New in S-auth-15.
     */
    public const ALLOW_DEV_DEFAULT_ENV = 'PHLIX_SIGNED_URL_ALLOW_DEV_DEFAULT';

    /** Process-wide instance built from the environment by {@see self::fromEnv()}. */
    private static ?self $shared = null;

    /**
     * @param string $secret     HMAC signing key (>= 1 byte; callers supply a
     *                           high-entropy value via {@see self::fromEnv()}).
     * @param int    $defaultTtl Token lifetime in seconds used by {@see self::mint()}
     *                           when no per-call TTL is given.
     */
    public function __construct(
        private readonly string $secret,
        private readonly int $defaultTtl = self::DEFAULT_TTL,
    ) {
    }

    /**
     * Returns the memoised, environment-configured signer.
     *
     * Reads `PHLIX_SIGNED_URL_SECRET` (preferred) else derives a key from
     * `JWT_SECRET` (domain-separated), and `PHLIX_SIGNED_URL_TTL` for the
     * lifetime. Both HTTP entry points and every minting controller share this
     * single instance so signatures verify regardless of which worker/process
     * minted them.
     *
     * @throws \RuntimeException in a real (non-test) process when the derived
     *                           key would come from the shipped default JWT
     *                           sentinel and no explicit dev opt-in
     *                           ({@see self::ALLOW_DEV_DEFAULT_ENV}) was given
     *                           — fail loud at the mint site, S-auth-15.
     */
    public static function fromEnv(): self
    {
        if (self::$shared instanceof self) {
            return self::$shared;
        }

        $secret = (string) (getenv('PHLIX_SIGNED_URL_SECRET') ?: '');
        if ($secret === '') {
            $jwtSecret = (string) (getenv('JWT_SECRET')
                ?: \Phlix\Common\Container\Providers\AuthServicesProvider::DEFAULT_JWT_SECRET);
            // S-auth-15 defense-in-depth: refuse the publicly-known sentinel at
            // the MINT SITE, not only at boot. The unguarded CLI / container-
            // builder entry points never reach start.php's
            // assertSecretConfigured() and would otherwise sign stream URLs
            // with a key anyone can compute. The test harness keeps the
            // historical fallback — same exemption the boot guard uses.
            $violation = self::mintSecretViolation(
                $jwtSecret,
                EnvConfig::bool(self::ALLOW_DEV_DEFAULT_ENV),
            );
            if ($violation !== null && !self::isTestEnvironment()) {
                throw new \RuntimeException($violation);
            }
            // Domain-separate from the JWT key: signed-URL tokens and JWTs must
            // never be interchangeable even when only JWT_SECRET is configured.
            $secret = hash_hmac('sha256', self::VERSION, $jwtSecret);
        }

        $ttlEnv = getenv('PHLIX_SIGNED_URL_TTL');
        $ttl = is_string($ttlEnv) && ctype_digit($ttlEnv) && (int) $ttlEnv > 0
            ? (int) $ttlEnv
            : self::DEFAULT_TTL;

        return self::$shared = new self($secret, $ttl);
    }

    /**
     * The mint-site secret policy as a pure function — the testable seam that
     * mirrors {@see \Phlix\Common\Container\Providers\AuthServicesProvider::secretViolation()}
     * for the JWT-derived signing key.
     *
     * Scope is deliberately the SENTINEL only (the literal shipped default):
     * placeholder and length tiers stay the boot guard's law for JWTs, while
     * the sentinel is the one value from which an unguarded CLI is guaranteed
     * to derive a publicly-forgeable stream-URL key. The explicit opt-in knob
     * `PHLIX_SIGNED_URL_ALLOW_DEV_DEFAULT` (bool grammar of
     * {@see \Phlix\Common\Env\EnvConfig::bool()}) silences the refusal for
     * knowingly-local tooling.
     *
     * @param string $jwtSecret The JWT secret the signing key would derive from.
     * @param bool   $devOptIn  Whether the explicit dev opt-in knob is truthy.
     *
     * @return string|null The refusal message, or null when minting is allowed.
     */
    public static function mintSecretViolation(string $jwtSecret, bool $devOptIn = false): ?string
    {
        if ($devOptIn) {
            return null;
        }

        $sentinel = \Phlix\Common\Container\Providers\AuthServicesProvider::DEFAULT_JWT_SECRET;
        if ($jwtSecret === $sentinel) {
            return 'SignedUrl::fromEnv() refuses to derive its HMAC signing key from the shipped '
                . "default JWT-secret sentinel (\"{$sentinel}\"): the value is public, so every "
                . 'stream URL minted from it is forgeable by anyone. Set PHLIX_SIGNED_URL_SECRET '
                . '(preferred) or a real JWT_SECRET; knowingly-local tooling may opt in with '
                . self::ALLOW_DEV_DEFAULT_ENV . '=1 (accepted truthy spellings: 1/true/yes/on).';
        }

        return null;
    }

    /**
     * Same test-harness detection as the boot secret guard
     * ({@see \Phlix\Common\Container\Providers\AuthServicesProvider::assertSecretConfigured()}):
     * under PHPUnit (or PHLIX_ENV=test) the sentinel fallback stays available
     * so the suite — which exports no secrets at all — keeps running. A real
     * process (server boot, bin/phlix, scan/match scripts) has none of these
     * markers and gets the mint-site refusal.
     */
    private static function isTestEnvironment(): bool
    {
        return getenv('PHLIX_ENV') === 'test'
            || defined('PHPUNIT_COMPOSER_INSTALL')
            || defined('__PHPUNIT_PHAR__');
    }

    /**
     * Drops the memoised {@see self::fromEnv()} instance. Test-only — lets a
     * test set env vars and observe a freshly-derived key.
     */
    public static function resetSharedForTesting(): void
    {
        self::$shared = null;
    }

    /** The configured default token lifetime in seconds. */
    public function defaultTtl(): int
    {
        return $this->defaultTtl;
    }

    /**
     * Normalises a request path to the resource the signature is bound to.
     *
     * HLS/DASH playback fans a single playable URL out into many sibling
     * requests (master playlist → variant playlists → segments), so the token
     * is scoped to the per-job directory: every path under `/hls/{job}` or
     * `/dash/{job}` collapses to that prefix and verifies against one signature.
     * The DVR timeshift buffer (SV-3.1 f) is the same shape — one `buffer.m3u8`
     * playlist plus `seg_NNNNN.ts` segments under `/livetv/timeshift/{session}`,
     * so it collapses to that per-session prefix too, letting one signed playlist
     * URL authorise every segment request beneath it. (The single-file DVR
     * recording stream `/livetv/recording/{id}/stream` has no sub-segments and
     * stays bound to its exact path.) Every other endpoint is bound to its exact
     * path.
     *
     * @param string $path Request path (no query string).
     */
    public function canonicalResource(string $path): string
    {
        // Bind to the path only — never the runtime query params (image w/h/fit,
        // audiobook chapter/offset, and the exp/sig pair itself). The verifier
        // sees Request::$path (already query-less), so stripping here keeps both
        // sides computing the HMAC over the same string.
        $path = explode('?', $path, 2)[0];

        if (preg_match('#^(/(?:hls|dash)/[^/]+|/livetv/timeshift/[^/]+)(?:/.*)?$#', $path, $m) === 1) {
            return $m[1];
        }

        return $path;
    }

    /**
     * Computes the base64url HMAC signature for a path at a given expiry.
     *
     * Deterministic (no clock read) so it is trivially testable and so the
     * verifier can recompute it exactly.
     *
     * When a profile id is given, it is folded into the signed message as an extra
     * line, so a token minted for one profile cannot be replayed under another
     * `pid`, or with `pid` removed. Without one the message is byte-identical to the
     * pre-profile scheme, so tokens minted before the field existed still verify.
     *
     * @param string      $path      Request path (no query string).
     * @param int         $exp       Absolute expiry as a Unix timestamp (seconds).
     * @param string|null $profileId Profile the token is bound to, or null for none.
     */
    public function signature(string $path, int $exp, ?string $profileId = null): string
    {
        $message = self::VERSION . "\n" . $this->canonicalResource($path) . "\n" . $exp;
        if ($profileId !== null) {
            $message .= "\n" . self::PROFILE_PARAM . '=' . $profileId;
        }
        $raw = hash_hmac('sha256', $message, $this->secret, true);

        return self::base64UrlEncode($raw);
    }

    /**
     * True when a profile id is safe to fold into a signed token: the same
     * character set as a profile UUID, so it can never carry a newline or any other
     * byte that could make two different messages collide.
     *
     * @param string $profileId Candidate profile id.
     */
    public static function isValidProfileId(string $profileId): bool
    {
        // \z, not $: PCRE's $ also matches before a trailing newline, so "p1\n" would pass.
        return preg_match('/^[A-Za-z0-9-]{1,64}\z/', $profileId) === 1;
    }

    /**
     * Appends a fresh `exp`/`sig` token to a path, returning a signed URL.
     *
     * Preserves any existing query string (e.g. a photo thumbnail's `w`/`h`),
     * appending with `&` when one is present and `?` otherwise.
     *
     * @param string   $path      Path to sign, optionally already carrying a query string.
     * @param int|null $ttl       Lifetime in seconds; defaults to the configured TTL.
     * @param int|null $now       Override "now" (Unix seconds) — test seam; defaults to time().
     * @param string|null $profileId Profile to bind the token to (a `pid` parameter
     *                            is appended and signed). Null mints an unbound token.
     *
     * @return string The path with `exp`/`sig` (and, when bound, `pid`) query
     *                parameters appended.
     *
     * @throws \InvalidArgumentException When a profile id is given that is not a
     *                                   safe UUID-shaped token: an unbound token is
     *                                   never minted in its place.
     */
    public function mint(string $path, ?int $ttl = null, ?int $now = null, ?string $profileId = null): string
    {
        // '' is the codebase's "no profile" spelling (see RequestContext readers).
        $profileId = $profileId === '' ? null : $profileId;
        if ($profileId !== null && !self::isValidProfileId($profileId)) {
            throw new \InvalidArgumentException('Signed URL profile id is not a safe token.');
        }

        $now ??= time();
        $ttl = ($ttl !== null && $ttl > 0) ? $ttl : $this->defaultTtl;
        $exp = $now + $ttl;

        // Preserve any existing query string in the returned URL while signing
        // only the path (the signature must match the query-less Request::$path
        // the verifier recomputes against).
        [$pathOnly, $existingQuery] = array_pad(explode('?', $path, 2), 2, '');
        $sig = $this->signature($pathOnly, $exp, $profileId);
        $query = ($existingQuery !== '' ? $existingQuery . '&' : '') . 'exp=' . $exp . '&sig=' . $sig;
        if ($profileId !== null) {
            $query .= '&' . self::PROFILE_PARAM . '=' . $profileId;
        }

        return $pathOnly . '?' . $query;
    }

    /**
     * Re-mints a fresh `exp`/`sig` on an INTERNAL artwork URL so a response never
     * carries an already-expired signature.
     *
     * Artwork poster URLs are minted at SCAN/enrich time with a bounded TTL and
     * STORED verbatim in `media_items.metadata_json`, so a few hours after a scan
     * every stored signature is expired. Clients that fetch artwork WITHOUT a
     * session (the console TUI's `<img>`/PosterLoader) rely on the signature — not
     * a Bearer/cookie — so an expired one yields HTTP 401 and a blank poster. Every
     * server exit point that emits a shaped `poster_url`/`poster_srcset` runs the
     * value through this helper so the signature is always fresh on the way out.
     *
     * Only INTERNAL relative artwork URLs — `/api/v1/artwork/{id}?size=…` (with or
     * without a stale `exp`/`sig`) — are re-signed. Any existing `exp`/`sig` (and
     * any other stray query params) are stripped and a fresh token is minted over
     * `/api/v1/artwork/{id}?size={size}`. Absolute `http(s)` covers (TMDB, AniList,
     * …), empty strings and `null` are returned UNCHANGED — external URLs are never
     * signed.
     *
     * S449: the size is taken from the RAW query bytes and re-minted ONLY when the
     * captured value is byte-identical to its urldecoded form. A value that decodes
     * to something else (any `%XX` escape, a `+`, a double-encoding) is NOT a plain
     * size — it is either hostile payload bytes that survived an encoder upstream or
     * drift waiting to happen — and the whole URL passes through UNTOUCHED, its
     * stale signature inert (the serving gate 401s it). That refusal is the fix:
     * decoding here and re-emitting the result raw would mint a VALIDLY SIGNED URL
     * around a `"`/`'`/`<`/`>` breakout that the emission guards only ever see in
     * its encoded (safe) form — a guard-before-decode bypass, and `mint()` signs
     * the path only, so nothing downstream can tell the difference. Legitimate
     * traffic is unaffected: real sizes (`original`, `logo`, `w{N}`) are plain
     * bytes, decode is a no-op on them, and they re-mint exactly as before.
     *
     * @param string|null $url Candidate poster/artwork URL.
     * @return string|null Re-signed internal artwork URL, or the input unchanged.
     */
    public static function refreshArtworkUrl(?string $url): ?string
    {
        if ($url === null || $url === '') {
            return $url;
        }

        // Only INTERNAL relative artwork URLs are re-signed; everything else
        // (absolute http(s) covers, data: URIs, blanks) passes through untouched.
        if (!str_starts_with($url, '/api/v1/artwork/')) {
            return $url;
        }

        [$path, $query] = array_pad(explode('?', $url, 2), 2, '');
        // Path must be exactly /api/v1/artwork/{id} (single path segment id).
        if (preg_match('#^/api/v1/artwork/[^/?]+$#', $path) !== 1) {
            return $url;
        }

        // S449: extract the size from the RAW bytes — never through parse_str(),
        // whose decode would feed `mint()` re-encoded breakouts (see the docblock).
        // The value cannot contain `&` (the class excludes it), so one match per
        // pair is well-defined; the FIRST `size=` pair is the one whose bytes the
        // caller stored first. Empty capture = no descriptor = passthrough.
        $size = null;
        if (
            preg_match('/(?:^|&)size=([^&]*)/', $query, $m) === 1
            && $m[1] !== ''
            && $m[1] === urldecode($m[1])
        ) {
            $size = $m[1];
        }
        if ($size === null) {
            // Not a size-bearing artwork URL, or its raw bytes are not their own
            // decoded form — leave the URL exactly as-is, signature and all.
            return $url;
        }

        // Strip any stale exp/sig (and other stray params); re-mint over the
        // canonical `{path}?size={size}` so the descriptor the client asked for
        // survives while the signature is fresh. The guard above guarantees these
        // bytes pass through `urldecode()` unchanged, so nothing is decoded here
        // and re-emitted raw — the minted bytes ARE the stored bytes.
        return self::fromEnv()->mint($path . '?size=' . $size);
    }

    /**
     * Re-mints every INTERNAL artwork URL inside a `poster_srcset` value while
     * leaving each width descriptor intact.
     *
     * The stored srcset has the form `"<url> 185w, <url> 500w"` (descriptors are
     * the trailing `w`-width token). Each URL is re-signed via
     * {@see self::refreshArtworkUrl()} — internal artwork URLs get a fresh
     * signature, external/blank URLs pass through untouched — and the `<width>w`
     * descriptor is preserved unchanged. `null`/empty pass through.
     *
     * @param string|null $srcset Candidate `poster_srcset` value.
     * @return string|null Srcset with internal artwork URLs re-signed, descriptors intact.
     */
    public static function refreshArtworkSrcset(?string $srcset): ?string
    {
        if ($srcset === null || $srcset === '') {
            return $srcset;
        }

        $out = [];
        foreach (explode(',', $srcset) as $candidate) {
            $trimmed = trim($candidate);
            if ($trimmed === '') {
                continue;
            }

            // Split on the LAST space: the URL carries no spaces, the descriptor
            // (e.g. "500w") is the trailing token. A bare URL (no descriptor) is
            // re-signed as-is.
            $sp = strrpos($trimmed, ' ');
            if ($sp === false) {
                $out[] = self::refreshArtworkUrl($trimmed);
                continue;
            }

            $url = substr($trimmed, 0, $sp);
            $descriptor = substr($trimmed, $sp + 1);
            $out[] = self::refreshArtworkUrl($url) . ' ' . $descriptor;
        }

        return implode(', ', $out);
    }

    /**
     * Verifies a request's `exp`/`sig` against the (canonicalised) path.
     *
     * Returns true only when the signature is well-formed, matches the recomputed
     * HMAC (constant-time {@see hash_equals()}), and has not expired. A null/blank
     * or non-numeric component fails closed.
     *
     * The caller passes the request's `pid` query value (or null when absent). A
     * token minted with a profile only verifies when the same `pid` is supplied, and
     * a token minted without one only verifies when it is absent: stripping or
     * swapping `pid` changes the signed message, so neither can be used to escape a
     * profile binding.
     *
     * @param string      $path      Request path (no query string).
     * @param string|null $exp       The `exp` query parameter (Unix seconds, as a string).
     * @param string|null $sig       The `sig` query parameter (base64url HMAC).
     * @param int|null    $now       Override "now" (Unix seconds) — test seam; defaults to time().
     * @param string|null $profileId The `pid` query parameter, or null when absent.
     */
    public function verify(string $path, ?string $exp, ?string $sig, ?int $now = null, ?string $profileId = null): bool
    {
        if ($sig === null || $sig === '' || $exp === null || !ctype_digit($exp)) {
            return false;
        }
        if ($profileId !== null && !self::isValidProfileId($profileId)) {
            return false;
        }

        $now ??= time();
        $expInt = (int) $exp;
        if ($expInt < $now) {
            return false;
        }

        return hash_equals($this->signature($path, $expInt, $profileId), $sig);
    }

    /**
     * URL-safe, unpadded base64 (RFC 4648 §5) — keeps the signature clean inside
     * a query string without percent-encoding.
     */
    private static function base64UrlEncode(string $raw): string
    {
        return Base64Url::encode($raw);
    }
}
