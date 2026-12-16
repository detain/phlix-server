<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Dlna;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Phlix\Casting\CastPollBudget;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Dlna\PlayToSession;
use Phlix\Dlna\RendererControlClient;
use Phlix\Session\PlaybackController;

class PlayToSessionTest extends TestCase
{
    /** @var RendererControlClient&MockObject */
    private RendererControlClient $clientMock;
    /** @var PlaybackController&MockObject */
    private PlaybackController $playbackControllerMock;
    private StructuredLogger $logger;

    #[\Override]
    protected function setUp(): void
    {
        $this->clientMock = $this->createMock(RendererControlClient::class);
        $this->playbackControllerMock = $this->createMock(PlaybackController::class);
        $this->logger = $this->createMock(StructuredLogger::class);
        CastPollBudget::reset();
    }

    #[\Override]
    protected function tearDown(): void
    {
        CastPollBudget::reset();

        parent::tearDown();
    }

    public function testSetMediaItemUpdatesSessionState(): void
    {
        $session = new PlayToSession(
            'session-123',
            'renderer-1',
            'Living Room TV',
            $this->clientMock,
            $this->playbackControllerMock,
            $this->logger
        );

        $this->clientMock
            ->expects($this->once())
            ->method('setAvTransportUri')
            ->with('http://example.com/media.m3u8', '<DIDL>test</DIDL>')
            ->willReturn(['CurrentState' => 'STOPPED']);

        $session->setMediaItem('item-1', 'http://example.com/media.m3u8', '<DIDL>test</DIDL>');

        $this->assertEquals(PlayToSession::STATE_BUFFERING, $session->getState());
        $this->assertEquals('session-123', $session->getSessionId());
        $this->assertEquals('renderer-1', $session->getRendererId());
        $this->assertEquals('Living Room TV', $session->getRendererName());
    }

    public function testPlayTransitionsToPlaying(): void
    {
        $session = new PlayToSession(
            'session-123',
            'renderer-1',
            'Living Room TV',
            $this->clientMock,
            $this->playbackControllerMock,
            $this->logger
        );

        // First set media
        $this->clientMock
            ->method('setAvTransportUri')
            ->willReturn(['CurrentState' => 'STOPPED']);

        $session->setMediaItem('item-1', 'http://example.com/media.m3u8', '');

        // Then play
        $this->clientMock
            ->expects($this->once())
            ->method('play')
            ->with('1')
            ->willReturn(['CurrentState' => 'PLAYING']);

        $session->play();

        $this->assertEquals(PlayToSession::STATE_PLAYING, $session->getState());
    }

    public function testPlayFailsWhenMediaNotSet(): void
    {
        $session = new PlayToSession(
            'session-123',
            'renderer-1',
            'Living Room TV',
            $this->clientMock,
            $this->playbackControllerMock,
            $this->logger
        );

        // Don't set media, try to play directly
        $this->clientMock
            ->expects($this->once())
            ->method('play')
            ->willReturn(['error' => 3, 'description' => 'Transport not set up']);

        $session->play();

        // State should not change to playing
        $this->assertNotEquals(PlayToSession::STATE_PLAYING, $session->getState());
    }

    public function testPauseTransitionsToPaused(): void
    {
        $session = new PlayToSession(
            'session-123',
            'renderer-1',
            'Living Room TV',
            $this->clientMock,
            $this->playbackControllerMock,
            $this->logger
        );

        // Setup playing state
        $this->clientMock->method('setAvTransportUri')->willReturn(['CurrentState' => 'STOPPED']);
        $this->clientMock->method('play')->willReturn(['CurrentState' => 'PLAYING']);
        $this->clientMock
            ->expects($this->once())
            ->method('pause')
            ->willReturn(['CurrentState' => 'PAUSED_PLAYING']);

        $session->setMediaItem('item-1', 'http://example.com/media.m3u8', '');
        $session->play();
        $session->pause();

        $this->assertEquals(PlayToSession::STATE_PAUSED, $session->getState());
    }

    public function testStopTransitionsToStopped(): void
    {
        $session = new PlayToSession(
            'session-123',
            'renderer-1',
            'Living Room TV',
            $this->clientMock,
            $this->playbackControllerMock,
            $this->logger
        );

        // Setup playing state
        $this->clientMock->method('setAvTransportUri')->willReturn(['CurrentState' => 'STOPPED']);
        $this->clientMock->method('play')->willReturn(['CurrentState' => 'PLAYING']);
        $this->clientMock
            ->expects($this->once())
            ->method('stop')
            ->willReturn(['CurrentState' => 'STOPPED']);

        $session->setMediaItem('item-1', 'http://example.com/media.m3u8', '');
        $session->play();
        $session->stop();

        $this->assertEquals(PlayToSession::STATE_STOPPED, $session->getState());
    }

    public function testSeekCallsRendererSeek(): void
    {
        $session = new PlayToSession(
            'session-123',
            'renderer-1',
            'Living Room TV',
            $this->clientMock,
            $this->playbackControllerMock,
            $this->logger
        );

        // 5 minutes 30 seconds = 330 seconds = 3300000000 ticks
        $seekTarget = '00:05:30';

        $this->clientMock
            ->expects($this->once())
            ->method('seek')
            ->with($seekTarget)
            ->willReturn(['CurrentState' => 'PLAYING']);

        $session->seek(3300000000);
    }

    public function testSeekConvertsTicksToTimeString(): void
    {
        $session = new PlayToSession(
            'session-123',
            'renderer-1',
            'Living Room TV',
            $this->clientMock,
            $this->playbackControllerMock,
            $this->logger
        );

        // 1 hour 2 minutes 3 seconds = 3723 seconds = 37230000000 ticks
        $seekTarget = '01:02:03';

        $this->clientMock
            ->expects($this->once())
            ->method('seek')
            ->with($seekTarget)
            ->willReturn(['CurrentState' => 'PLAYING']);

        $session->seek(37230000000);
    }

    public function testSyncFromRendererUpdatesPosition(): void
    {
        $session = new PlayToSession(
            'session-123',
            'renderer-1',
            'Living Room TV',
            $this->clientMock,
            $this->playbackControllerMock,
            $this->logger
        );

        // Set up initial state
        $this->clientMock->method('setAvTransportUri')->willReturn(['CurrentState' => 'STOPPED']);
        $this->clientMock->method('play')->willReturn(['CurrentState' => 'PLAYING']);
        $this->clientMock->method('getPositionInfo')->willReturn([
            'RelTime' => '00:10:30',
            'TrackDuration' => '01:30:00',
        ]);

        $session->setMediaItem('item-1', 'http://example.com/media.m3u8', '');
        $session->play();

        // Initial position should be 0
        $this->assertEquals(0, $session->getPosition());

        // Sync should update position
        $session->syncFromRenderer();

        // 10 minutes 30 seconds = 630 seconds = 6300000000 ticks
        $this->assertEquals(6300000000, $session->getPosition());
    }

    public function testGetPositionReturnsCurrentPosition(): void
    {
        $session = new PlayToSession(
            'session-123',
            'renderer-1',
            'Living Room TV',
            $this->clientMock,
            $this->playbackControllerMock,
            $this->logger
        );

        $this->assertEquals(0, $session->getPosition());
    }

    public function testGetStateReturnsCurrentState(): void
    {
        $session = new PlayToSession(
            'session-123',
            'renderer-1',
            'Living Room TV',
            $this->clientMock,
            $this->playbackControllerMock,
            $this->logger
        );

        $this->assertEquals(PlayToSession::STATE_IDLE, $session->getState());
    }

    public function testOnStateChangeCallbackIsCalled(): void
    {
        $session = new PlayToSession(
            'session-123',
            'renderer-1',
            'Living Room TV',
            $this->clientMock,
            $this->playbackControllerMock,
            $this->logger
        );

        $stateChanges = [];
        $session->onStateChange(function (string $state) use (&$stateChanges) {
            $stateChanges[] = $state;
        });

        // Set media to trigger state change
        $this->clientMock->method('setAvTransportUri')->willReturn(['CurrentState' => 'STOPPED']);

        $session->setMediaItem('item-1', 'http://example.com/media.m3u8', '');

        $this->assertContains(PlayToSession::STATE_BUFFERING, $stateChanges);
    }

    public function testFailedPollKeepsLastPositionAndNeverWritesZero(): void
    {
        $session = new PlayToSession(
            'session-123',
            'renderer-1',
            'Living Room TV',
            $this->clientMock,
            $this->playbackControllerMock,
            $this->logger
        );

        $this->clientMock->method('setAvTransportUri')->willReturn(['CurrentState' => 'STOPPED']);
        $this->clientMock->method('play')->willReturn(['CurrentState' => 'PLAYING']);
        $this->clientMock->method('getPositionInfo')->willReturnOnConsecutiveCalls(
            ['RelTime' => '00:10:30'],
            ['error' => 1, 'description' => 'Connection failed'],
            ['error' => 1, 'description' => 'Connection failed']
        );

        // One report for the successful sync that moved the position.
        $this->playbackControllerMock->expects($this->once())->method('reportProgress');

        $session->setMediaItem('item-1', 'http://example.com/media.m3u8', '');
        $session->play();

        $session->syncFromRenderer();
        $this->assertEquals(6300000000, $session->getPosition());

        // Failed polls: position kept, session alive (below the failure cap).
        $session->syncFromRenderer();
        $session->syncFromRenderer();

        $this->assertEquals(6300000000, $session->getPosition());
        $this->assertEquals(PlayToSession::STATE_PLAYING, $session->getState());
    }

    public function testMissingRelTimeDoesNotFabricateZeroPosition(): void
    {
        $session = new PlayToSession(
            'session-123',
            'renderer-1',
            'Living Room TV',
            $this->clientMock,
            $this->playbackControllerMock,
            $this->logger
        );

        $this->clientMock->method('setAvTransportUri')->willReturn(['CurrentState' => 'STOPPED']);
        $this->clientMock->method('play')->willReturn(['CurrentState' => 'PLAYING']);
        $this->clientMock->method('getPositionInfo')->willReturnOnConsecutiveCalls(
            ['RelTime' => '00:10:30'],
            [] // success envelope without RelTime
        );

        $this->playbackControllerMock->expects($this->once())->method('reportProgress');

        $session->setMediaItem('item-1', 'http://example.com/media.m3u8', '');
        $session->play();
        $session->syncFromRenderer();
        $session->syncFromRenderer();

        $this->assertEquals(6300000000, $session->getPosition());
    }

    public function testConsecutivePollFailuresTearDownSession(): void
    {
        $session = new PlayToSession(
            'session-123',
            'renderer-1',
            'Living Room TV',
            $this->clientMock,
            $this->playbackControllerMock,
            $this->logger
        );

        $this->clientMock->method('setAvTransportUri')->willReturn(['CurrentState' => 'STOPPED']);
        $this->clientMock->method('play')->willReturn(['CurrentState' => 'PLAYING']);
        $this->clientMock->method('stop')->willReturn(['CurrentState' => 'STOPPED']);
        $this->clientMock->method('getPositionInfo')->willReturnOnConsecutiveCalls(
            ['RelTime' => '00:10:30'],
            ['error' => 1, 'description' => 'Connection failed'],
            ['error' => 1, 'description' => 'Connection failed'],
            ['error' => 1, 'description' => 'Connection failed']
        );

        $session->setMediaItem('item-1', 'http://example.com/media.m3u8', '');
        $session->play();

        $session->syncFromRenderer(); // success
        $this->assertEquals(PlayToSession::STATE_PLAYING, $session->getState());

        $session->syncFromRenderer(); // failure 1
        $session->syncFromRenderer(); // failure 2
        $this->assertEquals(PlayToSession::STATE_PLAYING, $session->getState());

        $session->syncFromRenderer(); // failure 3 → tear down
        $this->assertEquals(PlayToSession::STATE_IDLE, $session->getState());
    }

    public function testSetMediaItemFailureKeepsSessionIdle(): void
    {
        $session = new PlayToSession(
            'session-123',
            'renderer-1',
            'Living Room TV',
            $this->clientMock,
            $this->playbackControllerMock,
            $this->logger
        );

        $this->clientMock->method('setAvTransportUri')
            ->willReturn(['error' => 3, 'description' => 'SOAP fault']);

        $session->setMediaItem('item-1', 'http://example.com/media.m3u8', '');

        $this->assertEquals(PlayToSession::STATE_IDLE, $session->getState());
    }

    /**
     * [S-server-devices-05] Admission control: with the process-wide poll
     * budget spent on other sessions' blocking fetches, a tick is SKIPPED —
     * the renderer is never asked, no strike is charged, and no foreign slot
     * is released. The first tick that gets a slot polls normally, and only
     * THEN can device failures start counting.
     */
    public function testPollBudgetExhaustionSkipsTickWithoutChargingStrike(): void
    {
        $session = new PlayToSession(
            'session-123',
            'renderer-1',
            'Living Room TV',
            $this->clientMock,
            $this->playbackControllerMock,
            $this->logger
        );

        $strike = new \ReflectionProperty(PlayToSession::class, 'consecutivePollFailures');
        $strike->setAccessible(true);

        for ($i = 0; $i < CastPollBudget::MAX_ACTIVE_POLLS; $i++) {
            $this->assertTrue(CastPollBudget::tryBegin());
        }

        // The renderer must be asked EXACTLY once across both ticks: the
        // skipped tick never reaches the client, the admitted tick does.
        $this->clientMock->expects($this->once())->method('getPositionInfo')
            ->willReturn(['error' => 1, 'description' => 'Connection failed']);

        $session->syncFromRenderer();

        $this->assertSame(
            0,
            $strike->getValue($session),
            'a congestion skip must not be charged as a device poll failure'
        );
        $this->assertSame(
            CastPollBudget::MAX_ACTIVE_POLLS,
            CastPollBudget::inFlight(),
            'a skipped tick must not release slots it never owned'
        );

        // Free one slot: the next tick is admitted, polls, and its failure
        // is a real device strike.
        CastPollBudget::end();

        $session->syncFromRenderer();

        $this->assertSame(1, $strike->getValue($session));
        $this->assertSame(
            CastPollBudget::MAX_ACTIVE_POLLS - 1,
            CastPollBudget::inFlight(),
            'an admitted tick must leave the budget balanced (begin paired with end)'
        );
    }
}
