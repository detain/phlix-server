<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Http\Controllers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Phlix\Media\Markers\ChapterMarker;
use Phlix\Media\Markers\IntroMarker;
use Phlix\Media\Markers\MarkerService;
use Phlix\Media\Markers\MarkerSet;
use Phlix\Media\Markers\OutroMarker;
use Phlix\Server\Http\Controllers\SessionController;
use Phlix\Server\Http\Middleware\AuthMiddleware;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\RequestContext;
use Phlix\Server\Http\Response;
use Phlix\Server\Http\Router;
use Phlix\Session\PlaybackController;
use Phlix\Session\SessionManager;

/**
 * Tests for SessionController marker handling via getProgress()
 */
class SessionControllerTest extends TestCase
{
    /**
     * Test that getProgress includes marker data when session has a media item with markers.
     * Verifies: Positive case - markers are properly returned when playing media with markers.
     */
    public function testGetProgressIncludesMarkerDataWhenSessionHasMediaItemWithMarkers(): void
    {
        $sessionId = 'session-123';
        $userId = 'user-456';
        $mediaItemId = 'media-789';

        // Mock SessionManager
        $sessionManager = $this->createMock(SessionManager::class);
        $sessionManager->method('getSession')->willReturn([
            'id' => $sessionId,
            'user_id' => $userId,
            'device_id' => 'device-abc',
        ]);

        // Mock PlaybackController
        $playbackController = $this->createMock(PlaybackController::class);
        $playbackController->method('getPlaybackState')->willReturn([
            'session_id' => $sessionId,
            'media_item_id' => $mediaItemId,
            'position_ticks' => 12000000000,
            'duration_ticks' => 36000000000,
            'playback_status' => 'playing',
        ]);

        // Create marker set with intro, outro, and chapters
        $markerSet = new MarkerSet(
            new IntroMarker(10, 100, 100),
            new OutroMarker(2200, 2400, 100),
            [
                new ChapterMarker(0, 120, 'Opening'),
                new ChapterMarker(120, 300, 'Scene 1'),
            ]
        );

        // Mock MarkerService
        $markerService = $this->createMock(MarkerService::class);
        $markerService->method('getMarkers')->with($mediaItemId)->willReturn($markerSet);

        // Create controller with mocked dependencies
        $controller = new SessionController($sessionManager, $playbackController, $markerService);

        // Create request with authenticated user
        $request = new Request();
        $request->userId = $userId;

        // Call getProgress
        $response = $controller->getProgress($request, ['id' => $sessionId]);

        $this->assertEquals(200, $response->statusCode);

        /** @var array{progress: array<string, mixed>, intro_marker: array<string, mixed>, outro_marker: array<string, mixed>, skip_button_spec: array<string, mixed>, chapters: list<array<string, mixed>>} $body */
        $body = json_decode($response->body, true);

        // Verify progress data is present
        $this->assertArrayHasKey('progress', $body);
        $this->assertEquals($mediaItemId, $body['progress']['media_item_id']);

        // Verify intro marker
        $this->assertArrayHasKey('intro_marker', $body);
        $this->assertNotNull($body['intro_marker']);
        $this->assertEquals(10, $body['intro_marker']['start_seconds']);
        $this->assertEquals(100, $body['intro_marker']['end_seconds']);

        // Verify outro marker
        $this->assertArrayHasKey('outro_marker', $body);
        $this->assertNotNull($body['outro_marker']);
        $this->assertEquals(2200, $body['outro_marker']['start_seconds']);
        $this->assertEquals(2400, $body['outro_marker']['end_seconds']);

        // Verify skip_button_spec
        $this->assertArrayHasKey('skip_button_spec', $body);
        $skipSpec = $body['skip_button_spec'];
        $this->assertEquals(10, $skipSpec['skip_intro_start']);
        $this->assertEquals(100, $skipSpec['skip_intro_end']);
        $this->assertEquals(2200, $skipSpec['skip_outro_start']);
        $this->assertEquals(2400, $skipSpec['skip_outro_end']);

        // Verify chapters
        $this->assertArrayHasKey('chapters', $body);
        $this->assertCount(2, $body['chapters']);
        $this->assertEquals(0, $body['chapters'][0]['start_seconds']);
        $this->assertEquals(120, $body['chapters'][0]['end_seconds']);
        $this->assertEquals('Opening', $body['chapters'][0]['title']);
    }

    /**
     * Test that getProgress returns null/empty markers when item has no markers.
     * Verifies: Negative case - empty marker set returns null/empty values.
     */
    public function testGetProgressReturnsNullMarkersWhenItemHasNoMarkers(): void
    {
        $sessionId = 'session-123';
        $userId = 'user-456';
        $mediaItemId = 'media-789';

        // Mock SessionManager
        $sessionManager = $this->createMock(SessionManager::class);
        $sessionManager->method('getSession')->willReturn([
            'id' => $sessionId,
            'user_id' => $userId,
            'device_id' => 'device-abc',
        ]);

        // Mock PlaybackController
        $playbackController = $this->createMock(PlaybackController::class);
        $playbackController->method('getPlaybackState')->willReturn([
            'session_id' => $sessionId,
            'media_item_id' => $mediaItemId,
            'position_ticks' => 12000000000,
            'duration_ticks' => 36000000000,
            'playback_status' => 'playing',
        ]);

        // Mock MarkerService returns empty marker set
        $markerService = $this->createMock(MarkerService::class);
        $markerService->method('getMarkers')->with($mediaItemId)->willReturn(MarkerSet::empty());

        // Create controller with mocked dependencies
        $controller = new SessionController($sessionManager, $playbackController, $markerService);

        // Create request with authenticated user
        $request = new Request();
        $request->userId = $userId;

        // Call getProgress
        $response = $controller->getProgress($request, ['id' => $sessionId]);

        $this->assertEquals(200, $response->statusCode);

        /** @var array<string, mixed> $body */
        $body = json_decode($response->body, true);

        // Verify all markers are null/empty
        $this->assertNull($body['intro_marker']);
        $this->assertNull($body['outro_marker']);
        $this->assertEmpty($body['chapters']);

        // Verify skip_button_spec has null values
        /** @var array<string, mixed> $skipSpec */
        $skipSpec = $body['skip_button_spec'];
        $this->assertNull($skipSpec['skip_intro_start']);
        $this->assertNull($skipSpec['skip_intro_end']);
        $this->assertNull($skipSpec['skip_outro_start']);
        $this->assertNull($skipSpec['skip_outro_end']);
    }

    /**
     * Test that buildMarkerData handles null mediaItemId correctly.
     * Verifies: Edge case - null mediaItemId returns empty marker structure without calling MarkerService.
     */
    public function testBuildMarkerDataHandlesNullMediaItemIdCorrectly(): void
    {
        $sessionId = 'session-123';
        $userId = 'user-456';

        // Mock SessionManager
        $sessionManager = $this->createMock(SessionManager::class);
        $sessionManager->method('getSession')->willReturn([
            'id' => $sessionId,
            'user_id' => $userId,
            'device_id' => 'device-abc',
        ]);

        // Mock PlaybackController returns state without media_item_id
        $playbackController = $this->createMock(PlaybackController::class);
        $playbackController->method('getPlaybackState')->willReturn([
            'session_id' => $sessionId,
            'media_item_id' => null, // No media item
            'position_ticks' => 0,
            'duration_ticks' => 0,
            'playback_status' => 'stopped',
        ]);

        // MarkerService should NOT be called with null mediaItemId
        $markerService = $this->createMock(MarkerService::class);
        $markerService->expects($this->never())->method('getMarkers');

        // Create controller with mocked dependencies
        $controller = new SessionController($sessionManager, $playbackController, $markerService);

        // Create request with authenticated user
        $request = new Request();
        $request->userId = $userId;

        // Call getProgress
        $response = $controller->getProgress($request, ['id' => $sessionId]);

        $this->assertEquals(200, $response->statusCode);

        /** @var array<string, mixed> $body */
        $body = json_decode($response->body, true);

        // Verify progress is present but markers are empty
        $this->assertArrayHasKey('progress', $body);
        $this->assertNull($body['intro_marker']);
        $this->assertNull($body['outro_marker']);
        $this->assertEmpty($body['chapters']);
    }

    /**
     * Test that constructor properly accepts MarkerService as 3rd argument.
     * Verifies: Construction - controller instantiates with all three dependencies.
     */
    public function testConstructorProperlyAcceptsMarkerServiceAsThirdArgument(): void
    {
        // Mock all three dependencies
        $sessionManager = $this->createMock(SessionManager::class);
        $playbackController = $this->createMock(PlaybackController::class);
        $markerService = $this->createMock(MarkerService::class);

        // This should not throw an exception
        $controller = new SessionController($sessionManager, $playbackController, $markerService);

        $this->assertInstanceOf(SessionController::class, $controller);
    }

    /**
     * Test that getProgress answers an anonymous requester with the uniform
     * Session-not-found 404 (S-http-05). The former name promised 401, but the
     * handler never returned 401 here — a request without userId fell into the
     * ownership arm and leaked a 403. That arm now answers byte-identically to
     * the absent-session 404, so probing cannot tell "not yours" from "not there".
     * Verifies: Negative case - ownership miss is indistinguishable from absence.
     */
    public function testGetProgressAnswersAnonymousRequesterWithTheUniformSessionNotFound404(): void
    {
        $sessionId = 'session-123';

        // Mock SessionManager
        $sessionManager = $this->createMock(SessionManager::class);
        $sessionManager->method('getSession')->willReturn([
            'id' => $sessionId,
            'user_id' => 'user-456',
            'device_id' => 'device-abc',
        ]);

        // Mock PlaybackController
        $playbackController = $this->createMock(PlaybackController::class);
        $playbackController->method('getPlaybackState')->willReturn([
            'session_id' => $sessionId,
            'media_item_id' => 'media-789',
            'position_ticks' => 12000000000,
            'duration_ticks' => 36000000000,
            'playback_status' => 'playing',
        ]);

        // Mock MarkerService
        $markerService = $this->createMock(MarkerService::class);

        // Create controller
        $controller = new SessionController($sessionManager, $playbackController, $markerService);

        // Create request WITHOUT authenticated user
        $request = new Request();
        // request->userId is not set

        // Call getProgress
        $response = $controller->getProgress($request, ['id' => $sessionId]);

        $this->assertEquals(404, $response->statusCode);

        /** @var array<string, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertSame(['error' => 'Session not found'], $body);
    }

    /**
     * Test that getProgress returns 404 when session is not found.
     * Verifies: Negative case - missing session returns 404.
     */
    public function testGetProgressReturns404WhenSessionNotFound(): void
    {
        $sessionId = 'non-existent-session';

        // Mock SessionManager returns null (session not found)
        $sessionManager = $this->createMock(SessionManager::class);
        $sessionManager->method('getSession')->willReturn(null);

        // Mock PlaybackController (should not be called)
        $playbackController = $this->createMock(PlaybackController::class);

        // Mock MarkerService (should not be called)
        $markerService = $this->createMock(MarkerService::class);

        // Create controller
        $controller = new SessionController($sessionManager, $playbackController, $markerService);

        // Create request with authenticated user
        $request = new Request();
        $request->userId = 'user-456';

        // Call getProgress
        $response = $controller->getProgress($request, ['id' => $sessionId]);

        $this->assertEquals(404, $response->statusCode);

        /** @var array<string, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertArrayHasKey('error', $body);
        $this->assertEquals('Session not found', $body['error']);
    }

    /**
     * Test that getProgress returns null progress when playback state is null.
     * Verifies: Edge case - session exists but no playback state recorded.
     */
    public function testGetProgressReturnsNullProgressWhenNoPlaybackState(): void
    {
        $sessionId = 'session-123';
        $userId = 'user-456';

        // Mock SessionManager
        $sessionManager = $this->createMock(SessionManager::class);
        $sessionManager->method('getSession')->willReturn([
            'id' => $sessionId,
            'user_id' => $userId,
            'device_id' => 'device-abc',
        ]);

        // Mock PlaybackController returns null (no playback state)
        $playbackController = $this->createMock(PlaybackController::class);
        $playbackController->method('getPlaybackState')->willReturn(null);

        // Mock MarkerService (should not be called)
        $markerService = $this->createMock(MarkerService::class);
        $markerService->expects($this->never())->method('getMarkers');

        // Create controller
        $controller = new SessionController($sessionManager, $playbackController, $markerService);

        // Create request with authenticated user
        $request = new Request();
        $request->userId = $userId;

        // Call getProgress
        $response = $controller->getProgress($request, ['id' => $sessionId]);

        $this->assertEquals(200, $response->statusCode);

        /** @var array<string, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertNull($body['progress']);
    }

    /**
     * Test that getProgress returns the uniform 404 when user does not own the
     * session (S-http-05): the refusal is byte-identical to the absent-session
     * answer, so a caller cannot use it to enumerate other users' session ids.
     * Verifies: Negative case - accessing another user's session is indistinguishable
     * from accessing a session that does not exist.
     */
    public function testGetProgressReturns404WhenUserDoesNotOwnSession(): void
    {
        $sessionId = 'session-123';

        // Mock SessionManager - session belongs to different user
        $sessionManager = $this->createMock(SessionManager::class);
        $sessionManager->method('getSession')->willReturn([
            'id' => $sessionId,
            'user_id' => 'other-user-999',
            'device_id' => 'device-abc',
        ]);

        // Mock PlaybackController
        $playbackController = $this->createMock(PlaybackController::class);

        // Mock MarkerService
        $markerService = $this->createMock(MarkerService::class);

        // Create controller
        $controller = new SessionController($sessionManager, $playbackController, $markerService);

        // Create request with different authenticated user
        $request = new Request();
        $request->userId = 'user-456'; // Not the session owner

        // Call getProgress
        $response = $controller->getProgress($request, ['id' => $sessionId]);

        $this->assertEquals(404, $response->statusCode);

        /** @var array<string, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertSame(
            ['error' => 'Session not found'],
            $body,
            'the ownership-miss reply must be the EXACT absent-session body — no 403 oracle'
        );
    }

    public function testCreateSessionDelegatesToManagerAndReturns201WithSessionId(): void
    {
        $sessionManager = $this->createMock(SessionManager::class);
        $sessionManager->expects($this->once())
            ->method('createSession')
            ->with('user-1', 'web-device-xyz', 'Web Player', 'web')
            ->willReturn('new-session-99');

        $controller = new SessionController(
            $sessionManager,
            $this->createMock(PlaybackController::class),
            $this->createMock(MarkerService::class),
        );

        $request = new Request();
        $request->userId = 'user-1';
        $request->body = ['device_id' => 'web-device-xyz'];

        $response = $controller->createSession($request, []);

        $this->assertSame(201, $response->statusCode);
        /** @var array<string, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertSame('new-session-99', $body['session_id']);
    }

    public function testCreateSessionRequiresAuthentication(): void
    {
        $controller = new SessionController(
            $this->createMock(SessionManager::class),
            $this->createMock(PlaybackController::class),
            $this->createMock(MarkerService::class),
        );
        $request = new Request();
        $request->body = ['device_id' => 'x'];

        $this->assertSame(401, $controller->createSession($request, [])->statusCode);
    }

    public function testCreateSessionRejectsMissingDeviceId(): void
    {
        $sessionManager = $this->createMock(SessionManager::class);
        $sessionManager->expects($this->never())->method('createSession');

        $controller = new SessionController(
            $sessionManager,
            $this->createMock(PlaybackController::class),
            $this->createMock(MarkerService::class),
        );
        $request = new Request();
        $request->userId = 'user-1';
        $request->body = []; // no device_id

        $this->assertSame(400, $controller->createSession($request, [])->statusCode);
    }

    public function testCreateSessionHonorsCustomDeviceNameDefaultingType(): void
    {
        $sessionManager = $this->createMock(SessionManager::class);
        $sessionManager->expects($this->once())
            ->method('createSession')
            ->with('user-1', 'dev', 'My Browser', 'web')
            ->willReturn('s1');

        $controller = new SessionController(
            $sessionManager,
            $this->createMock(PlaybackController::class),
            $this->createMock(MarkerService::class),
        );
        $request = new Request();
        $request->userId = 'user-1';
        $request->body = ['device_id' => 'dev', 'device_name' => 'My Browser'];

        $this->assertSame(201, $controller->createSession($request, [])->statusCode);
    }

    /**
     * The finish signal (default reached_end) finalizes via markAsWatched and
     * never via clearProgress. This is the caller S10 found missing.
     */
    public function testCompletePlaybackDefaultsToMarkAsWatched(): void
    {
        $sessionId = 'session-123';
        $userId = 'user-456';
        $mediaItemId = 'media-789';

        $sessionManager = $this->createMock(SessionManager::class);
        $sessionManager->method('getSession')->willReturn([
            'id' => $sessionId,
            'user_id' => $userId,
            'device_id' => 'device-abc',
        ]);

        $playbackController = $this->createMock(PlaybackController::class);
        $playbackController->expects($this->once())
            ->method('markAsWatched')
            ->with($sessionId, $mediaItemId);
        $playbackController->expects($this->never())->method('clearProgress');

        $controller = new SessionController(
            $sessionManager,
            $playbackController,
            $this->createMock(MarkerService::class),
        );

        $request = new Request();
        $request->userId = $userId;
        $request->body = ['media_item_id' => $mediaItemId];

        $response = $controller->completePlayback($request, ['id' => $sessionId]);

        $this->assertSame(200, $response->statusCode);
        /** @var array<string, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertSame('Playback completed.', $body['message']);
        $this->assertTrue($body['reached_end']);
    }

    /**
     * reached_end=false finalizes via clearProgress (the other dead caller S10
     * flagged) rather than marking the item watched.
     */
    public function testCompletePlaybackWithReachedEndFalseClearsProgress(): void
    {
        $sessionId = 'session-123';
        $userId = 'user-456';
        $mediaItemId = 'media-789';

        $sessionManager = $this->createMock(SessionManager::class);
        $sessionManager->method('getSession')->willReturn([
            'id' => $sessionId,
            'user_id' => $userId,
            'device_id' => 'device-abc',
        ]);

        $playbackController = $this->createMock(PlaybackController::class);
        $playbackController->expects($this->once())
            ->method('clearProgress')
            ->with($sessionId, $mediaItemId);
        $playbackController->expects($this->never())->method('markAsWatched');

        $controller = new SessionController(
            $sessionManager,
            $playbackController,
            $this->createMock(MarkerService::class),
        );

        $request = new Request();
        $request->userId = $userId;
        $request->body = ['media_item_id' => $mediaItemId, 'reached_end' => false];

        $response = $controller->completePlayback($request, ['id' => $sessionId]);

        $this->assertSame(200, $response->statusCode);
        /** @var array<string, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertFalse($body['reached_end']);
    }

    /**
     * An explicit `reached_end: true` in the body must take the markAsWatched
     * path — exercising the right-hand operand of the `reached_end` resolution
     * (the default-true test only covers the key-absent short-circuit).
     */
    public function testCompletePlaybackWithExplicitReachedEndTrueMarksAsWatched(): void
    {
        $sessionId = 'session-123';
        $userId = 'user-456';
        $mediaItemId = 'media-789';

        $sessionManager = $this->createMock(SessionManager::class);
        $sessionManager->method('getSession')->willReturn([
            'id' => $sessionId,
            'user_id' => $userId,
            'device_id' => 'device-abc',
        ]);

        $playbackController = $this->createMock(PlaybackController::class);
        $playbackController->expects($this->once())
            ->method('markAsWatched')
            ->with($sessionId, $mediaItemId);
        $playbackController->expects($this->never())->method('clearProgress');

        $controller = new SessionController(
            $sessionManager,
            $playbackController,
            $this->createMock(MarkerService::class),
        );

        $request = new Request();
        $request->userId = $userId;
        $request->body = ['media_item_id' => $mediaItemId, 'reached_end' => true];

        $response = $controller->completePlayback($request, ['id' => $sessionId]);

        $this->assertSame(200, $response->statusCode);
        /** @var array<string, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertSame('Playback completed.', $body['message']);
        $this->assertTrue($body['reached_end']);
    }

    /**
     * An empty-string `media_item_id` must be rejected with 400 — exercises the
     * `=== ''` sub-condition of the required-field guard (the missing-key test
     * only exercises the `!is_string(null)` branch).
     */
    public function testCompletePlaybackRejectsEmptyMediaItemId(): void
    {
        $sessionId = 'session-123';
        $userId = 'user-456';

        $sessionManager = $this->createMock(SessionManager::class);
        $sessionManager->method('getSession')->willReturn([
            'id' => $sessionId,
            'user_id' => $userId,
            'device_id' => 'device-abc',
        ]);

        $playbackController = $this->createMock(PlaybackController::class);
        $playbackController->expects($this->never())->method('markAsWatched');
        $playbackController->expects($this->never())->method('clearProgress');

        $controller = new SessionController(
            $sessionManager,
            $playbackController,
            $this->createMock(MarkerService::class),
        );

        $request = new Request();
        $request->userId = $userId;
        $request->body = ['media_item_id' => ''];

        $response = $controller->completePlayback($request, ['id' => $sessionId]);

        $this->assertSame(400, $response->statusCode);
        /** @var array<string, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertSame('Media item ID is required', $body['error']);
    }

    public function testCompletePlaybackRejectsMissingMediaItemId(): void
    {
        $sessionId = 'session-123';
        $userId = 'user-456';

        $sessionManager = $this->createMock(SessionManager::class);
        $sessionManager->method('getSession')->willReturn([
            'id' => $sessionId,
            'user_id' => $userId,
            'device_id' => 'device-abc',
        ]);

        $playbackController = $this->createMock(PlaybackController::class);
        $playbackController->expects($this->never())->method('markAsWatched');
        $playbackController->expects($this->never())->method('clearProgress');

        $controller = new SessionController(
            $sessionManager,
            $playbackController,
            $this->createMock(MarkerService::class),
        );

        $request = new Request();
        $request->userId = $userId;
        $request->body = []; // no media_item_id

        $response = $controller->completePlayback($request, ['id' => $sessionId]);

        $this->assertSame(400, $response->statusCode);
    }

    public function testCompletePlaybackReturns404WhenSessionNotFound(): void
    {
        $sessionManager = $this->createMock(SessionManager::class);
        $sessionManager->method('getSession')->willReturn(null);

        $playbackController = $this->createMock(PlaybackController::class);
        $playbackController->expects($this->never())->method('markAsWatched');

        $controller = new SessionController(
            $sessionManager,
            $playbackController,
            $this->createMock(MarkerService::class),
        );

        $request = new Request();
        $request->userId = 'user-456';
        $request->body = ['media_item_id' => 'media-789'];

        $response = $controller->completePlayback($request, ['id' => 'missing-session']);

        $this->assertSame(404, $response->statusCode);
    }

    public function testCompletePlaybackReturns404WhenUserDoesNotOwnSession(): void
    {
        $sessionId = 'session-123';

        $sessionManager = $this->createMock(SessionManager::class);
        $sessionManager->method('getSession')->willReturn([
            'id' => $sessionId,
            'user_id' => 'other-user-999',
            'device_id' => 'device-abc',
        ]);

        $playbackController = $this->createMock(PlaybackController::class);
        $playbackController->expects($this->never())->method('markAsWatched');
        $playbackController->expects($this->never())->method('clearProgress');

        $controller = new SessionController(
            $sessionManager,
            $playbackController,
            $this->createMock(MarkerService::class),
        );

        $request = new Request();
        $request->userId = 'user-456'; // not the owner
        $request->body = ['media_item_id' => 'media-789'];

        $response = $controller->completePlayback($request, ['id' => $sessionId]);

        // S-http-05: a foreign-owned session answers with the absent-session 404,
        // never a distinguishable 403.
        $this->assertSame(404, $response->statusCode);

        /** @var array<string, mixed> $body */
        $body = json_decode($response->body, true);
        $this->assertSame(['error' => 'Session not found'], $body);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function ownershipGuardedHandlerProvider(): array
    {
        return [
            'endSession' => ['endSession'],
            'reportProgress' => ['reportProgress'],
            'completePlayback' => ['completePlayback'],
            'getProgress' => ['getProgress'],
        ];
    }

    /**
     * S-http-05 core law, all four ownership-guarded handlers: an authenticated
     * requester hitting ANOTHER user's session and one hitting a session that
     * does not exist must receive the same status and the same body bytes — the
     * refusal is indistinguishable from absence (no 403 oracle). The mock
     * never-expectations also prove neither the play/pause nor finalize path
     * runs after a refused ownership check.
     */
    #[DataProvider('ownershipGuardedHandlerProvider')]
    public function testOwnershipMissIsIndistinguishableFromAbsentSession(string $handler): void
    {
        $sessionId = 'session-123';

        $foreignManager = $this->createMock(SessionManager::class);
        $foreignManager->method('getSession')->willReturn([
            'id' => $sessionId,
            'user_id' => 'other-user-999',
            'device_id' => 'device-abc',
        ]);
        $foreignManager->expects($this->never())->method('endSession');

        $absentManager = $this->createMock(SessionManager::class);
        $absentManager->method('getSession')->willReturn(null);
        $absentManager->expects($this->never())->method('endSession');

        $refusedPlayback = function (): PlaybackController {
            $playbackController = $this->createMock(PlaybackController::class);
            $playbackController->expects($this->never())->method('reportProgress');
            $playbackController->expects($this->never())->method('markAsWatched');
            $playbackController->expects($this->never())->method('clearProgress');
            return $playbackController;
        };

        $foreignController = new SessionController(
            $foreignManager,
            $refusedPlayback(),
            $this->createMock(MarkerService::class),
        );
        $absentController = new SessionController(
            $absentManager,
            $refusedPlayback(),
            $this->createMock(MarkerService::class),
        );

        // A fully valid body: if any handler ran past its ownership check, the
        // never-expectations above convict it.
        $request = new Request();
        $request->userId = 'user-456';
        $request->body = [
            'media_item_id' => 'media-789',
            'position_ticks' => 12000000000,
        ];

        $foreignResponse = $foreignController->$handler($request, ['id' => $sessionId]);
        $absentResponse = $absentController->$handler($request, ['id' => 'brand-missing-session']);

        $this->assertSame(
            404,
            $foreignResponse->statusCode,
            $handler . ' must refuse a foreign-owned session with 404, never 403 (S-http-05)'
        );
        $this->assertSame(
            $absentResponse->statusCode,
            $foreignResponse->statusCode,
            $handler . ': ownership miss and absent id must answer with the same status'
        );
        $this->assertSame(
            $absentResponse->body,
            $foreignResponse->body,
            $handler . ': ownership miss and absent id must be byte-indistinguishable'
        );

        /** @var array<string, mixed> $body */
        $body = json_decode($foreignResponse->body, true);
        $this->assertSame(['error' => 'Session not found'], $body);
    }

    /**
     * Gate semantics behind the production posture this step installs: a rail
     * registered in the same [AuthMiddleware] group shape Application.php uses
     * must 401 (auth.required) an anonymous request BEFORE the handler runs, and
     * must let an authenticated identity through to the handler. The production
     * RAIL itself is pinned by ApplicationRouterWirePathGuardTest's manifest and
     * dispatch tests; this pins the semantics so a silent Router or middleware
     * change cannot turn those pins vacuous.
     */
    public function testAuthMiddlewareGroupRefusesAnonymousBeforeTheHandlerRuns(): void
    {
        $handlerCalls = 0;
        $handler = function (Request $request, array $params) use (&$handlerCalls): Response {
            $handlerCalls++;
            return (new Response())->json(['handler_ran' => true]);
        };

        $router = new Router();
        $router->group(
            '',
            function (Router $r) use ($handler): void {
                $r->post('/api/v1/sessions/{id}/complete', $handler);
            },
            [new AuthMiddleware()]
        );

        $anonymous = new Request();
        $anonymous->method = 'POST';
        $anonymous->path = '/api/v1/sessions/any-session/complete';
        $anonymous->remoteIp = '127.0.0.1';

        $served = $router->dispatch($anonymous);
        $this->assertSame(401, $served->statusCode);
        $this->assertSame(
            0,
            $handlerCalls,
            'the gate must short-circuit before the handler runs — zero invocations'
        );

        /** @var array<string, mixed> $gateBody */
        $gateBody = json_decode((string) $served->body, true);
        $this->assertSame('auth.required', $gateBody['code'] ?? null);

        // The gate republishes context for authenticated legs; reset between
        // dispatches so each leg enters exactly as a fresh request would.
        RequestContext::setUserId(null);
        RequestContext::setProfileId(null);

        $authenticated = new Request();
        $authenticated->method = 'POST';
        $authenticated->path = '/api/v1/sessions/any-session/complete';
        $authenticated->remoteIp = '127.0.0.1';
        $authenticated->userId = 'user-456';

        $allowed = $router->dispatch($authenticated);
        $this->assertSame(
            1,
            $handlerCalls,
            'an authenticated identity must reach the handler exactly once'
        );
        $this->assertSame(200, $allowed->statusCode);

        RequestContext::setUserId(null);
        RequestContext::setProfileId(null);
    }
}
