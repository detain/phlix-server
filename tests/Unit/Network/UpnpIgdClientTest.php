<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Network;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Phlix\Common\Net\LanEndpointGuard;
use Phlix\Network\UpnpIgdClient;
use Psr\Log\NullLogger;
use ReflectionMethod;

class UpnpIgdClientTest extends TestCase
{
    private UpnpIgdClient $client;

    #[\Override]
    protected function setUp(): void
    {
        $this->client = new UpnpIgdClient(new NullLogger(), 500);
    }

    public function testDiscoverGatewayReturnsNullOnTimeout(): void
    {
        $result = $this->client->discoverGateway();
        $this->assertNull($result);
    }

    public function testGetExternalIpReturnsNullForInvalidUrl(): void
    {
        $result = $this->client->getExternalIp('http://invalid.example.com:9999/xml/device.xml');
        $this->assertNull($result);
    }

    public function testAddPortMappingReturnsFalseForInvalidUrl(): void
    {
        $result = $this->client->addPortMapping(
            'http://invalid.example.com:9999/ctrl',
            '32400',
            '192.168.1.100',
            '32400'
        );
        $this->assertFalse($result);
    }

    public function testRemovePortMappingReturnsFalseForInvalidUrl(): void
    {
        $result = $this->client->removePortMapping(
            'http://invalid.example.com:9999/ctrl',
            '32400'
        );
        $this->assertFalse($result);
    }

    // ------------------------------------------------------------------
    // devices-014: the SOAP mapping arguments are spliced into XML bodies and
    // onto sockets aimed at the gateway — illegal shapes must throw at the
    // public boundary, BEFORE any description fetch or socket opens. The
    // invalid-URL tests above prove well-formed args still degrade to false.
    // ------------------------------------------------------------------

    public function testAddPortMappingRejectsNonNumericExternalPort(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->client->addPortMapping('http://192.168.1.1:1900/ctrl', '80x', '192.168.1.100', '32400');
    }

    public function testAddPortMappingRejectsCarriageReturnExternalPort(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->client->addPortMapping(
            'http://192.168.1.1:1900/ctrl',
            "80\r\nPOST /evil HTTP/1.1",
            '192.168.1.100',
            '32400'
        );
    }

    public function testAddPortMappingRejectsOutOfRangeExternalPort(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->client->addPortMapping('http://192.168.1.1:1900/ctrl', '70000', '192.168.1.100', '32400');
    }

    public function testAddPortMappingRejectsZeroExternalPort(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->client->addPortMapping('http://192.168.1.1:1900/ctrl', '0', '192.168.1.100', '32400');
    }

    public function testAddPortMappingRejectsNonLiteralInternalClient(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->client->addPortMapping('http://192.168.1.1:1900/ctrl', '8080', 'evil.example.com', '32400');
    }

    public function testAddPortMappingRejectsForeignProtocol(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->client->addPortMapping('http://192.168.1.1:1900/ctrl', '8080', '192.168.1.100', '32400', 'HTTP');
    }

    public function testRemovePortMappingRejectsNonNumericExternalPort(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->client->removePortMapping('http://192.168.1.1:1900/ctrl', '32x');
    }

    /**
     * devices-025: the controlURL extractors are structural — a crafted device
     * document cannot bleed a controlURL across element boundaries, and text
     * inside an XML comment can no longer poison the deviceDescriptionURL branch
     * (both convictions verified red against the old regex chains in /tmp).
     */
    public function testDeviceControlUrlExtractionCannotBeSteeredOutsideStructure(): void
    {
        $wanIp = new ReflectionMethod(UpnpIgdClient::class, 'extractWanIpControlUrl');

        $bleed = '<root><service><serviceType>urn:schemas-upnp-org:service:WANIPConnection:1</serviceType></service>'
            . '<controlURL>/steered</controlURL><service></service></root>';
        $this->assertNull($wanIp->invoke(null, $bleed));

        $legit = '<root><serviceList><service>'
            . '<serviceType>urn:schemas-upnp-org:service:WANIPConnection:1</serviceType>'
            . '<scpdURL>/s.xml</scpdURL><controlURL>/real</controlURL></service></serviceList></root>';
        $this->assertSame('/real', $wanIp->invoke(null, $legit));

        $twice = '<root><service>'
            . '<serviceType>urn:schemas-upnp-org:service:WANIPConnection:1</serviceType>'
            . '<controlURL>/first</controlURL></service><service>'
            . '<serviceType>urn:schemas-upnp-org:service:WANIPConnection:1</serviceType>'
            . '<controlURL>/second</controlURL></service></root>';
        $this->assertSame('/second', $wanIp->invoke(null, $twice));

        $wanConn = new ReflectionMethod(UpnpIgdClient::class, 'extractWanConnectionControlUrl');

        $bleed2 = '<root><device><deviceType>urn:schemas-upnp-org:device:WANConnectionDevice:1</deviceType>'
            . '<other><serviceList><controlURL>/steered</controlURL></serviceList></other></device></root>';
        $this->assertNull($wanConn->invoke(null, $bleed2));

        $legit2 = '<root><device><deviceType>urn:schemas-upnp-org:device:WANConnectionDevice:1</deviceType>'
            . '<serviceList><service><controlURL>/conn</controlURL></service></serviceList></device></root>';
        $this->assertSame('/conn', $wanConn->invoke(null, $legit2));

        $desc = new ReflectionMethod(UpnpIgdClient::class, 'descriptionControlUrl');

        $poison = '<root><!-- <deviceDescriptionURL>/from-comment</deviceDescriptionURL> -->'
            . '<URLBase>http://192.168.1.1:1/</URLBase></root>';
        $this->assertNull($desc->invoke(null, $poison));

        $canonical = '<root><device><deviceType>urn:schemas-upnp-org:device:InternetGatewayDevice:1</deviceType>'
            . '<deviceList><device><deviceType>urn:schemas-upnp-org:device:WANDevice:1</deviceType>'
            . '<deviceList><device><deviceType>urn:schemas-upnp-org:device:WANConnectionDevice:1</deviceType>'
            . '<serviceList><service><controlURL>/walked</controlURL></service></serviceList></device></deviceList>'
            . '</device></deviceList></device><URLBase>http://192.168.1.1:1/</URLBase></root>';
        $this->assertSame('/walked', $desc->invoke(null, $canonical));

        $declared = '<root><device><deviceDescriptionURL>/declared</deviceDescriptionURL>'
            . '<URLBase>http://192.168.1.1:1/</URLBase></device></root>';
        $this->assertSame('/declared', $desc->invoke(null, $declared));
    }

    public function testClientCanBeInstantiated(): void
    {
        $client = new UpnpIgdClient();
        $this->assertInstanceOf(UpnpIgdClient::class, $client);
    }

    public function testClientWithCustomTimeout(): void
    {
        $client = new UpnpIgdClient(new NullLogger(), 5000);
        $this->assertInstanceOf(UpnpIgdClient::class, $client);
    }

    /**
     * H1(d): the SSDP LOCATION must be a literal IP equal to the datagram
     * source. A spoofed reply advertising the cloud-metadata endpoint from a
     * different source is refused before any socket opens.
     */
    public function testSsdpLocationMustMatchDatagramSource(): void
    {
        $notify = "NOTIFY * HTTP/1.1\r\n"
            . "HOST: 239.255.255.250:1900\r\n"
            . "LOCATION: http://169.254.169.254/latest/meta-data/\r\n\r\n";

        $method = new ReflectionMethod(UpnpIgdClient::class, 'parseSsdpResponse');

        // Reply arrives from the gateway, but the LOCATION points at metadata.
        $this->assertNull($method->invoke($this->client, $notify, '192.168.1.1'));

        // Same header pinned to its true source is accepted and normalised.
        $pinned = "HTTP/1.1 200 OK\r\n"
            . "LOCATION: http://192.168.1.1:1900/gateway.xml\r\n\r\n";
        $this->assertSame(
            'http://192.168.1.1:1900/gateway.xml',
            $method->invoke($this->client, $pinned, '192.168.1.1')
        );

        // Cross-source (host literal differs from where it came from) refuses.
        $this->assertNull($method->invoke($this->client, $pinned, '10.0.0.5'));
    }

    /**
     * H1(d): a document controlURL pointing at a foreign host must resolve to
     * null; a relative or same-host controlURL is kept.
     */
    public function testResolveUrlRejectsCrossHostControlUrl(): void
    {
        $method = new ReflectionMethod(UpnpIgdClient::class, 'resolveUrl');

        $base = 'http://192.168.1.1:1900/gateway.xml';

        $this->assertSame(
            'http://192.168.1.1:1900/wanipctrl',
            $method->invoke($this->client, $base, '/wanipctrl')
        );
        $this->assertSame(
            'http://192.168.1.1:1900/ctrl/same',
            $method->invoke($this->client, $base, 'http://192.168.1.1:1900/ctrl/same')
        );
        // Foreign absolute host.
        $this->assertNull($method->invoke($this->client, $base, 'http://10.9.9.9/ctrl'));
        // Metadata host.
        $this->assertNull($method->invoke($this->client, $base, 'http://169.254.169.254/ctrl'));
    }

    // ------------------------------------------------------------------
    // Device-lane rework (item 1): Exception 5 reply reads are bounded on
    // bytes AND idle silence — the claim that soapRequest()/asyncHttpGet()
    // were unbounded while the register said "capped the same way".
    // ------------------------------------------------------------------

    /**
     * A hostile gateway must not grow the worker without bound: the reader
     * aborts once the reply crosses the shared 1 MiB ceiling. The stream
     * position proves it STOPPED there instead of draining the socket.
     */
    public function testReadResponseBoundedAbortsOversizedReply(): void
    {
        $method = new ReflectionMethod(UpnpIgdClient::class, 'readResponseBounded');

        $stream = fopen('php://memory', 'r+b');
        $this->assertIsResource($stream);
        // No newlines: every fgets delivers a full 4095-byte chunk.
        fwrite($stream, str_repeat('A', LanEndpointGuard::MAX_RESPONSE_BYTES + 8192));
        rewind($stream);

        $result = $method->invoke($this->client, $stream);
        $consumed = ftell($stream);
        fclose($stream);

        $this->assertNull($result, 'an over-cap reply must fail loud, never buffer');
        $this->assertLessThanOrEqual(
            LanEndpointGuard::MAX_RESPONSE_BYTES + 4096,
            $consumed,
            sprintf('the reader must stop at the cap plus one fgets chunk (consumed %d)', $consumed)
        );
    }

    /**
     * Positive control: a complete short reply passes through byte-identical.
     */
    public function testReadResponseBoundedReturnsCompleteShortReply(): void
    {
        $method = new ReflectionMethod(UpnpIgdClient::class, 'readResponseBounded');

        $payload = "HTTP/1.1 200 OK\r\nContent-Type: text/xml\r\n\r\n<xml>ok</xml>";
        $stream = fopen('php://memory', 'r+b');
        $this->assertIsResource($stream);
        fwrite($stream, $payload);
        rewind($stream);

        $this->assertSame($payload, $method->invoke($this->client, $stream));
        fclose($stream);
    }

    /**
     * The stalled-drip case: bytes arrive, then silence forever. The read must
     * sit out exactly the idle ceiling and return null — the pre-fix loop
     * pinned an HTTP worker on this stream indefinitely.
     */
    public function testReadResponseBoundedAbortsStalledStream(): void
    {
        $pair = @stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        if ($pair === false) {
            $this->markTestSkipped('stream_socket_pair is unavailable on this host.');
        }
        [$mine, $peer] = $pair;
        $this->assertNotFalse(fwrite($mine, "HTTP/1.1 200 OK\r\n"));

        $method = new ReflectionMethod(UpnpIgdClient::class, 'readResponseBounded');

        $start = hrtime(true);
        $result = $method->invoke($this->client, $mine, 1);
        $elapsedMs = (hrtime(true) - $start) / 1_000_000.0;

        fclose($mine);
        fclose($peer);

        $this->assertNull($result, 'an idle timeout must abort the read, not hand on partial bytes');
        $this->assertGreaterThanOrEqual(900.0, $elapsedMs, 'the read must really wait out the 1 s ceiling');
        $this->assertLessThan(3000.0, $elapsedMs, '…and come back bounded, never hang');
    }

    /**
     * Zero-socket IGDF double (S-server-devices-17 r2): the four private legs
     * (description fetch, two service lookups, SOAP POST) became protected
     * seams, so the success arms can pin the real mapping/parsing code —
     * including the untouched extractExternalIp parser — without a socket.
     */
    private function igdDouble(array $options = [])
    {
        return new class ($options) extends UpnpIgdClient {
            /** @var list<string> */
            public array $descriptionRequests = [];

            /** @var list<string> */
            public array $serviceLookups = [];

            /** @var list<array{url: string, action: string, body: string}> */
            /** @var list<array{url: string, action: string, body: string}> */
            public array $soaps = [];

            /** @param array<string, mixed> $options */
            public function __construct(private array $options)
            {
                parent::__construct(new NullLogger(), 500);
            }

            #[\Override]
            protected function fetchDeviceDescription(string $locationUrl): string
            {
                $this->descriptionRequests[] = $locationUrl;

                return $this->options['descUrl'] ?? 'http://192.168.1.1:1900/desc.xml';
            }

            #[\Override]
            protected function findWanIpConnectionService(string $descUrl): ?string
            {
                $this->serviceLookups[] = $descUrl;

                return array_key_exists('wanIpControlUrl', $this->options)
                    ? $this->options['wanIpControlUrl']
                    : 'http://192.168.1.1:1900/wanipctrl';
            }

            #[\Override]
            protected function findWanConnectionDevice(string $descUrl): ?string
            {
                return $this->options['wanConnControlUrl'] ?? null;
            }

            #[\Override]
            protected function soapRequest(string $url, string $action, string $body): ?string
            {
                $this->soaps[] = ['url' => $url, 'action' => $action, 'body' => $body];

                return $this->options['soapResponse'] ?? null;
            }
        };
    }

    public function testAddPortMappingSuccessDispatchesFullGrantedEnvelope(): void
    {
        $client = $this->igdDouble(['soapResponse' => '<s:Envelope/></s:Envelope>' . "\n"]);

        $granted = $client->addPortMapping(
            'http://192.168.1.1:1900/description.xml',
            '32400',
            '192.168.1.100',
            '32400',
            'TCP',
            3600
        );

        $this->assertTrue($granted);
        $this->assertSame(['http://192.168.1.1:1900/description.xml'], $client->descriptionRequests);
        $this->assertSame(['http://192.168.1.1:1900/desc.xml'], $client->serviceLookups);
        $this->assertCount(1, $client->soaps);
        /** @var list<array{url: string, action: string, body: string}> $soaps */
        $soaps = $client->soaps;
        $this->assertSame('http://192.168.1.1:1900/wanipctrl', $soaps[0]['url']);
        $this->assertSame('AddPortMapping', $soaps[0]['action']);
        $needles = [
            '<NewRemoteHost></NewRemoteHost>',
            '<NewExternalPort>32400</NewExternalPort>',
            '<NewProtocol>TCP</NewProtocol>',
            '<NewInternalPort>32400</NewInternalPort>',
            '<NewInternalClient>192.168.1.100</NewInternalClient>',
            '<NewEnabled>1</NewEnabled>',
            '<NewPortMappingDescription>Phlix Media Server</NewPortMappingDescription>',
            '<NewLeaseDuration>3600</NewLeaseDuration>',
            '<u:AddPortMapping xmlns:u="urn:schemas-upnp-org:service:WANIPConnection:1">',
        ];
        foreach ($needles as $needle) {
            $this->assertStringContainsString($needle, $soaps[0]['body']);
        }
    }

    public function testAddPortMappingRefusalIsFalseWhenSoapFails(): void
    {
        $client = $this->igdDouble(['soapResponse' => null]);

        $this->assertFalse($client->addPortMapping(
            'http://192.168.1.1:1900/description.xml',
            '32400',
            '192.168.1.100',
            '32400',
            'TCP',
            0
        ));
        $this->assertCount(1, $client->soaps);
    }

    public function testGetExternalIpSuccessParsesRealResponseThroughTheIpParser(): void
    {
        $reply = '<?xml version="1.0"?><s:Envelope xmlns:s="http://schemas.xmlsoap.org/soap/envelope/">'
            . '<s:Body><u:GetExternalIPAddressResponse '
            . 'xmlns:u="urn:schemas-upnp-org:service:WANIPConnection:1">'
            . '<NewExternalIPAddress>203.0.113.7</NewExternalIPAddress>'
            . '</u:GetExternalIPAddressResponse></s:Body></s:Envelope>';
        $client = $this->igdDouble(['soapResponse' => $reply]);

        $ip = $client->getExternalIp('http://192.168.1.1:1900/description.xml');

        $this->assertSame('203.0.113.7', $ip);
        $this->assertSame('GetExternalIPAddress', $client->soaps[0]['action']);
        $this->assertStringContainsString(
            '<u:GetExternalIPAddress xmlns:u="urn:schemas-upnp-org:service:WANIPConnection:1" />',
            $client->soaps[0]['body']
        );
    }

    public function testGetExternalIpNullWhenSoapTransportFails(): void
    {
        $client = $this->igdDouble(['soapResponse' => null]);

        $this->assertNull($client->getExternalIp('http://192.168.1.1:1900/description.xml'));
    }

    public function testGetExternalIpFallsBackToWanConnectionDeviceControlUrl(): void
    {
        $client = $this->igdDouble([
            'wanIpControlUrl' => null,
            'wanConnControlUrl' => 'http://192.168.1.1:1900/ctrl2',
            'soapResponse' => '<NewExternalIPAddress>198.51.100.9</NewExternalIPAddress>',
        ]);

        $this->assertSame('198.51.100.9', $client->getExternalIp('http://192.168.1.1:1900/description.xml'));
        $this->assertSame('http://192.168.1.1:1900/ctrl2', $client->soaps[0]['url']);
    }
}
