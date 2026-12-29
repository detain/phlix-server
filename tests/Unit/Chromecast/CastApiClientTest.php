<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Chromecast;

use PHPUnit\Framework\TestCase;
use Phlix\Chromecast\CastApiClient;
use Phlix\Common\Logger\StructuredLogger;

class CastApiClientTest extends TestCase
{
    private StructuredLogger $loggerMock;

    #[\Override]
    protected function setUp(): void
    {
        $this->loggerMock = $this->createMock(StructuredLogger::class);
    }

    /**
     * L2: nothing listening on the probe port — the thrown RuntimeException is
     * what ChromecastController renders into its API response, so it MUST be a
     * constant with no internal LAN URL. The URL belongs in the log context.
     */
    public function testConnectFailureThrowsConstantMessageWithoutLanUrl(): void
    {
        $client = new CastApiClient('127.0.0.1', 19999, $this->loggerMock);

        try {
            $client->connect();
            $this->fail('Expected RuntimeException for an unreachable device.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Cast API request failed', $e->getMessage());
            $this->assertStringNotContainsString('127.0.0.1', $e->getMessage());
        }
    }

    public function testLaunchAppFailureThrowsConstantMessageWithoutLanUrl(): void
    {
        $client = new CastApiClient('127.0.0.1', 19999, $this->loggerMock);

        try {
            $client->launchApp(CastApiClient::APP_ID_DEFAULT);
            $this->fail('Expected RuntimeException for an unreachable device.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Cast API request failed', $e->getMessage());
        }
    }

    public function testLoadMediaFailureThrowsConstantMessageWithoutLanUrl(): void
    {
        $client = new CastApiClient('127.0.0.1', 19999, $this->loggerMock);

        try {
            $client->loadMedia(
                'http://example.com/stream.m3u8',
                'application/x-mpegurl',
                ['title' => 'Test Stream']
            );
            $this->fail('Expected RuntimeException for an unreachable device.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Cast API request failed', $e->getMessage());
        }
    }

    public function testGetMediaStatusFailureThrowsConstantMessage(): void
    {
        $client = new CastApiClient('127.0.0.1', 19999, $this->loggerMock);

        try {
            $client->getMediaStatus();
            $this->fail('Expected RuntimeException for an unreachable device.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Cast API request failed', $e->getMessage());
        }
    }

    public function testSendMediaCommandFailureThrowsConstantMessage(): void
    {
        $client = new CastApiClient('127.0.0.1', 19999, $this->loggerMock);

        try {
            $client->sendMediaCommand('PLAY', ['currentTime' => 60]);
            $this->fail('Expected RuntimeException for an unreachable device.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Cast API request failed', $e->getMessage());
        }
    }

    public function testGetAppSessionsFailureThrowsConstantMessage(): void
    {
        $client = new CastApiClient('127.0.0.1', 19999, $this->loggerMock);

        try {
            $client->getAppSessions();
            $this->fail('Expected RuntimeException for an unreachable device.');
        } catch (\RuntimeException $e) {
            $this->assertSame('Cast API request failed', $e->getMessage());
        }
    }

    public function testDefaultMediaReceiverAppId(): void
    {
        $this->assertEquals('CC1AD845', CastApiClient::APP_ID_DEFAULT);
    }

    public function testClientStoresHostAndPort(): void
    {
        $client = new CastApiClient('192.168.1.50', 8444);

        // Use reflection to verify private properties
        $reflection = new \ReflectionClass($client);
        $hostProperty = $reflection->getProperty('deviceHost');
        $portProperty = $reflection->getProperty('devicePort');

        $this->assertEquals('192.168.1.50', $hostProperty->getValue($client));
        $this->assertEquals(8444, $portProperty->getValue($client));
    }

    /**
     * Zero-socket transport double (S-server-devices-17 r2): records each
     * exchange's URL and JSON body, replays a canned status/body pair.
     */
    private function double(array $replies = [])
    {
        return new class ('192.168.1.50', 8009, $replies) extends CastApiClient {
            /** @var list<array{url: string, body: string}> */
            public array $sent = [];

            /** @param list<array{status?: int, body?: string}> $replies */
            public function __construct(string $host, int $port, private array $replies)
            {
                parent::__construct($host, $port);
            }

            #[\Override]
            protected function exchange(string $url, string $jsonBody): array
            {
                $this->sent[] = ['url' => $url, 'body' => $jsonBody];
                $reply = array_shift($this->replies);

                return ['status' => $reply['status'] ?? 200, 'body' => $reply['body'] ?? '{"ok":true}'];
            }
        };
    }

    public function testConnectSuccessParsesDeviceJsonWithoutSocket(): void
    {
        $client = $this->double([
            ['status' => 200, 'body' => '{"name":"Bedroom TV","uuid":"abc"}'],
        ]);

        $info = $client->connect();

        $this->assertSame(['name' => 'Bedroom TV', 'uuid' => 'abc'], $info);
        $this->assertSame('http://192.168.1.50:8009/setup/eureka_info', $client->sent[0]['url']);
        $this->assertSame('', $client->sent[0]['body']);
    }

    public function testLaunchAppTargetsAppPathAndParsesReply(): void
    {
        $client = $this->double([
            ['status' => 200, 'body' => '{"transportId":9}'],
        ]);

        $result = $client->launchApp(CastApiClient::APP_ID_DEFAULT);

        $this->assertSame(['transportId' => 9], $result);
        $this->assertSame('http://192.168.1.50:8009/apps/CC1AD845', $client->sent[0]['url']);
    }

    /**
     * devices-022: the appId is rawurlencoded at the client boundary, so a
     * caller-supplied '/', '?' or '&' can never steer the /apps/{id} path.
     * The constant-shaped ids in use today pass through byte-identical.
     */
    public function testLaunchAppPercentEncodesTheAppIdSegment(): void
    {
        $client = $this->double();

        $client->launchApp('a/b?c&d');

        $this->assertSame('http://192.168.1.50:8009/apps/a%2Fb%3Fc%26d', $client->sent[0]['url']);

        $innocent = $this->double();
        $innocent->launchApp(CastApiClient::APP_ID_DEFAULT);
        $this->assertSame('http://192.168.1.50:8009/apps/CC1AD845', $innocent->sent[0]['url']);
    }

    public function testGetAppSessionsReadsAppsPath(): void
    {
        $client = $this->double([
            ['status' => 200, 'body' => '{"applications":{"1":{"displayName":"Plex"}}}'],
        ]);

        $sessions = $client->getAppSessions();

        $this->assertSame(['applications' => ['1' => ['displayName' => 'Plex']]], $sessions);
        $this->assertSame('http://192.168.1.50:8009/apps', $client->sent[0]['url']);
    }

    public function testLoadMediaCarriesExactJsonBodyWithMetadata(): void
    {
        $client = $this->double();

        $client->loadMedia('http://example.test/v.m3u8', 'application/x-mpegurl', ['title' => 'Test']);

        $this->assertSame('http://192.168.1.50:8009/apps/CC1AD845/media', $client->sent[0]['url']);
        $this->assertSame(
            '{"contentId":"http:\/\/example.test\/v.m3u8","contentType":"application\/x-mpegurl",'
            . '"streamType":"LIVE","metadata":{"title":"Test"}}',
            $client->sent[0]['body']
        );
    }

    public function testLoadMediaOmitsMetadataKeyWhenEmpty(): void
    {
        $client = $this->double();

        $client->loadMedia('http://example.test/v.m3u8', 'application/x-mpegurl');

        $this->assertSame(
            '{"contentId":"http:\/\/example.test\/v.m3u8","contentType":"application\/x-mpegurl","streamType":"LIVE"}',
            $client->sent[0]['body']
        );
    }

    public function testSendMediaCommandMergesCommandIntoBody(): void
    {
        $client = $this->double();

        $client->sendMediaCommand('PLAY', ['currentTime' => 60]);

        $this->assertSame('http://192.168.1.50:8009/apps/CC1AD845/media', $client->sent[0]['url']);
        $this->assertSame('{"command":"PLAY","currentTime":60}', $client->sent[0]['body']);
    }

    public function testGetMediaStatusPostsEmptyBodyToMediaPath(): void
    {
        $client = $this->double([
            ['status' => 200, 'body' => '{"playerState":"PLAYING"}'],
        ]);

        $status = $client->getMediaStatus();

        $this->assertSame(['playerState' => 'PLAYING'], $status);
        $this->assertSame('http://192.168.1.50:8009/apps/CC1AD845/media', $client->sent[0]['url']);
        $this->assertSame('', $client->sent[0]['body']);
    }

    public function testHttpErrorStatusRaisesThrowThroughCallerMapping(): void
    {
        $client = $this->double([
            ['status' => 404, 'body' => 'gone'],
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cast API returned HTTP 404');

        $client->getMediaStatus();
    }

    public function testNonJsonSuccessBodyDegradesToEmptyArray(): void
    {
        $client = $this->double([
            ['status' => 200, 'body' => 'oops'],
        ]);

        $this->assertSame([], $client->getMediaStatus());
    }
}
