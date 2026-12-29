<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Roku;

use PHPUnit\Framework\TestCase;
use Phlix\Roku\RokuEcpClient;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;

/**
 * ECP control tests for RokuEcpClient (S-server-devices-17).
 *
 * The five instanceof-only tests and the self-comparing form-body test that
 * opened this file are replaced by behavior checks driven through the
 * protected fetchBlocking() seam: a recording double answers each request
 * with canned bodies, so the real ECP wire shape — method, URL, POST bodies,
 * and the XML parsers — is verified without any socket, on LAN-isolated CI.
 * The deferred-play path is RokuEcpClientDeferredPlayTest's law and the
 * bounded-read caps are RokuEcpClientBoundedFetchTest's; neither is
 * duplicated here.
 */
class RokuEcpClientTest extends TestCase
{
    /**
     * @param array<string, string|null> $responses path => canned body (null = unreachable)
     */
    private function double(array $responses = []): RecordingEcpClient
    {
        return new RecordingEcpClient($responses);
    }

    public function testSendKeypressPostsTheKeyToTheInputEndpoint(): void
    {
        $client = $this->double();

        $result = $client->sendKeypress('Select');

        $this->assertTrue($result['success']);
        $this->assertSame('', $result['response']);

        $this->assertCount(1, $client->requests);
        $this->assertSame('POST', $client->requests[0]['method']);
        $this->assertSame('http://192.168.1.100:8060/input', $client->requests[0]['url']);
        $this->assertSame('key=Select', $client->requests[0]['body']);
    }

    public function testLaunchChannelPostsAnEmptyBodyToTheLaunchPath(): void
    {
        $client = $this->double();

        $client->launchChannel('13');

        $this->assertSame('POST', $client->requests[0]['method']);
        $this->assertSame('http://192.168.1.100:8060/launch/13', $client->requests[0]['url']);
        $this->assertSame('', $client->requests[0]['body']);
    }

    public function testDefaultPortIsUsedWhenNoneIsGiven(): void
    {
        $client = new class () extends RokuEcpClient {
            /** @var list<array{method:string,url:string,body:string|null}> */
            public array $requests = [];

            public function __construct()
            {
                parent::__construct('192.168.1.200');
            }

            #[\Override]
            protected function hasDeferredPlayTimer(): bool
            {
                return false;
            }

            #[\Override]
            protected function fetchBlocking(string $method, string $url, ?string $body): string
            {
                $this->requests[] = ['method' => $method, 'url' => $url, 'body' => $body];

                return 'OK';
            }
        };

        $client->sendKeypress('Home');

        $this->assertSame('http://192.168.1.200:8060/input', $client->requests[0]['url']);
    }

    /**
     * devices-022: the channelId is rawurlencoded at the client boundary, so a
     * caller-supplied '/', '?' or '&' can never steer the ECP request path.
     * Safe ids (digits) pass through byte-identical.
     */
    public function testLaunchChannelPercentEncodesTheChannelIdSegment(): void
    {
        $client = $this->double();

        $client->launchChannel('a/b?c&d');

        $this->assertCount(1, $client->requests);
        $this->assertSame(
            'http://192.168.1.100:8060/launch/a%2Fb%3Fc%26d',
            $client->requests[0]['url']
        );

        $innocent = $this->double();
        $innocent->launchChannel('6585');
        $this->assertSame('http://192.168.1.100:8060/launch/6585', $innocent->requests[0]['url']);
    }

    /**
     * devices-022: the key is rawurlencoded into the form body, so '=' or '&'
     * in a key name cannot forge extra POST fields on the wire.
     */
    public function testSendKeypressPercentEncodesTheKey(): void
    {
        $client = $this->double();

        $client->sendKeypress('a/b?c&d');

        $this->assertSame('key=a%2Fb%3Fc%26d', $client->requests[0]['body']);

        $innocent = $this->double();
        $innocent->sendKeypress('Select');
        $this->assertSame('key=Select', $innocent->requests[0]['body']);
    }

    public function testGetDeviceInfoParsesTheDeviceXml(): void
    {
        $client = $this->double([
            '/query/device-info' => '<device-info><friendlyName>Living Room</friendlyName>'
                . '<modelName>Roku Express</modelName><softwareVersion>14.5.0.9990</softwareVersion>'
                . '<serialNumber>SN1234567890</serialNumber><deviceId>9876543210</deviceId></device-info>',
        ]);

        $this->assertSame([
            'friendlyName' => 'Living Room',
            'modelName' => 'Roku Express',
            'softwareVersion' => '14.5.0.9990',
            'serialNumber' => 'SN1234567890',
            'deviceId' => '9876543210',
        ], $client->getDeviceInfo());
    }

    public function testGetPlayerStateParsesThePlayerXml(): void
    {
        $client = $this->double([
            '/query/player-info' => '<player-info><state>playing</state><position>42000</position>'
                . '<duration>300000</duration><format>video/mp4</format></player-info>',
        ]);

        $this->assertSame([
            'state' => 'playing',
            'position' => 42000,
            'duration' => 300000,
            'format' => 'video/mp4',
        ], $client->getPlayerState());
    }

    public function testUnreachableDeviceThrowsWithTheExactEndpointUrl(): void
    {
        $failing = new class () extends RokuEcpClient {
            public function __construct()
            {
                parent::__construct('192.168.1.100', 8060);
            }

            #[\Override]
            protected function hasDeferredPlayTimer(): bool
            {
                return false;
            }

            #[\Override]
            protected function fetchBlocking(string $method, string $url, ?string $body): ?string
            {
                return null;
            }
        };

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage(
            'Failed to connect to Roku device at http://192.168.1.100:8060/query/device-info'
        );

        $failing->getDeviceInfo();
    }

    public function testMediaPlayerChannelIdConstant(): void
    {
        $this->assertEquals('6585', RokuEcpClient::CHANNEL_MEDIAPLAYER);
    }

    public function testClientStoresHostAndPort(): void
    {
        $client = new RokuEcpClient('192.168.1.200', 8080);

        // Using reflection to verify private properties
        $reflection = new \ReflectionClass($client);
        $hostProperty = $reflection->getProperty('deviceHost');
        $portProperty = $reflection->getProperty('devicePort');

        $this->assertEquals('192.168.1.200', $hostProperty->getValue($client));
        $this->assertEquals(8080, $portProperty->getValue($client));
    }

    public function testPlayMediaLaunchesTheMediaPlayerThenPostsTheFormSync(): void
    {
        $client = $this->double(['/media/play' => 'play-ack']);

        $result = $client->playMedia(
            'http://example.com/video.m3u8',
            'application/x-mpegurl',
            'Test Video',
            'http://example.com/thumb.jpg'
        );

        $this->assertSame(['success' => true, 'response' => 'play-ack'], $result);

        $this->assertCount(2, $client->requests);
        $this->assertSame('http://192.168.1.100:8060/launch/6585', $client->requests[0]['url']);
        $this->assertSame('', $client->requests[0]['body']);
        $this->assertSame('http://192.168.1.100:8060/media/play', $client->requests[1]['url']);

        // urlencoded (RFC 1738) form body, spelled independently of the
        // client's http_build_query call so the encoding is genuinely pinned.
        $this->assertSame(
            'url=http%3A%2F%2Fexample.com%2Fvideo.m3u8'
            . '&mimeType=application%2Fx-mpegurl'
            . '&title=Test+Video'
            . '&thumbnail=http%3A%2F%2Fexample.com%2Fthumb.jpg',
            $client->requests[1]['body']
        );
    }

    public function testPlayMediaOnAnUnreachableDeviceThrows(): void
    {
        $client = new class () extends RokuEcpClient {
            public function __construct()
            {
                parent::__construct('192.168.1.100', 8060);
            }

            #[\Override]
            protected function hasDeferredPlayTimer(): bool
            {
                return false;
            }

            #[\Override]
            protected function fetchBlocking(string $method, string $url, ?string $body): ?string
            {
                return null;
            }
        };

        $this->expectException(\RuntimeException::class);
        // playMedia launches the channel FIRST, so the very first ECP POST is
        // /launch/6585 — the connection death surfaces on that leg.
        $this->expectExceptionMessage('Failed to connect to Roku device at http://192.168.1.100:8060/launch/6585');

        $client->playMedia('http://example.com/video.m3u8', 'application/x-mpegurl');
    }

    /**
     * SV-4.5 / S-F15: outside a running worker + coroutine the client must
     * choose the BLOCKING stream path (never a Channel wait out of a coroutine).
     */
    public function testPreferAsyncHttpIsFalseOutsideCoroutine(): void
    {
        $client = new RokuEcpClient('192.168.1.100', 8060);

        $method = new \ReflectionMethod($client, 'preferAsyncHttp');

        $this->assertFalse(
            $method->invoke($client),
            'Outside a worker/coroutine the blocking path must be chosen.'
        );
    }

    /**
     * SV-4.5 / S-F15: when the async decision is active the request must go
     * through the async coroutine client, NOT the blocking file_get_contents
     * path. Proven by a seam subclass that forces the async branch and records
     * which transport ran.
     */
    public function testFetchRoutesThroughAsyncClientWhenPreferred(): void
    {
        $client = new class ('192.168.1.100', 8060) extends RokuEcpClient {
            public bool $asyncCalled = false;
            public bool $blockingCalled = false;

            #[\Override]
            protected function preferAsyncHttp(): bool
            {
                return true;
            }

            #[\Override]
            protected function fetchAsync(string $method, string $url, ?string $body): string
            {
                $this->asyncCalled = true;
                return '';
            }

            #[\Override]
            protected function fetchBlocking(string $method, string $url, ?string $body): string
            {
                $this->blockingCalled = true;
                return '';
            }
        };

        $result = $client->sendKeypress('Play');

        $this->assertTrue($result['success']);
        $this->assertTrue($client->asyncCalled, 'async coroutine transport must be used in-coroutine');
        $this->assertFalse($client->blockingCalled, 'blocking file_get_contents must NOT be used in-coroutine');
    }

    /**
     * SV-4.5 / S-F15: the channel-launch delay must yield the event loop when
     * inside a Swoole coroutine (cooperative Coroutine::sleep) rather than
     * blocking with usleep. Proven behaviorally by sibling-coroutine interleave.
     */
    #[RequiresPhpExtension('swoole')]
    public function testCoroutineAwareSleepYieldsInsideCoroutine(): void
    {
        if (! extension_loaded('swoole')) {
            $this->markTestSkipped('Swoole extension required.');
        }

        $client = new RokuEcpClient('192.168.1.100', 8060);
        $sleep = new \ReflectionMethod($client, 'coroutineAwareSleep');

        $order = [];
        \Swoole\Coroutine\run(function () use (&$order, $sleep, $client): void {
            $chan = new \Swoole\Coroutine\Channel(2);

            \Swoole\Coroutine\go(function () use (&$order, $chan, $sleep, $client): void {
                $order[] = 'sleep-start';
                $sleep->invoke($client, 0.2);
                $order[] = 'sleep-end';
                $chan->push(true);
            });
            \Swoole\Coroutine\go(function () use (&$order, $chan): void {
                \Swoole\Coroutine::sleep(0.02);
                $order[] = 'sibling-ran';
                $chan->push(true);
            });

            $chan->pop(2.0);
            $chan->pop(2.0);
        });

        $this->assertLessThan(
            array_search('sleep-end', $order, true),
            array_search('sibling-ran', $order, true),
            'sibling must run during the cooperative sleep (Coroutine::sleep, not usleep).'
        );
    }
}

/**
 * Named recording double (was an inline anonymous class): the factory's
 * declared return type must carry the $requests recording member for
 * PHPStan/Psalm. Canned path=>body responses; an unknown path answers ''.
 */
final class RecordingEcpClient extends RokuEcpClient
{
    /** @var list<array{method:string,url:string,body:string|null}> */
    public array $requests = [];

    /** @param array<string, string|null> $responses */
    public function __construct(private array $responses)
    {
        parent::__construct('192.168.1.100', 8060);
    }

    #[\Override]
    protected function hasDeferredPlayTimer(): bool
    {
        return false;
    }

    #[\Override]
    protected function fetchBlocking(string $method, string $url, ?string $body): ?string
    {
        $this->requests[] = ['method' => $method, 'url' => $url, 'body' => $body];

        $path = (string) parse_url($url, PHP_URL_PATH);

        return array_key_exists($path, $this->responses) ? $this->responses[$path] : '';
    }
}
