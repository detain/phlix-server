<?php

/**
 * Phlix media server component: LiveTv.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\LiveTv;

/**
 * Redacts credential-bearing query parameters from stream URLs bound for log context.
 *
 * Provider stream URLs routinely carry access tokens in their query string
 * (`http://provider.example/live/1.ts?token=...` style hls/iptv endpoints), and
 * those must not land in the log (finding phlix-server-stream-037). This extends
 * the posture M3UParser::acceptsStreamUrl() already applies to its own log line
 * ("Only scheme/host are logged — playlist URLs routinely carry provider tokens
 * in the query string and those must not land in the log") to the log lines
 * where the full URL is genuinely useful for debugging.
 *
 * The redaction shape mirrors the estate's existing log-only idiom,
 * SyncPlayAuthMiddleware::redactTokenQuery(), generalised from the single
 * `token` parameter to a closed list of common credential names.
 *
 * LOG-ONLY by contract: never apply this to a value that will be dialed —
 * the scrubbed URL would 401 at the provider.
 */
final class StreamUrlScrubber
{
    /**
     * Query parameter names whose values are credentials, matched lowercase
     * after percent-decoding the name. Closed list on purpose: anything not
     * named here is left byte-identical.
     *
     * @var list<string>
     */
    private const SECRET_PARAMS = [
        'token',
        'access_token',
        'id_token',
        'refresh_token',
        'api_key',
        'apikey',
        'key',
        'secret',
        'client_secret',
        'password',
        'passwd',
        'pass',
        'auth',
        'authorization',
        'sig',
        'signature',
    ];

    /**
     * Replace the values of secret-bearing query parameters with
     * `[redacted]`, leaving scheme, host, path, non-secret parameters and the
     * fragment otherwise untouched.
     *
     * @param string $url the provider stream URL, raw
     * @return string the same URL with every secret parameter value redacted
     */
    public static function scrub(string $url): string
    {
        $queryStart = strpos($url, '?');

        if ($queryStart === false) {
            return $url;
        }

        $head = substr($url, 0, $queryStart + 1);
        $queryAndFragment = substr($url, $queryStart + 1);

        $fragment = '';
        $fragmentStart = strpos($queryAndFragment, '#');

        if ($fragmentStart !== false) {
            $fragment = substr($queryAndFragment, $fragmentStart);
            $queryAndFragment = substr($queryAndFragment, 0, $fragmentStart);
        }

        $parts = explode('&', $queryAndFragment);

        foreach ($parts as $index => $part) {
            $equalsPos = strpos($part, '=');

            if ($equalsPos === false) {
                continue;
            }

            $name = substr($part, 0, $equalsPos);

            if (self::isSecretParam($name)) {
                $parts[$index] = $name . '=[redacted]';
            }
        }

        return $head . implode('&', $parts) . $fragment;
    }

    /**
     * Whether a raw (possibly percent-encoded) parameter name denotes one of
     * the closed-list credential names.
     */
    private static function isSecretParam(string $rawName): bool
    {
        $decoded = urldecode($rawName);

        if ($decoded === '') {
            return false;
        }

        return in_array(strtolower($decoded), self::SECRET_PARAMS, true);
    }
}
