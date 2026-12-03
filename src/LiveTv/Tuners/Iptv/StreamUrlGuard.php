<?php

/**
 * Phlix media server component: Iptv.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\LiveTv\Tuners\Iptv;

use Phlix\Common\Net\SsrfGuard;

/**
 * Safety jail for IPTV stream/playlist URLs coming from M3U content.
 *
 * M3U playlist bodies are THIRD-PARTY, ROTATING content: even a playlist URL
 * an operator configured benignly can serve hostile entries on the next
 * fetch. Entries flow straight into `ffmpeg -i <url>` (Recorder) and into
 * player-facing tune responses, so an unchecked `file:///etc/passwd` becomes
 * a file-read exfiltration into the DVR and an unchecked literal
 * `http://169.254.169.254/...` becomes an SSRF tunnel into cloud metadata.
 *
 * ## The always-on jail (applied in EVERY posture)
 *
 * 1. **Scheme jail:** only `http` and `https` may ever be tuned. Everything
 *    else (`file://`, `gopher://`, `udp://`, …) is rejected at parse time AND
 *    again at tune time (playlist content can change between the two).
 * 2. **Literal-host deny-list:** a URL whose host is an IP literal pointing at
 *    loopback (127/8, ::1), the "this network"/unspecified block (0/8, ::), or
 *    link-local incl. the 169.254.169.254 metadata endpoint (169.254/16,
 *    fe80::/10) is refused — after collapsing IPv4-mapped/NAT64 IPv6 forms via
 *    {@see SsrfGuard::embeddedIpv4()} so `::ffff:127.0.0.1` cannot smuggle.
 *
 * ## Lenient posture (`$strict = false`) — deliberate opt-down only
 *
 * 3. **LAN stays legal:** RFC1918/tailnet IPTV servers behind a hostname (or a
 *    private literal) are NOT denied here. This is the explicit opt-down for
 *    operators who intentionally run private IPTV servers on the LAN. It
 *    tolerates the DNS-rebinding hole: a PUBLIC hostname that resolved
 *    benignly at one moment can rebind to loopback/link-local/metadata the
 *    next, and this posture performs no resolution, so it cannot see the jump.
 *
 * ## Strict posture (`$strict = true`) — THE SHIPPED POLICY DEFAULT
 *
 * Delegates the full {@see SsrfGuard::assertPublicUrl()} treatment — blocking
 * DNS resolution plus the complete private-range deny-list, overridable per
 * operator via `PHLIX_SSRF_ALLOW_CIDRS`. This closes the rebind window above
 * and is what the product ships: `iptv.strict_stream_policy` in
 * config/livetv.php defaults to TRUE, so every playlist/stream host is
 * resolved and vetted to a public-only address unless the operator
 * deliberately opts down to the lenient posture. Note the SsrfGuard placement
 * law: strict performs a BLOCKING DNS lookup, so it is only suitable where
 * tunes happen off the media-serving hot path (the tuner-driver entry points
 * already are).
 *
 * The guard API itself stays MODE-EXPLICIT: the static methods' own `$strict`
 * parameter keeps its `false` default so every call site states its posture
 * (all product consumers thread the config value through); the shipped policy
 * default lives in config/livetv.php, not in the parameter default.
 *
 * No host-name allowlist is attempted: rotating CDN hostnames are the norm for
 * IPTV providers and any such list would either be empty in practice or push
 * operators into disabling the module.
 *
 * ## Redirects are re-jailed at EVERY hop ({@see self::assertRedirectTarget()})
 *
 * A jail-clean URL is only clean for the request it was judged for: its FIRST
 * response can be a 302 to `file:///etc/passwd` or to the metadata IP, and an
 * auto-followed redirect (stream-context `follow_location`) never passes the
 * hop target through this guard at all — the response body of an intermediate
 * 2xx looks just as hostile as a direct dial. Fetchers therefore must dial
 * with `follow_location => 0` and, for every redirect response, resolve the
 * raw Location value against the URL that produced it
 * ({@see self::redirectLocationFromResponse()} for the header extraction),
 * re-jail it with {@see self::assertRedirectTarget()}, and only then dial the
 * next hop — same posture (lenient/strict) as the entry URL.
 *
 * @since 2.3.0
 */
final class StreamUrlGuard
{
    /**
     * Address blocks that are NEVER a legitimate IPTV stream target, in any
     * mode. Deliberately narrower than SsrfGuard's full deny-list — see the
     * policy docblock for why RFC1918 is excluded from this default jail.
     *
     * @var list<string>
     */
    public const DENIED_CIDRS = [
        '0.0.0.0/8',      // "this network" / unspecified
        '127.0.0.0/8',    // loopback
        '169.254.0.0/16', // link-local incl. 169.254.169.254 cloud metadata
        '::1/128',        // IPv6 loopback
        '::/128',         // IPv6 unspecified
        'fe80::/10',      // IPv6 link-local
    ];

    /**
     * Assert a stream/playlist URL satisfies the jail, throwing otherwise.
     *
     * @param string $url   Candidate URL from playlist content or device config.
     * @param bool   $strict When true, additionally require the URL resolve
     *                       (via DNS) to public-only addresses
     *                       ({@see SsrfGuard::assertPublicUrl()}).
     *
     * @throws \RuntimeException With a specific, log-safe reason when refused.
     *
     * @return void
     */
    public static function assertTunable(string $url, bool $strict = false): void
    {
        $scheme = strtolower((string) (parse_url($url, PHP_URL_SCHEME) ?? ''));

        if ($scheme !== 'http' && $scheme !== 'https') {
            throw new \RuntimeException(sprintf(
                'Stream URL rejected: scheme "%s" is not allowed (only http/https may be tuned).',
                $scheme === '' ? 'none' : $scheme
            ));
        }

        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            throw new \RuntimeException('Stream URL rejected: URL contains no host.');
        }

        // Strip an IPv6 literal's brackets (parse_url keeps them).
        if (str_starts_with($host, '[') && str_ends_with($host, ']')) {
            $host = substr($host, 1, -1);
        }

        // Literal-host jail: evaluated on the collapsed IPv4 form so IPv4-mapped
        // / NAT64 spellings of loopback/link-local cannot smuggle past.
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $effective = SsrfGuard::embeddedIpv4($host) ?? $host;
            if (SsrfGuard::ipMatchesAnyCidr($effective, self::DENIED_CIDRS)) {
                throw new \RuntimeException(sprintf(
                    'Stream URL rejected: host "%s" is a loopback/link-local/unspecified address.',
                    $host
                ));
            }
        }

        if (!$strict) {
            return;
        }

        try {
            SsrfGuard::assertPublicUrl($url);
        } catch (\InvalidArgumentException $e) {
            throw new \RuntimeException('Stream URL rejected under strict policy: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Convenience predicate wrapping {@see self::assertTunable()}; returns
     * false instead of throwing. Use at parse time, where a refused entry is
     * dropped (not fatal); use the assert form at tune time.
     */
    public static function isTunable(string $url, bool $strict = false): bool
    {
        try {
            self::assertTunable($url, $strict);
            return true;
        } catch (\RuntimeException) {
            return false;
        }
    }

    /**
     * A log-safe reason string for a refusal (null when the URL passes).
     *
     * Kept separate from logging decisions at the call sites so the message
     * stays out of the exception-vs-return contract debates.
     */
    public static function refusalReason(string $url, bool $strict = false): ?string
    {
        try {
            self::assertTunable($url, $strict);
            return null;
        } catch (\RuntimeException $e) {
            return $e->getMessage();
        }
    }

    /**
     * Redirect status codes whose Location target fetchers must re-jail and
     * re-dial. 304 and other 3xx shapes carry no followable target.
     *
     * @var list<int>
     */
    public const REDIRECT_STATUSES = [301, 302, 303, 307, 308];

    /**
     * The FINAL status code carried by a raw HTTP wrapper header list (the
     * `wrapper_data` entry of {@see stream_get_meta_data()}), or 0 when no
     * status line is present. This parses the headers themselves rather than
     * trusting `$meta['http']['response_code']`, which PHP does not populate
     * for error statuses fetched with `ignore_errors=true` — the exact shape
     * the redirect re-jail fetches with. With several status lines the last
     * one wins.
     *
     * @param array<array-key, mixed> $wrapperData
     */
    public static function responseStatus(array $wrapperData): int
    {
        return self::finalStatusAndLocation($wrapperData)[0];
    }

    /**
     * Extract the followable redirect target from a raw HTTP wrapper header
     * list (the `wrapper_data` entry of {@see stream_get_meta_data()}).
     *
     * Returns the RAW (unresolved) Location value when the final status line
     * is one of {@see self::REDIRECT_STATUSES} and carries a non-empty
     * Location header; null for every final response (2xx body, 304, or a
     * location-less 3xx — nothing to follow). With several status lines (an
     * informational 1xx prelude) the last one wins and any Location seen
     * before it is discarded. The response's own base URL is not known here,
     * so the raw value still needs {@see self::assertRedirectTarget()}.
     *
     * @param array<array-key, mixed> $wrapperData
     */
    public static function redirectLocationFromResponse(array $wrapperData): ?string
    {
        [$status, $location] = self::finalStatusAndLocation($wrapperData);

        if (!in_array($status, self::REDIRECT_STATUSES, true)) {
            return null;
        }

        return $location;
    }

    /**
     * One pass over a wrapper header list: the final status line wins and
     * resets any Location captured before it; the first Location after the
     * winning status line is kept.
     *
     * @param array<array-key, mixed> $wrapperData
     *
     * @return array{0:int,1:?string} [final status (0 = none), raw Location]
     */
    private static function finalStatusAndLocation(array $wrapperData): array
    {
        $status = 0;
        $location = null;

        foreach ($wrapperData as $header) {
            if (!is_string($header)) {
                continue;
            }
            if (preg_match('#^HTTP/\d+(?:\.\d+)?[ \t]+(\d{3})#', $header, $matches) === 1) {
                $status = (int) $matches[1];
                $location = null;
                continue;
            }
            if ($location === null && preg_match('/^location:[ \t]*(.*\S)[ \t]*$/i', $header, $matches) === 1) {
                $location = $matches[1];
            }
        }

        return [$status, $location];
    }

    /**
     * The per-hop gate: resolve one redirect Location against the URL that
     * produced it and run the FULL jail ({@see self::assertTunable()} — same
     * posture) on the resolved target before it may be dialled.
     *
     * Relative, path-absolute and scheme-relative Locations are resolved per
     * RFC 3986 (fragments dropped — a dial never uses one). A hop may never
     * smuggle a scheme the entry URL could not use: `Location:
     * file:///etc/passwd` from a perfectly clean http(s) endpoint is refused
     * here, exactly as it would be at parse time.
     *
     * @param string $fromUrl  The URL whose response carried the redirect.
     * @param string $location Raw Location header value.
     * @param bool   $strict   Forwarded to the jail (strict hops resolve too).
     *
     * @return string The absolute, jail-clean target to dial next.
     *
     * @throws \RuntimeException With a log-safe reason when the hop is refused
     *                           (or the Location/base pair is unresolvable).
     */
    public static function assertRedirectTarget(string $fromUrl, string $location, bool $strict = false): string
    {
        $raw = trim($location, " \t\r\n\0\x0B");
        if ($raw === '' || preg_match('/[\x00-\x1F\x7F]/', $raw) === 1) {
            throw new \RuntimeException(
                'Redirect hop rejected: the Location header is empty or carries control characters.'
            );
        }

        $target = self::joinRedirectUrl($fromUrl, $raw);

        try {
            self::assertTunable($target, $strict);
        } catch (\RuntimeException $e) {
            throw new \RuntimeException('Redirect hop rejected: ' . $e->getMessage(), 0, $e);
        }

        return $target;
    }

    /**
     * RFC 3986 reference resolution of a Location against the redirecting
     * URL, so relative hops become absolute URLs the jail can actually see.
     */
    private static function joinRedirectUrl(string $fromUrl, string $ref): string
    {
        $base = parse_url($fromUrl);
        if ($base === false || !isset($base['scheme'], $base['host'])) {
            throw new \RuntimeException(
                'Redirect hop rejected: the redirecting URL is not an absolute http(s) URL, '
                . 'so its Location cannot be resolved.'
            );
        }

        // Scheme-relative ("//host/x"): inherits the base scheme.
        if (str_starts_with($ref, '//')) {
            $ref = $base['scheme'] . ':' . $ref;
        }

        $parts = parse_url($ref);
        if ($parts === false) {
            throw new \RuntimeException('Redirect hop rejected: the Location header is not a parseable URL.');
        }

        if (isset($parts['scheme'])) {
            // Already absolute — pass through; the jail judges its scheme/host.
            return $ref;
        }

        $authority = $base['host'] . (isset($base['port']) ? ':' . $base['port'] : '');
        $refPath = $parts['path'] ?? '';

        if ($refPath === '') {
            // Query-only reference: keeps the base path.
            $path = $base['path'] ?? '/';
        } elseif (str_starts_with($refPath, '/')) {
            $path = $refPath;
        } else {
            $basePath = $base['path'] ?? '/';
            $dir = (($slash = strrpos($basePath, '/')) === false) ? '/' : substr($basePath, 0, $slash + 1);
            $path = self::removeDotSegments($dir . $refPath);
        }

        $url = $base['scheme'] . '://' . $authority . $path;
        if (isset($parts['query']) && $parts['query'] !== '') {
            $url .= '?' . $parts['query'];
        }

        return $url;
    }

    /**
     * Collapse "." and ".." segments of a path (RFC 3986 §5.2.4), clamped at
     * the root so a hop can never climb above the origin's path space.
     */
    private static function removeDotSegments(string $path): string
    {
        $out = [];
        $trailingSelf = false;

        foreach (explode('/', $path) as $segment) {
            if ($segment === '.') {
                $trailingSelf = true;
                continue;
            }
            if ($segment === '..') {
                $trailingSelf = true;
                for ($i = count($out) - 1; $i >= 0; $i--) {
                    if ($out[$i] !== '') {
                        array_splice($out, $i, 1);
                        break;
                    }
                }
                continue;
            }
            $out[] = $segment;
            $trailingSelf = false;
        }

        if ($trailingSelf) {
            $out[] = '';
        }

        $joined = implode('/', $out);

        return str_starts_with($joined, '/') ? $joined : '/' . $joined;
    }
}
