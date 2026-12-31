<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Integrations\Trakt;

use PHPUnit\Framework\TestCase;
use Phlix\Server\Integrations\Trakt\HttpClient;
use Phlix\Server\Integrations\Trakt\TraktApiException;
use Phlix\Server\Integrations\Trakt\TraktAuthenticationException;
use Phlix\Server\Integrations\Trakt\TraktRateLimitException;
use Psr\Http\Message\ResponseInterface;
use Workerman\Http\Response;

/**
 * Exercises the real {@see HttpClient} status handling behind the public
 * get()/getWithHeaders() surface (finding phlix-server-metadata-028).
 *
 * Before this lane both transport seams were private, so the only Trakt
 * HttpClient test (HttpClientCoroutineForkTest) could reach the async 200 arm
 * and a raw cURL failure — the 401 → TraktAuthenticationException, 429 →
 * TraktRateLimitException (with Retry-After surviving onto the exception, the
 * contract the -007 consumer fix reads) and 4xx/5xx body-mapping arms were all
 * untested. With the seams protected, every arm below drives production
 * requestWithHeaders() logic with only the transport replaced.
 *
 * The lower half pins the cURL HEADERFUNCTION capture end-to-end: a real
 * request through the UNOVERRIDDEN transport against a loopback php -S fixture
 * — the canned subclass above cannot satisfy those two pins, and they die with
 * the closure, proving the capture chain (header lines → PSR-7 headers →
 * getHeaderLine('Retry-After') / extractHeaders()) is what makes them pass.
 */
final class HttpClientStatusTest extends TestCase
{
    /** @var resource|null */
    private $serverProc = null;

    private int $serverPort = 0;

    private string $serverDir = '';

    #[\Override]
    protected function tearDown(): void
    {
        $this->stopServer();
        parent::tearDown();
    }

    /**
     * Build a client whose curl transport returns a canned status/headers/body.
     *
     * @param int                    $status  HTTP status to return.
     * @param array<string, string>  $headers Response headers to return.
     * @param string                 $body    Raw response body.
     */
    private function clientReturning(int $status, array $headers = [], string $body = ''): HttpClient
    {
        return new class ($status, $headers, $body) extends HttpClient {
            /**
             * @param array<string, string> $cannedHeaders
             */
            public function __construct(
                private readonly int $cannedStatus,
                private readonly array $cannedHeaders,
                private readonly string $cannedBody,
            ) {
                parent::__construct(10);
            }

            #[\Override]
            protected function requestCurl(
                string $method,
                string $url,
                ?string $body,
                array $headers,
            ): ResponseInterface {
                return new Response($this->cannedStatus, $this->cannedHeaders, $this->cannedBody);
            }
        };
    }

    public function testUnauthorizedMapsToAuthenticationException(): void
    {
        $client = $this->clientReturning(401, [], '{"error":"bad token"}');

        $this->expectException(TraktAuthenticationException::class);
        $this->expectExceptionMessage('Unauthorized - token invalid or expired');

        $client->get('/users/me');
    }

    public function testRateLimitCarriesRetryAfterOntoTheException(): void
    {
        $client = $this->clientReturning(429, ['Retry-After' => '7'], '{"error":"Too Many Requests"}');

        try {
            $client->get('/users/me');
            $this->fail('expected TraktRateLimitException for a 429 response');
        } catch (TraktRateLimitException $exception) {
            // The -007 consumer fix reads this integer off the exception; a
            // transport that dropped Retry-After would surface 0 here.
            $this->assertSame(7, $exception->retryAfter);
            $this->assertStringContainsString('retry after 7s', $exception->getMessage());
            $this->assertSame(429, $exception->getCode());
        }
    }

    public function testRateLimitWithoutRetryAfterHeaderStaysZero(): void
    {
        $client = $this->clientReturning(429, [], 'slow down');

        try {
            $client->post('/checkin', ['movie_id' => 1]);
            $this->fail('expected TraktRateLimitException for a 429 response');
        } catch (TraktRateLimitException $exception) {
            $this->assertSame(0, $exception->retryAfter);
            $this->assertSame('Rate limit exceeded', $exception->getMessage());
        }
    }

    public function testServerErrorPrefersTheErrorFieldFromTheJsonBody(): void
    {
        $client = $this->clientReturning(502, [], '{"error":"Upstream blew up"}');

        try {
            $client->get('/shows/1');
            $this->fail('expected TraktApiException for a 502 response');
        } catch (TraktApiException $exception) {
            $this->assertNotInstanceOf(TraktRateLimitException::class, $exception);
            $this->assertNotInstanceOf(TraktAuthenticationException::class, $exception);
            $this->assertSame('Upstream blew up', $exception->getMessage());
            $this->assertSame(502, $exception->getCode());
        }
    }

    public function testServerErrorFallsBackToTheMessageField(): void
    {
        $client = $this->clientReturning(400, [], '{"message":"Bad watch time"}');

        $this->expectException(TraktApiException::class);
        $this->expectExceptionMessage('Bad watch time');

        $client->post('/scrobble/start', ['progress' => 120]);
    }

    public function testServerErrorWithUnparseableBodyMapsToTheHttpCode(): void
    {
        $client = $this->clientReturning(500, [], '<html>gateway exploded</html>');

        try {
            $client->get('/shows/1');
            $this->fail('expected TraktApiException for a 500 response');
        } catch (TraktApiException $exception) {
            $this->assertSame('HTTP 500', $exception->getMessage());
            $this->assertSame(500, $exception->getCode());
        }
    }

    public function testSuccessDecodesBodyAndLowercasesHeaderNames(): void
    {
        $client = $this->clientReturning(
            200,
            ['X-Pagination-Page-Count' => '3', 'Content-Type' => 'application/json'],
            '{"items":[1,2]}'
        );

        $result = $client->getWithHeaders('/shows/trending');

        $this->assertSame(['items' => [1, 2]], $result['body']);
        $this->assertSame('3', $result['headers']['x-pagination-page-count']);
    }

    public function testEmptyUrlGuardRunsInsideTheDispatcherNotTheTransport(): void
    {
        // A transport that refuses to answer must never be reached: the ''
        // guard lives in requestWithHeaders(), above either seam.
        $client = $this->clientReturning(200, [], '{"items":[]}');

        $this->expectException(TraktApiException::class);
        $this->expectExceptionMessage('URL cannot be empty');

        $client->get('');
    }

    public function testRealCurlTransportFeedsCapturedRetryAfterToTheRateLimitArm(): void
    {
        // No seam override: the whole point is the end-to-end HEADERFUNCTION
        // capture. If the closure stopped writing header lines into the PSR-7
        // response, Retry-After would read '' → retryAfter 0 → red.
        $client = new HttpClient(5);

        try {
            $client->get($this->serverUrl('/limited'));
            $this->fail('expected TraktRateLimitException from the fixture 429 arm');
        } catch (TraktRateLimitException $exception) {
            $this->assertSame(7, $exception->retryAfter);
        }
    }

    public function testRealCurlTransportSurfacesCapturedHeadersInTheResultMap(): void
    {
        $client = new HttpClient(5);

        $result = $client->getWithHeaders($this->serverUrl('/page'));

        $this->assertSame(['items' => [1, 2, 3]], $result['body']);
        $this->assertSame('3', $result['headers']['x-pagination-page-count']);
    }

    private function serverUrl(string $path): string
    {
        $this->startServer();

        return "http://127.0.0.1:{$this->serverPort}{$path}";
    }

    private function startServer(): void
    {
        if ($this->serverProc !== null) {
            return;
        }

        $this->serverDir = sys_get_temp_dir() . '/phlix_trakt_headerfn_' . uniqid('', true);
        mkdir($this->serverDir, 0775, true);
        file_put_contents($this->serverDir . '/router.php', $this->routerScript());

        $lastError = '';
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $port = $this->freePort();
            $out = $this->serverDir . "/server-{$attempt}.out";

            // `exec ` is load-bearing (house S315 law, see
            // AccessScheduleHeadNoBodyWireTest): without it proc_terminate()
            // would signal the shell while php -S keeps serving.
            $cmd = 'exec ' . implode(' ', array_map('escapeshellarg', [
                PHP_BINARY,
                '-S',
                "127.0.0.1:{$port}",
                $this->serverDir . '/router.php',
            ]));

            $proc = proc_open(
                $cmd,
                [0 => ['file', '/dev/null', 'r'], 1 => ['file', $out, 'w'], 2 => ['file', $out, 'a']],
                $pipes,
            );
            $this->assertIsResource($proc, 'proc_open() refused to start the header-capture fixture server');
            $this->serverProc = $proc;
            $this->serverPort = $port;

            if ($this->waitForReady()) {
                return;
            }

            $lastError = "port {$port}: " . (is_file($out) ? (string) file_get_contents($out) : '(no output)');
            $this->stopServer();
        }

        $this->fail("the header-capture fixture server never became ready.\n{$lastError}");
    }

    private function routerScript(): string
    {
        return <<<'PHP'
<?php
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? '';
if ($uri === '/limited') {
    header('Retry-After: 7');
    header('X-Pagination-Page-Count: 3');
    http_response_code(429);
    echo '{"error":"Too Many Requests"}';
    exit;
}
if ($uri === '/page') {
    header('X-Pagination-Page-Count: 3');
    header('Content-Type: application/json');
    echo '{"items":[1,2,3]}';
    exit;
}
if ($uri === '/ready') {
    echo 'PAYLOAD-OK';
    exit;
}
http_response_code(500);
echo 'unexpected arm';
PHP;
    }

    private function waitForReady(): bool
    {
        $deadline = hrtime(true) + 10_000_000_000;
        $context = stream_context_create(['http' => ['timeout' => 1.0, 'ignore_errors' => true]]);
        while (hrtime(true) < $deadline) {
            if ($this->serverProc !== null && proc_get_status($this->serverProc)['running'] === false) {
                return false;
            }
            $body = @file_get_contents("http://127.0.0.1:{$this->serverPort}/ready", false, $context);
            if ($body === 'PAYLOAD-OK') {
                return true;
            }
            usleep(100_000);
        }

        return false;
    }

    private function stopServer(): void
    {
        if ($this->serverProc === null) {
            return;
        }
        $status = proc_get_status($this->serverProc);
        if ($status['running'] === true) {
            proc_terminate($this->serverProc, SIGTERM);
            $deadline = hrtime(true) + 5_000_000_000;
            while (hrtime(true) < $deadline && proc_get_status($this->serverProc)['running'] === true) {
                usleep(50_000);
            }
            if (proc_get_status($this->serverProc)['running'] === true) {
                proc_terminate($this->serverProc, SIGKILL);
                usleep(200_000);
            }
        }
        proc_close($this->serverProc);
        $this->serverProc = null;

        if ($this->serverDir !== '') {
            foreach (glob($this->serverDir . '/*') ?: [] as $file) {
                unlink($file);
            }
            @rmdir($this->serverDir);
            $this->serverDir = '';
        }
    }

    private function freePort(): int
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        $this->assertIsResource($socket, "could not reserve a port: {$errstr} ({$errno})");
        $name = (string) stream_socket_get_name($socket, false);
        fclose($socket);
        $port = (int) substr($name, (int) strrpos($name, ':') + 1);
        $this->assertGreaterThan(0, $port);

        return $port;
    }

    /**
     * metadata-011: the group-wide response-size cap is pinned to the estate
     * precedent (phlix-shared TrashGuidesProvider MAX_RESPONSE_BYTES).
     */
    public function testResponseSizeCapMatchesTheEstatePrecedent(): void
    {
        $cap = (new \ReflectionClassConstant(HttpClient::class, 'MAX_RESPONSE_BYTES'))->getValue();

        $this->assertSame(33_554_432, $cap);
    }

    /**
     * metadata-011: the cURL write seam accumulates only while the body fits;
     * the shared accounting contract with the metadata client family.
     */
    public function testWriteBoundedChunkAccumulatesUntilTheCapThenAborts(): void
    {
        $buffer = '';

        $this->assertSame(3, HttpClient::writeBoundedChunk('abc', $buffer, 5));
        $this->assertSame('abc', $buffer);

        $this->assertSame(0, HttpClient::writeBoundedChunk('def', $buffer, 5));
        $this->assertSame('abc', $buffer, 'the over-cap chunk must not be partially appended');

        $this->assertSame(2, HttpClient::writeBoundedChunk('de', $buffer, 5));
        $this->assertSame('abcde', $buffer, 'exactly reaching the cap is within bounds');
    }

    /**
     * metadata-011: an oversized body throws the transport family
     * (TraktApiException itself) before the 429 mapping can turn garbage into
     * a RateLimit, and before any decode. The cap seam is shrunk so the
     * fixture stays bytes, not 32 MiB.
     */
    public function testOversizedBodyThrowsTheTransportFamilyBeforeStatusMapping(): void
    {
        $client = new class extends HttpClient {
            public function __construct()
            {
                parent::__construct(10);
            }

            #[\Override]
            protected function requestCurl(
                string $method,
                string $url,
                ?string $body,
                array $headers,
            ): ResponseInterface {
                // 429 + Retry-After is the decoy: an unmapped garbage body must
                // never be classified as a rate limit off its prefix.
                return new Response(429, ['Retry-After' => '1'], str_repeat('x', 65));
            }

            #[\Override]
            protected function maxResponseBytes(): int
            {
                return 64;
            }
        };

        try {
            $client->get('/users/me');
            $this->fail('expected TraktApiException for an oversized response body');
        } catch (TraktApiException $exception) {
            // Exact class, not a subclass: TraktRateLimitException/
            // TraktAuthenticationException also descend from TraktApiException,
            // and either here would mean the cap check lost the race.
            $this->assertSame(TraktApiException::class, $exception::class);
            $this->assertStringContainsString('exceeded 64-byte cap', $exception->getMessage());
        }
    }
}
