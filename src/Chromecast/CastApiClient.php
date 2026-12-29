<?php

/**
 * Phlix media server component: Chromecast.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Chromecast;

use Phlix\Common\Logger\StructuredLogger;
use Phlix\Common\Net\LanEndpointGuard;

/**
 * Chromecast local HTTP (Eureka) API client.
 *
 * Talks to the plain-HTTP setup surface Chromecast exposes on port 8009 —
 * `/setup/eureka_info` for device identity plus the dev-mode `/apps` media
 * endpoints — via JSON POSTs through PHP stream wrappers
 * ({@see self::sendHttpRequest()}).
 *
 * This is NOT the full Google Cast sender protocol: real Cast session control
 * runs over an authenticated protobuf-over-TLS channel on the same port and
 * is not implemented here. The Default Media Receiver app id (CC1AD845) is
 * used for the dev-mode media endpoints only. Responses are read through a
 * bounded stream capped at LanEndpointGuard::MAX_RESPONSE_BYTES so a hostile
 * endpoint cannot buffer an unbounded body into the worker (devices-001).
 *
 * Cast protocol reference:
 * https://developers.google.com/cast/docs/reference/chromium/
 *
 * @since 0.12.0
 */
class CastApiClient
{
    /** Default Media Receiver app ID */
    public const APP_ID_DEFAULT = 'CC1AD845';

    /** @var string Device host IP or hostname */
    private string $deviceHost;

    /** @var int Device API port */
    private int $devicePort;

    /** @var StructuredLogger|null */
    private ?StructuredLogger $logger;

    /**
     * @param string $deviceHost Device host IP or hostname
     * @param int $devicePort Device API port (default: 8009)
     * @param StructuredLogger|null $logger Optional logger instance
     *
     * @since 0.12.0
     */
    public function __construct(string $deviceHost, int $devicePort = 8009, ?StructuredLogger $logger = null)
    {
        $this->deviceHost = $deviceHost;
        $this->devicePort = $devicePort;
        $this->logger = $logger;
    }

    /**
     * Get device API version and transport ID.
     *
     * Fetches `/setup/eureka_info` to get device information including
     * name, model, and UUID.
     *
     * @return array<string, mixed> Device info array
     *
     * @since 0.12.0
     */
    public function connect(): array
    {
        $response = $this->sendHttpRequest('/setup/eureka_info', []);

        return $response;
    }

    /**
     * Launch an app by name or ID.
     *
     * Posts to `/apps/{appId}` to launch a receiver app
     * and obtain the transport ID for subsequent commands.
     *
     * @param string $appId App ID to launch (e.g., 'CC1AD845' for Default Media Receiver)
     *
     * @return array<string, mixed> Launch response with transport ID
     *
     * @since 0.12.0
     */
    public function launchApp(string $appId): array
    {
        // devices-022: encode the caller-supplied segment at the client
        // boundary. The sole caller passes the constant APP_ID_DEFAULT today,
        // but the raw splice was a path-traversal primitive waiting for the
        // next caller.
        return $this->sendHttpRequest('/apps/' . rawurlencode($appId), []);
    }

    /**
     * Get the current app sessions (media control URLs).
     *
     * @return array<string, mixed> Session info
     *
     * @since 0.12.0
     */
    public function getAppSessions(): array
    {
        return $this->sendHttpRequest('/apps', []);
    }

    /**
     * Load media into the receiver.
     *
     * Sends the media URL and content type to the Chromecast's
     * media receiver endpoint.
     *
     * @param string $mediaUrl Media URL to cast
     * @param string $mimeType MIME content type (e.g., 'application/x-mpegurl')
     * @param array<string, mixed> $metadata Optional media metadata
     *
     * @return array<string, mixed> Load response
     *
     * @since 0.12.0
     */
    public function loadMedia(string $mediaUrl, string $mimeType, array $metadata = []): array
    {
        $body = [
            'contentId' => $mediaUrl,
            'contentType' => $mimeType,
            'streamType' => 'LIVE',
        ];

        if (!empty($metadata)) {
            $body['metadata'] = $metadata;
        }

        $path = '/apps/' . self::APP_ID_DEFAULT . '/media';
        return $this->sendHttpRequest($path, $body);
    }

    /**
     * Send a media command (PLAY, PAUSE, STOP, SEEK).
     *
     * @param string $command Command to send
     * @param array<string, mixed> $params Optional command parameters
     *
     * @return array<string, mixed> Command response
     *
     * @since 0.12.0
     */
    public function sendMediaCommand(string $command, array $params = []): array
    {
        $body = array_merge(['command' => $command], $params);

        $path = '/apps/' . self::APP_ID_DEFAULT . '/media';
        return $this->sendHttpRequest($path, $body);
    }

    /**
     * Get current media status.
     *
     * @return array<string, mixed> Media status response
     *
     * @since 0.12.0
     */
    public function getMediaStatus(): array
    {
        return $this->sendHttpRequest('/apps/' . self::APP_ID_DEFAULT . '/media', []);
    }

    /**
     * Send an HTTP POST request to the Cast device API.
     *
     * Uses PHP stream wrappers (fopen()/stream_get_contents()) over the http
     * transport with a bounded read: the response is capped at
     * {@see LanEndpointGuard::MAX_RESPONSE_BYTES} and oversized bodies abort
     * rather than buffering into memory (devices-001/-035; there is no
     * max-bytes option for file_get_contents, so the fetch never used it).
     *
     * @param string $path API endpoint path
     * @param array<string, mixed> $body Request body as associative array
     *
     * @return array<string, mixed> Decoded JSON response
     *
     * @throws \RuntimeException If request fails or the response exceeds the size cap
     */
    private function sendHttpRequest(string $path, array $body = []): array
    {
        $url = sprintf('http://%s:%d%s', $this->deviceHost, $this->devicePort, $path);

        $jsonBody = empty($body) ? '' : json_encode($body);

        $this->log('debug', 'Sending HTTP request', ['url' => $url, 'body' => $body]);

        $exchange = $this->exchange($url, (string)$jsonBody);

        if ($exchange['status'] >= 400) {
            // L2: status code stays (no internal detail), device body + URL go to the log.
            $this->log('error', 'Cast API returned error status', [
                'url' => $url,
                'status' => $exchange['status'],
                'body' => substr($exchange['body'], 0, 200),
            ]);
            throw new \RuntimeException('Cast API returned HTTP ' . $exchange['status']);
        }

        $decoded = json_decode($exchange['body'], true);
        if (json_last_error() !== JSON_ERROR_NONE) {
            $this->log('warning', 'Failed to decode JSON response', [
                'error' => json_last_error_msg(),
                'response' => substr($exchange['body'], 0, 200),
            ]);
            return [];
        }

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * Transport seam (S-server-devices-17 r2): POST $jsonBody to the Cast
     * endpoint and hand back the raw status line code plus the bounded body.
     * The stream context, fopen, bounded read, size-cap refusal and their
     * constant-message throws are carried here verbatim from their former
     * inline seat in sendHttpRequest() — the extraction is behavior-neutral
     * and exists so the unit doubles can pin the success arms (status
     * mapping, JSON decode) without opening any socket.
     *
     * @return array{status: int, body: string}
     *
     * @throws \RuntimeException When the transport legs fail
     */
    protected function exchange(string $url, string $jsonBody): array
    {
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => [
                    'Content-Type: application/json',
                    'Accept: application/json',
                ],
                'content' => $jsonBody,
                'timeout' => LanEndpointGuard::FETCH_TIMEOUT_SECONDS,
                'ignore_errors' => true,
            ],
        ]);

        // Pre-declared empty: PHP 8.5 deprecates the implicitly created
        // predefined local $http_response_header the fopen below populates
        // (HttpInstaller-proven idiom). [PHP 8.5 wave]
        /** @var list<string>|null $http_response_header */
        $http_response_header = [];
        $handle = @fopen($url, 'rb', false, $context);

        if ($handle === false) {
            // L2: the thrown message reaches API clients via the controller's
            // catch — never embed the internal LAN URL or PHP stream noise.
            // Constant message out, full detail to the log.
            $error = error_get_last();
            $this->log('error', 'Cast API request failed', [
                'url' => $url,
                'reason' => $error['message'] ?? 'Unknown error',
            ]);
            throw new \RuntimeException('Cast API request failed');
        }

        // Bounded read (devices-001 FUZZ clause): pull one byte past the cap so
        // an over-limit body is detectable, then refuse it. $http_response_header
        // is populated by the fopen above.
        $response = @stream_get_contents($handle, LanEndpointGuard::MAX_RESPONSE_BYTES + 1);
        fclose($handle);

        if (!is_string($response)) {
            $error = error_get_last();
            $this->log('error', 'Cast API response read failed', [
                'url' => $url,
                'reason' => $error['message'] ?? 'Unknown error',
            ]);
            throw new \RuntimeException('Cast API request failed');
        }

        if (strlen($response) > LanEndpointGuard::MAX_RESPONSE_BYTES) {
            // L2: constant message out; the URL and observed size go to the log.
            $this->log('error', 'Cast API response exceeded size cap', [
                'url' => $url,
                'cap' => LanEndpointGuard::MAX_RESPONSE_BYTES,
            ]);
            throw new \RuntimeException('Cast API response exceeded size cap');
        }

        // Parse response headers to check status
        $responseHeaders = $http_response_header;

        return ['status' => $this->extractStatusCode($responseHeaders), 'body' => $response];
    }

    /**
     * Extract HTTP status code from response headers.
     *
     * @param array<string> $headers Response headers
     *
     * @return int HTTP status code (default 0 if not found)
     */
    private function extractStatusCode(array $headers): int
    {
        foreach ($headers as $header) {
            if (preg_match('/HTTP\/\d\.\d\s+(\d{3})/', $header, $matches)) {
                return (int)$matches[1];
            }
        }
        return 0;
    }

    /**
     * Log a message if logger is available.
     *
     * @param string $level Log level (debug, info, warning, error)
     * @param string $message Message to log
     * @param array<string, mixed> $context Context data
     *
     * @return void
     */
    private function log(string $level, string $message, array $context = []): void
    {
        if ($this->logger === null) {
            return;
        }

        $formatted = 'CastApiClient: ' . $message;
        match ($level) {
            'debug' => $this->logger->debug($formatted, $context),
            'info' => $this->logger->info($formatted, $context),
            'warning' => $this->logger->warning($formatted, $context),
            'error' => $this->logger->error($formatted, $context),
            default => $this->logger->info($formatted, $context),
        };
    }
}
