<?php

/**
 * Phlix media server component: Middleware.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Server\Http\Middleware;

use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Server\Http\Response;

/**
 * Applies repo-wide security headers to every HTTP response.
 *
 * Adds:
 *  - X-Content-Type-Options: nosniff
 *  - X-Frame-Options: from {@see SecurityHeadersPolicy::frameOptions()}
 *    (settings key `security.frame_options`, default SAMEORIGIN — the value
 *    this class hardcoded before the key existed; NONE omits the header)
 *  - Strict-Transport-Security with max-age from
 *    {@see SecurityHeadersPolicy::hstsMaxAgeSeconds()} (settings key
 *    `security.hsts_max_age_seconds`, default 1 year + includeSubDomains),
 *    emitted ONLY under a trustworthy public-scheme signal — the deploy knob
 *    {@see self::ENV_PUBLIC_SCHEME} (S-http-27, finding phlix-server-http-032;
 *    see {@see self::hstsSignalTrustworthy()} for the arms)
 *  - Content-Security-Policy scoped to the SPA (`script-src 'self'` — never
 *    `'unsafe-inline'`, with an opt-in per-request nonce for the SPA shell's
 *    inline bootstrap block; `style-src 'self' 'unsafe-inline'` — inline STYLE
 *    is deliberate, the SPA applies theme tokens as per-element inline styles
 *    via `el.style.setProperty()`, and element style attributes are exactly
 *    what `'unsafe-inline'` in `style-src` governs; `media-src`/`worker-src
 *    'self' blob:` so hls.js can attach its MSE `blob:` object URL and spawn
 *    its transmux Web Worker; frame-ancestors SAMEORIGIN so the SPA can embed
 *    itself but no external domain can)
 *
 * Called from {@see \Phlix\Server\Workerman\HttpHandler} after CORS decoration
 * on every response that passes through the Workerman entrypoint — dispatched
 * replies through {@see self::decorate()}, and the raw early exits (static
 * files, the CSRF 403) through {@see self::headerValues()}, which is the SAME
 * value set and the SAME caller-wins guards, so no reply can leave undecorated
 * by being built outside the app's `Response`. (The historical second caller —
 * the pre-S171 CGI front controller `public/index.php` — no longer exists;
 * this handler is the sole production entry.)
 *
 * @package Phlix\Server\Http\Middleware
 */
final class SecurityHeaders
{
    /**
     * Deploy knob declaring this server's PUBLIC URL scheme (S-http-27,
     * finding phlix-server-http-032): `https` = a TLS front terminates
     * encryption in front of the workers (the nginx/HAProxy-over-loopback
     * posture every estate host runs); `http` = a genuinely plain-text
     * front, which suppresses the Strict-Transport-Security default.
     * Values are trimmed and case-folded like the other env word knobs.
     */
    public const ENV_PUBLIC_SCHEME = 'PHLIX_PUBLIC_SCHEME';

    /** @var SecurityHeadersPolicy Per-response effective values (one-second memoised live reads) */
    private SecurityHeadersPolicy $policy;

    /**
     * @param SecurityHeadersPolicy|null $policy Settings-backed values; NULL
     *        (the pre-W4 construction shape) emits the historical hardcoded
     *        pair — SAMEORIGIN + max-age=31536000 — because a policy built
     *        without a store answers exactly those shipped constants.
     */
    public function __construct(?SecurityHeadersPolicy $policy = null)
    {
        $this->policy = $policy ?? new SecurityHeadersPolicy();
    }

    /**
     * The security header SET to add to a reply, given what it already carries.
     *
     * The single source both decoration paths consume: {@see self::decorate()}
     * applies it to the app's `Response`, and the raw-Workerman early exits in
     * {@see \Phlix\Server\Workerman\HttpHandler} apply it through
     * `Response::header()` — identical values, identical caller-wins guards,
     * one definition (minors M-SERVER-50).
     *
     * @param array<string, string> $existing Header map of the reply about to
     *                                        be decorated (only its KEYS are
     *                                        consulted, case-insensitively).
     *
     * @return array<string, string> Headers to set, in emission order.
     */
    public function headerValues(array $existing): array
    {
        $out = [];

        // Guard: don't overwrite an existing value (caller wins). HTTP header
        // names are case-insensitive (RFC 9110 SS4.2) and Response::header() keys
        // by the exact case it was handed, so the lookup must be case-insensitive
        // too — a caller that set 'content-security-policy' (lowercase) still
        // "wins", and decorating on top of it would ship two CSPs (browsers
        // enforce the UNION of all policies, so the weaker-looking duplicate key
        // silently changes semantics). Mirrors Response::asHeadReply()'s
        // strcasecmp scan.
        if (!HeaderMap::has($existing, 'X-Content-Type-Options')) {
            $out['X-Content-Type-Options'] = 'nosniff';
        }

        // X-Frame-Options via the policy's CLOSED value set — frameOptions()
        // can only return DENY, SAMEORIGIN or the NONE sentinel; NONE omits
        // the legacy header (the always-on CSP frame-ancestors 'self' below
        // is what modern browsers obey either way — see the policy's
        // DO-NOT-EXPOSE note for why the CSP itself is not settings-backed).
        $frameOptions = $this->policy->frameOptions();
        if ($frameOptions !== SecurityHeadersPolicy::NONE && !HeaderMap::has($existing, 'X-Frame-Options')) {
            $out['X-Frame-Options'] = $frameOptions;
        }

        // HSTS: emitted with the policy's clamped max-age + the fixed
        // includeSubDomains suffix (not configurable by design — a shorter
        // subdomain pin needs its own structured key, not a raw header box),
        // and only when the deployment's public-scheme signal is trustworthy
        // — S-http-27 replaced the old always-on arm (whose comment falsely
        // claimed "only on secure connections") with the
        // {@see self::hstsSignalTrustworthy()} gate. A caller that sets its
        // own Strict-Transport-Security still wins either way; the gate
        // governs ONLY the decorator's default. max-age=0 remains the
        // standard clear-the-pin signal.
        if (
            !HeaderMap::has($existing, 'Strict-Transport-Security')
            && self::hstsSignalTrustworthy()
        ) {
            $out['Strict-Transport-Security']
                = 'max-age=' . $this->policy->hstsMaxAgeSeconds() . '; includeSubDomains';
        }

        // CSP: restrictive by default. script-src is 'self' only — inline SCRIPT
        // is never whitelisted wholesale; the SPA shell opts into a per-request
        // nonce instead (see contentSecurityPolicy()'s $scriptNonce argument).
        // style-src CARRIES 'unsafe-inline' on purpose: the SPA themes by
        // setting CSS custom properties through el.style.setProperty(), which
        // lands in element style attributes — the exact construct 'unsafe-inline'
        // in style-src permits. frame-ancestors 'self' lets the SPA embed its
        // own pages but blocks clickjacking from external iframes. base-uri
        // 'self' (not NONE — the SPA shell resolves relative asset URLs against
        // its own origin) restricts injected <base> tags to same-origin.
        //
        // Guard: a caller that already set its own CSP wins. The SPA shell
        // ({@see \Phlix\Server\WebPortal\Controllers\SharedUiController}) does
        // exactly this — it serves an inline bootstrap `<script>` and sets a CSP
        // carrying a per-request `'nonce-…'` so the inline block executes
        // without weakening `script-src` to `'unsafe-inline'`.
        if (!HeaderMap::has($existing, 'Content-Security-Policy')) {
            $out['Content-Security-Policy'] = self::contentSecurityPolicy();
        }

        return $out;
    }

    /**
     * Apply security headers to a response.
     *
     * @param Response $response The response to decorate (mutated in place).
     *
     * @return Response The same response (for chaining).
     */
    public function decorate(Response $response): Response
    {
        foreach ($this->headerValues($response->headers) as $name => $value) {
            $response->header($name, $value);
        }

        return $response;
    }

    /**
     * Whether the deployment's public-scheme signal permits the default
     * Strict-Transport-Security emission (S-http-27, finding
     * phlix-server-http-032 — the knob arm; the plan text sanctions picking
     * the config knob over threading X-Forwarded-Proto through the handler).
     *
     * Resolved per response from {@see self::ENV_PUBLIC_SCHEME}:
     *  - `https` → the operator declares TLS termination in front of the
     *    workers: emit (the estate posture — HAProxy/nginx over loopback).
     *  - `http`  → the operator declares a plain-text front: NEVER emit the
     *    default. RFC 6797-compliant browsers must ignore STS received on a
     *    non-secure transport, so the header is inert for them — but
     *    non-compliant embedded clients (LAN media renderers, older TV
     *    stacks) can pin on plain text, which is the harm the finding names.
     *  - unset/empty → undeclared deployment keeps the byte-identical legacy
     *    emission: suppression requires a POSITIVE plain-text declaration,
     *    so no un-migrated install loses a header it ships today (the
     *    pre-knob default is pinned independently by
     *    SecurityHeadersCaseInsensitiveGuardTest and
     *    HttpHandlerFastPathDecorationTest).
     *  - anything else → junk: one-line HTTP-channel warning, answered like the
     *    unset
     *    case — a typo must never silently change security-header behavior.
     *
     * DISCLOSED RESIDUAL: the finding's stronger per-request shape — honoring
     * X-Forwarded-Proto only from TRUSTED_PROXIES — cannot reach this class
     * from inside its locked surface: the decorator is ONE memoised instance
     * per worker and both entries ({@see self::decorate()},
     * {@see self::headerValues()}) receive only the response, never the
     * request. Threading the request-side trust signal through
     * {@see \Phlix\Server\Workerman\HttpHandler} is a separate locked-file
     * change; the knob is the arm this step implements.
     */
    private static function hstsSignalTrustworthy(): bool
    {
        $raw = getenv(self::ENV_PUBLIC_SCHEME);
        if (!is_string($raw)) {
            return true;
        }

        $scheme = strtolower(trim($raw));
        if ($scheme === '' || $scheme === 'https') {
            return true;
        }
        if ($scheme === 'http') {
            return false;
        }

        LoggerFactory::get(LogChannels::HTTP)->warning(sprintf(
            'SecurityHeaders: %s="%s" is neither https nor http; using the undeclared default (emit)',
            self::ENV_PUBLIC_SCHEME,
            str_replace(["\r", "\n"], ' ', $scheme),
        ));

        return true;
    }

    /**
     * Build the repo-wide Content-Security-Policy header value.
     *
     * This is the single source of truth for the CSP so the default (applied by
     * {@see decorate()}) and any per-request variant (e.g. the SPA shell, which
     * needs a script nonce for its inline bootstrap block) stay in lock-step.
     *
     * `media-src`/`worker-src` both allow `'self' blob:` so browser HLS playback
     * works: hls.js drives an MSE `blob:` object URL on the `<video>` element and
     * spins up a `blob:`-sourced transmux Web Worker. Without these a strict
     * browser rejects the load with `MEDIA_ELEMENT_ERROR: Media load rejected by
     * URL safety check`, blocking ALL HLS/transcoded playback.
     *
     * `style-src` deliberately carries `'unsafe-inline'`: the SPA applies theme
     * tokens by writing CSS custom properties through `el.style.setProperty()`,
     * which produces element-level inline styles — the construct this keyword
     * governs. `script-src` correspondingly has NO `'unsafe-inline'`; inline
     * script only ever runs under a per-request nonce (the `$scriptNonce`
     * argument), so the CSP retains its XSS value where it matters.
     *
     * `img-src` explicitly allowlists the two TMDB image CDN hosts
     * (`https://image.tmdb.org` and `https://tmdb.org`) — with no wildcard — so
     * poster/backdrop/cast artwork served directly from TMDB (i.e. not yet locally
     * cached) renders instead of being blocked by the default `'self'` policy. This
     * is a documented stopgap; once the generic image caching/loader work
     * (updates.md #47 / S71-S73) proxies all remote artwork through our own origin,
     * the explicit TMDB hosts should be removed. See the inline `TODO` at the
     * `img-src` directive below.
     *
     * DO-NOT-EXPOSE LAW (W4): nothing in this string is ever plumbed to a
     * settings key. `media-src`/`worker-src 'self' blob:` may not be dropped
     * (hls.js MSE playback + its transmux Web Worker die without them — every
     * transcoded stream estate-wide), and `style-src 'unsafe-inline'` may not
     * be dropped either (the token-theme surface writes CSS custom properties
     * via el.style.setProperty(), which lands in element style attributes).
     * A free-form CSP text box would let one admin PUT break playback for
     * everyone with a value no schema could validate; if any directive ever
     * becomes operator-tunable it must be a STRUCTURED key with a closed
     * value set per the frame_options precedent — and the force-inject
     * fallback (blob: trio) must stay non-negotiable in code.
     *
     * `connect-src` carries `'self'` plus, when the caller passes a
     * request-derived host, `ws://<host> wss://<host>`: the watch-party
     * WebSocket lives on a SEPARATE port (:8097) from the HTTP workers
     * (:8096), and `'self'` matches scheme+host+PORT — without the explicit
     * ws allowance every browser refused the SPA's SyncPlay socket, silently
     * breaking watch parties on the server's own portal. The source is
     * portless ON PURPOSE: CSP source expressions without a port match any
     * port on that host, which is exactly right here because the HTTP worker
     * process that renders the shell cannot see the WS worker's RESOLVED port
     * (`start.php` re-binds it from env after the HTTP worker captured its
     * config snapshot — pinning `:8097` would lie on any `PHLIX_WS_PORT`
     * install). The host is the request's own validated Host header — never a
     * reflected Origin — so the allowance can only ever name the origin the
     * browser is already talking to over HTTP, never an attacker-chosen one
     * (a blanket `ws:` is, and stays, unacceptable).
     *
     * @param string|null $scriptNonce Optional cryptographically-random nonce.
     *                                  When non-empty, `'nonce-<value>'` is added
     *                                  to `script-src` so a single matching inline
     *                                  `<script nonce="<value>">` may execute. The
     *                                  caller MUST emit the identical nonce on the
     *                                  inline tag in the same response.
     * @param string|null $webSocketHost Optional portless host for the `ws://`/
     *                                  `wss://` connect-src allowance — only ever
     *                                  fed from {@see self::webSocketHostFromHeader()}
     *                                  so it is pre-validated. NULL (or empty)
     *                                  emits the historical bare `connect-src 'self'`.
     * @param string|null $extraWebSocketOrigin Optional operator-pinned socket
     *                                  origin (LW-077-a `PHLIX_WS_URL`). Re-validated
     *                                  against the closed `ws(s)://host[:port]`
     *                                  grammar here; added to `connect-src` only
     *                                  when valid AND its host is not already
     *                                  covered by the portless `$webSocketHost`
     *                                  source. Invalid or redundant input emits
     *                                  the historical source list unchanged.
     *
     * @return string The full CSP header value.
     */
    public static function contentSecurityPolicy(
        ?string $scriptNonce = null,
        ?string $webSocketHost = null,
        ?string $extraWebSocketOrigin = null
    ): string {
        $scriptSrc = "'self'";
        if ($scriptNonce !== null && $scriptNonce !== '') {
            $scriptSrc .= " 'nonce-" . $scriptNonce . "'";
        }

        $connectSrc = "connect-src 'self'";
        if ($webSocketHost !== null && $webSocketHost !== '') {
            $connectSrc .= ' ws://' . $webSocketHost . ' wss://' . $webSocketHost;
        }
        // LW-077-a: an operator-pinned socket origin (PHLIX_WS_URL, validated by
        // SharedUiController::configuredSocketBaseUrl() before it reaches here)
        // must be dial-able from the shell, but the server's CSP deliberately
        // allowlists only the request's own portless host — so the pinned
        // origin is added as an explicit source. It is RE-validated here
        // against the same closed grammar (defense-in-depth: this method is
        // shared, and a failed parse must emit the historical source list,
        // never an attacker-influenced one), and skipped when its host equals
        // $webSocketHost — the portless source already covers every port on
        // that host, so a same-host pin would only duplicate the allowance.
        $pinned = self::validatedSocketOriginSource($extraWebSocketOrigin);
        if (
            $pinned !== null
            && ($webSocketHost === null || $webSocketHost === '' || $pinned['host'] !== $webSocketHost)
        ) {
            $connectSrc .= ' ' . $pinned['source'];
        }
        $connectSrc .= '; ';

        // img-src explicitly allowlists the TMDB image CDN hosts so poster/backdrop/
        // cast artwork served directly from TMDB (not yet locally cached) renders
        // instead of being blocked by the default `'self'` policy. No wildcard — only
        // the two known TMDB hosts are named.
        // TODO(updates.md #47 / S71-S73): stopgap allowlist. Remove the explicit TMDB
        //   hosts once the generic image caching/loader work proxies all remote
        //   artwork through our own origin.
        return "default-src 'self'; script-src " . $scriptSrc . "; "
            . "style-src 'self' 'unsafe-inline'; "
            . "img-src 'self' data: blob: https://image.tmdb.org https://tmdb.org; "
            . "font-src 'self'; " . $connectSrc
            . "media-src 'self' blob:; worker-src 'self' blob:; "
            . "frame-ancestors 'self'; base-uri 'self'";
    }

    /**
     * Validate a raw Host header into a CSP-safe portless ws source host.
     *
     * Grammar (closed set, mirrors what a browser can dial): RFC hostname
     * labels `[a-z0-9-]` joined by dots, or a bracketed IPv6 literal. Any
     * port suffix is stripped (the connect-src source is deliberately
     * portless — see contentSecurityPolicy()). Returns null for anything
     * that fails the grammar: a failed parse must emit the historical bare
     * `connect-src 'self'`, never a guessed or attacker-influenced source.
     */
    public static function webSocketHostFromHeader(?string $hostHeader): ?string
    {
        if ($hostHeader === null) {
            return null;
        }

        $host = strtolower(trim($hostHeader));
        if ($host === '' || strlen($host) > 253) {
            return null;
        }

        if (str_starts_with($host, '[')) {
            // Bracketed IPv6 literal: take the bracketed part, validate chars.
            $end = strpos($host, ']');
            if ($end === false) {
                return null;
            }
            $literal = substr($host, 1, $end - 1);
            if ($literal === '' || preg_match('/^[0-9a-f:.]+$/', $literal) !== 1) {
                return null;
            }

            return '[' . $literal . ']';
        }

        // Strip any :port suffix before validating.
        $colon = strpos($host, ':');
        if ($colon !== false) {
            $host = substr($host, 0, $colon);
        }

        $label = '[a-z0-9]([a-z0-9\-]*[a-z0-9])?';
        if (
            $host === ''
            || preg_match('/^' . $label . '(\.' . $label . ')*$/', $host) !== 1
        ) {
            return null;
        }

        return $host;
    }

    /**
     * Validate an operator-pinned socket origin into a CSP `connect-src`
     * source pair (host + verbatim-cased source string), or null.
     *
     * Grammar is the SAME closed set `SharedUiController::configuredSocketBaseUrl()`
     * accepts (`ws://`/`wss://` host with optional in-range port, no path,
     * query or userinfo) — re-checked here because `contentSecurityPolicy()`
     * is a shared primitive and must never splice an unvalidated string into
     * a header. Hosts are lower-cased: CSP source matching is
     * case-insensitive and the portless same-host allowance it may collide
     * with is built from a lower-cased Host header.
     *
     * @return array{source: string, host: string}|null
     */
    private static function validatedSocketOriginSource(?string $origin): ?array
    {
        if ($origin === null) {
            return null;
        }

        $candidate = trim($origin);
        if (
            $candidate === ''
            || preg_match(
                '#^(wss?)://([A-Za-z0-9._-]+|\[[0-9A-Fa-f:.]+\])(?::([0-9]{1,5}))?$#',
                $candidate,
                $parts
            ) !== 1
        ) {
            return null;
        }
        if (
            $parts[2][0] === '['
            && filter_var(substr($parts[2], 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) === false
        ) {
            return null;
        }

        $port = $parts[3] ?? '';
        if ($port !== '' && ((int) $port < 1 || (int) $port > 65535)) {
            return null;
        }

        return [
            'source' => $parts[1] . '://' . strtolower($parts[2]) . ($port === '' ? '' : ':' . $port),
            'host' => strtolower($parts[2]),
        ];
    }
}
