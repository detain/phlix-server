<?php

namespace Phlix\Tests\Unit\Server\WebSocket;

use PHPUnit\Framework\TestCase;
use Phlix\Server\WebSocket\Connection;
use Phlix\Server\WebSocket\ConnectionPool;
use Phlix\Server\WebSocket\ConnectionInterface;
use Workerman\Connection\TcpConnection;

/**
 * Unit tests for ConnectionPool class.
 */
class ConnectionPoolTest extends TestCase
{
    public function testCanGetInstance(): void
    {
        $pool = ConnectionPool::getInstance();
        $this->assertInstanceOf(ConnectionPool::class, $pool);
    }

    public function testCanAddAndRemoveConnection(): void
    {
        $pool = ConnectionPool::getInstance();
        $pool->clear();

        // Create mock connection
        $connection = $this->createMockConnection('test-1');
        $pool->add($connection);

        $this->assertEquals(1, $pool->count());
        $this->assertNotNull($pool->get('test-1'));

        $pool->remove('test-1');
        $this->assertEquals(0, $pool->count());
    }

    public function testCanFindByUserId(): void
    {
        $pool = ConnectionPool::getInstance();
        $pool->clear();

        $conn1 = $this->createMockConnection('conn-1');
        $conn1->setUserId('user-1');
        $pool->add($conn1);

        $conn2 = $this->createMockConnection('conn-2');
        $conn2->setUserId('user-2');
        $pool->add($conn2);

        $found = $pool->findByUserId('user-1');
        $this->assertCount(1, $found);
        $this->assertEquals('conn-1', $found[0]->getId());
    }

    /**
     * S-auth-29 (phlix-server-auth-054) acceptance pin: after an id-reuse
     * takeover, the retired wrapper's late id-based teardown must not evict
     * the replacement session that now owns the slot.
     */
    public function testLateRemoveOfRetiredWrapperLeavesReplacementRegistered(): void
    {
        $pool = ConnectionPool::getInstance();
        $pool->clear();

        $retired = $this->createMockConnection('reused-1');
        $retired->setUserId('user-old');
        $pool->add($retired);

        $replacement = $this->createMockConnection('reused-1');
        $replacement->setUserId('user-new');
        $pool->add($replacement);

        $pool->remove('reused-1', $retired);

        $this->assertSame(1, $pool->count());
        $this->assertSame($replacement, $pool->get('reused-1'));
        $this->assertSame([$replacement], $pool->findByUserId('user-new'));
        $this->assertSame([], $pool->findByUserId('user-old'));
    }

    /**
     * A remove() whose expected connection matches the occupant evicts the
     * entry normally — the gate must not turn every removal into a no-op.
     */
    public function testRemoveWithMatchingIdentityEvictsConnection(): void
    {
        $pool = ConnectionPool::getInstance();
        $pool->clear();

        $connection = $this->createMockConnection('matched-1');
        $pool->add($connection);

        $pool->remove('matched-1', $connection);

        $this->assertSame(0, $pool->count());
        $this->assertNull($pool->get('matched-1'));
    }

    /**
     * The legacy id-only arm keeps its documented contract: whatever occupies
     * the slot goes, even after an id-reuse takeover.
     */
    public function testIdOnlyRemoveKeepsLegacyByIdEviction(): void
    {
        $pool = ConnectionPool::getInstance();
        $pool->clear();

        $retired = $this->createMockConnection('legacy-1');
        $pool->add($retired);
        $replacement = $this->createMockConnection('legacy-1');
        $pool->add($replacement);

        $pool->remove('legacy-1');

        $this->assertSame(0, $pool->count());
        $this->assertNull($pool->get('legacy-1'));
    }

    /**
     * A real Connection evicted with its matching identity also unlinks every
     * derived index (object-id / user / session), so no lookup path keeps
     * handing out the closed wrapper.
     */
    public function testIdentityMatchedRemoveOfRealConnectionEvictsDerivedIndexes(): void
    {
        $pool = ConnectionPool::getInstance();
        $pool->clear();

        $tcp = $this->createMock(TcpConnection::class);
        $connection = new Connection($tcp);
        $connection->setAuthenticated(true, 'user-real');
        $connection->setSessionId('session-real');
        $pool->add($connection);

        $this->assertNotNull($pool->getByObjectId($tcp));
        $this->assertCount(1, $pool->findByUserId('user-real'));

        $pool->remove($connection->getId(), $connection);

        $this->assertSame(0, $pool->count());
        $this->assertNull($pool->getByObjectId($tcp));
        $this->assertSame([], $pool->findByUserId('user-real'));
        $this->assertSame([], $pool->findBySessionId('session-real'));
    }

    /**
     * When add() takes over a reused id, the retired incumbent must be
     * unlinked from every derived index (identity-gated) while the live
     * replacement stays fully indexed.
     */
    public function testAddCollisionOnReusedIdPurgesRetiredIncumbentEntries(): void
    {
        $pool = ConnectionPool::getInstance();
        $pool->clear();

        $tcpOld = $this->createMock(TcpConnection::class);
        $retired = new Connection($tcpOld);
        $retired->setAuthenticated(true, 'user-old');
        $retired->setSessionId('session-old');
        $pool->add($retired);
        $retiredId = $retired->getId();

        $tcpNew = $this->createMock(TcpConnection::class);
        // Forces the collision the pool must survive: the replacement wrapper
        // carries the retiring one's id (microsecond object-id + uniqid()
        // collision in production, explicit here).
        $replacement = new class ($tcpNew) extends Connection {
            public string $forcedId = '';

            #[\Override]
            public function getId(): string
            {
                return $this->forcedId;
            }
        };
        $replacement->forcedId = $retiredId;
        $replacement->setAuthenticated(true, 'user-new');
        $replacement->setSessionId('session-new');
        $pool->add($replacement);

        $this->assertSame(1, $pool->count());
        $this->assertSame($replacement, $pool->get($retiredId));
        $this->assertSame([], $pool->findByUserId('user-old'));
        $this->assertSame([], $pool->findBySessionId('session-old'));
        $this->assertNull($pool->getByObjectId($tcpOld));
        $this->assertSame([$replacement], $pool->findByUserId('user-new'));
        $this->assertSame($replacement, $pool->getByObjectId($tcpNew));
    }

    /**
     * Creates a mock connection for testing.
     *
     * The named double (rather than the bare {@see ConnectionInterface}) is
     * returned so callers can drive its `setUserId()` test helper, which is
     * not part of the production interface contract.
     *
     * @param string $id The connection ID
     */
    private function createMockConnection(string $id): ConnectionPoolTestConnection
    {
        return new ConnectionPoolTestConnection($id);
    }
}

/**
 * In-memory {@see ConnectionInterface} double for {@see ConnectionPoolTest}.
 *
 * Exposes a `setUserId()` helper (not on the production interface) so
 * findByUserId() can be exercised directly.
 *
 * @internal For testing only
 */
class ConnectionPoolTestConnection implements ConnectionInterface
{
    private string $id;
    private ?string $userId = null;
    private ?string $sessionId = null;
    private bool $authenticated = false;
    private int $lastActivity;
    /** @var array<string, mixed> */
    private array $sessionData = [];

    public function __construct(string $id)
    {
        $this->id = $id;
        $this->lastActivity = time();
    }

    #[\Override]
    public function getId(): string
    {
        return $this->id;
    }
    #[\Override]
    public function getUserId(): ?string
    {
        return $this->userId;
    }
    public function setUserId(?string $userId): void
    {
        $this->userId = $userId;
    }
    #[\Override]
    public function getSessionId(): ?string
    {
        return $this->sessionId;
    }
    #[\Override]
    public function setSessionId(?string $sessionId): void
    {
        $this->sessionId = $sessionId;
    }
    #[\Override]
    public function isAuthenticated(): bool
    {
        return $this->authenticated;
    }
    #[\Override]
    public function setAuthenticated(bool $authenticated, ?string $userId = null): void
    {
        $this->authenticated = $authenticated;
        $this->userId = $userId;
    }
    #[\Override]
    public function getLastActivity(): int
    {
        return $this->lastActivity;
    }
    #[\Override]
    public function send(string|array $data): bool
    {
        return true;
    }
    #[\Override]
    public function close(): void
    {
    }
    #[\Override]
    public function sendMessage(string $type, array $data = []): void
    {
    }
    #[\Override]
    public function updateActivity(): void
    {
        $this->lastActivity = time();
    }
    #[\Override]
    public function set(string $key, mixed $value): void
    {
        $this->sessionData[$key] = $value;
    }
    #[\Override]
    public function get(string $key, mixed $default = null): mixed
    {
        return $this->sessionData[$key] ?? $default;
    }
    #[\Override]
    public function has(string $key): bool
    {
        return isset($this->sessionData[$key]);
    }
    #[\Override]
    public function remove(string $key): void
    {
        unset($this->sessionData[$key]);
    }

    /**
     * @return array<string, mixed>
     */
    #[\Override]
    public function getAll(): array
    {
        return $this->sessionData;
    }
}
