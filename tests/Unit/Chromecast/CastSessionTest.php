<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Chromecast;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Phlix\Casting\CastPollBudget;
use Phlix\Chromecast\CastApiClient;
use Phlix\Chromecast\CastDevice;
use Phlix\Chromecast\CastSession;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Session\PlaybackController;

class CastSessionTest extends TestCase
{
    /** @var CastApiClient&MockObject */
    private CastApiClient $clientMock;
    private PlaybackController $playbackControllerMock;
    private StructuredLogger $loggerMock;
    private CastDevice $device;

    #[\Override]
    protected function setUp(): void
    {
        $this->clientMock = $this->createMock(CastApiClient::class);
        $this->playbackControllerMock = $this->createMock(PlaybackController::class);
        $this->loggerMock = $this->createMock(StructuredLogger::class);
        $this->device = new CastDevice(
            'device-123',
            'Test Chromecast',
            '192.168.1.100',
            8009,
            'Chromecast Ultra',
            'uuid-456'
        );
        CastPollBudget::reset();
    }

    #[\Override]
    protected function tearDown(): void
    {
        CastPollBudget::reset();
        parent::tearDown();
    }

    public function testLaunchAppTransitionsState(): void
    {
        $session = new CastSession(
            'session-123',
            $this->device,
            $this->clientMock,
            $this->playbackControllerMock,
            $this->loggerMock
        );

        $this->assertEquals(CastSession::STATE_IDLE, $session->getState());

        $this->clientMock
            ->expects($this->once())
            ->method('launchApp')
            ->with(CastApiClient::APP_ID_DEFAULT)
            ->willReturn(['transportId' => 'transport-abc']);

        $result = $session->launchApp();

        $this->assertEquals(CastSession::STATE_APP_RUNNING, $session->getState());
        $this->assertEquals('session-123', $session->getSessionId());
        $this->assertEquals($this->device, $session->getDevice());
        $this->assertEquals(['transportId' => 'transport-abc'], $result);
    }

    public function testLoadMediaSetsSessionAndStartsPlayer(): void
    {
        $session = new CastSession(
            'session-123',
            $this->device,
            $this->clientMock,
            $this->playbackControllerMock,
            $this->loggerMock
        );

        $this->clientMock
            ->expects($this->once())
            ->method('loadMedia')
            ->with(
                'http://example.com/stream.m3u8',
                'application/x-mpegurl',
                $this->callback(function ($metadata) {
                    return isset($metadata['title']) && $metadata['title'] === 'Test Video';
                })
            )
            ->willReturn(['transportId' => 'transport-abc', 'success' => true]);

        $result = $session->loadMedia(
            'http://example.com/stream.m3u8',
            'application/x-mpegurl',
            3600,
            'Test Video',
            'http://example.com/thumb.jpg'
        );

        $this->assertEquals(CastSession::STATE_PLAYING, $session->getState());
    }

    public function testPlayTransitionsToPlaying(): void
    {
        $session = new CastSession(
            'session-123',
            $this->device,
            $this->clientMock,
            $this->playbackControllerMock,
            $this->loggerMock
        );

        // First set media to get into a non-idle state
        $this->clientMock
            ->method('loadMedia')
            ->willReturn(['success' => true]);

        $session->loadMedia('http://example.com/stream.m3u8', 'application/x-mpegurl');

        // Then test play
        $this->clientMock
            ->expects($this->once())
            ->method('sendMediaCommand')
            ->with('PLAY')
            ->willReturn(['playerState' => 'PLAYING']);

        $result = $session->play();

        $this->assertEquals(CastSession::STATE_PLAYING, $session->getState());
    }

    public function testPauseTransitionsToPaused(): void
    {
        $session = new CastSession(
            'session-123',
            $this->device,
            $this->clientMock,
            $this->playbackControllerMock,
            $this->loggerMock
        );

        // First set media
        $this->clientMock
            ->method('loadMedia')
            ->willReturn(['success' => true]);

        $session->loadMedia('http://example.com/stream.m3u8', 'application/x-mpegurl');

        // Then pause
        $this->clientMock
            ->expects($this->once())
            ->method('sendMediaCommand')
            ->with('PAUSE')
            ->willReturn(['playerState' => 'PAUSED']);

        $result = $session->pause();

        $this->assertEquals(CastSession::STATE_PAUSED, $session->getState());
    }

    public function testSeekSendsSeekCommand(): void
    {
        $session = new CastSession(
            'session-123',
            $this->device,
            $this->clientMock,
            $this->playbackControllerMock,
            $this->loggerMock
        );

        // First set media
        $this->clientMock
            ->method('loadMedia')
            ->willReturn(['success' => true]);

        $session->loadMedia('http://example.com/stream.m3u8', 'application/x-mpegurl');

        // Then seek
        $this->clientMock
            ->expects($this->once())
            ->method('sendMediaCommand')
            ->with('SEEK', ['currentTime' => 120]) // 120 seconds = 120000 ms
            ->willReturn(['success' => true]);

        $result = $session->seek(120000); // 120000 ms = 120 seconds

        $this->assertSame(['success' => true], $result);
    }

    public function testStopResetsState(): void
    {
        $session = new CastSession(
            'session-123',
            $this->device,
            $this->clientMock,
            $this->playbackControllerMock,
            $this->loggerMock
        );

        // First set media
        $this->clientMock
            ->method('loadMedia')
            ->willReturn(['success' => true]);

        $session->loadMedia('http://example.com/stream.m3u8', 'application/x-mpegurl');

        // Then stop
        $this->clientMock
            ->expects($this->once())
            ->method('sendMediaCommand')
            ->with('STOP')
            ->willReturn(['success' => true]);

        $result = $session->stop();

        $this->assertEquals(CastSession::STATE_IDLE, $session->getState());
    }

    public function testGetMediaStatusParsesCurrentTime(): void
    {
        $session = new CastSession(
            'session-123',
            $this->device,
            $this->clientMock,
            $this->playbackControllerMock,
            $this->loggerMock
        );

        // Set media first
        $this->clientMock
            ->method('loadMedia')
            ->willReturn(['success' => true]);

        $session->loadMedia('http://example.com/stream.m3u8', 'application/x-mpegurl');

        // Mock getMediaStatus to return position
        $this->clientMock
            ->expects($this->once())
            ->method('getMediaStatus')
            ->willReturn([
                'status' => [
                    [
                        'currentTime' => 65.5, // seconds
                        'playerState' => 'PLAYING',
                    ]
                ]
            ]);

        $status = $session->getMediaStatus();

        $this->assertArrayHasKey('status', $status);
    }

    public function testSessionStateConstants(): void
    {
        $this->assertEquals('idle', CastSession::STATE_IDLE);
        $this->assertEquals('app_launching', CastSession::STATE_APP_LAUNCHING);
        $this->assertEquals('app_running', CastSession::STATE_APP_RUNNING);
        $this->assertEquals('playing', CastSession::STATE_PLAYING);
        $this->assertEquals('paused', CastSession::STATE_PAUSED);
        $this->assertEquals('buffering', CastSession::STATE_BUFFERING);
    }

    /**
     * [S-server-devices-05 r2] Site-level conviction of the poll-budget gate
     * wiring in CastSession::pollMediaStatusOnce(); mirrors the DLNA site
     * test in PlayToSessionTest. Dropping or inverting the tryBegin/end gate
     * at this site would otherwise ship silent.
     *
     * Skipped tick: the device is never asked, no strike is charged, and no
     * foreign slot is released. Admitted tick: it polls, it strikes, and the
     * budget leaves the tick balanced (begin paired with end).
     */
    public function testPollBudgetExhaustionSkipsTickWithoutChargingStrike(): void
    {
        $session = new CastSession(
            'session-123',
            $this->device,
            $this->clientMock,
            $this->playbackControllerMock,
            $this->loggerMock
        );

        $strike = new \ReflectionProperty(CastSession::class, 'consecutivePollFailures');
        $strike->setAccessible(true);
        $tick = new \ReflectionMethod(CastSession::class, 'pollMediaStatusOnce');
        $tick->setAccessible(true);

        for ($i = 0; $i < CastPollBudget::MAX_ACTIVE_POLLS; $i++) {
            $this->assertTrue(CastPollBudget::tryBegin());
        }

        // The device must be asked EXACTLY once across both ticks: the
        // skipped tick never reaches the client, the admitted tick does.
        $this->clientMock
            ->expects($this->once())
            ->method('getMediaStatus')
            ->willThrowException(new \RuntimeException('budget-test double refusal'));

        $tick->invoke($session);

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

        $tick->invoke($session);

        $this->assertSame(1, $strike->getValue($session));
        $this->assertSame(
            CastPollBudget::MAX_ACTIVE_POLLS - 1,
            CastPollBudget::inFlight(),
            'an admitted tick must leave the budget balanced (begin paired with end)'
        );
    }
}
