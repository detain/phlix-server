<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\WebSocket;

use PHPUnit\Framework\TestCase;
use Phlix\Auth\AuthManager;
use Phlix\Auth\JwtHandler;
use Phlix\Auth\UserRepository;
use Phlix\Common\Logger\AuditLogger;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Server\WebSocket\Connection;
use Phlix\Server\WebSocket\ConnectionPool;
use Phlix\Server\WebSocket\MessageHandler;
use Phlix\Server\WebSocket\SyncPlayAuthMiddleware;
use Phlix\Server\WebSocket\WebSocketServer;
use Phlix\Session\SyncPlay\SyncPlayManager;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Request;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * M35 (seceng2 M1) pins: the WS :8097 handshake gate enforces the SAME
 * user-liveness law every HTTP request passes through
 * {@see AuthManager::validateAccessToken()} —
 *
 *  - S1: a non-`active` status rejects an otherwise-valid access token;
 *  - H-1: a deleted account (row gone ⇒ null status) rejects;
 *  - M-1: a token minted at/before the revocation watermark (logout-everywhere,
 *    password change, admin bump) rejects;
 *  - an active, unrevoked identity still authenticates (control).
 *
 * Before this cure the handshake gate was crypto + `type === 'access'` only
 * (its own docblock disclosed the deferral on a premise the fork disproves:
 * `start.php` §4a already builds the container — UserRepository included —
 * inside the :8097 worker), so a purged identity stayed fully live on :8097
 * for the token's whole TTL while the same token died on every HTTP request.
 *
 * The parity test pairs the two transports over the same user matrix: they
 * cannot diverge because the WS rail delegates to the identical AuthManager
 * call the HTTP rail makes ({@see \Phlix\Server\Http\RequestAuthenticator}).
 *
 * Honest bound, now with an expiry (auth-025 cure): a connection accepted
 * while live and deactivated afterwards stays open only until the NEXT PING
 * TICK — HTTP re-checks per request, the WS gate checks per handshake AND per
 * tick through the same seam. See the middleware docblock and the
 * revalidation/tick pins below.
 */
final class WsHandshakeLivenessParityTest extends TestCase
{
    private const SECRET = 'm35-liveness-parity-secret-32bytes!!';

    /** @var array<int, \Workerman\Worker> */
    private array $savedWorkers = [];

    /** @var list<string> wrapper ids to un-pool in tearDown (mirrors server lifecycle) */
    private array $pooledIds = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->savedWorkers = \Workerman\Worker::getAllWorkers();
        ConnectionPool::getInstance()->clear();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $workers = new \ReflectionProperty(\Workerman\Worker::class, 'workers');
        $workers->setValue(null, $this->savedWorkers);
        foreach ($this->pooledIds as $id) {
            ConnectionPool::getInstance()->remove($id);
        }
        $this->pooledIds = [];
        ConnectionPool::getInstance()->clear();
        parent::tearDown();
    }

    private function silentLogger(): StructuredLogger
    {
        return new StructuredLogger('test', [
            'handlers' => [
                'stream' => [
                    'type' => 'stream',
                    'path' => sys_get_temp_dir() . '/phlix_m35_' . uniqid('', true) . '.log',
                    'level' => 'debug',
                ],
            ],
            'processors' => [
                'context' => true,
                'request_id' => false,
                'user_id' => false,
            ],
        ]);
    }

    private function jwt(): JwtHandler
    {
        return new JwtHandler(self::SECRET, 'HS256', 3600, 604800);
    }

    /**
     * AuthManager over a scripted auth-state answer — the exact collaborator
     * shape HTTP's RequestAuthenticator consumes.
     *
     * @param array{status: ?string, tokensNotValidAfter: int}|null $authState
     */
    private function manager(?array $authState): AuthManager
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('getAuthState')->willReturn($authState);

        return new AuthManager(
            $repo,
            $this->jwt(),
            $this->createMock(AuditLogger::class),
            $this->silentLogger(),
        );
    }

    /**
     * Build a pooled Connection wrapper, exactly as onConnect() does before the
     * handshake gate authenticates it.
     */
    private function wrap(): Connection
    {
        $tcp = $this->createMock(TcpConnection::class);
        $tcp->method('getRemoteIp')->willReturn('203.0.113.35');

        $connection = new Connection($tcp);
        ConnectionPool::getInstance()->add($connection);
        $this->pooledIds[] = $connection->getId();

        return $connection;
    }

    /**
     * @return array<string, array{0: callable(): ?array, 1: bool}>
     *         runtime auth-state script => expected verdict (live on HTTP ⇒ live on WS).
     *         (State shape: array{status: ?string, tokensNotValidAfter: int}|null.)
     *
     * The state is built by a CLOSURE evaluated at test-run time, never a
     * frozen dataset array: a provider carrying an absolute `time() + 10`
     * watermark goes stale under paraunit whenever the gap between dataset
     * collection and the body's token mint exceeds the cushion — the token's
     * `iat` then post-dates the frozen watermark, M-1 correctly stops
     * revoking, and the row flips (measured red on CI run 40969698844,
     * attempt 1 of this very lane — the cure keeps watermark-vs-iat inside
     * one second deterministically, at any queue delay).
     */
    public static function livenessMatrix(): array
    {
        return [
            'active, no watermark' => [
                static fn(): array => ['status' => 'active', 'tokensNotValidAfter' => 0],
                true,
            ],
            'disabled' => [
                static fn(): array => ['status' => 'disabled', 'tokensNotValidAfter' => 0],
                false,
            ],
            // H-1: row gone => getAuthState null => status null => reject.
            'deleted (no row)' => [
                static fn(): null => null,
                false,
            ],
            // M-1: watermark evaluated the same instant as the token mint.
            'revoked watermark' => [
                static fn(): array => ['status' => 'active', 'tokensNotValidAfter' => time() + 10],
                false,
            ],
        ];
    }

    /**
     * THE cure, per state: with the AuthManager seam wired (the resident
     * :8097 path), the handshake verdict equals the HTTP verdict. On the
     * pre-cure middleware this file's constructor seam silently arrived null
     * (PHP tolerates the extra argument), the disabled/deleted/revoked rows
     * authenticated, and every expect-false row ran RED — the measured
     * red-on-parent for M35.
     */
    #[DataProvider('livenessMatrix')]
    public function testHttpAndWsHandshakeVerdictsMatchOverTheLivenessMatrix(
        callable $stateScript,
        bool $expectLive
    ): void {
        $manager = $this->manager($stateScript());
        $token = $this->jwt()->createAccessToken('user-m35');

        // HTTP side of the parity: the law itself.
        $httpLive = $manager->validateAccessToken($token) !== null;
        self::assertSame($expectLive, $httpLive, 'the matrix must describe AuthManager honestly');

        // WS side: same manager, same token, handshake gate.
        $connection = $this->wrap();
        $middleware = new SyncPlayAuthMiddleware(self::SECRET, true, $manager);

        $wsLive = $middleware->authenticateConnection($connection, $token);

        self::assertSame($httpLive, $wsLive, 'WS handshake must diverge from HTTP never');
        self::assertSame($expectLive, $connection->isAuthenticated());
        self::assertSame($expectLive ? 'user-m35' : null, $connection->getUserId());
    }

    /**
     * Deleted-account exploitation narrative, frozen as a test: the H-1 row.
     * Kept as its own case so the red-on-parent signature is unambiguous
     * ("a purged user still authenticated the handshake").
     */
    public function testHandshakeRefusesTokenOfDeletedAccountWhenLivenessSeamIsWired(): void
    {
        $connection = $this->wrap();
        $middleware = new SyncPlayAuthMiddleware(self::SECRET, true, $this->manager(null));

        self::assertFalse(
            $middleware->authenticateConnection($connection, $this->jwt()->createAccessToken('user-m35')),
            'a deleted account must not authenticate :8097 for its token TTL',
        );
        self::assertFalse($connection->isAuthenticated());
        self::assertNull($connection->getUserId());
    }

    /**
     * Uniform-refusal law: a liveness refusal is observably IDENTICAL to an
     * invalid-token refusal at the gate contract (false + untouched wrapper) —
     * the wired reject path in WebSocketServer::onWebSocketConnect() is the
     * single shared false→pre-101-close branch. No new wire codes, no new
     * close vocabulary.
     */
    public function testLivenessRefusalIsIndistinguishableFromInvalidTokenRefusal(): void
    {
        $manager = $this->manager(['status' => 'active', 'tokensNotValidAfter' => time() + 10]);
        $middleware = new SyncPlayAuthMiddleware(self::SECRET, true, $manager);

        $revoked = $this->wrap();
        $bogus = $this->wrap();

        $revokedVerdict = $middleware->authenticateConnection($revoked, $this->jwt()->createAccessToken('user-m35'));
        $bogusVerdict = $middleware->authenticateConnection($bogus, 'not-even-a-jwt');

        self::assertFalse($revokedVerdict);
        self::assertFalse($bogusVerdict);
        self::assertSame($revoked->isAuthenticated(), $bogus->isAuthenticated());
        self::assertSame($revoked->getUserId(), $bogus->getUserId());
    }

    /**
     * Control kept inside the parity file: the refusal is keyed on LIVENESS,
     * not on the user — the identical credential opens the gate the moment the
     * account is live again (admin re-activation), mirroring HTTP's 5s-cached
     * revival behavior rather than inventing a stricter bar.
     */
    public function testActiveIdentityWithValidTokenStillAuthenticatesThroughTheSeam(): void
    {
        $connection = $this->wrap();
        $middleware = new SyncPlayAuthMiddleware(
            self::SECRET,
            true,
            $this->manager(['status' => 'active', 'tokensNotValidAfter' => 0]),
        );

        self::assertTrue($middleware->authenticateConnection($connection, $this->jwt()->createAccessToken('user-m35')));
        self::assertTrue($connection->isAuthenticated());
        self::assertSame('user-m35', $connection->getUserId());
    }

    /**
     * auth-025 tick pins: the seam answer is not handshake-frozen. A live
     * socket is re-asked the VERY question the handshake asked
     * (AuthManager::validateAccessToken, 5s-cached account state) on every
     * 30s ping tick — the middleware answers through
     * {@see SyncPlayAuthMiddleware::revalidateConnection()}, and the server's
     * tick loop enforces the verdict with the standard reaper teardown.
     *
     * The identity flip is scripted at the seam (by-ref flag on a mocked
     * AuthManager): the real 5s account-state cache cannot be observed
     * expiring inside a unit test; the cache law itself is pinned by the
     * AuthManager state-cache suite. The handshake's own crypto + access-type
     * law still runs for real through the middleware's JwtHandler here.
     */
    public function testMiddlewareRevalidationRefusesAfterMidSocketRevocation(): void
    {
        $revoked = false;
        $connection = $this->wrap();
        $middleware = new SyncPlayAuthMiddleware(
            self::SECRET,
            true,
            $this->revocationScriptedManager($revoked),
        );

        $token = $this->jwt()->createAccessToken('user-m35');
        self::assertTrue($middleware->authenticateConnection($connection, $token));

        // Still live at the first tick: the same seam that admitted the
        // handshake answers live, so the socket stays open.
        self::assertTrue($middleware->revalidateConnection($connection));

        // Mid-socket revocation (watermark bump / disable / delete — every
        // one lands as null from validateAccessToken): the next tick refuses.
        $revoked = true;
        self::assertFalse($middleware->revalidateConnection($connection));
    }

    /**
     * revalidateConnection is inert-by-law for sockets it never admitted: a
     * wrapper authenticated outside this middleware carries no stashed
     * credential, and an unwired seam (authManager null, the dev/test shape
     * every sibling suite builds) has nothing to ask. Neither may be closed
     * by the tick — this is the direct-setAuthenticated path the whole WS
     * test family relies on.
     */
    public function testRevalidationIsInertWithoutAStashedCredentialOrSeam(): void
    {
        $revoked = true; // would refuse — IF there were a credential to ask about
        $connection = $this->wrap();
        $connection->setAuthenticated(true, 'user-no-credential');

        $withSeam = new SyncPlayAuthMiddleware(self::SECRET, true, $this->revocationScriptedManager($revoked));
        self::assertTrue($withSeam->revalidateConnection($connection));

        $withoutSeam = new SyncPlayAuthMiddleware(self::SECRET, true, null);
        self::assertTrue($withoutSeam->revalidateConnection($connection));
    }

    /**
     * MINOR-1 (r1 verdict): the fail-closed catch arm of revalidateConnection
     * has teeth. A seam that THROWS mid-tick — a dependency error, not a
     * revocation verdict — must be treated as refusal (false) so the server
     * reaps the socket, and must never unwind the caller's timer callback (an
     * escaping exception takes the whole :8097 worker down with it).
     *
     * The credential is stashed by a genuinely admitted handshake (the
     * auth-025 set path), so revalidation has something to re-ask about; the
     * revalidation seam is then a double whose validateAccessToken throws.
     * Mutation proof for M1: flipping the catch arm to return true (fail-OPEN)
     * reddens this test.
     */
    public function testRevalidationFailsClosedWhenTheAuthSeamThrows(): void
    {
        // Precondition: a live handshake through the real seam admits the
        // socket and stashes its credential for the tick.
        $connection = $this->wrap();
        $admitting = new SyncPlayAuthMiddleware(
            self::SECRET,
            true,
            $this->manager(['status' => 'active', 'tokensNotValidAfter' => 0]),
        );
        self::assertTrue(
            $admitting->authenticateConnection($connection, $this->jwt()->createAccessToken('user-m35')),
            'precondition: the handshake must admit (and stash) before the throwing tick is meaningful',
        );

        // Mid-tick: the seam itself blows up (DB gone, crypto dependency error
        // — anything throwing), which is NOT a live verdict.
        $throwing = $this->createMock(AuthManager::class);
        $throwing->method('validateAccessToken')
            ->willThrowException(new \RuntimeException('seam exploded under the tick'));

        $middleware = new SyncPlayAuthMiddleware(self::SECRET, true, $throwing);

        self::assertFalse(
            $middleware->revalidateConnection($connection),
            'a throwing revalidation seam must fail closed (refusal), never fail open',
        );
    }

    /**
     * The full tick law end-to-end: a live identity rides the tick (pinged,
     * group intact); a revoked identity is force-closed on the next tick WITH
     * the standard reaper teardown — pool removal + socket close + SyncPlay
     * vacate (the ghost-member law shared with R16-02) — zero new wire
     * vocabulary.
     */
    public function testMidSocketRevocationClosesOnThePingTickWithStandardTeardown(): void
    {
        $revoked = false;
        $handler = new MessageHandler(ConnectionPool::getInstance());
        $syncPlay = new SyncPlayManager();
        $syncPlay->initialize($handler);

        $server = new WebSocketServer(
            ['host' => '0.0.0.0', 'port' => 8097, 'jwt_secret' => self::SECRET],
            $handler,
            null,
            $this->revocationScriptedManager($revoked),
        );
        $server->setSyncPlayManager($syncPlay);

        $closed = false;
        $tcp = $this->createMock(TcpConnection::class);
        $tcp->method('getRemoteIp')->willReturn('203.0.113.35');
        $tcp->method('close')->willReturnCallback(function () use (&$closed): void {
            $closed = true;
        });

        $server->onConnect($tcp);
        $server->onWebSocketConnect($tcp, $this->bearerHandshake($this->jwt()->createAccessToken('user-m35')));

        $pooled = ConnectionPool::getInstance()->all();
        self::assertCount(1, $pooled);
        $connection = $pooled[0];
        self::assertInstanceOf(Connection::class, $connection);
        self::assertTrue($connection->isAuthenticated(), 'bearer handshake authenticates through the seam');

        $created = $syncPlay->createGroup('Tick Group', null, 'tick_member', 'Host', $connection->getId());
        self::assertTrue($created['success']);

        // Tick 1 — still live: survives, gets pinged, membership intact.
        $server->pingConnections(2);
        self::assertSame(1, ConnectionPool::getInstance()->count());
        self::assertSame(1, $connection->getPendingPings());
        self::assertNotNull($syncPlay->getMemberGroup('tick_member'), 'a live identity is not vacated');

        // Tick 2 — revoked since: the auth arm reaps BEFORE any ping is sent.
        $revoked = true;
        $server->pingConnections(2);

        self::assertSame(0, ConnectionPool::getInstance()->count(), 'revoked socket must leave the pool on the tick');
        self::assertTrue($closed, 'revoked socket must be closed');
        self::assertNull($syncPlay->getMemberGroup('tick_member'), 'standard teardown: the member vacates');
        self::assertSame([], $syncPlay->listGroups(), 'the emptied group is deleted');
    }

    /**
     * Seam scripted at the AuthManager boundary (mock).
     *
     * @param bool $revoked by-ref flip: live until the test flips it
     */
    private function revocationScriptedManager(bool &$revoked): AuthManager
    {
        $manager = $this->createMock(AuthManager::class);
        $manager->method('validateAccessToken')
            ->willReturnCallback(static function () use (&$revoked): ?array {
                return $revoked
                    ? null
                    : ['user_id' => 'user-m35', 'expires_at' => time() + 900];
            });

        return $manager;
    }

    private function bearerHandshake(string $token): Request
    {
        $raw = "GET /syncplay HTTP/1.1\r\n"
            . "Host: localhost\r\n"
            . "Upgrade: websocket\r\n"
            . "Connection: Upgrade\r\n"
            . "Sec-WebSocket-Key: dGhlIHNhbXBsZSBub25jZQ==\r\n"
            . "Sec-WebSocket-Version: 13\r\n"
            . "Sec-WebSocket-Protocol: bearer, " . $token . "\r\n";

        return new Request($raw . "\r\n");
    }
}
