<?php

/**
 * Phlix media server component: ThemeMusic.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Media\Metadata\ThemeMusic;

use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Logger\StructuredLogger;

/**
 * Default {@see ThemeMusicFetcherInterface} using PHP streams.
 *
 * Mirrors {@see \Phlix\Media\Metadata\MetadataHttpClient}'s outbound approach:
 * a `file_get_contents()` GET over a verified-TLS stream context. Under the
 * server's Swoole runtime that call is transparently non-blocking — but NOT
 * because every native call is hooked: the shipped mask is
 * {@see \Phlix\Server\Runtime\SwooleRuntime}'s curated `SAFE_HOOK_NAMES`
 * allowlist (network + sleep hooks only; the catch-all mask crashed workers
 * with general-protection faults in swoole.so and is deliberately never
 * enabled). The allowlist does carry the TCP, SSL/TLS and stream-function
 * bits a network GET runs on, so this stays coroutine-friendly without a
 * bespoke async client — while local file IO stays ordinary blocking I/O by
 * that same design, and an operator override of `coroutine.hook_flags` can
 * change the mask. The HTTP status line is read from `$http_response_header`
 * (populated by the stream wrapper) so a `404` / `500` is treated as "no theme"
 * rather than caching an error page.
 *
 * Never throws: every failure path returns null.
 *
 * @since 0.66.0
 */
final class StreamThemeMusicFetcher implements ThemeMusicFetcherInterface
{
    /** Descriptive UA so the Plex archive can attribute the traffic. */
    private const USER_AGENT = 'Phlix-Server/ThemeMusic (+https://phlix.tv)';

    /**
     * Hard ceiling on the bytes this fetcher will accept from one response.
     *
     * Group-wide response-size law (finding metadata-011): every metadata HTTP
     * transport bounds the body it accepts from a single upstream call. The
     * value mirrors the estate precedent in phlix-shared's TrashGuidesProvider
     * (MAX_RESPONSE_BYTES = 33_554_432); it is also the practical ceiling for
     * a theme mp3 cached on the server. An oversized body fails the fetch as
     * null (this class's transport-failure surface), which keeps the resolver
     * from writing anything into the theme cache.
     */
    private const MAX_RESPONSE_BYTES = 33_554_432;

    private StructuredLogger $logger;

    /**
     * @param StructuredLogger|null $logger          Channel logger.
     * @param int                   $maxResponseBytes Byte cap seam (tests shrink
     *                                               it; production keeps the constant).
     */
    public function __construct(
        ?StructuredLogger $logger = null,
        private readonly int $maxResponseBytes = self::MAX_RESPONSE_BYTES,
    ) {
        $this->logger = $logger ?? LoggerFactory::get(LogChannels::MEDIA);
    }

    /**
     * @inheritDoc
     */
    #[\Override]
    public function fetch(string $url, int $timeoutSeconds): ?string
    {
        $timeout = $timeoutSeconds > 0 ? $timeoutSeconds : 8;

        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => $timeout,
                'follow_location' => 1,
                'max_redirects' => 3,
                'ignore_errors' => true,
                'header' => 'User-Agent: ' . self::USER_AGENT . "\r\nAccept: audio/mpeg,*/*",
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'allow_self_signed' => false,
            ],
        ]);

        // $http_response_header is populated by the stream wrapper in the local
        // scope of this call.
        $http_response_header = [];
        // metadata-011: read at most cap+1 bytes so a runaway upstream cannot
        // buffer unboundedly in the first place; the excess byte trips the size
        // check below and the fetch fails as a transport error, not OOM. The
        // max(1, …) clamp keeps the stream length a valid non-negative bound for
        // absurd cap values (≤ 0), where the size check rejects any body read.
        $body = @file_get_contents($url, false, $context, 0, max(1, $this->maxResponseBytes + 1));

        if ($body === false || $body === '') {
            $this->logger->debug('ThemeMusic: fetch failed or empty body', [
                'url' => $url,
                'error' => error_get_last()['message'] ?? null,
            ]);
            return null;
        }

        // metadata-011: cap+1 bytes came back, so the real body is larger than
        // the ceiling — refuse it outright (never truncated-and-cached). A null
        // here is also what keeps the resolver's cache-write branch cold.
        if (strlen($body) > $this->maxResponseBytes) {
            $this->logger->debug('ThemeMusic: fetch exceeded byte cap', [
                'url' => $url,
                'cap' => $this->maxResponseBytes,
            ]);
            return null;
        }

        $status = self::statusFromHeaders($http_response_header);
        if ($status !== 200) {
            $this->logger->debug('ThemeMusic: fetch non-200', [
                'url' => $url,
                'status' => $status,
            ]);
            return null;
        }

        return $body;
    }

    /**
     * Parse the numeric HTTP status from a `$http_response_header` array. Returns
     * 0 when no status line is present so the caller treats it as a failure.
     *
     * @param array<int, string> $headers Raw response header lines.
     */
    private static function statusFromHeaders(array $headers): int
    {
        // Redirects prepend additional status lines; the LAST `HTTP/…` line
        // reflects the final response.
        $status = 0;
        foreach ($headers as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $line, $m) === 1) {
                $status = (int) $m[1];
            }
        }
        return $status;
    }
}
