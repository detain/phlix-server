<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Metadata;

use PHPUnit\Framework\TestCase;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Media\Metadata\MetadataFailureKind;
use Phlix\Media\Metadata\MetadataHttpClient;
use Phlix\Media\Metadata\MetadataHttpResult;
use PHPUnit\Framework\Attributes\DataProvider;
use Phlix\Tests\Support\Coroutine\RunsInCoroutine;
use ReflectionMethod;
use ReflectionProperty;
use Workerman\Http\Client;

/**
 * Covers the classification that separates "no results" from "bad API key",
 * the transport diagnostics that say WHY a request never completed, and the
 * honest (shallow) contract of the client's key normalization.
 *
 * The regression these guard: an HTTP 401 carrying TMDB `status_code` 7 used to
 * be handed back to providers as an ordinary response body, so it was logged as
 * a routine DEBUG "search miss" alongside genuine zero-result searches.
 * Transport nulls likewise used to discard their curl reason, making a DNS
 * failure indistinguishable from a timeout in every log line.
 */
class MetadataHttpResultTest extends TestCase
{
    use RunsInCoroutine;

    #[\Override]
    protected function setUp(): void
    {
        // The end-to-end transport test drives the real client, which logs
        // through LoggerFactory — same init the status suite uses.
        LoggerFactory::init(__DIR__ . '/../../../../config/logger.php');
    }
    public function testTwoHundredWithZeroResultsIsSuccess(): void
    {
        $result = MetadataHttpResult::classify(200, ['page' => 1, 'results' => [], 'total_results' => 0]);

        $this->assertTrue($result->isSuccess());
        $this->assertFalse($result->isFailure());
        $this->assertFalse($result->isAuthFailure());
        $this->assertSame(MetadataFailureKind::None, $result->kind);
        $this->assertSame([], $result->body()['results']);
    }

    public function testInvalidApiKeyIsAnAuthFailureNotAMiss(): void
    {
        // The exact prod payload: TMDB v3 with a 10-character key.
        $result = MetadataHttpResult::classify(401, [
            'success' => false,
            'status_code' => 7,
            'status_message' => 'Invalid API key: You must be granted a valid key.',
        ]);

        $this->assertFalse($result->isSuccess());
        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->isAuthFailure());
        $this->assertTrue($result->countsAgainstHealth());
        $this->assertSame(MetadataFailureKind::Auth, $result->kind);
        $this->assertSame(7, $result->providerStatusCode);
        $this->assertSame(401, $result->httpStatus);
        $this->assertStringContainsString('Invalid API key', (string) $result->providerMessage);
    }

    public function testAuthFailureBodyIsNeverExposedAsData(): void
    {
        $result = MetadataHttpResult::classify(401, [
            'success' => false,
            'status_code' => 7,
            'status_message' => 'Invalid API key: You must be granted a valid key.',
        ]);

        // This is the whole point: an error body must not reach a caller that
        // is about to look for a 'results' key in it.
        $this->assertNull($result->body());
    }

    public function testNotFoundIsBenignAndDoesNotCountAgainstHealth(): void
    {
        $result = MetadataHttpResult::classify(404, [
            'success' => false,
            'status_code' => 34,
            'status_message' => 'The resource you requested could not be found.',
        ]);

        $this->assertSame(MetadataFailureKind::NotFound, $result->kind);
        $this->assertFalse($result->isFailure());
        $this->assertFalse($result->countsAgainstHealth());
        $this->assertFalse($result->isAuthFailure());
        $this->assertSame(34, $result->providerStatusCode);
        // Still no body — a 404 carries no data either.
        $this->assertNull($result->body());
    }

    /**
     * @return array<string, array{int, int, MetadataFailureKind}>
     */
    public static function providerAuthStatusCodes(): array
    {
        return [
            'authentication failed (3)' => [401, 3, MetadataFailureKind::Auth],
            'invalid api key (7)' => [401, 7, MetadataFailureKind::Auth],
            'suspended api key (10)' => [401, 10, MetadataFailureKind::Auth],
            'authentication failed (14)' => [401, 14, MetadataFailureKind::Auth],
            'device denied (16)' => [401, 16, MetadataFailureKind::Auth],
            'session denied (17)' => [401, 17, MetadataFailureKind::Auth],
        ];
    }

    #[DataProvider('providerAuthStatusCodes')]
    public function testProviderAuthStatusCodesAllClassifyAsAuth(
        int $httpStatus,
        int $providerCode,
        MetadataFailureKind $expected
    ): void {
        $result = MetadataHttpResult::classify($httpStatus, [
            'success' => false,
            'status_code' => $providerCode,
        ]);

        $this->assertSame($expected, $result->kind);
    }

    public function testProviderStatusCodeWinsOverHttpStatus(): void
    {
        // A 200 that nonetheless carries an auth status_code is still auth-broken.
        $result = MetadataHttpResult::classify(200, ['status_code' => 7, 'success' => false]);

        $this->assertSame(MetadataFailureKind::Auth, $result->kind);
    }

    public function testNumericStringStatusCodeIsRecognised(): void
    {
        $result = MetadataHttpResult::classify(401, ['status_code' => '7']);

        $this->assertSame(MetadataFailureKind::Auth, $result->kind);
        $this->assertSame(7, $result->providerStatusCode);
    }

    public function testForbiddenIsAuthFailure(): void
    {
        $this->assertSame(MetadataFailureKind::Auth, MetadataHttpResult::classify(403, [])->kind);
    }

    public function testRateLimitAndServerErrorsAreClassified(): void
    {
        $this->assertSame(MetadataFailureKind::RateLimited, MetadataHttpResult::classify(429, [])->kind);
        $this->assertSame(MetadataFailureKind::ServerError, MetadataHttpResult::classify(500, [])->kind);
        $this->assertSame(MetadataFailureKind::ServerError, MetadataHttpResult::classify(503, [])->kind);
        $this->assertSame(MetadataFailureKind::ClientError, MetadataHttpResult::classify(422, [])->kind);
    }

    public function testTwoHundredWithExplicitFailureFlagIsNotSuccess(): void
    {
        $result = MetadataHttpResult::classify(200, ['success' => false]);

        $this->assertFalse($result->isSuccess());
        $this->assertSame(MetadataFailureKind::ClientError, $result->kind);
    }

    public function testTransportFailureCarriesNoStatus(): void
    {
        $result = MetadataHttpResult::failure(MetadataFailureKind::Transport);

        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->countsAgainstHealth());
        $this->assertNull($result->httpStatus);
        $this->assertNull($result->body());
    }

    public function testUnsupportedLookupDoesNotCountAgainstHealth(): void
    {
        $result = MetadataHttpResult::unsupported("unknown id_type 'bogus'");

        // A local caller bug must not be attributed to the upstream provider…
        $this->assertFalse($result->countsAgainstHealth());
        // …but it is still a fault, not a miss.
        $this->assertTrue($result->isFailure());
        $this->assertSame("unknown id_type 'bogus'", $result->providerMessage);
    }

    public function testLogContextNamesTheOutcomeAndOmitsNulls(): void
    {
        $context = MetadataHttpResult::classify(401, [
            'status_code' => 7,
            'status_message' => 'Invalid API key: You must be granted a valid key.',
        ])->logContext();

        $this->assertSame('auth', $context['outcome']);
        $this->assertSame(401, $context['http_status']);
        $this->assertSame(7, $context['provider_status_code']);

        $bare = MetadataHttpResult::failure(MetadataFailureKind::Transport)->logContext();
        $this->assertSame(['outcome' => 'transport'], $bare);
    }

    public function testTvdbAndFanartErrorMessageKeysAreRecognised(): void
    {
        $tvdb = MetadataHttpResult::classify(401, ['Error' => 'Not Authorized']);
        $this->assertSame('Not Authorized', $tvdb->providerMessage);

        $fanart = MetadataHttpResult::classify(401, ['error message' => 'Invalid API key']);
        $this->assertSame('Invalid API key', $fanart->providerMessage);
    }

    public function testProviderMessageIsTruncated(): void
    {
        $result = MetadataHttpResult::classify(401, ['status_message' => str_repeat('x', 500)]);

        $this->assertSame(200, mb_strlen((string) $result->providerMessage));
    }

    public function testLogLevelsMatchOperationalSeverity(): void
    {
        $this->assertSame('error', MetadataFailureKind::Auth->logLevel());
        $this->assertSame('warning', MetadataFailureKind::Transport->logLevel());
        $this->assertSame('warning', MetadataFailureKind::RateLimited->logLevel());
        $this->assertSame('warning', MetadataFailureKind::ServerError->logLevel());
        $this->assertSame('warning', MetadataFailureKind::InvalidBody->logLevel());
        // Benign outcomes stay at DEBUG so a library scan cannot flood the log.
        $this->assertSame('debug', MetadataFailureKind::None->logLevel());
        $this->assertSame('debug', MetadataFailureKind::NotFound->logLevel());
    }

    public function testFromTransportErrorCarriesCurlDiagnostics(): void
    {
        $result = MetadataHttpResult::fromTransportError(6, 'Could not resolve host: api.themoviedb.org');

        $this->assertSame(MetadataFailureKind::Transport, $result->kind);
        $this->assertTrue($result->isFailure());
        $this->assertTrue($result->countsAgainstHealth());
        $this->assertNull($result->httpStatus);
        $this->assertNull($result->body());
        $this->assertNull($result->providerStatusCode);
        $this->assertNull($result->providerMessage);
        // The whole point of the fix: DNS vs timeout vs refused-connect are
        // distinguishable on the result instead of all logging identical.
        $this->assertSame(6, $result->curlErrno);
        $this->assertSame('Could not resolve host: api.themoviedb.org', $result->curlError);
    }

    public function testFromTransportErrorLogContextCarriesErrnoAndReason(): void
    {
        $context = MetadataHttpResult::fromTransportError(28, 'Operation timed out')->logContext();

        $this->assertSame('transport', $context['outcome']);
        $this->assertSame(28, $context['curl_errno']);
        $this->assertSame('Operation timed out', $context['curl_error']);
    }

    public function testFromTransportErrorWithoutDiagnosticsMatchesBareTransport(): void
    {
        // Call sites that know nothing about a diagnostic (and the compact
        // bare-transport pin above) must keep the exact same log shape.
        $this->assertSame(
            MetadataHttpResult::failure(MetadataFailureKind::Transport)->logContext(),
            MetadataHttpResult::fromTransportError()->logContext(),
        );
    }

    public function testCurlErrorMessageIsTruncated(): void
    {
        $result = MetadataHttpResult::fromTransportError(7, str_repeat('x', 500));

        $this->assertSame(200, mb_strlen((string) $result->curlError));
    }

    /**
     * Pins the honest normalizeKeys() contract (finding 038 resolution):
     * top-level string-cast with PHP's canonical-integer key-coercion floor,
     * nested arrays deliberately NOT walked — exactly what the re-scoped
     * docblock states.
     */
    public function testNormalizeKeysContractIsHonestlyTopLevelOnly(): void
    {
        $normalize = new ReflectionMethod(MetadataHttpClient::class, 'normalizeKeys');

        $out = $normalize->invoke(null, [
            'page' => 1,
            '7' => 'top-level numeric key',
            'results' => ['0' => ['id' => 1]],
        ]);

        // Top level: string keys survive; the canonical numeric key lands as
        // int regardless of the (string) cast — the coercion floor the
        // docblock now states instead of hiding.
        $this->assertSame(['page', 7, 'results'], array_keys($out));

        // Depth: untouched. The nested list keeps its decoded int key;
        // consumers (the MetadataValue accessors) tolerate that today.
        $this->assertSame([0], array_keys($out['results']));
        $this->assertSame(['id'], array_keys($out['results'][0]));
    }

    public function testTransportFailureCarriesTheRealCurlReasonEndToEnd(): void
    {
        // Nothing can listen on port 1 without privileges, so a loopback
        // connect is refused synchronously: no DNS, no external network, no
        // event loop. Exercises the whole capture path — requestCurl's null
        // exit, fromTransportError, and the log context finishFailure feeds
        // the warning line with.
        $client = new MetadataHttpClient('http://127.0.0.1:1', 'k', 2);

        $result = $client->getResult('/search/movie', ['query' => 'transport']);

        $this->assertSame(MetadataFailureKind::Transport, $result->kind);

        $context = $result->logContext();
        $this->assertSame(7, $context['curl_errno'] ?? null, 'the refused connect must survive as its errno');
        $this->assertIsString($context['curl_error'] ?? null);
        $this->assertNotSame('', (string) ($context['curl_error'] ?? ''));
        $this->assertStringNotContainsString(
            'api_key=',
            (string) ($context['curl_error'] ?? ''),
            'transport diagnostics must not smuggle the credential'
        );

        $this->assertSame(1, $client->health()->snapshot()['127.0.0.1']['failures']);
    }

    /**
     * Error-callback payloads for the async transport leg. The codes are the
     * point: 111 is a socket errno, 0 decodes as CURLE_OK on a genuine
     * failure, -1 lives outside curl's space entirely — every one of them
     * would have been stamped into curl_errno by the old getCode() leg, and
     * the third message also re-proves credential redaction rides it.
     *
     * @return array<string, array{0: string, 1: int, 2: string}>
     */
    public static function providerAsyncErrorLegThrows(): array
    {
        return [
            'socket errno masquerading as curl code' => [
                'Connection refused to 127.0.0.1:1',
                111,
                'Connection refused to 127.0.0.1:1',
            ],
            'code 0 decodes as CURLE_OK on a failure' => [
                'Name lookup failed',
                0,
                'Name lookup failed',
            ],
            'credential smuggling is still redacted' => [
                'Dial failed ?api_key=SECRETVALUE',
                -1,
                'Dial failed ?api_key=REDACTED',
            ],
        ];
    }

    /**
     * Seed the lazily built workerman client seam so requestAsync talks to a
     * fake whose callbacks fire deterministically (fork-test idiom).
     */
    private function injectAsyncClient(MetadataHttpClient $client, Client $fake): void
    {
        $property = new ReflectionProperty(MetadataHttpClient::class, 'asyncClient');
        $property->setValue($client, $fake);
    }

    /**
     * Read the private transport diagnostic recorded by the async leg.
     *
     * @return array{errno: int|null, error: string|null}
     */
    private function transportDiagnostic(MetadataHttpClient $client): array
    {
        $property = new ReflectionProperty(MetadataHttpClient::class, 'lastTransportDiagnostic');
        /** @var array{errno: int|null, error: string|null}|null $diagnostic */
        $diagnostic = $property->getValue($client);

        if (!is_array($diagnostic)) {
            $this->fail('the async transport leg must record a diagnostic');
        }

        return $diagnostic;
    }

    /**
     * The async error callback must leave curl_errno in its own domain: this
     * leg has no cURL handle, so the field stays null (absent from the log
     * context) while the redacted reason carries the diagnosis.
     */
    #[DataProvider('providerAsyncErrorLegThrows')]
    public function testAsyncErrorCallbackLegKeepsCurlErrnoDomainEmpty(
        string $message,
        int $code,
        string $redacted
    ): void {
        if (!extension_loaded('swoole')) {
            $this->markTestSkipped('ext-swoole is required to execute the async transport branch.');
        }

        $fake = $this->createMock(Client::class);
        $fake->expects($this->once())
            ->method('request')
            ->willReturnCallback(
                static function (string $url, array $options) use ($message, $code): void {
                    unset($url);
                    ($options['error'])(new \RuntimeException($message, $code));
                }
            );

        $client = new MetadataHttpClient('http://metadata.test', 'k', 1);
        $this->injectAsyncClient($client, $fake);

        $requestAsync = new ReflectionMethod(MetadataHttpClient::class, 'requestAsync');
        $url = 'http://metadata.test/search/movie';
        $headers = ['Accept' => 'application/json'];
        $response = $this->runInCoroutine(
            fn (): mixed => $requestAsync->invoke($client, $url, $headers)
        );

        $this->assertNull($response, 'a failed async request resolves to no response');

        $diagnostic = $this->transportDiagnostic($client);
        $this->assertNull(
            $diagnostic['errno'],
            'the async leg has no cURL handle — Throwable::getCode() must not masquerade as curl_errno'
        );
        $this->assertSame($redacted, $diagnostic['error']);

        $context = MetadataHttpResult::fromTransportError($diagnostic['errno'], $diagnostic['error'])->logContext();
        $this->assertArrayNotHasKey('curl_errno', $context, 'no cURL handle means no curl_errno in the log context');
        $this->assertSame($redacted, $context['curl_error'] ?? null);
    }

    /**
     * The timeout leg reports the honest "no async response" reason and
     * fabricates no curl_errno either — cURL never owned that failure.
     * (1s wall: the channel pop really waits the client timeout.)
     */
    public function testAsyncTimeoutLegReportsNoResponseWithoutFabricatingCurlErrno(): void
    {
        if (!extension_loaded('swoole')) {
            $this->markTestSkipped('ext-swoole is required to execute the async transport branch.');
        }

        $fake = $this->createMock(Client::class);
        $fake->expects($this->once())
            ->method('request')
            ->willReturnCallback(
                static function (string $url, array $options): void {
                    // Fire neither callback: the channel stays empty until the pop times out.
                    unset($url, $options);
                }
            );

        $client = new MetadataHttpClient('http://metadata.test', 'k', 1);
        $this->injectAsyncClient($client, $fake);

        $requestAsync = new ReflectionMethod(MetadataHttpClient::class, 'requestAsync');
        $url = 'http://metadata.test/search/movie';
        $headers = ['Accept' => 'application/json'];
        $response = $this->runInCoroutine(
            fn (): mixed => $requestAsync->invoke($client, $url, $headers)
        );

        $this->assertNull($response);

        $diagnostic = $this->transportDiagnostic($client);
        $this->assertNull($diagnostic['errno']);
        $this->assertSame('no async response within 1s', $diagnostic['error']);

        $context = MetadataHttpResult::fromTransportError($diagnostic['errno'], $diagnostic['error'])->logContext();
        $this->assertArrayNotHasKey('curl_errno', $context);
        $this->assertSame(
            'no async response within 1s',
            $context['curl_error'] ?? null,
            'the timeout reason must reach the log context'
        );
    }
}
