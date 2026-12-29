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
use Phlix\Server\WebSocket\SyncPlayAuthMiddleware;
use Workerman\Connection\TcpConnection;

/**
 * R17-02 pins: the WebSocket handshake gate accepts ONLY access tokens.
 *
 * JwtHandler::validateToken() verifies signature and expiry but is type-blind —
 * the refresh token (7-day TTL) is a signing-valid, unexpired credential. Before
 * this guard, a stolen refresh token — minted for the REST refresh rail only —
 * could authenticate a live SyncPlay WebSocket session for a full week. Both
 * live validation rails of SyncPlayAuthMiddleware — the handshake gate
 * {@see SyncPlayAuthMiddleware::authenticateConnection()} and the public
 * {@see SyncPlayAuthMiddleware::validateTokenStatic()} — demand
 * `type === 'access'`. (The deprecated TCP-accept rail that also carried the
 * guard was deleted with INFO-SERVER-32; its pin retired with it.)
 *
 * S-server-auth-02 (phlix-server-auth-003 HIGH) extends the family to the
 * AuthManager access rail: the same one-token-one-verification law is pinned
 * as a CALL COUNT — validateAccessToken() must decode + HMAC-verify exactly
 * once per request (pre-cure it verified twice via isAccessToken() +
 * validateToken()), and the access-type refusal still answers null on that
 * single pass.
 */
final class WsAccessTokenTypeTest extends TestCase
{
    private const SECRET = 'r17-02-test-secret-32-bytes-minimum!!';

    /** @var array<int, \Workerman\Worker> */
    private array $savedWorkers = [];

    /** @var list<string> temp log files minted by silentLogger(), removed in tearDown() */
    private array $mintedLogPaths = [];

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
        // Un-pool (remove() also un-indexes userId/sessionId), then the singleton
        // reset guarantees no cross-test residue under random execution order.
        foreach ($this->pooledIds as $id) {
            ConnectionPool::getInstance()->remove($id);
        }
        $this->pooledIds = [];
        ConnectionPool::getInstance()->clear();
        foreach ($this->mintedLogPaths as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }
        $this->mintedLogPaths = [];
        parent::tearDown();
    }

    private function middleware(bool $requireAuth = true): SyncPlayAuthMiddleware
    {
        return new SyncPlayAuthMiddleware(self::SECRET, $requireAuth);
    }

    private function accessJwt(string $userId = 'user-1'): string
    {
        return (new JwtHandler(self::SECRET))->createAccessToken($userId);
    }

    private function refreshJwt(string $userId = 'user-1'): string
    {
        return (new JwtHandler(self::SECRET))->createRefreshToken($userId);
    }

    /** @var list<string> wrapper ids to un-pool in tearDown (mirrors server lifecycle) */
    private array $pooledIds = [];

    /**
     * Build a pooled Connection wrapper, exactly as the live
     * WebSocketServer::onConnect() does before the handshake gate
     * authenticates it.
     */
    private function wrap(): Connection
    {
        $tcp = $this->createMock(TcpConnection::class);
        $tcp->method('getRemoteIp')->willReturn('203.0.113.9');

        $connection = new Connection($tcp);
        ConnectionPool::getInstance()->add($connection);
        $this->pooledIds[] = $connection->getId();

        return $connection;
    }

    /**
     * The wired handshake rail: a refresh token must NOT authenticate.
     */
    public function testAuthenticateConnectionRejectsRefreshToken(): void
    {
        $connection = $this->wrap();

        $ok = $this->middleware()->authenticateConnection($connection, $this->refreshJwt());

        self::assertFalse($ok, 'a refresh token must never authenticate the WS handshake');
        self::assertFalse($connection->isAuthenticated());
        self::assertNull($connection->getUserId());
    }

    /**
     * Control: the same subject with a real access token still authenticates —
     * the guard rejects the TYPE, not the user.
     */
    public function testAuthenticateConnectionStillAcceptsAccessToken(): void
    {
        $connection = $this->wrap();

        $ok = $this->middleware()->authenticateConnection($connection, $this->accessJwt());

        self::assertTrue($ok);
        self::assertTrue($connection->isAuthenticated());
        self::assertSame('user-1', $connection->getUserId());
    }

    /**
     * The static rail carries the identical law (it is public API; a caller must
     * not get a "valid" verdict for a refresh token here).
     */
    public function testValidateTokenStaticRejectsRefreshToken(): void
    {
        self::assertNull(
            SyncPlayAuthMiddleware::validateTokenStatic($this->refreshJwt(), self::SECRET),
            'validateTokenStatic must answer null for non-access tokens',
        );
        self::assertSame(
            ['sub' => 'user-1'],
            SyncPlayAuthMiddleware::validateTokenStatic($this->accessJwt(), self::SECRET),
        );
    }

    /**
     * S-server-auth-02 (phlix-server-auth-003 HIGH) — the count-up pin: the
     * HTTP access path decodes + HMAC-verifies the JWT EXACTLY ONCE per
     * authenticated request.
     *
     * Pre-cure, AuthManager::validateAccessToken() called isAccessToken() —
     * which runs the complete validateToken() (base64 + json_decode + HMAC)
     * internally — and then called validateToken() AGAIN for the payload, so
     * every authenticated request (HLS segments, thumbnails, polling: the
     * server's hottest path) paid the full parse/verify cost twice. The spy
     * handler counts every validateToken() pass the manager triggers:
     * 2 convictions at the parent commit, 1 from the cure onward. The
     * assertion ALSO keeps a future "re-add isAccessToken() for symmetry"
     * regression red.
     */
    public function testValidateAccessTokenVerifiesTheJwtExactlyOnce(): void
    {
        $spy = $this->countingJwt($calls);

        $info = $this->authManager($spy)->validateAccessToken($this->accessJwt('auth02-once-user'));

        self::assertIsArray($info, 'premise: a real access token still authenticates through the manager');
        self::assertSame('auth02-once-user', $info['user_id'] ?? null);
        self::assertSame(
            1,
            $calls,
            'phlix-server-auth-003: exactly one decode + HMAC verification per authenticated request',
        );
    }

    /**
     * S-server-auth-02 companion pin — the access-type law SURVIVES the
     * single-pass restructure: a signing-valid, unexpired REFRESH token is
     * refused by the manager (null, the same refusal contract the R17-02
     * header documents for every other rail), and the refusal rides the
     * single verification pass rather than a second full verify.
     *
     * Mutation tooth: stripping the isAccessPayload() arm from
     * validateAccessToken() lets the refresh payload fall through to the
     * account-liveness legs and AUTHENTICATES — this pin goes red.
     */
    public function testValidateAccessTokenRefusesRefreshTokenOnTheSinglePass(): void
    {
        $spy = $this->countingJwt($calls);

        self::assertNull(
            $this->authManager($spy)->validateAccessToken($this->refreshJwt('auth02-refuse-user')),
            'a refresh token must never authenticate the HTTP/WS access rail via AuthManager',
        );
        self::assertSame(
            1,
            $calls,
            'the type refusal must not cost an extra full verification pass',
        );
    }

    /**
     * A JwtHandler that records, by reference, every full validation pass it
     * performs for the AuthManager under test.
     *
     * @param-out int $calls
     */
    private function countingJwt(?int &$calls = null): JwtHandler
    {
        $calls = 0;

        return new class (self::SECRET, $calls) extends JwtHandler {
            /** @var int<0, max> */
            private int $count;

            public function __construct(string $secretKey, int &$calls)
            {
                parent::__construct($secretKey);
                $this->count = &$calls;
            }

            #[\Override]
            public function validateToken(string $token): ?array
            {
                $this->count++;

                return parent::validateToken($token);
            }
        };
    }

    /**
     * A minimal wired AuthManager: an active account behind a mocked
     * repository, the spy (or plain) JwtHandler under test, and silence
     * elsewhere — validateAccessToken()'s accept/refuse arms need nothing
     * more (no sid/profile claims are minted by the helpers above).
     */
    private function authManager(JwtHandler $jwt): AuthManager
    {
        $repo = $this->createMock(UserRepository::class);
        $repo->method('getAuthState')
            ->willReturn(['status' => 'active', 'tokensNotValidAfter' => 0]);

        return new AuthManager(
            $repo,
            $jwt,
            $this->createMock(AuditLogger::class),
            $this->silentLogger(),
        );
    }

    /**
     * Temp-file logger (mirrors the AuthManager test idiom): the constructor
     * requires a StructuredLogger or it lazily opens the shared AUTH channel.
     */
    private function silentLogger(): StructuredLogger
    {
        $path = sys_get_temp_dir() . '/phlix_wsauth02_' . uniqid() . '.log';
        $this->mintedLogPaths[] = $path;

        return new StructuredLogger('test', [
            'handlers' => [
                'stream' => [
                    'type' => 'stream',
                    'path' => $path,
                    'level' => 'debug',
                ],
            ],
        ]);
    }
}
