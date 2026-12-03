<?php

/**
 * Phlix media server component: AirPlay.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\AirPlay;

use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Common\Net\CastStreamTargetGuard;

/**
 * Active AirPlay session for streaming audio to a device.
 *
 * Manages the full lifecycle of an AirPlay session:
 * - Drives ANNOUNCE then RECORD through {@see RaopClient} and only claims
 *   STATE_STREAMING once the device acked BOTH with RTSP 200 — an un-acked
 *   transport yields an explicit `unsupported` state, never a phantom stream
 *   (Device-002)
 * - Supports pause via FLUSH and resume via a fresh acked RECORD
 * - Cleans up with TEARDOWN on stop
 *
 * @since 0.12.0
 */
class AirPlaySession
{
    /** Session state: idle */
    public const STATE_IDLE = 'idle';

    /** Session state: connecting */
    public const STATE_CONNECTING = 'connecting';

    /** Session state: streaming */
    public const STATE_STREAMING = 'streaming';

    /** Session state: paused */
    public const STATE_PAUSED = 'paused';

    /** @var string Unique session identifier */
    private string $sessionId;

    /** @var AirPlayDevice Target device */
    private AirPlayDevice $device;

    /** @var RaopClient RAOP client for audio streaming */
    private RaopClient $raopClient;

    /** @var StructuredLogger Logger instance */
    private StructuredLogger $logger;

    /** @var string Current session state */
    private string $state;

    /** @var string|null Current media URL */
    private ?string $mediaUrl = null;

    /** @var string Content type of current stream */
    private string $contentType = 'audio/mp4';

    /**
     * @param string            $sessionId          Unique session identifier
     * @param AirPlayDevice     $device             Target AirPlay device
     * @param RaopClient        $raopClient         RAOP client
     * @param StructuredLogger|null $logger        Optional logger
     */
    public function __construct(
        string $sessionId,
        AirPlayDevice $device,
        RaopClient $raopClient,
        ?StructuredLogger $logger = null,
    ) {
        $this->sessionId = $sessionId;
        $this->device = $device;
        $this->raopClient = $raopClient;
        $this->logger = $logger ?? $this->createDefaultLogger();
        $this->state = self::STATE_IDLE;
    }

    /**
     * The shared MEDIA-channel logger — not a private one in a temp directory.
     *
     * The old body `mkdir()`ed a `sys_get_temp_dir()/phlix_airplay_<uniqid>`
     * directory on every construction and pointed a private `StructuredLogger`
     * at a log file inside it — a per-instance leak that survived for the life
     * of the worker. `LoggerFactory::get()` returns one cached instance per
     * channel, so the whole family shares a single logger.
     *
     * @return StructuredLogger The shared MEDIA channel logger, routed by
     *         `config/logger.php` to `.logs/app.log` and `.logs/error.log` —
     *         an install-dir destination that creates no directory.
     */
    private function createDefaultLogger(): StructuredLogger
    {
        return LoggerFactory::get(LogChannels::MEDIA);
    }

    /**
     * Start streaming audio to the device.
     *
     * Sends ANNOUNCE to set up the stream, then RECORD to begin.
     * The audio URL is typically an HLS playlist that AirPlay natively supports.
     *
     * @param string $audioUrl   Audio stream URL (HLS master playlist)
     * @param string $contentType MIME type (default: 'audio/mp4')
     * @param int    $duration   Content duration in seconds (0 if unknown)
     *
     * @return array<string, mixed> Response data with status
     *
     * @since 0.12.0
     */
    public function startStream(string $audioUrl, string $contentType = 'audio/mp4', int $duration = 0): array
    {
        $this->mediaUrl = $audioUrl;
        $this->contentType = $contentType;
        $this->state = self::STATE_CONNECTING;

        $this->logger->info('AirPlay: Starting stream', [
            'session_id' => $this->sessionId,
            'device_id' => $this->device->deviceId,
            'audio_url' => $audioUrl,
            'content_type' => $contentType,
        ]);

        try {
            // Build and send ANNOUNCE — real bytes must reach the device.
            $announcePayload = $this->raopClient->buildAnnouncePayload($audioUrl, $contentType, $duration);
            $announceAck = $this->raopClient->announce($announcePayload);
            if (!$announceAck['acked']) {
                return $this->refuseUnverifiedStream('raop_announce_not_acked');
            }

            // RECORD begins the stream; only a device ack justifies claiming it.
            $recordAck = $this->raopClient->record();
            if (!$recordAck['acked']) {
                return $this->refuseUnverifiedStream('raop_record_not_acked');
            }

            $this->state = self::STATE_STREAMING;

            $this->logger->info('AirPlay: Streaming started', [
                'session_id' => $this->sessionId,
            ]);

            return [
                'status' => 'streaming',
                'session_id' => $this->sessionId,
                'device_id' => $this->device->deviceId,
                'latency_ms' => $this->raopClient->getLatency(),
            ];
        } catch (\Throwable $e) {
            $this->logger->error('AirPlay: Failed to start stream', [
                'session_id' => $this->sessionId,
                'error' => $e->getMessage(),
            ]);
            $this->state = self::STATE_IDLE;
            throw $e;
        }
    }

    /**
     * Pause playback by sending FLUSH.
     *
     * @return array<string, mixed> Response data with status
     *
     * @since 0.12.0
     */
    public function pause(): array
    {
        $this->logger->info('AirPlay: Pausing', [
            'session_id' => $this->sessionId,
        ]);

        try {
            $flushResponse = $this->raopClient->flush(0);
            $this->state = self::STATE_PAUSED;

            $this->logger->info('AirPlay: Paused', [
                'session_id' => $this->sessionId,
            ]);

            return [
                'status' => 'paused',
                'session_id' => $this->sessionId,
                'flush_response' => $flushResponse,
            ];
        } catch (\Throwable $e) {
            $this->logger->error('AirPlay: Failed to pause', [
                'session_id' => $this->sessionId,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * Resume playback by sending a new RECORD command.
     *
     * @return array<string, mixed> Response data with status
     *
     * @since 0.12.0
     */
    public function resume(): array
    {
        $this->logger->info('AirPlay: Resuming', [
            'session_id' => $this->sessionId,
        ]);

        try {
            $recordAck = $this->raopClient->record();
            if (!$recordAck['acked']) {
                // Stay paused: an un-acked RECORD did not resume anything, and
                // claiming streaming from it is the Device-002 lie.
                $this->logger->warning('AirPlay: Resume refused - RAOP RECORD not acked', [
                    'session_id' => $this->sessionId,
                    'device_id' => $this->device->deviceId,
                ]);

                return [
                    'status' => 'unsupported',
                    'session_id' => $this->sessionId,
                    'device_id' => $this->device->deviceId,
                    'reason' => 'raop_record_not_acked',
                ];
            }

            $this->state = self::STATE_STREAMING;

            $this->logger->info('AirPlay: Resumed', [
                'session_id' => $this->sessionId,
            ]);

            return [
                'status' => 'streaming',
                'session_id' => $this->sessionId,
                'device_id' => $this->device->deviceId,
            ];
        } catch (\Throwable $e) {
            $this->logger->error('AirPlay: Failed to resume', [
                'session_id' => $this->sessionId,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * Stop playback and clean up the session.
     *
     * @return array<string, mixed> Response data with status
     *
     * @since 0.12.0
     */
    public function stop(): array
    {
        $this->logger->info('AirPlay: Stopping', [
            'session_id' => $this->sessionId,
        ]);

        try {
            // Send TEARDOWN to close the session
            $teardownResponse = $this->sendTeardown();

            $this->state = self::STATE_IDLE;
            $this->mediaUrl = null;

            $this->logger->info('AirPlay: Stopped', [
                'session_id' => $this->sessionId,
            ]);

            return [
                'status' => 'stopped',
                'session_id' => $this->sessionId,
                'teardown_response' => $teardownResponse,
            ];
        } catch (\Throwable $e) {
            $this->logger->error('AirPlay: Failed to stop', [
                'session_id' => $this->sessionId,
                'error' => $e->getMessage(),
            ]);
            // Still reset state even on error
            $this->state = self::STATE_IDLE;
            throw $e;
        }
    }

    /**
     * Get current session state.
     *
     * @return string Current state (idle, connecting, streaming, paused)
     *
     * @since 0.12.0
     */
    public function getState(): string
    {
        return $this->state;
    }

    /**
     * Get the session identifier.
     *
     * @return string Session ID
     *
     * @since 0.12.0
     */
    public function getSessionId(): string
    {
        return $this->sessionId;
    }

    /**
     * Get the target device.
     *
     * @return AirPlayDevice Target device
     *
     * @since 0.12.0
     */
    public function getDevice(): AirPlayDevice
    {
        return $this->device;
    }

    /**
     * Get the current media URL.
     *
     * @return string|null Media URL or null if not streaming
     *
     * @since 0.12.0
     */
    public function getMediaUrl(): ?string
    {
        return $this->mediaUrl;
    }

    /**
     * Get the current content type.
     *
     * @return string Content type (e.g., 'audio/mp4')
     *
     * @since 0.12.0
     */
    public function getContentType(): string
    {
        return $this->contentType;
    }

    /**
     * Re-attach constructor (Device-M1/Device-002): rebuild a session object around a
     * stored row WITHOUT re-issuing ANNOUNCE/RECORD.
     *
     * {@see RaopClient} opens a FRESH `fsockopen` per command and closes it
     * again, and the session object holds no live socket and no poll timer at
     * all, so a second worker can reconstruct the same control SURFACE from
     * host/port alone. What it cannot reconstruct is evidence that the stream
     * is still live: the device was never asked. Restoring the media context
     * and then claiming STATE_STREAMING here used to make every cross-worker
     * status/pause/stop/resume answer as if the start had landed locally —
     * exactly the Device-002 lie (worse than an error). The state is now
     * deliberately left untouched; only a verified transport round-trip (an
     * acked RECORD via resume(), or the re-verification arm of the full RAOP
     * transport, owner-funded) may promote a re-attached session to streaming.
     *
     * @param string $mediaUrl Audio stream URL the session casts
     * @param string $contentType MIME type of that stream
     *
     * @return void
     *
     * @since 1.5.0
     */
    public function restoreStreamContext(string $mediaUrl, string $contentType): void
    {
        // devices-008: a stored mint may have aged past its TTL across the
        // worker hop — an authentic one is re-minted (same path/query/pid,
        // fresh exp/sig); every other shape (external RAOP streams included)
        // is replayed byte-for-byte unchanged.
        $this->mediaUrl = CastStreamTargetGuard::refreshStoredUrl($mediaUrl);
        $this->contentType = $contentType;
        // State deliberately NOT promoted: re-attach without re-verification
        // must never claim streaming (Device-002 acceptance pin).
    }

    /**
     * Fail-loud half of Device-002: the RAOP transport did not confirm the
     * stream, so the session rolls back to idle and reports an explicit
     * `unsupported` state instead of claiming a stream that never left the
     * process. (A full RTSP RAOP transport — session-id capture, encryption,
     * the RTP pump itself — is a separate owner-funded feature; until it
     * lands, honest refusal is the shipped behavior.)
     *
     * @param string $reason Machine-readable refusal reason
     *
     * @return array<string, mixed> Response data with status
     */
    private function refuseUnverifiedStream(string $reason): array
    {
        $this->state = self::STATE_IDLE;

        $this->logger->warning('AirPlay: Stream refused - RAOP transport did not ack', [
            'session_id' => $this->sessionId,
            'device_id' => $this->device->deviceId,
            'reason' => $reason,
        ]);

        return [
            'status' => 'unsupported',
            'session_id' => $this->sessionId,
            'device_id' => $this->device->deviceId,
            'reason' => $reason,
        ];
    }

    /**
     * Send TEARDOWN command to close the session.
     *
     * Device-002 law: the wire exchange is driven only when this worker ever
     * claimed a live stream (streaming/paused after an acked setup — or a
     * re-attached context the device still answers). A session whose start
     * was refused never put anything on the device, so there is nothing to
     * tear down and no byte is sent; the response says so honestly instead of
     * staging a byte-less TEARDOWN ceremony.
     *
     * @return array<string, mixed> Response data
     */
    private function sendTeardown(): array
    {
        if (!in_array($this->state, [self::STATE_STREAMING, self::STATE_PAUSED], true)) {
            return [
                'command' => 'TEARDOWN',
                'device' => $this->device->getAddress(),
                'session_id' => $this->sessionId,
                'acked' => false,
                'skipped' => 'no live stream was claimed on this worker',
            ];
        }

        $teardownAck = $this->raopClient->teardown();

        return [
            'command' => 'TEARDOWN',
            'device' => $this->device->getAddress(),
            'session_id' => $this->sessionId,
            'acked' => $teardownAck['acked'],
            'status' => $teardownAck['status'],
        ];
    }
}
