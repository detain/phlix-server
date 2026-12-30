<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Webhooks;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Phlix\Plugins\Util\RecursiveDelete;
use Phlix\Webhooks\WebhookHttpClient;
use ReflectionClass;
use ReflectionMethod;
use ReflectionProperty;
use Workerman\Http\Client;
use Workerman\Http\ConnectionPool;

/**
 * Unit tests for WebhookHttpClient's connect-timeout wiring (SV-4.4 / S-F10).
 *
 * A webhook target that never completes a TCP handshake must fail fast rather
 * than hanging for the full request timeout — this requires a connect timeout
 * distinct from (and shorter than) the total request timeout on both the
 * async (workerman/http-client) and blocking-cURL-fallback code paths.
 */
class WebhookHttpClientTest extends TestCase
{
    public function testConnectTimeoutDefaultsToFiveSeconds(): void
    {
        $client = new WebhookHttpClient();

        $this->assertSame(5, $client->getConnectTimeout());
    }

    public function testConnectTimeoutIsConfigurable(): void
    {
        $client = new WebhookHttpClient(timeout: 20, connectTimeout: 3);

        $this->assertSame(3, $client->getConnectTimeout());
    }

    /**
     * The async path must configure `workerman/http-client`'s ConnectionPool
     * with the SAME connect_timeout the caller configured — not just the
     * total 'timeout'. ConnectionPool tracks 'connect_timeout' and 'timeout'
     * as genuinely distinct knobs (see ConnectionPool::checkConnections()),
     * so this is verified against the real merged options rather than a stub.
     */
    public function testAsyncClientIsConstructedWithConfiguredConnectTimeout(): void
    {
        $client = new WebhookHttpClient(timeout: 12, connectTimeout: 4);

        $getAsyncClient = new ReflectionMethod(WebhookHttpClient::class, 'getAsyncClient');
        /** @var Client $asyncClient */
        $asyncClient = $getAsyncClient->invoke($client);

        $this->assertInstanceOf(Client::class, $asyncClient);

        $connectionPoolProp = new ReflectionProperty(Client::class, '_connectionPool');
        /** @var ConnectionPool $connectionPool */
        $connectionPool = $connectionPoolProp->getValue($asyncClient);
        $this->assertInstanceOf(ConnectionPool::class, $connectionPool);

        $optionsProp = new ReflectionProperty(ConnectionPool::class, 'options');
        /** @var array<string, mixed> $options */
        $options = $optionsProp->getValue($connectionPool);

        $this->assertSame(4, $options['connect_timeout']);
        $this->assertSame(12, $options['timeout']);
    }

    /**
     * The lazily-constructed async client is cached (constructed once), so
     * the connect_timeout it was built with never silently changes.
     */
    public function testAsyncClientIsLazilyCachedNotRebuiltPerRequest(): void
    {
        $client = new WebhookHttpClient(timeout: 10, connectTimeout: 5);

        $getAsyncClient = new ReflectionMethod(WebhookHttpClient::class, 'getAsyncClient');

        $first = $getAsyncClient->invoke($client);
        $second = $getAsyncClient->invoke($client);

        $this->assertSame($first, $second);
    }

    /**
     * post() must delegate to postWithHeaders() with the exact wire format its
     * callers (WebhookService's LIVE delivery path) depend on: the target URL
     * verbatim, the Content-Type + X-Phlix-Event + X-Phlix-Delivery header
     * envelope, and a JSON-encoded body — and must return postWithHeaders()'s
     * result unchanged. This genuinely guards the SV-4.4 refactor: if post()
     * ever stops routing through postWithHeaders() (e.g. reverting to a direct
     * postAsync/postCurl call), or changes the header/JSON envelope, the
     * expectation below fails. postWithHeaders() is stubbed so no network is
     * touched and the request shape is inspected directly.
     */
    public function testPostDelegatesToPostWithHeadersPreservingWireFormat(): void
    {
        $client = $this->getMockBuilder(WebhookHttpClient::class)
            ->setConstructorArgs([1, 1])
            ->onlyMethods(['postWithHeaders'])
            ->getMock();

        $expected = [
            'success' => true,
            'response_code' => 202,
            'response_body' => 'accepted',
            'error' => null,
        ];

        $client->expects($this->once())
            ->method('postWithHeaders')
            ->with(
                'https://example.com/hook',
                [
                    'Content-Type' => 'application/json',
                    'X-Phlix-Event' => 'media.added',
                    'X-Phlix-Delivery' => 'delivery-1',
                ],
                '{"foo":"bar","n":42}',
            )
            ->willReturn($expected);

        $result = $client->post(
            'https://example.com/hook',
            'media.added',
            'delivery-1',
            ['foo' => 'bar', 'n' => 42],
        );

        // post() returns postWithHeaders()'s result verbatim (no re-wrapping).
        $this->assertSame($expected, $result);
    }

    public function testPostWithHeadersShortCircuitsOnEmptyUrlWithoutNetwork(): void
    {
        $client = new WebhookHttpClient(timeout: 1, connectTimeout: 1);

        $result = $client->postWithHeaders('', ['X-Test' => '1'], 'raw-body');

        $this->assertFalse($result['success']);
        $this->assertSame('Empty URL', $result['error']);
        $this->assertNull($result['response_code']);
    }

    // ------------------------------------------------------------------
    // S-plugins-03 (phlix-server-plugins-013 / phlix-server-plugins-014).
    //
    // The 64KiB response-body ceiling used to be a DISPLAY guard only: both
    // transports first materialized the receiver's entire body in memory and
    // truncate()ed afterwards, so a misbehaving receiver could grow this
    // worker without bound, and the display cut itself could split a UTF-8
    // scalar (storing invalid UTF-8 into the delivery log — a MySQL 1366-class
    // json_encode detonation downstream). These pins lock: the constant, the
    // wire-bound transports (byte-identical refusal shape), and the
    // boundary-safe truncation. Fixture caps are baked as plain literals, never
    // imported from the class under test (house fixture law: a rotation of the
    // production constant must redden these pins, not silently follow).
    // ------------------------------------------------------------------

    public function testMaxResponseBodyLengthCapIsPinnedAtSixtyFourKiB(): void
    {
        $constant = (new ReflectionClass(WebhookHttpClient::class))
            ->getReflectionConstant('MAX_RESPONSE_BODY_LENGTH');

        $this->assertNotFalse($constant, 'the response cap constant must exist and stay findable');
        $this->assertSame(
            65535,
            $constant->getValue(),
            'phlix-server-plugins-013/014: the 65535-byte budget is load-bearing; rotate this pin '
                . 'deliberately, never accidentally.',
        );
    }

    public function testCurlTransportIsWriteFunctionBoundedAndNotReturntransfer(): void
    {
        $source = (string) file_get_contents(
            (new ReflectionMethod(WebhookHttpClient::class, 'postCurl'))->getFileName(),
        );

        // The aborting write callback IS the wire bound — a future edit that
        // drops it (e.g. back to RETURNTRANSFER) silently re-opens the
        // unbounded-materialization finding this step closed.
        $this->assertMatchesRegularExpression(
            '/strlen\(\$captured\) \+ strlen\(\$chunk\) > self::MAX_RESPONSE_BODY_LENGTH/',
            $source,
            'postCurl must keep the accumulating write callback that aborts one byte past the cap.',
        );
        $this->assertDoesNotMatchRegularExpression(
            '/CURLOPT_RETURNTRANSFER/',
            $source,
            'RETURNTRANSFER alongside a write callback buffers a second full copy; it must stay gone.',
        );
    }

    public function testBodyAtOrBelowCapIsStoredVerbatim(): void
    {
        $client = new WebhookHttpClient();
        $truncate = new ReflectionMethod(WebhookHttpClient::class, 'truncateResponseBody');

        $atCap = str_repeat('a', 65535);
        $this->assertSame($atCap, $truncate->invoke($client, $atCap), 'an at-cap body must not gain a marker');
        $this->assertSame('ok', $truncate->invoke($client, 'ok'), 'a small body must pass through untouched');
    }

    public function testAsciiOverflowTruncationIsByteIdenticalToTheLegacyForm(): void
    {
        $client = new WebhookHttpClient();
        $truncate = new ReflectionMethod(WebhookHttpClient::class, 'truncateResponseBody');

        $expected = str_repeat('a', 65535) . '... (truncated)';

        $this->assertSame(
            $expected,
            $truncate->invoke($client, str_repeat('a', 65536)),
            'ASCII-only truncation must keep the exact pre-S-plugins-03 output byte-for-byte — '
                . 'stored delivery-log rows for ASCII receivers never change shape.',
        );
    }

    /**
     * @return array<string, array{0: string, 1: int}> label => [scalar, bytes lost inside the cap window]
     */
    public static function utf8CutCases(): array
    {
        return [
            'two-byte scalar split after its lead' => ['é', 1],
            'three-byte scalar split after its lead' => ['☑', 1],
            'three-byte scalar split mid-tail' => ['☑', 2],
            'four-byte scalar split after its lead' => ['😀', 1],
            'four-byte scalar split mid-tail' => ['😀', 3],
        ];
    }

    #[DataProvider('utf8CutCases')]
    public function testOverflowCutNeverSplitsAUtf8Scalar(string $scalar, int $bytesInWindow): void
    {
        $client = new WebhookHttpClient();
        $truncate = new ReflectionMethod(WebhookHttpClient::class, 'truncateResponseBody');

        // Place the scalar so the 65535-byte window swallows exactly its first
        // $bytesInWindow bytes; the rest (and the following pad) overflow.
        $body = str_repeat('a', 65535 - $bytesInWindow) . $scalar . str_repeat('a', 64);
        $result = $truncate->invoke($client, $body);

        $expected = str_repeat('a', 65535 - $bytesInWindow) . '... (truncated)';
        $this->assertSame($expected, $result, 'the split scalar must be dropped whole, not garbled');
        $this->assertSame(
            1,
            preg_match('//u', $result),
            'the stored body must be valid UTF-8 after truncation (phlix-server-plugins-014).',
        );
        $this->assertNotFalse(
            json_encode(['response_body' => $result]),
            'a truncated body must survive the delivery record json_encode (the 1366 class).',
        );
    }

    public function testCompleteScalarEndingExactlyAtTheCapIsKeptWhole(): void
    {
        $client = new WebhookHttpClient();
        $truncate = new ReflectionMethod(WebhookHttpClient::class, 'truncateResponseBody');

        $window = str_repeat('a', 65535 - 4) . '😀';
        $body = $window . str_repeat('a', 64);

        $this->assertSame(
            $window . '... (truncated)',
            $truncate->invoke($client, $body),
            'a codepoint completed exactly at the cut edge is whole and must be preserved.',
        );
    }

    public function testTrimToUtf8BoundaryEdgeArms(): void
    {
        $trim = new ReflectionMethod(WebhookHttpClient::class, 'trimToUtf8Boundary');

        $this->assertSame('', $trim->invoke(null, "\xA9\xA9\xA9"), 'an all-continuation window keeps nothing');
        $this->assertSame('abc', $trim->invoke(null, "abc\xA9"), 'orphan continuation behind ASCII is dropped');
        $this->assertSame("x\xe2\x98\x91", $trim->invoke(null, "x\xe2\x98\x91"), 'a complete tail sequence is kept');
        $this->assertSame('', $trim->invoke(null, "\xF0\x9F"), 'a 4-byte lead with a 2-byte tail is dropped whole');
    }

    public function testDeclaredBodyLengthArms(): void
    {
        $declared = new ReflectionMethod(WebhookHttpClient::class, 'declaredBodyLength');

        $withLength = new \Workerman\Psr7\Response(200, ['Content-Length' => '70000'], 'x');
        $this->assertSame(70000, $declared->invoke(null, $withLength));

        $withoutLength = new \Workerman\Psr7\Response(200, [], 'x');
        $this->assertNull($declared->invoke(null, $withoutLength), 'chunked streams declare nothing');

        $lie = new \Workerman\Psr7\Response(200, ['Content-Length' => 'abc'], 'x');
        $this->assertNull($declared->invoke(null, $lie), 'a non-numeric declaration is no declaration');
    }

    public function testBodyTooLargeResultIsTheExistingTransportFailureShape(): void
    {
        $refusal = new ReflectionMethod(WebhookHttpClient::class, 'bodyTooLargeResult');

        $this->assertSame(
            [
                'success' => false,
                'response_code' => null,
                'response_body' => null,
                'error' => 'Webhook response body exceeds the 65535-byte limit',
            ],
            $refusal->invoke(null),
            'the refusal must be byte-identical to the transport-failure envelope — no new arm, '
                . 'no new code reaches callers or the wire (zero-new-wire-code law).',
        );
    }

    #[RequiresPhpExtension('swoole')]
    public function testPostAsyncRefusesDeclaredContentLengthPastCap(): void
    {
        if (! \extension_loaded('swoole')) {
            self::markTestSkipped('Swoole extension required for the coroutine async-post test.');
        }

        $result = $this->postAsyncWithMockedClient(
            static function (array $options): void {
                // The vendor buffers the full body before this callback fires;
                // the declared-length arm is what refuses it WITHOUT the client
                // ever reading $state body text.
                $options['success'](new \Workerman\Psr7\Response(200, ['Content-Length' => '99999999'], 'x'));
            },
        );

        $this->assertSame(
            'Webhook response body exceeds the 65535-byte limit',
            $result['error'],
        );
        $this->assertFalse($result['success']);
        $this->assertNull($result['response_code']);
        $this->assertNull($result['response_body']);
    }

    #[RequiresPhpExtension('swoole')]
    public function testPostAsyncRefusesMaterializedOverflowWhenNothingWasDeclared(): void
    {
        if (! \extension_loaded('swoole')) {
            self::markTestSkipped('Swoole extension required for the coroutine async-post test.');
        }

        $result = $this->postAsyncWithMockedClient(
            static function (array $options): void {
                // A lying/chunked host: over-cap body, no Content-Length.
                $options['success'](new \Workerman\Psr7\Response(200, [], str_repeat('a', 65536)));
            },
        );

        $this->assertSame('Webhook response body exceeds the 65535-byte limit', $result['error']);
        $this->assertNull($result['response_body']);
    }

    #[RequiresPhpExtension('swoole')]
    public function testPostAsyncStoresInCapBodyUnchanged(): void
    {
        if (! \extension_loaded('swoole')) {
            self::markTestSkipped('Swoole extension required for the coroutine async-post test.');
        }

        $result = $this->postAsyncWithMockedClient(
            static function (array $options): void {
                $options['success'](new \Workerman\Psr7\Response(202, ['Content-Length' => '8'], 'accepted'));
            },
        );

        $this->assertTrue($result['success']);
        $this->assertSame(202, $result['response_code']);
        $this->assertSame('accepted', $result['response_body']);
        $this->assertNull($result['error']);
    }

    /**
     * Drives postAsync() with a mocked client whose success callback fires
     * synchronously inside a coroutine — the established harness this suite's
     * sibling (PluginCatalogServiceTest) already pins the vendor shape with.
     *
     * @param callable(array<string, mixed>): void $fire
     *
     * @return array{success: bool, response_code: int|null, response_body: string|null, error: string|null}
     */
    private function postAsyncWithMockedClient(callable $fire): array
    {
        $client = new WebhookHttpClient(timeout: 2, connectTimeout: 1);

        $mock = $this->createMock(Client::class);
        $mock->method('request')->willReturnCallback(
            static function (string $url, array $options) use ($fire): void {
                $fire($options);
            },
        );

        $property = new ReflectionProperty(WebhookHttpClient::class, 'asyncClient');
        $property->setValue($client, $mock);

        $method = new ReflectionMethod(WebhookHttpClient::class, 'postAsync');

        /** @var array<string, mixed>|null $result */
        $result = null;
        \Swoole\Coroutine\run(static function () use ($method, $client, &$result): void {
            /** @var array{success: bool, response_code: int|null, response_body: string|null, error: string|null} $inner */
            $inner = $method->invoke($client, 'http://127.0.0.1:1/hook', ['Accept' => 'application/json'], '{}');
            $result = $inner;
        });

        $this->assertIsArray($result);

        /** @var array{success: bool, response_code: int|null, response_body: string|null, error: string|null} $result */
        return $result;
    }

    public function testPostCurlAbortsAnOversizeReceiverOnTheWire(): void
    {
        if (! \function_exists('proc_open')) {
            self::markTestSkipped('proc_open required for the loopback fixture server.');
        }

        $root = sys_get_temp_dir() . '/phlix_webhook_bounded_' . uniqid('', true);
        mkdir($root . '/server', 0775, true);
        // Caps baked as plain literals (fixture law above). /streams sends
        // 200 KiB — over the cap with a wide margin; /at-cap sends exactly
        // 65535 bytes; /ok answers the readiness probe.
        file_put_contents($root . '/server/router.php', <<<'PHP'
<?php
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '';
if ($uri === '/streams') {
    header('Content-Type: application/json');
    echo str_repeat('A', 204800);
    exit;
}
if ($uri === '/at-cap') {
    header('Content-Type: application/json');
    echo str_repeat('B', 65535);
    exit;
}
echo 'PAYLOAD-OK';
PHP);

        $proc = null;
        try {
            $port = $this->fixtureFreePort();
            // `exec ` reassignment is load-bearing (house S315 law): without it
            // proc_terminate() would signal the shell while php -S keeps serving.
            $cmd = 'exec ' . implode(' ', array_map('escapeshellarg', [
                PHP_BINARY,
                '-S',
                "127.0.0.1:{$port}",
                $root . '/server/router.php',
            ]));
            $proc = proc_open(
                $cmd,
                [
                    0 => ['file', '/dev/null', 'r'],
                    1 => ['file', $root . '/server.out', 'w'],
                    2 => ['file', $root . '/server.out', 'a'],
                ],
                $pipes,
            );
            $this->assertIsResource($proc, 'proc_open() refused to start the webhook fixture server');

            $deadline = microtime(true) + 10.0;
            $ready = false;
            $context = stream_context_create(['http' => ['timeout' => 1.0, 'ignore_errors' => true]]);
            while (microtime(true) < $deadline) {
                if (proc_get_status($proc)['running'] === false) {
                    break;
                }
                if (@file_get_contents("http://127.0.0.1:{$port}/ok", false, $context) === 'PAYLOAD-OK') {
                    $ready = true;
                    break;
                }
                usleep(100_000);
            }
            $this->assertTrue($ready, 'the webhook fixture server never became ready.');

            $http = new WebhookHttpClient(timeout: 5, connectTimeout: 5);
            $postCurl = new ReflectionMethod(WebhookHttpClient::class, 'postCurl');

            // The wire-bound conviction: an over-cap streaming receiver lands
            // the byte-identical refusal — the body never reaches storage.
            $overflow = $postCurl->invoke(
                $http,
                "http://127.0.0.1:{$port}/streams",
                ['Accept' => 'application/json'],
                '{}',
            );
            $this->assertSame(
                [
                    'success' => false,
                    'response_code' => null,
                    'response_body' => null,
                    'error' => 'Webhook response body exceeds the 65535-byte limit',
                ],
                $overflow,
            );

            // Boundary + control: exactly 65535 bytes stored verbatim, small
            // body untouched — the cap is inclusive, and the write callback
            // must not false-trip on legitimate traffic.
            $atCap = $postCurl->invoke(
                $http,
                "http://127.0.0.1:{$port}/at-cap",
                ['Accept' => 'application/json'],
                '{}',
            );
            $this->assertTrue($atCap['success']);
            $this->assertSame(200, $atCap['response_code']);
            $this->assertSame(str_repeat('B', 65535), $atCap['response_body']);
        } finally {
            if (is_resource($proc)) {
                $status = proc_get_status($proc);
                if ($status['running'] === true) {
                    proc_terminate($proc, SIGTERM);
                    $stop = microtime(true) + 5.0;
                    while (microtime(true) < $stop && proc_get_status($proc)['running'] === true) {
                        usleep(50_000);
                    }
                    if (proc_get_status($proc)['running'] === true) {
                        proc_terminate($proc, SIGKILL);
                        usleep(200_000);
                    }
                }
                proc_close($proc);
            }
            RecursiveDelete::remove($root);
        }
    }

    // ------------------------------------------------------------------
    // S-plugins-034 (phlix-server-plugins-040).
    //
    // The blocking cURL leg used to lean on PHP >= 8.1 shipping
    // CURLOPT_SSL_VERIFYPEER/VERIFYHOST on and on cURL's FOLLOWLOCATION=0 —
    // load-bearing DEFAULTS. This step pins the three as explicit options
    // (curlSecurityOptions()). Three complementary convictions, because each
    // mutation class is invisible to the others:
    //   - map-identity (assertSame on the whole array) reddens a VALUE FLIP
    //     (VERIFYPEER->false, VERIFYHOST->0, FOLLOWLOCATION->true) or a
    //     dropped key;
    //   - source-form reddens DELETING the setopt loop, which is otherwise
    //     behavior-identical at the runtime defaults (the S-shell-017 trap:
    //     the loop's removal falls back to the very defaults it replaced);
    //   - the loopback behavioral test proves the pinned FOLLOWLOCATION=false
    //     has real on-wire effect — a flip to true redds it.
    // ------------------------------------------------------------------

    public function testCurlSecurityOptionsPinTlsVerificationAndForbidRedirects(): void
    {
        $client = new WebhookHttpClient();

        $this->assertSame(
            [
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_FOLLOWLOCATION => false,
            ],
            $client->curlSecurityOptions(),
            'S-plugins-034: the blocking cURL leg pins peer + hostname verification and forbids '
                . 'redirects as EXPLICIT options. A value flip or a dropped key must redden this '
                . 'pin — the strict posture is load-bearing, never a runtime default.',
        );
    }

    public function testPostCurlAppliesTheSecurityOptionsToTheHandle(): void
    {
        $source = (string) file_get_contents(
            (new ReflectionMethod(WebhookHttpClient::class, 'postCurl'))->getFileName(),
        );

        // The seam returning the right map is not enough: postCurl must apply
        // it. Deleting this loop would silently fall back to the defaults the
        // step exists to stop relying on — behavior-identical at runtime, so
        // only a source pin catches it.
        $this->assertMatchesRegularExpression(
            '/foreach \(\$this->curlSecurityOptions\(\) as \$option => \$value\) \{\s*curl_setopt\(\$ch, \$option, \$value\);/s',
            $source,
            'postCurl must feed curlSecurityOptions() into the handle.',
        );
    }

    public function testPostCurlRefusesToFollowARedirectorOnTheWire(): void
    {
        if (! \function_exists('proc_open')) {
            self::markTestSkipped('proc_open required for the loopback fixture server.');
        }

        $root = sys_get_temp_dir() . '/phlix_webhook_redirect_' . uniqid('', true);
        mkdir($root . '/server', 0775, true);
        // /redirect answers 302 -> /landed; /landed is the target a FOLLOWED
        // redirect would reach. /ok is the readiness probe.
        file_put_contents($root . '/server/router.php', <<<'PHP'
<?php
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '';
if ($uri === '/redirect') {
    header('Location: /landed', true, 302);
    exit;
}
if ($uri === '/ok') {
    echo 'PAYLOAD-OK';
    exit;
}
echo 'FOLLOWED';
PHP);

        $proc = null;
        try {
            $port = $this->fixtureFreePort();
            $cmd = 'exec ' . implode(' ', array_map('escapeshellarg', [
                PHP_BINARY,
                '-S',
                "127.0.0.1:{$port}",
                $root . '/server/router.php',
            ]));
            $proc = proc_open(
                $cmd,
                [
                    0 => ['file', '/dev/null', 'r'],
                    1 => ['file', $root . '/server.out', 'w'],
                    2 => ['file', $root . '/server.out', 'a'],
                ],
                $pipes,
            );
            $this->assertIsResource($proc, 'proc_open() refused to start the webhook fixture server');

            $deadline = microtime(true) + 10.0;
            $ready = false;
            $context = stream_context_create(['http' => ['timeout' => 1.0, 'ignore_errors' => true]]);
            while (microtime(true) < $deadline) {
                if (proc_get_status($proc)['running'] === false) {
                    break;
                }
                if (@file_get_contents("http://127.0.0.1:{$port}/ok", false, $context) === 'PAYLOAD-OK') {
                    $ready = true;
                    break;
                }
                usleep(100_000);
            }
            $this->assertTrue($ready, 'the webhook fixture server never became ready.');

            $http = new WebhookHttpClient(timeout: 5, connectTimeout: 5);
            $postCurl = new ReflectionMethod(WebhookHttpClient::class, 'postCurl');

            $result = $postCurl->invoke(
                $http,
                "http://127.0.0.1:{$port}/redirect",
                ['Accept' => 'application/json'],
                '{}',
            );

            // The 302 is the FINAL response: the client never re-dials /landed,
            // so success is false (not 2xx) and the followed target's body never
            // reaches storage. Flip FOLLOWLOCATION to true and the client lands
            // on /landed -> 200/'FOLLOWED' -> this pin reddens.
            $this->assertFalse($result['success'], 'a webhook POST must never treat a 3xx as success.');
            $this->assertSame(302, $result['response_code'], 'the 302 must be reported, not silently followed.');
            $this->assertNotSame('FOLLOWED', $result['response_body'], 'the redirect target body must never be reached.');
        } finally {
            if (is_resource($proc)) {
                $status = proc_get_status($proc);
                if ($status['running'] === true) {
                    proc_terminate($proc, SIGTERM);
                    $stop = microtime(true) + 5.0;
                    while (microtime(true) < $stop && proc_get_status($proc)['running'] === true) {
                        usleep(50_000);
                    }
                    if (proc_get_status($proc)['running'] === true) {
                        proc_terminate($proc, SIGKILL);
                        usleep(200_000);
                    }
                }
                proc_close($proc);
            }
            RecursiveDelete::remove($root);
        }
    }

    private function fixtureFreePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertIsResource($socket, "could not reserve a port: {$errstr} ({$errno})");
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        $this->assertGreaterThan(0, $port);

        return $port;
    }
}
