<?php

/**
 * Phlix media server component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Http\Middleware;

use Phlix\Access\StreamSessionService;
use Phlix\Auth\UserProfileManager;
use Phlix\Server\Http\Controllers\ControllerCopy;
use Phlix\Server\Http\FastPath\PreRouterFastPaths;
use Phlix\Server\Http\Middleware\StreamLimitMiddleware;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\RequestContext;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionProperty;
use Workerman\MySQL\Connection;
use Workerman\Worker;

/**
 * S-server-stream-24 (finding phlix-server-stream-017) — signed stream URLs
 * must count against per-user limits.
 *
 * Pre-fix, a request validated by SignedUrlMiddleware reached this middleware
 * with a null userId and BOTH no-session guards returned uncounted: one leaked
 * master-playlist signature (prefix-scoped over the whole job directory,
 * DEFAULT_TTL 6 h) fanned unlimited concurrent segments outside every
 * per-profile cap. The fix counts the token's HMAC-verified `pid` binding —
 * the direct-play twin (PreRouterFastPaths::checkSignedStreamLimit()) already
 * did this; these pins hold the router-side half to the SAME laws:
 *
 *  1. bound token → registers against ITS profile with the shared id ladder;
 *  2. denial → the middleware's existing 429 envelope, byte-identical to the
 *     session path for the same (profile, device, session) triple;
 *  3. legacy unbound token (no pid) → documented expiry-only pass-through;
 *  4. bound token with NO device name → counted under the shared
 *     unidentified-device bucket (never a cap-dodge);
 *  5. the bucket value is byte-identical to the fast-path twin's private const
 *     (one leaked playlist occupies ONE slot on both paths).
 */
final class StreamLimitSignedTokenCountingTest extends TestCase
{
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
        // Token-only requests carry NO session identity — the whole point of
        // the finding. Clear any residue so the guards fall through to the
        // verified-token arm.
        RequestContext::setUserId(null);
        RequestContext::setProfileId(null);

        // S266 house pattern (StreamLimitSyntheticSessionBucketTest):
        // Workerman\Timer::add() throws unless a Worker exists in the process.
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

    /**
     * @return Connection&\PHPUnit\Framework\MockObject\MockObject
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

    /**
     * A token-only request: path + query as a browser would send them after a
     * signed playlist URL fan-out. NO session, NO request->userId.
     *
     * @param array<string, string> $headers
     * @param array<string, string> $query
     */
    private function request(array $headers = [], array $query = []): Request
    {
        $request = new Request();
        $request->method = 'GET';
        $request->path = '/hls/job-1/master.m3u8';
        $request->headers = $headers;
        $request->query = $query;

        return $request;
    }

    private function middleware(Connection $db): StreamLimitMiddleware
    {
        return new StreamLimitMiddleware(
            new StreamSessionService($db),
            $this->createMock(UserProfileManager::class)
        );
    }

    /**
     * @return list<array{sql: string, binds: list<mixed>}>
     */
    private function capturedQueries(): array
    {
        return $this->log;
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

    private function syntheticId(string $profileId, string $deviceId): string
    {
        return 'synthetic:' . hash('sha256', $profileId . '|' . $deviceId);
    }

    public function testBoundTokenWithoutSessionRegistersAgainstItsProfile(): void
    {
        $db = $this->scriptedDb();

        $response = $this->middleware($db)->__invoke(
            $this->request(['X-Device-ID' => 'dev-9'], ['pid' => 'p-token'])
        );

        $this->assertNull($response, 'under the limit the token request must proceed');

        $binds = $this->insertBinds();
        $this->assertIsArray($binds, 'a bound token must consume a slot, not pass uncounted');
        $this->assertSame('p-token', $binds[0], 'the slot belongs to the token-bound profile');
        $this->assertSame('dev-9', $binds[1]);
        $this->assertSame(
            $this->syntheticId('p-token', 'dev-9'),
            $binds[2],
            'no session id supplied → the shared synthetic (profile, device) bucket'
        );
    }

    public function testBoundTokenSegmentFanOutIsIdempotentOnOneSlot(): void
    {
        // The exact leak scenario: playlist + every segment carry the same
        // query string. First request registers; repeats refresh the SAME row
        // (heartbeat UPDATE), never a second registration.
        $db = $this->scriptedDb();
        $middleware = $this->middleware($db);
        $query = ['pid' => 'p-token'];
        $headers = ['User-Agent' => 'hls.js/1.7'];

        $this->assertNull($middleware->__invoke($this->request($headers, $query)));
        $first = $this->insertBinds();
        $this->assertIsArray($first);

        $this->log = [];
        $this->assertNull($middleware->__invoke($this->request($headers, $query)));
        $this->assertNull($this->insertBinds(), 'segment requests must not stack extra rows');
        $heartbeat = null;
        foreach ($this->capturedQueries() as $entry) {
            if (str_starts_with($entry['sql'], 'UPDATE active_streams SET last_heartbeat_at')) {
                $heartbeat = $entry['binds'];
            }
        }
        $this->assertIsArray($heartbeat, 'the fan-out keeps the bucket fresh');
        $this->assertSame($first[2], $heartbeat[0]);
    }

    public function testBoundTokenOverLimitGetsTheExistingByteIdentical429Envelope(): void
    {
        $db = $this->scriptedDb();
        $this->script['limits'] = [[
            'profile_id' => 'p-token',
            'max_concurrent_streams' => 1,
            'max_total_bandwidth_kbps' => null,
        ]];
        $this->script['count'] = [['cnt' => '1']];
        $middleware = $this->middleware($db);

        $token = $middleware->__invoke(
            $this->request(['X-Device-ID' => 'dev-9'], ['pid' => 'p-token'])
        );
        $this->assertNotNull($token, 'the cap must engage for token-only streams');
        $this->assertSame(429, $token->statusCode);

        $decoded = json_decode((string) $token->body, true);
        $this->assertIsArray($decoded);
        $this->assertSame([
            'error' => 'StreamLimitExceeded',
            'code' => 'stream.limit_exceeded',
            'denial_type' => 'stream_limit_exceeded',
            'message' => ControllerCopy::STREAM_LIMIT_MESSAGE,
            'profile_id' => 'p-token',
        ], $decoded, 'zero-new-wire-codes: the existing envelope verbatim');

        // Byte-identity against the session path for the SAME (profile, device)
        // triple: only the identity source differs, the wire may not.
        RequestContext::setUserId('u1');
        RequestContext::setProfileId('p-token');
        $session = $this->middleware($this->scriptedDb())->__invoke(
            $this->request(['X-Device-ID' => 'dev-9'])
        );
        $this->assertIsObject($session);
        $this->assertSame(429, $session->statusCode);
        $this->assertSame((string) $session->body, (string) $token->body);
    }

    public function testLegacyUnboundTokenPassesUnderTheDocumentedExpiryOnlyPosture(): void
    {
        // Pre-binding tokens carry no pid; tightening them is an owner-visible
        // rollout decision (the direct-play twin documents the same residual),
        // so the arm passes — and it must pass WITHOUT touching the service.
        $db = $this->scriptedDb();

        $response = $this->middleware($db)->__invoke(
            $this->request(['X-Device-ID' => 'dev-9'])
        );

        $this->assertNull($response);
        $this->assertSame([], $this->capturedQueries(), 'unbound = no bucket to charge');
    }

    public function testUnsafeProfileIdBindingIsNotCounted(): void
    {
        // A pid that fails SignedUrl::isValidProfileId was never mintable and
        // can only arrive via a verifier-less future mount; it reads as absent
        // (legacy posture), never a 500 and never a bind to a bogus key.
        $db = $this->scriptedDb();

        $response = $this->middleware($db)->__invoke(
            $this->request(['X-Device-ID' => 'dev-9'], ['pid' => 'p token/../x'])
        );

        $this->assertNull($response);
        $this->assertSame([], $this->capturedQueries());
    }

    public function testBoundTokenWithoutDeviceNameIsCountedUnderTheSharedUnidentifiedBucket(): void
    {
        // The session path keeps its UA-less pass-through; a BOUND token may
        // not dodge the cap that way (PreRouterFastPaths::registerDirectPlaySlot
        // docblock law, mirrored here).
        $db = $this->scriptedDb();

        $response = $this->middleware($db)->__invoke(
            $this->request([], ['pid' => 'p-token'])
        );

        $this->assertNull($response);
        $binds = $this->insertBinds();
        $this->assertIsArray($binds);
        $this->assertSame('p-token', $binds[0]);
        $this->assertSame(StreamLimitMiddleware::UNIDENTIFIED_DEVICE_ID, $binds[1]);
        $this->assertSame(
            $this->syntheticId('p-token', StreamLimitMiddleware::UNIDENTIFIED_DEVICE_ID),
            $binds[2]
        );
    }

    public function testUnidentifiedBucketValueMatchesTheDirectPlayTwin(): void
    {
        // Private const on the deconflict-locked fast-path file — pinned by
        // reflection so a one-sided rename reddens CI instead of silently
        // splitting one leaked playlist across two unidentified buckets.
        $twin = (new ReflectionClass(PreRouterFastPaths::class))
            ->getConstant('UNIDENTIFIED_DEVICE_ID');

        $this->assertIsString($twin, 'the twin const must keep existing until the files unify');
        $this->assertSame($twin, StreamLimitMiddleware::UNIDENTIFIED_DEVICE_ID);
    }

    public function testSessionIdLadderStillWinsOnTheTokenPath(): void
    {
        $db = $this->scriptedDb();

        $this->assertNull($this->middleware($db)->__invoke(
            $this->request(['X-Device-ID' => 'dev-9'], ['pid' => 'p-token', 'session_id' => 'sess-real'])
        ));

        $binds = $this->insertBinds();
        $this->assertIsArray($binds);
        $this->assertSame('sess-real', $binds[2], 'an explicit session id is never overridden');
    }

    public function testSessionIdentityWinsOverATokenBindingOnTheSameRequest(): void
    {
        // A first-party player sends BOTH the session (Bearer/cookie) and the
        // minted playlist query; the session path must keep its S80 profile
        // precedence and the pid leg must stay inert for it.
        $db = $this->scriptedDb();
        RequestContext::setUserId('u1');
        RequestContext::setProfileId('p1');

        $this->assertNull($this->middleware($db)->__invoke(
            $this->request(['X-Device-ID' => 'dev-9'], ['pid' => 'p-token'])
        ));

        $binds = $this->insertBinds();
        $this->assertIsArray($binds);
        $this->assertSame('p1', $binds[0], 'the session profile is charged, not the query pid');
    }

    public function testTokenSlotArmsTheHeartbeatTimerLikeAnySession(): void
    {
        $db = $this->scriptedDb();
        $service = new StreamSessionService($db);
        $middleware = new StreamLimitMiddleware($service, $this->createMock(UserProfileManager::class));

        $baseline = $service->activeHeartbeatTimerCount();
        $this->assertNull($middleware->__invoke(
            $this->request(['X-Device-ID' => 'dev-T'], ['pid' => 'p-token'])
        ));
        $this->assertSame(
            $baseline + 1,
            $service->activeHeartbeatTimerCount(),
            'a counted token slot must heartbeats — silent ones are GC-reaped'
        );

        $service->onHeartbeatTimerFired($this->syntheticId('p-token', 'dev-T'));
        $this->assertSame($baseline, $service->activeHeartbeatTimerCount());
    }
}
