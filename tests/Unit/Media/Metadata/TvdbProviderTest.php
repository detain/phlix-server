<?php

/**
 * Phlix media server component: Metadata tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Metadata;

use Closure;
use LogicException;
use PHPUnit\Framework\TestCase;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Media\Metadata\MetadataHttpClient;
use Phlix\Media\Metadata\ProviderHealthTracker;
use Phlix\Media\Metadata\TvdbProvider;
use Psr\Http\Message\ResponseInterface;
use Workerman\Http\Response;

/**
 * Hermetic pins for the TVDB v4 token ceremony (S-server-metadata-14).
 *
 * The pre-migration suite dialed api.thetvdb.com for real and asserted that
 * json_encode() of a result was a string — it could not fail a broken
 * provider and could not observe the auth contract at all. This suite drives
 * the production path end-to-end: the real {@see MetadataHttpClient} runs
 * its bearer/credential decision, caching, failure classification, and
 * ProviderHealthTracker wiring untouched; only the two sockets are faked —
 * the POST /login transport (constructor seam) and the data transport
 * (requestCurl override, the substitution idiom established by
 * {@see MetadataHttpClientStatusTest}). Scripted steps are consumed one per
 * transport call and running out fails loudly, which also convicts any
 * accidental extra request.
 *
 * The output-key contract (legacy field names consumers and FieldMappers
 * read) is pinned alongside the wire-side migration, including tolerance of
 * both the v3 and v4 name dialects on the envelope.
 */
class TvdbProviderTest extends TestCase
{
    /** Header segment every JWT starts with here (base64url of {"alg":"HS256"}). */
    private const JWT_HEADER = 'eyJhbGciOiJIUzI1NiIsInR5cCI6IkpXVCJ9';

    private const SERVER_KEY = 'tvdb-server-api-key';

    /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
    private array $logs = [];

    #[\Override]
    protected function setUp(): void
    {
        // The real client under the provider self-builds its MEDIA-channel
        // logger; same init idiom as MetadataHttpClientStatusTest.
        LoggerFactory::init(__DIR__ . '/../../../../config/logger.php');
        $this->logs = [];
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * A structurally valid JWT carrying an `exp` claim (signature is decorative —
     * the client keys on shape, the provider on the parsed expiry).
     */
    private static function makeJwt(int $expiresAt): string
    {
        $payload = str_replace(['+', '/', '='], ['-', '_', ''], base64_encode(json_encode(['exp' => $expiresAt])));

        return self::JWT_HEADER . '.' . $payload . '.cGhseC1zaWduYXR1cmU';
    }

    /**
     * A logger that records every call so level, message, and context are assertable.
     */
    private function capturingLogger(): StructuredLogger
    {
        $logger = $this->createMock(StructuredLogger::class);

        foreach (['debug', 'info', 'notice', 'warning', 'error'] as $level) {
            $logger->method($level)->willReturnCallback(
                function (string $message, array $context = []) use ($level): void {
                    $this->logs[] = ['level' => $level, 'message' => $message, 'context' => $context];
                }
            );
        }

        // ProviderOutcomeLog emits through the generic log() seam (level-first);
        // capture it too or the vocabulary lines would fall through the mock.
        $logger->method('log')->willReturnCallback(
            function (mixed $level, string $message, array $context = []): void {
                $this->logs[] = [
                    'level' => is_string($level) ? $level : strtolower((string) $level),
                    'message' => $message,
                    'context' => $context,
                ];
            }
        );

        return $logger;
    }

    /**
     * Login transport fake: serves the scripted steps one per call (exhaustion
     * convicts extra ceremonies).
     *
     * @param list<array<string, mixed>> $steps
     */
    private function loginTransport(array $steps): Closure
    {
        $queue = $steps;

        return static function (string $payload, int $timeout) use (&$queue): array {
            $step = array_shift($queue);

            if ($step === null) {
                throw new LogicException('login transport exhausted — more /login calls than scripted');
            }

            return $step + ['payload' => $payload];
        };
    }

    /**
     * Always-succeeding login transport minting a fresh far-expiry token per
     * ceremony, counting its calls by reference.
     *
     * @param-out int $calls
     */
    private function everSucceedingLogin(?int &$calls = null): Closure
    {
        $calls = 0;

        return function (string $payload, int $timeout) use (&$calls): array {
            $calls++;

            return [
                'status' => 200,
                'body' => ['data' => ['token' => self::makeJwt(time() + 3600)]],
                'payload' => $payload,
            ];
        };
    }

    /**
     * Build a provider over the REAL http client whose data transport answers
     * the scripted [status, rawBody] steps and records the exact assembled URL
     * and header map of every request (so credential placement is observable).
     *
     * @param list<array{0: int, 1: string}> $steps
     * @param-out list<array{url: string, headers: array<string, string>}> $seen
     */
    private function providerWithScript(
        array $steps,
        ?Closure $login = null,
        ?ProviderHealthTracker $health = null,
        ?array &$seen = null
    ): TvdbProvider {
        $seen = [];
        $queue = $steps;

        $client = new class ($queue, $seen, $health) extends MetadataHttpClient {
            /** @var list<array{0: int, 1: string}> */
            private array $steps;

            /** @var list<array{url: string, headers: array<string, string>}> */
            private array $sink;

            /**
             * @param list<array{0: int, 1: string}> $steps
             * @param list<array{url: string, headers: array<string, string>}> $seen
             */
            public function __construct(array &$steps, array &$seen, ?ProviderHealthTracker $health)
            {
                parent::__construct(TvdbProvider::BASE_URL, '', 10, $health, MetadataHttpClient::AUTH_BEARER_IF_TOKEN);
                $this->steps = &$steps;
                $this->sink = &$seen;
            }

            #[\Override]
            protected function requestCurl(string $url, array $headers): ResponseInterface
            {
                $sink = $this->sink;
                $sink[] = ['url' => $url, 'headers' => $headers];
                $this->sink = $sink;

                $step = array_shift($this->steps);

                if ($step === null) {
                    throw new LogicException(
                        'canned response script exhausted — more transport calls than script steps'
                    );
                }

                return new Response($step[0], [], $step[1]);
            }
        };

        return new TvdbProvider(
            self::SERVER_KEY,
            'eng',
            $this->capturingLogger(),
            $client,
            $login ?? $this->everSucceedingLogin()
        );
    }

    /** @param list<string> $levels */
    private function hasLogAt(array $levels, string $needle): bool
    {
        foreach ($this->logs as $entry) {
            if (in_array($entry['level'], $levels, true) && str_contains($entry['message'], $needle)) {
                return true;
            }
        }

        return false;
    }

    // ------------------------------------------------------------------
    // Login ceremony → bearer adoption (acceptance: login→JWT cached + headers)
    // ------------------------------------------------------------------

    public function testLoginCeremonyExchangesServerKeyForBearerJwt(): void
    {
        $token = self::makeJwt(time() + 3600);
        $loginCalls = 0;
        $login = $this->loginTransport([['status' => 200, 'body' => ['data' => ['token' => $token]]]]);
        $spy = static function (string $payload, int $timeout) use ($login, &$loginCalls): array {
            $loginCalls++;

            return $login($payload, $timeout);
        };

        $provider = $this->providerWithScript(
            [[200, '{"data":[{"id":81189,"name":"Breaking Bad"}]}']],
            $spy,
            seen: $seen
        );

        $results = $provider->search('Breaking Bad');

        self::assertCount(1, $results, 'v4 search result maps to the legacy contract');
        self::assertSame(1, $loginCalls, 'the ceremony ran exactly once before the first data call');
        self::assertCount(1, $seen, 'exactly one data transport call');

        $url = $seen[0]['url'];
        $headers = $seen[0]['headers'];

        self::assertStringContainsString('api.plex.tv/v4/search/query', $url);
        self::assertStringNotContainsString(
            'api_key',
            $url,
            'credentials never ride the query string (v3 posture retired)'
        );
        self::assertStringNotContainsString('token=', $url);
        self::assertSame('Bearer ' . $token, $headers['Authorization'] ?? null);
        self::assertSame(self::SERVER_KEY, $headers['x-api-key'] ?? null, 'acceptance: X-Api-Key header present');
    }

    public function testCeremonyPayloadCarriesTheServerKey(): void
    {
        $payload = null;
        $login = function (string $sent, int $timeout) use (&$payload): array {
            $payload = $sent;

            return ['status' => 200, 'body' => ['data' => ['token' => self::makeJwt(time() + 3600)]]];
        };

        $provider = $this->providerWithScript([[200, '{"data":[]}']], $login);
        $provider->search('Anything');

        self::assertIsString($payload);
        self::assertSame(['apiKey' => self::SERVER_KEY], json_decode($payload, true));
    }

    public function testTokenIsCachedAcrossLookups(): void
    {
        $provider = $this->providerWithScript(
            [[200, '{"data":[{"id":1,"name":"A"}]}'], [200, '{"data":[{"id":2,"name":"B"}]}']],
            $this->everSucceedingLogin($loginCalls)
        );

        self::assertCount(1, $provider->search('A'));
        self::assertCount(1, $provider->search('B'));

        self::assertSame(1, $loginCalls, 'the cached JWT serves both lookups — no second ceremony');
    }

    public function testTokenExpiringInsideTheMarginIsRefreshedBeforeUse(): void
    {
        // First token expires in 60s, inside the 120s refresh margin: the very
        // next lookup must re-authenticate BEFORE using it (acceptance wording).
        $login = $this->loginTransport([
            ['status' => 200, 'body' => ['data' => ['token' => self::makeJwt(time() + 60)]]],
            ['status' => 200, 'body' => ['data' => ['token' => self::makeJwt(time() + 3600)]]],
        ]);
        $loginCalls = 0;
        $spy = static function (string $payload, int $timeout) use ($login, &$loginCalls): array {
            $loginCalls++;

            return $login($payload, $timeout);
        };

        $provider = $this->providerWithScript(
            [[200, '{"data":[{"id":1,"name":"A"}]}'], [200, '{"data":[{"id":2,"name":"B"}]}']],
            $spy
        );

        $provider->search('A');
        $provider->search('B');

        self::assertSame(2, $loginCalls, 'a token inside the refresh margin triggers a fresh ceremony first');
    }

    public function testUnparseableExpiryFallsBackToConservativeTtl(): void
    {
        // MetadataHttpClientStatusTest's V4_JWT shape: three segments, valid
        // base64url, no exp claim.
        $expless = self::JWT_HEADER . '.eyJzdWIiOiJwaGxpeCJ9.dGVzdC1zaWduYXR1cmU';
        $login = $this->loginTransport([
            ['status' => 200, 'body' => ['data' => ['token' => $expless]]],
            ['status' => 200, 'body' => ['data' => ['token' => $expless]]],
        ]);
        $loginCalls = 0;
        $spy = static function (string $payload, int $timeout) use ($login, &$loginCalls): array {
            $loginCalls++;

            return $login($payload, $timeout);
        };

        $provider = $this->providerWithScript(
            [[200, '{"data":[{"id":1,"name":"A"}]}'], [200, '{"data":[{"id":2,"name":"B"}]}']],
            $spy
        );

        $provider->search('A');
        $provider->search('B');

        self::assertSame(1, $loginCalls, 'a token without exp keeps the 30-minute fallback lifetime');
    }

    // ------------------------------------------------------------------
    // First 401 → warning-grade signal + re-auth (acceptance)
    // ------------------------------------------------------------------

    public function testFirst401SurfacesWarningGradeSignalAndReauthenticates(): void
    {
        $provider = $this->providerWithScript(
            [[401, '{"error":"Token Expired"}'], [200, '{"data":[{"id":1,"name":"A"}]}']],
            $this->everSucceedingLogin($loginCalls)
        );

        self::assertSame([], $provider->search('A'), 'the rejected call fails soft to the empty shape');

        self::assertTrue(
            $this->hasLogAt(['warning'], 'bearer token rejected'),
            'acceptance: the first 401 surfaces a warning-grade line naming the ceremony reaction'
        );
        self::assertTrue(
            $this->hasLogAt(['error'], 'search FAILED (not a miss)'),
            'the standard outcome vocabulary still records the auth failure at error grade'
        );

        self::assertCount(1, $provider->search('B'));
        self::assertSame(2, $loginCalls, 'invalidation forces a fresh ceremony on the next lookup');
    }

    public function testNonAuthFailureDoesNotInvalidateTheToken(): void
    {
        // 400 (not 429): the shared client transparently RETRIES rate limits,
        // which would consume the scripted steps twice; 400 is a non-retryable
        // ClientError — warning-grade, and by contract not a token problem.
        $provider = $this->providerWithScript(
            [[400, '{"error":"Bad Request"}'], [200, '{"data":[{"id":2,"name":"B"}]}']],
            $this->everSucceedingLogin($loginCalls)
        );

        self::assertSame([], $provider->search('A'));
        self::assertCount(1, $provider->search('B'));

        self::assertSame(1, $loginCalls, 'a client-side rejection keeps the cached token');
        self::assertFalse($this->hasLogAt(['warning'], 'bearer token rejected'));
        self::assertTrue($this->hasLogAt(['warning'], 'search FAILED (not a miss)'), '400 logs warning-grade');
    }

    // ------------------------------------------------------------------
    // Fail-soft + health counting (acceptance: empty AND counts)
    // ------------------------------------------------------------------

    public function testLoginRejectionFailsSoftAndCountsAgainstProviderHealth(): void
    {
        $health = new ProviderHealthTracker($this->capturingLogger());

        $provider = $this->providerWithScript(
            [],
            $this->loginTransport([['status' => 401, 'body' => ['error' => 'Invalid username or token']]]),
            $health
        );

        self::assertSame([], $provider->search('Breaking Bad'), 'a dead key fails soft, never throws');
        self::assertFalse($health->isHealthy('tvdb'));
        self::assertSame(1, $health->snapshot()['tvdb']['consecutive_failures'] ?? null, 'the failure is counted');
        self::assertTrue($this->hasLogAt(['error'], 'login FAILED (not a miss)'));
    }

    public function testLoginTransportFailureCountsAsTransportAndThrottlesRetry(): void
    {
        $health = new ProviderHealthTracker($this->capturingLogger());

        $provider = $this->providerWithScript(
            [],
            $this->loginTransport([['status' => null, 'body' => null, 'errno' => 7, 'error' => 'Failed to connect']]),
            $health
        );

        self::assertSame([], $provider->search('A'));
        self::assertFalse($health->isHealthy('tvdb'));
        self::assertSame(1, $health->snapshot()['tvdb']['consecutive_failures'] ?? null);

        // Same provider, same minute: the backoff must hold — a second
        // ceremony would exhaust the one-step login script and throw.
        self::assertSame([], $provider->search('A'), 'the throttled lookup fails soft without a second ceremony');
    }

    public function testLoginWithoutTokenBodyCountsAsInvalidBody(): void
    {
        $health = new ProviderHealthTracker($this->capturingLogger());

        $provider = $this->providerWithScript(
            [],
            $this->loginTransport([['status' => 200, 'body' => ['data' => []]]]),
            $health
        );

        self::assertSame([], $provider->search('A'));
        self::assertFalse($health->isHealthy('tvdb'));
        self::assertTrue($this->hasLogAt(['warning'], 'login FAILED (not a miss)'), 'invalid_body logs warning-grade');
    }

    // ------------------------------------------------------------------
    // Envelope → legacy output contract (both wire dialects)
    // ------------------------------------------------------------------

    public function testSearchMapsV4DialectToLegacyKeys(): void
    {
        $body = (string) json_encode(['data' => [[
            'id' => 81189,
            'name' => 'Breaking Bad',
            'overview' => 'A teacher turned kingpin.',
            'image' => 'poster.jpg',
            'banner' => 'banner.jpg',
            'firstAired' => '2008-01-20',
            'network' => 'AMC',
            'status' => 'ended',
            'siteRating' => 9.4,
        ]]]);

        $provider = $this->providerWithScript([[200, $body]]);
        $results = $provider->search('Breaking Bad');

        self::assertSame([[
            'id' => '81189',
            'title' => 'Breaking Bad',
            'original_title' => 'Breaking Bad',
            'overview' => 'A teacher turned kingpin.',
            'poster_path' => 'poster.jpg',
            'banner_path' => 'banner.jpg',
            'first_aired' => '2008-01-20',
            'network' => 'AMC',
            'status' => 'ended',
            'rating' => 9.4,
        ]], $results);
    }

    public function testSearchStillMapsLegacyV3Dialect(): void
    {
        $body = (string) json_encode(['data' => [[
            'id' => 81189,
            'seriesName' => 'Breaking Bad',
            'poster' => 'old.jpg',
        ]]]);

        $provider = $this->providerWithScript([[200, $body]]);
        $results = $provider->search('Breaking Bad');

        self::assertSame('Breaking Bad', $results[0]['title']);
        self::assertSame('old.jpg', $results[0]['poster_path']);
    }

    public function testObjectShapedV4FieldsUnwrapThroughPick(): void
    {
        // v4 sometimes serves name as a {"name":...,"status":"verified"} object.
        $body = (string) json_encode(['data' => [[
            'id' => 1,
            'name' => ['name' => 'The Wire', 'status' => 'verified'],
            'status' => 'ended',
        ]]]);

        $provider = $this->providerWithScript([[200, $body]]);
        $results = $provider->search('The Wire');

        self::assertSame('The Wire', $results[0]['title']);
    }

    public function testSuccessfulEmptyEnvelopeStaysADebugMiss(): void
    {
        $provider = $this->providerWithScript([[200, '{}']]);

        self::assertSame([], $provider->search('Nothing Here'));
        self::assertTrue($this->hasLogAt(['debug'], 'search miss'), 'historic miss vocabulary preserved');
        self::assertFalse($this->hasLogAt(['warning', 'error'], 'FAILED'), 'a genuine empty is not a failure');
    }

    // ------------------------------------------------------------------
    // Composition paths
    // ------------------------------------------------------------------

    public function testGetDetailsComposesSeriesPeopleAndEpisodesAll(): void
    {
        $steps = [
            [200, (string) json_encode(['data' => [
                'id' => 81189,
                'name' => 'Breaking Bad',
                'overview' => 'Chemistry.',
                'firstAired' => '2008-01-20',
                'network' => 'AMC',
                'status' => 'ended',
                'siteRating' => 9.4,
                'runtime' => 47,
                'imdbId' => 'tt0903747',
                'genres' => ['Drama', ['name' => 'Crime'], 'Drama'],
            ]])],
            [200, (string) json_encode(['data' => [[
                'id' => 1,
                'name' => 'Bryan Cranston',
                'role' => 'Walter White',
                'image' => 'cranston.jpg',
                'sortOrder' => 1,
            ]]])],
            [200, (string) json_encode(['data' => [
                ['id' => 10, 'name' => 'Pilot', 'seasonNumber' => 1, 'number' => 1, 'airDate' => '2008-01-20'],
                ['id' => 11, 'name' => 'Cat in the Bag', 'seasonNumber' => 1, 'number' => 2],
                ['id' => 12, 'name' => '7x7', 'seasonNumber' => 7, 'number' => 7],
            ]])],
        ];

        $provider = $this->providerWithScript($steps, seen: $seen);
        $details = $provider->getDetails('81189');

        self::assertSame('Breaking Bad', $details['name']);
        self::assertSame('2008', $details['year']);
        self::assertSame(['Drama', 'Crime'], $details['genre']);
        self::assertSame('tt0903747', $details['imdb_id']);
        self::assertSame('81189', $details['tvdb_id']);
        self::assertSame(3, $details['episode_count']);
        self::assertSame(2, $details['season_count']);
        self::assertSame('Walter White', $details['actors'][0]['role']);
        self::assertSame('Pilot', $details['episodes'][0]['name']);

        self::assertSame(
            ['/v4/series/81189', '/v4/series/81189/people', '/v4/series/81189/episodes/all'],
            array_map(
                static fn (array $r): string => (string) parse_url($r['url'], PHP_URL_PATH),
                $seen
            ),
            'v3 /actors and paged /episodes endpoints are retired in favor of people + episodes/all'
        );
    }

    public function testActorsRoleFallsBackToRolesListEntries(): void
    {
        $steps = [
            [200, '{"data":{"id":1,"name":"X"}}'],
            [200, (string) json_encode(['data' => [[
                'name' => 'Aaron Paul',
                'roles' => [['character' => 'Jesse Pinkman']],
            ]]])],
            [200, '{"data":[]}'],
        ];

        $provider = $this->providerWithScript($steps);
        $details = $provider->getDetails('1');

        self::assertSame('Jesse Pinkman', $details['actors'][0]['role']);
    }

    public function testGetSeasonEpisodesFiltersToTheRequestedSeason(): void
    {
        $body = (string) json_encode(['data' => [
            ['id' => 1, 'name' => 'S1E1', 'seasonNumber' => 1, 'number' => 1],
            ['id' => 2, 'name' => 'S2E1', 'seasonNumber' => 2, 'number' => 1],
            ['id' => 3, 'name' => 'S2E2', 'seasonNumber' => 2, 'number' => 2, 'image' => 's2e2.jpg'],
        ]]);

        $provider = $this->providerWithScript([[200, $body]]);
        $season2 = $provider->getSeasonEpisodes('1', 2);

        self::assertCount(2, $season2);
        self::assertSame('S2E1', $season2[0]['name']);
        self::assertSame('s2e2.jpg', $season2[1]['thumbnail']);
    }

    public function testGetEpisodeMatchesExactNumberAndMissesCleanly(): void
    {
        $fixture = '{"data":[{"id":5,"name":"Hullabaloo","seasonNumber":7,"number":7,"airDate":"2013-08-11"}]}';

        $provider = $this->providerWithScript([[200, $fixture]]);
        $episode = $provider->getEpisode('1', 7, 7);
        self::assertSame('Hullabaloo', $episode['name']);
        self::assertSame(7, $episode['season_number']);

        $provider2 = $this->providerWithScript([[200, $fixture]]);
        self::assertSame(
            [],
            $provider2->getEpisode('1', 7, 8),
            'an out-of-sequence lookup is an empty shape, not an error'
        );
    }

    public function testGetImagesBuildsFourBucketsAndFailsSoftPerBucket(): void
    {
        $poster = (string) json_encode(['data' => [[
            'image' => 'p.jpg',
            'resolution' => '1000x1500',
            'ratingsInfo' => ['average' => 9.1],
        ]]]);
        $banner = (string) json_encode(['data' => [['fileName' => 'b.jpg']]]);

        // posters ok, banners ok, season_posters 400, season_thumbs ok — the
        // failing bucket degrades to empty; its keyType may be deprecated.
        $provider = $this->providerWithScript([
            [200, $poster],
            [200, $banner],
            [400, '{"error":"Bad Request"}'],
            [200, '{"data":[]}'],
        ]);

        $images = $provider->getImages('81189');

        self::assertSame('p.jpg', $images['posters'][0]['url']);
        self::assertSame('poster', $images['posters'][0]['type']);
        self::assertSame(9.1, $images['posters'][0]['rating']);
        self::assertSame('b.jpg', $images['banners'][0]['url']);
        self::assertSame([], $images['season_posters']);
        self::assertSame([], $images['season_thumbs']);
        self::assertTrue($this->hasLogAt(['warning'], 'getImages.season_posters FAILED (not a miss)'));
    }

    // ------------------------------------------------------------------
    // Wire identity + unchanged surface
    // ------------------------------------------------------------------

    public function testLanguageFlagIsTranslatedToV4Bcp47InUrl(): void
    {
        $provider = $this->providerWithScript([[200, '{"data":[]}']], seen: $seen);
        $provider->search('Breaking Bad');

        self::assertTrue(
            str_contains($seen[0]['url'], 'language=en'),
            "the historic 'eng' default is served to v4 as 'en'"
        );
    }

    public function testGetProvidersAndSourceNameAreUnchanged(): void
    {
        $provider = new TvdbProvider('k', 'eng', $this->capturingLogger());

        self::assertSame(['tvdb', 'thetvdb'], $provider->getProviders());
        self::assertSame('tvdb', $provider->getSourceName());
    }

    public function testConstructionAloneTouchesNoTransport(): void
    {
        // No login transport, no data transport: construction is inert (the
        // default client is built offline; the ceremony is lazy per lookup).
        $provider = new TvdbProvider('k', 'eng', $this->capturingLogger());

        self::assertSame($this->logs, []);
        self::assertSame('tvdb', $provider->getSourceName());
    }
}
