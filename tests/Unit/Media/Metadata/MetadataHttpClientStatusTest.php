<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Metadata;

use PHPUnit\Framework\TestCase;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Media\Metadata\MetadataFailureKind;
use Phlix\Media\Metadata\MetadataHttpClient;
use Phlix\Media\Metadata\ProviderHealthTracker;
use Phlix\Media\Metadata\TmdbProvider;
use Psr\Http\Message\ResponseInterface;
use ReflectionClassConstant;
use ReflectionProperty;
use Workerman\Http\Response;

/**
 * Exercises the real {@see MetadataHttpClient::getResult()} status handling.
 *
 * Only the transport is replaced — by a per-attempt script (one canned
 * [status, body] step consumed per call) — so the status classification,
 * caching, and health-tracking wiring under test is the production code path.
 * This is the exact layer where an HTTP 401 body was being returned as if it
 * were data, and the script-per-call shape is what lets multi-attempt retry
 * flows be driven at all (phlix-server-metadata-008; the retry pins live in
 * {@see MetadataHttpClientRetryTest}).
 * The lower half of the file drives the same production store/eviction path
 * for the cache's dual ceilings (entry count and serialized bytes) and its
 * opportunistic expiry purge, and the final section observes the wire-facing
 * assembly S-metadata-05 added: the default User-Agent, and the bearer/
 * query-param credential decision on the request target.
 */
class MetadataHttpClientStatusTest extends TestCase
{
    /**
     * A syntactically v4-shaped TMDB API token: three base64url segments with
     * the 'eyJ' prefix a JSON header encodes to — the exact shape the bearer
     * transport keys on (signature segment needs no padding to be shape-true).
     */
    private const V4_JWT = 'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9.eyJzdWIiOiJwaGxpeCJ9.dGVzdC1zaWduYXR1cmU';

    /** A 32-hex legacy v3 key — the shape that must never ride a Bearer header. */
    private const V3_KEY = 'a3f5c9d8e7b6a5c4d3e2f1a0b9c8d7e6';

    #[\Override]
    protected function setUp(): void
    {
        LoggerFactory::init(__DIR__ . '/../../../../config/logger.php');
    }

    /**
     * Build a client whose transport follows a per-attempt script.
     *
     * The status seam used to answer every call with one canned Response,
     * which kept the retry loop invisible to assertions
     * (phlix-server-metadata-008): a single repeated answer cannot tell
     * "served once" from "retried and recovered". The scripted seam consumes
     * one [status, body] step per transport call, so a test controls exactly
     * what each attempt sees — and running out of steps fails loudly rather
     * than repeating a stale answer in silence, which additionally convicts
     * any accidental extra transport call (a non-retryable status growing
     * retries it must never have had).
     *
     * @param list<array{0: int, 1: string}> $script Steps consumed per transport call.
     * @param ProviderHealthTracker|null     $health Optional tracker under test.
     */
    private function clientRunningScript(array $script, ?ProviderHealthTracker $health = null): MetadataHttpClient
    {
        return new class ('https://api.themoviedb.org/3', 'k', 10, $health, $script) extends MetadataHttpClient {
            /** @var list<array{0: int, 1: string}> */
            private array $steps;

            /**
             * @param list<array{0: int, 1: string}> $steps
             */
            public function __construct(
                string $baseUrl,
                string $apiKey,
                int $timeout,
                ?ProviderHealthTracker $health,
                array $steps,
            ) {
                parent::__construct($baseUrl, $apiKey, $timeout, $health);
                $this->steps = $steps;
            }

            #[\Override]
            protected function requestCurl(string $url, array $headers): ResponseInterface
            {
                $step = array_shift($this->steps);
                if ($step === null) {
                    throw new \LogicException(
                        'canned response script exhausted — more transport calls than script steps'
                    );
                }

                return new Response($step[0], [], $step[1]);
            }
        };
    }

    /**
     * Build a client whose transport answers its (single) scripted step.
     *
     * Callers that exercise more than one transport call list their steps
     * explicitly through {@see clientRunningScript()}.
     *
     * @param int    $status HTTP status to return.
     * @param string $body   Raw response body.
     */
    private function clientReturning(
        int $status,
        string $body,
        ?ProviderHealthTracker $health = null
    ): MetadataHttpClient {
        return $this->clientRunningScript([[$status, $body]], $health);
    }

    public function testInvalidApiKeyBodyIsNotReturnedAsData(): void
    {
        // The exact prod payload. Before the fix, get() returned this array —
        // the provider then looked for a 'results' key, did not find one, and
        // logged a DEBUG "search miss".
        $client = $this->clientReturning(401, json_encode([
            'success' => false,
            'status_code' => 7,
            'status_message' => 'Invalid API key: You must be granted a valid key.',
        ]));

        $this->assertNull(
            $client->get('/search/movie', ['query' => 'The Matrix']),
            'an HTTP 401 error body must never be handed back as a response'
        );
    }

    public function testInvalidApiKeyIsClassifiedAsAuthWithTheProviderStatusCode(): void
    {
        $client = $this->clientReturning(401, json_encode([
            'success' => false,
            'status_code' => 7,
            'status_message' => 'Invalid API key: You must be granted a valid key.',
        ]));

        $result = $client->getResult('/search/movie', ['query' => 'The Matrix']);

        $this->assertTrue($result->isAuthFailure());
        $this->assertSame(MetadataFailureKind::Auth, $result->kind);
        $this->assertSame(401, $result->httpStatus);
        $this->assertSame(7, $result->providerStatusCode);
        $this->assertNull($result->body());
    }

    public function testSuccessfulEmptySearchReturnsTheBody(): void
    {
        $client = $this->clientReturning(200, json_encode([
            'page' => 1,
            'results' => [],
            'total_results' => 0,
        ]));

        $body = $client->get('/search/movie', ['query' => 'Nothing']);

        $this->assertIsArray($body);
        $this->assertSame([], $body['results']);
    }

    public function testAuthFailureFeedsTheHealthTracker(): void
    {
        $health = new ProviderHealthTracker();
        $client = $this->clientReturning(401, json_encode(['status_code' => 7]), $health);

        $client->getResult('/search/movie', ['query' => 'a']);

        $snapshot = $health->snapshot();
        $this->assertSame(1, $snapshot['tmdb']['failures']);
        $this->assertFalse($snapshot['tmdb']['ever_succeeded']);
        $this->assertFalse($health->isHealthy('tmdb'));
    }

    public function testSuccessFeedsTheHealthTracker(): void
    {
        $health = new ProviderHealthTracker();
        $client = $this->clientReturning(200, json_encode(['results' => []]), $health);

        $client->getResult('/search/movie', ['query' => 'a']);

        $snapshot = $health->snapshot();
        $this->assertSame(1, $snapshot['tmdb']['successes']);
        $this->assertTrue($snapshot['tmdb']['ever_succeeded']);
        $this->assertTrue($health->isHealthy('tmdb'));
    }

    public function testAuthFailureIsNotCached(): void
    {
        $health = new ProviderHealthTracker();
        // Two explicit steps: the seam is consumed per transport call, so a
        // third call — an accidental retry of a non-retryable status — would
        // exhaust the script and fail loudly instead of quietly repeating.
        $client = $this->clientRunningScript([
            [401, $this->encodeJson(['status_code' => 7])],
            [401, $this->encodeJson(['status_code' => 7])],
        ], $health);

        $client->getResult('/search/movie', ['query' => 'a']);
        $client->getResult('/search/movie', ['query' => 'a']);

        // Two real attempts, not one attempt plus a cache hit — a rejected key
        // must not be remembered as if it were a valid answer.
        $this->assertSame(2, $health->snapshot()['tmdb']['failures']);
    }

    public function testProviderLabelIsDerivedFromTheBaseUrl(): void
    {
        $this->assertSame('tmdb', (new MetadataHttpClient('https://api.themoviedb.org/3', 'k'))->providerLabel());
        $this->assertSame('tvdb', (new MetadataHttpClient('https://api.thetvdb.com', 'k'))->providerLabel());
        $this->assertSame('fanart', (new MetadataHttpClient('https://webservice.fanart.tv/v3', 'k'))->providerLabel());
        // Unknown hosts still get their own bucket rather than a shared one.
        $unknownHost = new MetadataHttpClient('https://example.invalid/v1', 'k');
        $this->assertSame('example.invalid', $unknownHost->providerLabel());
    }

    public function testNotFoundIsBenignAndDoesNotCountAgainstHealth(): void
    {
        $health = new ProviderHealthTracker();
        $client = $this->clientReturning(404, json_encode(['status_code' => 34]), $health);

        $result = $client->getResult('/movie/99999999');

        $this->assertSame(MetadataFailureKind::NotFound, $result->kind);
        $this->assertNull($result->body());
        // A scan over titles that aren't in TMDB must not look like an outage.
        $this->assertSame([], $health->snapshot());
        $this->assertTrue($health->isHealthy('tmdb'));
    }

    public function testUnparseableBodyIsAFailureNotAnEmptyResult(): void
    {
        $client = $this->clientReturning(200, '<html>gateway error</html>');

        $result = $client->getResult('/search/movie');

        $this->assertSame(MetadataFailureKind::InvalidBody, $result->kind);
        $this->assertNull($result->body());
    }

    /**
     * Build a client whose transport returns one canned 200 body per request,
     * consuming the bodies in order — the script machinery with every step at
     * 200, so several distinct keys can be stored through one client and the
     * store's eviction behaviour observed end-to-end.
     *
     * @param list<string> $bodies Raw response bodies, consumed in order.
     */
    private function clientReturningQueue(array $bodies): MetadataHttpClient
    {
        return $this->clientRunningScript(
            array_map(static fn (string $body): array => [200, $body], $bodies)
        );
    }

    /**
     * @return array<string, array{body: array<string, mixed>, status: int, expires_at: int, bytes: int}>
     */
    private function cacheOf(MetadataHttpClient $client): array
    {
        /** @var array<string, array{body: array<string, mixed>, status: int, expires_at: int, bytes: int}> $cache */
        $cache = (new ReflectionProperty(MetadataHttpClient::class, 'cache'))->getValue($client);

        return $cache;
    }

    private function cacheBytesOf(MetadataHttpClient $client): int
    {
        return (new ReflectionProperty(MetadataHttpClient::class, 'cacheBytes'))->getValue($client);
    }

    private function byteBudget(): int
    {
        /** @var mixed $budget */
        $budget = (new ReflectionClassConstant(MetadataHttpClient::class, 'CACHE_BYTE_BUDGET'))->getValue();
        if (!is_int($budget)) {
            $this->fail('CACHE_BYTE_BUDGET must stay an int constant for the budget pins');
        }

        return $budget;
    }

    private function cacheMax(): int
    {
        /** @var mixed $max */
        $max = (new ReflectionClassConstant(MetadataHttpClient::class, 'CACHE_MAX'))->getValue();
        if (!is_int($max)) {
            $this->fail('CACHE_MAX must stay an int constant for the LRU pins');
        }

        return $max;
    }

    /**
     * json_encode for test fixtures, typed through the analyser: a string on
     * success, a loud test failure otherwise — queue literals then stay a
     * clean list<string> without per-site casts.
     *
     * @param array<array-key, mixed> $payload
     */
    private function encodeJson(array $payload): string
    {
        $encoded = json_encode($payload);
        if (!is_string($encoded)) {
            $this->fail('fixture payload must encode to a JSON string');
        }

        return $encoded;
    }

    /**
     * @param array<string, array{body: array<string, mixed>, status: int, expires_at: int, bytes: int}> $cache
     */
    private function sumBytes(array $cache): int
    {
        return array_sum(array_column($cache, 'bytes'));
    }

    public function testStoredEntryTracksItsApproximateSerializedBytes(): void
    {
        $client = $this->clientReturningQueue([$this->encodeJson(['ok' => true])]);

        $this->assertSame(['ok' => true], $client->get('/search/movie', ['query' => 'bytes']));

        $cache = $this->cacheOf($client);
        $this->assertCount(1, $cache);
        $entry = $cache[(string) array_key_first($cache)];

        // The stored byte figure is the serialized size of the very body the
        // store kept, and the running total equals it exactly.
        $this->assertSame(strlen(serialize($entry['body'])), $entry['bytes']);
        $this->assertSame($entry['bytes'], $this->cacheBytesOf($client));
    }

    public function testByteBudgetEvictsIndependentlyOfTheEntryCount(): void
    {
        $budget = $this->byteBudget();
        $this->assertGreaterThanOrEqual(16 * 1024 * 1024, $budget);
        $this->assertLessThanOrEqual(32 * 1024 * 1024, $budget);

        $blob = str_repeat('a', 13 * 1024 * 1024);
        $body = $this->encodeJson(['blob' => $blob]);
        $oneBytes = strlen(serialize(['blob' => $blob]));
        $this->assertLessThanOrEqual($budget, $oneBytes, 'one provider-sized blob must fit the budget');
        $this->assertGreaterThan($budget, 2 * $oneBytes, 'two blobs must overrun the budget');

        $client = $this->clientReturningQueue([$body, $body]);

        $client->get('/search/movie', ['query' => 'b1']);
        $cache = $this->cacheOf($client);
        $this->assertCount(1, $cache);
        $firstKey = array_key_first($cache);
        $this->assertLessThanOrEqual($budget, $this->cacheBytesOf($client));

        // Second store overruns the byte budget while the count is nowhere
        // near CACHE_MAX — eviction must happen on bytes alone.
        $client->get('/search/movie', ['query' => 'b2']);

        $cache = $this->cacheOf($client);
        $this->assertArrayNotHasKey($firstKey, $cache);
        $this->assertCount(1, $cache);
        $bytes = $this->cacheBytesOf($client);
        $this->assertLessThanOrEqual($budget, $bytes);
        $this->assertSame($bytes, $this->sumBytes($cache));
    }

    public function testExpiredColdKeyIsPurgedByTheOverflowScan(): void
    {
        $budget = $this->byteBudget();
        $blob = str_repeat('a', 13 * 1024 * 1024);
        $bigBody = $this->encodeJson(['blob' => $blob]);

        $client = $this->clientReturningQueue([$bigBody, $this->encodeJson(['v' => 2]), $bigBody]);

        // x1: a large fresh entry (LRU-oldest). x2: a small entry that will be
        // expired in place — deliberately NOT the oldest, so its disappearance
        // can only come from the scan's TTL phase, not from LRU trimming.
        $client->get('/search/movie', ['query' => 'x1']);
        $client->get('/search/movie', ['query' => 'x2']);
        $cache = $this->cacheOf($client);
        $keys = array_keys($cache);
        $this->assertCount(2, $keys);
        [$x1Key, $x2Key] = $keys;

        $cache[$x2Key]['expires_at'] = 1;
        (new ReflectionProperty(MetadataHttpClient::class, 'cache'))->setValue($client, $cache);

        // Expired, cold (never re-looked-up), and still present: TTL expiry is
        // lazy, so nothing sweeps it eagerly.
        $this->assertArrayHasKey($x2Key, $this->cacheOf($client));

        // x3 trips the byte ceiling, and the eviction scan that walks the
        // store to make room collects the expired entry on the way.
        $client->get('/search/movie', ['query' => 'x3']);

        $cache = $this->cacheOf($client);
        $this->assertArrayNotHasKey(
            $x2Key,
            $cache,
            'expired entry must be purged opportunistically by the overflow scan'
        );
        $this->assertArrayNotHasKey($x1Key, $cache, 'byte overrun must still be trimmed oldest-first');
        $this->assertCount(1, $cache);
        $bytes = $this->cacheBytesOf($client);
        $this->assertLessThanOrEqual($budget, $bytes);
        $this->assertSame($bytes, $this->sumBytes($cache));
    }

    public function testCountOverflowTrimsOldestAndKeepsTheByteTotalInStep(): void
    {
        $max = $this->cacheMax();

        $bodies = [];
        for ($i = 0; $i <= $max; $i++) {
            $bodies[] = $this->encodeJson(['i' => $i]);
        }
        $client = $this->clientReturningQueue($bodies);

        for ($i = 0; $i < $max; $i++) {
            $client->get('/search/movie', ['query' => 'e' . $i]);
        }
        $cache = $this->cacheOf($client);
        $this->assertCount($max, $cache);
        $this->assertSame($this->sumBytes($cache), $this->cacheBytesOf($client));
        $oldestKey = array_key_first($cache);

        // One store past the count ceiling: the scan runs, nothing is expired,
        // so the trim is pure oldest-first LRU.
        $client->get('/search/movie', ['query' => 'e' . $max]);

        $cache = $this->cacheOf($client);
        $this->assertArrayNotHasKey($oldestKey, $cache);
        $this->assertCount($max, $cache);
        $this->assertSame($this->sumBytes($cache), $this->cacheBytesOf($client));
    }

    /**
     * Build a client whose transport records the exact URL and header map of
     * every request and answers with a canned empty 200 — the production
     * assembly path runs untouched, only the socket is observed.
     *
     * @param string $apiKey Credential under test.
     * @param string $authMode One of MetadataHttpClient::AUTH_*.
     * @param list<array{url: string, headers: array<string, string>}> $seen
     */
    private function observingClient(
        string $apiKey,
        string $authMode,
        array &$seen
    ): MetadataHttpClient {
        return new class ('https://api.themoviedb.org/3', $apiKey, 10, $authMode, $seen) extends MetadataHttpClient {
            /** @var list<array{url: string, headers: array<string, string>}> */
            private array $sink;

            /**
             * @param list<array{url: string, headers: array<string, string>}> $seen
             */
            public function __construct(
                string $baseUrl,
                string $apiKey,
                int $timeout,
                string $authMode,
                array &$seen
            ) {
                parent::__construct($baseUrl, $apiKey, $timeout, null, $authMode);
                $this->sink = &$seen;
            }

            #[\Override]
            protected function requestCurl(string $url, array $headers): ResponseInterface
            {
                // Read/copy/write-back, not a &-read alias: the property is
                // bound to the caller's array by the constructor reference,
                // so every write-back is observed on every call, matching
                // the array_shift style of the queue fake above, and keeping
                // the static analyser's read/write census honest.
                $sink = $this->sink;
                $sink[] = ['url' => $url, 'headers' => $headers];
                $this->sink = $sink;

                return new Response(200, [], '{"results":[]}');
            }
        };
    }

    // ------------------------------------------------------------------
    // S-metadata-05: default User-Agent identity and the bearer/query
    // credential decision (phlix-server-metadata-041 / -020).
    // ------------------------------------------------------------------

    public function testEveryRequestCarriesTheDefaultUserAgent(): void
    {
        $seen = [];
        $client = $this->observingClient(self::V3_KEY, MetadataHttpClient::AUTH_QUERY_PARAM, $seen);

        $client->getResult('/search/movie', ['query' => 'ua']);

        $this->assertCount(1, $seen);
        $this->assertArrayHasKey(
            'User-Agent',
            $seen[0]['headers'],
            'anonymous metadata egress was the defect this pin guards'
        );
        $this->assertSame(MetadataHttpClient::DEFAULT_USER_AGENT, $seen[0]['headers']['User-Agent']);
    }

    public function testCallerUserAgentOvertakesTheDefaultWithoutDuplication(): void
    {
        $seen = [];
        $client = $this->observingClient(self::V3_KEY, MetadataHttpClient::AUTH_QUERY_PARAM, $seen);

        $client->getResult('/search/movie', [], ['user-agent' => 'CustomUA/9.9']);

        $uaKeys = array_values(array_filter(
            array_keys($seen[0]['headers']),
            static fn (string|int $name): bool => strcasecmp((string) $name, 'User-Agent') === 0
        ));
        $this->assertCount(
            1,
            $uaKeys,
            'a lower-case caller header must not end up beside a second default UA line'
        );
        $this->assertSame('CustomUA/9.9', $seen[0]['headers'][$uaKeys[0]]);
    }

    public function testBearerTokenKeyRidesTheHeaderWithZeroCredentialInTheTarget(): void
    {
        $seen = [];
        $client = $this->observingClient(self::V4_JWT, MetadataHttpClient::AUTH_BEARER_IF_TOKEN, $seen);

        $client->getResult('/movie/27205', ['language' => 'en-US']);

        $this->assertStringNotContainsString(
            'api_key=',
            $seen[0]['url'],
            'a bearer-capable request target must carry no query credential at all'
        );
        $this->assertStringNotContainsString(
            'eyJ',
            $seen[0]['url'],
            'the token itself must stay out of the request target too'
        );
        $this->assertSame('Bearer ' . self::V4_JWT, $seen[0]['headers']['Authorization']);
    }

    public function testBearerRequestWithoutParamsCarriesNoStrayQuestionMark(): void
    {
        $seen = [];
        $client = $this->observingClient(self::V4_JWT, MetadataHttpClient::AUTH_BEARER_IF_TOKEN, $seen);

        $client->getResult('/movie/27205');

        $this->assertSame('https://api.themoviedb.org/3/movie/27205', $seen[0]['url']);
    }

    public function testBearerModeLegacyKeyKeepsTheQueryTransport(): void
    {
        $seen = [];
        $client = $this->observingClient(self::V3_KEY, MetadataHttpClient::AUTH_BEARER_IF_TOKEN, $seen);

        $client->getResult('/search/tv', ['query' => 'Fargo']);

        $this->assertStringContainsString('api_key=' . self::V3_KEY, $seen[0]['url']);
        $this->assertArrayNotHasKey(
            'Authorization',
            $seen[0]['headers'],
            'a v3 hex key in a Bearer header is rejected upstream — widening must never '
            . 'strip the transport that already worked for these keys'
        );
    }

    public function testDefaultModeJwtKeyStillUsesTheQueryTransport(): void
    {
        $seen = [];
        $client = $this->observingClient(self::V4_JWT, MetadataHttpClient::AUTH_QUERY_PARAM, $seen);

        $client->getResult('/search/movie', ['query' => 'legacy']);

        $this->assertStringContainsString('api_key=' . self::V4_JWT, $seen[0]['url']);
        $this->assertArrayNotHasKey(
            'Authorization',
            $seen[0]['headers'],
            'bearer transport is opt-in per construction site; every non-TMDB client '
            . 'keeps the pre-existing query-param posture unchanged'
        );
    }

    public function testEmptyKeyBearerModeKeepsTheLegacyEmptyParamShape(): void
    {
        $seen = [];
        $client = $this->observingClient('', MetadataHttpClient::AUTH_BEARER_IF_TOKEN, $seen);

        $client->getResult('/search/movie', ['query' => 'x']);

        $this->assertStringContainsString('api_key=', $seen[0]['url']);
        $this->assertArrayNotHasKey('Authorization', $seen[0]['headers']);
    }

    public function testUnknownAuthModeIsRejectedAtConstruction(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new MetadataHttpClient('https://api.themoviedb.org/3', 'k', 10, null, 'bearer_always');
    }

    public function testTmdbProviderSelfBuiltClientRunsInBearerMode(): void
    {
        $provider = new TmdbProvider(self::V3_KEY);

        $http = (new ReflectionProperty(TmdbProvider::class, 'http'))->getValue($provider);
        $this->assertInstanceOf(MetadataHttpClient::class, $http);

        $this->assertSame(
            MetadataHttpClient::AUTH_BEARER_IF_TOKEN,
            (new ReflectionProperty(MetadataHttpClient::class, 'authMode'))->getValue($http),
            'TMDB detail/search traffic authenticates via header for v4 tokens'
        );
        $this->assertSame(
            self::V3_KEY,
            (new ReflectionProperty(MetadataHttpClient::class, 'apiKey'))->getValue($http),
            'the constructor key must reach the client, not stay provider-only'
        );
    }

    /**
     * metadata-011: the group-wide response-size cap is pinned to the estate
     * precedent (phlix-shared TrashGuidesProvider MAX_RESPONSE_BYTES). A silent
     * widening here would re-open the unbounded-buffering finding, so the exact
     * byte count is asserted, not a range.
     */
    public function testResponseSizeCapMatchesTheEstatePrecedent(): void
    {
        $cap = (new ReflectionClassConstant(MetadataHttpClient::class, 'MAX_RESPONSE_BYTES'))->getValue();

        $this->assertSame(33_554_432, $cap);
    }

    /**
     * metadata-011: the cURL write seam accumulates only while the body fits.
     *
     * A chunk that would cross the cap is neither appended nor partially
     * appended — a truncated JSON body decoded as data is worse than a failed
     * fetch — and the return 0 is what makes cURL abort with WRITE_ERROR.
     */
    public function testWriteBoundedChunkAccumulatesUntilTheCapThenAborts(): void
    {
        $buffer = '';

        $this->assertSame(3, MetadataHttpClient::writeBoundedChunk('abc', $buffer, 5));
        $this->assertSame('abc', $buffer);

        $this->assertSame(0, MetadataHttpClient::writeBoundedChunk('def', $buffer, 5));
        $this->assertSame('abc', $buffer, 'the over-cap chunk must not be partially appended');

        $this->assertSame(2, MetadataHttpClient::writeBoundedChunk('de', $buffer, 5));
        $this->assertSame('abcde', $buffer, 'exactly reaching the cap is within bounds');
    }

    /**
     * metadata-011: an oversized body aborts as a transport-classified failure
     * before any status handling — even a retryable 503 gets exactly one
     * transport call, and the failure never masquerades as an HTTP answer.
     */
    public function testOversizedBodyAbortsAsTransportFailureBeforeStatusHandling(): void
    {
        $client = new class ('https://api.themoviedb.org/3', 'k', 10) extends MetadataHttpClient {
            /** @var int Transport calls actually made. */
            public int $attempts = 0;

            #[\Override]
            protected function requestCurl(string $url, array $headers): ResponseInterface
            {
                $this->attempts++;

                // 503 is retryable by status alone: if the size check did not
                // precede the retry arm, this seam would be consumed 6 times.
                return new Response(503, [], str_repeat('x', 65));
            }

            #[\Override]
            protected function maxResponseBytes(): int
            {
                return 64;
            }
        };

        $result = $client->getResult('/search/movie', ['query' => 'a']);

        $this->assertTrue($result->isFailure());
        $this->assertSame(MetadataFailureKind::Transport, $result->kind);
        $this->assertNull($result->httpStatus, 'a refused body is never reported as an HTTP status');
        $this->assertNull($result->body());
        $this->assertIsString($result->curlError);
        $this->assertStringContainsString('64-byte cap', $result->curlError);
        $this->assertSame(1, $client->attempts, 'cap abort must not enter the retry loop');
    }
    // ---------------------------------------------------------------
    // S-server-metadata-01 (findings phlix-server-metadata-001/007):
    // Retry-After reaches the loop as credited budget, and the total
    // wait is bounded by RETRY_WALL_BUDGET_MS. Scripted headers ride
    // the same getHeaderLine seam the real curl path now fills via
    // CURLOPT_HEADERFUNCTION in requestCurl().
    // ---------------------------------------------------------------

    private function wallBudgetMs(): int
    {
        /** @var mixed $budget */
        $budget = (new ReflectionClassConstant(MetadataHttpClient::class, 'RETRY_WALL_BUDGET_MS'))->getValue();
        if (!is_int($budget)) {
            $this->fail('RETRY_WALL_BUDGET_MS must stay an int constant for the budget pins');
        }

        return $budget;
    }

    /**
     * Scripted transport whose steps may carry response headers and whose
     * retry sleeps are recorded, not slept — the credited-budget companion of
     * RecordingRetryHttpClient in MetadataHttpClientRetryTest.
     *
     * The return type is deliberately left open: the pins read the anonymous
     * class's observation members (transportCalls, unconsumedSteps) and a
     * narrowed `MetadataHttpClient` annotation would hide them from static
     * analysis (RetryTest's named double exists for the same reason).
     *
     * @param list<array{0: int, 1: string, 2?: array<string, string>}> $script
     * @param list<float>                                               $sleeps Sink for waited delays.
     */
    private function headerScriptClient(array $script, array &$sleeps)
    {
        return new class ($script, $sleeps) extends MetadataHttpClient {
            /** @var list<array{0: int, 1: string, 2?: array<string, string>}> */
            private array $steps;

            /** @var list<float> */
            private array $sink;

            /** Transport calls actually made — the loop's attempt count, observed. */
            public int $transportCalls = 0;

            /**
             * @param list<array{0: int, 1: string, 2?: array<string, string>}> $steps
             * @param list<float>                                               $sleeps
             */
            public function __construct(array $steps, array &$sleeps)
            {
                parent::__construct('https://api.themoviedb.org/3', 'k', 10, null);
                $this->steps = $steps;
                $this->sink = &$sleeps;
            }

            #[\Override]
            protected function requestCurl(string $url, array $headers): ResponseInterface
            {
                $this->transportCalls++;
                $step = array_shift($this->steps);
                if ($step === null) {
                    throw new \LogicException('header script exhausted — the loop out-attempted its steps');
                }

                return new Response($step[0], $step[2] ?? [], $step[1]);
            }

            #[\Override]
            protected function sleepBeforeRetry(float $delayMs): void
            {
                $sink = $this->sink;
                $sink[] = $delayMs;
                $this->sink = $sink;
            }

            /** Script steps left unconsumed — pins "the loop stopped here". */
            public function unconsumedSteps(): int
            {
                return count($this->steps);
            }
        };
    }

    public function testWallBudgetIsPinnedAtThirtySeconds(): void
    {
        $this->assertSame(
            30_000,
            $this->wallBudgetMs(),
            'finding phlix-server-metadata-001: the total retry stall of one call is bounded at 30 s'
        );
    }

    public function testParseRetryAfterSecondsHandlesBothWireFormsAndRefusesNonsense(): void
    {
        $this->assertNull(MetadataHttpClient::parseRetryAfterSeconds(null), 'absent header = no instruction');
        $this->assertNull(MetadataHttpClient::parseRetryAfterSeconds(''), 'empty header = no instruction');
        $this->assertSame(2, MetadataHttpClient::parseRetryAfterSeconds('2'));
        $this->assertSame(0, MetadataHttpClient::parseRetryAfterSeconds('0'), 'a zero wait is still an instruction');
        $this->assertNull(MetadataHttpClient::parseRetryAfterSeconds('abc'));
        $this->assertNull(
            MetadataHttpClient::parseRetryAfterSeconds('-5'),
            'negative credit is nonsense: refused, never silently clamped into a backoff discount'
        );
        $this->assertNull(MetadataHttpClient::parseRetryAfterSeconds('+7'), 'a leading plus rides the same refusal');

        $future = gmdate('D, d M Y H:i:s', time() + 30) . ' GMT';
        $parsed = MetadataHttpClient::parseRetryAfterSeconds($future);
        $this->assertIsInt($parsed);
        $this->assertGreaterThanOrEqual(25, $parsed);
        $this->assertLessThanOrEqual(30, $parsed);

        $past = gmdate('D, d M Y H:i:s', time() - 120) . ' GMT';
        $this->assertSame(0, MetadataHttpClient::parseRetryAfterSeconds($past), 'a spent HTTP-date waits zero');
    }

    public function testRetryAfterIsCreditedAsTheFloorOfTheWait(): void
    {
        $sleeps = [];
        $client = $this->headerScriptClient(
            [[429, '{}', ['Retry-After' => '2']], [200, $this->encodeJson(['results' => ['recovered']])]],
            $sleeps
        );

        $result = $client->getResult('/search/movie', ['query' => 'credited']);

        $this->assertTrue($result->isSuccess());
        $this->assertCount(1, $sleeps, 'one retry means exactly one credited wait');
        $this->assertGreaterThanOrEqual(
            2_000.0,
            $sleeps[0],
            'the 2 s Retry-After must raise the waited delay to at least the provider instruction'
        );
    }

    public function testRetryAfterBeyondTheWallBudgetStopsBeforeAnyWait(): void
    {
        $sleeps = [];
        $client = $this->headerScriptClient(
            [[429, $this->encodeJson(['status_code' => 8, 'status_message' => 'throttled']), ['Retry-After' => '31']]],
            $sleeps
        );

        $result = $client->getResult('/search/movie', ['query' => 'day-off']);

        $this->assertSame(MetadataFailureKind::RateLimited, $result->kind);
        $this->assertSame([], $sleeps, 'the guard stops BEFORE the first wait: 31 s does not fit in 30 s');
        $this->assertSame(1, $client->transportCalls);
        $this->assertSame(31, $result->retryAfterSeconds, 'the refused instruction still surfaces on the failure');
        $this->assertSame(31, $result->logContext()['retry_after_seconds']);
    }

    public function testCreditedBackoffsCannotRunPastTheWallBudget(): void
    {
        $sleeps = [];
        $client = $this->headerScriptClient([
            [503, '{}'],
            [503, '{}'],
            [503, '{}'],
            [503, '{}'],
            [503, '{}'],
            [503, '{}'],
        ], $sleeps);

        $result = $client->getResult('/search/movie', ['query' => 'meltdown']);

        $this->assertSame(MetadataFailureKind::ServerError, $result->kind);
        $this->assertNotEmpty($sleeps, 'the loop does retry — the budget cuts the schedule, it does not skip it');
        $this->assertLessThanOrEqual(30_000.0, array_sum($sleeps));
        $this->assertSame(5, $client->transportCalls, 'the fifth response is the deterministic budget stop');
        $this->assertSame(1, $client->unconsumedSteps());
    }

    // ── S-server-metadata-01 r2 ───────────────────────────────────────────
    // The r1 pins drove the loop through a transport double that replaced
    // requestCurl wholesale, so the finding phlix-server-metadata-007 root
    // -cause leg — the captured header map reaching the Response instead of
    // the old empty [] — had nothing convicting it (round-1 MINOR-1). These
    // pins fold raw wire header lines through the production capture seam
    // itself, and then drive the REAL requestCurl against a throwaway
    // 127.0.0.1 fixture so the whole socket→map→Response→loop chain is on
    // the proof path. Re-instate `new Response($statusCode, [], $buffer)`
    // and the fixture test reddens on the surfaced value and the zero-sleep
    // pin both (no header → backoff schedule sleeps until the budget cuts
    // it at the fifth response).
    // ───────────────────────────────────────────────────────────────────────

    /**
     * absorbResponseHeaderLine() IS the requestCurl header callback body —
     * raw wire lines exactly as cURL hands them: a status line (no colon)
     * is skipped, name and value trim around the first separator only, the
     * terminator blank line folds to nothing, and every call must return
     * the full line length or the transfer aborts.
     */
    public function testAbsorbResponseHeaderLineFoldsRawWireLinesIntoTheCarryMap(): void
    {
        $carry = [];
        $lines = [
            "HTTP/1.1 429 Too Many Requests\r\n",
            "Retry-After: 31\r\n",
            "Content-Length : 47  \r\n",
            "X-No-Colon",
            "\r\n",
        ];

        foreach ($lines as $line) {
            $this->assertSame(
                strlen($line),
                MetadataHttpClient::absorbResponseHeaderLine($carry, $line),
                'the header callback must return the byte length cURL asked it to acknowledge'
            );
        }

        $this->assertSame(['Retry-After' => '31', 'Content-Length' => '47'], $carry);
        $this->assertSame(
            31,
            MetadataHttpClient::parseRetryAfterSeconds($carry['Retry-After']),
            'the capture seam and the parse seam chain: wire text in, credited seconds out'
        );
    }

    /**
     * Capture is a faithful clerk, not a judge: a nonsense wire value is
     * carried verbatim into the map, and refusing to wait on it is the
     * parser's decision — pinned here so the two seams cannot trade
     * responsibilities in a future edit.
     */
    public function testRefusedRetryAfterFormsPassThroughCaptureForTheParserToRefuse(): void
    {
        $carry = [];
        MetadataHttpClient::absorbResponseHeaderLine($carry, "Retry-After: -5\r\n");

        $this->assertSame('-5', $carry['Retry-After'], 'the wire text survives capture unaltered');
        $this->assertNull(
            MetadataHttpClient::parseRetryAfterSeconds($carry['Retry-After']),
            'a negative credit is nonsense the parser refuses — capture never invents a wait'
        );
    }

    /**
     * The MINOR-1 conviction pin: no requestCurl override — the production
     * curl path (header callback → map → Response ctor) runs against a live
     * socket answer of `429 + Retry-After: 31`.
     *
     * @return array{proc: mixed, pipes: array<int, mixed>, port: int, file: string, dir: string}
     */
    private function startThrottleFixture(): array
    {
        $dir = sys_get_temp_dir() . '/s-md01r2-' . getmypid() . '-' . uniqid('', true);
        if (!mkdir($dir, 0777, true)) {
            $this->fail('fixture scratch dir could not be created');
        }
        $file = $dir . '/throttle-server.php';

        $script = <<<'PHP'
<?php
$server = @stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, "listen failed: {$errstr}\n");
    exit(1);
}
$name = stream_socket_get_name($server, false);
$port = (int) substr((string) $name, (int) strrpos((string) $name, ':') + 1);
fwrite(STDOUT, $port . "\n");
fflush(STDOUT);
$body = '{"status_code":8,"status_message":"throttled on the wire"}';
$reply = "HTTP/1.1 429 Too Many Requests\r\n"
    . "Retry-After: 31\r\n"
    . "Content-Type: application/json\r\n"
    . 'Content-Length: ' . strlen($body) . "\r\n"
    . "Connection: close\r\n\r\n"
    . $body;
for ($served = 0; $served < 16; $served++) {
    $conn = @stream_socket_accept($server, 20);
    if ($conn === false) {
        break;
    }
    stream_set_timeout($conn, 5);
    $request = '';
    while (!feof($conn)) {
        $chunk = fread($conn, 4096);
        if ($chunk === false || $chunk === '') {
            break;
        }
        $request .= $chunk;
        if (str_contains($request, "\r\n\r\n")) {
            break;
        }
    }
    fwrite($conn, $reply);
    fclose($conn);
}
fclose($server);
PHP;

        if (file_put_contents($file, $script) === false) {
            @rmdir($dir);
            $this->fail('fixture script could not be written');
        }

        $pipes = [];
        $proc = proc_open([PHP_BINARY, '-f', $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
        if (!is_resource($proc)) {
            @unlink($file);
            @rmdir($dir);
            $this->fail('throttle fixture did not start');
        }

        stream_set_timeout($pipes[1], 10);
        $portLine = fgets($pipes[1]);
        if (!is_string($portLine) || !ctype_digit(trim($portLine))) {
            $this->stopThrottleFixture($proc, $pipes, $file, $dir);
            $this->fail('throttle fixture printed no port');
        }

        return ['proc' => $proc, 'pipes' => $pipes, 'port' => (int) trim($portLine), 'file' => $file, 'dir' => $dir];
    }

    /**
     * Minter owns the sweep: the child is terminated and every path this
     * test minted is removed (S439 zero-residue census).
     *
     * @param array<int, mixed> $pipes
     */
    private function stopThrottleFixture(mixed $proc, array $pipes, string $file, string $dir): void
    {
        foreach ($pipes as $pipe) {
            if (is_resource($pipe)) {
                fclose($pipe);
            }
        }

        if (is_resource($proc)) {
            if (proc_get_status($proc)['running']) {
                proc_terminate($proc);
            }
            proc_close($proc);
        }

        @unlink($file);
        @rmdir($dir);
    }

    public function testTheRealCurlTransportCarriesWireResponseHeadersIntoTheRetryLoop(): void
    {
        $server = $this->startThrottleFixture();

        try {
            // Only the SLEEPER is replaced — requestCurl runs for real.
            $client = new class ($server['port']) extends MetadataHttpClient {
                /** @var list<float> */
                public array $slept = [];

                public function __construct(int $port)
                {
                    parent::__construct('http://127.0.0.1:' . $port . '/3', 'k', 2, null);
                }

                #[\Override]
                protected function sleepBeforeRetry(float $delayMs): void
                {
                    $this->slept[] = $delayMs;
                }
            };

            $result = $client->getResult('/search/movie', ['query' => 'wire']);

            $this->assertSame(MetadataFailureKind::RateLimited, $result->kind);
            $this->assertSame(
                31,
                $result->retryAfterSeconds,
                'the instruction crossed a real socket through the production capture leg — '
                    . 'the old empty-header Response ctor would leave this null'
            );
            $this->assertSame(
                [],
                $client->slept,
                'the credited 31 s overruns the 30 s budget: the guard stops before any sleep. '
                    . 'Drop the capture leg and the loop sleeps its backoff schedule instead'
            );
            $this->assertSame(31, $result->logContext()['retry_after_seconds']);
        } finally {
            $this->stopThrottleFixture($server['proc'], $server['pipes'], $server['file'], $server['dir']);
        }
    }
}
