<?php

/**
 * Phlix test suite component: DLNA.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Dlna;

use PHPUnit\Framework\TestCase;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Dlna\RendererControlClient;

/**
 * Control-plane unit tests for RendererControlClient (S-server-devices-17).
 *
 * This file used to sit under #[Group('network')]: every test dialed a real
 * SOAP request at a hardcoded LAN renderer (192.168.1.100) and asserted only
 * `assertGreaterThanOrEqual(0, count($result))` — a check that passes for any
 * array, so nothing was verified and, exiled from the default run, nothing
 * executed in CI. The suite now rides the protected postSoap() transport seam:
 * each SOAP verb, the envelope escaping, and every parse branch are driven
 * with recorded request bytes and canned responses, so these checks execute
 * on a LAN-isolated sandbox without opening a single socket.
 *
 * URL-shape laws (constructor accept/reject, trailing-slash trim) are pinned
 * by RendererControlClientLanGateTest and deliberately not duplicated here.
 * Genuinely device-bound suites (HdHomeRunDiscoveryTest, PluginCatalogServiceTest,
 * PluginFieldHelpLinkCoverageTest) keep the phpunit.xml network-group exile;
 * those need a real device when opted in with --group network.
 */
class RendererControlClientTest extends TestCase
{
    private const ENDPOINT = 'http://192.168.1.100:8200/control/AVTransport';

    /** SOAP action header namespace (spec constant, spelled literally here — the class const is private). */
    private const SERVICE_TYPE = 'urn:schemas-upnp-org:service:AVTransport:1';

    private StructuredLogger $logger;

    #[\Override]
    protected function setUp(): void
    {
        $this->logger = $this->createMock(StructuredLogger::class);
    }

    /**
     * A renderer client whose postSoap() seam records the four seam arguments
     * and replays queued raw responses. A null queue entry means "connection
     * failed" — the exact production return contract of the seam. With no
     * queue given, each action is answered by an empty success response.
     *
     * @param list<string|null>|null $replies
     */
    private function double(?array $replies = null): RecordingRendererControlDouble
    {
        return new RecordingRendererControlDouble($this->logger, $replies);
    }

    public function testEveryVerbTargetsTheRendererWithItsOwnSoapAction(): void
    {
        $verbs = [
            ['setAvTransportUri', 'SetAVTransportURI', static fn (RendererControlClient $c): array => $c->setAvTransportUri('http://example.test/a.mp4', '')],
            ['play', 'Play', static fn (RendererControlClient $c): array => $c->play('1')],
            ['pause', 'Pause', static fn (RendererControlClient $c): array => $c->pause()],
            ['stop', 'Stop', static fn (RendererControlClient $c): array => $c->stop()],
            ['seek', 'Seek', static fn (RendererControlClient $c): array => $c->seek('00:05:30')],
            ['getTransportInfo', 'GetTransportInfo', static fn (RendererControlClient $c): array => $c->getTransportInfo()],
            ['getPositionInfo', 'GetPositionInfo', static fn (RendererControlClient $c): array => $c->getPositionInfo()],
            ['getMediaInfo', 'GetMediaInfo', static fn (RendererControlClient $c): array => $c->getMediaInfo()],
        ];

        foreach ($verbs as [$method, $action, $invoke]) {
            $client = $this->double();

            $invoke($client);

            $this->assertCount(1, $client->calls, $method . ' must dispatch exactly one SOAP request');
            $call = $client->calls[0];
            $this->assertSame(self::ENDPOINT, $call['url'], $method . ' must POST to the constructed endpoint');
            $this->assertSame($action, $call['action'], $method . ' must carry action ' . $action);
            $this->assertSame(
                self::SERVICE_TYPE . '#' . $action,
                $call['soapAction'],
                $method . ' must send the SOAPACTION header in service-namespace#action form'
            );
        }
    }

    public function testSetAvTransportUriEnvelopeCarriesEscapedUriAndMetadata(): void
    {
        $client = $this->double();

        $client->setAvTransportUri(
            'http://example.test/a&b<c>"d"',
            '<DIDL-lite>Joe\'s</DIDL-lite>'
        );

        $envelope = $client->calls[0]['envelope'];

        $this->assertStringContainsString(
            '<u:SetAVTransportURI xmlns:u="' . self::SERVICE_TYPE . '">',
            $envelope
        );
        $this->assertStringContainsString('<InstanceID>0</InstanceID>', $envelope);
        // XML-significant characters in caller data must arrive escaped.
        $this->assertStringContainsString(
            '<CurrentURI>http://example.test/a&amp;b&lt;c&gt;&quot;d&quot;</CurrentURI>',
            $envelope
        );
        $this->assertStringContainsString(
            '<CurrentURIMetaData>&lt;DIDL-lite&gt;Joe&apos;s&lt;/DIDL-lite&gt;</CurrentURIMetaData>',
            $envelope
        );
    }

    public function testPlayAndSeekEnvelopesCarrySpeedAndRelTimeArguments(): void
    {
        $playClient = $this->double();
        $playClient->play('2');
        $playEnvelope = $playClient->calls[0]['envelope'];
        $this->assertStringContainsString('<Speed>2</Speed>', $playEnvelope);
        $this->assertStringContainsString('<InstanceID>0</InstanceID>', $playEnvelope);

        $seekClient = $this->double();
        $seekClient->seek('00:05:30');
        $seekEnvelope = $seekClient->calls[0]['envelope'];
        $this->assertStringContainsString('<Unit>REL_TIME</Unit>', $seekEnvelope);
        $this->assertStringContainsString('<Target>00:05:30</Target>', $seekEnvelope);
    }

    public function testTransportInfoResponseParsesNestedValues(): void
    {
        $client = $this->double([
            '<Envelope xmlns="http://schemas.xmlsoap.org/soap/envelope/"><Body>'
            . '<GetTransportInfoResponse xmlns="urn:schemas-upnp-org:service:AVTransport:1">'
            . '<CurrentTransportState>PLAYING</CurrentTransportState>'
            . '<CurrentTransportStatus>OK</CurrentTransportStatus>'
            . '</GetTransportInfoResponse></Body></Envelope>',
        ]);

        $result = $client->getTransportInfo();

        $this->assertFalse(RendererControlClient::failed($result));
        $this->assertSame([
            'GetTransportInfoResponse' => [
                'CurrentTransportState' => ['value' => 'PLAYING'],
                'CurrentTransportStatus' => ['value' => 'OK'],
            ],
        ], $result);
    }

    public function testPositionInfoResponseParsesTrackAndTimes(): void
    {
        $client = $this->double([
            '<Envelope xmlns="http://schemas.xmlsoap.org/soap/envelope/"><Body>'
            . '<GetPositionInfoResponse xmlns="urn:schemas-upnp-org:service:AVTransport:1">'
            . '<TrackDuration>00:04:20</TrackDuration>'
            . '<RelTime>00:01:10</RelTime>'
            . '<Track>1</Track>'
            . '</GetPositionInfoResponse></Body></Envelope>',
        ]);

        $result = $client->getPositionInfo();

        $this->assertFalse(RendererControlClient::failed($result));
        $this->assertSame([
            'GetPositionInfoResponse' => [
                'TrackDuration' => ['value' => '00:04:20'],
                'RelTime' => ['value' => '00:01:10'],
                'Track' => ['value' => 1],
            ],
        ], $result);
    }

    public function testEmptyActionResponseIsSuccess(): void
    {
        $client = $this->double();

        $result = $client->play();

        $this->assertSame(['PlayResponse' => []], $result);
        $this->assertFalse(RendererControlClient::failed($result));
    }

    public function testConnectionFailureIsErrorEnvelopeOne(): void
    {
        $client = $this->double([null]);

        $result = $client->stop();

        $this->assertSame(['error' => 1, 'description' => 'Connection failed'], $result);
        $this->assertTrue(RendererControlClient::failed($result));
        $this->assertSame('Connection failed', RendererControlClient::errorDescription($result));
    }

    public function testUnparseableBodyIsErrorEnvelopeTwo(): void
    {
        $client = $this->double(['<? this is not xml']);

        $result = $client->getTransportInfo();

        $this->assertSame(['error' => 2, 'description' => 'Invalid XML response'], $result);
    }

    public function testSoapFaultIsErrorEnvelopeThreeCarryingFaultString(): void
    {
        $client = $this->double([
            '<Envelope xmlns="http://schemas.xmlsoap.org/soap/envelope/"><Body>'
            . '<Fault><faultcode>s:Client</faultcode><faultstring>UPnPError: 718</faultstring></Fault>'
            . '</Body></Envelope>',
        ]);

        $result = $client->setAvTransportUri('http://example.test/a.mp4', '');

        $this->assertSame(['error' => 3, 'description' => 'UPnPError: 718'], $result);
    }

    public function testUnexpectedBodyElementIsErrorEnvelopeFour(): void
    {
        $client = $this->double([
            '<Envelope xmlns="http://schemas.xmlsoap.org/soap/envelope/"><Body>'
            . '<Ping xmlns="urn:schemas-upnp-org:service:AVTransport:1"/>'
            . '</Body></Envelope>',
        ]);

        $result = $client->getMediaInfo();

        $this->assertSame(['error' => 4, 'description' => 'No response element'], $result);
    }

    public function testFailedAndErrorDescriptionStaticContract(): void
    {
        $this->assertFalse(RendererControlClient::failed([]));
        $this->assertTrue(RendererControlClient::failed(['error' => 1]));
        $this->assertSame('Renderer control request failed', RendererControlClient::errorDescription([]));
        $this->assertSame('boom', RendererControlClient::errorDescription(['description' => 'boom']));
    }
}

/**
 * Named recording double (was an inline anonymous class): the factory's
 * declared return type must carry the recording members for PHPStan/Psalm,
 * which anonymous-class returns cannot. Records the four postSoap() seam
 * arguments and replays queued raw responses; a null queue entry means
 * "connection failed" — the exact production return contract of the seam.
 * With no queue given, each action is answered by an empty success response.
 */
final class RecordingRendererControlDouble extends RendererControlClient
{
    /** @var list<array{url:string,action:string,soapAction:string,envelope:string}> */
    public array $calls = [];

    /**
     * @param list<string|null>|null $replies canned raw bodies, consumed in order
     */
    public function __construct(StructuredLogger $logger, private ?array $replies)
    {
        parent::__construct('http://192.168.1.100:8200/control/AVTransport', $logger);
    }

    #[\Override]
    protected function postSoap(string $url, string $action, string $soapAction, string $envelope): ?string
    {
        $this->calls[] = [
            'url' => $url,
            'action' => $action,
            'soapAction' => $soapAction,
            'envelope' => $envelope,
        ];

        if ($this->replies === null) {
            return self::successXml($action);
        }

        return array_shift($this->replies);
    }

    /**
     * Default-namespace success envelope for the given action. The
     * production parser resolves the action response element under the
     * service namespace; empty-body responses are the normal success
     * shape for transport actions.
     */
    public static function successXml(string $action): string
    {
        return sprintf(
            '<Envelope xmlns="http://schemas.xmlsoap.org/soap/envelope/"><Body><%1$sResponse xmlns="urn:schemas-upnp-org:service:AVTransport:1"/></Body></Envelope>',
            $action
        );
    }
}
