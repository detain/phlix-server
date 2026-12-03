<?php

/**
 * Phlix media server component: Controllers.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Server\Http\Controllers;

use Phlix\Media\Markers\MarkerService;
use Phlix\Media\Markers\SkipButtonSpec;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\Response;
use Phlix\Session\SessionManager;
use Phlix\Session\PlaybackController;

/**
 * Handles playback session-related HTTP requests.
 *
 * This controller manages playback sessions, progress tracking,
 * and watch history for authenticated users.
 *
 * All seven session rails are registered inside the `[AuthMiddleware]` group
 * (S-http-05): anonymous requests are refused at the gate. In-handler, an
 * ownership miss answers with the byte-identical 404 an unknown session id
 * produces — the refusal is indistinguishable from absence, so probing cannot
 * enumerate other users' session ids (the CollectionController no-403-oracle
 * law, applied to playback sessions). The inline 401s on the id-less `me/*`
 * and create rails stay as the second fail-closed lock for direct calls.
 *
 * @author Phlix Media Server Team
 * @version 1.0.0
 * @description Session controller for playback management and progress tracking.
 * @see Request For request representation
 * @see Response For response generation
 * @see SessionManager For session management
 * @see PlaybackController For playback control
 */
class SessionController
{
    /** @var SessionManager Manages playback sessions */
    private SessionManager $sessionManager;

    /** @var PlaybackController Handles playback progress tracking */
    private PlaybackController $playbackController;

    /** @var MarkerService Handles marker data for media items */
    private MarkerService $markerService;

    /**
     * Creates a new SessionController instance.
     *
     * @param SessionManager $sessionManager The session manager
     * @param PlaybackController $playbackController The playback controller
     * @param MarkerService $markerService The marker service for intro/outro/chapter data
     */
    public function __construct(
        SessionManager $sessionManager,
        PlaybackController $playbackController,
        MarkerService $markerService
    ) {
        $this->sessionManager = $sessionManager;
        $this->playbackController = $playbackController;
        $this->markerService = $markerService;
    }

    /**
     * Lists all active sessions for the authenticated user.
     *
     * @param Request $request The HTTP request
     * @param array<string, string> $params Path parameters (unused)
     * @return Response JSON response with sessions array
     *
     * @requires Authenticated user
     */
    public function listSessions(Request $request, array $params): Response
    {
        $userId = $request->userId ?? '';
        if (!$userId) {
            return (new Response())->status(401)->json(['error' => ControllerCopy::UNAUTHENTICATED_LABEL]);
        }

        $sessions = $this->sessionManager->getUserSessions($userId);
        return (new Response())->json(['sessions' => $sessions]);
    }

    /**
     * Creates (or reuses) a playback session for the authenticated user.
     *
     * Idempotent per `device_id`: a stable client device id (e.g. the web player's
     * persistent per-browser id) reuses its existing session row rather than
     * spawning a new one each time. This lets an otherwise session-less client —
     * the browser player — obtain a session id it can then report progress to
     * (`POST /api/v1/sessions/{id}/progress`), so its playback joins the user's
     * cross-device resume aggregation (`continue-watching`).
     *
     * @param Request $request The HTTP request
     * @param array<string, string> $params Path parameters (unused)
     * @return Response 201 JSON with the session id, or 400/401 on error
     *
     * @required_fields device_id
     */
    public function createSession(Request $request, array $params): Response
    {
        $userId = $request->userId ?? '';
        if (!$userId) {
            return (new Response())->status(401)->json(['error' => ControllerCopy::UNAUTHENTICATED_LABEL]);
        }

        $data = $request->body;
        $deviceId = $data['device_id'] ?? null;
        if (!is_string($deviceId) || $deviceId === '') {
            return (new Response())->status(400)->json([
                'error' => 'Device ID is required',
            ]);
        }

        $deviceName = is_string($data['device_name'] ?? null) && $data['device_name'] !== ''
            ? $data['device_name']
            : 'Web Player';
        $deviceType = is_string($data['device_type'] ?? null) && $data['device_type'] !== ''
            ? $data['device_type']
            : 'web';

        $sessionId = $this->sessionManager->createSession($userId, $deviceId, $deviceName, $deviceType);

        return (new Response())->status(201)->json(['session_id' => $sessionId]);
    }

    /**
     * Ends a specific playback session.
     *
     * @param Request $request The HTTP request
     * @param array<string, string> $params Path parameters with 'id' for session ID
     * @return Response JSON response or error
     *
     * @requires Authenticated user and session ownership
     */
    public function endSession(Request $request, array $params): Response
    {
        $sessionId = $params['id'] ?? '';
        $session = $this->sessionManager->getSession($sessionId);

        if (!$session) {
            return (new Response())->status(404)->json(['error' => 'Session not found']);
        }

        // Verify ownership
        if ($session['user_id'] !== ($request->userId ?? '')) {
            return (new Response())->status(404)->json(['error' => 'Session not found']);
        }

        $this->sessionManager->endSession($sessionId, (string) ($request->userId ?? ''));

        return (new Response())->json(['message' => 'Session ended.']);
    }

    /**
     * Reports playback progress for a session.
     *
     * @param Request $request The HTTP request
     * @param array<string, string> $params Path parameters with 'id' for session ID
     * @return Response JSON response confirming update
     *
     * @required_fields media_item_id, position_ticks
     */
    public function reportProgress(Request $request, array $params): Response
    {
        $sessionId = $params['id'] ?? '';
        $session = $this->sessionManager->getSession($sessionId);

        if (!$session) {
            return (new Response())->status(404)->json(['error' => 'Session not found']);
        }

        if ($session['user_id'] !== ($request->userId ?? '')) {
            return (new Response())->status(404)->json(['error' => 'Session not found']);
        }

        $data = $request->body;

        $mediaItemId = $data['media_item_id'] ?? null;
        $positionTicks = $data['position_ticks'] ?? null;
        if (!is_string($mediaItemId) || $mediaItemId === '' || !is_numeric($positionTicks)) {
            return (new Response())->status(400)->json([
                'error' => 'Media item ID and position ticks are required',
            ]);
        }

        $durationTicks = $data['duration_ticks'] ?? 0;
        $isPaused = $data['is_paused'] ?? false;

        $this->playbackController->reportProgress(
            $sessionId,
            $mediaItemId,
            (int)$positionTicks,
            is_numeric($durationTicks) ? (int)$durationTicks : 0,
            (bool)$isPaused
        );

        return (new Response())->json(['message' => 'Progress updated.']);
    }

    /**
     * Signals that playback of a media item in a session has finished.
     *
     * This is the explicit "playback finished" signal (S30). Progress ticks
     * (`reportProgress`) only ever leave the row in a `playing`/`paused` state,
     * so without this call a finished title lingers in Continue Watching and its
     * watch-time stats never finalize. The client player POSTs here when the
     * media reaches its natural end (or is deliberately stopped) so the server
     * runs the finalize path on {@see PlaybackController}, which:
     *   - drops the item from Continue Watching, and
     *   - finalizes `duration_seconds` + dispatches `PlaybackStopped`/stats
     *     (feeding Top Users watch time and Most Watched).
     *
     * The optional `reached_end` flag (default `true`) selects the semantics:
     *   - `true`  → {@see PlaybackController::markAsWatched()} — the row is set to
     *     `stopped` with `position_ticks = 0` and the stats event is recorded as
     *     completed. The item leaves Continue Watching because
     *     `getContinueWatching()` only returns rows in (`playing`,`paused`) with
     *     `position_ticks > 0`.
     *   - `false` → {@see PlaybackController::clearProgress()} — the
     *     `playback_state` row is deleted and the stats event is recorded as
     *     not completed. Also removes the item from Continue Watching.
     *
     * @param Request $request The HTTP request
     * @param array<string, string> $params Path parameters with 'id' for session ID
     * @return Response JSON response confirming completion
     *
     * @required_fields media_item_id
     */
    public function completePlayback(Request $request, array $params): Response
    {
        $sessionId = $params['id'] ?? '';
        $session = $this->sessionManager->getSession($sessionId);

        if (!$session) {
            return (new Response())->status(404)->json(['error' => 'Session not found']);
        }

        if ($session['user_id'] !== ($request->userId ?? '')) {
            return (new Response())->status(404)->json(['error' => 'Session not found']);
        }

        $data = $request->body;

        $mediaItemId = $data['media_item_id'] ?? null;
        if (!is_string($mediaItemId) || $mediaItemId === '') {
            return (new Response())->status(400)->json([
                'error' => 'Media item ID is required',
            ]);
        }

        // `reached_end` defaults to true — the overwhelmingly common case is the
        // player firing this on its native `ended` event. `true` finalizes the
        // item as watched; `false` finalizes it as stopped-early (clears the
        // resume point). Both remove the item from Continue Watching.
        $reachedEnd = !array_key_exists('reached_end', $data) || (bool)$data['reached_end'];

        if ($reachedEnd) {
            $this->playbackController->markAsWatched($sessionId, $mediaItemId);
        } else {
            $this->playbackController->clearProgress($sessionId, $mediaItemId);
        }

        return (new Response())->json([
            'message' => 'Playback completed.',
            'reached_end' => $reachedEnd,
        ]);
    }

    /**
     * Gets the current playback state for a session.
     *
     * @param Request $request The HTTP request
     * @param array<string, string> $params Path parameters with 'id' for session ID
     * @return Response JSON response with progress state and marker data
     */
    public function getProgress(Request $request, array $params): Response
    {
        $sessionId = $params['id'] ?? '';
        $session = $this->sessionManager->getSession($sessionId);

        if (!$session) {
            return (new Response())->status(404)->json(['error' => 'Session not found']);
        }

        if ($session['user_id'] !== ($request->userId ?? '')) {
            return (new Response())->status(404)->json(['error' => 'Session not found']);
        }

        $state = $this->playbackController->getPlaybackState($sessionId);

        if (!$state) {
            return (new Response())->json(['progress' => null]);
        }

        $mediaItemId = $state['media_item_id'] ?? null;
        if (!is_string($mediaItemId)) {
            $mediaItemId = null;
        }

        $markers = $this->buildMarkerData($mediaItemId);

        return (new Response())->json([
            'progress' => $state,
            'intro_marker' => $markers['intro_marker'],
            'outro_marker' => $markers['outro_marker'],
            'skip_button_spec' => $markers['skip_button_spec'],
            'chapters' => $markers['chapters'],
        ]);
    }

    /**
     * Build marker data array for a media item.
     *
     * @param string|null $mediaItemId The media item ID
     *
     * @return array{
     *     intro_marker: array{start_seconds: int, end_seconds: int}|null,
     *     outro_marker: array{start_seconds: int, end_seconds: int}|null,
     *     skip_button_spec: array{
     *         skip_intro_start: int|null,
     *         skip_intro_end: int|null,
     *         skip_outro_start: int|null,
     *         skip_outro_end: int|null
     *     },
     *     chapters: array<int, array{start_seconds: int, end_seconds: int, title?: string|null}>
     * }
     */
    private function buildMarkerData(?string $mediaItemId): array
    {
        if ($mediaItemId === null) {
            return [
                'intro_marker' => null,
                'outro_marker' => null,
                'skip_button_spec' => [
                    'skip_intro_start' => null,
                    'skip_intro_end' => null,
                    'skip_outro_start' => null,
                    'skip_outro_end' => null,
                ],
                'chapters' => [],
            ];
        }

        $markerSet = $this->markerService->getMarkers($mediaItemId);

        $introMarker = null;
        if ($markerSet->intro !== null) {
            $introMarker = [
                'start_seconds' => $markerSet->intro->start_seconds,
                'end_seconds' => $markerSet->intro->end_seconds,
            ];
        }

        $outroMarker = null;
        if ($markerSet->outro !== null) {
            $outroMarker = [
                'start_seconds' => $markerSet->outro->start_seconds,
                'end_seconds' => $markerSet->outro->end_seconds,
            ];
        }

        $skipButtonSpec = SkipButtonSpec::fromMarkerSet($markerSet)->toArray();

        $chapters = array_map(
            static fn(\Phlix\Media\Markers\ChapterMarker $chapter): array => [
                'start_seconds' => $chapter->start_seconds,
                'end_seconds' => $chapter->end_seconds,
                'title' => $chapter->title,
            ],
            $markerSet->chapters
        );

        return [
            'intro_marker' => $introMarker,
            'outro_marker' => $outroMarker,
            'skip_button_spec' => $skipButtonSpec,
            'chapters' => $chapters,
        ];
    }

    /**
     * Gets items the user has partially watched (continue watching).
     *
     * @param Request $request The HTTP request
     * @param array<string, string> $params Path parameters (unused)
     * @return Response JSON response with items array
     *
     * @requires Authenticated user
     */
    public function getContinueWatching(Request $request, array $params): Response
    {
        $userId = $request->userId ?? '';
        if (!$userId) {
            return (new Response())->status(401)->json(['error' => ControllerCopy::UNAUTHENTICATED_LABEL]);
        }

        $items = $this->playbackController->getContinueWatching($userId);
        return (new Response())->json(['items' => $items]);
    }

    /**
     * Gets recently watched items for the user.
     *
     * @param Request $request The HTTP request
     * @param array<string, string> $params Path parameters (unused)
     * @return Response JSON response with items array
     *
     * @requires Authenticated user
     */
    public function getRecentlyWatched(Request $request, array $params): Response
    {
        $userId = $request->userId ?? '';
        if (!$userId) {
            return (new Response())->status(401)->json(['error' => ControllerCopy::UNAUTHENTICATED_LABEL]);
        }

        $items = $this->playbackController->getRecentlyWatched($userId);
        return (new Response())->json(['items' => $items]);
    }
}
