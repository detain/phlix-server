<?php

/**
 * CastStreamTargetGuard — push-target allowlist for the cast rails.
 *
 * finding phlix-server-devices-008: the DLNA play-to, Roku send and Chromecast
 * cast endpoints forwarded ANY caller-chosen absolute http(s) URL — plus raw
 * DIDL metadata — verbatim to LAN renderers. Any authenticated member could
 * make a trusted device fetch and play attacker-chosen content through a rail
 * the device trusts precisely because the SERVER picked the target. And the
 * cross-worker re-attach paths replayed the stored (possibly signed) stream
 * URL without re-minting: a session restored after the mint TTL elapsed
 * advertised a dead URL and played silence forever.
 *
 * Three laws, all pure and pre-socket:
 *
 *  1. PUSH ADMITTANCE — a media/thumbnail URL must be an absolute http(s) URL
 *     whose path lives in a server stream family AND whose authority is OWN:
 *     the configured advertise_host, the Host header the push itself arrived
 *     on (clients compose stream URLs from the origin they reached the API
 *     on — behind a proxy or port-forward that origin is not the LAN IP), or
 *     loopback. Inside that authority requirement, admission splits by
 *     family:
 *       - the signed families (the {@see SignedUrl} stream set: /hls, /dash,
 *         /livetv/timeshift, /livetv/recording, audiobook, media stream,
 *         artwork) additionally require a FRESH exp/sig (plus the pid
 *         binding when the mint carried one) that verifies against the
 *         signing key — path shape alone is not authority, the mint is. But
 *         the mint signs path+exp+pid only, NEVER the host ([r1] cure): a
 *         valid mint is necessary, not sufficient — minted bytes
 *         republished under a foreign authority (http://evil.example/hls/…)
 *         still name content the server never serves there, and are
 *         refused just like the unsigned foreign URL;
 *       - the authless /dlna/stream family is never minted, so its own-host
 *         requirement is the whole proof.
 *     A caller-chosen foreign host (http://evil.example/x) is refused with
 *     or without authentic mint bytes.
 *
 *  2. DIDL SANITATION — the play-to metadata field is written into a SOAP
 *     CurrentURIMetaData parameter and parsed by the renderer. It must be
 *     empty, or a strict inline UPnP DIDL-Lite document: bounded size, no raw
 *     NUL/CR/LF (request-line smuggling class, same law as
 *     {@see LanEndpointGuard::normalizeHttpUrl()}), no DOCTYPE/ENTITY
 *     declarations (external-entity/expansion class), well-formed root
 *     DIDL-Lite.
 *
 *  3. RESTORE RE-MINT — a stored stream URL that is an AUTHENTIC signed-family
 *     mint whose exp has passed is re-minted at restore time: same path, same
 *     surviving query bytes, same pid binding, fresh exp/sig. Forged, foreign
 *     or non-minted shapes are replayed byte-for-byte unchanged — the guard
 *     never mints for a URL the key cannot vouch for, and never rewrites a URL
 *     it did not sign (external AirPlay streams included). Availability fix,
 *     zero new authority.
 *
 * Pure helpers, zero I/O, zero sockets — every refusal is provable before a
 * renderer ever sees a frame.
 */

declare(strict_types=1);

namespace Phlix\Common\Net;

use Phlix\Auth\SignedUrl;
use Phlix\Dlna\DlnaAdvertisedHost;

/**
 * Parses and admits cast-rail push targets. Illegal shapes return null/false
 * (early exit) rather than throwing, so every caller branches uniformly.
 */
final class CastStreamTargetGuard
{
    /** Wire-text refusals (the push APIs' half-envelope {error} messages). */
    public const REFUSAL_MEDIA = 'Media URL must be a server-minted stream URL';
    public const REFUSAL_THUMBNAIL = 'Thumbnail URL must be a server-minted stream URL';
    public const REFUSAL_METADATA = 'Invalid DIDL-Lite metadata';

    /**
     * Signed stream families — admission requires a fresh key-verified mint.
     * Mirrors the {@see SignedUrl} stream endpoint set as registered in
     * Application's streaming routes (there is no bare /media/{id}/stream
     * route; the api-prefixed shape is kept defensively for minted legacy
     * forms documented on the signer).
     */
    private const SIGNED_FAMILY_PATTERNS = [
        '#^/hls/[^/]+(?:/.*)?$#',
        '#^/dash/[^/]+(?:/.*)?$#',
        '#^/livetv/timeshift/[^/]+(?:/.*)?$#',
        '#^/livetv/recording/[^/]+/stream$#',
        '#^/api/v1/audiobooks/[^/]+/(?:read|stream)$#',
        '#^/api/v1/media/[^/]+/stream$#',
        '#^/media/[^/]+/stream$#',
        '#^/api/v1/artwork/[^/]+$#',
    ];

    /** Authless own-host family — the DlnaRoutes::STREAM_TEMPLATE shape. */
    private const OWN_STREAM_PATTERN = '#^/dlna/stream/[^/]+$#';

    /** Always-trusted authorities: this box's own serving surfaces. */
    private const LOOPBACK_HOSTS = ['localhost', '127.0.0.1', '::1'];

    /** Upper bound on a renderer-facing DIDL document (bytes). */
    public const MAX_METADATA_BYTES = 16384;

    private function __construct()
    {
    }

    /**
     * May this URL be pushed to a cast device as a media/thumbnail target?
     *
     * [r1] Both stream families require an OWN authority; the signed
     * families additionally require a fresh key-verified mint. The mint
     * never covers the host, so possession of signed bytes alone cannot
     * authorize pointing a renderer at a foreign server.
     *
     * @param string $url         Caller-supplied push target.
     * @param string $requestHost Value of the push request's Host header
     *                            ('' when absent) — an own authority because
     *                            clients compose server stream URLs from the
     *                            origin they reached the API on.
     */
    public static function isPushableStreamUrl(string $url, string $requestHost = ''): bool
    {
        $normalized = LanEndpointGuard::normalizeHttpUrl($url);

        if ($normalized === null) {
            return false;
        }

        $path = parse_url($normalized, PHP_URL_PATH);

        if (!is_string($path)) {
            return false;
        }

        if (self::matchesSignedFamily($path)) {
            return self::hasFreshMint($path, $normalized) && self::hostIsOwn($normalized, $requestHost);
        }

        if (preg_match(self::OWN_STREAM_PATTERN, $path) === 1) {
            return self::hostIsOwn($normalized, $requestHost);
        }

        return false;
    }

    /**
     * Is this a legal inline DIDL-Lite document for the renderer?
     * '' (no metadata) is legal; anything else must parse strict.
     */
    public static function isAcceptableMetadata(string $metadata): bool
    {
        if ($metadata === '') {
            return true;
        }

        if (strlen($metadata) > self::MAX_METADATA_BYTES) {
            return false;
        }

        if (str_contains($metadata, "\0") || preg_match('/[\r\n]/', $metadata) === 1) {
            return false;
        }

        // DTD/ENTITY declarations are the injection surface; CDATA stays legal
        // (real clients wrap res titles in it).
        if (preg_match('/<!(DOCTYPE|ENTITY)/i', $metadata) === 1) {
            return false;
        }

        if (preg_match('#^<DIDL-Lite[\s>/]#', $metadata) !== 1) {
            return false;
        }

        return simplexml_load_string(
            $metadata,
            \SimpleXMLElement::class,
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING
        ) !== false;
    }

    /**
     * Restore-time re-mint: an authentic signed-family mint whose exp passed
     * gets a fresh exp/sig over the same bytes; every other shape is returned
     * byte-for-byte unchanged.
     */
    public static function refreshStoredUrl(string $url): string
    {
        // A corrupt stored string must never be rewritten into a fresher
        // request-line-smuggling carrier either.
        if (preg_match('/[\x00\r\n]/', $url) === 1) {
            return $url;
        }

        [$prefix, $path, $rawQuery] = self::splitUrl($url);

        if ($prefix === null || !self::matchesSignedFamily($path)) {
            return $url;
        }

        $exp = self::queryParam($rawQuery, 'exp');
        $sig = self::queryParam($rawQuery, 'sig');

        if ($exp === null || $sig === null || $sig === '' || !ctype_digit($exp)) {
            return $url;
        }

        $profileId = self::queryParam($rawQuery, SignedUrl::PROFILE_PARAM);

        $signer = SignedUrl::fromEnv();

        // Authenticity is judged AT THE MINT'S OWN EXPIRY INSTANT: a real mint
        // verifies there forever (the signature only covers path+exp+pid), a
        // forgery never does. An authentic-but-still-fresh URL replays as-is.
        if (!$signer->verify($path, $exp, $sig, (int) $exp, $profileId)) {
            return $url;
        }

        if ((int) $exp >= time()) {
            return $url;
        }

        $kept = [];

        foreach ($rawQuery === null || $rawQuery === '' ? [] : explode('&', $rawQuery) as $pair) {
            $eq = strpos($pair, '=');
            $key = $eq === false ? $pair : substr($pair, 0, $eq);

            if ($key === 'exp' || $key === 'sig' || $key === SignedUrl::PROFILE_PARAM) {
                continue;
            }

            $kept[] = $pair;
        }

        $mintPath = $path . ($kept !== [] ? '?' . implode('&', $kept) : '');

        return $prefix . $signer->mint($mintPath, null, null, $profileId);
    }

    private static function matchesSignedFamily(string $path): bool
    {
        foreach (self::SIGNED_FAMILY_PATTERNS as $pattern) {
            if (preg_match($pattern, $path) === 1) {
                return true;
            }
        }

        return false;
    }

    /**
     * Fresh key-verified mint on a signed-family path? exp/sig/pid are read
     * first-occurrence over RAW query bytes (no parse_str decode pass — the
     * S449 raw-bytes discipline); serve-time authorization remains the
     * middleware's call, this is admission only.
     */
    private static function hasFreshMint(string $path, string $normalized): bool
    {
        $queryStart = strpos($normalized, '?');
        $rawQuery = $queryStart === false ? null : substr($normalized, $queryStart + 1);

        $exp = self::queryParam($rawQuery, 'exp');
        $sig = self::queryParam($rawQuery, 'sig');
        $profileId = self::queryParam($rawQuery, SignedUrl::PROFILE_PARAM);

        return SignedUrl::fromEnv()->verify($path, $exp, $sig, null, $profileId);
    }

    private static function hostIsOwn(string $normalized, string $requestHost): bool
    {
        $host = LanEndpointGuard::hostOf($normalized);

        if ($host === null) {
            return false;
        }

        if (in_array($host, self::LOOPBACK_HOSTS, true)) {
            return true;
        }

        $own = self::bareHost(DlnaAdvertisedHost::host());

        if ($own !== '' && $host === $own) {
            return true;
        }

        if ($requestHost === '') {
            return false;
        }

        $header = self::bareHost($requestHost);

        return $header !== '' && $host === $header;
    }

    /**
     * Reduce a 'host[:port]' (or bracketed IPv6 'authority') to a lowercase
     * bare host — advertise_host and Host headers both carry the port form.
     */
    private static function bareHost(string $value): string
    {
        $host = trim($value);

        if ($host === '') {
            return '';
        }

        if (str_starts_with($host, '[')) {
            $close = strpos($host, ']');

            if ($close !== false) {
                return strtolower(substr($host, 1, $close - 1));
            }

            return strtolower(trim($host, '[]'));
        }

        $first = strpos($host, ':');

        if ($first !== false && strpos($host, ':', $first + 1) === false) {
            return strtolower(substr($host, 0, $first));
        }

        return strtolower($host);
    }

    /**
     * @return array{0: ?string, 1: string, 2: ?string} [prefix, path, rawQuery]
     *         — prefix null when the string is neither an absolute http(s)
     *         URL nor a rooted path (nothing safely re-mintable).
     */
    private static function splitUrl(string $url): array
    {
        if (preg_match('#^(https?://[^/?\#]+)(/[^?*\#]*)#i', $url, $m) === 1) {
            $prefix = $m[1];
            $path = $m[2];
            $rest = substr($url, strlen($prefix) + strlen($path));

            return [$prefix, $path, str_starts_with($rest, '?') ? substr($rest, 1) : null];
        }

        if (preg_match('#^(/[^?*\#]*)#', $url, $m) === 1) {
            $path = $m[1];
            $rest = substr($url, strlen($path));

            return ['', $path, str_starts_with($rest, '?') ? substr($rest, 1) : null];
        }

        return [null, '', null];
    }

    /**
     * First-occurrence raw query parameter, or null. Raw bytes are preserved
     * (the mint's own alphabet — digits/base64url/uuid-shaped pid — never
     * needs a decode pass). A duplicated exp/sig key keeps its FIRST pair
     * here where PHP's $_GET would keep the last — an availability edge only
     * (a self-duplicated mint could refuse while the route serves): no
     * foreign bytes ever verify, so forgery admission is not reachable.
     */
    private static function queryParam(?string $rawQuery, string $name): ?string
    {
        if ($rawQuery === null || $rawQuery === '') {
            return null;
        }

        foreach (explode('&', $rawQuery) as $pair) {
            $eq = strpos($pair, '=');
            $key = $eq === false ? $pair : substr($pair, 0, $eq);

            if ($key !== $name) {
                continue;
            }

            return $eq === false ? '' : substr($pair, $eq + 1);
        }

        return null;
    }
}
