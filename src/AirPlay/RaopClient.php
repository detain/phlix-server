<?php

/**
 * Phlix media server component: AirPlay.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\AirPlay;

use Phlix\Common\Logger\StructuredLogger;

/**
 * RAOP (Real-Time Audio Protocol) client for AirPlay audio streaming.
 *
 * RAOP uses RTSP over HTTP (port 7000) for control commands:
 * - ANNOUNCE: Set up stream with audio format and encryption info
 * - RECORD: Start recording/streaming audio
 * - FLUSH: Pause or reset playback
 * - TEARDOWN: Close the session
 *
 * @since 0.12.0
 */
class RaopClient
{
    /**
     * TCP connect bound for the RTSP control socket (seconds). This bound
     * existed from the start; it only covers fsockopen() itself.
     */
    public const CONNECT_TIMEOUT_SECONDS = 5;

    /**
     * Post-connect read bound (seconds) [S-server-devices-05]. Before this
     * existed, fwrite()+fread() after a successful connect could block
     * forever on a host that accepts and then stalls — the connect timeout
     * does not apply to reads. Enforced with stream_set_timeout(); the
     * stall-after-connect regression pin measures it firing.
     */
    public const READ_TIMEOUT_SECONDS = 5;

    /** @var string Device hostname or IP */
    private string $deviceHost;

    /** @var int Device RAOP port */
    private int $deviceRaopPort;

    /** @var StructuredLogger|null Optional logger */
    private ?StructuredLogger $logger;

    /** @var int Post-connect read bound in seconds */
    private int $readTimeoutSeconds;

    /**
     * @param string            $deviceHost   Device hostname or IP
     * @param int               $deviceRaopPort RAOP port (from _raop._tcp.local)
     * @param StructuredLogger|null $logger   Optional logger
     * @param int|null          $readTimeoutSeconds Optional override of the
     *        post-connect read bound (null = READ_TIMEOUT_SECONDS). Exposed
     *        so the stall-after-connect pin can measure a small bound.
     */
    public function __construct(
        string $deviceHost,
        int $deviceRaopPort,
        ?StructuredLogger $logger = null,
        ?int $readTimeoutSeconds = null,
    ) {
        if ($readTimeoutSeconds !== null && $readTimeoutSeconds < 1) {
            throw new \InvalidArgumentException('RAOP read timeout must be at least 1 second');
        }

        $this->deviceHost = $deviceHost;
        $this->deviceRaopPort = $deviceRaopPort;
        $this->logger = $logger;
        $this->readTimeoutSeconds = $readTimeoutSeconds ?? self::READ_TIMEOUT_SECONDS;
    }

    /**
     * Build the ANNOUNCE payload for stream setup.
     *
     * Includes the Apple-Challenge and audio format parameters.
     * Uses plain RTP for unencrypted streaming (no FairPlay DRM).
     *
     * @param string $audioUrl    HLS or direct audio URL
     * @param string $contentType MIME type (e.g., 'audio/mp4', 'audio/aac')
     * @param int    $duration   Content duration in seconds (0 if unknown)
     *
     * @return string ANNOUNCE request body
     *
     * @since 0.12.0
     */
    public function buildAnnouncePayload(string $audioUrl, string $contentType, int $duration): string
    {
        $appInfo = $this->buildAppleChallenge();

        $body = sprintf(
            "ANNOUNCE * RTSP/1.0\r\n" .
            "Content-Type: application/sdp\r\n" .
            "Apple-Challenge: %s\r\n" .
            "Client-Info: <php>\r\n\r\n" .
            "v=0\r\n" .
            "o=- %d 0 IN IP4 %s\r\n" .
            "s=Phlix AirPlay\r\n" .
            "c=IN IP4 %s\r\n" .
            "t=0 0\r\n" .
            "m=audio 0 RTP/AVP 96\r\n" .
            "a=rtpmap:96 mpeg4-generic/%d\r\n" .
            "a=fmtp:96 streamtype=5; profile-level-id=64; config=%s\r\n",
            base64_encode($appInfo),
            time(),
            $this->deviceHost,
            $this->deviceHost,
            44100,
            $this->buildAudioConfig($contentType)
        );

        return $body;
    }

    /**
     * Drive a real RTSP ANNOUNCE exchange with the device.
     *
     * Takes the request produced by {@see buildAnnouncePayload()}, completes
     * its header block with the mandatory RTSP fields (CSeq, optional
     * Session, Content-Length) and writes it to the device's RAOP control
     * port through `sendRaw()`. The caller may treat a stream as live ONLY
     * when this reports an HTTP-success ack; the session fails loud with an
     * explicit `unsupported` state otherwise (Device-002 — claiming
     * `streaming` after a byte-less stub was worse than an error).
     *
     * @param string $request Full ANNOUNCE request (request line, headers, blank line, SDP body)
     *
     * @return array{acked: bool, status: int} `status` is the RTSP reply code, 0 when no status line arrived
     *
     * @since 1.5.0
     */
    public function announce(string $request): array
    {
        $cseq = $this->getNextCSeq();
        $sessionId = $this->getSessionId();

        $headerEnd = strpos($request, "\r\n\r\n");
        $head = $headerEnd === false ? rtrim($request) : substr($request, 0, $headerEnd);
        $body = $headerEnd === false ? '' : substr($request, $headerEnd + 4);

        $complete = $head . "\r\n" . "CSeq: {$cseq}\r\n";

        if ($sessionId !== '') {
            $complete .= "Session: {$sessionId}\r\n";
        }

        $complete .= 'Content-Length: ' . (string)strlen($body) . "\r\n\r\n" . $body;

        $status = $this->parseRtspStatus($this->sendRaw($complete));

        return ['acked' => $status === 200, 'status' => $status];
    }

    /**
     * Drive a real RTSP RECORD exchange with the device.
     *
     * Sends `RECORD * RTSP/1.0` (with the same header set the other control
     * commands carry) over the RAOP control port and reports whether the
     * device acked it with 200. Like {@see announce()}, a stream may be
     * claimed streaming only on an ack (Device-002).
     *
     * @return array{acked: bool, status: int} `status` is the RTSP reply code, 0 when no status line arrived
     *
     * @since 1.5.0
     */
    public function record(): array
    {
        $cseq = $this->getNextCSeq();
        $sessionId = $this->getSessionId();

        $request = "RECORD * RTSP/1.0\r\n" .
            "CSeq: {$cseq}\r\n" .
            "Apple-Challenge: " . base64_encode($this->buildAppleChallenge()) . "\r\n" .
            "Client-Info: <php>\r\n";

        if ($sessionId !== '') {
            $request .= "Session: {$sessionId}\r\n";
        }

        $request .= "\r\n";

        $status = $this->parseRtspStatus($this->sendRaw($request));

        return ['acked' => $status === 200, 'status' => $status];
    }

    /**
     * Drive a real RTSP TEARDOWN exchange with the device.
     *
     * Closes the RAOP session on a device that acked a stream setup. Like the
     * other control exchanges the verdict is the device's RTSP status line:
     * `acked` is true only on a 200 (Device-002 — no byte-less ceremony).
     *
     * @return array{acked: bool, status: int} `status` is the RTSP reply code, 0 when no status line arrived
     *
     * @since 1.5.0
     */
    public function teardown(): array
    {
        $cseq = $this->getNextCSeq();
        $sessionId = $this->getSessionId();

        $request = "TEARDOWN * RTSP/1.0\r\n" .
            "CSeq: {$cseq}\r\n" .
            "Apple-Challenge: " . base64_encode($this->buildAppleChallenge()) . "\r\n" .
            "Client-Info: <php>\r\n";

        if ($sessionId !== '') {
            $request .= "Session: {$sessionId}\r\n";
        }

        $request .= "\r\n";

        $status = $this->parseRtspStatus($this->sendRaw($request));

        return ['acked' => $status === 200, 'status' => $status];
    }

    /**
     * Send FLUSH command to reset playback position.
     *
     * @param int $rtpTime RTP timestamp to flush to (0 = beginning)
     *
     * @return array<string, mixed> Response data including CSeq and session
     *
     * @since 0.12.0
     */
    public function flush(int $rtpTime): array
    {
        $cseq = $this->sendRtspCommand('FLUSH', [], $rtpTime);

        return [
            'cseq' => $cseq,
            'rtp_time' => $rtpTime,
            'status' => 'flushed',
        ];
    }

    /**
     * Get RTP sync information from the device.
     *
     * @return array<string, mixed> RTP info including port and latency
     *
     * @since 0.12.0
     */
    public function getRtpInfo(): array
    {
        $cseq = $this->sendRtspCommand('GET_PARAMETER', ['RTP-Info' => 'rtsp://localhost/stream']);

        return [
            'cseq' => $cseq,
            'latency_ms' => $this->getLatency(),
            'device_host' => $this->deviceHost,
        ];
    }

    /**
     * Get the current playback latency.
     *
     * @return int Latency in milliseconds
     *
     * @since 0.12.0
     */
    public function getLatency(): int
    {
        // Default latency for AirPlay devices is typically around 220ms
        // This can be negotiated during ANNOUNCE
        return 220;
    }

    /**
     * Send an RTSP command to the device.
     *
     * @param string $method   RTSP method (ANNOUNCE, RECORD, FLUSH, TEARDOWN)
     * @param array<string, string> $headers Additional headers
     * @param int    $rtpTime  RTP timestamp for timing-sensitive commands
     *
     * @return int CSeq number from response
     */
    private function sendRtspCommand(string $method, array $headers = [], int $rtpTime = 0): int
    {
        $cseq = $this->getNextCSeq();
        $sessionId = $this->getSessionId();

        $request = "{$method} * RTSP/1.0\r\n" .
            "CSeq: {$cseq}\r\n" .
            "Apple-Challenge: " . base64_encode($this->buildAppleChallenge()) . "\r\n" .
            "Client-Info: <php>\r\n";

        if ($sessionId !== '') {
            $request .= "Session: {$sessionId}\r\n";
        }

        foreach ($headers as $key => $value) {
            $request .= "{$key}: {$value}\r\n";
        }

        if ($rtpTime > 0) {
            $request .= "RTP-Info: seq={$rtpTime};rtptime={$rtpTime}\r\n";
        }

        $request .= "\r\n";

        $response = $this->sendRaw($request);

        return $this->parseCSeq($response);
    }

    /**
     * Send raw data to the device.
     *
     * Protected (not private) so mock-first unit tests can replace the socket
     * with a capturing double instead of dialing a real device
     * (S-server-devices-03).
     *
     * @param string $data Raw request data
     *
     * @return string Response data
     */
    protected function sendRaw(string $data): string
    {
        $host = $this->deviceHost;
        $port = $this->deviceRaopPort;

        $socket = @fsockopen($host, $port, $errno, $errstr, self::CONNECT_TIMEOUT_SECONDS);
        if ($socket === false) {
            $this->logger?->warning('RAOP: Failed to connect', [
                'host' => $host,
                'port' => $port,
                'error' => $errstr,
            ]);
            return '';
        }

        // [S-server-devices-05] The connect timeout above never bounds reads:
        // a device that accepts the TCP connection and then answers nothing
        // used to pin the worker in fread() indefinitely. Arm a read timeout
        // on the established socket and treat a timed-out read as 'no
        // answer' — callers already map an empty response to status 0 /
        // acked=false, so the fail-loud contract is unchanged.
        stream_set_timeout($socket, $this->readTimeoutSeconds);

        fwrite($socket, $data);
        $response = fread($socket, 4096);
        $timedOut = stream_get_meta_data($socket)['timed_out'] === true;
        fclose($socket);

        if ($timedOut) {
            $this->logger?->warning('RAOP: Read timed out after connect', [
                'host' => $host,
                'port' => $port,
                'timeout_seconds' => $this->readTimeoutSeconds,
            ]);
            return '';
        }

        return $response ?: '';
    }

    /**
     * Build Apple-Challenge payload for authentication.
     *
     * @return string 32-byte challenge data
     *
     * @since 0.12.0
     */
    private function buildAppleChallenge(): string
    {
        // Generate random challenge bytes (simplified - real implementation
        // uses ED25519 signature based on device certificate)
        $challenge = random_bytes(32);
        return $challenge;
    }

    /**
     * Build audio configuration string for SDP.
     *
     * @param string $contentType MIME content type
     *
     * @return string Audio configuration
     *
     * @since 0.12.0
     */
    private function buildAudioConfig(string $contentType): string
    {
        // For AAC-LC audio: profile-level-id=64, streamtype=5
        // This is a simplified config - real implementation varies by codec
        if (str_contains($contentType, 'mp4') || str_contains($contentType, 'aac')) {
            return 'mp4a.40.2'; // AAC-LC
        }

        return 'mp4a.40.5'; // HE-AAC
    }

    /** @var int CSeq counter */
    private int $cseq = 0;

    /** @var string|null Active session ID */
    private ?string $sessionId = null;

    /**
     * Get next CSeq number.
     *
     * @return int
     */
    private function getNextCSeq(): int
    {
        return ++$this->cseq;
    }

    /**
     * Get the current session ID.
     *
     * @return string Session ID or empty string if not set
     */
    private function getSessionId(): string
    {
        return $this->sessionId ?? '';
    }

    /**
     * Set the session ID after ANNOUNCE response.
     *
     * @param string $sessionId Session ID to set
     *
     * @return void
     */
    public function setSessionId(string $sessionId): void
    {
        $this->sessionId = $sessionId;
    }

    /**
     * Parse CSeq from RTSP response.
     *
     * @param string $response RTSP response
     *
     * @return int CSeq number, 0 if not found
     */
    private function parseCSeq(string $response): int
    {
        if (preg_match('/CSeq:\s*(\d+)/i', $response, $matches)) {
            return (int)$matches[1];
        }
        return 0;
    }

    /**
     * Parse the RTSP status code from a response's status line.
     *
     * The RTSP status line shares HTTP's shape (`RTSP/1.0 <code> <reason>`).
     * A missing or unparsable status line means the device never gave a
     * verdict — represented as 0 so callers treat it as NOT an ack.
     *
     * @param string $response RTSP response text
     *
     * @return int Three-digit status code, 0 when no status line arrived
     *
     * @since 1.5.0
     */
    private function parseRtspStatus(string $response): int
    {
        if (preg_match('#^RTSP/\d\.\d[ \t]+(\d{3})#', $response, $matches) === 1) {
            return (int)$matches[1];
        }

        return 0;
    }
}
