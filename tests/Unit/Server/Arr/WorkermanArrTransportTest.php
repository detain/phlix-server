<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Arr;

use PHPUnit\Framework\TestCase;
use Phlix\Server\Arr\WorkermanArrTransport;
use Phlix\Shared\Arr\RadarrClient;
use Phlix\Shared\Arr\Transport\ArrTransportInterface;
use ReflectionMethod;
use RuntimeException;

/**
 * Unit tests for the non-blocking {@see WorkermanArrTransport} and its injection
 * into the shared *arr clients.
 *
 * Coverage is deliberately three-layered (finding phlix-server-metadata-027):
 * (a) the request-validation and scheme-enforcement guards;
 * (b) the TLS posture itself — the client settings are assembled by the pure
 *     {@see WorkermanArrTransport} method clientSettings() and pinned by value
 *     (ssl_verify_peer/ssl_allow_self_signed/ssl_host_name/ssl_cafile), so
 *     flipping peer verification off is a red build, not a silent ship;
 * (c) the real send path — a recording fake of the Swoole coroutine client
 *     asserts the exact settings/args the live Client would receive, and a
 *     loopback integration round-trips an actual HTTP request through the
 *     production client construction path (no fake).
 *
 * Injection routing (a deterministic recording fake proving the shared
 * RadarrClient never falls back to the blocking CurlArrTransport) is also
 * asserted here.
 *
 * @package Phlix\Tests\Unit\Server\Arr
 * @since 0.34.0
 */
class WorkermanArrTransportTest extends TestCase
{
    public function testImplementsArrTransportInterface(): void
    {
        $transport = new WorkermanArrTransport();
        $this->assertInstanceOf(ArrTransportInterface::class, $transport);
    }

    public function testRejectsEmptyUrl(): void
    {
        $transport = new WorkermanArrTransport();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('empty request URL');
        $transport->request('GET', '', ['X-Api-Key: k'], null);
    }

    public function testRejectsEmptyMethod(): void
    {
        $transport = new WorkermanArrTransport();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('empty request method');
        $transport->request('', 'http://localhost:7878/api', ['X-Api-Key: k'], null);
    }

    public function testRejectsMalformedUrl(): void
    {
        $transport = new WorkermanArrTransport();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('malformed request URL');
        // A scheme-relative-looking string with no host parses without a host.
        $transport->request('GET', 'http://', ['X-Api-Key: k'], null);
    }

    public function testInjectedTransportShapesGetResponseIntoClient(): void
    {
        $fake = new RecordingArrTransport(['status' => 200, 'body' => '[{"id":7,"name":"BR-Dish"}]']);
        $client = new RadarrClient('http://localhost:7878', 'test-key', null, 30, $fake);

        $formats = $client->getCustomFormats();

        $this->assertSame([['id' => 7, 'name' => 'BR-Dish']], $formats);
        $this->assertCount(1, $fake->calls);
        $call = $fake->calls[0];
        $this->assertSame('GET', $call['method']);
        $this->assertSame('http://localhost:7878/api/v3/customformat', $call['url']);
        $this->assertContains('X-Api-Key: test-key', $call['headers']);
        $this->assertNull($call['body']);
    }

    public function testInjectedTransportCarriesPostBody(): void
    {
        $fake = new RecordingArrTransport(['status' => 201, 'body' => '{"id":42}']);
        $client = new RadarrClient('http://localhost:7878', 'test-key', null, 30, $fake);

        $id = $client->createCustomFormat(['name' => 'New CF']);

        $this->assertSame(42, $id);
        $this->assertCount(1, $fake->calls);
        $call = $fake->calls[0];
        $this->assertSame('POST', $call['method']);
        $this->assertSame('http://localhost:7878/api/v3/customformat', $call['url']);
        $this->assertIsString($call['body']);
        $decoded = json_decode((string) $call['body'], true);
        $this->assertSame(['name' => 'New CF'], $decoded);
    }

    public function testInjectedTransportNeverTouchesBlockingCurl(): void
    {
        // The fake points the client at an unroutable address. If the client were
        // falling back to the bundled blocking CurlArrTransport this would attempt
        // a real cURL connection and throw; with the transport injected it never
        // does, proving the I/O is routed through the injected seam.
        $fake = new RecordingArrTransport(['status' => 200, 'body' => '[]']);
        $client = new RadarrClient('http://0.0.0.0:1', 'test-key', null, 30, $fake);

        $this->assertSame([], $client->getCustomFormats());
        $this->assertSame('http://0.0.0.0:1/api/v3/customformat', $fake->calls[0]['url']);
    }

    // ------------------------------------------------------------------
    // Scheme allowlist (finding phlix-server-metadata-048)
    // ------------------------------------------------------------------

    public function testRejectsMissingSchemeInsteadOfDefaultingToPlaintext(): void
    {
        $transport = new WorkermanArrTransport();

        // parse_url reads 'localhost:7878/api' as host+port with NO scheme; the
        // pre-fix transport silently defaulted this to plaintext http.
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('missing URL scheme');
        $transport->request('GET', 'localhost:7878/api', [], null);
    }

    public function testRejectsSchemeRelativeUrl(): void
    {
        $transport = new WorkermanArrTransport();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('missing URL scheme');
        $transport->request('GET', '//arr.example.com/api', [], null);
    }

    public function testRejectsUnsupportedScheme(): void
    {
        $transport = new WorkermanArrTransport();

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('unsupported URL scheme "ftp"');
        $transport->request('GET', 'ftp://arr.example.com/api', [], null);
    }

    public function testRemoteHttpRefusedByDefaultBeforeAnyClientIsBuilt(): void
    {
        // Default construction resolves allow_insecure from the SHIPPED
        // config/arr.php, which is false — the refusal must happen with the
        // client factory never invoked (nothing reaches the socket).
        $built = [];
        $transport = new WorkermanArrTransport(
            clientFactory: $this->recordingFactory($built),
        );

        try {
            $transport->request('GET', 'http://arr.example.com:7878/api/v3/movie', ['X-Api-Key: k'], null);
            $this->fail('expected a plaintext-http refusal for a non-loopback host');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('refusing plaintext http', $e->getMessage());
            $this->assertStringContainsString('arr.example.com', $e->getMessage());
            $this->assertCount(0, $built, 'the guard must run before client construction');
        }
    }

    public function testRemoteHttpProceedsWhenAllowInsecureIsTrue(): void
    {
        $built = [];
        $transport = new WorkermanArrTransport(
            allowInsecure: true,
            clientFactory: $this->recordingFactory($built),
        );

        $result = $transport->request('GET', 'http://arr.example.com:7878/api/v3/x?q=1', [], null);

        $this->assertSame(['status' => 200, 'body' => '[]'], $result);
        $this->assertCount(1, $built);
        $this->assertSame('arr.example.com', $built[0]->recCtorArgs['host']);
        $this->assertSame(7878, $built[0]->recCtorArgs['port']);
        $this->assertFalse($built[0]->recCtorArgs['ssl']);
    }

    /**
     * Loopback literals stay exempt with the flag OFF — the shipped config
     * defaults (http://localhost:PORT) must keep working untouched.
     */
    public function testLoopbackHttpTargetsAreExemptFromTheRefusal(): void
    {
        foreach (
            [
                'http://localhost:7878/api',
                'http://LOCALHOST:8989/api',
                'http://127.0.0.1:6767/api',
                'http://127.0.0.2:9696/api',
                'http://[::1]:7878/api',
            ] as $url
        ) {
            $built = [];
            $transport = new WorkermanArrTransport(
                allowInsecure: false,
                clientFactory: $this->recordingFactory($built),
            );

            $result = $transport->request('GET', $url, [], null);

            $this->assertSame(200, $result['status'], $url);
            $this->assertCount(1, $built, $url);
            $this->assertFalse($built[0]->recCtorArgs['ssl'], $url);
        }
    }

    /**
     * The exemption is name-vs-IP bounded: only literal IPv4 addresses inside
     * 127.0.0.0/8 are loopback. A registrable hostname that merely begins with
     * the label "127." (e.g. 127.attacker.example.com) is a REMOTE host and
     * must be refused with the fail-closed flag off — the review r1 MAJOR.
     */
    public function testHostnamePrefixed127IsNotLoopbackExempt(): void
    {
        $built = [];
        $transport = new WorkermanArrTransport(
            allowInsecure: false,
            clientFactory: $this->recordingFactory($built),
        );

        try {
            $transport->request('GET', 'http://127.attacker.example.com:7878/api', ['X-Api-Key: k'], null);
            $this->fail('expected a plaintext-http refusal for a 127-prefixed hostname');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('refusing plaintext http', $e->getMessage());
            $this->assertStringContainsString('127.attacker.example.com', $e->getMessage());
            $this->assertCount(0, $built, 'the guard must run before client construction');
        }
    }

    // ------------------------------------------------------------------
    // TLS posture pins (finding phlix-server-metadata-027)
    // ------------------------------------------------------------------

    public function testClientSettingsPinTlsVerificationForHttpsTargets(): void
    {
        $caBundle = tempnam(sys_get_temp_dir(), 'arr-ca-');
        $this->assertIsString($caBundle);
        file_put_contents($caBundle, "-----FAKE CA-----\n");

        try {
            $transport = new WorkermanArrTransport(timeout: 12, caBundle: $caBundle);
            $settings = $this->clientSettings($transport, 'arr.example.com', true);

            // The core ask: flipping ssl_verify_peer to false, tolerating
            // self-signed certs, or dropping the hostname pin reddens this.
            $this->assertTrue($settings['ssl_verify_peer']);
            $this->assertFalse($settings['ssl_allow_self_signed']);
            $this->assertSame('arr.example.com', $settings['ssl_host_name']);
            $this->assertSame($caBundle, $settings['ssl_cafile']);
            $this->assertSame(12, $settings['timeout']);
        } finally {
            unlink($caBundle);
        }
    }

    public function testClientSettingsOmitCafileOnlyWhenBundleIsAbsent(): void
    {
        $transport = new WorkermanArrTransport(caBundle: '/definitely/not/a/ca-bundle-xyz.pem');
        $settings = $this->clientSettings($transport, 'arr.example.com', true);

        $this->assertArrayNotHasKey('ssl_cafile', $settings);
        $this->assertTrue($settings['ssl_verify_peer']);
        $this->assertSame('arr.example.com', $settings['ssl_host_name']);
    }

    public function testClientSettingsCarryTheDefaultSystemBundleWhenPresent(): void
    {
        $transport = new WorkermanArrTransport();
        $settings = $this->clientSettings($transport, 'arr.example.com', true);

        if (is_file(WorkermanArrTransport::DEFAULT_CA_BUNDLE)) {
            $this->assertSame(WorkermanArrTransport::DEFAULT_CA_BUNDLE, $settings['ssl_cafile']);
        } else {
            $this->assertArrayNotHasKey('ssl_cafile', $settings);
        }
    }

    public function testClientSettingsHttpArmCarriesNoTlsKeys(): void
    {
        $transport = new WorkermanArrTransport(timeout: 7);
        $settings = $this->clientSettings($transport, 'localhost', false);

        $this->assertSame(['timeout' => 7], $settings);
    }

    public function testRequestConsumesTheAssembledSettingsEndToEnd(): void
    {
        // Same URL through both windows: what clientSettings() returns is
        // byte-for-byte what the coroutine Client receives via set().
        $caBundle = tempnam(sys_get_temp_dir(), 'arr-ca-');
        $this->assertIsString($caBundle);
        file_put_contents($caBundle, "-----FAKE CA-----\n");

        try {
            $built = [];
            $transport = new WorkermanArrTransport(
                timeout: 9,
                caBundle: $caBundle,
                clientFactory: $this->recordingFactory($built),
            );

            $result = $transport->request(
                'POST',
                'https://user.example.com:8443/api/v3/x?q=1',
                ['X-Api-Key: k', 'NoColonGarbage', 'Content-Type: application/json'],
                '{"a":1}'
            );

            $this->assertSame(['status' => 200, 'body' => '[]'], $result);
            $this->assertCount(1, $built);
            $client = $built[0];

            $this->assertSame(
                ['host' => 'user.example.com', 'port' => 8443, 'ssl' => true],
                $client->recCtorArgs
            );
            $this->assertSame(
                $this->clientSettings($transport, 'user.example.com', true),
                $client->recSettings
            );
            $this->assertSame('POST', $client->recMethod);
            $this->assertSame(
                ['X-Api-Key' => 'k', 'Content-Type' => 'application/json'],
                $client->recHeaders
            );
            $this->assertSame('{"a":1}', $client->recData);
            $this->assertSame('/api/v3/x?q=1', $client->recPath);
            $this->assertTrue($client->recClosed);
        } finally {
            unlink($caBundle);
        }
    }

    // ------------------------------------------------------------------
    // allow_insecure config resolution (fail-closed)
    // ------------------------------------------------------------------

    public function testAllowInsecureResolvesFailClosedFromConfigArms(): void
    {
        $resolve = new ReflectionMethod(WorkermanArrTransport::class, 'resolveAllowInsecure');
        $resolve->setAccessible(true);

        $cases = [
            'true enables' => ["<?php\n\nreturn ['allow_insecure' => true];\n", true],
            'false keeps strict' => ["<?php\n\nreturn ['allow_insecure' => false];\n", false],
            'absent key keeps strict' => ["<?php\n\nreturn ['sonarr' => []];\n", false],
            'string truthy is not literal true' => ["<?php\n\nreturn ['allow_insecure' => '1'];\n", false],
            'non-array config keeps strict' => ["<?php\n\nreturn 1;\n", false],
        ];

        foreach ($cases as $label => [$contents, $expected]) {
            $file = tempnam(sys_get_temp_dir(), 'arr-cfg-');
            $this->assertIsString($file);
            file_put_contents($file, $contents);
            try {
                $this->assertSame($expected, $resolve->invoke(null, $file), $label);
            } finally {
                unlink($file);
            }
        }

        // Missing/unreadable file fails closed.
        $this->assertFalse($resolve->invoke(null, '/no/such/arr-config-' . uniqid() . '.php'));
    }

    public function testShippedConfigShipsFailClosed(): void
    {
        // Doc-code lockstep: config/arr.php ships allow_insecure => false, and
        // the no-arg transport resolves exactly that from the real file.
        $config = require dirname(__DIR__, 4) . '/config/arr.php';
        $this->assertIsArray($config);
        $this->assertArrayHasKey('allow_insecure', $config);
        $this->assertFalse($config['allow_insecure']);

        $resolve = new ReflectionMethod(WorkermanArrTransport::class, 'resolveAllowInsecure');
        $resolve->setAccessible(true);
        $this->assertFalse($resolve->invoke(null, null));
    }

    // ------------------------------------------------------------------
    // Real send path: live loopback round-trip through production client
    // ------------------------------------------------------------------

    public function testLiveLoopbackHttpRequestRoundTripsThroughTheRealClient(): void
    {
        $this->assertTrue(
            extension_loaded('swoole'),
            'swoole is expected in CI and on the dev box (same mandate as the coroutine suite)'
        );

        $response = null;
        $requestHead = null;
        $started = false;

        \Swoole\Coroutine\run(function () use (&$response, &$requestHead, &$started) {
            $server = new \Swoole\Coroutine\Socket(AF_INET, SOCK_STREAM, 0);
            $port = 0;
            for ($attempt = 0; $attempt < 5 && $port === 0; $attempt++) {
                $candidate = self::probeFreeLoopbackPort();
                if ($candidate === null) {
                    continue;
                }
                if (@$server->bind('127.0.0.1', $candidate) && $server->listen(1)) {
                    $port = $candidate;
                }
            }
            if ($port === 0) {
                return; // contention — caller converts this into a skip
            }
            $started = true;

            \Swoole\Coroutine::create(function () use ($server, &$requestHead) {
                $conn = $server->accept(10.0);
                if ($conn === false) {
                    return;
                }
                $buffer = '';
                while (!str_contains($buffer, "\r\n\r\n")) {
                    $chunk = $conn->recv(8192, 10.0);
                    if ($chunk === false || $chunk === '') {
                        break;
                    }
                    $buffer .= $chunk;
                }
                $requestHead = $buffer;
                $conn->sendAll(
                    "HTTP/1.1 200 OK\r\n"
                    . "content-type: application/json\r\n"
                    . "content-length: 5\r\n"
                    . "connection: close\r\n"
                    . "\r\n"
                    . 'hello'
                );
                $conn->close();
                $server->close();
            });

            // No factory seam: this exercises the REAL Swoole client build,
            // settings application, execute() and response reading.
            $transport = new WorkermanArrTransport(timeout: 10);
            $response = $transport->request('GET', "http://127.0.0.1:$port/ping?k=1", ['X-Api-Key: live'], null);
        });

        if (!$started) {
            $this->markTestSkipped('could not bind a free loopback port under contention');
        }

        $this->assertSame(['status' => 200, 'body' => 'hello'], $response);
        $this->assertIsString($requestHead);
        $this->assertStringContainsString('GET /ping?k=1 HTTP/1.1', $requestHead);
        $this->assertStringContainsStringIgnoringCase('x-api-key: live', $requestHead);
    }

    // ------------------------------------------------------------------
    // helpers
    // ------------------------------------------------------------------

    /**
     * @param list<FakeSwooleHttpClient> $built
     */
    private function recordingFactory(array &$built): \Closure
    {
        return static function (string $host, int $port, bool $ssl) use (&$built): FakeSwooleHttpClient {
            $client = new FakeSwooleHttpClient($host, $port, $ssl);
            $built[] = $client;

            return $client;
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function clientSettings(WorkermanArrTransport $transport, string $host, bool $ssl): array
    {
        $method = new ReflectionMethod($transport, 'clientSettings');
        $method->setAccessible(true);

        /** @var array<string, mixed> $settings */
        $settings = $method->invoke($transport, $host, $ssl);

        return $settings;
    }

    private static function probeFreeLoopbackPort(): ?int
    {
        if (!function_exists('socket_create')) {
            return null;
        }
        $sock = @socket_create(AF_INET, SOCK_STREAM, SOL_TCP);
        if ($sock === false) {
            return null;
        }
        if (@socket_bind($sock, '127.0.0.1', 0) === false) {
            socket_close($sock);

            return null;
        }
        $address = '';
        $port = 0;
        socket_getsockname($sock, $address, $port);
        socket_close($sock);

        return $port > 0 ? $port : null;
    }
}

/**
 * Deterministic in-memory {@see ArrTransportInterface} that records every call and
 * returns a canned response — no network, no cURL.
 *
 * @package Phlix\Tests\Unit\Server\Arr
 */
final class RecordingArrTransport implements ArrTransportInterface
{
    /** @var list<array{method:string, url:string, headers:array<string>, body:?string}> */
    public array $calls = [];

    /**
     * @param array{status:int, body:string} $response Canned response returned for every call.
     */
    public function __construct(private readonly array $response)
    {
    }

    /**
     * {@inheritDoc}
     *
     * @param array<string> $headers
     * @return array{status:int, body:string}
     */
    #[\Override]
    public function request(string $method, string $url, array $headers, ?string $body): array
    {
        $this->calls[] = [
            'method' => $method,
            'url' => $url,
            'headers' => $headers,
            'body' => $body,
        ];

        return $this->response;
    }
}

/**
 * Recording stand-in for the Swoole coroutine HTTP client (swoole is expected
 * loaded here — same mandate as CoroutineSocketFailureContainmentTest). It
 * captures every construction argument and every call the transport makes so
 * the settings the REAL client would receive are asserted by value, without a
 * socket. The shadow status/errCode/body are untyped on purpose: the parent
 * exposes them via internal property hooks, and a typed child re-declaration
 * of them is what fatal'd the first probes.
 *
 * @package Phlix\Tests\Unit\Server\Arr
 */
class FakeSwooleHttpClient extends \Swoole\Coroutine\Http\Client
{
    /** @var array{host:string, port:int, ssl:bool} */
    public $recCtorArgs;

    /** @var array<string, mixed>|null */
    public $recSettings = null;

    public ?string $recMethod = null;

    /** @var array<string, string>|null */
    public $recHeaders = null;

    public ?string $recData = null;

    public ?string $recPath = null;

    public bool $recClosed = false;

    public $statusCode = 200;

    public $errCode = 0;

    public $body = '[]';

    public function __construct(string $host, int $port = 0, bool $ssl = false)
    {
        // Deliberately no parent::__construct(): nothing may touch a socket.
        $this->recCtorArgs = ['host' => $host, 'port' => $port, 'ssl' => $ssl];
    }

    #[\Override]
    public function set(array $settings): bool
    {
        $this->recSettings = $settings;

        return true;
    }

    /**
     * @param mixed $method
     */
    #[\Override]
    public function setMethod($method): bool
    {
        $this->recMethod = $method;

        return true;
    }

    #[\Override]
    public function setHeaders(array $headers): bool
    {
        $this->recHeaders = $headers;

        return true;
    }

    /**
     * @param mixed $data
     */
    #[\Override]
    public function setData($data, ?int $length = null): bool
    {
        $this->recData = is_string($data) ? $data : null;

        return true;
    }

    /**
     * @param mixed $path
     */
    #[\Override]
    public function execute($path = '/'): bool
    {
        $this->recPath = $path;

        return true;
    }

    #[\Override]
    public function close(): bool
    {
        $this->recClosed = true;

        return true;
    }
}
