<?php

namespace Phlix\Tests\Unit\Server\WebSocket;

use PHPUnit\Framework\TestCase;
use Phlix\Server\WebSocket\Connection;
use Phlix\Server\WebSocket\ConnectionPool;
use Phlix\Server\WebSocket\MessageHandler;
use Phlix\Server\WebSocket\WebSocketServer;
use Phlix\Session\SyncPlay\SyncPlayManager;
use Phlix\Stats\Metrics\MetricsCollector;
use Phlix\Stats\Metrics\MetricsRegistry;
use Workerman\Connection\TcpConnection;

/**
 * Unit tests for WebSocketServer and SyncPlayManager initialization.
 */
class WebSocketServerTest extends TestCase
{
    /** @var array<int, \Workerman\Worker> */
    private array $savedWorkers = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // S266: snapshot the process-global Worker registry. WebSocketServer's
        // constructor registers a fallback Worker on every un-injected
        // construction, and this file's listener test registers a named one —
        // a leaked Worker is what made Workerman\Timer::add() order-dependent
        // for the six LiveTv/Relay cases across the estate (±6 skips).
        $this->savedWorkers = \Workerman\Worker::getAllWorkers();
        // Clear the connection pool singleton between tests
        ConnectionPool::getInstance()->clear();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $workers = new \ReflectionProperty(\Workerman\Worker::class, 'workers');
        $workers->setValue(null, $this->savedWorkers);
        parent::tearDown();
    }

    public function testCanConstructWithConfig(): void
    {
        $config = [
            'host' => '0.0.0.0',
            'port' => 8097,
        ];

        $server = new WebSocketServer($config);

        $this->assertInstanceOf(WebSocketServer::class, $server);
        $this->assertInstanceOf(MessageHandler::class, $server->getHandler());
    }

    public function testCanConstructWithInjectedMessageHandler(): void
    {
        $config = [
            'host' => '0.0.0.0',
            'port' => 8097,
        ];

        $pool = ConnectionPool::getInstance();
        $customHandler = new MessageHandler($pool);

        $server = new WebSocketServer($config, $customHandler);

        $this->assertSame($customHandler, $server->getHandler());
    }

    public function testCanSetSyncPlayManager(): void
    {
        $config = [
            'host' => '0.0.0.0',
            'port' => 8097,
        ];

        $server = new WebSocketServer($config);
        $syncPlayManager = new SyncPlayManager();

        // setSyncPlayManager should not throw
        $this->expectNotToPerformAssertions();
        $server->setSyncPlayManager($syncPlayManager);
    }

    public function testSyncPlayManagerCanBeInitializedWithMessageHandler(): void
    {
        $pool = ConnectionPool::getInstance();
        $handler = new MessageHandler($pool);
        $syncPlayManager = new SyncPlayManager();

        // Initialize should not throw
        $syncPlayManager->initialize($handler);

        // getStats should return valid stats after initialization
        $stats = $syncPlayManager->getStats();
        $this->assertArrayHasKey('total_groups', $stats);
        $this->assertArrayHasKey('total_members', $stats);
        $this->assertArrayHasKey('time_sync_status', $stats);
        $this->assertEquals(0, $stats['total_groups']);
        $this->assertEquals(0, $stats['total_members']);
    }

    public function testSyncPlayManagerGroupOperations(): void
    {
        $pool = ConnectionPool::getInstance();
        $handler = new MessageHandler($pool);
        $syncPlayManager = new SyncPlayManager();
        $syncPlayManager->initialize($handler);

        // Create a group
        $result = $syncPlayManager->createGroup('Test Group', null, 'member_1', 'Host User');
        $this->assertTrue($result['success']);
        $this->assertArrayHasKey('group', $result);

        /** @var string $groupId */
        $groupId = $result['group']['group_id'];

        // Get group state
        $state = $syncPlayManager->getGroupState($groupId);
        $this->assertNotNull($state);
        $this->assertEquals('Test Group', $state['group_name']);

        // Cleanup stale groups (none should be stale)
        $removed = $syncPlayManager->cleanupStaleGroups(3600);
        $this->assertEquals(0, $removed);
    }

    public function testSyncPlayManagerJoinAndLeaveGroup(): void
    {
        $pool = ConnectionPool::getInstance();
        $handler = new MessageHandler($pool);
        $syncPlayManager = new SyncPlayManager();
        $syncPlayManager->initialize($handler);

        // Create a group
        $result = $syncPlayManager->createGroup('Join Test Group', null, 'host_1', 'Host');
        $this->assertTrue($result['success']);
        /** @var string $groupId */
        $groupId = $result['group']['group_id'];

        // Join the group
        $joinResult = $syncPlayManager->joinGroup($groupId, 'member_2', 'Guest User');
        $this->assertTrue($joinResult['success']);

        // List groups
        $groups = $syncPlayManager->listGroups();
        $this->assertCount(1, $groups);
        $this->assertEquals('Join Test Group', $groups[0]['name']);
        $this->assertEquals(2, $groups[0]['member_count']);

        // Leave the group
        $leaveResult = $syncPlayManager->leaveGroup('member_2');
        $this->assertTrue($leaveResult['success']);

        // List groups again - should still have 1 group with 1 member
        $groups = $syncPlayManager->listGroups();
        $this->assertCount(1, $groups);
        $this->assertEquals(1, $groups[0]['member_count']);
    }

    public function testSyncPlayManagerGetTimeSync(): void
    {
        $syncPlayManager = new SyncPlayManager();
        $timeSync = $syncPlayManager->getTimeSync();

        $this->assertInstanceOf(\Phlix\Session\SyncPlay\TimeSync::class, $timeSync);
    }

    public function testSyncPlayManagerGetMemberGroup(): void
    {
        $pool = ConnectionPool::getInstance();
        $handler = new MessageHandler($pool);
        $syncPlayManager = new SyncPlayManager();
        $syncPlayManager->initialize($handler);

        // Member not in any group
        $this->assertNull($syncPlayManager->getMemberGroup('unknown_member'));

        // Create group and add member
        $result = $syncPlayManager->createGroup('Member Test Group', null, 'member_x', 'Member X');
        $this->assertTrue($result['success']);
        $groupId = $result['group']['group_id'];

        $this->assertEquals($groupId, $syncPlayManager->getMemberGroup('member_x'));
    }

    /**
     * Regression guard for the dual-entrypoint bug: when a listening worker is
     * injected (as `start.php` does with its real :8097 worker), the
     * connection-lifecycle callbacks — and critically `onWebSocketPong`, which
     * the Websocket protocol resolves via `$connection->worker->onWebSocketPong`
     * — MUST bind to that exact injected worker instance, not to a throwaway
     * internal worker that never listens. Previously they bound to an internal
     * worker created after `Worker::runAll()`, so in production the pool was
     * never populated and pongs never reached `recordPong()` (S-F28 dead).
     */
    public function testCallbacksBindToInjectedListeningWorker(): void
    {
        $listener = new \Workerman\Worker('websocket://0.0.0.0:8097');
        // Simulate start.php owning the worker lifecycle.
        $listener->onWorkerStart = static function (): void {
        };

        $server = new WebSocketServer(['host' => '0.0.0.0', 'port' => 8097], null, $listener);

        // The server must be wired to the SAME instance that accepts connections.
        $this->assertSame($listener, $server->getWorker());

        // All connection-lifecycle callbacks live on the injected listener.
        $this->assertSame([$server, 'onConnect'], $listener->onConnect);
        $this->assertSame([$server, 'onMessage'], $listener->onMessage);
        $this->assertSame([$server, 'onClose'], $listener->onClose);
        $this->assertSame([$server, 'onError'], $listener->onError);

        // SV-4.7: the handshake-stage auth hook must also bind to the accepting
        // worker (the Websocket protocol resolves it via
        // `$connection->worker->onWebSocketConnect`); otherwise handshake auth
        // never runs in the resident path.
        $this->assertSame([$server, 'onWebSocketConnect'], $listener->onWebSocketConnect);

        // The load-bearing one: the pong handler must resolve off the accepting
        // worker, so it must be bound on the injected listener. S306: read via
        // Reflection because the property is created dynamically at bind time —
        // neither PHPStan (which needed the old inline ignore) nor Psalm models
        // it, and reflection both resolves it and fails loudly when missing.
        $pongProperty = (new \ReflectionObject($listener))->getProperty('onWebSocketPong');
        $this->assertSame([$server, 'onWebSocketPong'], $pongProperty->getValue($listener));

        // The injected caller-owned onWorkerStart must NOT be clobbered — the
        // resident path owns that lifecycle and calls onStart() itself.
        $this->assertNotSame([$server, 'onStart'], $listener->onWorkerStart);
    }

    /**
     * The stale-connection reaper, stale-group reaper, the S-F28
     * application-level ping timer, and the liveness heartbeat must all
     * register when the Workerman Timer class is available. (Previously a
     * `function_exists('Workerman\Timer')` guard — always false because Timer
     * is a class — meant none of them ever armed; the WebSocketServer
     * constructor creates a Worker so Timer::add is usable here.)
     *
     * S-server-stream-10 (2026-12-04): pin rotated 3 -> 4. The fourth timer
     * (LIVENESS_HEARTBEAT_SECONDS, added by 9c103a91 [S-server-once-27]) was
     * PRE-EXISTING foreign origin drift already red at the tip when this test
     * was measured; the drift's own commit is rewrite-forbidden, so the
     * rotation rides the first lawful carrier and owes its own ledger row.
     */
    public function testOnStartRegistersReaperAndPingTimers(): void
    {
        $config = [
            'host' => '0.0.0.0',
            'port' => 8097,
            'stale_connection_timeout' => 300,
            'stale_group_timeout' => 3600,
        ];

        $server = new WebSocketServer($config);
        $server->setSyncPlayManager(new SyncPlayManager());

        $before = $this->workermanTimerCount();
        $server->onStart();
        $after = $this->workermanTimerCount();

        // Exactly four timers are armed: stale-connection reaper, stale-group
        // reaper, the application-level ping timer, and the liveness heartbeat.
        $this->assertSame(
            4,
            $after - $before,
            'onStart must arm the stale-connection reaper, stale-group reaper, ping, and liveness heartbeat timers',
        );
    }

    /**
     * A half-open socket (peer silently gone) does not answer server pings, so
     * after the non-response limit is reached the ping sweep must close and
     * reap the connection within the ping window (S-F28).
     */
    public function testPingSweepReapsNonRespondingConnection(): void
    {
        $server = new WebSocketServer(['host' => '0.0.0.0', 'port' => 8097]);

        $tcp = $this->createMock(TcpConnection::class);
        $wsConnection = new Connection($tcp);
        $pool = ConnectionPool::getInstance();
        $pool->add($wsConnection);

        // Non-response limit 2: the peer never pongs, so the third sweep reaps it.
        $server->pingConnections(2);
        $this->assertSame(1, $pool->count());
        $this->assertSame(1, $wsConnection->getPendingPings());

        $server->pingConnections(2);
        $this->assertSame(1, $pool->count());
        $this->assertSame(2, $wsConnection->getPendingPings());

        $server->pingConnections(2);
        $this->assertSame(0, $pool->count(), 'a peer that misses the ping limit must be reaped');
    }

    /**
     * A connection that answers pings (pong received) has its outstanding-ping
     * count reset each sweep and must never be reaped.
     */
    public function testRespondingConnectionIsNeverReaped(): void
    {
        $server = new WebSocketServer(['host' => '0.0.0.0', 'port' => 8097]);

        $tcp = $this->createMock(TcpConnection::class);
        $wsConnection = new Connection($tcp);
        $pool = ConnectionPool::getInstance();
        $pool->add($wsConnection);

        for ($i = 0; $i < 5; $i++) {
            $server->pingConnections(2);
            $server->onWebSocketPong($tcp, '');
        }

        $this->assertSame(1, $pool->count(), 'a connection answering pings must survive');
        $this->assertSame(0, $wsConnection->getPendingPings());
    }

    /**
     * Counts the currently registered Workerman timers via the protected static
     * status registry (SIGALRM-scheduler path used under PHPUnit).
     */
    private function workermanTimerCount(): int
    {
        $prop = new \ReflectionProperty(\Workerman\Timer::class, 'status');
        /** @var array<int, bool> $status */
        $status = $prop->getValue();

        return count($status);
    }

    public function testTouchActiveConnectionsRecordsLiveConnectionBytes(): void
    {
        $registry = new MetricsRegistry();
        $collector = new MetricsCollector($registry, true, static fn (): int => 1_725_000_000);

        $server = new WebSocketServer(['host' => '0.0.0.0', 'port' => 8097]);
        $server->setMetricsCollector($collector);

        $tcp = $this->createMock(TcpConnection::class);
        $tcp->method('getRemoteIp')->willReturn('127.0.0.1');
        $tcp->bytesRead = 1234;
        $tcp->bytesWritten = 5678;

        // Drive the real lifecycle: onConnect pools the connection at TCP-accept,
        // then onWebSocketConnect opens its S2 metrics record at the WS handshake.
        // Only opened/upgraded connections are touched by the timer — a bare-TCP
        // peer that never upgrades is intentionally skipped (no phantom kind=http
        // row; see WsMetricsRemoteIpTest::testNeverUpgraded...).
        $server->onConnect($tcp);
        $server->onWebSocketConnect(
            $tcp,
            new \Workerman\Protocols\Http\Request("GET / HTTP/1.1\r\nHost: localhost\r\n\r\n"),
        );

        $wsConnection = ConnectionPool::getInstance()->getByObjectId($tcp);
        self::assertInstanceOf(Connection::class, $wsConnection);

        // Between flushes the touch timer calls this; the live connection's current
        // cumulative bytes must land in the registry (previously stayed a zero row
        // until close, then were deleted before any flush persisted them).
        $server->touchActiveConnections();

        $snapshot = $registry->snapshotConnections();
        $this->assertArrayHasKey($wsConnection->getId(), $snapshot);
        $this->assertSame(1234, $snapshot[$wsConnection->getId()]['bytes_in']);
        $this->assertSame(5678, $snapshot[$wsConnection->getId()]['bytes_out']);
    }

    public function testTouchActiveConnectionsIsNoOpWithoutCollector(): void
    {
        $server = new WebSocketServer(['host' => '0.0.0.0', 'port' => 8097]);

        $tcp = $this->createMock(TcpConnection::class);
        ConnectionPool::getInstance()->add(new Connection($tcp));

        // No collector wired -> must not throw / dereference null.
        $this->expectNotToPerformAssertions();
        $server->touchActiveConnections();
    }
}
