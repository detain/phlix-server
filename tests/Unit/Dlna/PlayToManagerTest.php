<?php

/**
 * Phlix test suite component: DLNA.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Dlna;

use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Dlna\PlayToManager;
use Phlix\Dlna\PlayToSession;
use Phlix\Dlna\RendererControlClient;
use Phlix\Dlna\RendererDiscovery;
use Phlix\Session\PlaybackController;

/**
 * Session-lifecycle tests for PlayToManager (S-server-devices-17).
 *
 * This file used to sit under #[Group('network')]: it constructed the
 * manager over real 192.168.x renderer URLs, so the production path built a
 * real RendererControlClient and every start/stop blocked on TCP connect to
 * hardware that CI has never had. The manager now builds its control client
 * through the protected createControlClient() seam, so the whole session
 * lifecycle runs against a recording SOAP double. These tests execute in the
 * default Unit run and open no socket (acceptance: LAN-isolated sandbox).
 *
 * What is pinned here: discovery delegation, SetAVTransportURI-then-Play
 * dispatch order with the media URI in the envelope, session replacement
 * (stop-first), getSession/stopSession/getActiveSessions/stopAllSessions
 * lifecycle, renderer-not-found and missing-transport-URL null answers, and
 * the store-less fail-soft posture: a renderer that answers every verb with a
 * SOAP Fault still yields a session stuck in STATE_IDLE — it never throws.
 *
 * Shared-store behavior is PlayToManagerSharedStoreTest; the device-timeout
 * math is pinned in DlnaDeviceTest (S-server-devices-16).
 */
class PlayToManagerTest extends TestCase
{
    private const RENDERER_1_URL = 'http://192.168.1.100:8200/control/AVTransport';
    private const RENDERER_2_URL = 'http://192.168.1.101:8200/control/AVTransport';

    /** @var RendererDiscovery&MockObject */
    private RendererDiscovery $rendererDiscoveryMock;
    private PlaybackController&MockObject $playbackControllerMock;
    private StructuredLogger&MockObject $logger;

    #[\Override]
    protected function setUp(): void
    {
        $this->rendererDiscoveryMock = $this->createMock(RendererDiscovery::class);
        $this->playbackControllerMock = $this->createMock(PlaybackController::class);
        $this->logger = $this->createMock(StructuredLogger::class);
    }

    /**
     * @param list<array<string, string>> $renderers
     * @param list<string|null>|null      $nextReplies canned SOAP replies for the next built client
     */
    private function manager(array $renderers, ?array $nextReplies = null): RecordingPlayToManager
    {
        $this->rendererDiscoveryMock
            ->method('discoverRenderers')
            ->willReturn($renderers);

        $manager = new RecordingPlayToManager(
            $this->rendererDiscoveryMock,
            $this->playbackControllerMock,
            null,
            $this->logger
        );
        $manager->controlLogger = $this->logger;
        $manager->nextReplies = $nextReplies;

        return $manager;
    }

    /**
     * @return list<array<string, string>>
     */
    private function oneRenderer(): array
    {
        return [[
            'udn' => 'uuid:renderer-1',
            'friendly_name' => 'Living Room TV',
            'av_transport_url' => self::RENDERER_1_URL,
        ]];
    }

    public function testDiscoverRenderersDelegatesToRendererDiscovery(): void
    {
        $renderers = $this->oneRenderer();
        $manager = $this->manager($renderers);

        $this->assertSame($renderers, $manager->discoverRenderers());
    }

    public function testStartSessionDispatchesSetUriThenPlayAndCarriesTheMediaUri(): void
    {
        $manager = $this->manager($this->oneRenderer());

        $session = $manager->startSession('uuid:renderer-1', 'item-7', 'http://media.test/one.mp4', 'meta');

        $this->assertInstanceOf(PlayToSession::class, $session);
        $this->assertSame('uuid:renderer-1', $session->getRendererId());
        $this->assertSame('Living Room TV', $session->getRendererName());

        $client = $manager->builtClients[0];
        $this->assertSame(['SetAVTransportURI', 'Play'], $client->actions);
        $this->assertStringContainsString(
            '<CurrentURI>http://media.test/one.mp4</CurrentURI>',
            $client->calls[0]['envelope']
        );
        $this->assertSame(PlayToSession::STATE_PLAYING, $session->getState());
    }

    public function testStartingASecondSessionStopsThePreviousOneFirst(): void
    {
        $manager = $this->manager($this->oneRenderer());

        $first = $manager->startSession('uuid:renderer-1', 'item-1', 'http://media.test/one.mp4');
        $second = $manager->startSession('uuid:renderer-1', 'item-2', 'http://media.test/two.mp4');

        $this->assertNotNull($first);
        $this->assertNotNull($second);
        $this->assertNotSame($first, $second);

        // The displaced session tore down its own client before the new one started.
        $this->assertSame(['SetAVTransportURI', 'Play', 'Stop'], $manager->builtClients[0]->actions);
        $this->assertSame(['SetAVTransportURI', 'Play'], $manager->builtClients[1]->actions);
        $this->assertCount(2, $manager->builtClients);
    }

    public function testGetSessionReturnsTheActiveSessionOnlyForItsRenderer(): void
    {
        $manager = $this->manager($this->oneRenderer());

        $session = $manager->startSession('uuid:renderer-1', 'item-1', 'http://media.test/one.mp4');

        $this->assertNotNull($session);
        $this->assertSame($session, $manager->getSession('uuid:renderer-1'));
        $this->assertNull($manager->getSession('uuid:renderer-unknown'));
    }

    public function testStopSessionDispatchesStopAndEvictsTheSession(): void
    {
        $manager = $this->manager($this->oneRenderer());
        $manager->startSession('uuid:renderer-1', 'item-1', 'http://media.test/one.mp4');

        $manager->stopSession('uuid:renderer-1');

        $this->assertSame(['SetAVTransportURI', 'Play', 'Stop'], $manager->builtClients[0]->actions);
        $this->assertNull($manager->getSession('uuid:renderer-1'));
    }

    public function testStopSessionForUnknownRendererIsANoOp(): void
    {
        $manager = $this->manager($this->oneRenderer());

        $manager->stopSession('uuid:never-started');

        $this->assertSame([], $manager->builtClients);
    }

    public function testGetActiveSessionsReturnsOneSessionPerLiveRenderer(): void
    {
        $manager = $this->manager([
            ['udn' => 'uuid:renderer-1', 'friendly_name' => 'Living Room TV', 'av_transport_url' => self::RENDERER_1_URL],
            ['udn' => 'uuid:renderer-2', 'friendly_name' => 'Bedroom TV', 'av_transport_url' => self::RENDERER_2_URL],
        ]);

        $first = $manager->startSession('uuid:renderer-1', 'item-1', 'http://media.test/one.mp4');
        $second = $manager->startSession('uuid:renderer-2', 'item-2', 'http://media.test/two.mp4');

        $this->assertNotNull($first);
        $this->assertNotNull($second);

        $active = $manager->getActiveSessions();
        $this->assertCount(2, $active);
        $this->assertSame(
            ['uuid:renderer-1', 'uuid:renderer-2'],
            array_values(array_map(static fn (PlayToSession $s): string => $s->getRendererId(), $active))
        );
    }

    public function testStopAllSessionsStopsEveryLiveRendererAndEmptiesTheMap(): void
    {
        $manager = $this->manager([
            ['udn' => 'uuid:renderer-1', 'friendly_name' => 'Living Room TV', 'av_transport_url' => self::RENDERER_1_URL],
            ['udn' => 'uuid:renderer-2', 'friendly_name' => 'Bedroom TV', 'av_transport_url' => self::RENDERER_2_URL],
        ]);

        $manager->startSession('uuid:renderer-1', 'item-1', 'http://media.test/one.mp4');
        $manager->startSession('uuid:renderer-2', 'item-2', 'http://media.test/two.mp4');

        $manager->stopAllSessions();

        $this->assertSame(['SetAVTransportURI', 'Play', 'Stop'], $manager->builtClients[0]->actions);
        $this->assertSame(['SetAVTransportURI', 'Play', 'Stop'], $manager->builtClients[1]->actions);
        $this->assertSame([], $manager->getActiveSessions());
    }

    public function testStartSessionReturnsNullWhenRendererIsNotDiscovered(): void
    {
        $manager = $this->manager([]);

        $this->assertNull($manager->startSession('uuid:ghost', 'item-1', 'http://media.test/one.mp4'));
        $this->assertSame([], $manager->builtClients);
    }

    public function testStartSessionReturnsNullWhenRendererHasNoTransportUrl(): void
    {
        $manager = $this->manager([[
            'udn' => 'uuid:renderer-1',
            'friendly_name' => 'Living Room TV',
            'av_transport_url' => '',
        ]]);

        $this->assertNull($manager->startSession('uuid:renderer-1', 'item-1', 'http://media.test/one.mp4'));
        $this->assertSame([], $manager->builtClients);
    }

    public function testFaultingRendererYieldsAnIdleSessionWithoutThrowing(): void
    {
        $fault = '<Envelope xmlns="http://schemas.xmlsoap.org/soap/envelope/"><Body>'
            . '<Fault><faultcode>s:Client</faultcode><faultstring>UPnPError: 718</faultstring></Fault>'
            . '</Body></Envelope>';

        $manager = $this->manager($this->oneRenderer(), [$fault, $fault]);

        $session = $manager->startSession('uuid:renderer-1', 'item-1', 'http://media.test/one.mp4');

        // Store-less session start never throws on renderer faults (only the
        // shared-store insert path has authority to abort a start). The
        // observable posture is a live-but-idle session with both verbs burned.
        $this->assertInstanceOf(PlayToSession::class, $session);
        $this->assertSame(PlayToSession::STATE_IDLE, $session->getState());
        $this->assertSame(['SetAVTransportURI', 'Play'], $manager->builtClients[0]->actions);
    }
}

/**
 * Named recording client double (was an inline anonymous class): the
 * manager's builtClients list must carry the recording members for
 * PHPStan/Psalm, which anonymous-class types cannot express through the
 * factory's declared return type. Records the dispatched action verbs and
 * raw envelopes on the protected postSoap() seam, replaying queued canned
 * replies (null entry = SOAP Fault) or an empty success envelope.
 */
final class SessionRecordingControlClient extends RendererControlClient
{
    /** @var list<string> */
    public array $actions = [];

    /** @var list<array{action:string,envelope:string}> */
    public array $calls = [];

    /** @var list<string|null>|null */
    public ?array $replies = null;

    #[\Override]
    protected function postSoap(string $url, string $action, string $soapAction, string $envelope): ?string
    {
        $this->actions[] = $action;
        $this->calls[] = ['action' => $action, 'envelope' => $envelope];

        if ($this->replies !== null) {
            return array_shift($this->replies);
        }

        return sprintf(
            '<Envelope xmlns="http://schemas.xmlsoap.org/soap/envelope/"><Body>'
            . '<%1$sResponse xmlns="urn:schemas-upnp-org:service:AVTransport:1"/>'
            . '</Body></Envelope>',
            $action
        );
    }
}

/**
 * Named manager double: routes createControlClient() at the recording
 * client above and keeps every built client observable via public
 * builtClients.
 */
final class RecordingPlayToManager extends PlayToManager
{
    /** @var list<SessionRecordingControlClient> */
    public array $builtClients = [];

    /** @var list<string|null>|null */
    public ?array $nextReplies = null;

    public ?StructuredLogger $controlLogger = null;

    #[\Override]
    protected function createControlClient(string $avTransportUrl): RendererControlClient
    {
        $client = new SessionRecordingControlClient($avTransportUrl, $this->controlLogger);

        $client->replies = $this->nextReplies;
        $this->builtClients[] = $client;

        return $client;
    }
}
