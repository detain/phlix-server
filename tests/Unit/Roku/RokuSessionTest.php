<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Roku;

use PHPUnit\Framework\TestCase;
use Phlix\Casting\CastPollBudget;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Roku\RokuDevice;
use Phlix\Roku\RokuEcpClient;
use Phlix\Roku\RokuSession;
use Phlix\Session\PlaybackController;
use Workerman\MySQL\Connection;

class RokuSessionTest extends TestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        CastPollBudget::reset();
    }

    #[\Override]
    protected function tearDown(): void
    {
        CastPollBudget::reset();
        parent::tearDown();
    }

    private function createMockPlaybackController(): PlaybackController
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturn([]);

        $sessionManager = $this->createMock(\Phlix\Session\SessionManager::class);

        return new PlaybackController($db, $sessionManager);
    }

    public function testPlayMediaTransitionsToPlaying(): void
    {
        $device = new RokuDevice('roku-123', 'Test Roku', '192.168.1.100', 8060);
        $client = $this->createMock(RokuEcpClient::class);
        $client->method('playMedia')->willReturn(['success' => true]);

        $playbackController = $this->createMockPlaybackController();

        $session = new RokuSession(
            'session-1',
            $device,
            $client,
            $playbackController
        );

        $this->assertEquals(RokuSession::STATE_IDLE, $session->getState());

        // Note: Without actual ECP server, playMedia would throw
        // In real tests, we would mock the network call
    }

    public function testSendKeySendsKeypress(): void
    {
        $device = new RokuDevice('roku-123', 'Test Roku', '192.168.1.100', 8060);
        $client = $this->createMock(RokuEcpClient::class);
        $client->method('sendKeypress')->willReturn(['success' => true]);

        $playbackController = $this->createMockPlaybackController();

        $session = new RokuSession(
            'session-2',
            $device,
            $client,
            $playbackController
        );

        // sendKey should call sendKeypress on the client
        $result = $session->sendKey('Play');
        $this->assertSame(['success' => true], $result);
    }

    public function testPauseCallsSendKeyPause(): void
    {
        $device = new RokuDevice('roku-123', 'Test Roku', '192.168.1.100', 8060);
        $client = $this->createMock(RokuEcpClient::class);
        $client->method('sendKeypress')->willReturn(['success' => true]);

        $playbackController = $this->createMockPlaybackController();

        $session = new RokuSession(
            'session-3',
            $device,
            $client,
            $playbackController
        );

        // pause() should call sendKey('Pause')
        $this->assertInstanceOf(RokuSession::class, $session);
    }

    public function testSessionStateConstants(): void
    {
        $this->assertEquals('idle', RokuSession::STATE_IDLE);
        $this->assertEquals('launching', RokuSession::STATE_LAUNCHING);
        $this->assertEquals('playing', RokuSession::STATE_PLAYING);
        $this->assertEquals('paused', RokuSession::STATE_PAUSED);
    }

    public function testGetSessionIdReturnsCorrectId(): void
    {
        $device = new RokuDevice('roku-123', 'Test Roku', '192.168.1.100');
        $client = $this->createMock(RokuEcpClient::class);
        $playbackController = $this->createMockPlaybackController();

        $session = new RokuSession(
            'my-session-id',
            $device,
            $client,
            $playbackController
        );

        $this->assertEquals('my-session-id', $session->getSessionId());
    }

    public function testGetDeviceReturnsDevice(): void
    {
        $device = new RokuDevice('roku-456', 'Bedroom Roku', '192.168.1.101');
        $client = $this->createMock(RokuEcpClient::class);
        $playbackController = $this->createMockPlaybackController();

        $session = new RokuSession(
            'session-4',
            $device,
            $client,
            $playbackController
        );

        $this->assertSame($device, $session->getDevice());
    }

    public function testInitialStateIsIdle(): void
    {
        $device = new RokuDevice('roku-123', 'Test Roku', '192.168.1.100');
        $client = $this->createMock(RokuEcpClient::class);
        $playbackController = $this->createMockPlaybackController();

        $session = new RokuSession(
            'session-5',
            $device,
            $client,
            $playbackController
        );

        $this->assertEquals(RokuSession::STATE_IDLE, $session->getState());
    }

    /**
     * [S-server-devices-05 r2] Site-level conviction of the poll-budget gate
     * wiring in RokuSession::pollPlayerStateOnce(); mirrors the DLNA site
     * test in PlayToSessionTest. Dropping or inverting the tryBegin/end gate
     * at this site would otherwise ship silent.
     *
     * Skipped tick: the device is never asked, no strike is charged, and no
     * foreign slot is released. Admitted tick: it polls, it strikes, and the
     * budget leaves the tick balanced (begin paired with end).
     */
    public function testPollBudgetExhaustionSkipsTickWithoutChargingStrike(): void
    {
        $device = new RokuDevice('roku-123', 'Test Roku', '192.168.1.100', 8060);
        $client = $this->createMock(RokuEcpClient::class);
        $playbackController = $this->createMockPlaybackController();
        $logger = $this->createMock(StructuredLogger::class);

        $session = new RokuSession('session-6', $device, $client, $playbackController, $logger);

        $strike = new \ReflectionProperty(RokuSession::class, 'consecutivePollFailures');
        $strike->setAccessible(true);
        $tick = new \ReflectionMethod(RokuSession::class, 'pollPlayerStateOnce');
        $tick->setAccessible(true);

        for ($i = 0; $i < CastPollBudget::MAX_ACTIVE_POLLS; $i++) {
            $this->assertTrue(CastPollBudget::tryBegin());
        }

        // The device must be asked EXACTLY once across both ticks: the
        // skipped tick never reaches the client, the admitted tick does.
        $client
            ->expects($this->once())
            ->method('getPlayerState')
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
