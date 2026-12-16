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
 * Pins the retry/backoff loop of {@see MetadataHttpClient::getResult()} to
 * observable behavior (phlix-server-metadata-008).
 *
 * The status seam this coverage replaces answered every transport call with
 * one canned Response, so the loop was unreachable to assertions: a 429 that
 * recovered on the next attempt, a provider that throttled every attempt, and
 * the backoff schedule between them all looked identical from the outside.
 * These tests drive the real production loop through two seams — a scripted
 * transport (one [status, body] step consumed per call) and a recording
 * sleeper substituted for {@see MetadataHttpClient::sleepBeforeRetry()} — and
 * pin: 429→200 and 5xx→200 recovery, exhaustion returning the LAST provider
 * error (RateLimited for 429, ServerError for 5xx), attempt count bounded by
 * RETRY_MAX_RETRIES+1, per-attempt backoff staying inside the documented
 * jittered band with the delay cap applied, non-retryable statuses never
 * reaching the sleeper, and the cache storing only the final 2xx body after
 * a multi-attempt flow. The recording sleeper is also what keeps the suite
 * honest about wall time: every backoff the loop takes is captured, not slept.
 * S-server-metadata-01 adds the wall-budget consequence: a fully-throttled
 * script now terminates at the 30 s credited budget (fifth response, four
 * sleeps — deterministic, because the attempt-4 band's FLOOR already crosses
 * what four minimum-sized earlier sleeps leave) instead of running the
 * count-capped schedule into its sixth call. The pins below name that stop.
 */
class MetadataHttpClientRetryTest extends TestCase
{
    #[\Override]
    protected function setUp(): void
    {
        LoggerFactory::init(__DIR__ . '/../../../../config/logger.php');
    }

    /**
     * Client whose transport consumes a per-attempt script and whose retry
     * sleeps are captured instead of waited out.
     *
     * @param list<array{0: int, 1: string}> $script One step consumed per transport call.
     * @param list<float>                    $sleeps Sink recording every backoff delay the loop slept.
     */
    private function retryClient(
        array $script,
        ?ProviderHealthTracker $health,
        array &$sleeps
    ): RecordingRetryHttpClient {
        return new RecordingRetryHttpClient(
            'https://api.themoviedb.org/3',
            'k',
            10,
            $health,
            $script,
            $sleeps
        );
    }

    private function maxRetries(): int
    {
        /** @var mixed $retries */
        $retries = (new ReflectionClassConstant(MetadataHttpClient::class, 'RETRY_MAX_RETRIES'))->getValue();
        if (!is_int($retries)) {
            $this->fail('RETRY_MAX_RETRIES must stay an int constant for the band pins');
        }

        return $retries;
    }

    private function baseDelayMs(): int
    {
        /** @var mixed $base */
        $base = (new ReflectionClassConstant(MetadataHttpClient::class, 'RETRY_BASE_DELAY_MS'))->getValue();
        if (!is_int($base)) {
            $this->fail('RETRY_BASE_DELAY_MS must stay an int constant for the band pins');
        }

        return $base;
    }

    private function maxDelayMs(): int
    {
        /** @var mixed $cap */
        $cap = (new ReflectionClassConstant(MetadataHttpClient::class, 'RETRY_MAX_DELAY_MS'))->getValue();
        if (!is_int($cap)) {
            $this->fail('RETRY_MAX_DELAY_MS must stay an int constant for the band pins');
        }

        return $cap;
    }

    /**
     * The documented band for attempt $attempt: delay is
     * min(BASE * 2^attempt, MAX) plus uniform jitter in [0, that delay].
     *
     * @return array{0: int, 1: int} [lower, upper] in ms, inclusive.
     */
    private function bandFor(int $attempt): array
    {
        $base = min($this->baseDelayMs() * (2 ** $attempt), $this->maxDelayMs());

        return [$base, 2 * $base];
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

    /**
     * json_encode for test fixtures, typed through the analyser: a string on
     * success, a loud test failure otherwise — script literals then stay a
     * clean list<array{0: int, 1: string}> without per-site casts.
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
     * @param int $which Attempt number for a distinguishable throttle body.
     */
    private function rateLimitBody(int $which): string
    {
        return $this->encodeJson([
            'status_code' => 8,
            'status_message' => 'Rate limit exceeded: attempt ' . $which,
        ]);
    }

    public function test429RecoversWhenTheNextAttemptSucceeds(): void
    {
        $health = new ProviderHealthTracker();
        $sleeps = [];
        $client = $this->retryClient(
            [[429, $this->rateLimitBody(1)], [200, $this->encodeJson(['results' => ['recovered']])]],
            $health,
            $sleeps
        );

        $result = $client->getResult('/search/movie', ['query' => 'recover']);

        $this->assertTrue($result->isSuccess());
        $this->assertSame(200, $result->httpStatus);
        $this->assertSame(['results' => ['recovered']], $result->body());
        $this->assertSame(2, $client->transportCalls, 'the 429 must be retried exactly once');
        $this->assertSame(0, $client->unconsumedSteps());

        $this->assertCount(1, $sleeps, 'one retry means exactly one backoff sleep');
        [$lower, $upper] = $this->bandFor(0);
        $this->assertGreaterThanOrEqual($lower, $sleeps[0]);
        $this->assertLessThanOrEqual($upper, $sleeps[0]);

        $snapshot = $health->snapshot();
        $this->assertSame(1, $snapshot['tmdb']['successes']);
        $this->assertSame(0, $snapshot['tmdb']['failures'] ?? 0);
        $this->assertTrue($snapshot['tmdb']['ever_succeeded']);
    }

    public function test503RecoversWhenTheNextAttemptSucceeds(): void
    {
        $health = new ProviderHealthTracker();
        $sleeps = [];
        $client = $this->retryClient(
            [[503, 'upstream unavailable'], [200, $this->encodeJson(['ok' => true])]],
            $health,
            $sleeps
        );

        $result = $client->getResult('/search/movie', ['query' => 'transient']);

        $this->assertTrue($result->isSuccess());
        $this->assertSame(2, $client->transportCalls, 'the 503 must be retried exactly once');
        $this->assertSame(0, $client->unconsumedSteps());
        $this->assertCount(1, $sleeps);
        $this->assertSame(1, $health->snapshot()['tmdb']['successes']);
    }

    public function testExhausted429ReturnsTheLastProviderError(): void
    {
        $health = new ProviderHealthTracker();
        $sleeps = [];
        $attempts = $this->maxRetries() + 1;

        $script = [];
        for ($i = 1; $i <= $attempts; $i++) {
            $script[] = [429, $this->rateLimitBody($i)];
        }
        $client = $this->retryClient($script, $health, $sleeps);

        $result = $client->getResult('/search/movie', ['query' => 'throttle-me']);

        // Bounded-loop consequence (S-server-metadata-01): the terminal
        // verdict arrives from the wall budget at the FIFTH response — the
        // sixth scripted step is never consumed. The visible provider error
        // is still the LAST response seen; every other pin below holds.
        $this->assertSame(MetadataFailureKind::RateLimited, $result->kind);
        $this->assertSame(429, $result->httpStatus);
        $this->assertNull($result->body(), 'a throttled error body must not be handed back as data');
        $this->assertSame(
            'Rate limit exceeded: attempt ' . $this->maxRetries(),
            $result->providerMessage,
            'the budget stop surfaces the LAST response seen as the provider error'
        );
        $this->assertSame(8, $result->providerStatusCode);

        $this->assertSame($this->maxRetries(), $client->transportCalls);
        $this->assertSame(1, $client->unconsumedSteps());
        $this->assertCount($this->maxRetries() - 1, $sleeps, 'four retries sleep; the guard stop does not');
        for ($a = 0; $a < $this->maxRetries() - 1; $a++) {
            [$lower, $upper] = $this->bandFor($a);
            $this->assertGreaterThanOrEqual($lower, $sleeps[$a]);
            $this->assertLessThanOrEqual($upper, $sleeps[$a]);
        }

        $this->assertSame([], $this->cacheOf($client), 'exhaustion must not cache anything');
        $snapshot = $health->snapshot();
        $this->assertSame(1, $snapshot['tmdb']['failures'], 'one exhaustion, not one failure per attempt');
        $this->assertFalse($snapshot['tmdb']['ever_succeeded']);
    }

    public function testExhausted500IsClassifiedAsServerError(): void
    {
        $health = new ProviderHealthTracker();
        $sleeps = [];
        $attempts = $this->maxRetries() + 1;

        $script = [];
        for ($i = 0; $i < $attempts; $i++) {
            $script[] = [500, $this->encodeJson(['error' => 'boom ' . $i])];
        }
        $client = $this->retryClient($script, $health, $sleeps);

        $result = $client->getResult('/search/movie', ['query' => 'meltdown']);

        $this->assertSame(MetadataFailureKind::ServerError, $result->kind);
        $this->assertSame(500, $result->httpStatus);
        $this->assertSame($this->maxRetries(), $client->transportCalls);
        $this->assertCount($this->maxRetries() - 1, $sleeps);
        $this->assertSame([], $this->cacheOf($client));
    }

    public function testAttemptsNeverExceedMaxRetriesPlusOne(): void
    {
        $sleeps = [];
        $attempts = $this->maxRetries() + 1;

        // The script holds exactly RETRY_MAX_RETRIES+1 steps: a loop that
        // attempted once more would hit the seam's LogicException, and a loop
        // that attempted fewer would leave a step unconsumed.
        $script = array_fill(0, $attempts, [429, $this->rateLimitBody(1)]);
        $client = $this->retryClient($script, null, $sleeps);

        $result = $client->getResult('/search/movie', ['query' => 'bound-me']);

        $this->assertTrue($result->isFailure());
        // The wall budget binds BEFORE the count cap now: five calls, four
        // sleeps, one step unconsumed. The cap itself still holds — the loop
        // stopped early, which is the assertion this test has always made.
        $this->assertSame($this->maxRetries(), $client->transportCalls);
        $this->assertSame(1, $client->unconsumedSteps());
        $this->assertCount($this->maxRetries() - 1, $sleeps);
    }

    public function testBackoffDelayStaysInsideTheJitteredBandPerAttempt(): void
    {
        $sleeps = [];
        $client = $this->retryClient([[200, $this->encodeJson(['results' => []])]], null, $sleeps);

        // Jitter is random, the band is a hard contract: every sample at each
        // attempt index must satisfy it, so the assertions bound ALL samples.
        for ($attempt = 0; $attempt <= $this->maxRetries() + 1; $attempt++) {
            [$lower, $upper] = $this->bandFor($attempt);
            for ($sample = 0; $sample < 50; $sample++) {
                $delay = $client->backoffDelayMs($attempt);
                $this->assertGreaterThanOrEqual((float) $lower, $delay);
                $this->assertLessThanOrEqual((float) $upper, $delay);
            }
        }
    }

    public function testBackoffDelayIsCappedByMaxDelayMs(): void
    {
        $sleeps = [];
        $client = $this->retryClient([[200, $this->encodeJson(['results' => []])]], null, $sleeps);

        // Well past where BASE * 2^attempt overtakes the cap: the delay floor
        // must sit AT the cap and the jittered ceiling at 2x it, proving the
        // min() bound bites rather than the exponential growing unbounded.
        [$lower, $upper] = $this->bandFor(20);
        $this->assertSame($this->maxDelayMs(), $lower);
        $this->assertSame(2 * $this->maxDelayMs(), $upper);
        for ($sample = 0; $sample < 50; $sample++) {
            $delay = $client->backoffDelayMs(20);
            $this->assertGreaterThanOrEqual((float) $lower, $delay);
            $this->assertLessThanOrEqual((float) $upper, $delay);
        }
    }

    public function testNonRetryableStatusNeverReachesTheSleeper(): void
    {
        $sleeps = [];
        // 403 is deliberately adjacent to the retryable set: classification
        // knows it (Auth), the retry loop must never sleep on it.
        $client = $this->retryClient(
            [[403, $this->encodeJson(['status_code' => 3, 'status_message' => 'unavailable'])], [200, '{}']],
            null,
            $sleeps
        );

        $result = $client->getResult('/search/movie', ['query' => 'forbidden']);

        $this->assertSame(MetadataFailureKind::Auth, $result->kind);
        $this->assertSame(1, $client->transportCalls, 'a non-retryable status must end the flow at once');
        $this->assertSame(1, $client->unconsumedSteps(), 'the second step must never be consumed');
        $this->assertCount(0, $sleeps);
    }

    public function testCacheStoresOnlyTheFinalTwoHundredAfterRetries(): void
    {
        $health = new ProviderHealthTracker();
        $sleeps = [];
        $client = $this->retryClient(
            [
                [500, $this->encodeJson(['error' => 'transient'])],
                [429, $this->rateLimitBody(2)],
                [200, $this->encodeJson(['results' => ['final']])],
            ],
            $health,
            $sleeps
        );

        $result = $client->getResult('/search/movie', ['query' => 'settle']);

        $this->assertTrue($result->isSuccess());
        $this->assertSame(3, $client->transportCalls);
        $this->assertCount(2, $sleeps);

        $cache = $this->cacheOf($client);
        $this->assertCount(1, $cache, 'only the final 2xx may be remembered');
        $entry = $cache[(string) array_key_first($cache)];
        $this->assertSame(200, $entry['status']);
        $this->assertSame(['results' => ['final']], $entry['body']);

        // Second call with the same key is served by the cache: the transport
        // script is already exhausted, so any re-entry would scream, and the
        // health tracker sees a second success without a second request.
        $again = $client->getResult('/search/movie', ['query' => 'settle']);
        $this->assertTrue($again->isSuccess());
        $this->assertSame(['results' => ['final']], $again->body());
        $this->assertSame(3, $client->transportCalls);
        $this->assertSame(2, $health->snapshot()['tmdb']['successes']);
    }
}

/**
 * Transport-scripted MetadataHttpClient with a recording sleeper (co-located
 * test double — the repo's MultipleClasses idiom for tests/).
 *
 * A named class rather than an anonymous subclass because the pins read its
 * observation members (`transportCalls`, `unconsumedSteps`, `backoffDelayMs`)
 * through a concrete type; static analysis must see them, not only PHPUnit at
 * runtime.
 */
final class RecordingRetryHttpClient extends MetadataHttpClient
{
    /** @var list<array{0: int, 1: string}> */
    private array $steps;

    /** @var list<float> */
    private array $sink;

    /** Transport calls actually made — the loop's attempt count, observed. */
    public int $transportCalls = 0;

    /**
     * @param list<array{0: int, 1: string}> $steps
     * @param list<float>                    $sink
     */
    public function __construct(
        string $baseUrl,
        string $apiKey,
        int $timeout,
        ?ProviderHealthTracker $health,
        array $steps,
        array &$sink
    ) {
        parent::__construct($baseUrl, $apiKey, $timeout, $health);
        $this->steps = $steps;
        $this->sink = &$sink;
    }

    #[\Override]
    protected function requestCurl(string $url, array $headers): ResponseInterface
    {
        $this->transportCalls++;
        $step = array_shift($this->steps);
        if ($step === null) {
            throw new \LogicException(
                'retry script exhausted — the loop out-attempted its script steps'
            );
        }

        return new Response($step[0], [], $step[1]);
    }

    #[\Override]
    protected function sleepBeforeRetry(float $delayMs): void
    {
        // Read/copy/write-back, not a &-read alias: the property itself is
        // bound to the caller's array by the constructor reference, so each
        // write-back is observed on every call while the analyser's
        // read/write census stays honest.
        $sink = $this->sink;
        $sink[] = $delayMs;
        $this->sink = $sink;
    }

    /** Direct probe of the documented backoff schedule, without a loop. */
    public function backoffDelayMs(int $attempt): float
    {
        return $this->computeBackoffDelayMs($attempt);
    }

    /** Script steps left unconsumed — pins "the loop stopped here". */
    public function unconsumedSteps(): int
    {
        return count($this->steps);
    }
}
