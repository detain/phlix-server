<?php

/**
 * Phlix media server component: Trakt.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Integrations\Trakt;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use LogicException;
use Phlix\Media\Library\MediaItem;
use Phlix\Server\Integrations\Trakt\HttpClientInterface;
use Phlix\Server\Integrations\Trakt\TraktApi;
use Phlix\Server\Integrations\Trakt\TraktApiException;
use Phlix\Server\Integrations\Trakt\TraktAuthenticationException;
use Phlix\Server\Integrations\Trakt\TraktRateLimitException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;

/**
 * Pins the HTTP/ingest surface of TraktApi (finding phlix-server-metadata-026):
 * the header triple every data call must carry, the watched-history page-count
 * extraction edges, the rate-limit-vs-authentication catch arms of the retry
 * loops (401 invalidates without a retry; 429 backs off and retries), the
 * token-endpoint error-to-exception mapping, and the scrobble/history payload
 * shapes.
 *
 * Division of labour with the neighbours: the transport status mapping itself
 * (HTTP code to exception class, retryAfter capture) is pinned by
 * HttpClientStatusTest (S-metadata-23); the single-flight refresh protocol is
 * pinned by TraktApiRefreshSingleFlightTest. This file pins what TraktApi does
 * with those contracts.
 *
 * Sleep budget disclosure: the retry loop calls coroutineAwareSleep(), which
 * blocks (usleep) outside a Swoole coroutine — i.e. in PHPUnit. Every leg here
 * therefore pays at most ONE backoff sleep (attempt 0 costs 1.0–2.0s), used in
 * the two rate-limit legs. A full five-retry exhaustion leg would sleep 31–62s
 * and is deliberately NOT scripted; the terminal throw of that arm is the same
 * TraktRateLimitException rethrow pinned here object-level, and the ladder
 * bounds for every attempt are driven pure (zero-sleep) through reflection.
 */
final class TraktApiHttpTest extends TestCase
{
    private const BASE = 'https://api.trakt.tv';

    private const HEADER_TRIPLE = [
        'trakt-api-key' => 'cid',
        'trakt-api-version' => '2',
        'Authorization' => 'Bearer tok',
    ];

    /**
     * Every bearer-carrying data call site (history pull, playback progress,
     * scrobble, history push, users/me) must send exactly the Trakt header
     * triple: api key, API version 2, and the Authorization bearer line.
     */
    public function testEveryBearerCallCarriesTheHeaderTriple(): void
    {
        $http = new ScriptedTraktHttpClient([
            static fn(array $call): array => ['body' => [], 'headers' => []],
            static fn(array $call): array => [],
            static fn(array $call): array => ['action' => 'start', 'watched_at' => '2026-01-01T00:00:00+00:00'],
            static fn(array $call): array => [],
            static fn(array $call): array => ['username' => 'jane'],
        ]);
        $api = new TraktApi($http, 'cid', 'csecret');
        $movie = new MediaItem('m1', 'Movie', 'movie', '/x/m.mkv', []);
        $watchedAt = new DateTimeImmutable('2026-11-05 12:34:56.789', new DateTimeZone('UTC'));

        $api->getWatchedHistory('jane', 1, 100, 'tok');
        $api->getPlaybackProgress('tok');
        $api->scrobbleStart($movie, 10, 'tok');
        $api->addToHistory($movie, $watchedAt, 'tok');
        $api->getMe('tok');

        $this->assertCount(5, $http->calls);
        foreach ($http->calls as $call) {
            $this->assertSame(self::HEADER_TRIPLE, $call['headers']);
        }
    }

    /**
     * Trakt auth semantics: the client id rides a header even for public-ish
     * data pulls, but an empty access token must NOT send a blank bearer line.
     */
    public function testEmptyAccessTokenOmitsAuthorizationHeader(): void
    {
        $http = new ScriptedTraktHttpClient([
            static fn(array $call): array => ['body' => [], 'headers' => []],
        ]);
        $api = new TraktApi($http, 'cid', 'csecret');

        $api->getWatchedHistory('jane');

        $this->assertSame(
            ['trakt-api-key' => 'cid', 'trakt-api-version' => '2'],
            $http->calls[0]['headers']
        );
    }

    /**
     * Defense-in-depth: an unconfigured client id fails fast with a clear
     * message, and — the load-bearing half — ZERO requests leave the process
     * (no empty trakt-api-key may ever hit the wire).
     */
    public function testUnconfiguredClientIdFailsFastBeforeAnyRequest(): void
    {
        $http = new ScriptedTraktHttpClient([]);
        $api = new TraktApi($http, '', 'csecret');

        try {
            $api->getWatchedHistory('jane', 1, 100, 'tok');
            $this->fail('Expected TraktApiException for an unconfigured client id');
        } catch (TraktApiException $e) {
            $this->assertSame('Trakt client_id not configured', $e->getMessage());
        }
        $this->assertSame([], $http->calls);
    }

    /**
     * History pull request shape: urlencode'd username in the watched route,
     * page/limit params, and the body/headers split of getWithHeaders surfaced
     * as items/pageCount.
     */
    public function testWatchedHistoryRequestShapeAndPageCount(): void
    {
        $body = [['id' => 1], ['id' => 2]];
        $http = new ScriptedTraktHttpClient([
            static fn(array $call): array => [
                'body' => $body,
                'headers' => ['x-pagination-page-count' => '7'],
            ],
        ]);
        $api = new TraktApi($http, 'cid', 'csecret');

        $result = $api->getWatchedHistory('jane doe', 3, 50, 'tok');

        $this->assertSame(self::BASE . '/users/jane+doe/watched', $http->calls[0]['url']);
        $this->assertSame(['page' => 3, 'limit' => 50], $http->calls[0]['params']);
        $this->assertSame(['items' => $body, 'pageCount' => 7], $result);
    }

    /**
     * The client clamps the page size to Trakt's documented server cap (1000)
     * rather than letting an oversized request 422 on the wire.
     */
    public function testWatchedHistoryClampsLimitToServerCap(): void
    {
        $http = new ScriptedTraktHttpClient([
            static fn(array $call): array => ['body' => [], 'headers' => []],
        ]);
        $api = new TraktApi($http, 'cid', 'csecret');

        $api->getWatchedHistory('jane', 1, 5000, 'tok');

        $this->assertSame(['page' => 1, 'limit' => 1000], $http->calls[0]['params']);
    }

    /**
     * @param array<string, mixed> $headers
     */
    #[DataProvider('pageCountHeadersProvider')]
    public function testWatchedHistoryPageCountEdges(array $headers, int $expected): void
    {
        $http = new ScriptedTraktHttpClient([
            static fn(array $call): array => ['body' => [], 'headers' => $headers],
        ]);
        $api = new TraktApi($http, 'cid', 'csecret');

        $result = $api->getWatchedHistory('jane', 1, 100, 'tok');

        $this->assertSame($expected, $result['pageCount']);
    }

    /**
     * Page-count extraction edges. The closure captures $headers by value at
     * script-build time, so each dataset drives its own transport headers.
     *
     * @return array<string, array{array<string, mixed>, int}>
     */
    public static function pageCountHeadersProvider(): array
    {
        $with = static fn(mixed $raw): array => ['x-pagination-page-count' => $raw];

        return [
            'absent header is unknown, not page one' => [[], 0],
            'zero' => [$with('0'), 0],
            'valid number' => [$with('42'), 42],
            'surrounding whitespace tolerated' => [$with(' 12 '), 12],
            'leading zeros normalise' => [$with('007'), 7],
            'decimal rejected' => [$with('1.5'), 0],
            'negative rejected' => [$with('-3'), 0],
            'empty string rejected' => [$with(''), 0],
            'whitespace only rejected' => [$with(' '), 0],
            'non-string value rejected' => [$with(5), 0],
            'mixed-case key is absent at this seam' => [['X-Pagination-Page-Count' => '9'], 0],
        ];
    }

    /**
     * Playback progress route: only the two types Trakt actually serves as
     * sub-routes ('movies'/'episodes') widen the URL; everything else (and
     * null) stays on the combined route. The decoded body is returned verbatim.
     *
     * @param string|null $type
     */
    #[DataProvider('playbackTypeProvider')]
    public function testPlaybackProgressTypeRouting(?string $type, string $expectedUrl): void
    {
        $payload = [['id' => 7, 'progress' => 120]];
        $http = new ScriptedTraktHttpClient([
            static fn(array $call): array => $payload,
        ]);
        $api = new TraktApi($http, 'cid', 'csecret');

        $result = $api->getPlaybackProgress('tok', $type);

        $this->assertSame($expectedUrl, $http->calls[0]['url']);
        $this->assertSame(['limit' => 100], $http->calls[0]['params']);
        $this->assertSame($payload, $result);
    }

    /**
     * @return array<string, array{string|null, string}>
     */
    public static function playbackTypeProvider(): array
    {
        return [
            'movies widens' => ['movies', self::BASE . '/sync/playback/movies'],
            'episodes widens' => ['episodes', self::BASE . '/sync/playback/episodes'],
            'unknown type ignored' => ['shows', self::BASE . '/sync/playback'],
            'null stays combined' => [null, self::BASE . '/sync/playback'],
        ];
    }

    public function testPlaybackProgressClampsLimit(): void
    {
        $http = new ScriptedTraktHttpClient([
            static fn(array $call): array => [],
        ]);
        $api = new TraktApi($http, 'cid', 'csecret');

        $api->getPlaybackProgress('tok', 'movies', 5000);

        $this->assertSame(['limit' => 1000], $http->calls[0]['params']);
    }

    /**
     * 401 invalidation arm: an authentication-class failure is NOT a retry
     * candidate — it propagates after EXACTLY one call (zero sleeps), which is
     * what lets the caller treat it as token-invalid and run refresh-or-logout
     * instead of hammering the API with a dead token.
     */
    public function testAuthenticationFailurePropagatesWithoutRetry(): void
    {
        $http = new ScriptedTraktHttpClient([
            static fn(array $call): never => throw new TraktAuthenticationException(
                'Unauthorized - token invalid or expired'
            ),
        ]);
        $api = new TraktApi($http, 'cid', 'csecret');

        try {
            $api->getWatchedHistory('jane', 1, 100, 'tok');
            $this->fail('Expected the authentication failure to propagate');
        } catch (TraktAuthenticationException $e) {
            $this->assertSame('Unauthorized - token invalid or expired', $e->getMessage());
            // The class IS the contract: authentication failures are a final
            // class distinct from the rate-limit class the retry arm catches.
            $this->assertSame(TraktAuthenticationException::class, get_class($e));
        }
        $this->assertCount(1, $http->calls);
    }

    /**
     * Generic API failures (the mapped-5xx family at the client boundary) are
     * likewise fatal-not-retryable from TraktApi's view — only the rate-limit
     * class feeds the backoff loop.
     */
    public function testGenericApiErrorPropagatesImmediatelyOnHistory(): void
    {
        $http = new ScriptedTraktHttpClient([
            static fn(array $call): never => throw new TraktApiException('server exploded', 500),
        ]);
        $api = new TraktApi($http, 'cid', 'csecret');

        try {
            $api->getPlaybackProgress('tok');
            $this->fail('Expected the generic API error to propagate');
        } catch (TraktApiException $e) {
            $this->assertSame('server exploded', $e->getMessage());
            $this->assertSame(500, $e->getCode());
        }
        $this->assertCount(1, $http->calls);
    }

    /**
     * 429 retry arm, first half: a rate-limited history leg backs off and
     * retries — the second call's success is what the caller sees. Pays one
     * real backoff sleep (attempt 0, 1.0–2.0s); see class docblock.
     */
    public function testRateLimitedHistoryLegRetriesOnceAndSucceeds(): void
    {
        $body = [['id' => 9]];
        $http = new ScriptedTraktHttpClient([
            static fn(array $call): never => throw new TraktRateLimitException('slow down', 30),
            static fn(array $call): array => [
                'body' => $body,
                'headers' => ['x-pagination-page-count' => '1'],
            ],
        ]);
        $api = new TraktApi($http, 'cid', 'csecret');

        $result = $api->getWatchedHistory('jane', 1, 100, 'tok');

        $this->assertSame(['items' => $body, 'pageCount' => 1], $result);
        $this->assertCount(2, $http->calls);
    }

    /**
     * 429 retry arm, second half: after the backoff the retry keeps normal
     * error semantics — a secondary failure propagates with its own class,
     * message and code. Pays one real backoff sleep; see class docblock.
     */
    public function testRateLimitedHistoryThenSecondaryErrorPropagates(): void
    {
        $http = new ScriptedTraktHttpClient([
            static fn(array $call): never => throw new TraktRateLimitException('slow down', 5),
            static fn(array $call): never => throw new TraktApiException('secondary boom', 500),
        ]);
        $api = new TraktApi($http, 'cid', 'csecret');

        try {
            $api->getWatchedHistory('jane', 1, 100, 'tok');
            $this->fail('Expected the secondary error to propagate');
        } catch (TraktApiException $e) {
            $this->assertSame('secondary boom', $e->getMessage());
            $this->assertSame(500, $e->getCode());
            $this->assertFalse($e instanceof TraktRateLimitException);
        }
        $this->assertCount(2, $http->calls);
    }

    /**
     * The rate-limit exception is the sole retry carrier: its contract (429
     * code, retryAfter passthrough, defaults) is what the catch arm and the
     * callers' invalidation logic branch on.
     */
    public function testRateLimitExceptionCarriesRetryAfterAndDefaultCode(): void
    {
        $default = new TraktRateLimitException();
        $this->assertSame('Rate limit exceeded', $default->getMessage());
        $this->assertSame(0, $default->retryAfter);
        $this->assertSame(429, $default->getCode());

        $timed = new TraktRateLimitException('m', 7);
        $this->assertSame(7, $timed->retryAfter);
        $this->assertSame(429, $timed->getCode());

        // Hierarchy pins (get_parent_class survives static folding that plain
        // instanceof cannot): both failure classes extend the API exception
        // DIRECTLY, and both are final — so the retry loop's rate-limit catch
        // arm can never accidentally swallow an authentication failure, and
        // vice versa.
        $this->assertSame(TraktApiException::class, get_parent_class($timed));
        $this->assertSame(TraktApiException::class, get_parent_class(TraktAuthenticationException::class));
        $auth = new TraktAuthenticationException('expired');
        $this->assertSame(0, $auth->getCode());
    }

    /**
     * SV-3.5 backoff ladder, driven pure (reflection, zero sleep): every
     * attempt from 0 to the retry ceiling sits within [base, 2*base] where
     * base doubles from 1s and clamps at 32s — the jitter band the sleep legs
     * above actually pay.
     */
    public function testBackoffLadderBoundsEveryAttempt(): void
    {
        $method = new ReflectionMethod(TraktApi::class, 'computeBackoffDelayMs');
        $api = new TraktApi(new ScriptedTraktHttpClient([]), 'cid', 'csecret');

        for ($attempt = 0; $attempt <= 5; $attempt++) {
            $base = min(1000 * (2 ** $attempt), 32000);
            $delay = $method->invoke($api, $attempt);
            $this->assertIsFloat($delay);
            $this->assertGreaterThanOrEqual((float) $base, $delay);
            $this->assertLessThanOrEqual((float) (2 * $base), $delay);
        }
    }

    /**
     * OAuth token exchange posts the PKCE contract to /oauth/token. The load-
     * bearing pin is the HEADER SHAPE: token endpoints authenticate through the
     * body (client_id/client_secret in params) and must NOT carry the data-api
     * header triple — a stray Authorization line here would 400 real Trakt.
     */
    public function testExchangeCodePostsBodyAuthWithoutApiHeaders(): void
    {
        $token = [
            'access_token' => 'a',
            'refresh_token' => 'r',
            'expires_in' => 3600,
        ];
        $http = new ScriptedTraktHttpClient([
            static fn(array $call): array => $token,
        ]);
        $api = new TraktApi($http, 'cid', 'csecret');

        $result = $api->exchangeCode('the-code', 'verifier', 'https://cb.example');

        $this->assertSame(self::BASE . '/oauth/token', $http->calls[0]['url']);
        $this->assertSame([], $http->calls[0]['headers']);
        $this->assertSame([
            'code' => 'the-code',
            'client_id' => 'cid',
            'client_secret' => 'csecret',
            'redirect_uri' => 'https://cb.example',
            'grant_type' => 'authorization_code',
            'code_verifier' => 'verifier',
        ], $http->calls[0]['data']);
        $this->assertSame($token, $result);
    }

    /**
     * Refresh posts the same body-auth shape with the refresh grant, and the
     * redirect override wins over the config-derived default (the config file
     * on this host would otherwise leak deployment state into the pin).
     */
    public function testRefreshTokenPostsBodyAuthRefreshGrant(): void
    {
        $http = new ScriptedTraktHttpClient([
            static fn(array $call): array => [
                'access_token' => 'a2',
                'refresh_token' => 'r2',
                'expires_in' => 7200,
            ],
        ]);
        $api = new TraktApi($http, 'cid', 'csecret');

        $result = $api->refreshAccessToken('rtok', 'https://cb.example');

        $this->assertSame(self::BASE . '/oauth/token', $http->calls[0]['url']);
        $this->assertSame([], $http->calls[0]['headers']);
        $this->assertSame([
            'refresh_token' => 'rtok',
            'client_id' => 'cid',
            'client_secret' => 'csecret',
            'redirect_uri' => 'https://cb.example',
            'grant_type' => 'refresh_token',
        ], $http->calls[0]['data']);
        $this->assertSame(['access_token' => 'a2', 'refresh_token' => 'r2', 'expires_in' => 7200], $result);
    }

    /**
     * Token-endpoint error mapping: Trakt reports OAuth failures as a 200 with
     * an 'error' field — the client must turn that into a TraktApiException,
     * preferring error_description, falling back to error, then the literal
     * default. An array-valued error pair must not crash (TypeError) but hit
     * the default; an empty-string error is still an error (isset is true) and
     * surfaces the empty message — honest current behaviour.
     *
     * @param array<string, mixed> $response
     */
    #[DataProvider('exchangeErrorProvider')]
    public function testExchangeCodeErrorMapping(array $response, string $expectedMessage): void
    {
        $http = new ScriptedTraktHttpClient([
            static fn(array $call): array => $response,
        ]);
        $api = new TraktApi($http, 'cid', 'csecret');

        try {
            $api->exchangeCode('c', 'v', 'https://cb.example');
            $this->fail('Expected the error payload to throw');
        } catch (TraktApiException $e) {
            $this->assertSame($expectedMessage, $e->getMessage());
            $this->assertSame(0, $e->getCode());
        }
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function exchangeErrorProvider(): array
    {
        return [
            'description wins' => [
                ['error' => 'invalid_grant', 'error_description' => 'code expired'],
                'code expired',
            ],
            'error alone' => [['error' => 'invalid_request'], 'invalid_request'],
            'non-string pair falls to default' => [
                ['error' => ['nested'], 'error_description' => 42],
                'Token exchange failed',
            ],
            'empty-string error is still an error' => [['error' => ''], ''],
        ];
    }

    /**
     * Refresh keeps the same precedence ladder with its own default literal.
     *
     * @param array<string, mixed> $response
     */
    #[DataProvider('refreshErrorProvider')]
    public function testRefreshErrorMapping(array $response, string $expectedMessage): void
    {
        $http = new ScriptedTraktHttpClient([
            static fn(array $call): array => $response,
        ]);
        $api = new TraktApi($http, 'cid', 'csecret');

        try {
            $api->refreshAccessToken('rtok', 'https://cb.example');
            $this->fail('Expected the error payload to throw');
        } catch (TraktApiException $e) {
            $this->assertSame($expectedMessage, $e->getMessage());
        }
    }

    /**
     * @return array<string, array{array<string, mixed>, string}>
     */
    public static function refreshErrorProvider(): array
    {
        return [
            'description wins' => [
                ['error' => 'invalid_grant', 'error_description' => 'token revoked'],
                'token revoked',
            ],
            'error alone' => [['error' => 'access_denied'], 'access_denied'],
            'falls to default' => [['error' => ['nested']], 'Token refresh failed'],
        ];
    }

    /**
     * A well-formed token response with wrong-typed fields must not poison
     * callers: tokens coerce to '' and a non-int expiry to 0, so downstream
     * expiry math never divides a string.
     */
    public function testTokenResponseNormalizesWrongTypes(): void
    {
        $http = new ScriptedTraktHttpClient([
            static fn(array $call): array => [
                'access_token' => 123,
                'refresh_token' => null,
                'expires_in' => 'soon',
            ],
        ]);
        $api = new TraktApi($http, 'cid', 'csecret');

        $result = $api->exchangeCode('c', 'v', 'https://cb.example');

        $this->assertSame(['access_token' => '', 'refresh_token' => '', 'expires_in' => 0], $result);
    }

    /**
     * Scrobble movie leg: full id map from metadata, the /scrobble/movie route,
     * and a faithful response echoed back.
     */
    public function testScrobbleMoviePayloadAndRoute(): void
    {
        $http = new ScriptedTraktHttpClient([
            static fn(array $call): array => [
                'action' => 'start',
                'watched_at' => '2026-01-01T00:00:00.000+00:00',
            ],
        ]);
        $api = new TraktApi($http, 'cid', 'csecret');
        $movie = new MediaItem('m1', 'Movie', 'movie', '/x/m.mkv', [
            'trakt_id' => 1,
            'slug' => 'slug-a',
            'imdb_id' => 'tt123',
            'tmdb_id' => 456,
        ]);

        $result = $api->scrobbleStart($movie, 42, 'tok');

        $this->assertSame(self::BASE . '/scrobble/movie', $http->calls[0]['url']);
        $this->assertSame([
            'action' => 'start',
            'progress' => 42,
            'movie' => ['ids' => ['trakt' => 1, 'slug' => 'slug-a', 'imdb' => 'tt123', 'tmdb' => 456]],
            'episode' => null,
        ], $http->calls[0]['data']);
        $this->assertSame(['action' => 'start', 'watched_at' => '2026-01-01T00:00:00.000+00:00'], $result);
    }

    /**
     * Scrobble episode leg with absent season/number: the client defaults them
     * to 1/1 rather than sending nulls the API would reject; a wrong-typed
     * response falls back to the REQUEST action and a fresh date('c') stamp, so
     * callers always observe a usable {action, watched_at} pair.
     */
    public function testScrobbleEpisodeDefaultsAndResponseFallbacks(): void
    {
        $http = new ScriptedTraktHttpClient([
            static fn(array $call): array => ['action' => 5, 'watched_at' => null],
        ]);
        $api = new TraktApi($http, 'cid', 'csecret');
        $episode = new MediaItem('e1', 'Ep', 'episode', '/x/s01e02.mkv', [
            'trakt_id' => 11,
            'tvdb_id' => 12,
            'imdb_id' => 'tti',
            'tmdb_id' => 13,
        ]);

        $result = $api->scrobblePause($episode, 10, 'tok');

        $this->assertSame(self::BASE . '/scrobble/episode', $http->calls[0]['url']);
        $this->assertSame([
            'action' => 'pause',
            'progress' => 10,
            'movie' => null,
            'episode' => [
                'ids' => ['trakt' => 11, 'tvdb' => 12, 'imdb' => 'tti', 'tmdb' => 13],
                'season' => 1,
                'number' => 1,
            ],
        ], $http->calls[0]['data']);
        $this->assertSame('pause', $result['action']);
        $this->assertIsString($result['watched_at']);
        $this->assertMatchesRegularExpression(
            '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}[+-]\d{2}:\d{2}$/',
            $result['watched_at']
        );
    }

    /**
     * Honest pin of current behaviour: an unknown media type yields NO bodies
     * yet still routes /scrobble/episode (the movie/episode route keys off the
     * movie payload only). If the route derivation is ever changed to reject
     * unknown types, this pin forces the conversation here rather than silently
     * drifting at the wire.
     */
    public function testScrobbleUnknownTypeRoutesEpisodeWithNullBodies(): void
    {
        $http = new ScriptedTraktHttpClient([
            static fn(array $call): array => [],
        ]);
        $api = new TraktApi($http, 'cid', 'csecret');
        $other = new MediaItem('o1', 'Other', 'other', '/x/o.mkv', []);

        $api->scrobbleStop($other, 3, 'tok');

        $this->assertSame(self::BASE . '/scrobble/episode', $http->calls[0]['url']);
        $this->assertSame([
            'action' => 'stop',
            'progress' => 3,
            'movie' => null,
            'episode' => null,
        ], $http->calls[0]['data']);
    }

    /**
     * History push timestamps must carry milliseconds and a numeric UTC offset
     * ('Y-m-d\TH:i:s.vP'); a wrong format ('c' loses millis, 'U' loses the
     * calendar shape) is a silent data-quality regression on the wire.
     */
    public function testAddToHistoryFormatsWatchedAtWithMillisecondsAndOffset(): void
    {
        $http = new ScriptedTraktHttpClient([
            static fn(array $call): array => [],
            static fn(array $call): array => [],
        ]);
        $api = new TraktApi($http, 'cid', 'csecret');
        $movie = new MediaItem('m1', 'Movie', 'movie', '/x/m.mkv', ['trakt_id' => 1]);
        $utc = new DateTimeImmutable('2026-11-05 12:34:56.789', new DateTimeZone('UTC'));
        $offset = new DateTimeImmutable('2026-11-05 12:34:56.789', new DateTimeZone('+05:30'));

        $api->addToHistory($movie, $utc, 'tok');
        $api->addToHistory($movie, $offset, 'tok');

        $this->assertSame(self::BASE . '/sync/history', $http->calls[0]['url']);
        $this->assertSame('2026-11-05T12:34:56.789+00:00', $http->calls[0]['data']['watched_at']);
        $this->assertSame('2026-11-05T12:34:56.789+05:30', $http->calls[1]['data']['watched_at']);
        $this->assertSame([
            'ids' => ['trakt' => 1, 'slug' => null, 'imdb' => null, 'tmdb' => null],
        ], $http->calls[0]['data']['movie']);
        $this->assertNull($http->calls[0]['data']['episode']);
    }

    /**
     * users/me: the three displayed fields coerce wrong types to '' (a cast
     * leak would render '1'/'' garbage), and ANY API error degrades to null —
     * no retry loop — so callers can fall back to the stored profile.
     */
    public function testGetMeCoercesFieldsAndDegradesToNullOnError(): void
    {
        $http = new ScriptedTraktHttpClient([
            static fn(array $call): array => [
                'username' => 'jane',
                'name' => 5,
                'joined_at' => null,
            ],
            static fn(array $call): never => throw new TraktApiException('gone'),
        ]);
        $api = new TraktApi($http, 'cid', 'csecret');

        $this->assertSame(
            ['username' => 'jane', 'name' => '', 'joined_at' => ''],
            $api->getMe('tok')
        );
        $this->assertNull($api->getMe('tok'));
        $this->assertCount(2, $http->calls);
        $this->assertSame(self::BASE . '/users/me', $http->calls[0]['url']);
        $this->assertSame([], $http->calls[0]['params']);
    }
}

/**
 * Scripted transport double: call N answers from script[N]. Each step receives
 * the recorded call (so an assertion-free leg can still branch on it) and
 * either returns a response or throws via an arrow function. An exhausted
 * script fails LOUD rather than inventing a default response.
 */
final class ScriptedTraktHttpClient implements HttpClientInterface
{
    /**
     * @var list<array{
     *     method: string,
     *     url: string,
     *     params: array<mixed>,
     *     data: array<mixed>,
     *     headers: array<mixed>
     * }>
     */
    public array $calls = [];

    /** @var list<Closure(array<string, mixed>): array<mixed>> */
    private array $script;

    /** @param list<Closure(array<string, mixed>): array<mixed>> $script */
    public function __construct(array $script)
    {
        $this->script = $script;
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
        return $this->answer('get', $url, $params, [], $headers);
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
        return $this->answer('getWithHeaders', $url, $params, [], $headers);
    }

    /**
     * @param array<mixed> $data
     * @param array<mixed> $headers
     * @return array<mixed>
     * @psalm-suppress LessSpecificImplementedReturnType -- scripted/return shapes vary per leg; interface fidelity checked by behavior
     */
    #[\Override]
    public function post(string $url, array $data = [], array $headers = []): array
    {
        return $this->answer('post', $url, [], $data, $headers);
    }

    /**
     * @param array<mixed> $params
     * @param array<mixed> $data
     * @param array<mixed> $headers
     * @return array<mixed>
     */
    private function answer(string $method, string $url, array $params, array $data, array $headers): array
    {
        $call = ['method' => $method, 'url' => $url, 'params' => $params, 'data' => $data, 'headers' => $headers];
        $this->calls[] = $call;

        $index = count($this->calls) - 1;
        if (!isset($this->script[$index])) {
            throw new LogicException('ScriptedTraktHttpClient script exhausted at call ' . $index);
        }

        return ($this->script[$index])($call);
    }
}
