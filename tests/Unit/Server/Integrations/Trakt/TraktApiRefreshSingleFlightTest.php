<?php

/**
 * Phlix media server component: Trakt.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Integrations\Trakt;

use Phlix\Server\Integrations\Trakt\HttpClientInterface;
use Phlix\Server\Integrations\Trakt\TraktApi;
use Phlix\Server\Integrations\Trakt\TraktApiException;
use Phlix\Server\Integrations\Trakt\TraktRateLimitException;
use Phlix\Tests\Support\Coroutine\RunsInCoroutine;
use PHPUnit\Framework\TestCase;

/**
 * M-SERVER-37 — the single-flight refresh registry is bounded and self-cleaning.
 *
 * `refreshAfterAuthFailure()` kept a method-local static map keyed by
 * md5(refreshToken) and only ever removed entries on FAILURE paths: every
 * SUCCESS left the plaintext token result in the store for the lifetime of the
 * resident worker. Trakt rotates refresh tokens per grant, so a completed key
 * is never revisited — permanent growth plus plaintext credential retention
 * (the estate's resident-worker static-poison class). A secondary defect: the
 * Phase-1 pending spin had no ceiling, so a holder cancelled between claim and
 * completion (skipping the Throwable cleanup) poisoned its key forever.
 *
 * The cure follows the `AuthManager::$rateLimitStore` shape (TTL-on-read +
 * hard cap + evict-oldest) with a short grace window so the single-flight
 * dedupe itself keeps working: completed results serve late waiters only for
 * `REFRESH_RESULT_GRACE_SECONDS`, the store is capped at
 * `REFRESH_CACHE_MAX_ENTRIES` entries, waits are capped at
 * `REFRESH_WAIT_MAX_ATTEMPTS` attempts, and a `pending` marker older than
 * `REFRESH_PENDING_STALE_SECONDS` is taken over instead of spun on forever.
 *
 * Finding phlix-server-metadata-022 (this wave): every `at` stamp — code
 * writes and test plants alike — lives in the MONOTONIC `hrtime(true)`
 * nanosecond domain. Wall-clock seconds can step (NTP correction, DST),
 * which either froze a dead pending marker fresh forever (negative age,
 * never stale, key poisoned) or expired live flights early (duplicate
 * rotating-token POSTs); an age clock that steps cannot move either outcome.
 * The two clock-step/stamp-domain tests added here are the discriminating
 * legs: both are red on the old `time()`-second arithmetic and green on the
 * monotonic one, alongside the converted plant sites.
 *
 * Seam law: the registry moved from a method-local static to a private static
 * property (reflection precedent: HttpClientCoroutineForkTest in this
 * directory). Tests that PLANT entries require the seam — they are red on the
 * unbounded method-local shape. Tests that only observe dedupe/count behavior
 * (the two final ones) run green before AND after: they pin the single-flight
 * invariant the cure must not regress.
 *
 * @phpstan-type RegistryEntry array{pending:bool,at:int,result:?array<string,mixed>}
 * @phpstan-type RegistryMap array<string,RegistryEntry>
 */
final class TraktApiRefreshSingleFlightTest extends TestCase
{
    use RunsInCoroutine;

    // Stamp domain for planted entries (finding phlix-server-metadata-022):
    // `at` is a monotonic hrtime(true) nanosecond reading, never wall seconds.
    private const NANOSECONDS_PER_SECOND = 1_000_000_000;

    /**
     * Precondition for the monotonic-domain tests: the host clock must have
     * advanced far past the nanosecond magnitude of a wall-clock seconds
     * value (~1.8e9) so a planted wall-shaped stamp cannot masquerade as a
     * recent monotonic reading. hrtime(true) counts nanoseconds since boot;
     * every environment running this suite (dev box, CI runner after
     * checkout+composer) has long passed the floor. A red here would mean a
     * sub-minute-old boot, not a product bug.
     */
    private function assertHostMeetsMonotonicTestFloor(): void
    {
        $this->assertGreaterThan(
            60 * self::NANOSECONDS_PER_SECOND,
            hrtime(true),
            'monotonic-domain tests need >60s host uptime so wall-clock seconds cannot masquerade as nanoseconds'
        );
    }

    private function api(HttpClientInterface $http): TraktApi
    {
        return new TraktApi($http, 'client-id', 'client-secret');
    }

    private function constant(string $name): mixed
    {
        return (new \ReflectionClass(TraktApi::class))->getConstant($name);
    }

    /** @return RegistryMap */
    private function registry(): array
    {
        $prop = new \ReflectionProperty(TraktApi::class, 'inFlightRefresh');

        /** @var RegistryMap $store */
        $store = $prop->getValue();

        return $store;
    }

    /** @param RegistryMap $store */
    private function setRegistry(array $store): void
    {
        $prop = new \ReflectionProperty(TraktApi::class, 'inFlightRefresh');
        $prop->setValue(null, $store);
    }

    /** Best-effort reset; tolerant of the seam not existing yet (red-run phase). */
    private function resetRegistryIfSeamExists(): void
    {
        if ((new \ReflectionClass(TraktApi::class))->hasProperty('inFlightRefresh')) {
            $this->setRegistry([]);
        }
    }

    #[\Override]
    protected function setUp(): void
    {
        $this->resetRegistryIfSeamExists();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->resetRegistryIfSeamExists();
    }

    #[\Override]
    public static function tearDownAfterClass(): void
    {
        // The flock phase of the method under test mints the production
        // fixed-path temp lock (sys_get_temp_dir()/phlix_trakt_refresh.lock).
        // S439 zero-residue census: every phlix_* entry this suite creates
        // must be torn down by this suite — this class is its minter.
        $lock = sys_get_temp_dir() . '/phlix_trakt_refresh.lock';
        if (is_file($lock)) {
            unlink($lock);
        }
    }

    /**
     * RED on the old shape: entries that ended up as bare token arrays for
     * never-reused rotated keys had no lifetime at all. A completed result
     * older than the grace window must be shed at the next call entry — never
     * served, never lingered — because it is a plaintext credential.
     */
    public function testExpiredSuccessEntryIsPrunedNeverServed(): void
    {
        $grace = $this->constant('REFRESH_RESULT_GRACE_SECONDS');
        $this->assertIsInt($grace, 'the cure must expose REFRESH_RESULT_GRACE_SECONDS');

        $staleKey = md5('stale-rotated-token');
        $this->setRegistry([
            $staleKey => [
                'pending' => false,
                // Monotonic domain (finding-022): grace + 1s BEFORE now on the
                // hrtime clock, matching the stamp domain the code now uses.
                'at' => hrtime(true) - ($grace + 1) * self::NANOSECONDS_PER_SECOND,
                'result' => ['access_token' => 'LEAKED', 'refresh_token' => 'LEAKED', 'expires_in' => 1],
            ],
        ]);

        $http = new RefreshCountingHttpClient();
        $result = $this->api($http)->refreshAfterAuthFailure('fresh-rotated-token');

        $this->assertSame(1, $http->postCount);
        $this->assertNotSame('LEAKED', $result['access_token'], 'an expired stored result must never be served');
        $this->assertArrayNotHasKey(
            $staleKey,
            $this->registry(),
            'expired success entries hold plaintext tokens and must be pruned at call entry'
        );
    }

    /**
     * RED on the old shape: the method-local static had no bound whatsoever.
     * A full registry must evict its oldest entry to admit the completing
     * refresh (AuthManager::boundFallbackStore idiom), keeping the store at
     * its hard cap no matter how many distinct rotated tokens flow through.
     */
    public function testRegistryIsHardCappedEvictingOldest(): void
    {
        $cap = $this->constant('REFRESH_CACHE_MAX_ENTRIES');
        $this->assertIsInt($cap, 'the cure must expose REFRESH_CACHE_MAX_ENTRIES');

        $store = [];
        $now = hrtime(true);
        for ($i = 0; $i < $cap; $i++) {
            $store['seed_' . $i] = [
                'pending' => false,
                'at' => $now,
                'result' => ['access_token' => "a$i", 'refresh_token' => "r$i", 'expires_in' => 1],
            ];
        }
        $this->setRegistry($store);

        $http = new RefreshCountingHttpClient();
        $this->api($http)->refreshAfterAuthFailure('over-cap-token');

        $after = $this->registry();
        $this->assertArrayHasKey(md5('over-cap-token'), $after, 'the completing refresh must be registered');
        $this->assertCount($cap, $after, 'the registry must never exceed its hard cap');
        $this->assertArrayNotHasKey('seed_0', $after, 'the oldest entry must be the eviction victim');
    }

    /**
     * RED on the old shape (rider R-SERVER-06): eviction was age-ordered
     * ACROSS entry kinds, so a live pending marker older than every finished
     * result died first and its coalescing token could POST twice. Pending-
     * sparing eviction takes the oldest RESULT entry instead.
     */
    public function testEvictionSparesPendingEntriesWhenResultsAreAvailable(): void
    {
        $cap = $this->constant('REFRESH_CACHE_MAX_ENTRIES');
        $this->assertIsInt($cap);

        $now = hrtime(true);
        $liveAge = 2 * self::NANOSECONDS_PER_SECOND;
        $store = ['live-pending' => ['pending' => true, 'at' => $now - $liveAge, 'result' => null]];
        for ($i = 0; $i < $cap - 1; $i++) {
            $store['seed_' . $i] = [
                'pending' => false,
                'at' => $i === 0 ? $now - 1 * self::NANOSECONDS_PER_SECOND : $now,
                'result' => ['access_token' => "a$i", 'refresh_token' => "r$i", 'expires_in' => 1],
            ];
        }
        $this->setRegistry($store);

        $http = new RefreshCountingHttpClient();
        $this->api($http)->refreshAfterAuthFailure('spare-cap-token');

        $after = $this->registry();
        $this->assertArrayHasKey(md5('spare-cap-token'), $after, 'the completing refresh must be registered');
        $this->assertCount($cap, $after, 'the registry must never exceed its hard cap');
        $this->assertArrayHasKey('live-pending', $after, 'a live pending marker must be spared while results exist');
        $this->assertArrayNotHasKey('seed_0', $after, 'the oldest finished result must be the eviction victim');
    }

    /**
     * The cap law survives the sparing: when every resident entry is a live
     * pending marker, the oldest one still yields its slot (pathological
     * 256-distinct-rotations flood; flock Phase 2 serializes the real POSTs).
     */
    public function testEvictionFallsBackToOldestPendingWhenAllPending(): void
    {
        $cap = $this->constant('REFRESH_CACHE_MAX_ENTRIES');
        $this->assertIsInt($cap);

        $now = hrtime(true);
        $store = [];
        for ($i = 0; $i < $cap; $i++) {
            $store['pend_' . $i] = [
                'pending' => true,
                'at' => $i === 0 ? $now - 3 * self::NANOSECONDS_PER_SECOND : $now - 1 * self::NANOSECONDS_PER_SECOND,
                'result' => null,
            ];
        }
        $this->setRegistry($store);

        $http = new RefreshCountingHttpClient();
        $this->api($http)->refreshAfterAuthFailure('all-pending-token');

        $after = $this->registry();
        $this->assertArrayHasKey(md5('all-pending-token'), $after, 'the completing refresh must be registered');
        $this->assertCount($cap, $after, 'all-pending fallback must still honor the hard cap');
        $this->assertArrayNotHasKey('pend_0', $after, 'the oldest pending marker must fall back as the victim');
    }

    /**
     * RED on the old shape: the pending spin loop had no attempt ceiling
     * (unlike the flock loop right beside it). A live-but-slow holder must
     * have waiters terminate with a loud error after the bounded wait,
     * without ever adding a second POST and without clearing the holder's
     * marker.
     */
    public function testPendingWaitIsBoundedNotInfinite(): void
    {
        $maxAttempts = $this->constant('REFRESH_WAIT_MAX_ATTEMPTS');
        $this->assertIsInt($maxAttempts, 'the cure must expose REFRESH_WAIT_MAX_ATTEMPTS');
        $this->assertGreaterThan(0, $maxAttempts);

        $token = 'contended-token';
        $this->setRegistry([
            md5($token) => ['pending' => true, 'at' => hrtime(true), 'result' => null],
        ]);

        $http = new RefreshCountingHttpClient();
        $started = microtime(true);
        try {
            $this->api($http)->refreshAfterAuthFailure($token);
            $this->fail('a bounded wait must surface a TraktApiException when the ceiling lapses');
        } catch (TraktApiException $e) {
            $this->assertMatchesRegularExpression('/wait|timed out|timeout/i', $e->getMessage());
        }

        $this->assertSame(0, $http->postCount, 'a waiter must never POST behind a live flight');
        $this->assertGreaterThanOrEqual(
            0.5,
            microtime(true) - $started,
            'the waiter must actually attempt the bounded spin (400x5ms), not skip it'
        );
        $this->assertArrayHasKey(
            md5($token),
            $this->registry(),
            'a waiter must not clear the live holder marker it timed out behind'
        );

        // The throw semantics matter as much as the ceiling: a second waiter
        // timing out behind a still-live (not stale) marker must fail loudly,
        // never hijack the flight with a second rotating-token POST.
        $takeoverHttp = new RefreshCountingHttpClient();
        try {
            $this->api($takeoverHttp)->refreshAfterAuthFailure($token);
            $this->fail('a timing-out waiter must not silently take over a live flight');
        } catch (TraktApiException) {
        }
        $this->assertSame(
            0,
            $takeoverHttp->postCount,
            'the second waiter must throw, never POST behind the live marker'
        );
    }

    /**
     * RED on the old shape: a 'pending' marker orphaned by an abnormally
     * cancelled holder poisoned its key forever (spin without ceiling, entry
     * never cleaned). Past the stale ceiling a later call must take over and
     * complete the refresh promptly instead of inheriting the poison.
     */
    public function testStalePendingMarkerIsTakenOver(): void
    {
        $staleCeiling = $this->constant('REFRESH_PENDING_STALE_SECONDS');
        $this->assertIsInt($staleCeiling, 'the cure must expose REFRESH_PENDING_STALE_SECONDS');

        $token = 'orphaned-token';
        $orphanStamp = hrtime(true) - ($staleCeiling + 5) * self::NANOSECONDS_PER_SECOND;
        $this->setRegistry([
            md5($token) => ['pending' => true, 'at' => $orphanStamp, 'result' => null],
        ]);

        $http = new RefreshCountingHttpClient();
        $started = microtime(true);
        $result = $this->api($http)->refreshAfterAuthFailure($token);

        $this->assertSame(1, $http->postCount, 'the takeover must complete the refresh itself');
        $this->assertLessThan(1.0, microtime(true) - $started, 'takeover must not spin behind a dead marker');
        $this->assertSame('access-1', $result['access_token']);
    }

    /**
     * Finding phlix-server-metadata-022 — clock-step simulation. A pending
     * marker stamped just before a backward wall-clock step (NTP correction,
     * DST fall-back) sits at a time() value AHEAD of every later time()
     * reading: the old second-domain arithmetic computed a negative age, so
     * the entry looked fresher than fresh, never aged into the stale ceiling,
     * and the key stayed poisoned — every waiter spun its bounded wait and
     * threw without takeover. The plant below reproduces exactly that
     * arithmetic condition. On the monotonic clock a wall step moves nothing:
     * the dead holder ages normally and the takeover proceeds as for any
     * other stale marker. (A wall-seconds-magnitude number read as
     * nanoseconds is a boot-era stamp — hence the uptime floor assertion.)
     */
    public function testBackwardWallClockStepCannotPoisonAPendingMarker(): void
    {
        $this->assertHostMeetsMonotonicTestFloor();

        $token = 'clockstep-backward-token';
        $this->setRegistry([
            md5($token) => ['pending' => true, 'at' => time() + 3600, 'result' => null],
        ]);

        $http = new RefreshCountingHttpClient();
        $started = microtime(true);
        $result = $this->api($http)->refreshAfterAuthFailure($token);

        $this->assertSame(1, $http->postCount, 'a stepped-back wall clock must not freeze a dead marker forever');
        $this->assertLessThan(1.0, microtime(true) - $started, 'takeover must be immediate, not a bounded spin');
        $this->assertSame('access-1', $result['access_token']);
    }

    /**
     * Finding phlix-server-metadata-022 — stamp-domain bracket. A completed
     * entry written by the code under test must carry an hrtime(true)
     * nanosecond stamp: monotonic readings sampled immediately before and
     * after the flight bracket the stored 'at'. On the old wall-clock shape
     * the stamp was time() seconds — numerically tens of times smaller than
     * any hrtime sample past the uptime floor — so the lower bound fails red.
     */
    public function testRegistryStampsLiveInTheMonotonicDomain(): void
    {
        $this->assertHostMeetsMonotonicTestFloor();

        $token = 'stamp-domain-token';
        $before = hrtime(true);
        $this->api(new RefreshCountingHttpClient())->refreshAfterAuthFailure($token);
        $after = hrtime(true);

        $entry = $this->registry()[md5($token)];
        $this->assertIsArray($entry);
        $this->assertGreaterThanOrEqual(
            $before,
            (int) $entry['at'],
            'a monotonic stamp cannot precede the flight that wrote it'
        );
        $this->assertLessThanOrEqual(
            $after,
            (int) $entry['at'],
            'a monotonic stamp cannot postdate the flight that wrote it'
        );
    }

    /**
     * RED on the old shape via the seam: failed flights must leave NO marker
     * behind so a later caller retries cleanly instead of waiting on a ghost.
     */
    public function testFailurePathLeavesNoPendingMarker(): void
    {
        $token = 'failure-then-inspection';
        try {
            $this->api(new RefreshCountingHttpClient(asError: true))->refreshAfterAuthFailure($token);
            $this->fail('expected TraktApiException from the OAuth error response');
        } catch (TraktApiException $e) {
            $this->assertSame('token rejected', $e->getMessage());
        }

        $this->assertArrayNotHasKey(
            md5($token),
            $this->registry(),
            'failed flights must leave no pending marker behind'
        );
    }

    // ------------------------------------------------------------------
    // Invariant pins — green before AND after the cure. The single-flight
    // dedupe (and its flock() cross-process sibling) must keep preventing
    // concurrent 401 storms from POSTing rotating tokens over each other.
    // ------------------------------------------------------------------

    public function testLateWaiterWithinGraceReusesResultWithoutSecondPost(): void
    {
        $http = new RefreshCountingHttpClient();
        $api = $this->api($http);
        $token = 'burst-token';

        $first = $api->refreshAfterAuthFailure($token);
        $second = $api->refreshAfterAuthFailure($token);

        $this->assertSame(
            1,
            $http->postCount,
            'the second caller within the grace window must be served from the completed flight'
        );
        $this->assertSame($first, $second);
    }

    public function testConcurrentCoroutinesPostExactlyOnce(): void
    {
        // The holder yields inside the POST; the waiter must find the pending
        // marker and wait for the shared result, never POST alongside it.
        $slowHttp = new RefreshCountingHttpClient(holdMicroseconds: 80_000);
        $api = new TraktApi($slowHttp, 'client-id', 'client-secret');
        $token = 'coroutine-burst';

        $collected = $this->runInCoroutine(static function () use ($api, $token): array {
            /** @var array<string, array<string, mixed>> $results */
            $results = [];
            $wait = new \Swoole\Coroutine\WaitGroup();
            $wait->add(2);
            \Swoole\Coroutine::create(static function () use ($api, $token, $wait, &$results): void {
                $results['holder'] = $api->refreshAfterAuthFailure($token);
                $wait->done();
            });
            \Swoole\Coroutine::create(static function () use ($api, $token, $wait, &$results): void {
                $results['waiter'] = $api->refreshAfterAuthFailure($token);
                $wait->done();
            });
            $wait->wait();

            return $results;
        });

        $this->assertSame(1, $slowHttp->postCount, 'a concurrent burst must POST exactly once (single-flight)');
        $this->assertSame($collected['holder'], $collected['waiter'], 'the waiter must receive the holder result');
        $this->assertSame('shared-access', $collected['waiter']['access_token']);
    }
    /**
     * S-server-metadata-01 (finding phlix-server-metadata-007): when Trakt
     * answers 429 with a Retry-After larger than the computed backoff, the
     * rate-limit catch arms must wait the provider's number, not their own.
     * The pinned 42 s cannot come from the schedule at any jitter draw at
     * attempt 0 (band [1 s, 2 s]), so a credited sleep of >= 42 s proves the
     * header was read — and it is credited, not slept: the seam records.
     */
    public function testWatchedHistoryCreditsTheProvidersRetryAfterInstruction(): void
    {
        $http = new RetryAfterRateLimitHttpClient();
        $api = new RecordingRetrySleepTraktApi($http, 'client-id', 'client-secret');

        $result = $api->getWatchedHistory('tester');

        $this->assertSame(['items' => [], 'pageCount' => 0], $result);
        $this->assertCount(1, $api->sleptSeconds, 'the 429 must produce exactly one credited sleep');
        $this->assertGreaterThanOrEqual(
            42.0,
            $api->sleptSeconds[0],
            'Retry-After 42 is credited as the floor of the wait'
        );
    }

    public function testPlaybackProgressCreditsTheProvidersRetryAfterInstruction(): void
    {
        $http = new RetryAfterRateLimitHttpClient();
        $api = new RecordingRetrySleepTraktApi($http, 'client-id', 'client-secret');

        $result = $api->getPlaybackProgress();

        $this->assertSame([['id' => 1]], $result);
        $this->assertCount(1, $api->sleptSeconds);
        $this->assertGreaterThanOrEqual(42.0, $api->sleptSeconds[0]);
    }

    public function testZeroRetryAfterFallsBackToTheComputedBackoffBand(): void
    {
        $http = new RetryAfterRateLimitHttpClient(0);
        $api = new RecordingRetrySleepTraktApi($http, 'client-id', 'client-secret');

        $api->getPlaybackProgress();

        $this->assertCount(1, $api->sleptSeconds);
        $this->assertGreaterThanOrEqual(
            1.0,
            $api->sleptSeconds[0],
            'with no instruction the attempt-0 band [1 s, 2 s] still applies'
        );
        $this->assertLessThanOrEqual(2.0, $api->sleptSeconds[0]);
    }
}

/**
 * Transport double for the credited-Retry-After pins: the first call per
 * method throws TraktRateLimitException carrying the pinned retryAfter; the
 * second answers with the minimal success shape (get -> a one-row playback
 * list, getWithHeaders -> an empty watched page). In-file fixture per the
 * tests/ phpcs ruleset, same as the double below.
 */
final class RetryAfterRateLimitHttpClient implements HttpClientInterface
{
    private int $calls = 0;

    public function __construct(private readonly int $retryAfter = 42)
    {
    }

    /**
     * @param array<mixed> $params
     * @param array<mixed> $headers
     * @return array<mixed>
     * @psalm-suppress LessSpecificImplementedReturnType -- scripted/return shapes vary per leg; interface fidelity checked by behavior
     */
    #[\Override]
    public function get(string $url, array $params = [], array $headers = []): array
    {
        if (++$this->calls === 1) {
            throw new TraktRateLimitException('slow down', $this->retryAfter);
        }

        return [['id' => 1]];
    }

    /**
     * @param array<mixed> $params
     * @param array<mixed> $headers
     * @return array<mixed>
     * @psalm-suppress LessSpecificImplementedReturnType -- scripted/return shapes vary per leg; interface fidelity checked by behavior
     */
    #[\Override]
    public function getWithHeaders(string $url, array $params = [], array $headers = []): array
    {
        if (++$this->calls === 1) {
            throw new TraktRateLimitException('slow down', $this->retryAfter);
        }

        return ['body' => [], 'headers' => []];
    }

    #[\Override]
    public function post(string $url, array $data = [], array $headers = []): array
    {
        return [];
    }
}

/**
 * TraktApi double that captures the rate-limit backoff sleeps instead of
 * waiting them out — the protected seam mirrors the sleepBeforeRetry law in
 * MetadataHttpClient (S-server-metadata-01).
 */
class RecordingRetrySleepTraktApi extends TraktApi
{
    /** @var list<float> */
    public array $sleptSeconds = [];

    #[\Override]
    protected function coroutineAwareSleep(float $seconds): void
    {
        $this->sleptSeconds[] = $seconds;
    }
}

/**
 * Test-double transport for the refresh flight: counts POSTs, optionally
 * yields inside one (coroutine stampede drills) or answers with Trakt's
 * invalid_grant error body (failure-path drills). In-file fixture per the
 * tests/ phpcs ruleset (PSR1.Classes.ClassDeclaration.MultipleClasses
 * exclusion) — the estate's established shape for small doubles.
 */
final class RefreshCountingHttpClient implements HttpClientInterface
{
    public int $postCount = 0;

    public function __construct(
        private readonly int $holdMicroseconds = 0,
        private readonly bool $asError = false,
    ) {
    }

    #[\Override]
    public function get(string $url, array $params = [], array $headers = []): array
    {
        return [];
    }

    #[\Override]
    public function getWithHeaders(string $url, array $params = [], array $headers = []): array
    {
        return ['body' => [], 'headers' => []];
    }

    #[\Override]
    public function post(string $url, array $data = [], array $headers = []): array
    {
        ++$this->postCount;

        if ($this->asError) {
            return ['error' => 'invalid_grant', 'error_description' => 'token rejected'];
        }

        if ($this->holdMicroseconds > 0) {
            usleep($this->holdMicroseconds);

            return [
                'access_token' => 'shared-access',
                'refresh_token' => 'shared-rotated',
                'expires_in' => 1,
            ];
        }

        return [
            'access_token' => 'access-' . $this->postCount,
            'refresh_token' => 'rotated-' . $this->postCount,
            'expires_in' => 7_776_000,
        ];
    }
}
