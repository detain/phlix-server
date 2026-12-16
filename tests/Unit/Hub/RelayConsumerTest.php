<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Hub;

use PHPUnit\Framework\TestCase;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Hub\HubClient;
use Phlix\Hub\RelayConfig;
use Phlix\Hub\RelayConsumer;
use Phlix\Hub\RelayIdentityResolver;
use Phlix\Hub\RelayMessageFramer;
use Phlix\Hub\RelayStateStore;
use Phlix\Hub\StoredEnrollment;
use Phlix\Shared\Relay\LivenessWindows;
use Phlix\Shared\Relay\RelayFrame;
use Phlix\Shared\Relay\RelayFrameType;
use Phlix\Shared\Relay\RelayHttpResponseChunk;
use InvalidArgumentException;
use RuntimeException;
use Workerman\Connection\AsyncTcpConnection;

/**
 * Fake AsyncTcpConnection for driving the relay state machine in tests.
 *
 * The real AsyncTcpConnection constructor only parses the address (no socket
 * is opened until connect()), so a subclass that overrides connect()/send()/
 * close() is a cheap, network-free test double that still exposes the real
 * public onConnect/onMessage/onClose/onError callback properties.
 */
class FakeRelayConnection extends AsyncTcpConnection
{
    /** @var list<string> Everything written via send(). */
    public array $sent = [];

    /** @var bool Whether connect() was called. */
    public bool $connected = false;

    /** @var bool Whether close() was called. */
    public bool $closed = false;

    /**
     * Controls what send() returns: defaults to true so every pre-existing
     * test keeps its original always-succeeds behavior; set to false to
     * simulate a DEAD/closing connection. (M2: a FULL send buffer is NOT this
     * flag — Workerman drops packets in that state, so the consumer gates on
     * the onBufferFull/onBufferDrain callbacks instead. Simulate saturation
     * with fireBufferFull()/fireBufferDrain(), leaving send() working.)
     */
    public bool $sendShouldSucceed = true;

    /** @var int Number of times pauseRecv() was called. */
    public int $pauseRecvCalls = 0;

    /** @var int Number of times resumeRecv() was called. */
    public int $resumeRecvCalls = 0;

    /**
     * Peer-reset semantics: once this many sends have been recorded, send()
     * returns false (like sendShouldSucceed) — lets a test let the first N
     * frames through and then kill the socket mid-stream (M2/R-1 regression).
     */
    public int $failSendAfter = PHP_INT_MAX;

    /**
     * Workerman's real write-failure semantics: a failed send destroys the
     * connection SYNCHRONOUSLY (destroy -> onClose fires inside send()).
     * When true and a send fails, close() (and thus the consumer's onClose
     * hook) runs before send() returns false. Default false keeps every
     * pre-existing test's plain false-return.
     */
    public bool $syncDestroyOnSendFail = false;

    /**
     * Observes each successful send with the running recorded-send count —
     * the seam to fire onBufferFull() SYNCHRONOUSLY inside a send (real
     * Workerman checks buffer watermarks inside send()), or flip a
     * failSendAfter-style death mid-stream.
     */
    public ?\Closure $afterSend = null;

    #[\Override]
    public function connect(): void
    {
        $this->connected = true;
        // The real AsyncTcpConnection transitions to ESTABLISHED once the
        // underlying socket connects; this double never opens a real socket,
        // so set it synchronously here so getStatus() checks in the
        // backpressure resume paths (RelayConsumer::handleTunnelDrained()/
        // recomputeTunnelRecvGate()) see a live connection, exactly like
        // production.
        $this->status = self::STATUS_ESTABLISHED;
    }

    #[\Override]
    public function send(mixed $sendBuffer, bool $raw = false): bool|null
    {
        if (!$this->sendShouldSucceed || count($this->sent) >= $this->failSendAfter) {
            if ($this->syncDestroyOnSendFail && !$this->closed) {
                // Real Workerman: the write error destroys the connection
                // synchronously — onClose (handleDisconnect) runs BEFORE
                // send() yields false.
                $this->close();
            }
            return false;
        }
        $this->sent[] = is_string($sendBuffer) ? $sendBuffer : '';
        if ($this->afterSend !== null) {
            ($this->afterSend)(count($this->sent));
        }
        return true;
    }

    #[\Override]
    public function pauseRecv(): void
    {
        $this->pauseRecvCalls++;
    }

    #[\Override]
    public function resumeRecv(): void
    {
        $this->resumeRecvCalls++;
    }

    #[\Override]
    public function close(mixed $data = null, bool $raw = false): void
    {
        $this->closed = true;
        if ($this->onClose !== null) {
            ($this->onClose)($this);
        }
    }

    /** Simulate the WS handshake completing. */
    public function fireConnect(): void
    {
        if ($this->onConnect !== null) {
            ($this->onConnect)($this);
        }
    }

    /** Simulate an inbound message. */
    public function fireMessage(string $data): void
    {
        if ($this->onMessage !== null) {
            ($this->onMessage)($this, $data);
        }
    }

    /** Simulate the outbound send buffer REACHING maxSendBufferSize. */
    public function fireBufferFull(): void
    {
        if ($this->onBufferFull !== null) {
            ($this->onBufferFull)($this);
        }
    }

    /** Simulate this connection's outbound send buffer draining. */
    public function fireBufferDrain(): void
    {
        if ($this->onBufferDrain !== null) {
            ($this->onBufferDrain)($this);
        }
    }
}

/**
 * A local-connection double that records, at the moment it is closed, whether
 * the relay state file exists — used to observe write amplification from INSIDE
 * a mass-close burst.
 */
class StateFileProbingConnection extends FakeRelayConnection
{
    private string $watchPath;

    /** @var \ArrayObject<int, bool> */
    private \ArrayObject $seen;

    /**
     * @param \ArrayObject<int, bool> $seen Collector for the per-close observations.
     */
    public function __construct(string $address, string $watchPath, \ArrayObject $seen)
    {
        parent::__construct($address);
        $this->watchPath = $watchPath;
        $this->seen = $seen;
    }

    #[\Override]
    public function close(mixed $data = null, bool $raw = false): void
    {
        $this->seen->append(file_exists($this->watchPath));
        parent::close($data, $raw);
    }
}

class RelayConsumerTest extends TestCase
{
    private RelayMessageFramer $codec;

    private FakeRelayConnection $hub;

    /** @var \ArrayObject<string, FakeRelayConnection> */
    private \ArrayObject $locals;

    #[\Override]
    protected function setUp(): void
    {
        $this->codec = new RelayMessageFramer();
    }

    private function createMockHubClient(): HubClient
    {
        $enrollment = new StoredEnrollment(
            enrollmentJwt: 'test-jwt',
            hubJwksUrl: 'https://hub.example.com/.well-known/jwks.json',
            serverId: 'server-uuid-123',
            hubBaseUrl: 'https://hub.example.com',
            enrolledAt: time(),
        );

        $mock = $this->createMock(HubClient::class);
        $mock->method('loadEnrollment')->willReturn($enrollment);

        return $mock;
    }

    private function createConsumer(
        ?RelayConfig $config = null,
        ?callable $httpDispatcher = null,
        ?RelayStateStore $stateStore = null,
        ?RelayIdentityResolver $identityResolver = null,
    ): RelayConsumer {
        $config = $config ?? new RelayConfig(
            requireTls: false, // legacy plaintext fixtures (default is now ON)
            enabled: true,
            hubRelayWsUrl: 'ws://hub.example.com:8802',
            localHttpAddress: '127.0.0.1:8096',
        );

        $this->hub = new FakeRelayConnection('ws://hub.example.com:8802');
        /** @var \ArrayObject<string, FakeRelayConnection> $locals */
        $locals = new \ArrayObject();
        $this->locals = $locals;

        $hub = $this->hub;

        // S301 default: a resolver over a store that maps NOTHING, so every
        // pre-existing test keeps the pre-S301 identity behaviour (the raw hub
        // UUID stays the userId) unless the test supplies a mapping.
        $identityResolver ??= new RelayIdentityResolver(
            $this->createMock(\Phlix\Auth\UserIdentityRepository::class),
        );

        return new RelayConsumer(
            $config,
            $this->createMockHubClient(),
            new StructuredLogger('relay', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]),
            'server-uuid-123',
            hubConnectionFactory: static function (string $url) use ($hub): AsyncTcpConnection {
                return $hub;
            },
            localConnectionFactory: static function (string $url) use ($locals): AsyncTcpConnection {
                $conn = new FakeRelayConnection($url);
                $locals['local-' . $locals->count()] = $conn;
                return $conn;
            },
            httpDispatcher: $httpDispatcher,
            stateStore: $stateStore,
            identityResolver: $identityResolver,
        );
    }

    /** Bring a consumer to the ACTIVE (binary) state. */
    private function activate(RelayConsumer $consumer): void
    {
        $consumer->start();
        $this->hub->fireConnect();
        $this->hub->fireMessage($this->codec->encodeHelloAck('relay-session-1', 'tunnel-1'));
    }

    private function local(int $index): FakeRelayConnection
    {
        $key = 'local-' . $index;
        $conn = $this->locals[$key] ?? null;
        $this->assertInstanceOf(FakeRelayConnection::class, $conn);
        return $conn;
    }

    public function test_start_does_nothing_when_disabled(): void
    {
        $consumer = $this->createConsumer(new RelayConfig(enabled: false));
        $consumer->start();
        $this->assertFalse($consumer->isConnected());
    }

    public function test_stop_does_nothing_when_not_running(): void
    {
        $consumer = $this->createConsumer(new RelayConfig(enabled: false));
        $consumer->stop();
        $this->assertFalse($consumer->isConnected());
    }

    public function test_connect_closes_a_prior_connection_instead_of_leaking_it(): void
    {
        // A factory that hands out a FRESH connection per call so the prior and
        // the replacement can be told apart.
        $opened = [];
        $consumer = new RelayConsumer(
            new RelayConfig(
                requireTls: false, // legacy plaintext fixtures (default is now ON)
                enabled: true,
                hubRelayWsUrl: 'ws://hub.example.com:8802',
                localHttpAddress: '127.0.0.1:8096',
            ),
            $this->createMockHubClient(),
            new StructuredLogger('relay', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]),
            'server-uuid-123',
            hubConnectionFactory: static function (string $url) use (&$opened): AsyncTcpConnection {
                $conn = new FakeRelayConnection($url);
                $opened[] = $conn;
                return $conn;
            },
            localConnectionFactory: static function (string $url): AsyncTcpConnection {
                return new FakeRelayConnection($url);
            },
        );

        $connect = new \ReflectionMethod(RelayConsumer::class, 'connect');

        $connect->invoke($consumer); // opens $opened[0]
        $connect->invoke($consumer); // must close $opened[0] before opening $opened[1]

        $this->assertCount(2, $opened);
        $this->assertTrue($opened[0]->closed, 'the prior connection must be closed, not leaked');
        $this->assertTrue($opened[1]->connected, 'the replacement connection must be initiated');
        $this->assertFalse($opened[1]->closed, 'the replacement connection must stay open');
    }

    /**
     * SV-RELAYNULLCONN: connect() must not throw when the hub connection fails to
     * establish — it must leave the consumer disconnected rather than crashing.
     * (S306 note: this test previously had the factory return null, which violates
     * the declared `(callable(string): AsyncTcpConnection)|null` contract and only
     * "passed" because get_class(null) happened to raise a TypeError that connect()
     * swallows. The failure now travels the supported path — a connection whose
     * connect() throws, exactly what Workerman does on a synchronous DNS/socket
     * error — asserting the same resilience claim without leaning on a crash.)
     */
    public function test_connect_does_not_throw_when_factory_returns_null(): void
    {
        /** @var list<string> $opened */
        $opened = [];
        $consumer = new RelayConsumer(
            new RelayConfig(
                requireTls: false, // legacy plaintext fixtures (default is now ON)
                enabled: true,
                hubRelayWsUrl: 'ws://hub.example.com:8802',
                localHttpAddress: '127.0.0.1:8096',
            ),
            $this->createMockHubClient(),
            new StructuredLogger('relay', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]),
            'server-uuid-null',
            hubConnectionFactory: static function (string $url) use (&$opened): AsyncTcpConnection {
                $opened[] = $url;
                return new class ($url) extends FakeRelayConnection {
                    #[\Override]
                    public function connect(): void
                    {
                        throw new \RuntimeException('simulated connection failure');
                    }
                };
            },
            localConnectionFactory: static fn (string $url): AsyncTcpConnection
                => new FakeRelayConnection($url),
        );

        $connect = new \ReflectionMethod(RelayConsumer::class, 'connect');

        // Must not throw — should close prior connection and remain disconnected.
        $connect->invoke($consumer);

        $this->assertCount(1, $opened);
        $this->assertFalse($consumer->isConnected(), 'consumer must remain disconnected when the hub connect fails');
    }

    /**
     * connect() called twice: first with a real connection (succeeds), second
     * with a connection whose connect() throws (must close the first, not leak
     * it, and remain disconnected).
     *
     * S306 note: the second attempt previously returned null — a contract
     * violation that only "worked" via a TypeError swallowed by connect(). The
     * failure now uses the supported throw-on-connect path; the resilience
     * claim under test is unchanged.
     */
    public function test_connect_closes_prior_connection_when_reconnect_factory_returns_null(): void
    {
        /** @var list<FakeRelayConnection> $opened */
        $opened = [];
        $consumer = new RelayConsumer(
            new RelayConfig(
                requireTls: false, // legacy plaintext fixtures (default is now ON)
                enabled: true,
                hubRelayWsUrl: 'ws://hub.example.com:8802',
                localHttpAddress: '127.0.0.1:8096',
            ),
            $this->createMockHubClient(),
            new StructuredLogger('relay', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]),
            'server-uuid-null2',
            hubConnectionFactory: static function (string $url) use (&$opened): AsyncTcpConnection {
                // First call returns a real connection (succeeds); the second a
                // connection whose connect() throws (synchronous failure).
                if (count($opened) === 0) {
                    $connection = new FakeRelayConnection($url);
                } else {
                    $connection = new class ($url) extends FakeRelayConnection {
                        #[\Override]
                        public function connect(): void
                        {
                            throw new \RuntimeException('simulated reconnect failure');
                        }
                    };
                }
                $opened[] = $connection;
                return $connection;
            },
            localConnectionFactory: static fn (string $url): AsyncTcpConnection
                => new FakeRelayConnection($url),
        );

        $connect = new \ReflectionMethod(RelayConsumer::class, 'connect');

        $connect->invoke($consumer); // First: opens connection
        $this->assertCount(1, $opened);
        $this->assertTrue($consumer->isConnected(), 'consumer should be connected after first connect');

        $connect->invoke($consumer); // Second: connect() throws, prior must be closed
        $this->assertCount(2, $opened);
        $this->assertFalse(
            $consumer->isConnected(),
            'consumer must be disconnected when the reconnect attempt fails'
        );
        // The prior hub connection must have been closed, not leaked.
        $this->assertTrue($opened[0]->closed, 'the prior hub connection must be closed when reconnect fails');
    }

    /**
     * SV-RELAYSYNCCLOSE: a hub connection whose connect() fails synchronously
     * (immediate DNS/socket error) invokes onClose synchronously, which runs
     * handleDisconnect() and NULLS $this->connection mid-connect(). The debug
     * logging that follows connect() must tolerate that null instead of calling
     * spl_object_id(null)/getStatus() on it and throwing a spurious TypeError
     * (which the live hub log mis-reported as "$connection->connect() threw").
     * The reconnect path must still run exactly once.
     */
    public function test_synchronous_close_during_connect_does_not_spl_object_id_null(): void
    {
        // A connection whose connect() immediately fires onClose (as Workerman's
        // AsyncTcpConnection does on a synchronous connect failure).
        $syncClosing = new class ('ws://hub.example.com:8802') extends FakeRelayConnection {
            #[\Override]
            public function connect(): void
            {
                $this->connected = true;
                // Synchronous connect failure → onClose fires before connect() returns.
                if ($this->onClose !== null) {
                    ($this->onClose)($this);
                }
            }
        };

        $consumer = new RelayConsumer(
            new RelayConfig(
                requireTls: false, // legacy plaintext fixtures (default is now ON)
                enabled: true,
                hubRelayWsUrl: 'ws://hub.example.com:8802',
                localHttpAddress: '127.0.0.1:8096',
            ),
            $this->createMockHubClient(),
            new StructuredLogger('relay', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]),
            'server-uuid-syncclose',
            hubConnectionFactory: static function (string $url) use ($syncClosing): AsyncTcpConnection {
                return $syncClosing;
            },
            localConnectionFactory: static fn (string $url): AsyncTcpConnection
                => new FakeRelayConnection($url),
        );

        // running=true so handleDisconnect() proceeds to the reconnect path
        // (mirrors a live consumer that start()ed before the socket dropped).
        $runningProp = new \ReflectionProperty(RelayConsumer::class, 'running');
        $runningProp->setValue($consumer, true);

        $connect = new \ReflectionMethod(RelayConsumer::class, 'connect');

        // Must NOT throw a TypeError from spl_object_id(null)/getStatus() in the
        // post-connect debug log.
        $connect->invoke($consumer);

        $this->assertFalse(
            $consumer->isConnected(),
            'the synchronously-closed connection must have been nulled',
        );
        // handleDisconnect() ran to completion (incremented attempts + scheduled
        // reconnect) exactly once — not twice via a caught spurious TypeError.
        $this->assertSame(
            1,
            $consumer->getReconnectAttempts(),
            'reconnect must be scheduled once for the synchronous close, not doubled by a caught TypeError',
        );
    }

    public function test_hello_is_sent_on_connect(): void
    {
        $consumer = $this->createConsumer();

        $consumer->start();
        $this->assertTrue($this->hub->connected, 'consumer should initiate the WS connection');

        $this->hub->fireConnect();

        $this->assertCount(1, $this->hub->sent);
        /** @var array<string, mixed> $hello */
        $hello = json_decode($this->hub->sent[0], true, 8, JSON_THROW_ON_ERROR);
        $this->assertSame('hello', $hello['type']);
        $this->assertSame('test-jwt', $hello['enrollment_jwt']);
        $this->assertSame('server-uuid-123', $hello['server_id']);
    }

    public function test_hello_ack_transitions_to_binary_mode(): void
    {
        $consumer = $this->createConsumer();

        $consumer->start();
        $this->hub->fireConnect();
        $this->assertFalse($consumer->isActive());

        $this->hub->fireMessage($this->codec->encodeHelloAck('relay-session-1', 'tunnel-1'));
        $this->assertTrue($consumer->isActive());
    }

    public function test_garbage_hello_ack_closes_tunnel(): void
    {
        $consumer = $this->createConsumer();

        $consumer->start();
        $this->hub->fireConnect();
        $this->hub->fireMessage('not json at all');

        $this->assertTrue($this->hub->closed);
        $this->assertFalse($consumer->isActive());
    }

    public function test_unexpected_hello_ack_type_closes_tunnel(): void
    {
        $consumer = $this->createConsumer();

        $consumer->start();
        $this->hub->fireConnect();
        $this->hub->fireMessage(json_encode(['type' => 'nope'], JSON_THROW_ON_ERROR));

        $this->assertTrue($this->hub->closed);
        $this->assertFalse($consumer->isActive());
    }

    public function test_client_connect_opens_local_connection(): void
    {
        $consumer = $this->createConsumer();
        $this->activate($consumer);

        $payload = json_encode([
            'client_id' => 'client-1',
            'session_id' => 'sess-1',
        ], JSON_THROW_ON_ERROR);
        // seq carries the per-client channel id (1).
        $this->hub->fireMessage($this->codec->encode(RelayFrameType::CLIENT_CONNECT, 1, $payload));

        $this->assertCount(1, $this->locals);
        $this->assertTrue($this->local(0)->connected, 'local connection should be opened');
    }

    public function test_data_frame_pipes_to_local_connection(): void
    {
        $consumer = $this->createConsumer();
        $this->activate($consumer);

        $connect = json_encode(['client_id' => 'client-1', 'session_id' => 's'], JSON_THROW_ON_ERROR);
        $this->hub->fireMessage($this->codec->encode(RelayFrameType::CLIENT_CONNECT, 1, $connect));

        // DATA carries the SAME channel id (1) as the CLIENT_CONNECT.
        $raw = "GET / HTTP/1.1\r\nHost: x\r\n\r\n";
        $this->hub->fireMessage($this->codec->encode(RelayFrameType::DATA, 1, $raw));

        $this->assertSame([$raw], $this->local(0)->sent, 'raw bytes should be written verbatim to local conn');
    }

    public function test_data_for_unknown_channel_is_dropped(): void
    {
        $consumer = $this->createConsumer();
        $this->activate($consumer);

        $connect = json_encode(['client_id' => 'client-1', 'session_id' => 's'], JSON_THROW_ON_ERROR);
        $this->hub->fireMessage($this->codec->encode(RelayFrameType::CLIENT_CONNECT, 1, $connect));

        // DATA for a channel that was never opened (7) must NOT reach channel 1.
        $this->hub->fireMessage($this->codec->encode(RelayFrameType::DATA, 7, 'stray bytes'));

        $this->assertSame([], $this->local(0)->sent, 'DATA for an unknown channel must be dropped');
    }

    public function test_local_response_bytes_round_trip_back_as_data_frames(): void
    {
        $consumer = $this->createConsumer();
        $this->activate($consumer);

        $connect = json_encode(['client_id' => 'client-1', 'session_id' => 's'], JSON_THROW_ON_ERROR);
        $this->hub->fireMessage($this->codec->encode(RelayFrameType::CLIENT_CONNECT, 5, $connect));

        $hubSentBefore = count($this->hub->sent);

        // Local listener emits response bytes.
        $response = "HTTP/1.1 200 OK\r\nContent-Length: 2\r\n\r\nhi";
        $this->local(0)->fireMessage($response);

        $this->assertCount($hubSentBefore + 1, $this->hub->sent);
        $frame = $this->codec->decode($this->hub->sent[$hubSentBefore]);
        $this->assertInstanceOf(RelayFrame::class, $frame);
        $this->assertSame(RelayFrameType::DATA, $frame->type);
        $this->assertSame($response, $frame->payload);
        // Response DATA must be tagged with the originating channel id (5).
        $this->assertSame(5, $frame->channelId(), 'response DATA must carry the originating channel id');
    }

    public function test_large_local_response_is_chunked_to_max_payload(): void
    {
        $consumer = $this->createConsumer();
        $this->activate($consumer);

        $connect = json_encode(['client_id' => 'client-1', 'session_id' => 's'], JSON_THROW_ON_ERROR);
        $this->hub->fireMessage($this->codec->encode(RelayFrameType::CLIENT_CONNECT, 1, $connect));

        $hubSentBefore = count($this->hub->sent);

        $big = str_repeat('Z', 65535 + 100);
        $this->local(0)->fireMessage($big);

        $newFrames = array_slice($this->hub->sent, $hubSentBefore);
        $this->assertCount(2, $newFrames, '65635 bytes should split into two DATA frames');

        $reassembled = '';
        foreach ($newFrames as $bytes) {
            $frame = $this->codec->decode($bytes);
            $this->assertInstanceOf(RelayFrame::class, $frame);
            $this->assertSame(RelayFrameType::DATA, $frame->type);
            $this->assertSame(1, $frame->channelId(), 'each chunk keeps the owning channel id');
            $this->assertLessThanOrEqual(65535, strlen($frame->payload));
            $reassembled .= $frame->payload;
        }
        $this->assertSame($big, $reassembled);
    }

    public function test_zero_length_local_read_emits_no_data_frame(): void
    {
        // SV-2.3 ([S-F36]): onLocalData() used to be a do…while loop, which
        // always ran its body at least once — a spurious zero-length
        // onMessage (an empty local read) would relay a meaningless empty
        // DATA frame to the hub. It must now be a pure no-op.
        $consumer = $this->createConsumer();
        $this->activate($consumer);

        $connect = json_encode(['client_id' => 'client-1', 'session_id' => 's'], JSON_THROW_ON_ERROR);
        $this->hub->fireMessage($this->codec->encode(RelayFrameType::CLIENT_CONNECT, 1, $connect));

        $hubSentBefore = count($this->hub->sent);

        $this->local(0)->fireMessage('');

        $this->assertCount($hubSentBefore, $this->hub->sent, 'a zero-length local read must not emit a DATA frame');
    }

    public function test_local_to_hub_backpressure_pauses_and_resumes_on_drain(): void
    {
        // SV-2.3 ([S-F36]) hardened by M2: saturation is signalled by Workerman's
        // onBufferFull BEFORE any byte drops — it must NEVER be inferred from
        // send()===false, because by the time send() returns false on a full
        // buffer the packet is ALREADY discarded (a mid-stream byte-hole).
        // A DATA frame produced while the tunnel is saturated must be QUEUED
        // (byte-faithfully), pause the producing local connection, and deliver
        // both the frame and the resume once the tunnel drains.
        $consumer = $this->createConsumer();
        $this->activate($consumer);

        $connect = json_encode(['client_id' => 'client-1', 'session_id' => 's'], JSON_THROW_ON_ERROR);
        $this->hub->fireMessage($this->codec->encode(RelayFrameType::CLIENT_CONNECT, 1, $connect));
        $local = $this->local(0);

        // Signal tunnel send-buffer saturation (the real event loop fires
        // onBufferFull when the send buffer reaches maxSendBufferSize).
        $this->hub->fireBufferFull();

        $hubSentBefore = count($this->hub->sent);
        $local->fireMessage('a slow-reader response chunk');

        $this->assertSame(
            $hubSentBefore,
            count($this->hub->sent),
            'while saturated the frame must be queued, not written-and-dropped',
        );
        $this->assertSame(1, $local->pauseRecvCalls, 'local connection must be paused while the tunnel is full');
        $this->assertSame(0, $local->resumeRecvCalls, 'must not resume before the tunnel actually drains');

        // The tunnel drains — queued bytes go out AND the paused channel resumes.
        $this->hub->fireBufferDrain();

        $this->assertSame(1, $local->resumeRecvCalls, 'local connection must resume once the tunnel drains');

        $flushed = array_slice($this->hub->sent, $hubSentBefore);
        $this->assertCount(1, $flushed, 'the queued DATA frame must be delivered on drain');
        $frame = $this->codec->decode($flushed[0]);
        $this->assertInstanceOf(RelayFrame::class, $frame);
        $this->assertSame(
            'a slow-reader response chunk',
            $frame->payload,
            'queued bytes must arrive intact (no byte-hole)',
        );
        $this->assertSame(1, $frame->channelId(), 'the queued frame keeps its owning channel id');
    }

    public function test_local_to_hub_backpressure_resumes_every_paused_channel_on_one_drain(): void
    {
        // The hub tunnel is ONE shared connection multiplexing every channel,
        // so it exposes a single onBufferDrain slot. Two channels hitting a
        // saturated tunnel back-to-back must BOTH still resume when it drains
        // AND both their queued payloads must reach the wire intact — a naive
        // per-call callback would clobber the first channel's pending resume,
        // and the pre-M2 drop-on-full behaviour silently lost one direction's
        // bytes.
        $consumer = $this->createConsumer();
        $this->activate($consumer);

        $this->hub->fireMessage($this->codec->encode(
            RelayFrameType::CLIENT_CONNECT,
            1,
            json_encode(['client_id' => 'client-1', 'session_id' => 's1'], JSON_THROW_ON_ERROR),
        ));
        $this->hub->fireMessage($this->codec->encode(
            RelayFrameType::CLIENT_CONNECT,
            2,
            json_encode(['client_id' => 'client-2', 'session_id' => 's2'], JSON_THROW_ON_ERROR),
        ));
        $local1 = $this->local(0);
        $local2 = $this->local(1);

        $this->hub->fireBufferFull();
        $local1->fireMessage('resp-one');
        $local2->fireMessage('resp-two');

        $hubSentBefore = count($this->hub->sent);
        $this->assertSame($hubSentBefore, count($this->hub->sent));

        $this->hub->fireBufferDrain();

        $this->assertSame(1, $local1->resumeRecvCalls, 'first channel must still resume, not be clobbered');
        $this->assertSame(1, $local2->resumeRecvCalls, 'second channel must resume too');

        $flushed = array_slice($this->hub->sent, $hubSentBefore);
        $this->assertCount(2, $flushed, 'both queued DATA frames must be delivered on drain');
        $payloads = [];
        foreach ($flushed as $bytes) {
            $frame = $this->codec->decode($bytes);
            $this->assertInstanceOf(RelayFrame::class, $frame);
            $payloads[$frame->channelId()] = $frame->payload;
        }
        $this->assertSame('resp-one', $payloads[1] ?? null, 'channel 1 bytes intact');
        $this->assertSame('resp-two', $payloads[2] ?? null, 'channel 2 bytes intact');
    }

    // ---- M1: unknown frame types must never stall the multiplexed stream ----

    public function test_unknown_frame_type_is_skipped_and_never_stalls_the_stream(): void
    {
        // M1: a COMPLETE frame whose type byte is not in RelayFrameType used to
        // decode() to null — indistinguishable from "incomplete" — so
        // drainFrames() broke without consuming the buffer head. Every later
        // frame then dead-ended in recvBuffer and the count=1 relay worker was
        // dead until restart (100% relay outage). The framer now surfaces the
        // skip length so the consumer consumes + logs the frame and keeps going.
        $consumer = $this->createConsumer();
        $this->activate($consumer);

        $hubSentBefore = count($this->hub->sent);

        // Unknown type 0x77 (10 bytes), then — in the SAME buffer — a valid
        // HEARTBEAT (must be echoed) and a valid CLIENT_CONNECT (must open a
        // local connection). Both sit behind the poison frame.
        $unknown = pack('N', 9) . chr(0x77) . pack('n', 3) . 'abc';
        $heartbeat = $this->codec->encode(RelayFrameType::HEARTBEAT, 0, '');
        $connect = $this->codec->encode(
            RelayFrameType::CLIENT_CONNECT,
            7,
            json_encode(['client_id' => 'client-1', 'session_id' => 's'], JSON_THROW_ON_ERROR),
        );
        $this->hub->fireMessage($unknown . $heartbeat . $connect);

        $newFrames = array_slice($this->hub->sent, $hubSentBefore);
        $types = [];
        foreach ($newFrames as $bytes) {
            $frame = $this->codec->decode($bytes);
            if ($frame !== null) {
                $types[] = $frame->type->value;
            }
        }
        $this->assertContains(
            RelayFrameType::HEARTBEAT->value,
            $types,
            'frames AFTER an unknown-type frame must still be dispatched (no head-of-line stall)',
        );
        $this->assertCount(
            1,
            $this->locals,
            'the CLIENT_CONNECT behind the unknown frame must have opened its local connection',
        );

        $recv = new \ReflectionProperty(RelayConsumer::class, 'recvBuffer');
        $this->assertSame('', $recv->getValue($consumer), 'the skipped frame must be CONSUMED from the buffer');
    }

    public function test_split_unknown_frame_waits_then_skips_on_completion(): void
    {
        // An unknown-type frame that is still INCOMPLETE must be held (it is not
        // yet skippable — its declared payload may still be arriving), then
        // consumed as a skip once the whole frame is present.
        $consumer = $this->createConsumer();
        $this->activate($consumer);

        $unknown = pack('N', 9) . chr(0x77) . pack('n', 3) . 'abc';
        $head = substr($unknown, 0, 6);

        $hubSentBefore = count($this->hub->sent);
        $this->hub->fireMessage($head);

        $this->assertCount($hubSentBefore, $this->hub->sent, 'a partial frame must not trigger any processing');
        $this->assertCount(0, $this->locals, 'no local connection may open behind a partial unknown frame');

        $recv = new \ReflectionProperty(RelayConsumer::class, 'recvBuffer');
        $this->assertSame(
            $head,
            $recv->getValue($consumer),
            'the partial bytes are held awaiting the rest of the frame',
        );

        $heartbeat = $this->codec->encode(RelayFrameType::HEARTBEAT, 0, '');
        $this->hub->fireMessage(substr($unknown, 6) . $heartbeat);

        $flushed = array_slice($this->hub->sent, $hubSentBefore);
        $sawHeartbeat = false;
        foreach ($flushed as $bytes) {
            $frame = $this->codec->decode($bytes);
            if ($frame !== null && $frame->type === RelayFrameType::HEARTBEAT) {
                $sawHeartbeat = true;
            }
        }
        $this->assertTrue(
            $sawHeartbeat,
            'once complete, the unknown frame is skipped and the HEARTBEAT behind it dispatched',
        );
        $this->assertSame('', $recv->getValue($consumer), 'buffer fully drained after the skip');
    }

    // ---- M5: plaintext tunnel startup warning ----

    public function test_plaintext_tunnel_logs_impersonation_warning_once(): void
    {
        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects($this->exactly(1))->method('warning');

        $consumer = new RelayConsumer(
            new RelayConfig(requireTls: false, enabled: true, hubRelayWsUrl: 'ws://hub.example.com:8802'),
            $this->createMockHubClient(),
            $logger,
            'server-uuid-123',
        );

        $warn = new \ReflectionMethod(RelayConsumer::class, 'warnIfPlaintextTunnel');
        $warn->invoke($consumer, 'ws://hub.example.com:8802');
        $warn->invoke($consumer, 'ws://hub.example.com:8802');
        // exactly(1) above pins the once-per-process behaviour across a reconnect loop.
    }

    public function test_wss_tunnel_emits_no_plaintext_warning(): void
    {
        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects($this->never())->method('warning');

        $consumer = new RelayConsumer(
            new RelayConfig(requireTls: false, enabled: true, hubRelayWsUrl: 'wss://hub.example.com:8802', relayTls: true),
            $this->createMockHubClient(),
            $logger,
            'server-uuid-123',
        );

        $warn = new \ReflectionMethod(RelayConsumer::class, 'warnIfPlaintextTunnel');
        $warn->invoke($consumer, 'wss://hub.example.com:8802');
    }

    public function test_plaintext_opt_in_silences_the_warning(): void
    {
        $logger = $this->createMock(StructuredLogger::class);
        $logger->expects($this->never())->method('warning');

        $consumer = new RelayConsumer(
            new RelayConfig(
                requireTls: false, // legacy plaintext fixtures (default is now ON)
                enabled: true,
                hubRelayWsUrl: 'ws://hub.example.com:8802',
                allowPlaintextTunnel: true,
            ),
            $this->createMockHubClient(),
            $logger,
            'server-uuid-123',
        );

        $warn = new \ReflectionMethod(RelayConsumer::class, 'warnIfPlaintextTunnel');
        $warn->invoke($consumer, 'ws://hub.example.com:8802');
    }

    public function test_client_disconnect_closes_local_connection(): void
    {
        $consumer = $this->createConsumer();
        $this->activate($consumer);

        $connect = json_encode(['client_id' => 'client-1', 'session_id' => 's'], JSON_THROW_ON_ERROR);
        $this->hub->fireMessage($this->codec->encode(RelayFrameType::CLIENT_CONNECT, 1, $connect));
        $local = $this->local(0);

        // CLIENT_DISCONNECT carries the SAME channel id (1).
        $disconnect = json_encode(['client_id' => 'client-1'], JSON_THROW_ON_ERROR);
        $this->hub->fireMessage($this->codec->encode(RelayFrameType::CLIENT_DISCONNECT, 1, $disconnect));

        $this->assertTrue($local->closed, 'local connection should be closed on CLIENT_DISCONNECT');
    }

    // ---- Concurrent multi-client isolation (relay-mux) ----

    public function test_two_channels_route_data_independently(): void
    {
        $consumer = $this->createConsumer();
        $this->activate($consumer);

        // Two clients connect on channels 1 and 2.
        $this->hub->fireMessage($this->codec->encode(
            RelayFrameType::CLIENT_CONNECT,
            1,
            json_encode(['client_id' => 'client-1', 'session_id' => 's1'], JSON_THROW_ON_ERROR),
        ));
        $this->hub->fireMessage($this->codec->encode(
            RelayFrameType::CLIENT_CONNECT,
            2,
            json_encode(['client_id' => 'client-2', 'session_id' => 's2'], JSON_THROW_ON_ERROR),
        ));

        $this->assertCount(2, $this->locals, 'each channel gets its own local connection');
        $local1 = $this->local(0);
        $local2 = $this->local(1);

        // DATA for channel 1 must reach ONLY local 1; channel 2 ONLY local 2.
        $this->hub->fireMessage($this->codec->encode(RelayFrameType::DATA, 1, 'for-one'));
        $this->hub->fireMessage($this->codec->encode(RelayFrameType::DATA, 2, 'for-two'));

        $this->assertSame(['for-one'], $local1->sent, 'channel 1 bytes only to local 1');
        $this->assertSame(['for-two'], $local2->sent, 'channel 2 bytes only to local 2');
    }

    public function test_responses_are_tagged_with_their_own_channel(): void
    {
        $consumer = $this->createConsumer();
        $this->activate($consumer);

        $this->hub->fireMessage($this->codec->encode(
            RelayFrameType::CLIENT_CONNECT,
            1,
            json_encode(['client_id' => 'client-1', 'session_id' => 's1'], JSON_THROW_ON_ERROR),
        ));
        $this->hub->fireMessage($this->codec->encode(
            RelayFrameType::CLIENT_CONNECT,
            2,
            json_encode(['client_id' => 'client-2', 'session_id' => 's2'], JSON_THROW_ON_ERROR),
        ));
        $local1 = $this->local(0);
        $local2 = $this->local(1);

        $before = count($this->hub->sent);
        $local2->fireMessage('resp-two');
        $local1->fireMessage('resp-one');

        $frames = array_slice($this->hub->sent, $before);
        $this->assertCount(2, $frames);

        $f2 = $this->codec->decode($frames[0]);
        $f1 = $this->codec->decode($frames[1]);
        $this->assertInstanceOf(RelayFrame::class, $f2);
        $this->assertInstanceOf(RelayFrame::class, $f1);
        $this->assertSame(2, $f2->channelId());
        $this->assertSame('resp-two', $f2->payload);
        $this->assertSame(1, $f1->channelId());
        $this->assertSame('resp-one', $f1->payload);
    }

    public function test_disconnecting_one_channel_leaves_the_other_active(): void
    {
        $consumer = $this->createConsumer();
        $this->activate($consumer);

        $this->hub->fireMessage($this->codec->encode(
            RelayFrameType::CLIENT_CONNECT,
            1,
            json_encode(['client_id' => 'client-1', 'session_id' => 's1'], JSON_THROW_ON_ERROR),
        ));
        $this->hub->fireMessage($this->codec->encode(
            RelayFrameType::CLIENT_CONNECT,
            2,
            json_encode(['client_id' => 'client-2', 'session_id' => 's2'], JSON_THROW_ON_ERROR),
        ));
        $local1 = $this->local(0);
        $local2 = $this->local(1);

        // Disconnect channel 1 only.
        $this->hub->fireMessage($this->codec->encode(
            RelayFrameType::CLIENT_DISCONNECT,
            1,
            json_encode(['client_id' => 'client-1'], JSON_THROW_ON_ERROR),
        ));

        $this->assertTrue($local1->closed, 'channel 1 local conn is closed');
        $this->assertFalse($local2->closed, 'channel 2 local conn is unaffected');

        // Channel 2 still routes; channel 1 DATA is now dropped.
        $this->hub->fireMessage($this->codec->encode(RelayFrameType::DATA, 2, 'still-here'));
        $this->hub->fireMessage($this->codec->encode(RelayFrameType::DATA, 1, 'should-drop'));

        $this->assertSame(['still-here'], $local2->sent, 'channel 2 keeps working after channel 1 leaves');
    }

    public function test_heartbeat_frame_is_answered_with_heartbeat(): void
    {
        $consumer = $this->createConsumer();
        $this->activate($consumer);

        $hubSentBefore = count($this->hub->sent);
        $this->hub->fireMessage($this->codec->encode(RelayFrameType::HEARTBEAT, 1, ''));

        $this->assertCount($hubSentBefore + 1, $this->hub->sent);
        $frame = $this->codec->decode($this->hub->sent[$hubSentBefore]);
        $this->assertInstanceOf(RelayFrame::class, $frame);
        $this->assertSame(RelayFrameType::HEARTBEAT, $frame->type);
    }

    public function test_disconnected_frame_closes_tunnel(): void
    {
        $consumer = $this->createConsumer();
        $this->activate($consumer);

        $payload = json_encode(['reason' => 'bye'], JSON_THROW_ON_ERROR);
        $this->hub->fireMessage($this->codec->encode(RelayFrameType::DISCONNECTED, 1, $payload));

        $this->assertTrue($this->hub->closed);
    }

    public function test_connection_close_resets_state_for_reconnect(): void
    {
        $consumer = $this->createConsumer();
        $this->activate($consumer);
        $this->assertTrue($consumer->isActive());

        // Simulate the WS dropping.
        $this->hub->close();

        $this->assertFalse($consumer->isConnected());
        $this->assertFalse($consumer->isActive());
    }

    public function test_multiple_frames_in_one_message_are_all_dispatched(): void
    {
        $consumer = $this->createConsumer();
        $this->activate($consumer);

        $connect = json_encode(['client_id' => 'client-1', 'session_id' => 's'], JSON_THROW_ON_ERROR);
        $f1 = $this->codec->encode(RelayFrameType::CLIENT_CONNECT, 1, $connect);
        // DATA carries the same channel id (1) as the CLIENT_CONNECT.
        $f2 = $this->codec->encode(RelayFrameType::DATA, 1, 'abc');

        // Both frames arrive in a single WS message (buffer must split them).
        $this->hub->fireMessage($f1 . $f2);

        $this->assertCount(1, $this->locals);
        $this->assertSame(['abc'], $this->local(0)->sent);
    }

    // ---- Config tests (carried over / extended) ----

    public function test_relay_config_from_env_disabled(): void
    {
        putenv('PHLIX_RELAY_ENABLED=false');
        $config = RelayConfig::fromEnv();
        $this->assertFalse($config->enabled);
        putenv('PHLIX_RELAY_ENABLED');
    }

    public function test_relay_config_from_env_enabled(): void
    {
        putenv('PHLIX_RELAY_ENABLED=true');
        putenv('PHLIX_RELAY_HUB_URL=wss://hub.example.com/api/v1/servers/{id}/relay');
        $config = RelayConfig::fromEnv();
        $this->assertTrue($config->enabled);
        $this->assertStringContainsString('hub.example.com', $config->hubWssUrl);
        putenv('PHLIX_RELAY_ENABLED');
        putenv('PHLIX_RELAY_HUB_URL');
    }

    public function test_build_hub_relay_ws_url_uses_explicit_value(): void
    {
        $config = new RelayConfig(
            requireTls: false, // legacy plaintext fixtures (default is now ON)
            enabled: true,
            hubRelayWsUrl: 'ws://hub.example.com:8802',
        );
        $this->assertSame('ws://hub.example.com:8802', $config->buildHubRelayWsUrl());
    }

    public function test_build_hub_relay_ws_url_derives_plaintext_by_default(): void
    {
        // S38: relay TLS is independent of HTTP TLS and OFF by default, so even
        // an https/wss template derives a PLAINTEXT ws:// relay URL — the hub
        // relay listener is plaintext by default and a wss handshake to it hangs.
        $config = new RelayConfig(
            requireTls: false, // legacy plaintext fixtures (default is now ON)
            enabled: true,
            hubWssUrl: 'wss://hub.example.com/api/v1/servers/{id}/relay',
        );
        $this->assertSame('ws://hub.example.com:8802', $config->buildHubRelayWsUrl());
    }

    public function test_build_hub_relay_ws_url_derives_wss_when_relay_tls_enabled(): void
    {
        // With relay TLS explicitly enabled the derived scheme becomes wss://.
        $config = new RelayConfig(
            requireTls: false, // legacy plaintext fixtures (default is now ON)
            enabled: true,
            hubWssUrl: 'wss://hub.example.com/api/v1/servers/{id}/relay',
            relayTls: true,
        );
        $this->assertSame('wss://hub.example.com:8802', $config->buildHubRelayWsUrl());
    }

    public function test_build_local_http_url(): void
    {
        $config = new RelayConfig(requireTls: false, localHttpAddress: '127.0.0.1:8096');
        $this->assertSame('tcp://127.0.0.1:8096', $config->buildLocalHttpUrl());
    }

    public function test_relay_config_builds_legacy_wss_url_with_server_id(): void
    {
        $config = new RelayConfig(
            requireTls: false, // legacy plaintext fixtures (default is now ON)
            enabled: true,
            hubWssUrl: 'wss://hub.example.com/api/v1/servers/{id}/relay',
        );
        $this->assertSame(
            'wss://hub.example.com/api/v1/servers/abc-123/relay',
            $config->buildHubWssUrl('abc-123'),
        );
    }

    /**
     * Decode the HTTP_RESPONSE frames the consumer sent (skipping the leading
     * HELLO at index 0) and reassemble them into [status, headers, body].
     *
     * @return array{status: int, headers: array<string, string>, body: string, request_id: int|null}
     */
    private function collectHttpResponse(): array
    {
        $status = 0;
        $headers = [];
        $body = '';
        $ended = false;
        $requestId = null;

        foreach ($this->hub->sent as $i => $raw) {
            if ($i === 0) {
                continue; // HELLO JSON text
            }
            $frame = $this->codec->decode($raw);
            $this->assertNotNull($frame, 'frame should decode');
            $this->assertSame(RelayFrameType::HTTP_RESPONSE, $frame->type);
            $requestId = $frame->channelId();

            $chunk = \Phlix\Shared\Relay\RelayHttpResponseCodec::decode($frame->payload);
            if ($chunk->kind === RelayHttpResponseChunk::KIND_HEAD && $chunk->head !== null) {
                $status = $chunk->head->status;
                $headers = $chunk->head->headers;
            } elseif ($chunk->kind === RelayHttpResponseChunk::KIND_BODY) {
                $body .= $chunk->body;
            } elseif ($chunk->kind === RelayHttpResponseChunk::KIND_END) {
                $ended = true;
                break; // P8: stop after END — CANCEL frame follows but is not part of the response stream
            }
        }

        $this->assertTrue($ended, 'response stream should terminate with END');

        return ['status' => $status, 'headers' => $headers, 'body' => $body, 'request_id' => $requestId];
    }

    public function test_http_request_dispatches_and_streams_response(): void
    {
        /** @var \Phlix\Server\Http\Request|null $captured */
        $captured = null;
        $dispatcher = static function (\Phlix\Server\Http\Request $req) use (&$captured): \Phlix\Server\Http\Response {
            $captured = $req;
            $res = new \Phlix\Server\Http\Response();
            return $res->json(['libraries' => ['Movies', 'TV']]);
        };

        $consumer = $this->createConsumer(null, $dispatcher);
        $this->activate($consumer);

        $envelope = new \Phlix\Shared\Relay\RelayHttpRequest(
            'GET',
            '/api/v1/libraries',
            'libraryId=abc',
            ['Accept' => 'application/json', 'X-Phlix-Relay-User' => 'user-42'],
            '',
        );
        $this->hub->fireMessage($this->codec->encode(RelayFrameType::HTTP_REQUEST, 0x80000001, $envelope->toJson()));

        // The dispatcher saw a faithfully-rebuilt request.
        $this->assertNotNull($captured);
        $this->assertSame('GET', $captured->method);
        $this->assertSame('/api/v1/libraries', $captured->path);
        $this->assertSame('libraryId=abc', $captured->queryString);
        $this->assertSame('abc', $captured->query['libraryId'] ?? null);
        $this->assertSame('user-42', $captured->userId, 'forwarded relay user should authenticate the request');

        // The response streamed back on the same request id.
        $result = $this->collectHttpResponse();
        $this->assertSame(0x80000001, $result['request_id']);
        $this->assertSame(200, $result['status']);
        /** @var array<string, mixed> $decoded */
        $decoded = json_decode($result['body'], true, 8, JSON_THROW_ON_ERROR);
        $this->assertSame(['libraries' => ['Movies', 'TV']], $decoded);
    }

    public function test_http_request_without_relay_user_defaults_identity(): void
    {
        /** @var \Phlix\Server\Http\Request|null $captured */
        $captured = null;
        $dispatcher = static function (\Phlix\Server\Http\Request $req) use (&$captured): \Phlix\Server\Http\Response {
            $captured = $req;
            return (new \Phlix\Server\Http\Response())->json(['ok' => true]);
        };

        $consumer = $this->createConsumer(null, $dispatcher);
        $this->activate($consumer);

        $envelope = new \Phlix\Shared\Relay\RelayHttpRequest('GET', '/api/v1/libraries', '', [], '');
        $this->hub->fireMessage($this->codec->encode(RelayFrameType::HTTP_REQUEST, 7, $envelope->toJson()));

        $this->assertNotNull($captured);
        $this->assertSame('hub-relay', $captured->userId);
    }

    /**
     * S301 review r1 Finding 1: a relayed 206 window carries its Content-Range.
     *
     * On the direct transport Workerman's encoder derives `Content-Range` from
     * `withFile()`'s offset/length at encode time; the tunnel head is built
     * from `$response->headers` verbatim (no encoder), so without this arm a
     * ranged direct-play seek over the relay would reach the client as a 206
     * with no range information. The hub PRESERVES `Content-Range` — it does
     * not synthesize it.
     */
    public function test_relayed_range_response_carries_content_range_in_the_head(): void
    {
        $file = sys_get_temp_dir() . '/phlix-relay-range-' . bin2hex(random_bytes(6)) . '.mp4';
        file_put_contents($file, 'ABCDEFGHIJKLMNOP');

        try {
            $dispatcher = static fn (\Phlix\Server\Http\Request $req): \Phlix\Server\Http\Response
                => (new \Phlix\Server\Http\Response())
                    ->status(206)
                    ->header('Content-Type', 'video/mp4')
                    ->withFile($file, 4, 8);

            $consumer = $this->createConsumer(null, $dispatcher);
            $this->activate($consumer);

            $envelope = new \Phlix\Shared\Relay\RelayHttpRequest('GET', '/media/m1/stream', '', ['Range' => 'bytes=4-11'], '');
            $this->hub->fireMessage($this->codec->encode(RelayFrameType::HTTP_REQUEST, 0x80000005, $envelope->toJson()));

            $result = $this->collectHttpResponse();

            $this->assertSame(206, $result['status']);
            $this->assertSame('bytes 4-11/16', $result['headers']['Content-Range'] ?? null);
            $this->assertSame('EFGHIJKL', $result['body']);
        } finally {
            @unlink($file);
        }
    }

    // -----------------------------------------------------------------------
    // S301 — the re-derived S247 identity pin: the server resolves the
    // authenticated relay principal to a server user ENTIRELY from its own
    // rows. A mapped principal runs as the server user (the rating gate and
    // per-profile limits finally fire); an unmapped principal gets NO server
    // identity; a PROFILE identity never crosses the tunnel and is never read.
    // -----------------------------------------------------------------------

    /**
     * GREEN FOR THE AUTHENTICATED PRINCIPAL: a hub UUID that the server's own
     * `user_identities` (provider `hub`) maps to a server user makes the
     * relayed request run as THAT server user.
     */
    public function test_mapped_relay_principal_runs_as_the_server_user(): void
    {
        /** @var \Phlix\Server\Http\Request|null $captured */
        $captured = null;
        $dispatcher = static function (\Phlix\Server\Http\Request $req) use (&$captured): \Phlix\Server\Http\Response {
            $captured = $req;
            return (new \Phlix\Server\Http\Response())->json(['ok' => true]);
        };

        $identities = $this->createMock(\Phlix\Auth\UserIdentityRepository::class);
        $identities->method('findByProviderExternalId')
            ->with('hub', '', 'user-42')
            ->willReturn(['user_id' => 'server-user-9']);

        $consumer = $this->createConsumer(
            null,
            $dispatcher,
            null,
            new RelayIdentityResolver($identities),
        );
        $this->activate($consumer);

        $envelope = new \Phlix\Shared\Relay\RelayHttpRequest(
            'GET',
            '/api/v1/libraries',
            '',
            ['X-Phlix-Relay-User' => 'user-42'],
            '',
        );
        $this->hub->fireMessage($this->codec->encode(RelayFrameType::HTTP_REQUEST, 0x80000002, $envelope->toJson()));

        $this->assertNotNull($captured);
        $this->assertSame(
            'server-user-9',
            $captured->userId,
            'the authenticated relay principal must resolve to the linked server user',
        );
    }

    /**
     * Drive one tunnelled frame through the consumer and return the Request the dispatcher received.
     *
     * @param array<string, string> $headers  The envelope headers.
     * @param string|null           $mappedTo The server user the principal maps to, or null when unmapped.
     */
    private function captureRelayedRequest(array $headers, ?string $mappedTo): \Phlix\Server\Http\Request
    {
        /** @var \Phlix\Server\Http\Request|null $captured */
        $captured = null;
        $dispatcher = static function (\Phlix\Server\Http\Request $req) use (&$captured): \Phlix\Server\Http\Response {
            $captured = $req;
            return (new \Phlix\Server\Http\Response())->json(['ok' => true]);
        };

        $identities = $this->createMock(\Phlix\Auth\UserIdentityRepository::class);
        $identities->method('findByProviderExternalId')
            ->willReturn($mappedTo === null ? null : ['user_id' => $mappedTo]);

        $consumer = $this->createConsumer(null, $dispatcher, null, new RelayIdentityResolver($identities));
        $this->activate($consumer);

        $envelope = new \Phlix\Shared\Relay\RelayHttpRequest('GET', '/api/v1/libraries', '', $headers, '');
        $this->hub->fireMessage($this->codec->encode(RelayFrameType::HTTP_REQUEST, 0x80000002, $envelope->toJson()));

        $this->assertNotNull($captured);

        return $captured;
    }

    /**
     * An unmapped hub principal (no linkage row) keeps its hub UUID and is marked relayUnmapped, so
     * the schedule gate passes it as master did. It has no server account to test a schedule on.
     */
    public function test_an_unmapped_relay_principal_is_marked_relay_unmapped(): void
    {
        $captured = $this->captureRelayedRequest(['X-Phlix-Relay-User' => 'user-42'], null);

        $this->assertSame('user-42', $captured->userId);
        $this->assertTrue($captured->relayUnmapped, 'an unlinked principal is the unmapped case');
    }

    public function test_a_mapped_relay_principal_is_not_marked_relay_unmapped(): void
    {
        $captured = $this->captureRelayedRequest(['X-Phlix-Relay-User' => 'user-42'], 'server-user-9');

        $this->assertSame('server-user-9', $captured->userId);
        $this->assertFalse($captured->relayUnmapped, 'a linked principal keeps the fail-closed no-profile rule');
    }

    /**
     * A refused mapping (an unknown trust marker) grants no server identity, and it is not trusted as
     * unmapped either: the request keeps the fail-closed no-profile refusal.
     */
    public function test_a_refused_mapping_is_not_marked_relay_unmapped(): void
    {
        $captured = $this->captureRelayedRequest(
            ['X-Phlix-Relay-User' => 'user-42', 'X-Phlix-Relay-Profile' => 'p-1'],
            'server-user-9',
        );

        $this->assertSame('user-42', $captured->userId, 'the refused mapping keeps the raw principal');
        $this->assertFalse($captured->relayUnmapped, 'a refused mapping is not the unmapped exemption');
    }

    /**
     * Finding 4. An envelope with NO x-phlix-relay-user header runs as the 'hub-relay' fallback, which
     * is not a principal. It is never marked unmapped, so it keeps the fail-closed no-profile refusal
     * instead of the unmapped exemption.
     */
    public function test_an_envelope_with_no_principal_header_is_not_marked_relay_unmapped(): void
    {
        $captured = $this->captureRelayedRequest([], null);

        $this->assertSame('hub-relay', $captured->userId, 'the absent principal keeps the fallback identity');
        $this->assertFalse($captured->relayUnmapped, 'an absent principal is not the unmapped exemption');
    }

    /**
     * RED ON A PROFILE IDENTITY STARTING TO CROSS (the S247 pin, re-derived):
     * the tunnel carries ONLY the authenticated relay principal. A profile
     * marker smuggled into the envelope is not just ignored — it REFUSES the
     * identity mapping entirely (with a warning), so an unexplained
     * `x-phlix-relay-*` marker can never influence identity, and it is never
     * forwarded. Mutating `buildRequest()` to read a profile claim (or letting
     * one survive into the headers) reddens this.
     */
    public function test_a_profile_identity_never_crosses_the_tunnel(): void
    {
        /** @var \Phlix\Server\Http\Request|null $captured */
        $captured = null;
        $dispatcher = static function (\Phlix\Server\Http\Request $req) use (&$captured): \Phlix\Server\Http\Response {
            $captured = $req;
            return (new \Phlix\Server\Http\Response())->json(['ok' => true]);
        };

        $identities = $this->createMock(\Phlix\Auth\UserIdentityRepository::class);
        // The mapping EXISTS — the tripwire must refuse it anyway.
        $identities->method('findByProviderExternalId')
            ->with('hub', '', 'user-42')
            ->willReturn(['user_id' => 'server-user-9']);

        $consumer = $this->createConsumer(
            null,
            $dispatcher,
            null,
            new RelayIdentityResolver($identities),
        );
        $this->activate($consumer);

        // A malicious/broken producer smugglES a profile marker next to the
        // hub-stamped principal (the hub strips client copies on the way in;
        // this is the hypothetical where it did not).
        $envelope = new \Phlix\Shared\Relay\RelayHttpRequest(
            'GET',
            '/api/v1/libraries',
            '',
            [
                'X-Phlix-Relay-User' => 'user-42',
                'X-Phlix-Relay-Profile' => 'profile-1',
            ],
            '',
        );
        $this->hub->fireMessage($this->codec->encode(RelayFrameType::HTTP_REQUEST, 0x80000003, $envelope->toJson()));

        $this->assertNotNull($captured);
        $this->assertSame(
            'user-42',
            $captured->userId,
            'an unexpected relay marker must REFUSE the identity mapping — no server identity may '
            . 'be granted while a profile claim is anywhere on the tunnel',
        );
        foreach ($captured->headers as $name => $_value) {
            $this->assertStringNotContainsStringIgnoringCase(
                'profile',
                (string) $name,
                'no PROFILE marker may survive as a forwardable header — a profile identity '
                . 'must never cross the tunnel',
            );
        }
    }

    /**
     * SRV-M16 (forwarded-header trust, relay leg): a spoofed X-Real-IP must not
     * choose the rate-limit key.
     *
     * `buildRequest()` asserts the trusted loopback peer (RELAY_REMOTE_IP) for
     * every relayed request — the resolver's peer gate therefore CANNOT protect
     * this path; the header strip is the only gate. The shared DTO's denylist
     * names x-forwarded-for but NOT x-real-ip, and `TrustedProxyResolver::resolve()`
     * trusts X-Real-IP once the peer is trusted (nginx overwrites it — but a
     * relay envelope producer is not nginx). Without the strip, a malicious or
     * regression-prone producer picks the limiter identity for every IP-keyed
     * route (register/refresh/jwks/WebAuthn/DLNA allowlist) at will. RED ON THE
     * HONORED SPOOF: the captured request must resolve the truthful loopback
     * marker, never the injected address.
     */
    public function test_a_producer_supplied_x_real_ip_cannot_choose_the_rate_limit_key(): void
    {
        /** @var \Phlix\Server\Http\Request|null $captured */
        $captured = null;
        $dispatcher = static function (\Phlix\Server\Http\Request $req) use (&$captured): \Phlix\Server\Http\Response {
            $captured = $req;
            return (new \Phlix\Server\Http\Response())->json(['ok' => true]);
        };

        $consumer = $this->createConsumer(null, $dispatcher);
        $this->activate($consumer);

        $envelope = new \Phlix\Shared\Relay\RelayHttpRequest(
            'POST',
            '/api/v1/auth/register',
            '',
            [
                'X-Phlix-Relay-User' => 'user-42',
                'X-Real-IP' => '9.9.9.9',
            ],
            '',
        );
        $this->hub->fireMessage($this->codec->encode(RelayFrameType::HTTP_REQUEST, 0x80000003, $envelope->toJson()));

        $this->assertNotNull($captured);
        foreach ($captured->headers as $name => $_value) {
            $this->assertStringNotContainsStringIgnoringCase(
                'real-ip',
                (string) $name,
                'a producer-supplied X-Real-IP must never survive into a relayed request',
            );
        }
        $this->assertSame(
            '127.0.0.1',
            $captured->getTrustedClientIp(),
            'relayed traffic must key to the truthful loopback marker — an injected X-Real-IP '
            . 'may never mint a fresh (or borrowed) rate-limit bucket',
        );
    }

    /**
     * SRV-M16 (forwarded-header trust, relay leg): the whole `x-forwarded-*`
     * family must never cross the tunnel. X-Forwarded-Proto is consumed
     * un-gated by CallbackUrl (OAuth redirect scheme) and QuickConnect
     * (advertised server URL); X-Forwarded-Host/Port ride the same doctrine.
     * The hub strips this family at its edge — but the server's own S301
     * precedent states it MUST NOT depend on that. RED ON ANY SURVIVING COPY.
     */
    public function test_the_forwarded_header_family_never_crosses_the_tunnel(): void
    {
        /** @var \Phlix\Server\Http\Request|null $captured */
        $captured = null;
        $dispatcher = static function (\Phlix\Server\Http\Request $req) use (&$captured): \Phlix\Server\Http\Response {
            $captured = $req;
            return (new \Phlix\Server\Http\Response())->json(['ok' => true]);
        };

        $consumer = $this->createConsumer(null, $dispatcher);
        $this->activate($consumer);

        $envelope = new \Phlix\Shared\Relay\RelayHttpRequest(
            'GET',
            '/api/v1/libraries',
            '',
            [
                'X-Phlix-Relay-User' => 'user-42',
                'X-Forwarded-Proto' => 'https',
                'X-Forwarded-Host' => 'evil.test',
                'X-Forwarded-Port' => '443',
                'X-Forwarded-For' => '6.6.6.6',
            ],
            '',
        );
        $this->hub->fireMessage($this->codec->encode(RelayFrameType::HTTP_REQUEST, 0x80000003, $envelope->toJson()));

        $this->assertNotNull($captured);
        foreach ($captured->headers as $name => $_value) {
            $this->assertStringStartsNotWith(
                'x-forwarded-',
                strtolower((string) $name),
                'no x-forwarded-* header may survive as a forwardable header on the relay path',
            );
        }
    }

    /**
     * Re-pin of the DTO-leg XFF law AT THIS SEAM: the leftmost-forwarded
     * client claim is already dropped by `withoutForbiddenHeaders()`; this
     * keeps the full family law honest even if that shared denylist is ever
     * narrowed (the prefix strip here is the belt). GREEN PRE- AND POST-CURE.
     */
    public function test_a_spoofed_forwarded_for_never_reaches_the_router(): void
    {
        /** @var \Phlix\Server\Http\Request|null $captured */
        $captured = null;
        $dispatcher = static function (\Phlix\Server\Http\Request $req) use (&$captured): \Phlix\Server\Http\Response {
            $captured = $req;
            return (new \Phlix\Server\Http\Response())->json(['ok' => true]);
        };

        $consumer = $this->createConsumer(null, $dispatcher);
        $this->activate($consumer);

        $envelope = new \Phlix\Shared\Relay\RelayHttpRequest(
            'GET',
            '/api/v1/libraries',
            '',
            [
                'X-Phlix-Relay-User' => 'user-42',
                'X-Forwarded-For' => '6.6.6.6, 5.5.5.5',
            ],
            '',
        );
        $this->hub->fireMessage($this->codec->encode(RelayFrameType::HTTP_REQUEST, 0x80000003, $envelope->toJson()));

        $this->assertNotNull($captured);
        $this->assertNull($captured->getHeader('X-Forwarded-For'));
        $this->assertSame('127.0.0.1', $captured->getTrustedClientIp());
    }

    /**
     * SRV-M16 follow-up (review server__srphp Info, closeout batch 2026-11-04):
     * the chunked HEAD+BODY+END request leg must carry the SAME forwarded-
     * stripping law as the single-frame leg pinned above. `RelayHttpRequestHead`
     * itself performs zero header stripping — the leg is protected ONLY by its
     * convergence into buildRequest(), the single `new ServerRequest()` site
     * in src/. This pin drives a forged X-Real-IP + x-forwarded-* family
     * through the HEAD frame to the END-triggered dispatch: RED if the chunk
     * accumulator ever bypasses the funnel (e.g. builds the request directly).
     */
    public function test_the_forwarded_family_is_stripped_on_the_chunked_head_leg_too(): void
    {
        /** @var \Phlix\Server\Http\Request|null $captured */
        $captured = null;
        $dispatcher = static function (\Phlix\Server\Http\Request $req) use (&$captured): \Phlix\Server\Http\Response {
            $captured = $req;
            return (new \Phlix\Server\Http\Response())->json(['ok' => true]);
        };

        $consumer = $this->createConsumer(null, $dispatcher);
        $this->activate($consumer);

        $requestId = 0x90000011;
        $body = 'relay-strip-probe';
        $head = (new \Phlix\Shared\Relay\RelayHttpRequestHead(
            'POST',
            '/api/v1/auth/register',
            '',
            [
                'Content-Type' => 'application/octet-stream',
                'X-Phlix-Relay-User' => 'user-42',
                'X-Real-IP' => '9.9.9.9',
                'X-Forwarded-For' => '6.6.6.6',
                'X-Forwarded-Host' => 'evil.test',
            ],
        ))->withBodySize(strlen($body));

        $this->hub->fireMessage($this->codec->encode(
            RelayFrameType::HTTP_REQUEST,
            $requestId,
            \Phlix\Shared\Relay\RelayHttpRequestCodec::encodeHead($head),
        ));
        foreach (\Phlix\Shared\Relay\RelayHttpRequestCodec::chunkBody($body) as $bodyChunk) {
            $this->hub->fireMessage($this->codec->encode(RelayFrameType::HTTP_REQUEST, $requestId, $bodyChunk));
        }
        $this->hub->fireMessage($this->codec->encode(
            RelayFrameType::HTTP_REQUEST,
            $requestId,
            \Phlix\Shared\Relay\RelayHttpRequestCodec::encodeEnd(),
        ));

        $this->assertNotNull($captured, 'the END chunk must dispatch the reassembled request');
        foreach ($captured->headers as $name => $_value) {
            $lower = strtolower((string) $name);
            $this->assertStringNotContainsString(
                'real-ip',
                $lower,
                'the chunked head leg must not let a producer-supplied X-Real-IP survive',
            );
            $this->assertStringStartsNotWith(
                'x-forwarded-',
                $lower,
                'the chunked head leg must not let the x-forwarded-* family survive',
            );
        }
        $this->assertSame(
            '127.0.0.1',
            $captured->getTrustedClientIp(),
            'chunked-leg relay traffic must key to the loopback marker exactly like the single-frame leg',
        );
    }

    /**
     * CONTROL against an over-broad strip: ordinary client headers still cross
     * the tunnel (device identity and content-type ride every legit SPA call)
     * and the hub-stamped principal still lands. RED IF THE CURE BLINDS THE
     * RELAY PATH.
     */
    public function test_ordinary_headers_still_cross_the_tunnel(): void
    {
        /** @var \Phlix\Server\Http\Request|null $captured */
        $captured = null;
        $dispatcher = static function (\Phlix\Server\Http\Request $req) use (&$captured): \Phlix\Server\Http\Response {
            $captured = $req;
            return (new \Phlix\Server\Http\Response())->json(['ok' => true]);
        };

        $consumer = $this->createConsumer(null, $dispatcher);
        $this->activate($consumer);

        $envelope = new \Phlix\Shared\Relay\RelayHttpRequest(
            'GET',
            '/api/v1/libraries',
            '',
            [
                'X-Phlix-Relay-User' => 'user-42',
                'X-Device-Id' => 'dev-77',
                'X-Phlix-Device-Type' => 'tv',
                'Accept-Language' => 'en',
            ],
            '',
        );
        $this->hub->fireMessage($this->codec->encode(RelayFrameType::HTTP_REQUEST, 0x80000003, $envelope->toJson()));

        $this->assertNotNull($captured);
        $this->assertSame('dev-77', $captured->getHeader('X-Device-Id'));
        $this->assertSame('tv', $captured->getHeader('X-Phlix-Device-Type'));
        $this->assertSame('en', $captured->getHeader('Accept-Language'));
        $this->assertSame('user-42', $captured->userId);
    }

    /**
     * NO SERVER IDENTITY WITHOUT A LINKAGE ROW: the resolver is the ONLY door
     * to a server identity. A principal that maps to nothing keeps the raw
     * hub-stamped UUID (auth-presence + log attribution — the pre-S301
     * behaviour) but grants NO server identity, so the server-side protections
     * that resolve against own user rows (RatingGate, per-profile stream
     * limits) stay inert for it. The resolver's null is what the stream path's
     * honest `profile_not_found` refusal reports.
     */
    public function test_unmapped_principal_grants_no_server_identity(): void
    {
        /** @var \Phlix\Server\Http\Request|null $captured */
        $captured = null;
        $dispatcher = static function (\Phlix\Server\Http\Request $req) use (&$captured): \Phlix\Server\Http\Response {
            $captured = $req;
            return (new \Phlix\Server\Http\Response())->json(['ok' => true]);
        };

        // The store maps NOTHING — no linkage row exists.
        $identities = $this->createMock(\Phlix\Auth\UserIdentityRepository::class);
        $identities->method('findByProviderExternalId')->willReturn(null);

        $consumer = $this->createConsumer(
            null,
            $dispatcher,
            null,
            new RelayIdentityResolver($identities),
        );
        $this->activate($consumer);

        $envelope = new \Phlix\Shared\Relay\RelayHttpRequest(
            'GET',
            '/api/v1/libraries',
            '',
            // A value that no `user_identities` row backs: whatever it names, the
            // resolver must refuse to turn it into a server identity.
            ['X-Phlix-Relay-User' => 'user-42'],
            '',
        );
        $this->hub->fireMessage($this->codec->encode(RelayFrameType::HTTP_REQUEST, 0x80000004, $envelope->toJson()));

        $this->assertNotNull($captured);
        $this->assertSame(
            'user-42',
            $captured->userId,
            'the hub-stamped UUID is kept for auth-presence, but NO server identity may be '
            . 'granted without a server-side linkage row',
        );
    }

    public function test_http_request_strips_smuggled_auth_and_cookie_headers(): void
    {
        /** @var \Phlix\Server\Http\Request|null $captured */
        $captured = null;
        $dispatcher = static function (\Phlix\Server\Http\Request $req) use (&$captured): \Phlix\Server\Http\Response {
            $captured = $req;
            return (new \Phlix\Server\Http\Response())->json(['ok' => true]);
        };

        $consumer = $this->createConsumer(null, $dispatcher);
        $this->activate($consumer);

        // A relay producer tries to smuggle its own credentials.
        $envelope = new \Phlix\Shared\Relay\RelayHttpRequest(
            'GET',
            '/api/v1/libraries',
            '',
            [
                'Accept' => 'application/json',
                'Authorization' => 'Bearer evil',
                'Cookie' => 'phlix_session=stolen',
                'X-Phlix-Relay-User' => 'owner-1',
            ],
            '',
        );
        $this->hub->fireMessage($this->codec->encode(RelayFrameType::HTTP_REQUEST, 21, $envelope->toJson()));

        $this->assertNotNull($captured);

        // Neither the smuggled Authorization nor Cookie may reach the dispatcher,
        // case-insensitively, so AuthMiddleware cannot be tricked.
        foreach ($captured->headers as $name => $_value) {
            $this->assertNotSame('authorization', strtolower($name), 'Authorization must be stripped from relayed request');
            $this->assertNotSame('cookie', strtolower($name), 'Cookie must be stripped from relayed request');
            $this->assertNotSame('x-phlix-relay-user', strtolower($name), 'x-phlix-relay-user must not survive as a forwardable header');
        }

        // The benign header survives.
        $this->assertSame('application/json', $captured->headers['Accept'] ?? null);

        // The hub-stamped identity is still injected so relay browse works.
        $this->assertSame('owner-1', $captured->userId);
    }

    public function test_http_request_ignores_spoofed_x_forwarded_for(): void
    {
        /** @var \Phlix\Server\Http\Request|null $captured */
        $captured = null;
        $dispatcher = static function (\Phlix\Server\Http\Request $req) use (&$captured): \Phlix\Server\Http\Response {
            $captured = $req;
            return (new \Phlix\Server\Http\Response())->json(['ok' => true]);
        };

        $consumer = $this->createConsumer(null, $dispatcher);
        $this->activate($consumer);

        $envelope = new \Phlix\Shared\Relay\RelayHttpRequest(
            'GET',
            '/api/v1/libraries',
            '',
            ['X-Forwarded-For' => '203.0.113.7, 10.0.0.1'],
            '',
        );
        $this->hub->fireMessage($this->codec->encode(RelayFrameType::HTTP_REQUEST, 22, $envelope->toJson()));

        $this->assertNotNull($captured);

        // remoteIp must come from the relay session (loopback marker), never the
        // producer-suppliable x-forwarded-for value.
        $this->assertNotSame('203.0.113.7', $captured->remoteIp);
        $this->assertSame('127.0.0.1', $captured->remoteIp);

        // And the spoofable header itself must not be forwarded.
        foreach ($captured->headers as $name => $_value) {
            $this->assertNotSame('x-forwarded-for', strtolower($name), 'x-forwarded-for must be stripped from relayed request');
        }
    }

    public function test_http_request_large_body_fragments_across_frames(): void
    {
        $bigBody = str_repeat('x', 200000); // > 3 frames at 65534 bytes
        $dispatcher = static function (\Phlix\Server\Http\Request $req) use ($bigBody): \Phlix\Server\Http\Response {
            $res = new \Phlix\Server\Http\Response();
            $res->body = $bigBody;
            $res->statusCode = 200;
            return $res;
        };

        $consumer = $this->createConsumer(null, $dispatcher);
        $this->activate($consumer);

        $envelope = new \Phlix\Shared\Relay\RelayHttpRequest('GET', '/api/v1/media', '', [], '');
        $this->hub->fireMessage($this->codec->encode(RelayFrameType::HTTP_REQUEST, 42, $envelope->toJson()));

        // HELLO + HEAD + (multiple BODY) + END — proves fragmentation happened.
        $this->assertGreaterThan(4, count($this->hub->sent));
        $result = $this->collectHttpResponse();
        $this->assertSame(200, $result['status']);
        $this->assertSame($bigBody, $result['body']);
    }

    public function test_http_request_without_dispatcher_replies_503(): void
    {
        $consumer = $this->createConsumer(); // no dispatcher
        $this->activate($consumer);

        $envelope = new \Phlix\Shared\Relay\RelayHttpRequest('GET', '/api/v1/libraries', '', [], '');
        $this->hub->fireMessage($this->codec->encode(RelayFrameType::HTTP_REQUEST, 9, $envelope->toJson()));

        $result = $this->collectHttpResponse();
        $this->assertSame(503, $result['status']);
    }

    public function test_http_request_malformed_envelope_replies_400(): void
    {
        $dispatcher = static fn (\Phlix\Server\Http\Request $req): \Phlix\Server\Http\Response
            => new \Phlix\Server\Http\Response();

        $consumer = $this->createConsumer(null, $dispatcher);
        $this->activate($consumer);

        $this->hub->fireMessage($this->codec->encode(RelayFrameType::HTTP_REQUEST, 11, 'not json'));

        $result = $this->collectHttpResponse();
        $this->assertSame(400, $result['status']);
    }

    // -- HB-2.1: chunked request-body reassembly (HEAD + BODY* + END) ----------

    /**
     * A >64KB binary body (NUL/0xFF bytes) split across HEAD + N·BODY + END
     * frames is reassembled byte-identically and dispatched as one request.
     */
    public function test_http_request_chunked_reassembles_binary_body_and_dispatches(): void
    {
        /** @var \Phlix\Server\Http\Request|null $captured */
        $captured = null;
        $dispatchCount = 0;
        $dispatcher = static function (\Phlix\Server\Http\Request $req) use (
            &$captured,
            &$dispatchCount,
        ): \Phlix\Server\Http\Response {
            $dispatchCount++;
            $captured = $req;
            return (new \Phlix\Server\Http\Response())->json(['ok' => true]);
        };

        $consumer = $this->createConsumer(null, $dispatcher);
        $this->activate($consumer);

        // Binary body > 64KB (spans >2 BODY frames at 65534 bytes) with the
        // full byte range incl NUL and 0xFF so a text/base64 path would corrupt it.
        $body = '';
        for ($i = 0; $i < 140000; $i++) {
            $body .= chr($i % 256);
        }
        $this->assertGreaterThan(65534 * 2, strlen($body));

        $requestId = 0x90000007;
        $head = (new \Phlix\Shared\Relay\RelayHttpRequestHead(
            'POST',
            '/api/v1/media/abc/poster',
            'replace=1',
            ['Content-Type' => 'application/octet-stream', 'X-Phlix-Relay-User' => 'owner-9'],
        ))->withBodySize(strlen($body));

        $this->hub->fireMessage($this->codec->encode(
            RelayFrameType::HTTP_REQUEST,
            $requestId,
            \Phlix\Shared\Relay\RelayHttpRequestCodec::encodeHead($head),
        ));
        $bodyFrameCount = 0;
        foreach (\Phlix\Shared\Relay\RelayHttpRequestCodec::chunkBody($body) as $bodyChunk) {
            $bodyFrameCount++;
            $this->hub->fireMessage($this->codec->encode(RelayFrameType::HTTP_REQUEST, $requestId, $bodyChunk));
        }
        $this->assertGreaterThan(2, $bodyFrameCount, 'body must fragment across multiple BODY frames');
        // Nothing dispatched until END arrives. Counted through $dispatchCount —
        // assertNull($captured) here would pin the capture variable to null for
        // every later use, including the real check below.
        $this->assertSame(0, $dispatchCount, 'request must not dispatch before the END chunk');

        $this->hub->fireMessage($this->codec->encode(
            RelayFrameType::HTTP_REQUEST,
            $requestId,
            \Phlix\Shared\Relay\RelayHttpRequestCodec::encodeEnd(),
        ));

        // The dispatcher saw a faithfully-reassembled request.
        $this->assertNotNull($captured);
        $this->assertSame('POST', $captured->method);
        $this->assertSame('/api/v1/media/abc/poster', $captured->path);
        $this->assertSame('replace=1', $captured->queryString);
        $this->assertSame($body, $captured->rawBody, 'reassembled body must be byte-identical');
        $this->assertSame(strlen($body), strlen($captured->rawBody));
        $this->assertSame('application/octet-stream', $captured->headers['Content-Type'] ?? null);
        // The forwarded relay user still authenticates the request.
        $this->assertSame('owner-9', $captured->userId);

        // The response streamed back on the same request id.
        $result = $this->collectHttpResponse();
        $this->assertSame($requestId, $result['request_id']);
        $this->assertSame(200, $result['status']);

        // The accumulator was finalized/cleared — no memory left behind.
        $this->assertSame(0, $this->pendingAccumulatorCount($consumer));
    }

    /**
     * The legacy single-frame JSON envelope path (small body) is untouched.
     */
    public function test_http_request_legacy_single_frame_with_body_still_dispatches(): void
    {
        /** @var \Phlix\Server\Http\Request|null $captured */
        $captured = null;
        $dispatcher = static function (\Phlix\Server\Http\Request $req) use (&$captured): \Phlix\Server\Http\Response {
            $captured = $req;
            return (new \Phlix\Server\Http\Response())->json(['ok' => true]);
        };

        $consumer = $this->createConsumer(null, $dispatcher);
        $this->activate($consumer);

        $smallBody = json_encode(['rating' => 8], JSON_THROW_ON_ERROR);
        $envelope = new \Phlix\Shared\Relay\RelayHttpRequest(
            'PUT',
            '/api/v1/media/abc/rating',
            '',
            ['Content-Type' => 'application/json', 'X-Phlix-Relay-User' => 'owner-3'],
            $smallBody,
        );
        // toJson() begins with '{', selecting the legacy path.
        $this->hub->fireMessage($this->codec->encode(RelayFrameType::HTTP_REQUEST, 33, $envelope->toJson()));

        $this->assertNotNull($captured);
        $this->assertSame('PUT', $captured->method);
        $this->assertSame($smallBody, $captured->rawBody);
        $this->assertSame('owner-3', $captured->userId);
        $this->assertSame(0, $this->pendingAccumulatorCount($consumer), 'legacy path opens no accumulator');

        $result = $this->collectHttpResponse();
        $this->assertSame(200, $result['status']);
    }

    public function test_http_request_body_chunk_without_head_replies_400(): void
    {
        $dispatcher = static fn (\Phlix\Server\Http\Request $req): \Phlix\Server\Http\Response
            => new \Phlix\Server\Http\Response();
        $consumer = $this->createConsumer(null, $dispatcher);
        $this->activate($consumer);

        $this->hub->fireMessage($this->codec->encode(
            RelayFrameType::HTTP_REQUEST,
            51,
            \Phlix\Shared\Relay\RelayHttpRequestCodec::encodeBody('orphan bytes'),
        ));

        $result = $this->collectHttpResponse();
        $this->assertSame(400, $result['status']);
        $this->assertSame(0, $this->pendingAccumulatorCount($consumer));
    }

    public function test_http_request_end_chunk_without_head_replies_400(): void
    {
        $dispatcher = static fn (\Phlix\Server\Http\Request $req): \Phlix\Server\Http\Response
            => new \Phlix\Server\Http\Response();
        $consumer = $this->createConsumer(null, $dispatcher);
        $this->activate($consumer);

        $this->hub->fireMessage($this->codec->encode(
            RelayFrameType::HTTP_REQUEST,
            52,
            \Phlix\Shared\Relay\RelayHttpRequestCodec::encodeEnd(),
        ));

        $result = $this->collectHttpResponse();
        $this->assertSame(400, $result['status']);
        $this->assertSame(0, $this->pendingAccumulatorCount($consumer));
    }

    public function test_http_request_duplicate_head_replies_400_and_clears(): void
    {
        $dispatcher = static fn (\Phlix\Server\Http\Request $req): \Phlix\Server\Http\Response
            => new \Phlix\Server\Http\Response();
        $consumer = $this->createConsumer(null, $dispatcher);
        $this->activate($consumer);

        $head = new \Phlix\Shared\Relay\RelayHttpRequestHead('POST', '/api/v1/media/abc/watched', '', []);
        $frame = $this->codec->encode(
            RelayFrameType::HTTP_REQUEST,
            53,
            \Phlix\Shared\Relay\RelayHttpRequestCodec::encodeHead($head),
        );

        $this->hub->fireMessage($frame); // first HEAD — accumulates, no output
        $this->assertSame(1, $this->pendingAccumulatorCount($consumer));

        $this->hub->fireMessage($frame); // duplicate HEAD — 400 + drop

        $result = $this->collectHttpResponse();
        $this->assertSame(400, $result['status']);
        $this->assertSame(0, $this->pendingAccumulatorCount($consumer), 'duplicate HEAD must clear the accumulator');
    }

    public function test_http_request_malformed_head_chunk_replies_400(): void
    {
        $dispatcher = static fn (\Phlix\Server\Http\Request $req): \Phlix\Server\Http\Response
            => new \Phlix\Server\Http\Response();
        $consumer = $this->createConsumer(null, $dispatcher);
        $this->activate($consumer);

        // Tag byte HEAD (0x01) but the JSON that follows is garbage.
        $badHead = chr(\Phlix\Shared\Relay\RelayHttpRequestCodec::TAG_HEAD) . 'not json at all';
        $this->hub->fireMessage($this->codec->encode(RelayFrameType::HTTP_REQUEST, 54, $badHead));

        $result = $this->collectHttpResponse();
        $this->assertSame(400, $result['status']);
        $this->assertSame(0, $this->pendingAccumulatorCount($consumer));
    }

    /**
     * A body that grows past the reassembly cap is dropped with 413 and its
     * accumulator cleared (no throw escapes, no unbounded growth). The size is
     * seeded via reflection so the test stays fast and deterministic rather than
     * shovelling 25 MiB through the framer.
     */
    public function test_http_request_body_overflow_replies_413_and_clears(): void
    {
        $dispatcher = static fn (\Phlix\Server\Http\Request $req): \Phlix\Server\Http\Response
            => new \Phlix\Server\Http\Response();
        $consumer = $this->createConsumer(null, $dispatcher);
        $this->activate($consumer);

        $requestId = 55;

        // Open a real accumulator with a HEAD frame.
        $head = new \Phlix\Shared\Relay\RelayHttpRequestHead('POST', '/api/v1/upload', '', []);
        $this->hub->fireMessage($this->codec->encode(
            RelayFrameType::HTTP_REQUEST,
            $requestId,
            \Phlix\Shared\Relay\RelayHttpRequestCodec::encodeHead($head),
        ));

        // Seed its accumulated size to just under the cap via reflection.
        $capRef = new \ReflectionClassConstant(RelayConsumer::class, 'MAX_REASSEMBLED_REQUEST_BODY');
        $cap = (int) $capRef->getValue();
        $accProp = new \ReflectionProperty(RelayConsumer::class, 'requestAccumulators');
        /** @var array<int, array{head: mixed, body: string, size: int}> $acc */
        $acc = $accProp->getValue($consumer);
        $acc[$requestId]['size'] = $cap - 10;
        $accProp->setValue($consumer, $acc);

        // One more BODY frame (65534 bytes) tips it over the cap.
        $this->hub->fireMessage($this->codec->encode(
            RelayFrameType::HTTP_REQUEST,
            $requestId,
            \Phlix\Shared\Relay\RelayHttpRequestCodec::encodeBody(str_repeat("\xff", 65534)),
        ));

        $result = $this->collectHttpResponse();
        $this->assertSame(413, $result['status']);
        $this->assertSame(0, $this->pendingAccumulatorCount($consumer), 'overflow must clear the accumulator');
    }

    public function test_http_cancel_clears_pending_chunk_accumulator(): void
    {
        $dispatcher = static fn (\Phlix\Server\Http\Request $req): \Phlix\Server\Http\Response
            => new \Phlix\Server\Http\Response();
        $consumer = $this->createConsumer(null, $dispatcher);
        $this->activate($consumer);

        $requestId = 56;
        $head = new \Phlix\Shared\Relay\RelayHttpRequestHead('POST', '/api/v1/upload', '', []);
        $this->hub->fireMessage($this->codec->encode(
            RelayFrameType::HTTP_REQUEST,
            $requestId,
            \Phlix\Shared\Relay\RelayHttpRequestCodec::encodeHead($head),
        ));
        $this->hub->fireMessage($this->codec->encode(
            RelayFrameType::HTTP_REQUEST,
            $requestId,
            \Phlix\Shared\Relay\RelayHttpRequestCodec::encodeBody('partial'),
        ));
        $this->assertSame(1, $this->pendingAccumulatorCount($consumer));

        // The hub cancels the in-flight request before END.
        $this->hub->fireMessage($this->codec->encode(RelayFrameType::HTTP_CANCEL, $requestId, ''));

        $this->assertSame(0, $this->pendingAccumulatorCount($consumer), 'cancel must drop the partial assembly');
    }

    /**
     * SV-4.2 ([S-F23], X1 server half): an HTTP_CANCEL frame kills any on-demand
     * ffmpeg encode tracked for that request id in the segment-process registry,
     * so an abandoned scrub-storm segment stops burning CPU immediately. The
     * registry's signal sender is injected so no real process is touched.
     */
    public function test_http_cancel_kills_tracked_segment_encode(): void
    {
        $dispatcher = static fn (\Phlix\Server\Http\Request $req): \Phlix\Server\Http\Response
            => new \Phlix\Server\Http\Response();
        $consumer = $this->createConsumer(null, $dispatcher);

        $signalled = [];
        $registry = new \Phlix\Media\Transcoding\SegmentProcessRegistry(
            null,
            static function (int $pid, int $signal) use (&$signalled): void {
                $signalled[] = $pid;
            },
            static fn (int $pid): bool => false,
            0.01,
            // No-op temp cleaner so the test touches no real files.
            static function (string $key): void {
            },
        );
        $consumer->setSegmentProcessRegistry($registry);
        $this->activate($consumer);

        $requestId = 77;
        // An on-demand encode is tracked by its SEGMENT PATH but grouped under the
        // hub channel/request id (as the live dispatch path does), so a cancel that
        // arrives with only the channel id can still find and kill it — this is the
        // finding-#3 fix (the old code keyed the kill on the channel id directly,
        // which never matched the segment-path key → an inert 0-op).
        $registry->register('/tmp/hls/job/seg-00007.ts', 9090, (string) $requestId);
        $this->assertSame(1, $registry->registeredKeyCount());
        $this->assertSame(1, $registry->registeredGroupCount());

        // The hub cancels the request.
        $this->hub->fireMessage($this->codec->encode(RelayFrameType::HTTP_CANCEL, $requestId, ''));

        $this->assertSame([9090], $signalled, 'HTTP_CANCEL must signal the tracked PID (not a 0-op)');
        $this->assertSame(0, $registry->registeredKeyCount(), 'kill must drop the entry — no leak');
        $this->assertSame(0, $registry->registeredGroupCount(), 'group torn down — no leak');
    }

    /**
     * SV-4.2 ([S-F23], X1): the relay dispatch publishes the hub channel/request
     * id as the relay cancel group into {@see \Phlix\Server\Http\RequestContext}
     * for the duration of the dispatch, so an on-demand encode the dispatcher
     * launches in-process registers under it and a later HTTP_CANCEL kills it by
     * channel id. This exercises the end-to-end threading (not a hand-registered
     * fixture): the dispatcher reads the group from RequestContext exactly as
     * TranscodeManager does.
     */
    public function test_relay_dispatch_publishes_cancel_group_so_cancel_finds_the_encode(): void
    {
        $signalled = [];
        $registry = new \Phlix\Media\Transcoding\SegmentProcessRegistry(
            null,
            static function (int $pid, int $signal) use (&$signalled): void {
                $signalled[] = $pid;
            },
            static fn (int $pid): bool => false,
            0.01,
            static function (string $key): void {
            },
        );

        // The dispatcher stands in for the app: it registers a segment encode
        // under the cancel group it reads from RequestContext (exactly as
        // TranscodeManager does when it launches an encode).
        $capturedGroup = null;
        $dispatcher = static function (\Phlix\Server\Http\Request $req) use (
            $registry,
            &$capturedGroup
        ): \Phlix\Server\Http\Response {
            $capturedGroup = \Phlix\Server\Http\RequestContext::getRelayCancelGroup();
            if ($capturedGroup !== null) {
                $registry->register('/tmp/hls/job/seg-00042.ts', 1212, $capturedGroup);
            }
            return new \Phlix\Server\Http\Response();
        };

        $consumer = $this->createConsumer(null, $dispatcher);
        $consumer->setSegmentProcessRegistry($registry);
        $this->activate($consumer);

        $requestId = 42;
        $envelope = new \Phlix\Shared\Relay\RelayHttpRequest(
            'GET',
            '/hls/job/seg-00042.ts',
            '',
            [],
            '',
        );
        $this->hub->fireMessage($this->codec->encode(
            RelayFrameType::HTTP_REQUEST,
            $requestId,
            $envelope->toJson(),
        ));

        $this->assertSame((string) $requestId, $capturedGroup, 'dispatch must publish the channel id as the cancel group');
        $this->assertSame(1, $registry->registeredGroupCount(), 'encode registered under the channel group');
        // After the dispatch the context must be cleared (no leak into the next request).
        $this->assertNull(\Phlix\Server\Http\RequestContext::getRelayCancelGroup(), 'cancel group cleared after dispatch');

        // Now the client abandons: HTTP_CANCEL with only the channel id kills it.
        $this->hub->fireMessage($this->codec->encode(RelayFrameType::HTTP_CANCEL, $requestId, ''));

        $this->assertSame([1212], $signalled, 'HTTP_CANCEL kills the encode launched during dispatch');
        $this->assertSame(0, $registry->registeredGroupCount(), 'group torn down — no leak');
    }

    /**
     * Read the number of in-flight chunked-request accumulators via reflection.
     */
    private function pendingAccumulatorCount(RelayConsumer $consumer): int
    {
        $prop = new \ReflectionProperty(RelayConsumer::class, 'requestAccumulators');
        /** @var array<int, mixed> $acc */
        $acc = $prop->getValue($consumer);

        return count($acc);
    }

    public function test_relay_config_with_auto_enable_derives_plaintext_ws_url_by_default(): void
    {
        // S38: relay TLS is INDEPENDENT of HTTP TLS and OFF by default, so even
        // an https hub derives a plaintext ws:// relay URL (the hub relay port is
        // plaintext by default; a wss handshake to it would hang forever).
        $config = new RelayConfig(enabled: false);
        $enabled = $config->withAutoEnable('https://hub.phlix.interserver.net');

        $this->assertTrue($enabled->enabled);
        $this->assertSame('ws://hub.phlix.interserver.net:8802', $enabled->buildHubRelayWsUrl());
    }

    public function test_relay_config_with_auto_enable_derives_wss_when_relay_tls_enabled(): void
    {
        // With relay TLS explicitly enabled (PHLIX_RELAY_TLS=1) the derived
        // scheme becomes wss:// even though it is decided independently of the
        // hub's https scheme.
        $config = new RelayConfig(enabled: false, relayTls: true);
        $enabled = $config->withAutoEnable('https://hub.phlix.interserver.net');
        $this->assertSame('wss://hub.phlix.interserver.net:8802', $enabled->buildHubRelayWsUrl());
    }

    public function test_relay_config_with_auto_enable_uses_ws_for_http_hub(): void
    {
        $config = new RelayConfig(enabled: false);
        $enabled = $config->withAutoEnable('http://localhost:8800');
        $this->assertSame('ws://localhost:8802', $enabled->buildHubRelayWsUrl());
    }

    public function test_relay_config_with_auto_enable_keeps_explicit_ws_url(): void
    {
        // S38: an explicit hubRelayWsUrl (PHLIX_RELAY_HUB_WS_URL / config
        // hub_relay_ws_url) is HIGHEST precedence and must NOT be overwritten by
        // the URL derived from the enrollment's hub_base_url.
        $config = new RelayConfig(enabled: false, hubRelayWsUrl: 'ws://explicit:9999');
        $enabled = $config->withAutoEnable('https://hub.phlix.interserver.net');
        $this->assertSame('ws://explicit:9999', $enabled->buildHubRelayWsUrl());
    }

    // ---------------------------------------------------------------------
    // S38: transport decision (TLS-vs-scheme) — the pure helper.
    // ---------------------------------------------------------------------

    private function bareConsumer(RelayConfig $config): RelayConsumer
    {
        return new RelayConsumer(
            $config,
            $this->createMockHubClient(),
            new StructuredLogger('relay', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]),
            'server-uuid-123',
        );
    }

    /**
     * @return array{address: string, useTls: bool, context: array<string, mixed>, protocol: class-string}
     */
    private function resolveTransport(RelayConfig $config, string $wsUrl): array
    {
        $m = new \ReflectionMethod(RelayConsumer::class, 'resolveHubTransport');
        /** @var array{address: string, useTls: bool, context: array<string, mixed>, protocol: class-string} $result */
        $result = $m->invoke($this->bareConsumer($config), $wsUrl);
        return $result;
    }

    /**
     * S301 live-proof finding: the client protocol class must be Ws (which
     * performs the upgrade handshake), never Websocket (the server-side
     * protocol — with it the handshake never starts, the HELLO sits buffered,
     * and the tunnel can never connect; measured live against a real hub).
     */
    public function test_transport_uses_the_client_ws_protocol(): void
    {
        foreach (['ws://hub.example.com:8802', 'wss://hub.example.com:8802'] as $wsUrl) {
            $t = $this->resolveTransport(new RelayConfig(), $wsUrl);
            $this->assertSame(
                \Workerman\Protocols\Ws::class,
                $t['protocol'],
                "{$wsUrl} must use the CLIENT-side Ws protocol, not the server-side Websocket",
            );
        }
    }

    public function test_transport_plaintext_for_ws_scheme(): void
    {
        $t = $this->resolveTransport(new RelayConfig(), 'ws://hub.example.com:8802');

        $this->assertFalse($t['useTls']);
        $this->assertSame('ws://hub.example.com:8802', $t['address']);
        $this->assertSame([], $t['context'], 'plaintext ws:// must attach no SSL context');
    }

    public function test_transport_tls_for_wss_scheme(): void
    {
        $t = $this->resolveTransport(new RelayConfig(), 'wss://hub.example.com:8802');

        $this->assertTrue($t['useTls']);
        // Workerman needs the ws:// address + transport=ssl for wss.
        $this->assertSame('ws://hub.example.com:8802', $t['address']);
        $this->assertArrayHasKey('ssl', $t['context']);
        /** @var array<string, mixed> $ssl */
        $ssl = $t['context']['ssl'];
        $this->assertTrue($ssl['verify_peer'], 'verification must default ON (secure)');
        $this->assertSame(RelayConfig::DEFAULT_TLS_CAFILE, $ssl['cafile']);
        $this->assertArrayNotHasKey('allow_self_signed', $ssl);
    }

    public function test_transport_tls_permissive_when_verify_disabled(): void
    {
        $config = new RelayConfig(requireTls: false, relayTlsVerify: false);
        $t = $this->resolveTransport($config, 'wss://hub.example.com:8802');

        $this->assertTrue($t['useTls']);
        /** @var array<string, mixed> $ssl */
        $ssl = $t['context']['ssl'];
        $this->assertFalse($ssl['verify_peer']);
        $this->assertTrue($ssl['allow_self_signed']);
    }

    public function test_transport_tls_uses_configured_cafile(): void
    {
        // Audit §3.2 era rotation: the pin used to hand a GHOST path
        // (/etc/custom/bundle.pem) to a builder that never touched the
        // filesystem. The builder now refuses unreadable anchors (loud dial
        // refusal — the cure), so the passthrough law is proven with a REAL
        // readable scratch bundle (content irrelevant pre-handshake; only
        // readability is the law under test).
        $ca = tempnam(sys_get_temp_dir(), 'phlix-relay-ca-');
        $this->assertIsString($ca);

        try {
            $config = new RelayConfig(requireTls: false, relayTlsCafile: $ca);
            $t = $this->resolveTransport($config, 'wss://hub.example.com:8802');

            /** @var array<string, mixed> $ssl */
            $ssl = $t['context']['ssl'];
            $this->assertSame($ca, $ssl['cafile']);
        } finally {
            @unlink($ca);
        }
    }

    /**
     * §3.2 dial-side mirror of the hub federation law: a CA bundle that is not
     * a readable file refuses the dial LOUD, naming the knob, the path, the
     * root-not-leaf anchor law (§5.2), and the exits. Call-site pin: deleting
     * the is_readable guard in buildSslContext reddens this directly (the
     * context would carry the ghost path again).
     */
    public function test_transport_tls_refuses_unreadable_cafile_loud(): void
    {
        $ghost = sys_get_temp_dir() . '/phlix-relay-ca-ghost-' . bin2hex(random_bytes(6)) . '.pem';
        $config = new RelayConfig(requireTls: false, relayTlsCafile: $ghost);

        try {
            $this->resolveTransport($config, 'wss://hub.example.com:8802');
            $this->fail('an unreadable CA anchor must refuse the dial, not hand OpenSSL a dead path');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString($ghost, $e->getMessage());
            $this->assertStringContainsString('PHLIX_RELAY_TLS_CAFILE', $e->getMessage());
            $this->assertStringContainsString('not a readable file', $e->getMessage());
            $this->assertStringContainsString('CA/root', $e->getMessage());
            $this->assertStringContainsString('leaf/fullchain', $e->getMessage());
        }
    }

    public function test_transport_tls_permissive_optout_never_consults_the_cafile(): void
    {
        // The verify opt-out arm must not trip the anchor refusal: PHLIX_-
        // RELAY_TLS_VERIFY=0 means "I know, let it dial" (self-signed hub).
        $config = new RelayConfig(requireTls: false, relayTlsVerify: false, relayTlsCafile: '/nonexistent/phlix-ghost-ca.pem');
        $t = $this->resolveTransport($config, 'wss://hub.example.com:8802');

        /** @var array<string, mixed> $ssl */
        $ssl = $t['context']['ssl'];
        $this->assertFalse($ssl['verify_peer']);
        $this->assertArrayNotHasKey('cafile', $ssl);
    }

    // ---------------------------------------------------------------------
    // S38: relay fork persists its state to the cross-process store.
    // ---------------------------------------------------------------------

    public function test_relay_fork_persists_active_then_disconnected_state(): void
    {
        $dir = sys_get_temp_dir() . '/phlix-relay-consumer-state-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);

        try {
            $store = new RelayStateStore($dir);
            $hub = new FakeRelayConnection('ws://hub.example.com:8802');

            $consumer = new RelayConsumer(
                new RelayConfig(
                    requireTls: false, // legacy plaintext fixtures (default is now ON)
                    enabled: true,
                    hubRelayWsUrl: 'ws://hub.example.com:8802',
                    localHttpAddress: '127.0.0.1:8096',
                ),
                $this->createMockHubClient(),
                new StructuredLogger('relay', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]),
                'server-uuid-123',
                hubConnectionFactory: static fn (string $url): AsyncTcpConnection => $hub,
                localConnectionFactory: static fn (string $url): AsyncTcpConnection
                    => new FakeRelayConnection($url),
                httpDispatcher: null,
                stateStore: $store,
            );

            $consumer->start();
            $hub->fireConnect();
            $hub->fireMessage($this->codec->encodeHelloAck('relay-session-1', 'tunnel-1'));

            $active = $store->readRelayState();
            $this->assertTrue($active['connected']);
            $this->assertTrue($active['active']);
            $this->assertNull($active['lastConnectError']);
            $this->assertSame(0, $active['reconnectAttempts']);

            // Simulate an unexpected tunnel close.
            $hub->close();

            $down = $store->readRelayState();
            $this->assertFalse($down['connected']);
            $this->assertFalse($down['active']);
            $this->assertNotNull($down['lastDisconnectTime']);
        } finally {
            foreach (glob($dir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
    }

    public function test_relay_fork_persists_not_enrolled_reason(): void
    {
        $dir = sys_get_temp_dir() . '/phlix-relay-consumer-noenroll-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);

        try {
            $store = new RelayStateStore($dir);

            // HubClient that reports NO enrollment.
            $hubClient = $this->createMock(HubClient::class);
            $hubClient->method('loadEnrollment')->willReturn(null);

            $consumer = new RelayConsumer(
                new RelayConfig(
                    requireTls: false, // legacy plaintext fixtures (default is now ON)
                    enabled: true,
                    hubRelayWsUrl: 'ws://hub.example.com:8802',
                ),
                $hubClient,
                new StructuredLogger('relay', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]),
                'server-uuid-123',
                hubConnectionFactory: static fn (string $url): AsyncTcpConnection
                    => new FakeRelayConnection($url),
                localConnectionFactory: static fn (string $url): AsyncTcpConnection
                    => new FakeRelayConnection($url),
                httpDispatcher: null,
                stateStore: $store,
            );

            $consumer->start();

            $state = $store->readRelayState();
            $this->assertFalse($state['connected']);
            $this->assertIsString($state['lastConnectError']);
            $this->assertStringContainsString('not enrolled', $state['lastConnectError']);
        } finally {
            foreach (glob($dir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
    }

    public function test_relay_fork_persists_no_endpoint_reason(): void
    {
        $dir = sys_get_temp_dir() . '/phlix-relay-consumer-noendpoint-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);

        try {
            $store = new RelayStateStore($dir);

            // Enabled but with no resolvable relay URL at all.
            $consumer = new RelayConsumer(
                new RelayConfig(requireTls: false, enabled: true),
                $this->createMockHubClient(),
                new StructuredLogger('relay', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]),
                'server-uuid-123',
                hubConnectionFactory: static fn (string $url): AsyncTcpConnection
                    => new FakeRelayConnection($url),
                localConnectionFactory: static fn (string $url): AsyncTcpConnection
                    => new FakeRelayConnection($url),
                httpDispatcher: null,
                stateStore: $store,
            );

            $consumer->start();

            $state = $store->readRelayState();
            $this->assertFalse($state['connected']);
            $this->assertIsString($state['lastConnectError']);
            $this->assertStringContainsString('no hub relay endpoint', $state['lastConnectError']);
        } finally {
            foreach (glob($dir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
    }

    // ---- R17-01: PHLIX_RELAY_REQUIRE_TLS fail-closed plaintext refusal ----

    public function test_require_tls_refuses_plaintext_dial_without_opening_socket(): void
    {
        $dir = sys_get_temp_dir() . '/phlix-relay-consumer-requiretls-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        $dialed = 0;

        try {
            $store = new RelayStateStore($dir);

            $consumer = new RelayConsumer(
                new RelayConfig(
                    enabled: true,
                    hubRelayWsUrl: 'ws://hub.example.com:8802',
                    requireTls: true,
                ),
                $this->createMockHubClient(),
                new StructuredLogger('relay', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]),
                'server-uuid-123',
                hubConnectionFactory: static function (string $url) use (&$dialed): AsyncTcpConnection {
                    $dialed++;
                    return new FakeRelayConnection($url);
                },
                localConnectionFactory: static fn (string $url): AsyncTcpConnection
                    => new FakeRelayConnection($url),
                httpDispatcher: null,
                stateStore: $store,
            );

            $consumer->start();

            $this->assertSame(0, $dialed, 'require_tls must refuse BEFORE any hub socket is opened');
            $state = $store->readRelayState();
            $this->assertFalse($state['connected']);
            $this->assertIsString($state['lastConnectError']);
            $this->assertStringContainsString('require_tls', $state['lastConnectError']);

            $consumer->stop();
        } finally {
            foreach (glob($dir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
    }

    public function test_require_tls_wins_over_plaintext_ack(): void
    {
        // An explicit allow_plaintext_tunnel ACK silences the M5 warning — it
        // must NOT be able to re-open a dial the hard gate refused.
        $refuse = new \ReflectionMethod(RelayConsumer::class, 'refusePlaintextUnderRequireTls');

        $consumer = new RelayConsumer(
            new RelayConfig(
                enabled: true,
                hubRelayWsUrl: 'ws://hub.example.com:8802',
                allowPlaintextTunnel: true,
                requireTls: true,
            ),
            $this->createMockHubClient(),
            new StructuredLogger('relay', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]),
            'server-uuid-123',
        );

        $this->assertTrue(
            $refuse->invoke($consumer, 'ws://hub.example.com:8802'),
            'require_tls must win over allow_plaintext_tunnel',
        );
    }

    public function test_require_tls_lets_wss_dial_and_stays_silent_when_off(): void
    {
        $refuse = new \ReflectionMethod(RelayConsumer::class, 'refusePlaintextUnderRequireTls');

        $mandated = new RelayConsumer(
            new RelayConfig(enabled: true, hubRelayWsUrl: 'wss://hub.example.com:8802', requireTls: true),
            $this->createMockHubClient(),
            new StructuredLogger('relay', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]),
            'server-uuid-123',
        );
        $this->assertFalse(
            $refuse->invoke($mandated, 'wss://hub.example.com:8802'),
            'a wss:// dial must pass the gate untouched',
        );

        $off = new RelayConsumer(
            new RelayConfig(requireTls: false, enabled: true, hubRelayWsUrl: 'ws://hub.example.com:8802'),
            $this->createMockHubClient(),
            new StructuredLogger('relay', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]),
            'server-uuid-123',
        );
        $this->assertFalse(
            $refuse->invoke($off, 'ws://hub.example.com:8802'),
            'knob off = today\'s warn-only behavior preserved byte-for-byte',
        );
    }

    public function test_relay_fork_persists_connect_throw_reason(): void
    {
        $dir = sys_get_temp_dir() . '/phlix-relay-consumer-connthrow-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);

        try {
            $store = new RelayStateStore($dir);

            // A hub connection whose connect() throws — exercises the connect()
            // catch branch (recordConnectError('connect() failed: …') +
            // scheduleReconnect() → writeRelayState()). openHubConnection() itself
            // succeeds (returns this double); the failure happens on connect().
            $throwingHub = new class ('ws://hub.example.com:8802') extends FakeRelayConnection {
                #[\Override]
                public function connect(): void
                {
                    throw new \RuntimeException('boom-socket');
                }
            };

            $consumer = new RelayConsumer(
                new RelayConfig(
                    requireTls: false, // legacy plaintext fixtures (default is now ON)
                    enabled: true,
                    hubRelayWsUrl: 'ws://hub.example.com:8802',
                ),
                $this->createMockHubClient(),
                new StructuredLogger('relay', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]),
                'server-uuid-123',
                hubConnectionFactory: static fn (string $url): AsyncTcpConnection => $throwingHub,
                localConnectionFactory: static fn (string $url): AsyncTcpConnection
                    => new FakeRelayConnection($url),
                httpDispatcher: null,
                stateStore: $store,
            );

            $consumer->start();

            $state = $store->readRelayState();
            $this->assertFalse($state['connected']);
            $this->assertFalse($state['active']);
            $this->assertIsString($state['lastConnectError']);
            $this->assertStringContainsString('connect() failed', $state['lastConnectError']);
            $this->assertStringContainsString('boom-socket', $state['lastConnectError']);
            $this->assertNotNull($state['lastConnectErrorAt']);
        } finally {
            foreach (glob($dir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
    }

    public function test_relay_fork_does_not_persist_tls_mismatch_advisory(): void
    {
        $dir = sys_get_temp_dir() . '/phlix-relay-consumer-tlswarn-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);

        try {
            $store = new RelayStateStore($dir);
            // The real openHubConnection rewrites wss->ws before constructing the
            // connection; here we hand back a pre-built ws:// fake so the raw
            // wss:// URL never reaches AsyncTcpConnection's protocol lookup.
            $hub = new FakeRelayConnection('ws://hub.example.com:8802');

            // Explicit wss:// URL but relay TLS NOT enabled. After S38's scheme
            // derivation fix this branch is only reachable via an explicit
            // wss:// override, and the transport still keys off the scheme
            // (genuine TLS) — so the tunnel is HEALTHY when the hub relay port
            // is TLS. The start-time heads-up is LOG-ONLY: it must NOT persist a
            // spurious `lastConnectError` down-reason (a false positive that
            // would mislead S40's Network Health panel into showing a "down
            // reason" while the tunnel is actually up).
            $consumer = new RelayConsumer(
                new RelayConfig(
                    requireTls: false, // legacy plaintext fixtures (default is now ON)
                    enabled: true,
                    hubRelayWsUrl: 'wss://hub.example.com:8802',
                    relayTls: false,
                ),
                $this->createMockHubClient(),
                new StructuredLogger('relay', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]),
                'server-uuid-123',
                hubConnectionFactory: static fn (string $url): AsyncTcpConnection => $hub,
                localConnectionFactory: static fn (string $url): AsyncTcpConnection
                    => new FakeRelayConnection($url),
                httpDispatcher: null,
                stateStore: $store,
            );

            $consumer->start();

            // The advisory branch fired (wss:// + relayTls=false), but it wrote
            // NO preemptive down-reason: the state store carries no hang-advisory.
            $afterStart = $store->readRelayState();
            $this->assertArrayNotHasKey('lastConnectError', $afterStart);

            // Complete a healthy handshake — the wss:// override to a TLS hub
            // relay port works fine — and confirm the persisted state reflects an
            // active tunnel with NO lingering/spurious connect-error down-reason.
            $hub->fireConnect();
            $hub->fireMessage($this->codec->encodeHelloAck('relay-session-1', 'tunnel-1'));

            $active = $store->readRelayState();
            $this->assertTrue($active['connected']);
            $this->assertTrue($active['active']);
            $this->assertNull($active['lastConnectError']);
        } finally {
            foreach (glob($dir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
    }

    // ---------------------------------------------------------------------
    // S40: activeSessions must track the live session count.
    //
    // The three original writeRelayState() call sites (HELLO_ACK, disconnect,
    // reconnect) all run with localConnections EMPTY, so `activeSessions` was
    // STRUCTURALLY pinned to 0 in /api/v1/health/relay and the admin relay
    // status endpoint even with live relayed sessions.
    // ---------------------------------------------------------------------

    /** Run $body with a temp state dir, cleaning up afterwards. */
    private function withStateDir(callable $body): void
    {
        $dir = sys_get_temp_dir() . '/phlix-relay-sessions-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);

        try {
            $body(new RelayStateStore($dir));
        } finally {
            foreach (glob($dir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
    }

    public function test_active_session_count_is_persisted_when_a_client_connects(): void
    {
        $this->withStateDir(function (RelayStateStore $store): void {
            $consumer = $this->createConsumer(null, null, $store);
            $this->activate($consumer);

            $this->assertSame(0, $store->readRelayState()['activeSessions']);

            $this->hub->fireMessage($this->codec->encode(
                RelayFrameType::CLIENT_CONNECT,
                1,
                json_encode(['client_id' => 'client-1', 'session_id' => 's1'], JSON_THROW_ON_ERROR),
            ));

            $this->assertSame(
                1,
                $store->readRelayState()['activeSessions'],
                'a live relayed session must be visible in the persisted state'
            );

            $this->hub->fireMessage($this->codec->encode(
                RelayFrameType::CLIENT_CONNECT,
                2,
                json_encode(['client_id' => 'client-2', 'session_id' => 's2'], JSON_THROW_ON_ERROR),
            ));

            $this->assertSame(2, $store->readRelayState()['activeSessions']);
        });
    }

    public function test_active_session_count_is_persisted_when_a_client_disconnects(): void
    {
        $this->withStateDir(function (RelayStateStore $store): void {
            $consumer = $this->createConsumer(null, null, $store);
            $this->activate($consumer);

            foreach ([1, 2] as $channel) {
                $this->hub->fireMessage($this->codec->encode(
                    RelayFrameType::CLIENT_CONNECT,
                    $channel,
                    json_encode(['client_id' => 'client-' . $channel, 'session_id' => 's'], JSON_THROW_ON_ERROR),
                ));
            }
            $this->assertSame(2, $store->readRelayState()['activeSessions']);

            // Hub-initiated close of channel 1 (closeLocalConnection path).
            $this->hub->fireMessage($this->codec->encode(
                RelayFrameType::CLIENT_DISCONNECT,
                1,
                json_encode(['client_id' => 'client-1'], JSON_THROW_ON_ERROR),
            ));
            $this->assertSame(1, $store->readRelayState()['activeSessions']);

            // Local-side close of channel 2 (onLocalClose path).
            $this->local(1)->close();
            $this->assertSame(0, $store->readRelayState()['activeSessions']);
        });
    }

    public function test_mass_session_close_coalesces_into_a_single_state_write(): void
    {
        // A tunnel drop closes every local connection in a tight loop, and each
        // close re-enters onLocalClose(). Without the suspend/flush guard that
        // would cost one atomic rewrite PER session. Probe: delete the state
        // file, then record — from inside each close() — whether it has
        // reappeared. Coalesced => nobody sees it; per-close writes => every
        // close after the first does.
        $dir = sys_get_temp_dir() . '/phlix-relay-burst-' . bin2hex(random_bytes(6));
        mkdir($dir, 0700, true);
        $path = $dir . '/' . RelayStateStore::RELAY_STATE_FILE;

        try {
            $store = new RelayStateStore($dir);
            $hub = new FakeRelayConnection('ws://hub.example.com:8802');
            /** @var \ArrayObject<int, bool> $seen */
            $seen = new \ArrayObject();

            $consumer = new RelayConsumer(
                new RelayConfig(
                    requireTls: false, // legacy plaintext fixtures (default is now ON)
                    enabled: true,
                    hubRelayWsUrl: 'ws://hub.example.com:8802',
                    localHttpAddress: '127.0.0.1:8096',
                ),
                $this->createMockHubClient(),
                new StructuredLogger('relay', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]),
                'server-uuid-123',
                hubConnectionFactory: static fn (string $url): AsyncTcpConnection => $hub,
                localConnectionFactory: static fn (string $url): AsyncTcpConnection
                    => new StateFileProbingConnection($url, $path, $seen),
                httpDispatcher: null,
                stateStore: $store,
            );

            $consumer->start();
            $hub->fireConnect();
            $hub->fireMessage($this->codec->encodeHelloAck('relay-session-1', 'tunnel-1'));

            foreach ([1, 2, 3] as $channel) {
                $hub->fireMessage($this->codec->encode(
                    RelayFrameType::CLIENT_CONNECT,
                    $channel,
                    json_encode(['client_id' => 'c' . $channel, 'session_id' => 's'], JSON_THROW_ON_ERROR),
                ));
            }
            $this->assertSame(3, $store->readRelayState()['activeSessions']);

            unlink($path);
            $hub->close();

            $this->assertSame(
                [false, false, false],
                $seen->getArrayCopy(),
                'the mass close must not rewrite the state file once per session'
            );
            $this->assertSame(0, $store->readRelayState()['activeSessions']);
            $this->assertFalse($store->readRelayState()['connected']);
        } finally {
            foreach (glob($dir . '/*') ?: [] as $f) {
                @unlink($f);
            }
            @rmdir($dir);
        }
    }

    public function test_relay_state_declares_its_refresh_cadence_for_the_staleness_gate(): void
    {
        $this->withStateDir(function (RelayStateStore $store): void {
            $consumer = $this->createConsumer(
                new RelayConfig(
                    requireTls: false, // legacy plaintext fixtures (default is now ON)
                    enabled: true,
                    hubRelayWsUrl: 'ws://hub.example.com:8802',
                    localHttpAddress: '127.0.0.1:8096',
                    pingInterval: 30,
                ),
                null,
                $store,
            );
            $this->activate($consumer);

            $state = $store->readRelayState();
            $this->assertSame(90, $state['staleAfterSeconds'], '3x the 30s ping cadence');
            $this->assertFalse(
                RelayStateStore::isStateStale($state),
                'a state file just written by a live fork is not stale'
            );
        });
    }

    /**
     * Ratified cadence-vector table for the v0.57 LivenessWindows adoption:
     * every reachable ping cadence must declare exactly max(30, ping*3) —
     * the values the pre-adoption expression produced (zero-behavior law),
     * now also proven to satisfy the shared 3x margin law at every pair.
     */
    public function test_relay_state_declares_the_ratified_staleness_vectors(): void
    {
        $this->withStateDir(function (RelayStateStore $store): void {
            $vectors = [1 => 30, 10 => 30, 11 => 33, 30 => 90, 1200 => 3600];
            foreach ($vectors as $pingInterval => $expected) {
                $consumer = $this->createConsumer(
                    new RelayConfig(
                        requireTls: false,
                        enabled: true,
                        hubRelayWsUrl: 'ws://hub.example.com:8802',
                        localHttpAddress: '127.0.0.1:8096',
                        pingInterval: $pingInterval,
                    ),
                    null,
                    $store,
                );
                $this->activate($consumer);

                $state = $store->readRelayState();
                $this->assertSame(
                    $expected,
                    $state['staleAfterSeconds'],
                    'cadence ' . $pingInterval . 's declares the ratified staleness window'
                );
                // The same pair, judged by the shared law it now runs through.
                LivenessWindows::new($pingInterval, $expected)->assertMargin();
            }
        });
    }

    /**
     * The VO refuses sub-second axes fail-fast; RelayConfig does NOT floor
     * pingInterval (envInt casts junk to 0), so the fold keeps the byte-exact
     * legacy floor value for that degenerate shape instead of newly crashing
     * a live worker. This test errors if the >=1 belt guard is removed.
     */
    public function test_relay_state_falls_back_to_the_floor_for_degenerate_ping_cadences(): void
    {
        $this->withStateDir(function (RelayStateStore $store): void {
            foreach ([0, -5] as $pingInterval) {
                $consumer = $this->createConsumer(
                    new RelayConfig(
                        requireTls: false,
                        enabled: true,
                        hubRelayWsUrl: 'ws://hub.example.com:8802',
                        localHttpAddress: '127.0.0.1:8096',
                        pingInterval: $pingInterval,
                    ),
                    null,
                    $store,
                );
                $this->activate($consumer);

                $this->assertSame(
                    30,
                    $store->readRelayState()['staleAfterSeconds'],
                    'degenerate cadence ' . $pingInterval . ' keeps the legacy floor value'
                );
            }
        });
    }

    /**
     * Overflow-regime pin (r1 Critical cure, srv-C5a): past the int-product
     * edge (ping cadence > intdiv(PHP_INT_MAX, 3)) the legacy expression
     * saturates to a FLOAT and was written silently — readers clamp it to
     * MAX_STALE_AFTER_SECONDS. The VO delegation must never newly crash the
     * write path there either: the belt skips delegation exactly when the
     * product left the int domain, so these cadences keep the byte-exact
     * pre-adoption value. The int-boundary row stays on the DELEGATED path
     * (product == 3x cadence fits, the shared law judges it and passes).
     * This test errors at the tip before the upper belt arm exists —
     * TypeError: LivenessWindows::new(): Argument #2 must be of type int.
     */
    public function test_relay_state_keeps_legacy_semantics_beyond_the_int_product_edge(): void
    {
        $this->withStateDir(function (RelayStateStore $store): void {
            // p => expected declared window; expected values are the raw
            // legacy product expressions (int regime stays int, overflow
            // regime saturates to float) — the same computation the
            // pre-adoption writer performed.
            $vectors = [
                intdiv(PHP_INT_MAX, 3) => intdiv(PHP_INT_MAX, 3) * 3,
                4611686018427387904 => 4611686018427387904 * 3,
                PHP_INT_MAX => PHP_INT_MAX * 3,
            ];
            foreach ($vectors as $pingInterval => $expected) {
                $consumer = $this->createConsumer(
                    new RelayConfig(
                        requireTls: false,
                        enabled: true,
                        hubRelayWsUrl: 'ws://hub.example.com:8802',
                        localHttpAddress: '127.0.0.1:8096',
                        pingInterval: $pingInterval,
                    ),
                    null,
                    $store,
                );
                $this->activate($consumer);

                $state = $store->readRelayState();
                $this->assertSame(
                    $expected,
                    $state['staleAfterSeconds'],
                    'cadence ' . $pingInterval . 's keeps the pre-adoption declared value'
                );
            }
        });
    }

    /**
     * Extinction tripwire (scan-based, own-coverage floor): the staleness
     * declaration must run through the shared LivenessWindows law, not a
     * silently re-inlined max(). Red at the pre-adoption parent; reddens
     * again if the adoption is ever re-inlined away.
     */
    public function test_the_staleness_writer_carries_the_liveness_windows_voice_print(): void
    {
        $source = file_get_contents(\dirname(__DIR__, 3) . '/src/Hub/RelayConsumer.php');
        $this->assertIsString($source);
        $this->assertStringContainsString(
            'LivenessWindows::new(',
            $source,
            'the cadence/reap pair must be judged by the shared VO (v0.57 adoption)'
        );
        $this->assertStringContainsString(
            '->assertMargin()',
            $source,
            'the 3x margin law must stay executable at the write path'
        );
        $this->assertStringContainsString(
            'use Phlix\Shared\Relay\LivenessWindows;',
            $source,
            'the family import must be named in the header'
        );
    }

    /**
     * Law non-vacuity: assertMargin is not decoration — a pair below the 3x
     * margin halts loudly. This is the arm the M1 mutation (site multiplier
     * weakened *3 -> *2) trips at the 30s default cadence.
     */
    public function test_the_3x_margin_law_convicts_a_decoupled_reap_window(): void
    {
        LivenessWindows::new(30, 90)->assertMargin();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('breaks the 3x margin');
        LivenessWindows::new(30, 60)->assertMargin();
    }

    // -----------------------------------------------------------------------
    // M2 rework (R-1..R-3): parked-stream safety across synchronous teardown,
    // local-flow-control object identity, and the previously untested M2
    // mechanisms (hub->local backlog, recv gate, both cap fail-loud paths,
    // park/resume END ordering, teardown flow-state reset, cross-channel FIFO).
    // -----------------------------------------------------------------------

    /** Read a private RelayConsumer property via reflection. */
    private function consumerState(RelayConsumer $consumer, string $property): mixed
    {
        $prop = new \ReflectionProperty(RelayConsumer::class, $property);

        return $prop->getValue($consumer);
    }

    /** Write a deterministic temp file of exactly $size bytes; return its path. */
    private function makeStreamFile(int $size): string
    {
        $path = sys_get_temp_dir() . '/phlix-relay-pump-' . bin2hex(random_bytes(6));
        $tile = str_repeat('0123456789abcdef', 4096);
        $fh = fopen($path, 'wb');
        $this->assertNotFalse($fh);
        $written = 0;
        while ($written < $size) {
            $slice = substr($tile, 0, min(strlen($tile), $size - $written));
            fwrite($fh, $slice);
            $written += strlen($slice);
        }
        fclose($fh);

        return $path;
    }

    /** Dispatcher that always answers with the whole file (relayed media arm). */
    private function fileDispatcher(string $path, int $size): callable
    {
        return static fn (\Phlix\Server\Http\Request $req): \Phlix\Server\Http\Response
            => (new \Phlix\Server\Http\Response())->withFile($path, 0, $size);
    }

    /** Open a channel by id and return its local connection double. */
    private function openChannel(int $channelId): FakeRelayConnection
    {
        $this->hub->fireMessage($this->codec->encode(
            RelayFrameType::CLIENT_CONNECT,
            $channelId,
            json_encode(['client_id' => 'client-' . $channelId, 'session_id' => 's'], JSON_THROW_ON_ERROR),
        ));
        $local = $this->locals['local-' . ($channelId - 1)] ?? null;
        $this->assertInstanceOf(FakeRelayConnection::class, $local);

        return $local;
    }

    /** Send one hub->local DATA frame. */
    private function sendDataToChannel(int $channelId, string $payload): void
    {
        $this->hub->fireMessage($this->codec->encode(RelayFrameType::DATA, $channelId, $payload));
    }

    /** Dispatch a relayed HTTP_REQUEST carrying the given request id. */
    private function fireHttpRequest(int $requestId): void
    {
        $envelope = new \Phlix\Shared\Relay\RelayHttpRequest('GET', '/media/stream', '', [], '');
        $this->hub->fireMessage(
            $this->codec->encode(RelayFrameType::HTTP_REQUEST, $requestId, $envelope->toJson()),
        );
    }

    /** @return list<string> response-chunk kinds of HTTP_RESPONSE frames from $from on */
    private function httpStreamKinds(int $from): array
    {
        $kinds = [];
        foreach (array_slice($this->hub->sent, $from) as $raw) {
            $frame = $this->codec->decode($raw);
            $this->assertInstanceOf(RelayFrame::class, $frame);
            if ($frame->type !== RelayFrameType::HTTP_RESPONSE) {
                continue;
            }
            $kinds[] = \Phlix\Shared\Relay\RelayHttpResponseCodec::decode($frame->payload)->kind;
        }

        return $kinds;
    }

    public function test_resume_of_parked_streams_with_synchronous_teardown_inside_send_never_double_closes(): void
    {
        // R-1 regression. continuePendingFileStreams() iterates a SNAPSHOT copy
        // of the park map. When the tunnel dies SYNCHRONOUSLY inside one
        // stream's send (peer reset -> onClose -> handleDisconnect ->
        // resetTunnelFlowControl fclose()s EVERY parked handle), the pump that
        // triggered the death used to fclose() the already-closed handle again
        // in its send-false branch, and the next snapshot iteration used to
        // reach feof() on a dead resource. PHP >= 8.3 raises TypeError from
        // both; escaping onBufferDrain that halts the count=1 relay worker
        // (Worker::stopAll(250) — 100% relay outage). Both guards must keep the
        // pumps inert and release each handle exactly once.
        $file = $this->makeStreamFile(200000);
        try {
            $consumer = $this->createConsumer(null, $this->fileDispatcher($file, 200000));
            $this->activate($consumer);

            // Saturate, then dispatch two file-backed responses: each queues
            // its HEAD frame and parks its handle at the pump's loop head.
            $this->hub->fireBufferFull();
            $this->fireHttpRequest(11);
            $this->fireHttpRequest(12);

            // @var boundary-parse: consumerState() reads a PRIVATE property
            // through reflection and can only answer `mixed`; the parked-stream
            // shape (id-keyed rows with a stream `handle`) is the relay pump's
            // own documented structure, so declare it at the seam instead of
            // letting `mixed` collapse to Countable under assertCount.
            /** @var array<int|string, array<string, mixed>> $streams */
            $streams = $this->consumerState($consumer, 'pendingFileStreams');
            $this->assertCount(2, $streams, 'both streams must be parked');
            $handleA = $streams[11]['handle'];
            $this->assertIsResource($handleA);

            // Kill the tunnel on the third wire write: HEAD(11) and HEAD(12)
            // flush fine, the first BODY chunk's send fails and destroys the
            // connection synchronously (real Workerman write-error semantics).
            $base = count($this->hub->sent);
            $this->hub->failSendAfter = $base + 2;
            $this->hub->syncDestroyOnSendFail = true;

            $this->hub->fireBufferDrain(); // must NOT throw a TypeError

            $this->assertFalse(is_resource($handleA), 'teardown must close the parked handle exactly once');
            $this->assertSame([], $this->consumerState($consumer, 'pendingFileStreams'));
            $this->assertTrue($this->hub->closed, 'the synchronous destroy must have run');
            $this->assertSame('disconnected', $this->consumerState($consumer, 'state'));

            // Only the two queued HEADs reached the wire — no BODY, and no END
            // for a dead session.
            $flushed = array_slice($this->hub->sent, $base);
            $this->assertCount(2, $flushed);
            foreach ($flushed as $bytes) {
                $frame = $this->codec->decode($bytes);
                $this->assertInstanceOf(RelayFrame::class, $frame);
                $chunk = \Phlix\Shared\Relay\RelayHttpResponseCodec::decode($frame->payload);
                $this->assertSame(
                    RelayHttpResponseChunk::KIND_HEAD,
                    $chunk->kind,
                    'a dead tunnel must never receive BODY/END frames from the resumed pumps',
                );
            }
        } finally {
            @unlink($file);
        }
    }

    public function test_stale_local_drain_and_full_callbacks_are_inert_after_channel_id_reuse(): void
    {
        // R-2 regression. A NEW client can be CONNECTed onto a channel id
        // while the OLD socket is still flushing its graceful-close buffer and
        // fires one last onBufferDrain/onBufferFull. An isset() guard alone
        // lets the stale callback clear the NEW channel's saturation flag and
        // flush the NEW backlog into the DYING socket — a silent byte-hole,
        // the exact failure class M2 was built to kill. Object identity
        // (as the tunnel handlers already document) makes both stale arms inert.
        $consumer = $this->createConsumer();
        $this->activate($consumer);

        $old = $this->openChannel(1);
        $old->fireBufferFull();
        $this->sendDataToChannel(1, 'first-client-bytes');
        $this->assertSame(1, $this->hub->pauseRecvCalls, 'backlog must close the tunnel recv gate');

        // Graceful close of channel 1, then the hub REOPENS the same id. The
        // replacement local is the SECOND double handed out by the factory
        // (index 1), while the channel id is reused at 1.
        $this->hub->fireMessage($this->codec->encode(
            RelayFrameType::CLIENT_DISCONNECT,
            1,
            json_encode(['client_id' => 'client-1'], JSON_THROW_ON_ERROR),
        ));
        $this->hub->fireMessage($this->codec->encode(
            RelayFrameType::CLIENT_CONNECT,
            1,
            json_encode(['client_id' => 'client-2', 'session_id' => 's'], JSON_THROW_ON_ERROR),
        ));
        $new = $this->local(1);

        $new->fireBufferFull();
        $this->sendDataToChannel(1, 'live-backlog');

        // The OLD socket emits its final drain callback.
        $old->fireBufferDrain();

        $this->assertSame(
            'live-backlog',
            $this->consumerState($consumer, 'pendingLocalData')[1] ?? null,
            'a stale drain must not touch the reused channel backlog',
        );
        $this->assertSame(
            [1],
            array_keys($this->consumerState($consumer, 'localBufferFull')),
            'a stale drain must not clear the reused channel saturation flag',
        );
        $this->assertSame([], $old->sent, 'a stale drain must not flush the backlog into the dying socket');
        $this->assertSame([], $new->sent, 'the live backlog stays queued until ITS OWN drain fires');

        // The live socket drains: backlog finally delivered.
        $new->fireBufferDrain();
        $this->assertSame(
            ['live-backlog'],
            $new->sent,
            'the live socket flushes the backlog on its own drain',
        );

        // And a stale FULL after the channel went idle must not re-mark it.
        $old->fireBufferFull();
        $this->assertSame(
            [],
            $this->consumerState($consumer, 'localBufferFull'),
            'a stale full callback must not (re)mark the reused channel saturated',
        );
    }

    public function test_hub_to_local_backlog_queues_while_saturated_and_flushes_in_order_on_drain(): void
    {
        // R-3: the hub->local backlog arm of M2 (previously zero test refs).
        // While a local's send buffer is flagged full, inbound DATA must be
        // parked byte-faithfully (never offered to the drop-on-full buffer),
        // the tunnel recv gate must close exactly once, and the whole backlog
        // must leave IN ORDER on the channel's drain with the gate reopened.
        $consumer = $this->createConsumer();
        $this->activate($consumer);

        $local = $this->openChannel(1);
        $local->fireBufferFull();
        $this->sendDataToChannel(1, 'part-one:');
        $this->sendDataToChannel(1, 'part-two');

        $this->assertSame([], $local->sent, 'a saturated local must receive nothing directly');
        $this->assertSame(
            'part-one:part-two',
            $this->consumerState($consumer, 'pendingLocalData')[1] ?? null,
            'backlog must accumulate in arrival order',
        );
        $this->assertSame(17, $this->consumerState($consumer, 'pendingLocalBytes'));
        $this->assertSame(1, $this->hub->pauseRecvCalls, 'backlog must pause tunnel recv exactly once');

        $local->fireBufferDrain();

        $this->assertSame(
            ['part-one:part-two'],
            $local->sent,
            'the drain must flush the WHOLE backlog as one ordered write',
        );
        $this->assertSame([], $this->consumerState($consumer, 'pendingLocalData'));
        $this->assertSame(0, $this->consumerState($consumer, 'pendingLocalBytes'));
        $this->assertSame(1, $this->hub->resumeRecvCalls, 'an emptied backlog must re-open the recv gate exactly once');
        $this->assertFalse($this->consumerState($consumer, 'tunnelRecvPaused'));
    }

    public function test_tunnel_recv_gate_resumes_only_when_the_last_backlogged_channel_drains(): void
    {
        // R-3: gate BALANCE. The single tunnel recv pause must survive N
        // independent backlogs and reopen only for the LAST one to clear —
        // resume-on-first-drain would let the hub pipeline into a still-stalled
        // channel, and double-resume would desync the flag mirror.
        $consumer = $this->createConsumer();
        $this->activate($consumer);

        $local1 = $this->openChannel(1);
        $local2 = $this->openChannel(2);
        $local1->fireBufferFull();
        $local2->fireBufferFull();
        $this->sendDataToChannel(1, 'hold-one');
        $this->sendDataToChannel(2, 'hold-two');

        $this->assertSame(1, $this->hub->pauseRecvCalls, 'two backlogs must still pause recv exactly once');

        $local1->fireBufferDrain();
        $this->assertSame(
            0,
            $this->hub->resumeRecvCalls,
            'channel 1 draining while channel 2 is still backlogged must NOT reopen the gate',
        );

        $local2->fireBufferDrain();
        $this->assertSame(1, $this->hub->resumeRecvCalls, 'the last backlog clearing must reopen exactly once');
        $this->assertFalse($this->consumerState($consumer, 'tunnelRecvPaused'));
        $this->assertSame([], $this->consumerState($consumer, 'pendingLocalData'));
    }

    public function test_channel_teardown_with_pending_backlog_reopens_recv_gate(): void
    {
        // R-3: the third gate path — a backlogged channel DISCONNECTed (never
        // drains) must release its bytes from the accounting and reopen the
        // gate itself, else the tunnel would sit paused forever (the bug the
        // forgetChannelFlowState recompute exists to prevent).
        $consumer = $this->createConsumer();
        $this->activate($consumer);

        $local = $this->openChannel(1);
        $local->fireBufferFull();
        $this->sendDataToChannel(1, 'stuck-bytes');
        $this->assertSame(1, $this->hub->pauseRecvCalls);

        $this->hub->fireMessage($this->codec->encode(
            RelayFrameType::CLIENT_DISCONNECT,
            1,
            json_encode(['client_id' => 'client-1'], JSON_THROW_ON_ERROR),
        ));

        $this->assertTrue($local->closed, 'the channel local must be closed');
        $this->assertSame([], $this->consumerState($consumer, 'pendingLocalData'));
        $this->assertSame(0, $this->consumerState($consumer, 'pendingLocalBytes'));
        $this->assertSame(1, $this->hub->resumeRecvCalls, 'teardown must reopen the recv gate');
        $this->assertFalse($this->consumerState($consumer, 'tunnelRecvPaused'));
    }

    public function test_local_backlog_cap_fails_loud_by_closing_the_offending_channel(): void
    {
        // R-3 (re-aimed by S-devices-033): the backlog cap arms of queueLocalData —
        // over-cap must close ONLY the offending channel (here it is also the one
        // and only max-backlog holder), release its backlog accounting, and reopen
        // the gate (a bounded resident worker beats an unbounded stalled upload).
        // A LONE writer now trips the 1 MiB per-channel cap long before the 4 MiB
        // global one; the global arm, and its max-holder-not-writer close policy,
        // are pinned by
        // {@see test_global_backlog_cap_closes_the_max_holder_not_the_small_writer}.
        $channelCap = (new \ReflectionClass(RelayConsumer::class))->getConstant('MAX_PENDING_LOCAL_BYTES_PER_CHANNEL');
        $this->assertIsInt($channelCap);
        $chunk = str_repeat('u', 65535);

        $consumer = $this->createConsumer();
        $this->activate($consumer);

        $guilty = $this->openChannel(1);
        $bystander = $this->openChannel(2);
        $guilty->fireBufferFull();

        // Fill to EXACTLY the per-channel cap: still queued (both cap arms are
        // STRICT > tests, so exactly-cap stays open).
        $fills = intdiv($channelCap, strlen($chunk));
        for ($i = 0; $i < $fills; $i++) {
            $this->sendDataToChannel(1, $chunk);
        }
        $this->sendDataToChannel(1, str_repeat('u', $channelCap - $fills * strlen($chunk)));
        $this->assertFalse($guilty->closed, 'at-cap backlog must stay queued, not close the channel');
        $this->assertLessThanOrEqual($channelCap, $this->consumerState($consumer, 'pendingLocalBytes'));

        // One more crosses the cap → fail loud: channel closed, bytes released.
        $this->sendDataToChannel(1, $chunk);

        $this->assertTrue($guilty->closed, 'exceeding the backlog cap must close the offending channel');
        $this->assertFalse($bystander->closed, 'the other channel must survive');
        $this->assertSame([], $this->consumerState($consumer, 'pendingLocalData'));
        $this->assertSame(0, $this->consumerState($consumer, 'pendingLocalBytes'));
        $this->assertSame(1, $this->hub->resumeRecvCalls, 'closing the only backlogged channel reopens the gate');

        // Late frames for the dead channel are inert drops (unknown channel),
        // never a resurrection of backlog accounting.
        $this->sendDataToChannel(1, 'posthumous');
        $this->assertSame([], $this->consumerState($consumer, 'pendingLocalData'));
    }

    public function test_tunnel_egress_queue_cap_fails_loud_by_closing_the_tunnel(): void
    {
        // R-3: MAX_TUNNEL_QUEUE_BYTES (16 MiB) cap arm of sendTunnelFrame —
        // a hub that never reads must not grow the queue forever; over-cap
        // fails loud by closing the tunnel (the reconnect path rebuilds).
        $cap = (new \ReflectionClass(RelayConsumer::class))->getConstant('MAX_TUNNEL_QUEUE_BYTES');
        $this->assertIsInt($cap);
        $chunk = str_repeat('v', 65535);
        $frameBytes = 7 + strlen($chunk); // 4 seq + 1 type + 2 len + payload

        $consumer = $this->createConsumer();
        $this->activate($consumer);
        $local = $this->openChannel(1);

        $this->hub->fireBufferFull();
        $fills = intdiv($cap, $frameBytes);
        for ($i = 0; $i < $fills; $i++) {
            $local->fireMessage($chunk);
        }
        $this->assertFalse($this->hub->closed, 'at-cap queue must stay parked, not close the tunnel');
        $this->assertSame($fills * $frameBytes, $this->consumerState($consumer, 'tunnelSendQueueBytes'));

        $local->fireMessage($chunk); // crosses the cap

        $this->assertTrue($this->hub->closed, 'over-cap egress must close the tunnel (fail loud)');
        $this->assertSame('disconnected', $this->consumerState($consumer, 'state'));
        $this->assertSame([], $this->consumerState($consumer, 'tunnelSendQueue'), 'teardown resets the parked queue');
        $this->assertSame(0, $this->consumerState($consumer, 'tunnelSendQueueBytes'));
        $this->assertTrue($local->closed, 'the disconnect path also closes local channels');
    }

    public function test_parked_file_stream_resumes_and_end_follows_the_final_byte(): void
    {
        // R-3: the park→re-park→resume arc of the file pump (previously zero
        // test refs): END must be deferred until the LAST BODY byte leaves,
        // saturation mid-pump re-parks (never truncates), and the reassembled
        // body is byte-identical with P8 cancel trailing END.
        $size = 200000; // 3 full MAX_BODY_CHUNKs + a 3398-byte tail
        $file = $this->makeStreamFile($size);
        try {
            $consumer = $this->createConsumer(null, $this->fileDispatcher($file, $size));
            $this->activate($consumer);

            $this->hub->fireBufferFull();
            $this->fireHttpRequest(0x8000000A);

            $streams = $this->consumerState($consumer, 'pendingFileStreams');
            $this->assertArrayHasKey(0x8000000A, $streams);
            $this->assertSame($size, $streams[0x8000000A]['remaining'], 'parking must preserve the full budget');

            // Drain #1: HEAD + first BODY leave; the afterSend hook saturates
            // the tunnel synchronously behind that BODY (real Workerman flips
            // the watermark inside send()) — the pump must RE-PARK mid-file.
            $hub = $this->hub;
            $hub->afterSend = static function (int $n) use ($hub): void {
                if ($n === 3) { // after HELLO, HEAD, BODY1
                    $hub->fireBufferFull();
                }
            };
            $hub->fireBufferDrain();

            $streams = $this->consumerState($consumer, 'pendingFileStreams');
            $this->assertArrayHasKey(0x8000000A, $streams, 'mid-file saturation must park the remainder');
            $this->assertSame($size - 65534, $streams[0x8000000A]['remaining']);
            $this->assertSame(
                [RelayHttpResponseChunk::KIND_HEAD, RelayHttpResponseChunk::KIND_BODY],
                $this->httpStreamKinds(1),
                'END must NOT precede the parked bytes',
            );

            // Drain #2: finish the file; END must trail the FINAL body byte.
            $hub->afterSend = null;
            $hub->fireBufferDrain();

            $kinds = $this->httpStreamKinds(1);
            $this->assertSame(
                [
                    RelayHttpResponseChunk::KIND_HEAD,
                    RelayHttpResponseChunk::KIND_BODY,
                    RelayHttpResponseChunk::KIND_BODY,
                    RelayHttpResponseChunk::KIND_BODY,
                    RelayHttpResponseChunk::KIND_BODY,
                    RelayHttpResponseChunk::KIND_END,
                ],
                $kinds,
                'exactly one END, after every BODY chunk',
            );

            $result = $this->collectHttpResponse();
            $this->assertSame($size, strlen($result['body']));
            // Hash-compare, not assertSame on the raw 200 KB strings: PHPUnit
            // 10.5's IsIdentical failure exporter fatals ("Field width … too
            // long") on hundred-KB string diffs.
            $this->assertSame(
                hash("sha256", (string) file_get_contents($file)),
                hash("sha256", $result["body"]),
                'body must be byte-faithful across park/resume/re-park',
            );

            // Boundary non-emptiness claim: the tail index is only meaningful
            // on a non-empty wire log, and assertNotEmpty's @psalm-assert
            // narrows `list` to `non-empty-list` so `count()-1` is a legal
            // offset (the same claim the drive's earlier flush checks make
            // informally — made explicit here instead of trusted silently).
            $this->assertNotEmpty($this->hub->sent, 'the park/resume drive must have put frames on the wire');
            $lastFrame = $this->codec->decode($this->hub->sent[count($this->hub->sent) - 1]);
            $this->assertInstanceOf(RelayFrame::class, $lastFrame);
            $this->assertSame(RelayFrameType::HTTP_CANCEL, $lastFrame->type, 'P8 cancel trails END');
            $this->assertSame([], $this->consumerState($consumer, 'pendingFileStreams'));
        } finally {
            @unlink($file);
        }
    }

    public function test_tunnel_teardown_closes_parked_handles_and_resets_flow_state(): void
    {
        // R-3: handleDisconnect's resetTunnelFlowControl arm — every parked
        // FD, parked queue byte, local backlog and pause mirror must die with
        // the tunnel (a resident worker leaking handles/bytes per flap is an
        // outage on the count=1 relay worker).
        $file = $this->makeStreamFile(200000);
        try {
            $consumer = $this->createConsumer(null, $this->fileDispatcher($file, 200000));
            $this->activate($consumer);

            $local = $this->openChannel(1);

            $this->hub->fireBufferFull();
            $this->fireHttpRequest(5);
            $local->fireBufferFull();
            $this->sendDataToChannel(1, 'stuck');

            $streams = $this->consumerState($consumer, 'pendingFileStreams');
            $handle = $streams[5]['handle'];
            $this->assertIsResource($handle);
            $this->assertNotSame([], $this->consumerState($consumer, 'tunnelSendQueue'));

            $this->hub->close(); // peer death → handleDisconnect

            $this->assertFalse(is_resource($handle), 'the parked FD must be closed by teardown');
            $this->assertSame([], $this->consumerState($consumer, 'pendingFileStreams'));
            $this->assertSame([], $this->consumerState($consumer, 'tunnelSendQueue'));
            $this->assertSame(0, $this->consumerState($consumer, 'tunnelSendQueueBytes'));
            $this->assertSame([], $this->consumerState($consumer, 'pendingLocalData'));
            $this->assertSame(0, $this->consumerState($consumer, 'pendingLocalBytes'));
            $this->assertSame([], $this->consumerState($consumer, 'localBufferFull'));
            $this->assertFalse($this->consumerState($consumer, 'tunnelBufferFull'));
            $this->assertFalse($this->consumerState($consumer, 'tunnelRecvPaused'), 'next tunnel starts unpaused');
        } finally {
            @unlink($file);
        }
    }

    public function test_stop_releases_parked_handles_and_flow_state(): void
    {
        // R-3: the stop() twin of the teardown reset — a deliberate shutdown
        // must not survive parked handles either.
        $file = $this->makeStreamFile(200000);
        try {
            $consumer = $this->createConsumer(null, $this->fileDispatcher($file, 200000));
            $this->activate($consumer);

            $this->hub->fireBufferFull();
            $this->fireHttpRequest(6);

            $streams = $this->consumerState($consumer, 'pendingFileStreams');
            $handle = $streams[6]['handle'];
            $this->assertIsResource($handle);

            $consumer->stop();

            $this->assertFalse(is_resource($handle), 'stop() must close parked handles');
            $this->assertSame([], $this->consumerState($consumer, 'pendingFileStreams'));
            $this->assertSame([], $this->consumerState($consumer, 'tunnelSendQueue'));
            $this->assertTrue($this->hub->closed);
        } finally {
            @unlink($file);
        }
    }

    public function test_stale_tunnel_drain_after_reconnect_is_inert(): void
    {
        // R-3: stale-reconnect arm. handleDisconnect does NOT detach the dead
        // socket's callbacks; when the fresh tunnel is up and itself
        // saturated, a late drain from the REPLACED socket must not touch the
        // new connection's flow state (identity guard, mirroring the local-side
        // R-2 check) — the new backlog still leaves only via the new socket.
        /** @var list<FakeRelayConnection> $opened */
        $opened = [];
        /** @var list<FakeRelayConnection> $locals */
        $locals = [];
        $consumer = new RelayConsumer(
            new RelayConfig(
                requireTls: false, // legacy plaintext fixtures (default is now ON)
                enabled: true,
                hubRelayWsUrl: 'ws://hub.example.com:8802',
                localHttpAddress: '127.0.0.1:8096',
            ),
            $this->createMockHubClient(),
            new StructuredLogger('relay', ['handlers' => ['sink' => ['type' => 'stream', 'path' => 'php://memory', 'level' => 'debug']]]),
            'server-uuid-123',
            hubConnectionFactory: static function (string $url) use (&$opened): AsyncTcpConnection {
                $conn = new FakeRelayConnection($url);
                $opened[] = $conn;
                return $conn;
            },
            localConnectionFactory: static function (string $url) use (&$locals): AsyncTcpConnection {
                $conn = new FakeRelayConnection($url);
                $locals[] = $conn;
                return $conn;
            },
        );

        $connect = new \ReflectionMethod(RelayConsumer::class, 'connect');

        $consumer->start(); // opens $opened[0]
        $this->assertCount(1, $opened);
        $opened[0]->fireConnect();
        $opened[0]->fireMessage($this->codec->encodeHelloAck('session-1', 'tunnel-1'));
        $this->assertSame('active', $this->consumerState($consumer, 'state'));

        // The first tunnel dies (its flow-control callbacks stay armed on the
        // dead socket, as production leaves them); a fresh tunnel replaces it.
        $opened[0]->close();
        $connect->invoke($consumer);
        $this->assertCount(2, $opened);
        $opened[1]->fireConnect();
        $opened[1]->fireMessage($this->codec->encodeHelloAck('session-2', 'tunnel-2'));
        $this->assertSame('active', $this->consumerState($consumer, 'state'));

        // Open a channel on the NEW tunnel and saturate that tunnel.
        $opened[1]->fireMessage($this->codec->encode(
            RelayFrameType::CLIENT_CONNECT,
            1,
            json_encode(['client_id' => 'c1', 'session_id' => 's'], JSON_THROW_ON_ERROR),
        ));
        $this->assertCount(1, $locals, 'the new tunnel must have opened exactly one local channel');
        $channelLocal = $locals[0];

        $opened[1]->fireBufferFull();
        $channelLocal->fireMessage('fresh-tunnel-frame');
        $wireBefore = count($opened[1]->sent);

        // The REPLACED socket fires its late graceful-close drain.
        $opened[0]->fireBufferDrain();

        $this->assertSame(
            $wireBefore,
            count($opened[1]->sent),
            'a stale drain must not flush the new tunnel early',
        );
        $this->assertTrue(
            (bool) $this->consumerState($consumer, 'tunnelBufferFull'),
            'a stale drain must not clear the new tunnel saturation flag',
        );

        // The NEW socket's own drain does the job.
        $opened[1]->fireBufferDrain();
        $flushed = array_slice($opened[1]->sent, $wireBefore);
        $this->assertCount(1, $flushed);
        $frame = $this->codec->decode($flushed[0]);
        $this->assertInstanceOf(RelayFrame::class, $frame);
        $this->assertSame('fresh-tunnel-frame', $frame->payload);
    }

    public function test_tunnel_queue_preserves_cross_channel_fifo_order_with_multiple_frames_per_channel(): void
    {
        // R-3: the egress queue is ONE FIFO across ALL channels — the hub
        // demuxes by the frame's own seq, so arrival order must survive the
        // park/flush round trip even when channels interleave mid-saturation
        // (the existing two-channel test carries only one frame per channel).
        $consumer = $this->createConsumer();
        $this->activate($consumer);

        $local1 = $this->openChannel(1);
        $local2 = $this->openChannel(2);

        $this->hub->fireBufferFull();
        $local1->fireMessage('A1');
        $local2->fireMessage('B1');
        $local1->fireMessage('A2');
        $local2->fireMessage('B2');
        $local1->fireMessage('A3');

        $base = count($this->hub->sent);
        $this->assertSame($base, count($this->hub->sent), 'saturated tunnel writes nothing directly');

        $this->hub->fireBufferDrain();

        $wire = [];
        foreach (array_slice($this->hub->sent, $base) as $bytes) {
            $frame = $this->codec->decode($bytes);
            $this->assertInstanceOf(RelayFrame::class, $frame);
            $wire[] = [$frame->channelId(), $frame->payload];
        }
        $this->assertSame(
            [[1, 'A1'], [2, 'B1'], [1, 'A2'], [2, 'B2'], [1, 'A3']],
            $wire,
            'cross-channel arrival order must be preserved on flush',
        );
        $this->assertSame(0, $this->consumerState($consumer, 'tunnelSendQueueBytes'), 'bookkeeping must zero out');
    }

    // ------------------------------------------------------------------
    // M1 (asphp review): read-side liveness watchdog — a zombie tunnel whose
    // inbound clock has stopped must be reaped and reconnect-scheduled instead
    // of being advertised healthy forever (the knob that governs it is
    // RelayConfig::$pingTimeout, previously consumed by nothing).

    private function backdateLiveness(RelayConsumer $consumer, float $seconds): void
    {
        $prop = new \ReflectionProperty(RelayConsumer::class, 'lastTunnelInboundAt');
        $prop->setValue($consumer, (hrtime(true) / 1_000_000_000.0) - $seconds);
    }

    public function testZombieTunnelSilenceBeyondIntervalPlusTimeoutIsReaped(): void
    {
        $consumer = $this->createConsumer(); // defaults: interval 30 + timeout 10 → limit 40
        $this->activate($consumer);
        self::assertTrue($consumer->isActive());

        $this->backdateLiveness($consumer, 41.0);

        self::assertTrue(
            $consumer->checkTunnelLiveness(),
            'M1: silence beyond pingInterval + pingTimeout must declare the tunnel dead',
        );
        self::assertTrue($this->hub->closed, 'the reap must close the tunnel socket (onClose → handleDisconnect → reconnect ladder)');
        self::assertFalse($consumer->isActive(), 'the reaped tunnel must no longer be active');
        self::assertNull(
            $this->consumerState($consumer, 'lastTunnelInboundAt'),
            'the dead tunnel must leave no stale stamp for the next one to inherit',
        );
    }

    public function testSilenceWithinTheIntervalPlusTimeoutCeilingSurvives(): void
    {
        $consumer = $this->createConsumer();
        $this->activate($consumer);

        // Comfortably INSIDE the limit (the strict-greater-than cut itself is
        // pinned by the 41s reap case above; an exactly-at-limit probe would
        // race the forward-moving hrtime clock). The hub keepalive cycle alone
        // legitimately moves the inbound clock once per interval, so a shorter
        // cut-off would flap live tunnels — the ceiling must cover one cycle.
        $this->backdateLiveness($consumer, 39.0);
        self::assertFalse($consumer->checkTunnelLiveness());
        self::assertFalse($this->hub->closed, 'a live-quiet tunnel must not be reaped');
    }

    public function testAnyInboundByteResetsTheLivenessClock(): void
    {
        $consumer = $this->createConsumer();
        $this->activate($consumer);

        $this->backdateLiveness($consumer, 41.0);
        // One hub keepalive lands — the stamp must refresh before the watchdog
        // can read the aged value.
        $this->hub->fireMessage($this->codec->encode(RelayFrameType::HEARTBEAT, 0, ''));

        self::assertFalse($consumer->checkTunnelLiveness(), 'M1: fresh inbound traffic saves the tunnel');
        self::assertFalse($this->hub->closed);
    }

    public function testPingTimeoutBelowOneDisablesTheWatchdog(): void
    {
        $consumer = $this->createConsumer(new RelayConfig(
            requireTls: false, // legacy plaintext fixtures (default is now ON)
            enabled: true,
            hubRelayWsUrl: 'ws://hub.example.com:8802',
            localHttpAddress: '127.0.0.1:8096',
            pingTimeout: 0,
        ));
        $this->activate($consumer);

        $this->backdateLiveness($consumer, 86_400.0);

        self::assertFalse($consumer->checkTunnelLiveness(), 'pingTimeout < 1 disables the watchdog (documented knob semantics)');
        self::assertFalse($this->hub->closed);
    }

    // ---------------------------------------------------------------------
    // F-1b/A3 belt layer 3: the HELLO_ACK deadline — a transport that lies
    // about being usable (the hooked-Swoole false TLS `true` did) must die
    // VISIBLY inside a bound, never sit silently ESTABLISHED (H3-2).
    // ---------------------------------------------------------------------

    public function testHelloAckDeadlineReapsATunnelStuckWithoutAck(): void
    {
        $consumer = $this->createConsumer();
        $consumer->start();
        $this->hub->fireConnect(); // HELLO sent — no ack: state parks in handshaking

        self::assertSame('handshaking', $this->consumerState($consumer, 'state'));

        self::assertTrue(
            $consumer->enforceHelloAckDeadline(),
            'a HELLO that never got its ACK is a dead tunnel, not a patient one',
        );
        self::assertTrue(
            $this->hub->closed,
            'the reap must close the tunnel socket (onClose → handleDisconnect → bounded reconnect ladder)',
        );
        self::assertSame('disconnected', $this->consumerState($consumer, 'state'));
    }

    public function testHelloAckDeadlineIsVoidOnceAckedOrNotStarted(): void
    {
        $consumer = $this->createConsumer();
        $this->activate($consumer); // connect + HELLO_ACK — deadline already cancelled

        self::assertFalse($consumer->enforceHelloAckDeadline(), 'an acked tunnel must never be reaped by the deadline');
        self::assertFalse($this->hub->closed);

        $fresh = $this->createConsumer();
        self::assertFalse($fresh->enforceHelloAckDeadline(), 'a consumer that never dialed has nothing to reap');
    }

    /**
     * Structural pins (same idiom as the start.php delegation guard in
     * RelayTunnelBootTest): RelayConsumer is final, so the arm/cancel wiring
     * is pinned at the source level — deleting any call site reddens this.
     */
    public function testHelloAckDeadlineWiringIsPinned(): void
    {
        $path = dirname(__DIR__, 3) . '/src/Hub/RelayConsumer.php';
        $source = file_get_contents($path);
        self::assertIsString($source, 'the consumer source must be readable for the wiring pin');

        // The onConnect closure that logs the connect must ALSO arm the
        // deadline right after the HELLO — the arm-then-unsent hole is what
        // let H3-2 sit silent for 26 minutes.
        self::assertMatchesRegularExpression(
            '/RelayConsumer connected; sending HELLO.*?\$this->sendHello\(\$enrollmentJwt\);.*?\$this->armHelloAckDeadline\(\);.*?\};/s',
            $source,
            'F-1b: the HELLO-sending onConnect closure must arm the ack deadline'
        );

        // One arm site; four cancel sites (arm-replace, ack-success,
        // disconnect, stop) — any dropped limb reopens an unbounded window.
        self::assertSame(1, substr_count($source, '$this->armHelloAckDeadline();'));
        self::assertSame(4, substr_count($source, '$this->cancelHelloAckDeadline();'));
    }

    // -----------------------------------------------------------------------
    // The relay mapping step and the global schedule gate, together. A relayed
    // stream start runs through the real RelayConsumer::buildRequest() identity
    // mapping, then the schedule gate, then the stream-URL route. These pin the
    // profile the minted token is bound to, end to end.
    // -----------------------------------------------------------------------

    private const RELAY_STREAM_SECRET = 'relay-consumer-gate-test-secret';

    private function enableStreamSigning(): void
    {
        putenv('PHLIX_SIGNED_URL_SECRET=' . self::RELAY_STREAM_SECRET);
        \Phlix\Auth\SignedUrl::resetSharedForTesting();
        \Phlix\Server\Http\RequestContext::setUserId(null);
        \Phlix\Server\Http\RequestContext::setProfileId(null);
    }

    private function disableStreamSigning(): void
    {
        putenv('PHLIX_SIGNED_URL_SECRET');
        \Phlix\Auth\SignedUrl::resetSharedForTesting();
        \Phlix\Server\Http\RequestContext::setUserId(null);
        \Phlix\Server\Http\RequestContext::setProfileId(null);
    }

    /**
     * One all-day window for profile p1: 'today' locks p1 now, 'tomorrow' leaves it open now.
     *
     * @return list<array<string, mixed>>
     */
    private static function relayP1Window(string $when): array
    {
        $day = new \DateTimeImmutable($when === 'today' ? 'now' : '+1 day');

        return [[
            'id' => 1,
            'profile_id' => 'p1',
            'name' => 'Relay window',
            'start_time' => '00:00:00',
            'end_time' => '23:59:59',
            'days_of_week' => strtolower(substr($day->format('D'), 0, 3)),
            'is_active' => 1,
        ]];
    }

    /**
     * The schedule middleware over the given access_schedules rows, read through a scripted
     * connection that filters by the profile the statement binds, as the real query does.
     *
     * @param list<array<string, mixed>> $rows
     */
    private function relayAccessSchedule(
        array $rows,
        \Phlix\Auth\UserProfileManager $profiles,
    ): \Phlix\Server\Http\Middleware\AccessScheduleMiddleware {
        $db = $this->createMock(\Workerman\MySQL\Connection::class);
        $db->method('query')->willReturnCallback(
            static function (string $sql, mixed $params = null) use ($rows): mixed {
                if (str_starts_with($sql, 'SELECT * FROM access_schedules')) {
                    $profileId = is_array($params) ? ($params[0] ?? null) : null;

                    return array_values(array_filter(
                        $rows,
                        static fn (array $row): bool => $row['profile_id'] === $profileId,
                    ));
                }

                return 1;
            }
        );

        return new \Phlix\Server\Http\Middleware\AccessScheduleMiddleware(
            new \Phlix\Access\AccessScheduleService($db),
            $profiles,
        );
    }

    /**
     * Relay one stream start through the real identity mapping, the global schedule gate and the
     * stream-URL route. The dispatcher stands in for the relay fork's dispatcher. Production runs
     * RelayRequestDispatcher::dispatch() (the deny, then the pre-router fast paths), then
     * Application::dispatch(), whose global chain runs the gate: the middleware closure that calls
     * scheduleGateFor() is registered in the Application constructor. This dispatcher calls
     * scheduleGateFor() directly as a unit seam, not that full chain, and only a request the gate
     * passes reaches the route. The helper calls scheduleGateFor() and TranscodeController::start()
     * directly, so it skips RelayRequestDispatcher::isRelayDenied(), Application::dispatch()'s
     * middleware, the pre-router fast paths, the WebPortalRouter fallback, the router and route-level
     * auth. This test does not drive the constructor closure's call to scheduleGateFor(). Suites that
     * dispatch through a real Application, such as RelayImageDispatchTest, may reach that call
     * indirectly. ApplicationHeadOnlyBoundaryTest pins the count of global middleware registrations
     * and that none are made outside Application, so it would not catch a closure that stopped
     * calling the gate.
     *
     * @return array{
     *     request: \Phlix\Server\Http\Request,
     *     refusal: \Phlix\Server\Http\Response|null,
     *     response: \Phlix\Server\Http\Response|null,
     * }
     */
    private function relayStreamStart(
        RelayIdentityResolver $resolver,
        \Phlix\Server\Http\Middleware\AccessScheduleMiddleware $schedule,
    ): array {
        /** @var \Phlix\Server\Http\Request|null $request */
        $request = null;
        /** @var \Phlix\Server\Http\Response|null $refusal */
        $refusal = null;
        /** @var \Phlix\Server\Http\Response|null $response */
        $response = null;

        $manager = $this->createMock(\Phlix\Media\Transcoding\TranscodeManager::class);
        $manager->method('ensureHlsJob')->willReturn([
            'job_id' => 'job-7',
            'status' => 'running',
            'master_url' => '/hls/job-7/master.m3u8',
            'hls_url' => '/hls/job-7/master.m3u8',
            'dash_url' => null,
            'reused' => false,
            'subtitles' => [],
        ]);
        $manager->method('getJobVariants')->willReturn(null);
        $controller = new \Phlix\Server\Http\Controllers\TranscodeController($manager);

        $dispatcher = static function (\Phlix\Server\Http\Request $req) use (
            &$request,
            &$refusal,
            &$response,
            $schedule,
            $controller,
        ): \Phlix\Server\Http\Response {
            $request = $req;
            $refusal = \Phlix\Server\Core\Application::scheduleGateFor($req, $schedule);
            if ($refusal !== null) {
                return $refusal;
            }
            $response = $controller->start($req, ['id' => 'media-1']);

            return $response;
        };

        $consumer = $this->createConsumer(null, $dispatcher, null, $resolver);
        $this->activate($consumer);

        $envelope = new \Phlix\Shared\Relay\RelayHttpRequest(
            'GET',
            '/api/v1/transcode/media-1',
            '',
            ['X-Phlix-Relay-User' => 'hub-user-42'],
            '',
        );
        $this->hub->fireMessage($this->codec->encode(RelayFrameType::HTTP_REQUEST, 0x80000003, $envelope->toJson()));

        self::assertInstanceOf(
            \Phlix\Server\Http\Request::class,
            $request,
            'the relayed request must reach the dispatcher',
        );

        return ['request' => $request, 'refusal' => $refusal, 'response' => $response];
    }

    /**
     * A hub principal that the server's own user_identities rows map to u1 runs as u1 through
     * RelayConsumer::buildRequest(). The gate then tests u1's active profile (p1), and the stream token
     * the route mints is bound to p1. The bound token is allowed while p1 is open and refused on use
     * once p1 is locked.
     */
    public function test_a_relay_principal_mapped_by_the_resolver_mints_a_token_bound_to_its_profile(): void
    {
        $identities = $this->createMock(\Phlix\Auth\UserIdentityRepository::class);
        $identities->method('findByProviderExternalId')
            ->with('hub', '', 'hub-user-42')
            ->willReturn(['user_id' => 'u1']);

        // The gate asks for the resolved account's profile, so the mock pins the account it is asked for.
        $profiles = $this->createMock(\Phlix\Auth\UserProfileManager::class);
        $profiles->method('getActiveProfile')->with('u1')->willReturn(['id' => 'p1']);
        $schedule = $this->relayAccessSchedule(self::relayP1Window('tomorrow'), $profiles);

        $this->enableStreamSigning();
        try {
            $run = $this->relayStreamStart(new RelayIdentityResolver($identities), $schedule);

            self::assertSame('u1', $run['request']->userId, 'the mapping step runs the principal as its server user');
            self::assertFalse($run['request']->relayUnmapped, 'a linked principal is not the unmapped exemption');
            self::assertNull($run['refusal'], 'p1 is outside its window now, so the gate passes the request');
            self::assertSame('p1', $run['request']->gatedProfileId, 'the gate tested the resolved account profile');
            self::assertNotNull($run['response']);
            self::assertSame(200, $run['response']->statusCode);

            /** @var array<string, mixed> $body */
            $body = json_decode($run['response']->body, true, 512, JSON_THROW_ON_ERROR);
            self::assertIsString($body['master_url']);
            parse_str((string) parse_url($body['master_url'], PHP_URL_QUERY), $query);
            self::assertSame(
                'p1',
                $query[\Phlix\Auth\SignedUrl::PROFILE_PARAM] ?? null,
                'the token is bound to the profile the gate tested',
            );

            $use = new \Phlix\Server\Http\Request();
            $use->method = 'GET';
            $use->path = '/hls/job-7/master.m3u8';
            $use->query = $query;
            // The use request has a null userId, so scheduleGateFor() returns this same denyForSignedRequest() call.
            self::assertNull($schedule->denyForSignedRequest($use), 'p1 is open now, so the bound token is allowed');

            $locked = $this->relayAccessSchedule(self::relayP1Window('today'), $profiles);
            // Same as above: a null userId makes scheduleGateFor() return this denyForSignedRequest() call.
            $refused = $locked->denyForSignedRequest($use);
            self::assertNotNull($refused, 'once p1 is locked, the same token is refused on use');
            self::assertSame(403, $refused->statusCode);
        } finally {
            $this->disableStreamSigning();
        }
    }

    /**
     * An unmapped hub principal has no server account, so the mapping step marks it relayUnmapped. The
     * gate passes it with no profile, and the token the route mints carries no pid: it is bound to no
     * profile, so no schedule is checked for it on use.
     */
    public function test_an_unmapped_relay_principal_mints_an_unbound_stream_token(): void
    {
        $identities = $this->createMock(\Phlix\Auth\UserIdentityRepository::class);
        $identities->method('findByProviderExternalId')->willReturn(null);

        $profiles = $this->createMock(\Phlix\Auth\UserProfileManager::class);
        $profiles->method('getActiveProfile')->willReturn(null);
        $schedule = $this->relayAccessSchedule([], $profiles);

        $this->enableStreamSigning();
        try {
            $run = $this->relayStreamStart(new RelayIdentityResolver($identities), $schedule);

            self::assertSame('hub-user-42', $run['request']->userId, 'an unmapped principal keeps its hub UUID');
            self::assertTrue($run['request']->relayUnmapped, 'a principal with no linkage row is the unmapped case');
            self::assertNull($run['refusal'], 'the unmapped exemption passes the gate with no profile');
            self::assertNull($run['request']->gatedProfileId, 'the gate tested no profile for it');
            self::assertNotNull($run['response']);
            self::assertSame(200, $run['response']->statusCode);

            /** @var array<string, mixed> $body */
            $body = json_decode($run['response']->body, true, 512, JSON_THROW_ON_ERROR);
            self::assertIsString($body['master_url']);
            parse_str((string) parse_url($body['master_url'], PHP_URL_QUERY), $query);
            self::assertArrayHasKey('sig', $query, 'the URL is still signed');
            self::assertArrayNotHasKey(
                \Phlix\Auth\SignedUrl::PROFILE_PARAM,
                $query,
                'an unmapped principal mints a token with no pid',
            );
        } finally {
            $this->disableStreamSigning();
        }
    }

    // -----------------------------------------------------------------
    // DECODE-ADOPT (wave-5): the application/json envelope-body decode in
    // buildRequest() moves onto the shared inbound seam with a site-local
    // depth catch (the count=1 relay worker has no barrier; the structural
    // class keeps the site's existing 'body stays empty' answer, now with a
    // loud log line instead of a silent null-collapse). Zero wire flip on
    // either class.
    // -----------------------------------------------------------------

    public function test_http_request_over_depth_json_body_forwards_empty_body_not_a_crash(): void
    {
        $deep = str_repeat('[', 600) . str_repeat(']', 600);
        $captured = null;
        $dispatcher = static function (\Phlix\Server\Http\Request $req) use (&$captured): \Phlix\Server\Http\Response {
            $captured = $req;

            return (new \Phlix\Server\Http\Response())->json(['ok' => true]);
        };

        $consumer = $this->createConsumer(null, $dispatcher);
        $this->activate($consumer);

        $envelope = new \Phlix\Shared\Relay\RelayHttpRequest(
            'PUT',
            '/api/v1/media/abc/rating',
            '',
            ['Content-Type' => 'application/json', 'X-Phlix-Relay-User' => 'owner-3'],
            $deep,
        );
        $this->hub->fireMessage($this->codec->encode(RelayFrameType::HTTP_REQUEST, 71, $envelope->toJson()));

        $this->assertNotNull($captured);
        $this->assertSame($deep, $captured->rawBody, 'raw bytes ride to the dispatcher untouched');
        $this->assertSame([], $captured->body, 'over-depth collapses onto the empty body exactly as today');
    }

    public function test_http_request_malformed_json_body_forwards_empty_body(): void
    {
        $captured = null;
        $dispatcher = static function (\Phlix\Server\Http\Request $req) use (&$captured): \Phlix\Server\Http\Response {
            $captured = $req;

            return (new \Phlix\Server\Http\Response())->json(['ok' => true]);
        };

        $consumer = $this->createConsumer(null, $dispatcher);
        $this->activate($consumer);

        $envelope = new \Phlix\Shared\Relay\RelayHttpRequest(
            'PUT',
            '/api/v1/media/abc/rating',
            '',
            ['Content-Type' => 'application/json', 'X-Phlix-Relay-User' => 'owner-3'],
            '{bad',
        );
        $this->hub->fireMessage($this->codec->encode(RelayFrameType::HTTP_REQUEST, 72, $envelope->toJson()));

        $this->assertNotNull($captured);
        $this->assertSame([], $captured->body);
    }

    // -----------------------------------------------------------------------
    // S-devices-004 / S-server-devices-11 — the raw-byte pipe (CLIENT_CONNECT/
    // DATA) now passes a request-HEAD firewall: denied paths get a synthetic
    // 404 + channel close, forwarded-trust headers are stripped, keep-alive
    // heads and content-length bodies re-arm the scan across frames. Non-HTTP
    // streams (and opaque channels) keep the verbatim passthrough they always
    // had — documented residual.
    // -----------------------------------------------------------------------

    private const PIPE_DENIED_404 =
        "HTTP/1.1 404 Not Found\r\n"
        . "Content-Type: text/plain; charset=utf-8\r\n"
        . "Content-Length: 9\r\n"
        . "Connection: close\r\n"
        . "\r\n"
        . 'Not found';

    public function test_piped_dlna_head_is_denied_with_synthetic_404_and_closed_channel(): void
    {
        $consumer = $this->createConsumer();
        $this->activate($consumer);
        $local = $this->openChannel(1);

        $this->sendDataToChannel(1, "GET /dlna/browse HTTP/1.1\r\nHost: renderer\r\nX-Forwarded-For: 8.8.8.8\r\n\r\n");

        $this->assertSame([], $local->sent, 'a denied path must never reach the local listener');
        $this->assertTrue($local->closed, 'the denied channel is closed after the refusal');

        $denial = null;
        foreach ($this->hub->sent as $i => $raw) {
            if ($i === 0) {
                continue; // HELLO JSON text
            }
            $frame = $this->codec->decode($raw);
            if ($frame !== null && $frame->type === RelayFrameType::DATA) {
                $denial = $frame;
                break;
            }
        }

        $this->assertNotNull($denial, 'the hub receives a raw-HTTP 404 refusal on the channel');
        $this->assertSame(1, $denial->channelId());
        $this->assertSame(self::PIPE_DENIED_404, $denial->payload);
    }

    public function test_piped_request_head_reaches_local_listener_with_forwarded_trust_headers_stripped(): void
    {
        $consumer = $this->createConsumer();
        $this->activate($consumer);
        $local = $this->openChannel(1);

        $this->sendDataToChannel(1, "GET /api/v1/media?q=1 HTTP/1.1\r\nHost: srv\r\nX-Forwarded-For: 1.2.3.4\r\nX-Real-IP: 5.6.7.8\r\nX-Phlix-Relay-User: forged\r\nAccept: */*\r\n\r\n");

        $this->assertCount(1, $local->sent);
        $head = $local->sent[0];
        $this->assertStringStartsWith("GET /api/v1/media?q=1 HTTP/1.1\r\n", $head, 'the request line itself is never rewritten');
        $this->assertStringContainsString("Host: srv\r\n", $head);
        $this->assertStringContainsString("Accept: */*\r\n", $head);
        $this->assertStringNotContainsStringIgnoringCase('X-Forwarded-For', $head);
        $this->assertStringNotContainsStringIgnoringCase('X-Real-IP', $head);
        $this->assertStringNotContainsStringIgnoringCase('X-Phlix-Relay-User', $head);
        $this->assertFalse($local->closed);
    }

    public function test_keepalive_second_piped_head_in_one_payload_is_scanned_and_denied(): void
    {
        $consumer = $this->createConsumer();
        $this->activate($consumer);
        $local = $this->openChannel(1);

        $this->sendDataToChannel(1, "GET /media/7/stream HTTP/1.1\r\nHost: srv\r\n\r\nGET /cds/control HTTP/1.1\r\nHost: evil\r\nX-Forwarded-For: 9.9.9.9\r\n\r\n");

        $this->assertCount(1, $local->sent, 'the first head forwards; the denied second head in the same payload must not');
        $this->assertStringContainsString('/media/7/stream', $local->sent[0]);
        $this->assertTrue($local->closed, 'the refusal closes the channel');

        $denialSeen = false;
        foreach ($this->hub->sent as $i => $raw) {
            if ($i === 0) {
                continue;
            }
            $frame = $this->codec->decode($raw);
            if ($frame?->type === RelayFrameType::DATA && $frame->payload === self::PIPE_DENIED_404) {
                $denialSeen = true;
            }
        }
        $this->assertTrue($denialSeen, 'the keep-alive denial answers with the same synthetic 404');
    }

    public function test_piped_content_length_body_flows_verbatim_and_the_next_head_rescans(): void
    {
        $consumer = $this->createConsumer();
        $this->activate($consumer);
        $local = $this->openChannel(1);

        // Head (XFF stripped on forward) + 5-byte body split across three frames…
        $this->sendDataToChannel(1, "POST /api/v1/upload HTTP/1.1\r\nHost: srv\r\nContent-Length: 5\r\nX-Forwarded-For: 2.2.2.2\r\n\r\nAB");
        $this->sendDataToChannel(1, 'CD');
        $this->sendDataToChannel(1, 'E');

        $this->assertCount(3, $local->sent);
        $this->assertStringNotContainsStringIgnoringCase('X-Forwarded-For', $local->sent[0]);
        $this->assertStringContainsString("Content-Length: 5\r\n", $local->sent[0]);
        $this->assertStringEndsWith("AB", $local->sent[0]);
        $this->assertSame('CD', $local->sent[1], 'body bytes pass verbatim, unsanitized');
        $this->assertSame('E', $local->sent[2]);
        $this->assertFalse($local->closed);

        // …and once the body is accounted, the keep-alive head behind it is scanned again.
        $this->sendDataToChannel(1, "GET /dlna/x HTTP/1.1\r\nHost: srv\r\n\r\n");
        $this->assertCount(3, $local->sent, 'the post-body head was scanned — the denied one is never forwarded');
        $this->assertTrue($local->closed);
    }

    public function test_non_http_pipe_bytes_keep_the_legacy_verbatim_passthrough(): void
    {
        $consumer = $this->createConsumer();
        $this->activate($consumer);
        $local = $this->openChannel(1);

        $this->sendDataToChannel(1, 'hold-one');
        $this->assertSame(['hold-one'], $local->sent);

        // Opaque is reached ONLY by bytes that can never form a request line
        // (r2 re-scope, reviewer MAJOR-1): once opaque, the stream legitimately
        // keeps the pre-firewall verbatim behavior. Chunked and Upgrade heads no
        // longer route here — the frame-tracked scan pins cover them.
        $this->sendDataToChannel(1, 'more-stuck-bytes');
        $this->assertSame(['hold-one', 'more-stuck-bytes'], $local->sent);
        $this->assertFalse($local->closed);
    }

    /**
     * r2-review MINOR-1a: unparsable chunk framing must close the channel
     * FAIL-LOUD with no 404 reply — the refusal is a framing judgment, not a
     * policy denial, so the scan arm's denial response must NOT be emitted.
     */
    public function test_non_hex_chunk_size_line_closes_the_channel_fail_loud(): void
    {
        $consumer = $this->createConsumer();
        $this->activate($consumer);
        $local = $this->openChannel(1);

        $this->sendDataToChannel(1, "POST /api/v1/keep HTTP/1.1\r\nHost: srv\r\nTransfer-Encoding: chunked\r\n\r\n");
        $this->assertCount(1, $local->sent, 'the chunked head itself is scannable and must be forwarded');
        $this->assertFalse($local->closed);

        $this->sendDataToChannel(1, "ZZ\r\n");

        $this->assertCount(1, $local->sent, 'bytes past the unparsable size line must never reach the listener');
        $this->assertTrue($local->closed);

        foreach ($this->hub->sent as $i => $raw) {
            if ($i === 0) {
                continue;
            }
            $frame = $this->codec->decode($raw);
            $this->assertTrue(
                $frame === null || $frame->type !== RelayFrameType::DATA || $frame->payload !== self::PIPE_DENIED_404,
                'a framing refusal closes without emitting the policy-denial 404',
            );
        }
    }

    /**
     * r2-review MINOR-1b: a chunk size line that never terminates within
     * MAX_RELAY_CHUNK_LINE_BYTES must hit the SAME fail-loud close (the parking
     * bound), not an unbounded buffer.
     */
    public function test_overlong_chunk_size_line_without_terminator_closes_the_channel(): void
    {
        $consumer = $this->createConsumer();
        $this->activate($consumer);
        $local = $this->openChannel(1);

        $this->sendDataToChannel(1, "POST /api/v1/keep HTTP/1.1\r\nHost: srv\r\nTransfer-Encoding: chunked\r\n\r\n");
        $this->assertCount(1, $local->sent);
        $this->assertFalse($local->closed);

        $this->sendDataToChannel(1, str_repeat('A', 4097));

        $this->assertCount(1, $local->sent, 'the overlong unterminated size line must not be forwarded');
        $this->assertTrue($local->closed);

        foreach ($this->hub->sent as $i => $raw) {
            if ($i === 0) {
                continue;
            }
            $frame = $this->codec->decode($raw);
            $this->assertTrue(
                $frame === null || $frame->type !== RelayFrameType::DATA || $frame->payload !== self::PIPE_DENIED_404,
                'a framing refusal closes without emitting the policy-denial 404',
            );
        }
    }

    /**
     * r2-review MINOR-2: CONNECT is the sole METHOD arm into opaque. The carve-
     * out is legitimate ONLY because the pipe's fixed loopback target (buildLocal
     * HttpUrl) answers CONNECT with a vendor 400-close — an attacker cannot aim
     * it at a real CONNECT proxy. This pin freezes the carve-out SHAPE: silently
     * widening the opaque arms must redden here.
     */
    public function test_connect_head_keeps_the_documented_verbatim_carve_out(): void
    {
        $consumer = $this->createConsumer();
        $this->activate($consumer);
        $local = $this->openChannel(1);

        $this->sendDataToChannel(1, "CONNECT example.com:443 HTTP/1.1\r\nHost: srv\r\nX-Forwarded-For: 9.9.9.9\r\n\r\n");
        $this->assertCount(1, $local->sent);
        $this->assertStringNotContainsStringIgnoringCase('X-Forwarded-For', $local->sent[0]);
        $this->assertFalse($local->closed, 'a CONNECT head must not close the channel — it legitimately retunes it');

        $second = "GET /dlna/x HTTP/1.1\r\nHost: srv\r\n\r\n";
        $this->sendDataToChannel(1, $second);
        $this->assertSame($second, $local->sent[1], 'post-CONNECT bytes ride the verbatim carve-out');
        $this->assertFalse($local->closed);

        foreach ($this->hub->sent as $i => $raw) {
            if ($i === 0) {
                continue;
            }
            $frame = $this->codec->decode($raw);
            $this->assertTrue(
                $frame === null || $frame->type !== RelayFrameType::DATA || $frame->payload !== self::PIPE_DENIED_404,
                'the opaque channel is past the firewall — no denial frame belongs here',
            );
        }
    }

    /**
     * r1-review MAJOR-1 regression (probe A): a chunked first head used to flip
     * the channel opaque, letting a denied keep-alive head follow it verbatim.
     * Chunk framing must be tracked and the scan RE-ARMED at the 0-chunk.
     */
    public function test_chunked_poison_keepalive_cannot_smuggle_a_denied_head_past_the_firewall(): void
    {
        $consumer = $this->createConsumer();
        $this->activate($consumer);
        $local = $this->openChannel(1);

        $this->sendDataToChannel(1, "POST /api/v1/keep HTTP/1.1\r\nHost: srv\r\nTransfer-Encoding: chunked\r\nX-Forwarded-For: 1.1.1.1\r\n\r\n0\r\n\r\n");
        $this->assertFalse($local->closed, 'a completed empty chunked body must not close the channel');
        $this->assertCount(1, $local->sent);
        $this->assertStringNotContainsStringIgnoringCase('X-Forwarded-For', $local->sent[0]);

        $this->sendDataToChannel(1, "GET /dlna/browse HTTP/1.1\r\nHost: srv\r\nX-Forwarded-For: 8.8.8.8\r\n\r\n");

        $this->assertCount(1, $local->sent, 'the denied keep-alive head after a chunked body must never reach the listener');
        $this->assertTrue($local->closed);

        $denialSeen = false;
        foreach ($this->hub->sent as $i => $raw) {
            if ($i === 0) {
                continue;
            }
            $frame = $this->codec->decode($raw);
            if ($frame !== null && $frame->type === RelayFrameType::DATA && $frame->payload === self::PIPE_DENIED_404) {
                $denialSeen = true;
            }
        }
        $this->assertTrue($denialSeen, 'the hub must see the synthetic 404 for the smuggled head');
    }

    /**
     * r1-review MAJOR-1 regression (probe B): no hub producer ever terminates a
     * WebSocket handshake on pipe bytes, so an Upgrade head must NOT open a
     * verbatim opt-out — a forged follow-up head is still scanned and denied.
     */
    public function test_upgrade_head_does_not_open_a_verbatim_opt_out_for_forged_follow_ups(): void
    {
        $consumer = $this->createConsumer();
        $this->activate($consumer);
        $local = $this->openChannel(1);

        $this->sendDataToChannel(1, "GET /ws HTTP/1.1\r\nHost: srv\r\nUpgrade: websocket\r\nConnection: Upgrade\r\nX-Real-IP: 9.9.9.9\r\n\r\n");
        $this->assertCount(1, $local->sent, 'the upgrade head itself rides on sanitized');
        $this->assertStringNotContainsStringIgnoringCase('X-Real-IP', $local->sent[0]);

        $this->sendDataToChannel(1, "POST /cds/control HTTP/1.1\r\nHost: srv\r\nX-Phlix-Relay-User: forged\r\nContent-Length: 2\r\n\r\nhi");

        $this->assertCount(1, $local->sent, 'the forged-control follow-up after an Upgrade head must be denied, not piped');
        $this->assertTrue($local->closed);

        $denialSeen = false;
        foreach ($this->hub->sent as $i => $raw) {
            if ($i === 0) {
                continue;
            }
            $frame = $this->codec->decode($raw);
            if ($frame !== null && $frame->type === RelayFrameType::DATA && $frame->payload === self::PIPE_DENIED_404) {
                $denialSeen = true;
            }
        }
        $this->assertTrue($denialSeen);
    }

    /**
     * Tracker soundness: real chunk framing (size lines, data, terminating
     * 0-chunk + final CRLF) crosses DATA-frame boundaries byte-exact, stays
     * sanitized only on the head, and the scan re-arms on the keep-alive head
     * that follows the body.
     */
    public function test_chunked_body_frames_flow_verbatim_then_keepalive_head_is_scanned_again(): void
    {
        $consumer = $this->createConsumer();
        $this->activate($consumer);
        $local = $this->openChannel(1);

        $head = "POST /api/v1/upload HTTP/1.1\r\nHost: srv\r\nTransfer-Encoding: chunked\r\nX-Forwarded-For: 2.2.2.2\r\n\r\n";
        $this->sendDataToChannel(1, $head . "5\r\nhel");
        $this->sendDataToChannel(1, "lo\r\n3\r\nxy");
        $this->sendDataToChannel(1, "z\r\n0\r\n\r\nGET /api/v1/ping HTTP/1.1\r\nHost: srv\r\nX-Real-IP: 3.3.3.3\r\n\r\n");

        $this->assertFalse($local->closed);
        $this->assertStringStartsWith('POST /api/v1/upload', $local->sent[0]);
        $this->assertStringNotContainsStringIgnoringCase('X-Forwarded-For', $local->sent[0]);

        $joinedBody = implode('', array_slice($local->sent, 1));
        $this->assertStringContainsString("5\r\nhello\r\n3\r\nxyz\r\n0\r\n\r\n", $joinedBody, 'chunk framing crosses frame boundaries byte-exact');
        $this->assertStringNotContainsStringIgnoringCase('X-Real-IP', $joinedBody, 'the keep-alive head after the 0-chunk is scanned and stripped');
    }

    public function test_oversized_pipe_head_is_refused_by_close_without_a_denial_frame(): void
    {
        $consumer = $this->createConsumer();
        $this->activate($consumer);
        $local = $this->openChannel(1);

        // Plausible-but-unterminated request line past the scan bound, in two
        // frames (the framer itself bounds a payload to 65,535 bytes).
        $this->sendDataToChannel(1, "GET /" . str_repeat('x', 65530));
        $this->sendDataToChannel(1, str_repeat('x', 32));

        $this->assertSame([], $local->sent, 'a head that never completes within the bound is never forwarded');
        $this->assertTrue($local->closed, 'the oversized scan fails loud by closing the channel');

        foreach ($this->hub->sent as $i => $raw) {
            if ($i === 0) {
                continue;
            }
            $frame = $this->codec->decode($raw);
            $this->assertTrue(
                $frame === null || $frame->payload !== self::PIPE_DENIED_404,
                'the scan-bound refusal is a close-only arm — no request path was ever parsed to deny',
            );
        }
    }

    public function test_idle_chunked_accumulator_is_swept_on_heartbeat_with_408(): void
    {
        $dispatcher = static fn (\Phlix\Server\Http\Request $req): \Phlix\Server\Http\Response => (new \Phlix\Server\Http\Response())->json(['ok' => true]);
        $consumer = $this->createConsumer(null, $dispatcher);
        $this->activate($consumer);

        $requestId = 88;
        $head = new \Phlix\Shared\Relay\RelayHttpRequestHead('POST', '/api/v1/upload', '', []);
        $this->hub->fireMessage($this->codec->encode(
            RelayFrameType::HTTP_REQUEST,
            $requestId,
            \Phlix\Shared\Relay\RelayHttpRequestCodec::encodeHead($head),
        ));
        $this->assertSame(1, $this->pendingAccumulatorCount($consumer));

        // Age the stamp past the idle bound; the next tunnel activity sweeps it.
        $prop = new \ReflectionProperty(RelayConsumer::class, 'requestAccumulators');
        $accs = $prop->getValue($consumer);
        $accs[$requestId]['last_seen_ns'] = hrtime(true) - 61_000_000_000;
        $prop->setValue($consumer, $accs);

        $sentBefore = count($this->hub->sent);
        $this->hub->fireMessage($this->codec->encode(RelayFrameType::HEARTBEAT, 0, ''));

        $this->assertSame(0, $this->pendingAccumulatorCount($consumer), 'the idle sweep discards the stale assembly');

        $status = 0;
        $body = '';
        for ($i = $sentBefore; $i < count($this->hub->sent); $i++) {
            $frame = $this->codec->decode($this->hub->sent[$i]);
            $this->assertNotNull($frame);
            if ($frame->type !== RelayFrameType::HTTP_RESPONSE) {
                continue;
            }
            $this->assertSame($requestId, $frame->channelId());
            $chunk = \Phlix\Shared\Relay\RelayHttpResponseCodec::decode($frame->payload);
            if ($chunk->kind === RelayHttpResponseChunk::KIND_HEAD && $chunk->head !== null) {
                $status = $chunk->head->status;
            } elseif ($chunk->kind === RelayHttpResponseChunk::KIND_BODY) {
                $body .= $chunk->body;
            }
        }

        $this->assertSame(408, $status, 'the swept assembly must answer 408 Request Timeout');
        $this->assertStringContainsString('idle', $body);
    }

    public function test_global_backlog_cap_closes_the_max_holder_not_the_small_writer(): void
    {
        $ref = new \ReflectionClass(RelayConsumer::class);
        $globalCap = $ref->getConstant('MAX_PENDING_LOCAL_BYTES');
        $channelCap = $ref->getConstant('MAX_PENDING_LOCAL_BYTES_PER_CHANNEL');
        $fill = str_repeat('a', 65535); // opaque instantly (lowercase → non-HTTP)

        $consumer = $this->createConsumer();
        $this->activate($consumer);

        // Open channels 1..5 in id order so the locals map the helper's keying
        // (connection order == id order), then park channels 1, 3, 4, 5 each at
        // EXACTLY the per-channel cap (they are the true holders) and channel 2
        // as a one-byte writer; the writer's byte tips the GLOBAL cap over —
        // the largest holder, not the writer, is the one closed (S-devices-033).
        $holders = [1, 3, 4, 5];
        foreach ([1, 2, 3, 4, 5] as $id) {
            $this->openChannel($id)->fireBufferFull();
        }
        $writer = $this->local(1);
        $fills = intdiv($channelCap, 65535);
        $tail = $channelCap - $fills * 65535;
        foreach ($holders as $id) {
            for ($k = 0; $k < $fills; $k++) {
                $this->sendDataToChannel($id, $fill);
            }
            if ($tail > 0) {
                $this->sendDataToChannel($id, str_repeat('t', $tail));
            }
        }

        $this->sendDataToChannel(2, 'z');

        $guilty = $this->local(0); // channel 1 (first holder, argmax wins ties by insertion order)
        $this->assertTrue($guilty->closed, 'the max-backlog holder is closed to bound memory');
        $this->assertFalse($writer->closed, 'the small writing channel is NOT the punished one');

        $pending = $this->consumerState($consumer, 'pendingLocalData');
        $this->assertArrayNotHasKey(1, $pending);
        foreach ([2, 3, 4, 5] as $id) {
            $this->assertArrayHasKey($id, $pending);
        }
        $this->assertSame(
            count($holders) * $channelCap + 1 - $channelCap,
            $this->consumerState($consumer, 'pendingLocalBytes'),
            'the closed holder backlog leaves the global counter with it',
        );
        $this->assertTrue($this->consumerState($consumer, 'tunnelRecvPaused'), 'other backlogs keep the gate shut');
    }
}
