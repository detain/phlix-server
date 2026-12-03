<?php

/**
 * Phlix media server component: Chromecast.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Server\Http\Controllers\Chromecast;

use Phlix\Chromecast\CastManager;
use Phlix\Common\Net\CastStreamTargetGuard;
use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\Response;

/**
 * Chromecast HTTP API controller.
 *
 * Provides REST endpoints for discovering Chromecast devices
 * and controlling cast sessions.
 *
 * @since 0.12.0
 */
class ChromecastController
{
    /** @var CastManager Cast session manager */
    private CastManager $castManager;

    /**
     * @param CastManager $castManager Cast session manager
     *
     * @since 0.12.0
     */
    public function __construct(CastManager $castManager)
    {
        $this->castManager = $castManager;
    }

    /**
     * List discovered Chromecast devices.
     *
     * GET /api/v1/cast/devices
     *
     * @param Request $request HTTP request
     * @param array<string, string> $params Path parameters
     *
     * @return Response JSON response with device list
     *
     * @since 0.12.0
     */
    public function listDevices(Request $request, array $params): Response
    {
        $devices = $this->castManager->discoverDevices();

        $deviceList = array_map(function ($device) {
            return [
                'device_id' => $device->deviceId,
                'name' => $device->name,
                'host' => $device->host,
                'port' => $device->port,
                'model' => $device->model,
                'address' => $device->getAddress(),
            ];
        }, $devices);

        return (new Response())->json([
            'devices' => $deviceList,
            'count' => count($deviceList),
        ]);
    }

    /**
     * Start casting to a device.
     *
     * POST /api/v1/cast/devices/{id}/cast
     *
     * Required body fields:
     * - media_url: URL of the media to cast
     * - mime_type: Content type (e.g., 'application/x-mpegurl')
     * - title: Media title (optional)
     * - duration: Duration in seconds (optional)
     *
     * @param Request $request HTTP request
     * @param array<string, string> $params Path parameters with 'id' = device ID
     *
     * @return Response JSON response with session info
     *
     * @since 0.12.0
     */
    public function cast(Request $request, array $params): Response
    {
        $deviceId = $params['id'] ?? null;
        if (!is_string($deviceId) || $deviceId === '') {
            return (new Response())->status(400)->json(['error' => 'Device ID is required']);
        }

        $body = $request->body;
        $mediaUrl = is_string($body['media_url'] ?? null) ? $body['media_url'] : '';
        $mimeType = is_string($body['mime_type'] ?? null) ? $body['mime_type'] : 'application/x-mpegurl';
        $title = is_string($body['title'] ?? null) ? $body['title'] : '';
        $durationRaw = $body['duration'] ?? 0;
        $duration = is_numeric($durationRaw) ? (int) $durationRaw : 0;

        if ($mediaUrl === '') {
            return (new Response())->status(400)->json(['error' => 'Media URL is required']);
        }

        // devices-008: only server-minted stream endpoints may be cast.
        if (!CastStreamTargetGuard::isPushableStreamUrl($mediaUrl, (string) $request->getHeader('Host'))) {
            return (new Response())->status(400)->json(['error' => CastStreamTargetGuard::REFUSAL_MEDIA]);
        }

        $session = $this->castManager->startSession(
            $deviceId,
            $mediaUrl,
            $mimeType,
            $title,
            $duration,
            $request->userId,
        );

        if ($session === null) {
            return (new Response())->status(500)->json(['error' => 'Failed to start cast session']);
        }

        return (new Response())->json([
            'session_id' => $session->getSessionId(),
            'device_id' => $deviceId,
            'state' => $session->getState(),
        ]);
    }

    /**
     * Resume playback.
     *
     * POST /api/v1/cast/devices/{id}/play
     *
     * @param Request $request HTTP request
     * @param array<string, string> $params Path parameters with 'id' = device ID
     *
     * @return Response JSON response
     *
     * @since 0.12.0
     */
    public function play(Request $request, array $params): Response
    {
        return $this->controlSession($params['id'] ?? null, 'play', $request->userId);
    }

    /**
     * Pause playback.
     *
     * POST /api/v1/cast/devices/{id}/pause
     *
     * @param Request $request HTTP request
     * @param array<string, string> $params Path parameters with 'id' = device ID
     *
     * @return Response JSON response
     *
     * @since 0.12.0
     */
    public function pause(Request $request, array $params): Response
    {
        return $this->controlSession($params['id'] ?? null, 'pause', $request->userId);
    }

    /**
     * Stop playback.
     *
     * POST /api/v1/cast/devices/{id}/stop
     *
     * @param Request $request HTTP request
     * @param array<string, string> $params Path parameters with 'id' = device ID
     *
     * @return Response JSON response
     *
     * @since 0.12.0
     */
    public function stop(Request $request, array $params): Response
    {
        $deviceId = $params['id'] ?? null;
        if (!is_string($deviceId) || $deviceId === '') {
            return (new Response())->status(400)->json(['error' => 'Device ID is required']);
        }

        try {
            $this->castManager->stopSession($deviceId, $request->userId);
            return (new Response())->json(['success' => true, 'message' => 'Session stopped.']);
        } catch (\Throwable $e) {
            // L-6 (d052b488 convention): the client gets a CONSTANT message —
            // cast exceptions carry the receiver's LAN host:port
            // ("Connection refused to 192.168.1.50:8009"), which is network-
            // topology detail that never belongs in a response body. The full
            // message goes to the MEDIA channel log beside the manager's own.
            LoggerFactory::get(LogChannels::MEDIA)->error('Chromecast stop failed', [
                'device_id' => $deviceId,
                'exception' => get_class($e),
                'error' => $e->getMessage(),
            ]);
            return (new Response())->status(500)->json(['error' => 'Failed to stop cast session']);
        }
    }

    /**
     * Seek to position.
     *
     * POST /api/v1/cast/devices/{id}/seek
     *
     * Required body field:
     * - position_ms: Position in milliseconds
     *
     * @param Request $request HTTP request
     * @param array<string, string> $params Path parameters with 'id' = device ID
     *
     * @return Response JSON response
     *
     * @since 0.12.0
     */
    public function seek(Request $request, array $params): Response
    {
        $deviceId = $params['id'] ?? null;
        if (!is_string($deviceId) || $deviceId === '') {
            return (new Response())->status(400)->json(['error' => 'Device ID is required']);
        }

        $session = $this->castManager->getSession($deviceId, $request->userId);
        if ($session === null) {
            return (new Response())->status(404)->json(['error' => 'No active session for device']);
        }

        $body = $request->body;
        $positionRaw = $body['position_ms'] ?? 0;
        $positionMs = is_numeric($positionRaw) ? (int) $positionRaw : 0;

        try {
            $session->seek($positionMs);
            return (new Response())->json([
                'success' => true,
                'position_ms' => $positionMs,
            ]);
        } catch (\Throwable $e) {
            // L-6: constant client message, exception detail to the log (see stop()).
            LoggerFactory::get(LogChannels::MEDIA)->error('Chromecast seek failed', [
                'device_id' => $deviceId,
                'exception' => get_class($e),
                'error' => $e->getMessage(),
            ]);
            return (new Response())->status(500)->json(['error' => 'Failed to seek cast session']);
        }
    }

    /**
     * Get session status.
     *
     * GET /api/v1/cast/devices/{id}/status
     *
     * @param Request $request HTTP request
     * @param array<string, string> $params Path parameters with 'id' = device ID
     *
     * @return Response JSON response with session status
     *
     * @since 0.12.0
     */
    public function getStatus(Request $request, array $params): Response
    {
        $deviceId = $params['id'] ?? null;
        if (!is_string($deviceId) || $deviceId === '') {
            return (new Response())->status(400)->json(['error' => 'Device ID is required']);
        }

        $session = $this->castManager->getSession($deviceId, $request->userId);
        if ($session === null) {
            return (new Response())->json([
                'device_id' => $deviceId,
                'active' => false,
            ]);
        }

        // Get current media status
        $mediaStatus = $session->getMediaStatus();

        return (new Response())->json([
            'device_id' => $deviceId,
            'active' => true,
            'session_id' => $session->getSessionId(),
            'state' => $session->getState(),
            'media_status' => $mediaStatus,
        ]);
    }

    /**
     * Helper to control a session (play/pause).
     *
     * @param string|null $deviceId Device ID
     * @param string $action Action to perform ('play' or 'pause')
     *
     * @return Response JSON response
     */
    private function controlSession(?string $deviceId, string $action, ?string $userId): Response
    {
        if ($deviceId === null) {
            return (new Response())->status(400)->json(['error' => 'Device ID is required']);
        }

        $session = $this->castManager->getSession($deviceId, $userId);
        if ($session === null) {
            return (new Response())->status(404)->json(['error' => 'No active session for device']);
        }

        try {
            if ($action === 'play') {
                $session->play();
            } else {
                $session->pause();
            }

            return (new Response())->json([
                'success' => true,
                'state' => $session->getState(),
            ]);
        } catch (\Throwable $e) {
            // L-6: constant client message, exception detail to the log (see stop()).
            // $action is the internal 'play'/'pause' discriminator only, so
            // interpolating it can never echo attacker input.
            LoggerFactory::get(LogChannels::MEDIA)->error('Chromecast control failed', [
                'device_id' => $deviceId,
                'action' => $action,
                'exception' => get_class($e),
                'error' => $e->getMessage(),
            ]);
            return (new Response())->status(500)->json(['error' => 'Failed to ' . $action . ' cast session']);
        }
    }
}
