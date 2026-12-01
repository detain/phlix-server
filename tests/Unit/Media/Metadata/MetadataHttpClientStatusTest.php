<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Metadata;

use PHPUnit\Framework\TestCase;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Media\Metadata\MetadataFailureKind;
use Phlix\Media\Metadata\MetadataHttpClient;
use Phlix\Media\Metadata\ProviderHealthTracker;
use Psr\Http\Message\ResponseInterface;
use ReflectionClassConstant;
use ReflectionProperty;
use Workerman\Http\Response;

/**
 * Exercises the real {@see MetadataHttpClient::getResult()} status handling.
 *
 * Only the transport is replaced, so the status classification, caching, and
 * health-tracking wiring under test is the production code path — this is the
 * exact layer where an HTTP 401 body was being returned as if it were data.
 * The lower half of the file drives the same production store/eviction path
 * for the cache's dual ceilings (entry count and serialized bytes) and its
 * opportunistic expiry purge.
 */
class MetadataHttpClientStatusTest extends TestCase
{
    protected function setUp(): void
    {
        LoggerFactory::init(__DIR__ . '/../../../../config/logger.php');
    }

    /**
     * Build a client whose transport returns a canned status + body.
     *
     * @param int    $status HTTP status to return.
     * @param string $body   Raw response body.
     */
    private function clientReturning(
        int $status,
        string $body,
        ?ProviderHealthTracker $health = null
    ): MetadataHttpClient {
        return new class ('https://api.themoviedb.org/3', 'k', 10, $health, $status, $body) extends MetadataHttpClient {
            public function __construct(
                string $baseUrl,
                string $apiKey,
                int $timeout,
                ?ProviderHealthTracker $health,
                private readonly int $cannedStatus,
                private readonly string $cannedBody,
            ) {
                parent::__construct($baseUrl, $apiKey, $timeout, $health);
            }

            protected function requestCurl(string $url, array $headers): ResponseInterface
            {
                return new Response($this->cannedStatus, [], $this->cannedBody);
            }
        };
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
        $client = $this->clientReturning(401, json_encode(['status_code' => 7]), $health);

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
        $this->assertSame('example.invalid', (new MetadataHttpClient('https://example.invalid/v1', 'k'))->providerLabel());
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
     * popping a queue — so several distinct keys can be stored through one
     * client and the store's eviction behaviour observed end-to-end.
     *
     * @param list<string> $bodies Raw response bodies, consumed in order.
     */
    private function clientReturningQueue(array $bodies): MetadataHttpClient
    {
        return new class ('https://api.themoviedb.org/3', 'k', 10, $bodies) extends MetadataHttpClient {
            /** @var list<string> */
            private array $bodies;

            /**
             * @param list<string> $bodies
             */
            public function __construct(string $baseUrl, string $apiKey, int $timeout, array $bodies)
            {
                parent::__construct($baseUrl, $apiKey, $timeout);
                $this->bodies = $bodies;
            }

            protected function requestCurl(string $url, array $headers): ResponseInterface
            {
                $body = array_shift($this->bodies);
                if ($body === null) {
                    throw new \LogicException(
                        'canned body queue exhausted — more transport calls than bodies provided'
                    );
                }

                return new Response(200, [], $body);
            }
        };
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
        return (new ReflectionClassConstant(MetadataHttpClient::class, 'CACHE_BYTE_BUDGET'))->getValue();
    }

    private function cacheMax(): int
    {
        return (new ReflectionClassConstant(MetadataHttpClient::class, 'CACHE_MAX'))->getValue();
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
        $client = $this->clientReturningQueue([json_encode(['ok' => true])]);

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
        $body = json_encode(['blob' => $blob]);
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
        $bigBody = json_encode(['blob' => $blob]);

        $client = $this->clientReturningQueue([$bigBody, json_encode(['v' => 2]), $bigBody]);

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
            $bodies[] = json_encode(['i' => $i]);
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
}
