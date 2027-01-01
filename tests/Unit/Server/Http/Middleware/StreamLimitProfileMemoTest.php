<?php

/**
 * Phlix media server component: Tests.
 *
 * @copyright 2027 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Http\Middleware;

use Phlix\Access\StreamSessionService;
use Phlix\Auth\UserProfileManager;
use Phlix\Server\Http\Middleware\StreamLimitMiddleware;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\RequestContext;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use Workerman\MySQL\Connection;
use Workerman\Worker;

/**
 * phlix-server-http-022 (finding phlix-server-http-026) — a CLAIMLESS stream request
 * resolves the account's active profile once per (userId, device) per TTL window, not
 * once per request.
 *
 * ## The cost this removes
 *
 * A request that carries an authenticated userId but NO profile claim (a token minted
 * before S80's `pid` claim) reaches {@see StreamLimitMiddleware} and falls to
 * `UserProfileManager::getActiveProfile()` — a `user_profiles` LEFT JOIN
 * `profile_settings` SELECT — on EVERY request. A playlist fan-out or a seek issues
 * hundreds of those for one stream, all asking for the same row, and unlike the
 * signed-URL arm (whose profile comes from the HMAC-verified `pid`, so it resolves
 * nothing) there was no memo. These cases pin the memo's saving, its key, its expiry,
 * and what it refuses to cache.
 *
 * ## The discipline it mirrors
 *
 * Placement is {@see \Phlix\Media\Library\RatingGate::$filterMemo}'s (short TTL,
 * "\0"-joined key, prune-aged-past-cap); the TTL invalidation is driven through the
 * injected clock seam the way
 * {@see \Phlix\Tests\Unit\Server\Http\FastPath\PreRouterFastPathsStreamMemoTest}
 * drives its own memo, so expiry is measured rather than slept.
 *
 * ## What stays untouched
 *
 * S80 precedence: a session that DOES carry a profile claim never consults the memo at
 * all, and a denial (no resolvable profile) is never cached — the same "denials are
 * never memoised" law the direct-play twin follows, so a profile created between two
 * requests is honoured by the very next one.
 */
final class StreamLimitProfileMemoTest extends TestCase
{
    /** The memo TTL, mirrored from {@see StreamLimitMiddleware}'s private const. */
    private const TTL_NS = 10_000_000_000;

    /** How many times the profile manager was asked for the account's active profile. */
    private int $profileLookups = 0;

    /** Whether the manager can resolve a profile at all (false drives the denial arm). */
    private bool $profileResolves = true;

    /** The account's active profile as the manager reports it (tests switch it). */
    private string $activeProfileId = 'p-active';

    /** @var list<array{sql: string, binds: list<mixed>}> */
    private array $log = [];

    /** @var array<string, mixed> scripted answers keyed by SQL prefix */
    private array $script = [];

    private bool $sessionRowExists = false;

    /** @var array<int, Worker> */
    private array $savedWorkers = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->log = [];
        $this->script = [];
        $this->sessionRowExists = false;
        $this->profileLookups = 0;
        $this->profileResolves = true;
        $this->activeProfileId = 'p-active';

        // CLAIMLESS is the whole subject of this file: an authenticated account with
        // no profile in the request context. Clear any residue from another case so
        // the middleware takes the resolution branch.
        RequestContext::setUserId('u1');
        RequestContext::setProfileId(null);

        // S266 house pattern (StreamLimitSignedTokenCountingTest): a registered slot
        // arms a heartbeat timer, and Workerman\Timer::add() throws unless a Worker
        // exists in the process. Snapshot and restore so nothing leaks past this case.
        $this->savedWorkers = Worker::getAllWorkers();
        if (!Worker::getAllWorkers()) {
            new Worker();
        }
    }

    #[\Override]
    protected function tearDown(): void
    {
        RequestContext::setUserId(null);
        RequestContext::setProfileId(null);
        $workers = new ReflectionProperty(Worker::class, 'workers');
        $workers->setValue(null, $this->savedWorkers);
        parent::tearDown();
    }

    // -----------------------------------------------------------------
    // The acceptance: one resolution per window
    // -----------------------------------------------------------------

    /**
     * The seat's acceptance verbatim: two sequential claimless requests by the same
     * (userId, device) on one worker trigger exactly ONE getActiveProfile resolution,
     * and the memoised profile is the one that reaches SQL.
     */
    public function testTwoClaimlessRequestsByTheSameUserAndDeviceResolveTheProfileOnce(): void
    {
        $middleware = $this->middleware();

        self::assertNull($middleware($this->request('dev-1')), 'under the cap the request proceeds');

        $binds = $this->insertBinds();
        self::assertIsArray($binds, 'the first request must register a slot');
        self::assertSame('p-active', $binds[0], 'the slot is charged to the resolved active profile');

        $this->log = [];
        self::assertNull($middleware($this->request('dev-1')));

        self::assertSame(
            1,
            $this->profileLookups,
            'the second request must be served from the memo — one resolution per (user, device) window',
        );
    }

    /**
     * TTL invalidation, driven by the injected clock the way the direct-play memo test
     * drives its own: inside the window the entry is reused, at exactly the TTL it is
     * re-resolved.
     */
    public function testTheMemoisedResolutionExpiresAtItsTtlAndIsRepeated(): void
    {
        $now = 0;
        $middleware = $this->middleware(static function () use (&$now): int {
            return $now;
        });

        self::assertNull($middleware($this->request('dev-1')));
        self::assertSame(1, $this->profileLookups);

        $now = self::TTL_NS - 1; // one nanosecond inside the window: still memoised
        self::assertNull($middleware($this->request('dev-1')));
        self::assertSame(1, $this->profileLookups, 'a fresh entry must be served from the memo');

        $now = self::TTL_NS; // exactly the TTL: expired, so it resolves again
        self::assertNull($middleware($this->request('dev-1')));
        self::assertSame(2, $this->profileLookups, 'an expired entry must be re-resolved');
    }

    /**
     * The key is (userId, device): a second device of the same account pays its own
     * resolution and never reads the first device's entry, while the first device
     * stays memoised.
     */
    public function testTheMemoIsKeyedPerDeviceOfTheSameAccount(): void
    {
        $middleware = $this->middleware();

        self::assertNull($middleware($this->request('dev-1')));
        self::assertNull($middleware($this->request('dev-1')));
        self::assertSame(1, $this->profileLookups);

        self::assertNull($middleware($this->request('dev-2')));
        self::assertSame(
            2,
            $this->profileLookups,
            'the seat keys the memo per (userId, device), so another device resolves its own entry',
        );

        self::assertNull($middleware($this->request('dev-1')));
        self::assertSame(2, $this->profileLookups, 'the first device keeps its own entry');
    }

    // -----------------------------------------------------------------
    // What the memo must never do
    // -----------------------------------------------------------------

    /**
     * A null resolution is a 403 denial, and denials are never stored: both requests
     * pay the lookup, so a profile created between them is honoured immediately rather
     * than hidden behind a cached refusal.
     */
    public function testADenialIsNeverMemoised(): void
    {
        $this->profileResolves = false;
        $middleware = $this->middleware();

        $first = $middleware($this->request('dev-1'));
        self::assertNotNull($first, 'an unresolvable profile fails closed');
        self::assertSame(403, $first->statusCode);

        $second = $middleware($this->request('dev-1'));
        self::assertNotNull($second);
        self::assertSame(403, $second->statusCode);

        self::assertSame(
            2,
            $this->profileLookups,
            'a denial must not be cached — the next request re-resolves and can succeed',
        );
        self::assertCount(0, $this->readMemo($middleware), 'nothing was written to the memo');
    }

    /**
     * A profile row that carries no usable id is the same denial shape and the same
     * no-cache law.
     */
    public function testAProfileRowWithNoUsableIdIsNotMemoisedEither(): void
    {
        $this->activeProfileId = '';
        $middleware = $this->middleware();

        $first = $middleware($this->request('dev-1'));
        $second = $middleware($this->request('dev-1'));

        self::assertNotNull($first);
        self::assertSame(403, $first->statusCode);
        self::assertNotNull($second);
        self::assertSame(403, $second->statusCode);
        self::assertSame(2, $this->profileLookups);
        self::assertCount(0, $this->readMemo($middleware));
    }

    /**
     * S80 precedence is untouched by the memo: a session that carries its own profile
     * claim never consults the manager and never writes an entry.
     */
    public function testAClaimedSessionProfileNeverTouchesTheMemo(): void
    {
        RequestContext::setProfileId('p-session');
        $middleware = $this->middleware();

        self::assertNull($middleware($this->request('dev-1')));
        self::assertNull($middleware($this->request('dev-1')));

        self::assertSame(0, $this->profileLookups, 'a claimed profile is used as-is, with no resolution');
        self::assertCount(0, $this->readMemo($middleware), 'the memo is only for the claimless arm');

        $binds = $this->insertBinds();
        self::assertIsArray($binds);
        self::assertSame('p-session', $binds[0], 'the session profile is the one charged');
    }

    /**
     * The memo is bounded: aged-out entries are pruned once it passes its cap, exactly
     * as RatingGate's filter memo does (the same discipline the seat names).
     */
    public function testTheMemoIsBoundedAndPrunesAgedEntries(): void
    {
        $middleware = $this->middleware();

        $memo = new ReflectionProperty(StreamLimitMiddleware::class, 'profileMemo');
        $aged = [];
        for ($i = 0; $i < 600; $i++) {
            $aged['old-' . $i] = ['at' => hrtime(true) - 60_000_000_000, 'profileId' => 'p-old'];
        }
        $memo->setValue($middleware, $aged);

        self::assertNull($middleware($this->request('dev-1')));

        /** @var array<string, mixed> $after */
        $after = $memo->getValue($middleware);
        self::assertCount(1, $after, 'the aged-out entries are pruned; only the live key remains');
        self::assertSame(1, $this->profileLookups, 'the live entry is the one this request resolved');
    }

    // -----------------------------------------------------------------
    // Fixtures
    // -----------------------------------------------------------------

    /**
     * The middleware over a real {@see StreamSessionService} (it is `final`, so the
     * house idiom is the real service on a scripted `Connection` double) and a profile
     * manager that COUNTS its own calls.
     *
     * @param callable|null $clock Monotonic nanosecond clock seam for the TTL cases.
     */
    private function middleware(?callable $clock = null): StreamLimitMiddleware
    {
        $profiles = $this->createMock(UserProfileManager::class);
        $profiles->method('getActiveProfile')->willReturnCallback(
            function (): ?array {
                $this->profileLookups++;

                return $this->profileResolves ? ['id' => $this->activeProfileId] : null;
            }
        );

        return new StreamLimitMiddleware(
            new StreamSessionService($this->scriptedDb()),
            $profiles,
            $clock,
        );
    }

    /**
     * @return Connection&MockObject
     */
    private function scriptedDb(): Connection
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (string $sql, ?array $binds = []): mixed {
                $this->log[] = ['sql' => $sql, 'binds' => array_values($binds ?? [])];

                if (str_starts_with($sql, 'SELECT 1 FROM active_streams')) {
                    return $this->sessionRowExists ? [['1' => '1']] : [];
                }
                if (str_starts_with($sql, 'SELECT * FROM profile_stream_limits')) {
                    return $this->script['limits'] ?? [];
                }
                if (str_starts_with($sql, 'SELECT COUNT(*) as cnt')) {
                    return $this->script['count'] ?? [['cnt' => '0']];
                }
                if (str_starts_with($sql, 'UPDATE active_streams')) {
                    return 1;
                }
                if (str_starts_with($sql, 'INSERT INTO active_streams')) {
                    $this->sessionRowExists = true;

                    return 1;
                }

                return [];
            }
        );

        return $db;
    }

    /** A claimless stream request from one named device. */
    private function request(string $deviceId): Request
    {
        $request = new Request();
        $request->method = 'GET';
        $request->path = '/hls/job-1/master.m3u8';
        $request->headers = ['X-Device-ID' => $deviceId];

        return $request;
    }

    /**
     * @return list<mixed>|null binds of the first INSERT into active_streams
     */
    private function insertBinds(): ?array
    {
        foreach ($this->log as $entry) {
            if (str_starts_with($entry['sql'], 'INSERT INTO active_streams')) {
                return $entry['binds'];
            }
        }

        return null;
    }

    /**
     * The middleware's memo, read by reflection — the same window the bounded-memo
     * discipline is measured through elsewhere in this corpus.
     *
     * @return array<string, mixed>
     */
    private function readMemo(StreamLimitMiddleware $middleware): array
    {
        $memo = new ReflectionProperty(StreamLimitMiddleware::class, 'profileMemo');

        /** @var array<string, mixed> $entries */
        $entries = $memo->getValue($middleware);

        return $entries;
    }
}
