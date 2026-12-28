<?php

/**
 * Phlix media server component: Hub.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Hub;

use Phlix\Common\Logger\StructuredLogger;
use Phlix\Common\Runtime\WorkerContext;
use Phlix\Server\Http\Request as ServerRequest;
use Phlix\Server\Http\RequestContext;
use Phlix\Server\Http\Response as ServerResponse;
use Phlix\Shared\Relay\LivenessWindows;
use Phlix\Shared\Relay\RelayFrame;
use Phlix\Shared\Relay\RelayFrameType;
use Phlix\Shared\Relay\RelayHttpRequest;
use Phlix\Shared\Relay\RelayHttpRequestChunk;
use Phlix\Shared\Relay\RelayHttpRequestCodec;
use Phlix\Shared\Relay\RelayHttpRequestHead;
use Phlix\Shared\Relay\RelayHttpResponseCodec;
use Phlix\Shared\Relay\RelayHttpResponseHead;
use Phlix\Shared\Support\Json;
use JsonException;
use RuntimeException;
use Throwable;
use Workerman\Connection\AsyncTcpConnection;
use Workerman\Connection\ConnectionInterface;
use Workerman\Connection\TcpConnection;
use Workerman\Timer;

use function is_array;
use function is_readable;
use function is_string;
use function json_decode;
use function parse_str;
use function sprintf;
use function str_starts_with;
use function strcasecmp;
use function stripos;
use function strlen;
use function strtolower;
use function substr;

/**
 * Server-side relay client implementing the multiplexed WebSocket tunnel.
 *
 * Architecture (the SERVER half of the hub<->server relay):
 *
 *   1. Connect outbound to the hub's server-tunnel WS worker
 *      ({@see \Phlix\Hub\Relay\RelayWorker}, default ws://<hub>:8802).
 *   2. On connect, send a JSON HELLO
 *      ({"type":"hello","enrollment_jwt":"…","server_id":"…"}) as the first
 *      WS message via {@see RelayMessageFramer::encodeHello()}.
 *   3. Parse the hub's JSON HELLO_ACK ({"type":"hello_ack",…}); only then
 *      enter binary frame mode. A missing/garbage ack closes + reconnects.
 *   4. In binary mode, decode {@see RelayFrameType} frames and:
 *        - CLIENT_CONNECT: open an AsyncTcpConnection to this server's own
 *          local HTTP listener (default 127.0.0.1:8096) for the frame's
 *          per-client CHANNEL id, remembering the channel -> local connection
 *          mapping.
 *        - DATA: write the raw bytes verbatim to the local connection for the
 *          frame's channel id. Local response bytes are wrapped back into DATA
 *          frames (chunked to <= 65535), each TAGGED with that channel id, and
 *          sent to the hub.
 *        - CLIENT_DISCONNECT: close + forget the channel's local connection.
 *        - HEARTBEAT: reply with a HEARTBEAT frame and track liveness.
 *        - DISCONNECTED / ERROR: log; tunnel-level errors trigger reconnect.
 *
 * Raw-byte piping (rather than re-parsing HTTP) is the protocol-correct match:
 * the hub forwards opaque client bytes, so the server forwards them opaque too.
 *
 * MULTI-CLIENT CHANNEL DEMULTIPLEXING
 * -----------------------------------
 * Each remote client is assigned a stable uint32 CHANNEL id by the hub at
 * CLIENT_CONNECT time, carried in the frame's `seq` field
 * ({@see RelayFrame::channelId()}). Every client-scoped frame (CLIENT_CONNECT,
 * CLIENT_DISCONNECT, DATA) carries the channel id, so multiple concurrent
 * clients are fully isolated: inbound DATA is routed to the local connection
 * for its channel, and that connection's response bytes are tagged with the
 * same channel on the way back. A DATA frame for an unknown/closed channel is
 * dropped and logged. HEARTBEAT frames are tunnel-scoped (channel 0).
 *
 * @package Phlix\Hub
 * @since 0.5.0
 */
final class RelayConsumer
{
    /** Tunnel handshake/data state: not yet connected. */
    private const STATE_DISCONNECTED = 'disconnected';

    /** Tunnel handshake/data state: WS open, HELLO sent, awaiting HELLO_ACK. */
    private const STATE_HANDSHAKING = 'handshaking';

    /** Tunnel handshake/data state: HELLO_ACK received, binary mode active. */
    private const STATE_ACTIVE = 'active';

    /**
     * F-1b/A3 belt layer 3: maximum seconds between sending HELLO (transport
     * and WS upgrade are then done) and receiving HELLO_ACK. Healthy paths
     * ack sub-second; the point is to bound LIES. If any future failure mode
     * makes `onConnect` fire while the tunnel is not actually usable — the
     * F-1b incident's false TLS `true` did exactly that — the tunnel dies
     * visibly inside the deadline and reconnects bounded, instead of holding
     * a silent ESTAB forever (the H3-2 class, killed at the protocol leg).
     */
    public const HELLO_ACK_TIMEOUT_SECONDS = 20.0;

    /**
     * Truthful client IP for every relayed request. All relay traffic egresses
     * from this server's own loopback HTTP listener, so loopback is the real
     * origin. We never derive the IP from the producer-suppliable
     * x-forwarded-for header (stripped via RelayHttpRequest::withoutForbiddenHeaders())
     * because an untrusted relay producer could spoof it.
     */
    private const RELAY_REMOTE_IP = '127.0.0.1';

    /**
     * Per-request deadline for HTTP dispatch over the relay tunnel.
     *
     * Prevents one slow relayed request (e.g. a cooperative metadata call) from
     * stalling the single relay worker indefinitely. Enforced for real by
     * {@see dispatchWithDeadlineInner()} racing the dispatcher (child coroutine)
     * against `Channel::pop($deadline)` (parent): if the deadline expires first,
     * a 504 Gateway Timeout is sent and the still-running dispatch is orphaned.
     *
     * The race is COOPERATIVE: a dispatcher that never yields to the scheduler
     * (a pure blocking C call) stalls the whole event loop and no in-process
     * deadline could preempt it — such calls are bounded by the register in
     * docs/dev/BLOCKING_IO_EXCEPTIONS.md, not by this deadline.
     */
    private const DISPATCH_DEADLINE_SECONDS = 30;

    /**
     * Maximum total size (bytes) of a reassembled chunked relayed request body.
     *
     * A chunked HTTP_REQUEST (HB-2.1) whose accumulated body exceeds this cap is
     * dropped with a 413 and its accumulator discarded, so a malicious or broken
     * producer cannot grow a resident worker's memory without bound. 25 MiB
     * comfortably covers artwork/poster uploads while staying bounded.
     */
    private const MAX_REASSEMBLED_REQUEST_BODY = 26214400;

    /**
     * Maximum number of concurrent in-flight chunked-request assemblies.
     *
     * A HEAD chunk that would exceed this is refused with 503 so an attacker
     * cannot open unbounded accumulators by sending many HEADs that never END.
     */
    private const MAX_CONCURRENT_REQUEST_ASSEMBLIES = 128;

    /**
     * Hard cap on bytes parked in the tunnel egress queue while the hub
     * connection's send buffer is saturated ({@see sendTunnelFrame()}).
     *
     * The queue is what makes the local->hub direction byte-faithful under
     * back-pressure (bytes are held and ordered instead of dropped), and the
     * paused producers ({@see $pausedForTunnelDrain}) plus the paused tunnel
     * recv keep it near-empty in normal operation. The cap exists only so a
     * hub that stops reading entirely cannot grow a count=1 worker's memory
     * without bound: exceeding it fails loud — the tunnel is closed (a clean
     * reconnect is strictly better than silent corruption or an OOM) rather
     * than dropping frames into a hole. Sized well above Workerman's default
     * 1 MiB static send-buffer ceiling so flow control, never the cap, is the
     * operating mechanism (16 MiB).
     */
    private const MAX_TUNNEL_QUEUE_BYTES = 16777216;

    /**
     * Hard cap on bytes queued for hub->local directions whose local
     * connection is saturated ({@see onData()}). Tunnel recv pauses while any
     * backlog exists, so this only bounds what a single already-read WS
     * message can park; over-cap closes that channel (fail loud, no silent
     * truncation) instead of growing the worker.
     */
    private const MAX_PENDING_LOCAL_BYTES = 4194304;

    /**
     * Hard cap on bytes queued for ONE channel's saturated local connection
     * ({@see queueLocalData()}).
     *
     * The global cap above bounds the whole worker, but until S-devices-11 the
     * punish-close picked the channel that happened to write the over-cap byte,
     * letting one client's stall be paid for by another's connection. With a
     * per-channel cap, a single client cannot park more than this many bytes
     * regardless of how much headroom the global cap still has; on EITHER breach
     * the channel holding the TRUE maximum backlog is the one closed.
     */
    private const MAX_PENDING_LOCAL_BYTES_PER_CHANNEL = 1048576;

    /**
     * Upper bound for a cadence passed to Workerman's `Timer::add()` (PHP 8.5
     * compatibility wave, 2026-12-27). The vendor arm computes its run-time key
     * as `(int) floor(time() + $interval)`; since PHP 8.5 a float beyond the
     * int range raises "is not representable as an int, cast occurred" at that
     * cast, so a config whose pingInterval approaches PHP_INT_MAX made the arm
     * itself a warning — and the suite's failOnWarning gate counts a warning as
     * a failure. 10 years is centuries clear of any real cadence, keeps
     * `time() + $interval` inside the int domain on both legs, and preserves
     * the practical semantics of a degenerate cadence (it still effectively
     * never fires). The persisted state file is untouched by the clamp: the
     * staleAfterSeconds saturation the overflow tests pin is written by
     * writeRelayState(), not by the timer key.
     */
    private const MAX_ARMABLE_TIMER_SECONDS = 315360000;

    /**
     * Idle bound for an in-flight chunked-request accumulator (S-devices-11,
     * devices-032). A stalled upload that never sends its END chunk previously
     * pinned its head + partial body for the life of the worker (or until an
     * explicit cancel/teardown). Every chunk arrival sweeps accumulators whose
     * last-touch hrtime stamp is older than this: they are discarded (with a 408
     * so the browser learns) instead of waiting for a cancel that may never come.
     */
    private const REQUEST_ACCUMULATOR_IDLE_SECONDS = 60;

    /**
     * Maximum bytes the channel request-head firewall will buffer while hunting
     * a terminating CRLFCRLF ({@see screenChannelPayload()}). A first head that
     * does not complete within this budget closes the channel fail-loud — the
     * firewall must never grow an unbounded per-channel scan buffer.
     */
    private const MAX_RELAY_HEAD_SCAN_BYTES = 65536;

    /**
     * Bytes the chunked-body framing tracker will buffer while hunting a chunk
     * size or trailer line ({@see screenChannelPayload()}). Such lines are short
     * by spec; a line still unterminated past this bound is unparsable framing,
     * which the firewall refuses by closing the channel rather than buffering.
     */
    private const MAX_RELAY_CHUNK_LINE_BYTES = 4096;

    /**
     * Wire bytes the pipe firewall answers a denied channel request with, on the
     * channel itself before closing it (raw-HTTP client on the hub side expects
     * an HTTP response, not a frame). Body 'Not found' is byte-identical to the
     * dispatcher's envelope-path denial ({@see RelayRequestDispatcher::dispatch()}).
     */
    private const RELAY_CHANNEL_DENIED_RESPONSE =
        "HTTP/1.1 404 Not Found\r\n"
        . "Content-Type: text/plain; charset=utf-8\r\n"
        . "Content-Length: 9\r\n"
        . "Connection: close\r\n"
        . "\r\n"
        . 'Not found';

    /** @var RelayConfig */
    private RelayConfig $config;

    /** @var HubClient */
    private HubClient $hubClient;

    /** @var StructuredLogger */
    private StructuredLogger $logger;

    /** @var string */
    private string $serverId;

    /** @var RelayMessageFramer Wire codec for the multiplexed protocol. */
    private RelayMessageFramer $codec;

    /** @var AsyncTcpConnection|null Outbound WS connection to the hub. */
    private ?AsyncTcpConnection $connection = null;

    /** @var bool */
    private bool $running = false;

    /** @var string Current tunnel state (STATE_*). */
    private string $state = self::STATE_DISCONNECTED;

    /** @var int|null */
    private ?int $reconnectTimer = null;

    /** @var int|null */
    private ?int $heartbeatTimer = null;

    /**
     * One-shot HELLO_ACK deadline timer id (F-1b); null when not armed. The
     * sentinel is null — never 0 — because timer ids may legitimately start
     * at 0 (M-S1 law, see {@see \Phlix\Hub\TlsRelayConnection::$handshakeTimerId}).
     */
    private ?int $helloAckTimer = null;

    /**
     * M1 (asphp review): monotonic seconds ({@see hrtime()}) of the most recent
     * inbound BYTE on the live tunnel, or null while no tunnel is active.
     * The read-side liveness watchdog ({@see checkTunnelLiveness()}) compares
     * the silence against one hub heartbeat cycle plus {@see RelayConfig::$pingTimeout}.
     */
    private ?float $lastTunnelInboundAt = null;

    /**
     * @var bool Whether a relay-state field changed since the last persist
     *      ({@see markRelayStateDirty()}).
     */
    private bool $relayStateDirty = false;

    /**
     * @var bool Whether write-through of {@see markRelayStateDirty()} is
     *      suspended while a known burst of session changes is processed
     *      ({@see closeAllLocalConnections()}); the burst ends with one flush.
     */
    private bool $relayStateWritesSuspended = false;

    /** @var int Number of consecutive reconnection attempts (exponential backoff). */
    private int $reconnectAttempts = 0;

    /** @var \DateTimeImmutable|null Timestamp of the last tunnel disconnect. */
    private ?\DateTimeImmutable $lastDisconnectTime = null;

    /**
     * @var string|null Human-readable reason the last connect attempt failed
     *      (or a proactive advisory such as the plaintext-port TLS mismatch),
     *      surfaced to the admin via {@see RelayStateStore}. Cleared on a
     *      successful HELLO_ACK.
     */
    private ?string $lastConnectError = null;

    /** @var \DateTimeImmutable|null When {@see $lastConnectError} was recorded. */
    private ?\DateTimeImmutable $lastConnectErrorAt = null;

    /**
     * @var RelayIdentityResolver|null Server-side hub-user → server-user
     *      resolution (S301). Optional so pre-S301 construction sites and the
     *      identity tests keep working; null means every relayed request keeps
     *      its raw hub-stamped principal (the pre-S301 behaviour).
     */
    private ?RelayIdentityResolver $identityResolver = null;

    /**
     * @var bool Whether the likely-plaintext-port TLS-mismatch warning has been
     *      logged this process, so a reconnect loop does not spam the log.
     */
    private bool $tlsMismatchWarned = false;

    /**
     * @var bool Whether the plaintext-tunnel impersonation warning (M5) has been
     *      logged this process, so a reconnect loop does not spam the log.
     */
    private bool $plaintextWarned = false;

    /**
     * Effective per-request dispatch deadline in seconds ({@see
     * DISPATCH_DEADLINE_SECONDS}; constructor seam overrides it for tests).
     */
    private int $dispatchDeadlineSeconds;

    /** @var int Nanoseconds from hrtime(true) when the session started. */
    private int $sessionStartTime = 0;

    /** @var string|null Hub-assigned relay session id (from HELLO_ACK). */
    private ?string $relaySessionId = null;

    /** @var bool Whether the session-end log has already been emitted. */
    private bool $sessionEndLogged = false;

    /** @var string Buffered incoming binary data awaiting frame boundaries. */
    private string $recvBuffer = '';

    /**
     * Local HTTP connections keyed by per-client CHANNEL id.
     *
     * The channel id is the uint32 the hub assigns at CLIENT_CONNECT and carries
     * in every client-scoped frame's `seq` field. This map is the inverse of the
     * hub's channel→client map and is how concurrent clients stay isolated.
     *
     * @var array<int, AsyncTcpConnection>
     */
    private array $localConnections = [];

    /**
     * Channel ids whose local connection has been {@see AsyncTcpConnection::pauseRecv()}'d
     * because the hub tunnel's send buffer was full when {@see sendDataFrame()}
     * tried to relay their bytes (SV-2.3, [S-F36], the local->hub direction).
     *
     * The tunnel connection is a SINGLE shared object multiplexing every
     * channel, so it exposes only one `onBufferDrain` slot — a naive
     * per-channel callback registration would clobber earlier channels'
     * resume callbacks. Instead every paused channel id is recorded here and
     * the ONE always-armed tunnel drain handler ({@see armTunnelFlowControl()})
     * resumes every pending channel once the egress queue has flushed. Entries
     * are removed as soon as their channel closes (see {@see onLocalClose()},
     * {@see closeLocalConnection()}, {@see closeAllLocalConnections()}) so
     * this cannot grow unbounded across the life of a resident worker.
     *
     * @var array<int, true>
     */
    private array $pausedForTunnelDrain = [];

    /**
     * Whether the hub tunnel's Workerman send buffer is currently saturated.
     *
     * M2: Workerman 5.x `send()` returns false when its send buffer is full —
     * AND the packet is already DISCARDED by then — so its return value can
     * never be the flow-control signal (a "pause after the drop" design opens
     * a byte-hole in the middle of every stall). The house-correct idiom
     * (src/Server/WebSocket/Connection.php, MessageHandler::isConnectionBufferFull)
     * mirrors saturation through the connection's own `onBufferFull` /
     * `onBufferDrain` callbacks and decides BEFORE sending. This flag is that
     * mirror for the tunnel, armed at connect time; while true, every egress
     * frame is parked in {@see $tunnelSendQueue} instead of hitting `send()`
     * at all, so no byte is ever offered to a full buffer.
     */
    private bool $tunnelBufferFull = false;

    /**
     * FIFO of encoded frame bytes waiting out a tunnel send-buffer saturation
     * ({@see sendTunnelFrame()}, {@see flushTunnelQueue()}).
     *
     * Ordering is preserved by construction: nothing enters this queue while
     * the buffer is non-full, and the buffer's own bytes always precede the
     * queue (Workerman only fires drain once the buffer is EMPTY, which is
     * when flushing starts). Bounded by {@see MAX_TUNNEL_QUEUE_BYTES}.
     *
     * @var list<string>
     */
    private array $tunnelSendQueue = [];

    /** @var int Sum of strlen() over {@see $tunnelSendQueue}. */
    private int $tunnelSendQueueBytes = 0;

    /**
     * Channel ids whose LOCAL connection send buffer is saturated (hub->local
     * direction mirror of {@see $tunnelBufferFull}), armed per-channel by
     * {@see armLocalFlowControl()} at CLIENT_CONNECT time.
     *
     * @var array<int, true>
     */
    private array $localBufferFull = [];

    /**
     * Hub->local bytes queued per channel while that channel's local write side
     * is saturated ({@see onData()}). Paired with {@see $localBufferFull};
     * flushed on the channel's buffer-drain event. Any backlog at all pauses
     * tunnel recv ({@see recomputeTunnelRecvGate()}) so the queue stays bounded
     * by the last already-read WS message, and total bytes are capped by
     * {@see MAX_PENDING_LOCAL_BYTES}.
     *
     * @var array<int, string>
     */
    private array $pendingLocalData = [];

    /** @var int Sum of strlen() over {@see $pendingLocalData}. */
    private int $pendingLocalBytes = 0;

    /**
     * Pipe request-head firewall state per channel (S-devices-11, devices-004).
     *
     * mode 'scan': hunting for the terminating CRLFCRLF of an HTTP request head
     * in the buffered bytes; nothing is forwarded until a head completes (it is
     * forwarded sanitized — forwarded-trust headers stripped — or refused).
     * mode 'body': a Content-Length body is being drained (remaining_body bytes
     * still to pass) before the channel returns to 'scan' for the next
     * keep-alive request. modes 'chunk-size'/'chunk-data'/'chunk-trailer': an
     * HTTP/1.1 chunked body under tracked framing — size line, body bytes plus
     * their CRLF, then trailer lines to the terminating empty line, at which
     * point the head scan re-arms (r2: chunked bodies never opt out of the
     * firewall; unparsable framing closes the channel fail-loud). mode
     * 'opaque': the channel carries something the firewall cannot bound — a
     * CONNECT tunnel, or a first stream whose bytes can never form an HTTP
     * request line — bytes flow verbatim, as they did before this firewall
     * existed. Forgotten with the channel.
     *
     * @var array<int, array{mode: string, buffer: string, remaining_body: int}>
     */
    private array $channelScreen = [];

    /**
     * Whether hub tunnel recv is paused by the local-backlog gate
     * ({@see recomputeTunnelRecvGate()}).
     */
    private bool $tunnelRecvPaused = false;

    /**
     * File-backed HTTP responses parked mid-stream because the tunnel egress
     * saturated, keyed by relay request id. The read handle stays open with
     * the un-sent byte count so {@see continuePendingFileStreams()} resumes at
     * the exact next chunk once the tunnel drains — a slow hub only slows a
     * stream, it never truncates one (M2; replaces the old drop-and-break
     * behavior that silently shortened file responses).
     *
     * @var array<int, array{handle: resource, remaining: int, response: ServerResponse}>
     */
    private array $pendingFileStreams = [];

    /**
     * In-flight chunked-request assemblies keyed by relay request id (HB-2.1).
     *
     * A relayed request whose body exceeds a single 65535-byte frame arrives as
     * an HTTP_REQUEST HEAD chunk, then zero or more BODY chunks, then an END
     * chunk, all sharing one request id (see {@see RelayHttpRequestCodec}). This
     * map accumulates the head + raw body bytes between those frames and is
     * finalized (and cleared) on END. It is also cleared on cancel and tunnel
     * teardown so a producer that never sends END cannot leak memory in the
     * resident worker.
     *
     * @var array<int, array{head: RelayHttpRequestHead, body: string, size: int, last_seen_ns: int}>
     */
    private array $requestAccumulators = [];

    /**
     * Factory that opens the outbound hub WS connection.
     *
     * @var (callable(string): AsyncTcpConnection)|null
     */
    private $hubConnectionFactory;

    /**
     * Factory that opens a local HTTP connection for a client.
     *
     * @var (callable(string): AsyncTcpConnection)|null
     */
    private $localConnectionFactory;

    /**
     * Dispatcher for HTTP_REQUEST frames: routes a synthetic request through
     * the server's local app routers and returns the response. When null, the
     * server cannot service proxied HTTP requests and replies 503.
     *
     * @var (callable(ServerRequest): ServerResponse)|null
     */
    private $httpDispatcher;

    /**
     * Optional per-worker segment-process registry used to kill any tracked
     * on-demand ffmpeg encode when the browser abandons a streaming request
     * (SV-4.2 [S-F23], the server half of the X1 HTTP_CANCEL chain). Null unless
     * wired via {@see setSegmentProcessRegistry()}.
     *
     * The relay fork dispatches proxied HTTP_REQUEST frames IN THIS PROCESS (via
     * its own {@see \Phlix\Hub\RelayRequestDispatcher}), so an on-demand encode a
     * relayed segment request launches registers into this same per-worker
     * registry singleton. The encode is grouped under the hub channel/request id
     * (published into {@see RequestContext} during dispatch), so
     * {@see onHttpCancel()} kills it directly by channel id via
     * {@see \Phlix\Media\Transcoding\SegmentProcessRegistry::killGroup()}.
     * {@see closeLocalConnection()} remains the belt-and-braces teardown of the
     * forwarded request.
     *
     * @var \Phlix\Media\Transcoding\SegmentProcessRegistry|null
     */
    private $segmentRegistry = null;

    /**
     * Cross-process state store. When set (relay fork), the tunnel's
     * connected/active/error state is persisted so the HTTP-worker health and
     * admin surfaces (S39/S40) can read the real fork's state — the container
     * copy they hold is never started. Null in unit tests / the HTTP-worker
     * copy that only reads.
     *
     * @var RelayStateStore|null
     */
    private ?RelayStateStore $stateStore = null;

    /**
     * @param RelayConfig      $config                  Relay configuration.
     * @param HubClient        $hubClient               Hub client (for enrollment info).
     * @param StructuredLogger $logger                  Logger instance.
     * @param string           $serverId                Hub-assigned server UUID.
     * @param (callable(string): AsyncTcpConnection)|null $hubConnectionFactory
     *        Optional hub-connection factory override (for testing). Receives the
     *        Workerman WS address and returns a connection.
     * @param (callable(string): AsyncTcpConnection)|null $localConnectionFactory
     *        Optional local-connection factory override (for testing). Receives the
     *        Workerman tcp:// address and returns a connection.
     * @param (callable(ServerRequest): ServerResponse)|null $httpDispatcher
     *        Dispatcher for proxied HTTP_REQUEST frames (routes a synthetic request
     *        through the local app and returns the response). Null disables HTTP
     *        proxying (the server replies 503 to HTTP_REQUEST frames).
     * @param RelayStateStore|null $stateStore
     *        Cross-process state store; when set, the relay fork persists tunnel
     *        state to `relay-tunnel.state.json` for the HTTP worker to read. Null
     *        disables persistence (the container/HTTP-worker copy and unit tests).
     * @param RelayIdentityResolver|null $identityResolver
     *        Server-side hub-user → server-user resolver (S301); null keeps the
     *        pre-S301 raw-principal behaviour.
     * @param int|null $dispatchDeadlineSeconds
     *        Per-request dispatch deadline override (null → {@see
     *        DISPATCH_DEADLINE_SECONDS}). A seam for tests to exercise the
     *        timeout arm without a 30 s wait; production wiring leaves it null.
     *
     * @throws \InvalidArgumentException If $dispatchDeadlineSeconds is not > 0.
     */
    public function __construct(
        RelayConfig $config,
        HubClient $hubClient,
        StructuredLogger $logger,
        string $serverId,
        ?callable $hubConnectionFactory = null,
        ?callable $localConnectionFactory = null,
        ?callable $httpDispatcher = null,
        ?RelayStateStore $stateStore = null,
        ?RelayIdentityResolver $identityResolver = null,
        ?int $dispatchDeadlineSeconds = null,
    ) {
        if ($dispatchDeadlineSeconds !== null && $dispatchDeadlineSeconds <= 0) {
            throw new \InvalidArgumentException(
                sprintf('dispatchDeadlineSeconds must be > 0, got %d', $dispatchDeadlineSeconds),
            );
        }
        $this->config = $config;
        $this->hubClient = $hubClient;
        $this->logger = $logger;
        $this->serverId = $serverId;
        $this->codec = new RelayMessageFramer();
        $this->hubConnectionFactory = $hubConnectionFactory;
        $this->localConnectionFactory = $localConnectionFactory;
        $this->httpDispatcher = $httpDispatcher;
        $this->stateStore = $stateStore;
        $this->identityResolver = $identityResolver;
        $this->dispatchDeadlineSeconds = $dispatchDeadlineSeconds ?? self::DISPATCH_DEADLINE_SECONDS;
    }

    /**
     * Wire the segment-process registry so {@see onHttpCancel()} can kill any
     * tracked on-demand ffmpeg encode for a cancelled request (SV-4.2).
     *
     * @param \Phlix\Media\Transcoding\SegmentProcessRegistry $registry Registry.
     *
     * @return void
     *
     * @since SV-4.2
     */
    public function setSegmentProcessRegistry(\Phlix\Media\Transcoding\SegmentProcessRegistry $registry): void
    {
        $this->segmentRegistry = $registry;
    }

    /**
     * Start the relay consumer (initiates the outbound tunnel to the hub).
     *
     * @return void
     *
     * @since 0.5.0
     */
    public function start(): void
    {
        if ($this->running) {
            return;
        }

        if (!$this->config->enabled) {
            $this->logger->info('RelayConsumer: relay is disabled');
            return;
        }

        if (!$this->config->requireTls) {
            $this->logger->warning(
                'RelayConsumer: require-TLS is OPTED OUT (PHLIX_RELAY_REQUIRE_TLS=0 / relay.require_tls=false); '
                . 'plaintext ws:// hub dials are permitted with a warning only. Unset it to restore the '
                . 'secure default (refuse non-wss:// dials).'
            );
        }

        $this->running = true;
        $this->connect();
    }

    /**
     * Stop the relay consumer gracefully.
     *
     * @return void
     *
     * @since 0.5.0
     */
    public function stop(): void
    {
        if (!$this->running) {
            return;
        }

        $this->running = false;

        if ($this->reconnectTimer !== null) {
            Timer::del($this->reconnectTimer);
            $this->reconnectTimer = null;
        }

        // F-1b: a stopping consumer must not leave a deadline alarm armed.
        $this->cancelHelloAckDeadline();

        if ($this->heartbeatTimer !== null) {
            Timer::del($this->heartbeatTimer);
            $this->heartbeatTimer = null;
        }

        $this->closeAllLocalConnections();

        if ($this->connection !== null) {
            $this->connection->close();
            $this->connection = null;
        }

        $this->recvBuffer = '';
        $this->requestAccumulators = [];
        // M2: same teardown as handleDisconnect — parked frames/handles must not
        // survive a stop().
        $this->resetTunnelFlowControl();
        $this->state = self::STATE_DISCONNECTED;

        $this->logger->info('RelayConsumer stopped');
    }

    /**
     * Returns whether the consumer holds an open tunnel to the hub.
     *
     * @return bool True if connected.
     *
     * @since 0.5.0
     */
    public function isConnected(): bool
    {
        return $this->connection !== null
            && $this->connection->getStatus() === \Workerman\Connection\TcpConnection::STATUS_ESTABLISHED;
    }

    /**
     * Returns whether the tunnel has completed the HELLO handshake and is in
     * binary frame mode.
     *
     * @return bool True if active.
     *
     * @since 0.5.0
     */
    public function isActive(): bool
    {
        return $this->state === self::STATE_ACTIVE;
    }

    /**
     * Returns the number of consecutive reconnection attempts.
     *
     * @return int Reconnect attempts count.
     *
     * @since 0.13.0
     */
    public function getReconnectAttempts(): int
    {
        return $this->reconnectAttempts;
    }

    /**
     * Returns the count of currently active relay sessions (connected clients).
     *
     * @return int Active session count.
     *
     * @since 0.13.0
     */
    public function getActiveSessionCount(): int
    {
        return count($this->localConnections);
    }

    /**
     * Returns the timestamp of the last tunnel disconnect.
     *
     * @return string|null ISO 8601 timestamp or null if never disconnected.
     *
     * @since 0.13.0
     */
    public function getLastDisconnectTime(): ?string
    {
        return $this->lastDisconnectTime?->format('c');
    }

    /**
     * Record the reason the last connect attempt failed (or a proactive
     * advisory), with a timestamp, for the admin health panel to surface.
     *
     * @param string $message Human-readable reason.
     *
     * @return void
     *
     * @since 0.20.0
     */
    private function recordConnectError(string $message): void
    {
        $this->lastConnectError = $message;
        $this->lastConnectErrorAt = new \DateTimeImmutable();
    }

    /**
     * Persist the current tunnel state to the cross-process state store.
     *
     * No-op when no store is wired (unit tests / the HTTP-worker copy). The
     * relay fork is the SOLE writer of `relay-tunnel.state.json`; the HTTP
     * worker only reads it (S39/S40).
     *
     * @return void
     *
     * @since 0.20.0
     */
    private function writeRelayState(): void
    {
        $this->relayStateDirty = false;

        $pingInterval = $this->config->pingInterval;
        $staleAfterSeconds = max(
            RelayStateStore::MIN_STALE_AFTER_SECONDS,
            $pingInterval * 3,
        );
        // v0.57 adoption (LivenessWindows, M-22/C-09): the pair this fork
        // governs — heartbeat cadence vs the silence window declared to the
        // staleness gate readers — now runs through the shared VO, so the
        // estate's 3x liveness margin is executable law instead of prose.
        // assertMargin() cannot fire for the expression above as written; its
        // teeth are prospective: any future edit that decouples the declared
        // window from the cadence (a re-tuned multiplier, a pinned constant)
        // halts here instead of silently ghost-reaping live tunnels. The
        // literal *3 stays literal on purpose — the VO independently
        // re-derives the factor from LivenessWindows::MIN_MARGIN_FACTOR, so
        // the two sources must agree or the write path reddens.
        // Degenerate cadences (below one second) keep the byte-exact legacy
        // floor value: RelayConfig casts junk env to 0, the VO refuses
        // sub-second axes fail-fast, and a live worker must not newly crash
        // on a config that historically wrote 30 (zero-behavior adoption law;
        // mirrors checkTunnelLiveness()'s own <1 grace guard).
        // The belt is two-sided (r1 cure): past the int-product edge the
        // legacy expression saturates to a FLOAT and was always written
        // silently — the readers clamp it at MAX_STALE_AFTER_SECONDS. The VO
        // is an int domain, so delegation stops exactly where the product
        // leaves it; overflow cadences keep the pre-adoption float pass-
        // through instead of newly crashing the six event-path writers.
        // The predicate is is_int(), not `<= PHP_INT_MAX`: PHP compares
        // int-vs-float by casting the int, and the saturated float of
        // (intdiv(PHP_INT_MAX,3) + 1) * 3 (9.2233720368547758e18) compares
        // <= against the cast bound as EQUAL — the comparison shape lets
        // exactly the float values it exists to exclude slip through into
        // the int-typed VO. The extended differential measured that band.
        if ($pingInterval >= 1 && is_int($staleAfterSeconds)) {
            $windows = LivenessWindows::new($pingInterval, $staleAfterSeconds);
            $windows->assertMargin();
            $staleAfterSeconds = $windows->reapAfterSilenceSeconds();
        }

        $this->stateStore?->writeRelayState([
            'connected' => $this->isConnected(),
            'active' => $this->isActive(),
            'reconnectAttempts' => $this->reconnectAttempts,
            'activeSessions' => $this->getActiveSessionCount(),
            'lastDisconnectTime' => $this->getLastDisconnectTime(),
            'lastConnectError' => $this->lastConnectError,
            'lastConnectErrorAt' => $this->lastConnectErrorAt?->format('c'),
            // S40 staleness gate: tell readers how often this fork refreshes the
            // file, so a dead fork's frozen snapshot can be recognised as such
            // instead of reporting `connected: true` forever
            // ({@see RelayStateStore::isStateStale()}). While the tunnel is up
            // the ping timer rewrites the state every pingInterval seconds.
            'staleAfterSeconds' => $staleAfterSeconds,
        ]);
    }

    /**
     * Persist the changed session count (write-through, burst-coalesced).
     *
     * Used for the only high-frequency field — `activeSessions` — which changes
     * on every relayed session open/close. Before S40 nothing wrote state at
     * those moments (the only three writes were HELLO_ACK, disconnect and
     * reconnect, all of which happen with `localConnections` EMPTY), so
     * `activeSessions` was STRUCTURALLY pinned to 0 in `/api/v1/health/relay`
     * and the admin relay status endpoint even with live relayed sessions.
     *
     * The write is immediate rather than timer-deferred: the call sites are one
     * per relayed CLIENT channel (`onClientConnect`, `onLocalClose`,
     * `closeLocalConnection`) — NOT per relayed HTTP request, which never
     * touches `localConnections` — so the natural rate is a handful of ~50 µs
     * atomic writes per minute. The one place that genuinely bursts is
     * {@see closeAllLocalConnections()}, which suspends write-through and ends
     * with a single flush. A deferred flush was tried first and rejected: it
     * depends on a running event loop, which the relay fork does not have during
     * `onWorkerStart`, and would silently drop the update there.
     *
     * @return void
     *
     * @since 0.20.0
     */
    private function markRelayStateDirty(): void
    {
        if ($this->stateStore === null) {
            return;
        }

        $this->relayStateDirty = true;

        if ($this->relayStateWritesSuspended) {
            return;
        }

        $this->writeRelayState();
    }

    /**
     * Persist the relay state if {@see markRelayStateDirty()} flagged a change.
     *
     * @return void
     *
     * @since 0.20.0
     */
    private function flushRelayStateIfDirty(): void
    {
        if (!$this->relayStateDirty) {
            return;
        }

        $this->writeRelayState();
    }

    /**
     * Connect to the hub's server-tunnel WS endpoint.
     *
     * @return void
     *
     * @since 0.5.0
     */
    private function connect(): void
    {
        $this->logger->debug('RelayConsumer::connect() START', [
            'current_state' => $this->state,
            'connection_exists' => $this->connection !== null,
            'connection_status' => $this->connection?->getStatus(),
            'running' => $this->running,
            'reconnect_attempts' => $this->reconnectAttempts,
            'last_disconnect_time' => $this->lastDisconnectTime?->format('c'),
            'server_id' => $this->serverId,
        ]);

        // Prevent concurrent connect attempts while already active.
        if ($this->state === self::STATE_ACTIVE) {
            $this->logger->debug('RelayConsumer::connect() early return - already STATE_ACTIVE');
            return;
        }

        // During HANDSHAKING with an existing connection, close it first so a
        // racing reconnect can replace the stale socket cleanly.
        if ($this->state === self::STATE_HANDSHAKING && $this->connection === null) {
            $this->logger->debug('RelayConsumer::connect() early return - HANDSHAKING and connection is null');
            $this->state = self::STATE_DISCONNECTED;
            return;
        }

        // Defensive: never orphan a prior connection. If connect() races a
        // still-open socket (e.g. a reconnect fires before the previous close
        // hook nulled it), detach its callbacks first — so its close hook does
        // NOT re-enter handleDisconnect() and schedule a competing reconnect —
        // then close it, releasing the socket instead of leaking it.
        if ($this->connection !== null) {
            $this->logger->debug('RelayConsumer::connect() closing stale connection', [
                'stale_connection_status' => $this->connection->getStatus(),
            ]);
            $stale = $this->connection;
            $this->connection = null;
            $stale->onConnect = null;
            $stale->onMessage = null;
            $stale->onError = null;
            $stale->onClose = null;
            $stale->onBufferFull = null;
            $stale->onBufferDrain = null;
            $stale->close();
            // M2: the stale tunnel's parked egress queue / local backlogs /
            // parked file streams are unreachable now — release them before the
            // fresh connection arms its own flow-control callbacks.
            $this->resetTunnelFlowControl();
        }

        $wsUrl = $this->config->buildHubRelayWsUrl();
        $this->logger->debug('RelayConsumer::connect() built hub relay WS URL', [
            'ws_url' => $wsUrl,
            'ws_url_empty' => $wsUrl === '',
        ]);
        if ($wsUrl === '') {
            $this->logger->error('RelayConsumer: no hub relay WS endpoint configured');
            $this->recordConnectError('no hub relay endpoint configured');
            $this->scheduleReconnect();
            return;
        }

        // R17-01: fail-closed knob. With PHLIX_RELAY_REQUIRE_TLS=1 a plaintext
        // (non-wss://) hub dial is REFUSED, not merely warned about — the tunnel
        // trust model honors X-Phlix-Relay-User verbatim, so ws:// exposes every
        // relayed request to path-positioned impersonation. require_tls WINS over
        // allow_plaintext_tunnel: an explicit ACK cannot re-open a refused dial.
        // Opted out (=0) = legacy warn-only behavior (warnIfPlaintextTunnel below).
        if ($this->refusePlaintextUnderRequireTls($wsUrl)) {
            $this->recordConnectError(
                'plaintext relay dial refused: require_tls is enabled (PHLIX_RELAY_REQUIRE_TLS=1)'
            );
            $this->scheduleReconnect();
            return;
        }

        // 38.1: log-only heads-up (once) when the resolved URL is wss:// but
        // relay TLS is not explicitly enabled — the classic silent-hang risk
        // (TLS handshake to a plaintext hub relay port never completes). This
        // does NOT persist a down-reason: an explicit wss:// override with a
        // TLS hub relay port is healthy, so a preemptive state write would be a
        // false positive for the S40 health panel.
        $this->warnIfLikelyTlsMismatch($wsUrl);
        $this->warnIfPlaintextTunnel($wsUrl);

        $enrollment = $this->hubClient->loadEnrollment();
        $this->logger->debug('RelayConsumer::connect() loaded enrollment', [
            'enrollment_exists' => $enrollment !== null,
        ]);
        if ($enrollment === null) {
            $this->logger->error('RelayConsumer: cannot connect without enrollment');
            $this->recordConnectError('not enrolled (no stored hub enrollment)');
            $this->scheduleReconnect();
            return;
        }

        $this->logger->info('RelayConsumer connecting', [
            'url' => $wsUrl,
            'server_id' => $this->serverId,
        ]);

        $this->recvBuffer = '';
        $this->state = self::STATE_HANDSHAKING;
        $this->logger->debug('RelayConsumer::connect() calling openHubConnection()', [
            'ws_url' => $wsUrl,
            'url_scheme' => parse_url($wsUrl, PHP_URL_SCHEME),
        ]);

        try {
            $this->connection = $this->openHubConnection($wsUrl);
            $this->logger->debug('RelayConsumer::connect() openHubConnection() returned', [
                'connection_class' => get_class($this->connection),
                'connection_id' => spl_object_id($this->connection),
                'connection_status' => $this->connection->getStatus(),
            ]);
        } catch (Throwable $e) {
            $this->logger->error('RelayConsumer::connect() openHubConnection() threw exception', [
                'exception_class' => get_class($e),
                'exception_message' => $e->getMessage(),
                'exception_code' => $e->getCode(),
                'exception_file' => $e->getFile(),
                'exception_line' => $e->getLine(),
                'exception_trace' => $e->getTraceAsString(),
            ]);
            $this->recordConnectError('failed to open hub connection: ' . $e->getMessage());
            $this->scheduleReconnect();
            return;
        }

        $enrollmentJwt = $enrollment->enrollmentJwt;

        $this->logger->debug('RelayConsumer::connect() setting onConnect callback');
        $this->connection->onConnect = function (AsyncTcpConnection $conn) use ($enrollmentJwt): void {
            $this->logger->info('RelayConsumer connected; sending HELLO');
            $this->sendHello($enrollmentJwt);
            // F-1b/A3: bound the un-ACKED window. A transport that reports
            // itself connected but cannot carry a relay handshake must die
            // visibly and reconnect, never sit silently ESTABLISHED (H3-2).
            $this->armHelloAckDeadline();
        };

        $this->logger->debug('RelayConsumer::connect() setting onMessage callback');
        $this->connection->onMessage = function (ConnectionInterface $conn, string $data): void {
            $this->onHubMessage($data);
        };

        $this->logger->debug('RelayConsumer::connect() setting onError callback');
        $this->connection->onError = function (ConnectionInterface $conn, int $code, string $msg): void {
            $this->logger->error('RelayConsumer connection error', [
                'code' => $code,
                'message' => $msg,
            ]);
        };

        $this->logger->debug('RelayConsumer::connect() setting onClose callback');
        $this->connection->onClose = function (ConnectionInterface $conn): void {
            $this->logger->warning('RelayConsumer connection closed');
            $this->handleDisconnect();
        };

        // M2: mirror the tunnel's send-buffer saturation through its own
        // onBufferFull/onBufferDrain callbacks (the house idiom from
        // Server/WebSocket) instead of inferring saturation from send()===false
        // after Workerman has already discarded the packet.
        $this->armTunnelFlowControl();

        // Capture the connection up front: arming callbacks and connect() can
        // synchronously invoke onClose (immediate DNS/socket error) which nulls
        // $this->connection via handleDisconnect(), so re-dereferencing it
        // after connect() would spl_object_id(null) and throw a spurious
        // TypeError that masks the real synchronous-close.
        $hubConnection = $this->connection;
        if ($hubConnection === null) {
            $this->logger->debug('RelayConsumer::connect() connection already gone after arming');
            return;
        }
        $connId = spl_object_id($hubConnection);
        $this->logger->debug('RelayConsumer::connect() calling $connection->connect()', [
            'connection_id' => $connId,
            'connection_status_before_connect' => $hubConnection->getStatus(),
        ]);
        try {
            $hubConnection->connect();
            $this->logger->debug('RelayConsumer::connect() $connection->connect() returned', [
                'connection_id' => $connId,
                'connection_status_after_connect' => $this->currentConnectionStatus(),
            ]);
        } catch (Throwable $e) {
            $this->logger->error('RelayConsumer::connect() $connection->connect() threw exception', [
                'exception_class' => get_class($e),
                'exception_message' => $e->getMessage(),
                'exception_code' => $e->getCode(),
                'exception_file' => $e->getFile(),
                'exception_line' => $e->getLine(),
                'exception_trace' => $e->getTraceAsString(),
            ]);
            $this->recordConnectError('connect() failed: ' . $e->getMessage());
            $this->scheduleReconnect();
        }
    }

    /**
     * Read the current hub connection's status, null-safe.
     *
     * connect() may synchronously invoke onClose (an immediate DNS/socket
     * error), which nulls $this->connection via handleDisconnect(). Reading the
     * status through this helper honors the property's declared nullable type so
     * the post-connect debug log cannot spl_object_id(null)/getStatus() on a
     * nulled connection and throw a spurious TypeError.
     *
     * @return int|string|null Workerman connection status, or null if closed.
     *
     * @since 0.13.0
     */
    private function currentConnectionStatus(): int|string|null
    {
        return $this->connection?->getStatus();
    }

    /**
     * Open the outbound hub WS connection (overridable for tests).
     *
     * @param string $wsUrl Workerman WS address (ws://… or wss://…).
     *
     * @return AsyncTcpConnection
     *
     * @since 0.5.0
     */
    private function openHubConnection(string $wsUrl): AsyncTcpConnection
    {
        $this->logger->debug('RelayConsumer::openHubConnection() START', [
            'ws_url' => $wsUrl,
            'ws_url_scheme' => parse_url($wsUrl, PHP_URL_SCHEME),
            'ws_url_host' => parse_url($wsUrl, PHP_URL_HOST),
            'ws_url_port' => parse_url($wsUrl, PHP_URL_PORT),
            'has_hub_connection_factory' => $this->hubConnectionFactory !== null,
        ]);

        if ($this->hubConnectionFactory !== null) {
            $this->logger->debug('RelayConsumer::openHubConnection() using hubConnectionFactory');
            $result = ($this->hubConnectionFactory)($wsUrl);
            $this->logger->debug('RelayConsumer::openHubConnection() hubConnectionFactory returned', [
                'connection_class' => get_class($result),
            ]);
            return $result;
        }

        // 38.1/38.3: the transport decision (plaintext vs TLS + SSL context) is
        // derived purely from the resolved URL scheme + config, so only a wss://
        // URL gets an SSL context and transport='ssl'. A ws:// URL stays plain
        // tcp — attaching TLS to a plaintext hub relay port is what deadlocked
        // the handshake before.
        $transport = $this->resolveHubTransport($wsUrl);

        $this->logger->debug('RelayConsumer::openHubConnection() creating new AsyncTcpConnection', [
            'address' => $transport['address'],
            'use_tls' => $transport['useTls'],
            'protocol' => $transport['protocol'],
        ]);

        // F-1: a wss:// hub tunnel MUST use TlsRelayConnection, whose handshake
        // drive re-enters enable_crypto on BOTH readable and writable (and fails
        // closed on a FIN/timeout). The vendored AsyncTcpConnection re-arms on
        // readable ONLY, which strands the handshake once the peer flight is
        // consumed with nothing left to read (the 26-minute silent ESTAB). A
        // plaintext (ws://) tunnel keeps the stock connection unchanged.
        $connection = $transport['useTls']
            ? new TlsRelayConnection($transport['address'], $transport['context'])
            : new AsyncTcpConnection($transport['address'], $transport['context']);
        // S301 live-proof finding: the CLIENT-side protocol is Ws, never
        // Websocket (see {@see resolveHubTransport()} for the measured proof).
        $connection->protocol = $transport['protocol'];
        if ($transport['useTls']) {
            $connection->transport = 'ssl';
        }

        $this->logger->debug('RelayConsumer::openHubConnection() AsyncTcpConnection created', [
            'connection_class' => get_class($connection),
            'connection_id' => spl_object_id($connection),
            'connection_status' => $connection->getStatus(),
            'use_tls' => $transport['useTls'],
        ]);

        return $connection;
    }

    /**
     * Pure transport decision for the hub tunnel: map the resolved WS URL to the
     * Workerman connection address, whether TLS is used, the SSL context, and
     * the application protocol class.
     *
     * Extracted so the TLS-vs-scheme choice can be asserted in a unit test
     * without opening a live connection (38.1 acceptance).
     *
     * Workerman's {@see AsyncTcpConnection} needs the `ws://` scheme (its
     * client `Ws` application protocol) with `transport='ssl'` for a wss tunnel —
     * `wss://` is NOT a registered transport, so the scheme is rewritten to
     * `ws://` for the ADDRESS and TLS is switched on via transport + context.
     * A `ws://` URL yields no SSL context and no ssl transport (plain tcp).
     *
     * ⚠ The protocol class is {@see \Workerman\Protocols\Ws} — the CLIENT-side
     * WebSocket protocol that performs the upgrade handshake — NEVER
     * {@see \Workerman\Protocols\Websocket}, which is the SERVER-side protocol
     * with no client `onConnect`, so the upgrade request is never sent and the
     * HELLO sits buffered in `tmpWebsocketData` forever (measured live against
     * a real hub: `Websocket` timed out with zero bytes exchanged; `Ws`
     * completed the handshake and received `hello_ack`). The constructor
     * auto-detects `Ws` from the `ws://` scheme; this entry is the single,
     * pinned source of that choice.
     *
     * @param string $wsUrl Resolved hub relay WS URL (ws:// or wss://).
     *
     * @return array{address: string, useTls: bool, context: array<string, mixed>, protocol: class-string}
     *
     * @since 0.20.0
     */
    private function resolveHubTransport(string $wsUrl): array
    {
        $useTls = parse_url($wsUrl, PHP_URL_SCHEME) === 'wss';
        $address = str_replace('wss://', 'ws://', $wsUrl);
        $context = $useTls ? $this->buildSslContext() : [];

        return [
            'address' => $address,
            'useTls' => $useTls,
            'context' => $context,
            // S301 live-proof finding: Ws (client), never Websocket (server).
            'protocol' => \Workerman\Protocols\Ws::class,
        ];
    }

    /**
     * Build the SSL stream context for a wss:// hub tunnel (38.3).
     *
     * Default is SECURE: verify the hub's presented certificate against the
     * configured CA bundle. When {@see RelayConfig::$relayTlsVerify} is off
     * (`PHLIX_RELAY_TLS_VERIFY=0`) the context becomes permissive
     * (`verify_peer=false` + `allow_self_signed=true`), mirroring the hub's own
     * relay listener — for a self-signed hub relay cert. Production should use a
     * CA-signed cert and leave verification on.
     *
     * @return array<string, mixed> A Workerman `['ssl' => [...]]` context.
     *
     * @throws RuntimeException On the verified arm when the configured CA
     *         bundle is not a readable file (audit §3.2 refusal — named in
     *         the relay ERROR log by the {@see self::connect()} catch, then
     *         the standard reconnect backoff; the dial is never attempted
     *         against material OpenSSL would choke on).
     *
     * @since 0.20.0
     */
    private function buildSslContext(): array
    {
        if (!$this->config->relayTlsVerify) {
            return [
                'ssl' => [
                    'verify_peer' => false,
                    'verify_peer_name' => false,
                    'allow_self_signed' => true,
                    'SNI_enabled' => true,
                    'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
                ],
            ];
        }

        if (!is_readable($this->config->relayTlsCafile)) {
            // Audit §3.2 (wildcard-rotation cure), dial-side mirror of the
            // hub federation law (unreadable anchor = refused LOUD, never a
            // silent fallback): without this, every wss:// dial fails inside
            // OpenSSL with a raw stream warning and the reconnect loop never
            // names the knob at fault. The bundle rotating out from under
            // the tunnel (dated copy removed, file moved) is exactly this
            // case.
            throw new RuntimeException(
                'Relay TLS verification is on but the CA bundle (' . $this->config->relayTlsCafile
                . ', PHLIX_RELAY_TLS_CAFILE / config/relay.php relay_tls_cafile'
                . ($this->config->relayTlsCafile === RelayConfig::DEFAULT_TLS_CAFILE ? ', the shipped default' : '')
                . ') is not a readable file. The dial is refused until it is — put CA/root'
                . ' certificates there (never the hub\'s leaf/fullchain: leaves rotate every'
                . ' ~60 days), install the distro ca-certificates bundle, or point the env at'
                . ' an existing readable bundle.'
            );
        }

        return [
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
                'cafile' => $this->config->relayTlsCafile,
                'SNI_enabled' => true,
                'crypto_method' => STREAM_CRYPTO_METHOD_TLSv1_2_CLIENT | STREAM_CRYPTO_METHOD_TLSv1_3_CLIENT,
            ],
        ];
    }

    /**
     * 38.1: warn (once per process) when the resolved relay URL is `wss://`
     * but relay TLS is not explicitly enabled.
     *
     * This is a proactive operator heads-up for a possible footgun: the hub
     * relay listener is plaintext by default (`HUB_RELAY_TLS=false`), so if the
     * hub relay port is plaintext a TLS ClientHello never gets a response — no
     * `onError`, no `onClose`, just an endless reconnect loop. After S38's
     * scheme-derivation fix the only way to reach `wss:// + relayTls=false` is
     * an explicit `PHLIX_RELAY_HUB_WS_URL=wss://…` override, and in that case
     * `resolveHubTransport()` keys off the scheme and genuinely uses TLS — so
     * the tunnel works fine when the hub relay port IS TLS.
     *
     * Because that override case is often healthy, this is LOG-ONLY: it does
     * NOT persist a `lastConnectError` down-reason to the state store. The
     * state store's `lastConnectError`/`lastConnectErrorAt` must reflect only
     * ACTUAL connect failures/disconnects, never a preemptive heuristic, so the
     * S40 Network Health panel is not misled into showing a "down reason" while
     * the tunnel is actually up.
     *
     * @param string $wsUrl Resolved hub relay WS URL.
     *
     * @return void
     *
     * @since 0.20.0
     */
    private function warnIfLikelyTlsMismatch(string $wsUrl): void
    {
        if (parse_url($wsUrl, PHP_URL_SCHEME) !== 'wss' || $this->config->relayTls) {
            return;
        }

        if (!$this->tlsMismatchWarned) {
            $this->logger->warning(
                'RelayConsumer: resolved a wss:// relay URL but relay TLS is not enabled '
                . '(PHLIX_RELAY_TLS is off). If the hub relay port is plaintext (the default, '
                . 'HUB_RELAY_TLS=false), the TLS handshake will hang and the tunnel will silently '
                . 'reconnect forever. Either set PHLIX_RELAY_TLS=1 here AND HUB_RELAY_TLS=true on '
                . 'the hub, or configure a ws:// relay URL.',
                ['url' => $wsUrl],
            );
            $this->tlsMismatchWarned = true;
        }
    }

    /**
     * Refuse (rather than merely warn about) a plaintext hub dial when the
     * operator mandates TLS (R17-01).
     *
     * `PHLIX_RELAY_REQUIRE_TLS=1` / config `require_tls` turns the advisory M5
     * warning into a hard gate: any resolved dial scheme other than wss:// is
     * rejected before a socket is ever opened, because the tunnel trust model
     * honors X-Phlix-Relay-User verbatim (path-positioned impersonation over
     * ws://). require_tls WINS over allow_plaintext_tunnel — an ACK silences
     * the warning, it cannot re-open a refused dial. Default is ON (secure-by-default);
     * PHLIX_RELAY_REQUIRE_TLS=0 opts out to the legacy warn-only behavior.
     *
     * @param string $wsUrl Resolved hub relay WS URL.
     *
     * @return bool True when the dial must be refused (caller logs reason and
     *              schedules a reconnect; this method only reports + logs).
     */
    private function refusePlaintextUnderRequireTls(string $wsUrl): bool
    {
        if (!$this->config->requireTls) {
            return false;
        }
        if (parse_url($wsUrl, PHP_URL_SCHEME) === 'wss') {
            return false;
        }

        $this->logger->error(
            'RelayConsumer: SECURITY — refusing PLAINTEXT hub dial because require_tls is '
            . 'enabled (PHLIX_RELAY_REQUIRE_TLS=1). The ws:// tunnel exposes every relayed '
            . 'request to path-positioned impersonation (X-Phlix-Relay-User is honored '
            . 'verbatim). Enable relay TLS (PHLIX_RELAY_TLS=1 here AND HUB_RELAY_TLS=true '
            . 'on the hub, or configure a wss:// hub_relay_ws_url) — or set '
            . 'PHLIX_RELAY_REQUIRE_TLS=0 to opt out to warn-only behavior.',
            ['url' => $wsUrl],
        );

        return true;
    }

    /**
     * Log a prominent WARNING (once per process) when the tunnel runs plaintext.
     *
     * M5 — the relay's app-layer trust model is "trust the tunnel": a relayed
     * HTTP_REQUEST's `X-Phlix-Relay-User` header is read verbatim from the
     * envelope and used as the request principal (see {@see buildRequest()}),
     * because the hub is assumed to have authenticated the end user BEFORE the
     * bytes entered this socket. Over `ws://` that assumption is only as strong
     * as the network: anyone positioned on the path (LAN neighbor, hostile Wi-Fi,
     * compromised switch) can inject an HTTP_REQUEST frame stamped with any hub
     * user's UUID and be served as that user — full impersonation of every
     * relayed request, including authenticated API calls.
     *
     * With require_tls opted out the risk is surfaced
     * loudly at connect time and silenced ONLY by explicit operator opt-in
     * (`PHLIX_RELAY_ALLOW_PLAINTEXT=1` / config `allow_plaintext_tunnel`), so
     * running it becomes an acknowledged decision rather than an accident.
     *
     * @param string $wsUrl Resolved hub relay WS URL.
     *
     * @return void
     *
     * @since 0.21.0
     */
    private function warnIfPlaintextTunnel(string $wsUrl): void
    {
        if (parse_url($wsUrl, PHP_URL_SCHEME) !== 'ws' || $this->config->allowPlaintextTunnel) {
            return;
        }

        if (!$this->plaintextWarned) {
            $this->logger->warning(
                'RelayConsumer: SECURITY — the hub relay tunnel is running PLAINTEXT ws://. '
                . 'The relay trust model is "trust the tunnel": X-Phlix-Relay-User on every relayed '
                . 'request is honored verbatim, so any attacker on the network path to the hub can '
                . 'inject requests stamped with an arbitrary hub user id and gain FULL IMPERSONATION '
                . 'of that account. Enable TLS (set PHLIX_RELAY_TLS=1 here AND HUB_RELAY_TLS=true on '
                . 'the hub), or — only if the tunnel genuinely never leaves a trusted network you '
                . 'control — acknowledge this risk by setting PHLIX_RELAY_ALLOW_PLAINTEXT=1.',
                ['url' => $wsUrl],
            );
            $this->plaintextWarned = true;
        }
    }

    /**
     * Send the JSON HELLO handshake as the first WS message.
     *
     * @param string $enrollmentJwt JWT from stored enrollment.
     *
     * @return void
     *
     * @since 0.5.0
     */
    private function sendHello(string $enrollmentJwt): void
    {
        if ($this->connection === null) {
            return;
        }

        $hello = $this->codec->encodeHello($enrollmentJwt, $this->serverId);
        $this->connection->send($hello);
    }

    /**
     * Handle an incoming message from the hub WS connection.
     *
     * Before the handshake completes the message is the JSON HELLO_ACK; after
     * that all messages are binary multiplexer frames.
     *
     * @param string $data Raw message bytes.
     *
     * @return void
     *
     * @since 0.5.0
     */
    private function onHubMessage(string $data): void
    {
        // M1: ANY inbound byte proves the tunnel is two-way alive — this is the
        // watchdog's liveness stamp, recorded before the state branches so even
        // the HELLO_ACK pass refreshes it.
        $this->lastTunnelInboundAt = hrtime(true) / 1_000_000_000.0;

        if ($this->state === self::STATE_HANDSHAKING) {
            $this->handleHelloAck($data);
            return;
        }

        if ($this->state !== self::STATE_ACTIVE) {
            return;
        }

        $this->recvBuffer .= $data;
        $this->drainFrames();
    }

    /**
     * Parse the JSON HELLO_ACK and transition to binary frame mode.
     *
     * @param string $data JSON text reply from the hub.
     *
     * @return void
     *
     * @since 0.5.0
     */
    private function handleHelloAck(string $data): void
    {
        try {
            /** @var array<string, mixed>|null $ack */
            $ack = json_decode($data, true, 4, JSON_THROW_ON_ERROR);
        } catch (Throwable $e) {
            $this->logger->error('RelayConsumer: malformed HELLO_ACK; closing', [
                'error' => $e->getMessage(),
            ]);
            $this->closeTunnel();
            return;
        }

        if (!is_array($ack) || ($ack['type'] ?? null) !== 'hello_ack') {
            $this->logger->error('RelayConsumer: unexpected HELLO_ACK payload; closing');
            $this->closeTunnel();
            return;
        }

        $this->cancelHelloAckDeadline();

        $this->state = self::STATE_ACTIVE;
        $this->reconnectAttempts = 0;
        $this->sessionStartTime = hrtime(true);
        $this->relaySessionId = is_string($ack['relay_session_id'] ?? null) ? $ack['relay_session_id'] : null;
        $this->sessionEndLogged = false;
        // The tunnel is up — clear any stale connect-failure reason (incl. the
        // TLS-mismatch advisory) so the admin health panel stops showing it.
        $this->lastConnectError = null;
        $this->lastConnectErrorAt = null;

        $this->logger->info('RelayConsumer: tunnel active', [
            'relay_session_id' => $this->relaySessionId,
            'tunnel_id' => is_string($ack['tunnel_id'] ?? null) ? $ack['tunnel_id'] : null,
        ]);

        $this->startHeartbeatTimer();
        $this->writeRelayState();
    }

    /**
     * Drain all complete binary frames from the receive buffer.
     *
     * Head-of-line protection (M1): {@see RelayMessageFramer::decode()} returns
     * null for BOTH a partial frame and a complete frame whose type byte this
     * build does not know (a newer hub). Treating every null as "wait" would
     * strand the unknown frame at the buffer head forever — every later frame
     * then fails to decode too, the buffer grows without bound, and the
     * count=1 relay worker is dead until restart. So on a null the buffer head
     * is offered to {@see RelayMessageFramer::unknownFrameLength()}: a complete
     * unknown-type frame is consumed and skipped (logged — replying with an
     * ERROR frame is useless against a peer speaking a newer protocol, whose
     * own semantics here are unknowable), while a truly partial head breaks
     * and waits for more bytes.
     *
     * @return void
     *
     * @since 0.5.0
     */
    private function drainFrames(): void
    {
        while (true) {
            $frame = $this->codec->decode($this->recvBuffer);
            if ($frame === null) {
                $skippedTypeByte = null;
                $unknownLen = $this->codec->unknownFrameLength($this->recvBuffer, $skippedTypeByte);
                if ($unknownLen === null) {
                    break; // Genuinely incomplete — wait for more bytes.
                }

                $this->recvBuffer = substr($this->recvBuffer, $unknownLen);
                $this->logger->warning('RelayConsumer: skipping unknown frame type (newer protocol?)', [
                    'type_byte' => is_int($skippedTypeByte) ? sprintf('0x%02X', $skippedTypeByte) : null,
                    'frame_len' => $unknownLen,
                ]);
                continue;
            }

            // The shared decode() is stateless and does not consume bytes, so
            // advance the buffer manually by the frame's wire length (7-byte
            // header + payload). If somehow there are not enough bytes, stop.
            $frameLen = 7 + strlen($frame->payload);
            if (strlen($this->recvBuffer) < $frameLen) {
                break;
            }
            $this->recvBuffer = substr($this->recvBuffer, $frameLen);

            $this->dispatchFrame($frame);
        }
    }

    /**
     * Dispatch a decoded binary frame from the hub.
     *
     * @param RelayFrame $frame Decoded frame.
     *
     * @return void
     *
     * @since 0.5.0
     */
    private function dispatchFrame(RelayFrame $frame): void
    {
        match ($frame->type) {
            RelayFrameType::CLIENT_CONNECT => $this->onClientConnect($frame),
            RelayFrameType::CLIENT_DISCONNECT => $this->onClientDisconnect($frame),
            RelayFrameType::DATA => $this->onData($frame),
            RelayFrameType::HTTP_REQUEST => $this->onHttpRequest($frame),
            RelayFrameType::HTTP_CANCEL => $this->onHttpCancel($frame),
            RelayFrameType::HEARTBEAT => $this->onHeartbeat(),
            RelayFrameType::DISCONNECTED => $this->onDisconnectedFrame($frame),
            RelayFrameType::ERROR => $this->onErrorFrame($frame),
            default => $this->logger->warning('RelayConsumer: unexpected frame type', [
                'type' => $frame->type->label(),
                'seq' => $frame->seq,
            ]),
        };
    }

    /**
     * Handle a CLIENT_CONNECT frame: open a local HTTP connection for the client.
     *
     * The frame's channel id ({@see RelayFrame::channelId()}) is the routing key
     * for this client's subsequent DATA frames; the JSON {client_id, session_id}
     * payload is observability only.
     *
     * Fan-out bound (review server__asphp, INFO-SERVER-02): every fresh
     * channel id opens one loopback connection and the COUNT of concurrent
     * channels carries no local numeric cap — by design, the sole producer
     * of these frames is the enrollment-JWT-authenticated hub on the
     * established tunnel (class-header steps 2-3). Bytes are bounded in
     * depth, not breadth: a channel's parked backlog fail-loud-closes it at
     * {@see MAX_PENDING_LOCAL_BYTES} and the tunnel egress queue
     * fail-loud-closes the tunnel at {@see MAX_TUNNEL_QUEUE_BYTES}. A hub
     * bug leaking channel ids would surface here first as fd growth; a
     * sanity cap (refuse-new + log) is available hardening, deliberately
     * not added by a documentation-only pass.
     *
     * @param RelayFrame $frame CLIENT_CONNECT frame; channel id in seq, payload {client_id, session_id}.
     *
     * @return void
     *
     * @since 0.5.0
     */
    private function onClientConnect(RelayFrame $frame): void
    {
        $channelId = $frame->channelId();
        $payload = $this->decodeJsonPayload($frame->payload);
        $clientId = is_string($payload['client_id'] ?? null) ? $payload['client_id'] : '';

        if ($channelId <= 0) {
            $this->logger->warning('RelayConsumer: CLIENT_CONNECT with invalid channel', [
                'channel_id' => $channelId,
                'client_id' => $clientId,
            ]);
            return;
        }

        if (isset($this->localConnections[$channelId])) {
            // Already connected — ignore duplicate.
            return;
        }

        $localUrl = $this->config->buildLocalHttpUrl();
        $local = $this->openLocalConnection($localUrl);

        $local->onMessage = function (ConnectionInterface $conn, string $data) use ($channelId): void {
            $this->onLocalData($channelId, $data);
        };

        $local->onClose = function (ConnectionInterface $conn) use ($channelId): void {
            $this->onLocalClose($channelId);
        };

        $errorContext = ['channel_id' => $channelId, 'client_id' => $clientId];
        $local->onError = function (ConnectionInterface $conn, int $code, string $msg) use ($errorContext): void {
            $this->logger->warning('RelayConsumer: local connection error', $errorContext + [
                'code' => $code,
                'message' => $msg,
            ]);
        };

        // M2: mirror this channel's write-side saturation so onData() can
        // queue-then-gate instead of offering bytes to a full (drop-on-full)
        // buffer.
        $this->armLocalFlowControl($local, $channelId);

        $this->localConnections[$channelId] = $local;
        // S40: activeSessions changed — persist it (coalesced) so the admin
        // panel and /api/v1/health/relay stop reporting 0 live sessions.
        $this->markRelayStateDirty();

        $local->connect();

        $this->logger->info('RelayConsumer: client connected', [
            'channel_id' => $channelId,
            'client_id' => $clientId,
            'local_url' => $localUrl,
        ]);
    }

    /**
     * Handle a CLIENT_DISCONNECT frame: close + forget the channel's local conn.
     *
     * @param RelayFrame $frame CLIENT_DISCONNECT frame; channel id in seq, payload {client_id}.
     *
     * @return void
     *
     * @since 0.5.0
     */
    private function onClientDisconnect(RelayFrame $frame): void
    {
        $channelId = $frame->channelId();
        $payload = $this->decodeJsonPayload($frame->payload);
        $clientId = is_string($payload['client_id'] ?? null) ? $payload['client_id'] : '';

        if ($channelId <= 0) {
            return;
        }

        $this->closeLocalConnection($channelId);

        $this->logger->info('RelayConsumer: client disconnected', [
            'channel_id' => $channelId,
            'client_id' => $clientId,
        ]);
    }

    /**
     * Handle a DATA frame from the hub: pipe raw bytes to the channel's local conn.
     *
     * The frame's channel id ({@see RelayFrame::channelId()}) selects exactly one
     * local connection. A DATA frame for an unknown/closed channel is dropped and
     * logged — this keeps concurrent clients isolated.
     *
     * @param RelayFrame $frame DATA frame; channel id in seq, payload raw client bytes.
     *
     * @return void
     *
     * @since 0.5.0
     */
    private function onData(RelayFrame $frame): void
    {
        $channelId = $frame->channelId();
        $local = $this->localConnections[$channelId] ?? null;
        if ($local === null) {
            $this->logger->warning('RelayConsumer: DATA for unknown/closed channel, dropping', [
                'channel_id' => $channelId,
                'payload_len' => strlen($frame->payload),
            ]);
            return;
        }

        if ($frame->payload === '') {
            return; // Empty pipe write — nothing to deliver or account for.
        }

        // S-devices-11 (devices-004): pipe-path firewall. The channel bytes used
        // to flow verbatim, which let a relay client reach RELAY_DENIED_PREFIXES
        // paths and carry x-forwarded-* trust headers into the loopback listener
        // (whose genuine 127.0.0.1 peer defeats TrustedProxyResolver's gate).
        // Every byte now passes the request-head screen: denied paths get a
        // synthetic 404 and the channel closes; request heads get the same
        // forwarded-trust + relay-marker strip the JSON-envelope path applies.
        // See {@see screenChannelPayload()} for the residual opaque arms.
        $forwarded = $this->screenChannelPayload($channelId, $frame->payload);
        if ($forwarded === null) {
            return; // Channel refused (denied path / oversized head) and closed.
        }
        if ($forwarded === '') {
            return; // Bytes parked in the head-scan buffer awaiting CRLFCRLF.
        }

        // M2: saturation is read from the channel's armed onBufferFull mirror
        // BEFORE offering bytes, never inferred from send()===false after
        // Workerman dropped the packet. A flagged-full (or already-backlogged)
        // channel queues its bytes and the tunnel recv gate stops the inflow;
        // the channel's drain handler flushes the backlog and reopens the gate.
        if (isset($this->localBufferFull[$channelId]) || isset($this->pendingLocalData[$channelId])) {
            $this->queueLocalData($channelId, $forwarded);
            return;
        }

        if ($local->send($forwarded, true) === false) {
            // With the saturation check above having routed every full case to
            // the queue, false here can only mean the local socket is dying —
            // the channel's own close path cleans it up.
            $this->logger->warning('RelayConsumer: local send failed (connection closing), dropping', [
                'channel_id' => $channelId,
                'payload_len' => strlen($forwarded),
            ]);
        }
    }

    /**
     * Screen one hub->local DATA payload through the channel's HTTP request-head
     * state machine (S-devices-11, devices-004).
     *
     * The firewall inspects request heads; Content-Length bodies are counted down
     * and chunked bodies are FRAME-TRACKED (modes 'chunk-size'/'chunk-data'/
     * 'chunk-trailer', {@see self::screenChunkedPayload()}) with the head scan
     * re-arming after the terminating 0-chunk. Exactly two shapes degrade to
     * verbatim passthrough ('opaque' mode): CONNECT tunnels, and bytes that can
     * never grow into an HTTP request head. `Upgrade:` heads do NOT opt out
     * (S-devices-11 r2: no hub producer terminates a WebSocket handshake inside
     * the pipe bytes — phlix-hub ClientConnection forwards only tunnel TYPE_DATA
     * payloads as channel bytes). The bytes held for a still-incomplete head are
     * bounded by {@see MAX_RELAY_HEAD_SCAN_BYTES}; exceeding it closes the
     * channel fail-loud instead of growing the scan buffer.
     *
     * @param int    $channelId Owning channel id.
     * @param string $bytes     Raw client bytes (non-empty).
     *
     * @return string|null Bytes safe to forward to the local connection ('' when
     *                     everything is still parked in the scan buffer), or null
     *                     when the channel was refused and closed.
     */
    private function screenChannelPayload(int $channelId, string $bytes): ?string
    {
        $screen = $this->channelScreen[$channelId] ?? ['mode' => 'scan', 'buffer' => '', 'remaining_body' => 0];

        if ($screen['mode'] === 'opaque') {
            return $bytes;
        }

        if (str_starts_with($screen['mode'], 'chunk')) {
            // HTTP chunked-body framing is frame-tracked, never opted out (r2).
            return $this->screenChunkedPayload($channelId, $bytes);
        }

        if ($screen['mode'] === 'body') {
            $screen['remaining_body'] -= strlen($bytes);
            if ($screen['remaining_body'] > 0) {
                $this->channelScreen[$channelId] = $screen;

                return $bytes;
            }
            if ($screen['remaining_body'] === 0) {
                $this->channelScreen[$channelId] = ['mode' => 'scan', 'buffer' => '', 'remaining_body' => 0];

                return $bytes;
            }
            // Body ended mid-payload: the tail is the next request's bytes and must
            // re-enter the scan (keep-alive framing), never pass through unscanned.
            $split = strlen($bytes) + $screen['remaining_body'];
            $this->channelScreen[$channelId] = ['mode' => 'scan', 'buffer' => '', 'remaining_body' => 0];

            return substr($bytes, 0, $split) . $this->screenChannelPayload($channelId, substr($bytes, $split));
        }

        // mode 'scan'
        $screen['buffer'] .= $bytes;
        $forward = '';

        while (true) {
            $end = strpos($screen['buffer'], "\r\n\r\n");
            if ($end === false) {
                if (strlen($screen['buffer']) > self::MAX_RELAY_HEAD_SCAN_BYTES) {
                    $this->logger->warning('RelayConsumer: channel request head exceeds scan bound — closing channel', [
                        'channel_id' => $channelId,
                        'buffered_bytes' => strlen($screen['buffer']),
                        'bound_bytes' => self::MAX_RELAY_HEAD_SCAN_BYTES,
                    ]);
                    unset($this->channelScreen[$channelId]);
                    $this->closeLocalConnection($channelId);

                    return null;
                }
                if (self::isPlausibleRelayHeadPrefix($screen['buffer']) !== true) {
                    // These bytes can no longer grow into an HTTP request head — the
                    // stream is not head-parseable from here (binary preface, lowercase
                    // method, bare-LF line endings, …). Forward everything buffered and
                    // stop inspecting this channel: exactly the pre-firewall verbatim
                    // pipe, never withheld mid-stream.
                    $this->channelScreen[$channelId] = ['mode' => 'opaque', 'buffer' => '', 'remaining_body' => 0];

                    return $forward . $screen['buffer'];
                }
                // Still a plausible head prefix: park (frame-boundary-safe — a head
                // split across DATA frames must not smuggle past the deny/strip test).
                $this->channelScreen[$channelId] = $screen;

                return $forward;
            }

            $head = substr($screen['buffer'], 0, $end + 4);
            $rest = substr($screen['buffer'], $end + 4);

            // The request line is the head's FIRST line; anchoring the method-line
            // test against the whole multi-line head would make every genuine head
            // fail the end-anchor and wrongly degrade to opaque.
            $requestLineEnd = strpos($head, "\r\n");
            $requestLineText = $requestLineEnd === false ? $head : substr($head, 0, $requestLineEnd);

            $requestLinePattern = '#^([A-Z]+)[ \t]+(\S+)(?:[ \t]+HTTP/\d(?:\.\d)?)?[ \t]*$#';
            if (preg_match($requestLinePattern, $requestLineText, $requestLine) !== 1) {
                // Not a recognizable request head — forward what we have and stop
                // inspecting this channel (the old verbatim behaviour for this
                // byte stream, made explicit).
                $this->channelScreen[$channelId] = ['mode' => 'opaque', 'buffer' => '', 'remaining_body' => 0];

                return $forward . $head . $rest;
            }

            $method = $requestLine[1];
            $path = explode('?', $requestLine[2], 2)[0];

            if (RelayRequestDispatcher::isRelayDenied($path)) {
                $this->refuseRelayChannelPath($channelId, $path);
                // The channel is closed and the refusal already wrote its 404 to the
                // hub; anything PERMITTED earlier in this very payload is not part of
                // the refusal and rides out (send on the closed conn is a no-op).
                return $forward === '' ? null : $forward;
            }

            $sanitized = $this->sanitizeRequestHeadForPipe($head);
            $forward .= $sanitized;
            $screen['buffer'] = $rest;

            if ($this->headIsChunkedTransfer($sanitized)) {
                // Chunked body: track the framing to the terminating 0-chunk, then
                // re-arm the head scan (r2 MAJOR-1 — this used to be an opt-out).
                $this->channelScreen[$channelId] = ['mode' => 'chunk-size', 'buffer' => $rest, 'remaining_body' => 0];

                return $forward;
            }

            if ($method === 'CONNECT') {
                // The one verbatim opt-out besides bytes that can never form a
                // request line: CONNECT retunes the channel into a raw TCP tunnel
                // where no further HTTP head exists to screen. (S-devices-11 r2:
                // the Upgrade/chunked opt-outs came out — chunked bodies are now
                // frame-tracked, and no hub producer ends a WebSocket handshake
                // inside pipe bytes: phlix-hub src/Relay/ClientConnection.php
                // forwards only tunnel TYPE_DATA payloads as channel bytes.)
                $this->channelScreen[$channelId] = ['mode' => 'opaque', 'buffer' => '', 'remaining_body' => 0];

                return $forward . $rest;
            }

            $contentLength = $this->requestHeadContentLength($sanitized);
            if ($contentLength > 0) {
                if ($contentLength > strlen($rest)) {
                    $this->channelScreen[$channelId] = [
                        'mode' => 'body',
                        'buffer' => '',
                        'remaining_body' => $contentLength - strlen($rest),
                    ];

                    return $forward . $rest;
                }
                // Whole body already rode this head's payload: forward it verbatim and
                // re-arm the scan loop on whatever follows it (keep-alive after POST).
                $forward .= substr($rest, 0, $contentLength);
                $screen['buffer'] = substr($rest, $contentLength);
                continue;
            }
            // No body (GET/HEAD/DELETE/…) — a keep-alive follow-up request head
            // may already sit in $rest; the loop re-arms and scans it.
        }
    }

    /**
     * Whether a still-headless scan buffer could yet grow into an HTTP request
     * head: an (optional) uppercase method token, optional space-separated
     * target/version fragments, then any number of completed CRLF header lines
     * and a trailing partial line (optionally a split CRLF). Anything else —
     * lowercase leading bytes, embedded control characters other than CR/LF,
     * bare-LF line endings, binary prefaces — is refuted: the firewall stops
     * pretending the stream is head-parseable and passes bytes verbatim,
     * preserving the raw-pipe contract for non-HTTP and oversized-frame traffic
     * (S-devices-11; see the class header's two-transport note).
     */
    private static function isPlausibleRelayHeadPrefix(string $buffer): bool
    {
        return preg_match('#\A[A-Z]*(?:[ \t][^ \t\r\n]*)*(?:\r\n[ -~]*)*(?:\r)?\z#', $buffer) === 1;
    }

    /**
     * Close the pipe firewall verdict onto a denied channel: answer the raw-HTTP
     * client with a 404 on the tunnel (same body as the dispatcher's envelope-path
     * denial), then tear the channel down. Nothing reaches the local listener.
     */
    private function refuseRelayChannelPath(int $channelId, string $path): void
    {
        $this->logger->warning('RelayConsumer: relay pipe request denied by relay policy — 404 + close', [
            'channel_id' => $channelId,
            'path' => $path,
        ]);
        $this->sendTunnelFrame(RelayFrameType::DATA, $channelId, self::RELAY_CHANNEL_DENIED_RESPONSE);
        $this->closeLocalConnection($channelId);
    }

    /**
     * Strip the trust headers from a raw HTTP/1.x request head destined for the
     * loopback listener: the same x-forwarded-* family + x-real-ip + relay
     * marker the JSON-envelope path drops in {@see buildRequest()} (mirrored
     * predicates; the pipe path has no DTO to drop them in). Returns the head
     * byte-identical when nothing matched, so verbatim passthrough stays exact.
     */
    private static function sanitizeRequestHeadForPipe(string $head): string
    {
        if (strpbrk(strtolower($head), ':') === false) {
            return $head;
        }

        $lines = explode("\r\n", $head);
        $out = [];
        $dropping = false;

        foreach ($lines as $index => $line) {
            if ($index === 0) {
                $out[] = $line; // request line
                continue;
            }
            if ($line === '') {
                $out[] = $line; // terminator (the trailing empty element of the CRLFCRLF)
                $dropping = false;
                continue;
            }
            if ($line[0] === ' ' || $line[0] === "\t") {
                if ($dropping) {
                    continue; // obs-fold continuation of a dropped header
                }
                $out[] = $line;
                continue;
            }

            $name = trim(substr($line, 0, (int) strpos($line, ':')));
            if (self::isForwardedTrustHeader($name) || self::isRelayTrustMarker($name)) {
                $dropping = true;
                continue;
            }
            $dropping = false;
            $out[] = $line;
        }

        $rebuilt = implode("\r\n", $out);

        return $rebuilt === $head ? $head : $rebuilt;
    }

    /**
     * Whether a sanitized head uses HTTP chunked transfer-encoding.
     *
     * (S-devices-11 r2, reviewer MAJOR-1: this used to force opaque mode, which
     * let any client that prepends a single chunked request switch the whole
     * channel to unscanned passthrough. Chunked bodies are now frame-tracked by
     * {@see self::screenChunkedPayload()} and the head scan re-arms after the
     * terminating 0-chunk instead.)
     */
    private function headIsChunkedTransfer(string $head): bool
    {
        foreach (explode("\r\n", $head) as $line) {
            $colon = strpos($line, ':');
            if ($colon === false) {
                continue;
            }
            if (strtolower(trim(substr($line, 0, $colon))) !== 'transfer-encoding') {
                continue;
            }
            if (stripos(trim(substr($line, $colon + 1)), 'chunked') !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Parse one HTTP/1.1 chunk size line: hex digits with optional `;ext`
     * parameters. Null means the line can never be a valid chunk header —
     * unparsable framing closes the channel rather than guessing at boundaries.
     */
    private function parseRelayChunkSize(string $line): ?int
    {
        $size = trim(explode(';', $line, 2)[0]);
        if ($size === '' || strlen($size) > 15 || ctype_xdigit($size) === false) {
            return null;
        }

        return (int) hexdec($size);
    }

    /**
     * Advance the tracked chunked-body framing state machine for one channel
     * (mode 'chunk-size' ↔ 'chunk-data' per chunk, then 'chunk-trailer' once the
     * 0-size chunk arrives, ending at its terminating empty line). Body bytes are
     * re-emitted byte-identically; the head scan re-arms on whatever follows the
     * last CRLF (keep-alive after a chunked POST) by recursing into
     * {@see self::screenChannelPayload()}. Unparsable or overlong framing closes
     * the channel fail-loud.
     */
    private function screenChunkedPayload(int $channelId, string $bytes): ?string
    {
        $screen = $this->channelScreen[$channelId];
        $screen['buffer'] .= $bytes;
        $forward = '';

        while (true) {
            if ($screen['mode'] === 'chunk-size') {
                $lineEnd = strpos($screen['buffer'], "\r\n");
                if ($lineEnd === false) {
                    if (strlen($screen['buffer']) > self::MAX_RELAY_CHUNK_LINE_BYTES) {
                        return $this->refuseChunkedFraming($channelId);
                    }

                    break; // park; wait for the rest of the size line
                }

                $line = substr($screen['buffer'], 0, $lineEnd);
                $screen['buffer'] = substr($screen['buffer'], $lineEnd + 2);
                $size = $this->parseRelayChunkSize($line);
                if ($size === null) {
                    return $this->refuseChunkedFraming($channelId);
                }

                $forward .= $line . "\r\n";
                if ($size > 0) {
                    $screen['mode'] = 'chunk-data';
                    $screen['remaining_body'] = $size;
                    continue;
                }

                $screen['mode'] = 'chunk-trailer';
                continue;
            }

            if ($screen['mode'] === 'chunk-data') {
                $available = strlen($screen['buffer']);
                if ($available === 0) {
                    break; // park; body bytes are flow-controlled by the backlog caps
                }

                $take = min($screen['remaining_body'], $available);
                $forward .= substr($screen['buffer'], 0, $take);
                $screen['buffer'] = substr($screen['buffer'], $take);
                $screen['remaining_body'] -= $take;
                if ($screen['remaining_body'] > 0) {
                    break; // park mid-chunk
                }

                if (!str_starts_with($screen['buffer'], "\r\n")) {
                    if (strlen($screen['buffer']) < 2) {
                        break; // park until the chunk-terminator CRLF decides
                    }

                    return $this->refuseChunkedFraming($channelId);
                }

                $forward .= "\r\n";
                $screen['buffer'] = substr($screen['buffer'], 2);
                $screen['mode'] = 'chunk-size';
                continue;
            }

            // 'chunk-trailer': CRLF-terminated trailer lines until the empty one.
            $lineEnd = strpos($screen['buffer'], "\r\n");
            if ($lineEnd === false) {
                if (strlen($screen['buffer']) > self::MAX_RELAY_CHUNK_LINE_BYTES) {
                    return $this->refuseChunkedFraming($channelId);
                }

                break; // park
            }

            $line = substr($screen['buffer'], 0, $lineEnd);
            $screen['buffer'] = substr($screen['buffer'], $lineEnd + 2);
            $forward .= $line . "\r\n";
            if ($line !== '') {
                continue;
            }

            $this->channelScreen[$channelId] = ['mode' => 'scan', 'buffer' => $screen['buffer'], 'remaining_body' => 0];
            $tail = $this->screenChannelPayload($channelId, '');

            return $tail === null ? null : $forward . $tail;
        }

        $this->channelScreen[$channelId] = $screen;

        return $forward;
    }

    /**
     * Close a channel whose chunked framing cannot be parsed (overlong size or
     * trailer line, non-hex size, missing chunk-terminator CRLF). The refusal
     * makes no promise about bytes that never formed a parsable chunk boundary;
     * the channel simply stops being served.
     */
    private function refuseChunkedFraming(int $channelId): null
    {
        $this->logger->warning('RelayConsumer: chunked relay pipe framing is unparsable — closing channel', [
            'channel_id' => $channelId,
        ]);
        unset($this->channelScreen[$channelId]);
        $this->closeLocalConnection($channelId);

        return null;
    }

    /**
     * The head's Content-Length when it is a plain non-negative integer; any
     * other shape (missing, garbage, huge, multi-valued) reads as 0 — that is,
     * "assume no body", matching how the listener's own parser treats an absent
     * or invalid length for keep-alive framing.
     */
    private function requestHeadContentLength(string $head): int
    {
        foreach (explode("\r\n", $head) as $line) {
            $colon = strpos($line, ':');
            if ($colon === false) {
                continue;
            }
            if (strtolower(trim(substr($line, 0, $colon))) !== 'content-length') {
                continue;
            }
            $value = trim(substr($line, $colon + 1));
            if (preg_match('/^\d+$/', $value) !== 1) {
                return 0;
            }
            $length = (int) $value;

            return $length > 0 && $length < PHP_INT_MAX ? $length : 0;
        }

        return 0;
    }

    /**
     * Park hub->local bytes for a saturated channel and close the recv gate.
     *
     * @param int    $channelId Owning channel id.
     * @param string $payload   Raw client bytes (non-empty).
     *
     * @return void
     *
     * @since 0.21.0
     */
    private function queueLocalData(int $channelId, string $payload): void
    {
        $this->pendingLocalData[$channelId] = ($this->pendingLocalData[$channelId] ?? '') . $payload;
        $this->pendingLocalBytes += strlen($payload);

        $channelBytes = strlen($this->pendingLocalData[$channelId]);
        if (
            $this->pendingLocalBytes > self::MAX_PENDING_LOCAL_BYTES
            || $channelBytes > self::MAX_PENDING_LOCAL_BYTES_PER_CHANNEL
        ) {
            // S-devices-11 (devices-033): close the channel holding the TRUE
            // maximum backlog, not whichever channel happened to write the byte
            // that tripped the cap — one client's stalled socket must not cost
            // another client its connection. Ties resolve to the writer.
            $holder = $channelId;
            $holderBytes = $channelBytes;
            foreach ($this->pendingLocalData as $pendingChannel => $data) {
                $length = strlen($data);
                if ($length > $holderBytes) {
                    $holder = $pendingChannel;
                    $holderBytes = $length;
                }
            }

            $this->logger->error('RelayConsumer: local backlog cap exceeded — closing max-backlog holder', [
                'writing_channel_id' => $channelId,
                'closed_channel_id' => $holder,
                'holder_bytes' => $holderBytes,
                'pending_bytes' => $this->pendingLocalBytes,
                'global_cap_bytes' => self::MAX_PENDING_LOCAL_BYTES,
                'channel_cap_bytes' => self::MAX_PENDING_LOCAL_BYTES_PER_CHANNEL,
            ]);
            // closeLocalConnection() tears the backlog down with the channel
            // (recv gate recomputed there) — losing one stalled client beats
            // growing an unbounded resident worker.
            $this->closeLocalConnection($holder);
            return;
        }

        $this->recomputeTunnelRecvGate();
    }

    /**
     * Handle an HTTP_REQUEST frame: dispatch it through the local app router
     * and stream the response back as HTTP_RESPONSE frames on the same id.
     *
     * The frame's `seq` field carries the hub-allocated per-request id; every
     * HTTP_RESPONSE frame for this request echoes it so the hub correlates the
     * HEAD/BODY/END chunks back to the originating browser request.
     *
     * Trust model: the request arrived over the authenticated tunnel from the
     * hub, which has already validated the end user and verified they own this
     * server. The synthetic request is therefore run as the forwarded hub user
     * (`X-Phlix-Relay-User`) so the server's auth gates pass; binary media
     * streaming + signed URLs remain out of scope for this phase.
     *
     * @param RelayFrame $frame HTTP_REQUEST frame; request id in seq, payload = RelayHttpRequest JSON.
     *
     * @return void
     *
      * @since 0.10.0
      */
    private function onHttpRequest(RelayFrame $frame): void
    {
        $requestId = $frame->channelId();

        if ($this->httpDispatcher === null) {
            // Drop any partial assembly for this id; we cannot service it.
            $this->discardRequestAccumulator($requestId);
            $this->logger->warning('RelayConsumer: HTTP_REQUEST received but no dispatcher configured', [
                'request_id' => $requestId,
            ]);
            $this->sendHttpError($requestId, 503, 'relay proxy not available on this server');
            return;
        }

        $payload = $frame->payload;

        // Chunked request framing (HB-2.1): a payload whose first byte is a
        // RelayHttpRequestCodec tag (HEAD 0x01 / BODY 0x02 / END 0x03) is one
        // chunk of a multi-frame request sharing this request id. The legacy
        // single-frame JSON envelope always begins with '{' (0x7B), which never
        // collides with the tag bytes, so the first byte unambiguously selects
        // the path. An empty payload falls through to the legacy branch, which
        // rejects it as malformed exactly as before (back-compat preserved).
        if ($payload !== '' && $this->isChunkedRequestFrame($payload)) {
            $this->onHttpRequestChunk($requestId, $payload);
            return;
        }

        // Legacy single-frame path (small/empty body) — behaviour unchanged.
        try {
            $envelope = RelayHttpRequest::fromJson($payload);
        } catch (Throwable $e) {
            $this->logger->warning('RelayConsumer: malformed HTTP_REQUEST envelope', [
                'request_id' => $requestId,
                'error' => $e->getMessage(),
            ]);
            $this->sendHttpError($requestId, 400, 'malformed relay request');
            return;
        }

        $this->dispatchEnvelope($requestId, $envelope);
    }

    /**
     * Whether an HTTP_REQUEST frame payload is a chunked-request tag-byte frame
     * ({@see RelayHttpRequestCodec} HEAD/BODY/END) rather than a legacy
     * single-frame {@see RelayHttpRequest} JSON envelope.
     *
     * The caller guarantees `$payload !== ''`.
     *
     * @param string $payload Non-empty HTTP_REQUEST frame payload.
     *
     * @return bool True when the first byte is a codec tag byte.
     *
     * @since 0.19.0
     */
    private function isChunkedRequestFrame(string $payload): bool
    {
        $tag = ord($payload[0]);

        return $tag === RelayHttpRequestCodec::TAG_HEAD
            || $tag === RelayHttpRequestCodec::TAG_BODY
            || $tag === RelayHttpRequestCodec::TAG_END;
    }

    /**
     * Accumulate one chunk of a multi-frame relayed request and, on END,
     * reassemble + dispatch the full {@see RelayHttpRequest} (HB-2.1).
     *
     * Mirrors the hub's response-side reassembly: a per-request-id accumulator
     * carries the HEAD (method/path/headers) and the concatenated raw BODY
     * bytes; END finalizes it. The accumulated body is capped
     * ({@see self::MAX_REASSEMBLED_REQUEST_BODY}) and the accumulator is dropped
     * on overflow, duplicate HEAD, or END/BODY-without-HEAD so the resident
     * worker cannot be driven to grow memory without bound.
     *
     * @param int    $requestId Hub-allocated request id (shared by all chunks).
     * @param string $payload   Non-empty tag-byte chunk payload.
     *
     * @return void
     *
     * @since 0.19.0
     */
    private function onHttpRequestChunk(int $requestId, string $payload): void
    {
        // S-devices-11 (devices-032): a stalled chunked upload that never sends
        // END used to pin its accumulator until an explicit cancel or tunnel
        // teardown. Age-sweep on every chunk arrival so abandoned assemblies are
        // reclaimed while the worker is alive, not just when it next dies.
        $this->sweepIdleRequestAccumulators();

        try {
            $chunk = RelayHttpRequestCodec::decode($payload);
        } catch (Throwable $e) {
            $this->logger->warning('RelayConsumer: malformed HTTP_REQUEST chunk', [
                'request_id' => $requestId,
                'error' => $e->getMessage(),
            ]);
            $this->discardRequestAccumulator($requestId);
            $this->sendHttpError($requestId, 400, 'malformed relay request chunk');
            return;
        }

        switch ($chunk->kind) {
            case RelayHttpRequestChunk::KIND_HEAD:
                if (isset($this->requestAccumulators[$requestId])) {
                    $this->logger->warning('RelayConsumer: duplicate HTTP_REQUEST HEAD chunk', [
                        'request_id' => $requestId,
                    ]);
                    $this->discardRequestAccumulator($requestId);
                    $this->sendHttpError($requestId, 400, 'duplicate relay request head');
                    return;
                }

                if (count($this->requestAccumulators) >= self::MAX_CONCURRENT_REQUEST_ASSEMBLIES) {
                    $this->logger->warning('RelayConsumer: too many concurrent chunked requests', [
                        'request_id' => $requestId,
                        'in_flight' => count($this->requestAccumulators),
                    ]);
                    $this->sendHttpError($requestId, 503, 'too many concurrent relay requests');
                    return;
                }

                // $chunk->head is guaranteed non-null for a HEAD chunk (codec contract).
                /** @var RelayHttpRequestHead $head */
                $head = $chunk->head;
                $this->requestAccumulators[$requestId] = [
                    'head' => $head,
                    'body' => '',
                    'size' => 0,
                    'last_seen_ns' => hrtime(true),
                ];
                return;

            case RelayHttpRequestChunk::KIND_BODY:
                if (!isset($this->requestAccumulators[$requestId])) {
                    $this->logger->warning('RelayConsumer: HTTP_REQUEST BODY chunk before HEAD', [
                        'request_id' => $requestId,
                    ]);
                    $this->sendHttpError($requestId, 400, 'relay request body before head');
                    return;
                }

                $newSize = $this->requestAccumulators[$requestId]['size'] + strlen($chunk->body);
                if ($newSize > self::MAX_REASSEMBLED_REQUEST_BODY) {
                    $this->logger->warning('RelayConsumer: reassembled request body exceeds cap', [
                        'request_id' => $requestId,
                        'size' => $newSize,
                        'cap' => self::MAX_REASSEMBLED_REQUEST_BODY,
                    ]);
                    $this->discardRequestAccumulator($requestId);
                    $this->sendHttpError($requestId, 413, 'relay request body too large');
                    return;
                }

                $this->requestAccumulators[$requestId]['body'] .= $chunk->body;
                $this->requestAccumulators[$requestId]['size'] = $newSize;
                $this->requestAccumulators[$requestId]['last_seen_ns'] = hrtime(true);
                return;

            case RelayHttpRequestChunk::KIND_END:
                if (!isset($this->requestAccumulators[$requestId])) {
                    $this->logger->warning('RelayConsumer: HTTP_REQUEST END chunk before HEAD', [
                        'request_id' => $requestId,
                    ]);
                    $this->sendHttpError($requestId, 400, 'relay request end before head');
                    return;
                }

                $acc = $this->requestAccumulators[$requestId];
                // Finalize: remove the accumulator before dispatch so a slow
                // dispatch cannot pin it and a late duplicate END is a no-op.
                unset($this->requestAccumulators[$requestId]);

                try {
                    $head = $acc['head'];
                    $envelope = new RelayHttpRequest(
                        $head->method,
                        $head->path,
                        $head->query,
                        $head->headers,
                        $acc['body'],
                    );
                    // Inherit the same method/path safety gate fromJson applies.
                    $envelope->assertSafe();
                } catch (Throwable $e) {
                    $this->logger->warning('RelayConsumer: invalid reassembled relay request', [
                        'request_id' => $requestId,
                        'error' => $e->getMessage(),
                    ]);
                    $this->sendHttpError($requestId, 400, 'malformed relay request');
                    return;
                }

                $this->dispatchEnvelope($requestId, $envelope);
                return;
        }
    }

    /**
     * Discard any in-flight chunked-request assembly for a request id.
     *
     * @param int $requestId Relay request id.
     *
     * @return void
     *
     * @since 0.19.0
     */
    private function discardRequestAccumulator(int $requestId): void
    {
        unset($this->requestAccumulators[$requestId]);
    }

    /**
     * Reclaim chunked-request assemblies idle longer than
     * {@see REQUEST_ACCUMULATOR_IDLE_SECONDS} (S-devices-11, devices-032).
     *
     * Runs at chunk arrival (and on every HEARTBEAT, so a quiet worker still
     * sweeps): a HEAD without a following END — an abandoned or broken upload —
     * previously held its head + partial body bytes for the worker's lifetime.
     * The map is capped at {@see MAX_CONCURRENT_REQUEST_ASSEMBLIES}, so the scan
     * is trivially bounded. Each swept id gets a 408 so a browser still holding
     * the request learns the assembly died; late chunks for a swept id hit the
     * existing BODY/END-before-HEAD 400 arms, which are now the honest verdict.
     */
    private function sweepIdleRequestAccumulators(): void
    {
        if ($this->requestAccumulators === []) {
            return;
        }

        $ageLimitNs = self::REQUEST_ACCUMULATOR_IDLE_SECONDS * 1_000_000_000;
        $nowNs = hrtime(true);

        foreach ($this->requestAccumulators as $requestId => $accumulator) {
            if (($nowNs - $accumulator['last_seen_ns']) <= $ageLimitNs) {
                continue;
            }

            $this->logger->warning('RelayConsumer: discarding idle chunked-request accumulator', [
                'request_id' => $requestId,
                'idle_seconds' => (int) round(($nowNs - $accumulator['last_seen_ns']) / 1_000_000_000),
                'accumulated_bytes' => $accumulator['size'],
            ]);
            $this->discardRequestAccumulator($requestId);
            $this->sendHttpError((int) $requestId, 408, 'relay request assembly idle');
        }
    }

    /**
     * Dispatch a fully-decoded request envelope through the local app and send
     * the response back over the tunnel.
     *
     * Shared tail of both the legacy single-frame path and the chunked
     * reassembly path.
     *
     * @param int             $requestId Relay request id.
     * @param RelayHttpRequest $envelope  Decoded request envelope.
     *
     * @return void
     *
     * @since 0.19.0
     */
    private function dispatchEnvelope(int $requestId, RelayHttpRequest $envelope): void
    {
        $response = $this->dispatchWithDeadline($requestId, $envelope);

        if ($response === null) {
            // Deadline expired — error was already sent by dispatchWithDeadline.
            return;
        }

        $this->sendHttpResponse($requestId, $response);

        $fileLen = $response->filePath !== null
            ? $this->computeBodyLength($response)
            : strlen($response->body);

        $this->logger->info('RelayConsumer: served proxied HTTP request', [
            'request_id' => $requestId,
            'method' => $envelope->method,
            'path' => $envelope->path,
            'status' => $response->statusCode,
            'body_len' => $fileLen,
        ]);
    }

    /**
     * Dispatch a relayed HTTP request with a per-request deadline.
     *
     * Enforced (inside a Swoole coroutine...) via
     * {@see dispatchWithDeadlineInner()}: the dispatcher runs in a child
     * coroutine raced against `Channel::pop($deadline)` in this one, so an
     * expired deadline genuinely answers 504 and returns null instead of the
     * pre-M3 sentinel that could never fire before the synchronous dispatcher
     * returned.
     *
     * Falls back to synchronous dispatch when Swoole coroutines are unavailable
     * (e.g. in PHPUnit CLI without the swoole extension), though in that case
     * no deadline enforcement occurs.
     *
     * @param int             $requestId Hub-allocated request id (for error logging).
     * @param RelayHttpRequest $envelope  Decoded request envelope.
     *
     * @return ServerResponse|null The response on success, or null on timeout.
     *
     * @since 0.10.0
     */
    private function dispatchWithDeadline(int $requestId, RelayHttpRequest $envelope): ?ServerResponse
    {
        // SV-4.2 / X1: publish the hub channel/request id as the relay cancel
        // group for the duration of this dispatch, so any on-demand segment
        // encode launched by the dispatcher (in THIS process) is registered under
        // it — letting onHttpCancel($requestId) kill the encode by channel id.
        // Cleared in a finally so it never leaks into the next request handled on
        // the same coroutine.
        RequestContext::setRelayCancelGroup((string) $requestId);
        try {
            return $this->dispatchWithDeadlineInner($requestId, $envelope);
        } finally {
            RequestContext::clearRelayCancelGroup();
        }
    }

    /**
     * The deadline-enforcing dispatch body (SV-4.2 extracted the relay-cancel-group
     * bracketing into {@see dispatchWithDeadline()}).
     *
     * @param int              $requestId Hub-allocated request id (for error logging).
     * @param RelayHttpRequest $envelope  Decoded request envelope.
     *
     * @return ServerResponse|null The response on success, or null on timeout.
     */
    private function dispatchWithDeadlineInner(int $requestId, RelayHttpRequest $envelope): ?ServerResponse
    {
        $deadline = $this->dispatchDeadlineSeconds;
        $request = $this->buildRequest($envelope);

        // M3 real-enforcement arm: when running inside a Swoole coroutine, RACE
        // the dispatcher against the deadline instead of the previous
        // same-coroutine Timer sentinel (structurally unreachable: the
        // synchronous dispatcher call blocks this coroutine, so the timer's
        // sentinel was either overwritten by the late result or never reached
        // its 504 branch at all). The dispatcher runs in a CHILD coroutine whose
        // outcome lands on a buffered-1 Channel; the parent pops with the
        // deadline as timeout. pop() yields to the scheduler, so a cooperative
        // dispatcher that overruns gets answered 504 WHILE the child keeps (or
        // eventually finishes) its work.
        //
        // The race is COOPERATIVE by nature: a dispatcher that never yields to
        // the scheduler (a pure blocking C call) stalls the whole worker and no
        // in-process timer could preempt it either — those calls are governed by
        // the register in docs/dev/BLOCKING_IO_EXCEPTIONS.md, not by this race.
        //
        // On timeout the child is ORPHANED by design: the Channel has capacity 1
        // so its eventual push never blocks and the coroutine exits cleanly; the
        // late result is simply discarded (the hub already got its 504).
        //
        // E-18: the gate is the shared WorkerContext predicate, not a local copy.
        if (WorkerContext::inCoroutine()) {
            // $this->httpDispatcher is guaranteed non-null here because
            // onHttpRequest returns early when it is null.
            /** @var callable(ServerRequest): ServerResponse $dispatcher */
            $dispatcher = $this->httpDispatcher;
            $result = new \Swoole\Coroutine\Channel(1);

            $cid = \Swoole\Coroutine::create(static function () use ($dispatcher, $request, $result, $requestId): void {
                try {
                    // Publish the cancel group INSIDE the child: the dispatcher
                    // — and any segment encode it launches — executes on THIS
                    // coroutine's context, so the parent's bracketing in
                    // dispatchWithDeadline() is not what TranscodeManager reads
                    // here (and Swoole child-context inheritance is not relied
                    // upon; this makes the publish explicit either way).
                    RequestContext::setRelayCancelGroup((string) $requestId);
                    $result->push(['dispatched', $dispatcher($request)]);
                } catch (Throwable $e) {
                    $result->push(['failed', $e]);
                } finally {
                    RequestContext::clearRelayCancelGroup();
                }
            });

            if ($cid !== false) {
                /** @var array{0: string, 1: mixed}|false $outcome */
                $outcome = $result->pop($deadline);

                if ($outcome === false) {
                    $this->logger->error('RelayConsumer: HTTP_REQUEST dispatch exceeded deadline; answered 504', [
                        'request_id' => $requestId,
                        'path' => $envelope->path,
                        'deadline_seconds' => $deadline,
                    ]);
                    $this->sendHttpError($requestId, 504, 'relay request timed out');

                    // S-devices-11 (devices-019): the orphaned child may have
                    // launched an on-demand segment encode registered under this
                    // request id as its cancel group (published by
                    // dispatchWithDeadline/SV-4.2); before this, only an explicit
                    // HTTP_CANCEL reaped it, so a deadline-abandoned scrub burned
                    // CPU to completion. Same waiter-aware killGroup call as
                    // onHttpCancel() — the registry itself defers a key that
                    // still has another live waiter; no-op when nothing is
                    // tracked for this id.
                    $killed = $this->segmentRegistry?->killGroup((string) $requestId) ?? 0;
                    if ($killed > 0) {
                        $this->logger->info('RelayConsumer: killed abandoned encode(s) on dispatch deadline', [
                            'request_id' => $requestId,
                            'killed' => $killed,
                        ]);
                    }

                    return null;
                }

                [$kind, $value] = $outcome;

                if ($kind === 'failed') {
                    $this->logger->error('RelayConsumer: HTTP_REQUEST dispatch failed', [
                        'request_id' => $requestId,
                        'path' => $envelope->path,
                        'error' => $value instanceof Throwable ? $value->getMessage() : 'unknown',
                    ]);
                    return (new ServerResponse())
                        ->status(500)
                        ->header('Content-Type', 'text/plain; charset=utf-8')
                        ->text('relay dispatch error');
                }

                // Genuine dispatcher verdict — including a REAL 504 — passes
                // through untouched (the old code swallowed any 504 as the timer
                // sentinel; that conflation is exactly what M3 removed).
                return $value instanceof ServerResponse ? $value : null;
            }

            // Coroutine::create() failed to SCHEDULE (e.g. max_coroutine ceiling):
            // fall through to the synchronous arm below, same degradation
            // MediaScanner::probeManyConcurrently() applies.
            $this->logger->debug('RelayConsumer: dispatch coroutine scheduling failed; synchronous fallback', [
                'request_id' => $requestId,
            ]);
        }

        // Synchronous fallback (no Swoole coroutines available).
        try {
            /** @var callable(ServerRequest): ServerResponse $dispatcher */
            $dispatcher = $this->httpDispatcher;
            return $dispatcher($request);
        } catch (Throwable $e) {
            $this->logger->error('RelayConsumer: HTTP_REQUEST dispatch failed', [
                'request_id' => $requestId,
                'path' => $envelope->path,
                'error' => $e->getMessage(),
            ]);
            $this->sendHttpError($requestId, 500, 'relay dispatch error');
            return null;
        }
    }

    /**
     * Build a synthetic {@see ServerRequest} from a relayed request envelope.
     *
     * Client-IP posture (disclosed, pre-existing — unchanged by SRV-M16):
     * the hub's edge legitimately stamps the real client's `X-Forwarded-For`
     * on the proxied request, the forwarded strip below drops it, and every
     * relayed request therefore keys this server's IP-based limiters to the
     * single loopback bucket set at {@see self::RELAY_REMOTE_IP} below — real
     * per-client limiting for relayed traffic lives hub-side; server-side
     * bucketing on this path is per-relay by design.
     *
     * @param RelayHttpRequest $envelope Decoded request envelope.
     *
     * @return ServerRequest
     *
     * @since 0.10.0
     */
    private function buildRequest(RelayHttpRequest $envelope): ServerRequest
    {
        // SECURITY: never forward the relay producer's trust-bearing headers.
        // withoutForbiddenHeaders() drops x-phlix-relay-user, x-forwarded-for,
        // authorization and cookie (the shared DTO's documented denylist) so a
        // relayed request cannot smuggle its own Authorization/Cookie to confuse
        // AuthMiddleware, nor spoof identity/client-IP. We deliberately read
        // identity/IP from the RAW envelope below and INJECT them ourselves,
        // ensuring those values never survive as forwardable headers.
        $safeEnvelope = $envelope->withoutForbiddenHeaders();

        // S301 defense-in-depth: the DTO's denylist names the CURRENT markers,
        // but the whole `x-phlix-relay` family is trust-bearing — the hub strips
        // the prefix family on ITS side (ServerProxyController::
        // STRIPPED_REQUEST_HEADER_PREFIXES) and the server must not depend on
        // that. A marker that ever survives on the wire (e.g. a future PROFILE
        // identity added hub-side) is dropped here before it can be
        // re-forwarded downstream. Pinned by the re-derived S247 crossing test
        // (test_a_profile_identity_never_crosses_the_tunnel).
        //
        // SRV-M16 sibling: the same non-dependence applies to the FORWARDED
        // family. The DTO drops x-forwarded-for only, but the resolver (and
        // CallbackUrl/QuickConnect for the proto) consume more of the family —
        // and on this path the peer is an ASSERTED trusted loopback, so the
        // resolver's peer gate cannot help. The whole `x-forwarded-*` prefix +
        // `x-real-ip` are stripped here (mirrors the hub's edge list), pinned
        // by test_a_producer_supplied_x_real_ip_cannot_choose_the_rate_limit_key
        // + test_the_forwarded_header_family_never_crosses_the_tunnel.
        $forwardHeaders = [];
        foreach ($safeEnvelope->headers as $name => $value) {
            if (!self::isRelayTrustMarker($name) && !self::isForwardedTrustHeader($name)) {
                $forwardHeaders[$name] = $value;
            }
        }

        $request = new ServerRequest();
        $request->method = $envelope->method;
        $request->path = $envelope->path;
        $request->queryString = $envelope->query;
        $request->headers = $forwardHeaders;
        $request->rawBody = $envelope->body;

        if ($envelope->query !== '') {
            $parsedQuery = [];
            parse_str($envelope->query, $parsedQuery);
            $request->query = $this->stringKeyed($parsedQuery);
        }

        $contentType = $this->headerValue($safeEnvelope->headers, 'content-type');
        if ($envelope->body !== '' && stripos($contentType, 'application/json') !== false) {
            try {
                // DECODE-ADOPT (wave-5): shared inbound seam. Malformed -> null ->
                // body stays empty, byte-identical to the historical decode. The
                // count=1 tunnel worker has no barrier here, so the structural
                // over-depth class is caught and collapsed onto the SAME
                // empty-body answer the site already commits to — loudly logged
                // instead of silently laundering a parser ceiling hit as 'no
                // parameters'.
                /** @var mixed $decodedBody */
                $decodedBody = Json::decodeInbound($envelope->body);
            } catch (JsonException $e) {
                $this->logger->warning('RelayConsumer: relayed request body exceeded the shared parse-depth ceiling', [
                    'error' => $e->getMessage(),
                ]);
                $decodedBody = null;
            }
            if (is_array($decodedBody)) {
                $request->body = $this->stringKeyed($decodedBody);
            }
        } elseif ($envelope->body !== '' && stripos($contentType, 'application/x-www-form-urlencoded') !== false) {
            $parsedBody = [];
            parse_str($envelope->body, $parsedBody);
            $request->body = $this->stringKeyed($parsedBody);
        }

        // Identity injection: we trust the tunnel, NOT the producer. The hub
        // authenticates the WS relay session and stamps the validated owner on
        // the inbound x-phlix-relay-user header (and strips any client-supplied
        // copy on the way in), so reading it from the RAW envelope here is the
        // one legitimate trust basis.
        //
        // S301 (identity mapping): that stamped value is the AUTHENTICATED
        // RELAY PRINCIPAL. It is resolved to a SERVER user id ENTIRELY from
        // this server's own rows via {@see RelayIdentityResolver} (user_identities
        // provider='hub' — a row only ever written from a cryptographically
        // verified hub JWT; see AccountLinkController::linkHub()). A mapped
        // principal becomes the real server user, so the parental RatingGate,
        // per-profile stream limits and per-user lookups all resolve. An
        // unmapped principal keeps its hub UUID for auth presence and log
        // attribution. It has no server account, so no profile, access
        // schedule or rating gate applies to it. {@see Request::$relayUnmapped}
        // tells the schedule gate and the artwork fast paths to pass it, as
        // master did. Direct-play streams still refuse it through
        // checkStreamLimit()'s profile_not_found. A client-supplied PROFILE
        // identity never crosses the tunnel and is never read here — pinned by
        // the re-derived S247 crossing test.
        $relayUser = $this->headerValue($envelope->headers, 'x-phlix-relay-user');
        $serverUserId = $this->resolveRelayIdentity($envelope, $relayUser);
        $request->userId = $serverUserId ?? ($relayUser !== '' ? $relayUser : 'hub-relay');
        // Marked only when a real relay principal was stamped, the mapping ran and found no row. An
        // ABSENT header (the 'hub-relay' fallback above) is not an unmapped principal: it has no
        // identity at all, so it keeps the fail-closed no-profile refusal. A REFUSED mapping (an
        // unexpected trust marker) keeps the same refusal, because its identity is not trusted.
        $request->relayUnmapped = $relayUser !== ''
            && $serverUserId === null
            && $this->unexpectedRelayMarkers($envelope) === [];

        // Client IP comes from the relay session, never from the producer-
        // suppliable x-forwarded-for header (now stripped): an untrusted relay
        // producer could otherwise spoof its source IP to bypass rate-limits or
        // IP allowlists. All relayed traffic egresses from this server's own
        // loopback HTTP listener, so the loopback marker is the truthful origin.
        $request->remoteIp = self::RELAY_REMOTE_IP;

        return $request;
    }

    /**
     * Coerce an array to string keys so it satisfies the Request's
     * array<string, mixed> query/body property types.
     *
     * @param array<array-key, mixed> $input Source array (e.g. from parse_str / json_decode).
     *
     * @return array<string, mixed>
     *
     * @since 0.10.0
     */
    private function stringKeyed(array $input): array
    {
        $out = [];
        foreach ($input as $key => $value) {
            $out[(string) $key] = $value;
        }

        return $out;
    }

    /**
     * The `x-phlix-relay*` trust markers on the envelope other than the two known ones
     * (`x-phlix-relay` and `x-phlix-relay-user`). Any such marker refuses the identity mapping.
     *
     * @param RelayHttpRequest $envelope The raw relay envelope.
     *
     * @return list<string> The lower-cased names of the unexpected markers; empty when there are none.
     */
    private function unexpectedRelayMarkers(RelayHttpRequest $envelope): array
    {
        $unexpected = [];
        foreach ($envelope->headers as $name => $_value) {
            $lower = strtolower((string) $name);
            if (
                str_starts_with($lower, 'x-phlix-relay')
                && $lower !== 'x-phlix-relay'
                && $lower !== 'x-phlix-relay-user'
            ) {
                $unexpected[] = $lower;
            }
        }

        return $unexpected;
    }

    /**
     * Resolve the authenticated relay principal to a server user id (S301).
     *
     * The mapping is applied ONLY when the envelope carries exactly the two
     * known hub-stamped trust markers (`x-phlix-relay` + `x-phlix-relay-user`).
     * An UNKNOWN relay marker (e.g. a `x-phlix-relay-profile` claim — which
     * the identity direction forbids ever crossing the tunnel) trips a
     * warning and REFUSES the mapping: the request keeps its raw principal and
     * no server identity is granted. That is the production side of the
     * re-derived S247 pin — a hub-side strip regression or a second tunnel
     * producer becomes visible in the logs AND cannot silently widen identity.
     *
     * @param RelayHttpRequest $envelope The raw relay envelope.
     * @param string           $relayUser The `x-phlix-relay-user` value ('' when absent).
     *
     * @return string|null The linked server user id, or null when unmapped /
     *                     when an unknown trust marker refuses the mapping.
     */
    private function resolveRelayIdentity(RelayHttpRequest $envelope, string $relayUser): ?string
    {
        $unexpected = $this->unexpectedRelayMarkers($envelope);

        if ($unexpected !== []) {
            $this->logger->warning('RelayConsumer: unexpected relay trust marker refused the identity mapping', [
                'markers' => $unexpected,
                'relay_user' => $relayUser,
            ]);
            return null;
        }

        return $this->identityResolver?->resolve($relayUser);
    }

    /**
     * Whether a header name is part of the relay trust-marker family
     * (`x-phlix-relay*`), which must never be re-forwarded downstream (S301).
     *
     * @param string $name Header name.
     */
    private static function isRelayTrustMarker(string $name): bool
    {
        return str_starts_with(strtolower($name), 'x-phlix-relay');
    }

    /**
     * Whether a header name is part of the FORWARDED trust family (`x-forwarded-*`
     * plus `x-real-ip`), which must never cross the tunnel (SRV-M16).
     *
     * Why a second, server-side strip: `buildRequest()` asserts the trusted
     * loopback peer (RELAY_REMOTE_IP), so {@see \Phlix\Common\Http\TrustedProxyResolver}'s
     * peer gate CANNOT protect the relay path — the header strip is the only
     * gate there. The shared DTO's denylist names `x-forwarded-for` but not the
     * rest of the family: an injected `X-Real-IP` is consumed by the resolver's
     * X-Real-IP fallback (attacker-chosen rate-limit keys on every IP-keyed
     * route: register / refresh / jwks / WebAuthn / the DLNA allowlist), and an
     * injected `X-Forwarded-Proto` is consumed ungated by CallbackUrl and
     * QuickConnect (wire-scheme flip on OAuth redirect derivation). The hub
     * strips exactly this name+prefix set at its edge
     * (ServerProxyController::STRIPPED_REQUEST_HEADERS / _PREFIXES) — but the
     * S301 precedent above already states the server must not DEPEND on the
     * peer's strip; this predicate is that independence, mirroring the hub's
     * list one-for-one.
     *
     * @param string $name Header name.
     */
    private static function isForwardedTrustHeader(string $name): bool
    {
        $lower = strtolower($name);
        return $lower === 'x-real-ip' || str_starts_with($lower, 'x-forwarded-');
    }

    /**
     * Look up a header value case-insensitively.
     *
     * @param array<string, string> $headers Header map.
     * @param string                 $name    Lower-case header name to find.
     *
     * @return string The value, or '' when absent.
     *
     * @since 0.10.0
     */
    private function headerValue(array $headers, string $name): string
    {
        foreach ($headers as $key => $value) {
            if (strcasecmp($key, $name) === 0) {
                return $value;
            }
        }

        return '';
    }

    /**
     * Stream a full HTTP response back to the hub as HTTP_RESPONSE frames.
     *
     * Emits one HEAD chunk (status + headers + total body length), then zero or
     * more BODY chunks (each <= {@see RelayHttpResponseCodec::MAX_BODY_CHUNK}),
     * then a terminating END chunk — all tagged with the request id.
     *
     * For file-backed responses ({@see ServerResponse::$filePath} !== null) the
     * file is streamed directly from disk in {@see ServerResponse::$fileOffset} +
     * {@see ServerResponse::$fileLength} bounds, chunked to respect the tunnel
     * frame cap, without buffering the whole file in memory.
     *
     * @param int            $requestId Hub-allocated request id (frame seq).
     * @param ServerResponse $response  Full response object.
     *
     * @return void
     *
     * @since 0.10.0
     */
    private function sendHttpResponse(int $requestId, ServerResponse $response): void
    {
        $headers = $response->headers;

        // S301: a relayed 206 window must carry its Content-Range. On the direct
        // transport Workerman's encoder derives it from withFile()'s offset/length
        // at encode time; the tunnel head is built from $response->headers
        // VERBATIM (no encoder), so a ranged direct-play seek over the relay
        // would otherwise reach the client as a bodyless 206 with no range
        // information. Mirror Response::finalizeFileHeaders() here — computed
        // into the LOCAL copy only, so the response object stays untouched and
        // the direct transport's own emission cannot duplicate the field.
        if ($response->filePath !== null && ($response->fileOffset > 0 || $response->fileLength > 0)) {
            $hasContentRange = false;
            foreach ($headers as $name => $_value) {
                if (strcasecmp($name, 'Content-Range') === 0) {
                    $hasContentRange = true;
                    break;
                }
            }
            if (!$hasContentRange) {
                $fileSize = (int) @filesize($response->filePath);
                $bodyLen = $response->fileLength > 0
                    ? $response->fileLength
                    : $fileSize - $response->fileOffset;
                if ($fileSize > 0 && $bodyLen > 0) {
                    $headers['Content-Range'] = sprintf(
                        'bytes %d-%d/%d',
                        $response->fileOffset,
                        $response->fileOffset + $bodyLen - 1,
                        $fileSize,
                    );
                }
            }
        }

        $bodyLength = $this->computeBodyLength($response);

        $head = new RelayHttpResponseHead($response->statusCode, $headers, $bodyLength);
        $this->sendHttpResponseFrame($requestId, RelayHttpResponseCodec::encodeHead($head));

        if ($response->filePath !== null && !$response->headOnly) {
            // File body owns its END+cancel tail: inline when the whole body
            // streams, deferred by pumpFileStream() until the last parked byte
            // flushes if the tunnel saturates mid-file (M2 — an END queued
            // ahead of parked BODY chunks would truncate the response).
            $this->streamFileChunks($requestId, $response);
            return;
        }

        foreach (RelayHttpResponseCodec::chunkBody($response->body) as $chunkPayload) {
            $this->sendHttpResponseFrame($requestId, $chunkPayload);
        }

        // P8: After the complete response (HEAD + BODY + END) is sent to the hub,
        // send an HTTP_CANCEL frame to notify the hub that the response is done and
        // it can clean up its tracking state for this request. Buffered chunks all
        // pass the same egress gate, so END+cancel keep FIFO order behind any
        // bytes queued during a mid-response saturation.
        $this->finishHttpResponseStream($requestId);
    }

    /**
     * Compute the total body length for a response.
     *
     * For file-backed responses this is the file slice size; for buffered
     * responses it is the byte length of the body string.
     *
     * @param ServerResponse $response The response to compute length for.
     *
     * @return int|null Body length in bytes, or null if unknown (streaming).
     *
     * @since 0.10.0
     */
    private function computeBodyLength(ServerResponse $response): ?int
    {
        if ($response->filePath !== null) {
            $fileSize = (int) @filesize($response->filePath);
            if ($fileSize <= 0) {
                return null;
            }
            return $response->fileLength > 0
                ? $response->fileLength
                : $fileSize - $response->fileOffset;
        }

        return strlen($response->body);
    }

    /**
     * Stream a file-backed response in chunks over the tunnel.
     *
     * Opens the file, seeks to {@see ServerResponse::$fileOffset}, then reads
     * and transmits chunks of at most {@see RelayHttpResponseCodec::MAX_BODY_CHUNK}
     * bytes until {@see ServerResponse::$fileLength} bytes have been sent (or EOF
     * if length is 0 / unbounded).
     *
     * @param int            $requestId Hub-allocated request id (frame seq).
     * @param ServerResponse $response  File-backed response to stream.
     *
     * @return void
     *
     * @since 0.10.0
     */
    private function streamFileChunks(int $requestId, ServerResponse $response): void
    {
        $path = $response->filePath;
        if ($path === null) {
            $this->finishHttpResponseStream($requestId);
            return;
        }

        $handle = @fopen($path, 'rb');
        if ($handle === false) {
            // Unreadable file: the HEAD frame was already emitted (pre-existing
            // behavior sent END regardless); close the chunk stream honestly.
            $this->finishHttpResponseStream($requestId);
            return;
        }

        if ($response->fileOffset > 0) {
            fseek($handle, $response->fileOffset);
        }

        $remaining = $response->fileLength > 0 ? $response->fileLength : PHP_INT_MAX;
        $this->pumpFileStream($requestId, $handle, $remaining, $response);
    }

    /**
     * Pump a file-backed body through the tunnel egress gate.
     *
     * Checks tunnel saturation BEFORE every chunk ({@see $tunnelBufferFull}):
     * on saturation the read handle is PARKED with its remaining byte budget
     * ({@see parkFileStream()}) instead of the old drop-and-break that silently
     * truncated the response, and the END+cancel tail is deferred with it. The
     * drain path resumes here at the exact next chunk; on natural completion
     * (or a dead tunnel) the stream is cleared and, if complete, END+cancel are
     * emitted. A parked stream cancelled by the hub is dropped by
     * {@see onHttpCancel()} via {@see dropParkedFileStream()}.
     *
     * @param int            $requestId Hub-allocated request id (frame seq).
     * @param resource       $handle    Open file handle positioned at the next byte.
     * @param int            $remaining Unsent byte budget (PHP_INT_MAX = until EOF).
     * @param ServerResponse $response  The response being streamed (for parked state).
     *
     * @return void
     *
     * @since 0.21.0
     */
    private function pumpFileStream(int $requestId, $handle, int $remaining, ServerResponse $response): void
    {
        // A synchronous tunnel teardown inside an earlier send (peer reset ->
        // onClose -> handleDisconnect -> resetTunnelFlowControl) may already
        // have closed this parked handle by the time
        // continuePendingFileStreams() reaches it — that loop iterates a
        // snapshot copy of the park map. An invalid handle exits quietly:
        // PHP 8.3 throws TypeError from feof()/fclose() on a closed resource,
        // and an exception escaping onBufferDrain halts the whole relay
        // worker (stopAll).
        if (!is_resource($handle)) {
            return;
        }

        $maxChunk = RelayHttpResponseCodec::MAX_BODY_CHUNK;

        while ($remaining > 0 && !feof($handle)) {
            if ($this->tunnelBufferFull) {
                $this->parkFileStream($requestId, $handle, $remaining, $response);
                return;
            }

            $readLen = (int) min($maxChunk, $remaining);
            $chunk = fread($handle, $readLen);
            if ($chunk === false || $chunk === '') {
                break;
            }

            if (!$this->sendHttpResponseFrame($requestId, RelayHttpResponseCodec::encodeBody($chunk))) {
                // Tunnel gone (closing/closed) — a dead session's remainder is
                // moot; the hub correlates the disconnect itself. No END. The
                // failed send may have torn the tunnel down synchronously, in
                // which case teardown already released this handle.
                $this->releaseFileStream($requestId, $handle);
                return;
            }

            if (!is_resource($handle)) {
                // The send succeeded but rode over a synchronous teardown that
                // closed the parked handle — nothing left to pump, and no END
                // for a dead session.
                return;
            }

            $remaining -= strlen($chunk);
        }

        $this->releaseFileStream($requestId, $handle);
        $this->finishHttpResponseStream($requestId);
    }

    /**
     * Close a stream handle (when still open) and forget its park entry.
     *
     * Both halves are idempotent, which is what makes the pump loop safe to
     * re-enter after a teardown has already released the same stream.
     *
     * @param int      $requestId Hub-allocated request id.
     * @param resource|resource|null $handle Handle to close when it is still one.
     *
     * @return void
     *
     * @since 0.21.0
     */
    private function releaseFileStream(int $requestId, $handle): void
    {
        if (is_resource($handle)) {
            fclose($handle);
        }
        unset($this->pendingFileStreams[$requestId]);
    }

    /**
     * Close and forget a parked file stream for a request id (hub cancelled or
     * tunnel replaced it). No-op when nothing is parked.
     *
     * @param int $requestId Hub-allocated request id.
     *
     * @return void
     *
     * @since 0.21.0
     */
    private function dropParkedFileStream(int $requestId): void
    {
        $stream = $this->pendingFileStreams[$requestId] ?? null;
        if ($stream === null) {
            return;
        }

        $this->releaseFileStream($requestId, $stream['handle']);
    }

    /**
     * Send a minimal plain-text HTTP error response over the tunnel.
     *
     * @param int    $requestId Hub-allocated request id.
     * @param int    $status    HTTP status code.
     * @param string $message   Plain-text body.
     *
     * @return void
     *
     * @since 0.10.0
     */
    private function sendHttpError(int $requestId, int $status, string $message): void
    {
        $errorResponse = (new ServerResponse())
            ->status($status)
            ->header('Content-Type', 'text/plain; charset=utf-8')
            ->text($message);

        $this->sendHttpResponse($requestId, $errorResponse);
    }

    /**
     * Encode and send one HTTP_RESPONSE frame tagged with the request id.
     *
     * @param int    $requestId Hub-allocated request id (carried in the seq field).
     * @param string $payload   Chunk payload (HEAD/BODY/END) from RelayHttpResponseCodec.
     *
     * @return bool True if the frame was sent or queued behind a saturated
     *              buffer ({@see sendTunnelFrame()}); false only when there is
     *              no active tunnel to accept it (dead/closing connection).
     *
     * @since 0.10.0
     */
    private function sendHttpResponseFrame(int $requestId, string $payload): bool
    {
        return $this->sendTunnelFrame(RelayFrameType::HTTP_RESPONSE, $requestId, $payload);
    }

    /**
     * Send an HTTP_CANCEL frame to the hub for a given relay request id.
     *
     * Issued when the server needs to signal that a request has been cancelled
     * locally (e.g., the resource was deleted mid-request). The request id is
     * carried in the frame's seq field.
     *
     * @param int $requestId The relay request id to cancel.
     *
     * @return void
     *
     * @since 0.12.0
     */
    public function sendCancel(int $requestId): void
    {
        // M2: routed through the egress gate so a cancel can no longer bypass
        // saturation and be dropped while queued frames still reference it.
        $this->sendTunnelFrame(RelayFrameType::HTTP_CANCEL, $requestId, '');
    }

    /**
     * Handle a HEARTBEAT frame from the hub by replying with a HEARTBEAT.
     *
     * @return void
     *
     * @since 0.5.0
     */
    private function onHeartbeat(): void
    {
        // S-devices-11 (devices-032): heartbeats arrive on the tunnel's own
        // cadence even when no client traffic does, so an otherwise-quiet worker
        // still reclaims idle chunked-request assemblies.
        $this->sweepIdleRequestAccumulators();

        $this->sendFrame(RelayFrameType::HEARTBEAT, '');
    }

    /**
     * Handle an HTTP_CANCEL frame from the hub.
     *
     * The hub sends this when the browser abandons a streaming request so the
     * server can stop transferring bytes for that request early. The request id
     * is carried in the frame's seq field.
     *
     * This closes the local connection for the associated channel, which
     * interrupts any in-progress HTTP response streaming. Safe to call even
     * if the request already completed — closeLocalConnection is a no-op for
     * unknown or already-closed channels.
     *
     * @param RelayFrame $frame HTTP_CANCEL frame; request id in seq.
     *
     * @return void
     *
     * @since 0.12.0
     */
    private function onHttpCancel(RelayFrame $frame): void
    {
        $channelId = $frame->channelId();

        $this->logger->debug('RelayConsumer: HTTP_CANCEL received from hub', [
            'request_id' => $channelId,
        ]);

        // Drop any partial chunked-request assembly for this id so a cancelled
        // request in mid-upload cannot leave a dangling accumulator.
        $this->discardRequestAccumulator($channelId);

        // M2: a parked file stream under this id would otherwise keep pumping
        // BODY chunks for a response the hub no longer wants — drop it (and its
        // open file handle) so the tunnel drains resume nothing for it.
        $this->dropParkedFileStream($channelId);

        // SV-4.2 ([S-F23], X1 server half): kill any on-demand ffmpeg encode this
        // relayed request launched so an abandoned scrub-storm segment stops
        // burning CPU instead of running to completion. The encode is tracked in
        // the registry by its segment path but grouped under this channel/request
        // id (the group is published into RequestContext during dispatch — see
        // dispatchWithDeadline), so a group kill finds it by channel id. A no-op
        // when nothing is tracked for this channel. Since SV-4.2-disconnect the
        // kill is WAITER-AWARE: if a second client is still piggybacked on the same
        // shared encode, killGroup DEFERS that key (leaving it running for the
        // remaining waiter) rather than killing it immediately — so this is not an
        // unconditional immediate reap. On a genuine reap it also invalidates the
        // manager's dedup reservation (F1) so the next requester re-launches.
        $killed = $this->segmentRegistry?->killGroup((string) $channelId) ?? 0;
        if ($killed > 0) {
            $this->logger->info('RelayConsumer: killed abandoned encode(s) on HTTP_CANCEL', [
                'request_id' => $channelId,
                'killed' => $killed,
            ]);
        }

        // Close the local connection to abort any in-progress streaming response.
        // The requestId in the frame IS the channelId (set by the hub at
        // CLIENT_CONNECT time and echoed in every client-scoped frame).
        $this->closeLocalConnection($channelId);
    }

    /**
     * Handle a DISCONNECTED frame from the hub.
     *
     * @param RelayFrame $frame DISCONNECTED frame.
     *
     * @return void
     *
     * @since 0.5.0
     */
    private function onDisconnectedFrame(RelayFrame $frame): void
    {
        $payload = $this->decodeJsonPayload($frame->payload);
        $reason = is_string($payload['reason'] ?? null) ? $payload['reason'] : 'unknown';
        $this->logger->info('RelayConsumer: hub sent DISCONNECTED', [
            'reason' => $reason,
        ]);
        $this->logSessionEnd($reason);
        $this->closeTunnel();
    }

    /**
     * Handle an ERROR frame from the hub.
     *
     * @param RelayFrame $frame ERROR frame.
     *
     * @return void
     *
     * @since 0.5.0
     */
    private function onErrorFrame(RelayFrame $frame): void
    {
        $payload = $this->decodeJsonPayload($frame->payload);
        $this->logger->error('RelayConsumer: hub sent ERROR', [
            'code' => $payload['code'] ?? null,
            'message' => is_string($payload['message'] ?? null) ? $payload['message'] : null,
        ]);
    }

    /**
     * Handle response bytes emitted by a client's local connection.
     *
     * Wraps them into DATA frames (chunked to <= 65535), each tagged with the
     * owning channel id so the hub routes them back to the correct client, and
     * sends to the hub.
     *
     * A zero-length read never emits a frame (SV-2.3, [S-F36]): the loop
     * condition is checked BEFORE building the first chunk, so an empty
     * `$data` (e.g. a spurious zero-byte onMessage) is a pure no-op instead of
     * relaying a meaningless empty DATA frame to the hub.
     *
     * @param int    $channelId Owning channel id.
     * @param string $data      Raw response bytes from the local listener.
     *
     * @return void
     *
     * @since 0.5.0
     */
    private function onLocalData(int $channelId, string $data): void
    {
        if (!isset($this->localConnections[$channelId])) {
            return;
        }

        $offset = 0;
        $length = strlen($data);
        $maxChunk = 65535;

        while ($offset < $length) {
            $chunk = substr($data, $offset, $maxChunk);
            if (!$this->sendDataFrame($channelId, $chunk)) {
                // The tunnel itself is gone (closing/closed) — only then does
                // feeding stop. Under mere saturation sendDataFrame() QUEUES
                // the chunk (and pauses the producer for subsequent reads), so
                // every byte already read here stays byte-faithful instead of
                // being discarded from the loop's mid-point (M2).
                break;
            }
            $offset += $maxChunk;
        }
    }

    /**
     * Handle a local connection close: forget it.
     *
     * @param int $channelId Owning channel id.
     *
     * @return void
     *
     * @since 0.5.0
     */
    private function onLocalClose(int $channelId): void
    {
        if (isset($this->localConnections[$channelId])) {
            unset($this->localConnections[$channelId]);
            $this->forgetChannelFlowState($channelId);
            // S40: activeSessions changed — persist it (coalesced).
            $this->markRelayStateDirty();
            $this->logger->info('RelayConsumer: local connection closed', [
                'channel_id' => $channelId,
            ]);
        }
    }

    /**
     * Forget every per-channel flow-control record on channel teardown (M2):
     * the pause marker, the saturation mirror, and any hub->local backlog
     * (whose bytes die with the connection they were destined for — recomputing
     * the gate here is what prevents a closed channel from holding tunnel recv
     * paused forever).
     *
     * @param int $channelId Owning channel id.
     *
     * @return void
     *
     * @since 0.21.0
     */
    private function forgetChannelFlowState(int $channelId): void
    {
        unset($this->pausedForTunnelDrain[$channelId]);
        unset($this->localBufferFull[$channelId]);
        // S-devices-11: the head-scan buffer (bytes between requests) dies with
        // the channel too, so a stalled half-sent head cannot pin memory.
        unset($this->channelScreen[$channelId]);

        $backlog = $this->pendingLocalData[$channelId] ?? null;
        if ($backlog !== null) {
            unset($this->pendingLocalData[$channelId]);
            $this->pendingLocalBytes -= strlen($backlog);
        }

        $this->recomputeTunnelRecvGate();
    }

    /**
     * Open a local HTTP connection (overridable for tests).
     *
     * @param string $localUrl Workerman tcp:// address.
     *
     * @return AsyncTcpConnection
     *
     * @since 0.5.0
     */
    private function openLocalConnection(string $localUrl): AsyncTcpConnection
    {
        if ($this->localConnectionFactory !== null) {
            return ($this->localConnectionFactory)($localUrl);
        }

        return new AsyncTcpConnection($localUrl);
    }

    /**
     * Close and forget a single channel's local connection.
     *
     * @param int $channelId Owning channel id.
     *
     * @return void
     *
     * @since 0.5.0
     */
    private function closeLocalConnection(int $channelId): void
    {
        $conn = $this->localConnections[$channelId] ?? null;
        if ($conn === null) {
            return;
        }

        unset($this->localConnections[$channelId]);
        $this->forgetChannelFlowState($channelId);
        // S40: activeSessions changed — persist it (coalesced).
        $this->markRelayStateDirty();
        $conn->close();
    }

    /**
     * Close and forget all local connections.
     *
     * @return void
     *
     * @since 0.5.0
     */
    private function closeAllLocalConnections(): void
    {
        // Each close() re-enters onLocalClose(), which marks the persisted
        // session count dirty — so without this guard a tunnel drop with N live
        // sessions would cost N atomic state rewrites in a tight loop. Coalesce
        // them into the single flush below.
        $this->relayStateWritesSuspended = true;

        try {
            foreach ($this->localConnections as $conn) {
                $conn->close();
            }
            $this->localConnections = [];
            $this->pausedForTunnelDrain = [];
            $this->localBufferFull = [];
            $this->pendingLocalData = [];
            $this->pendingLocalBytes = 0;
            $this->channelScreen = [];
        } finally {
            $this->relayStateWritesSuspended = false;
        }

        $this->recomputeTunnelRecvGate();
        $this->flushRelayStateIfDirty();
    }

    /**
     * Arm the tunnel's send-buffer saturation callbacks (M2, house idiom from
     * {@see \Phlix\Server\WebSocket\Connection}).
     *
     * Called once per connection in connect(): `onBufferFull` flips
     * {@see $tunnelBufferFull} so {@see sendTunnelFrame()} parks further frames
     * in {@see $tunnelSendQueue} BEFORE Workerman would silently discard them,
     * and `onBufferDrain` (fired only when the send buffer is EMPTY) clears the
     * flag, flushes the queue in order, and releases everything the saturation
     * stalled — paused local producers and parked file streams.
     *
     * The handlers capture the connection object and self-check
     * `$this->connection === $tunnel`, so a stale callback on an already
     * replaced socket is inert.
     *
     * @return void
     *
     * @since 0.21.0
     */
    private function armTunnelFlowControl(): void
    {
        $tunnel = $this->connection;
        if ($tunnel === null) {
            return;
        }

        $tunnel->onBufferFull = function () use ($tunnel): void {
            if ($this->connection === $tunnel) {
                $this->tunnelBufferFull = true;
            }
        };

        $tunnel->onBufferDrain = function () use ($tunnel): void {
            if ($this->connection !== $tunnel) {
                return; // Stale callback on a replaced socket — ignore.
            }
            $this->tunnelBufferFull = false;
            $this->handleTunnelDrained();
        };
    }

    /**
     * Arm a local connection's write-side saturation callbacks (M2 mirror for
     * the hub->local direction; called at CLIENT_CONNECT time).
     *
     * While the local's send buffer is full, {@see onData()} parks that
     * channel's inbound bytes in {@see $pendingLocalData} instead of pushing
     * them into a drop-on-full buffer, and the tunnel recv is paused so the
     * hub stops pipelining. On drain the backlog is flushed (safe: the buffer
     * is empty at that instant) and the recv gate recomputed.
     *
     * Like the tunnel handlers above, both callbacks capture the connection
     * object and self-check {@see $localConnections} identity — a channel id
     * can be REUSED by a later CLIENT_CONNECT while an old socket is still
     * alive long enough to fire one last buffered drain during its graceful
     * close. A mere isset() check would let that stale callback clear the NEW
     * channel's saturation flag and flush the NEW backlog into the dying OLD
     * socket (send false = silently discarded): exactly the byte-hole M2 was
     * built to kill. With the identity check a stale callback is inert.
     *
     * @param AsyncTcpConnection $local     The channel's local connection.
     * @param int                $channelId Owning channel id.
     *
     * @return void
     *
     * @since 0.21.0
     */
    private function armLocalFlowControl(AsyncTcpConnection $local, int $channelId): void
    {
        $local->onBufferFull = function () use ($channelId, $local): void {
            if (($this->localConnections[$channelId] ?? null) === $local) {
                $this->localBufferFull[$channelId] = true;
            }
        };

        $local->onBufferDrain = function () use ($channelId, $local): void {
            if (($this->localConnections[$channelId] ?? null) !== $local) {
                return; // Stale callback on a replaced/closed socket — ignore.
            }
            unset($this->localBufferFull[$channelId]);

            $backlog = $this->pendingLocalData[$channelId] ?? '';
            if ($backlog !== '') {
                unset($this->pendingLocalData[$channelId]);
                $this->pendingLocalBytes -= strlen($backlog);
                // The buffer is EMPTY at drain time, so this append cannot hit
                // the drop path; it may re-cross the high-water mark, which
                // re-arms onBufferFull and parks subsequent frames again.
                $local->send($backlog, true);
            }

            $this->recomputeTunnelRecvGate();
        };
    }

    /**
     * The single egress gate for every binary frame toward the hub (M2).
     *
     * Checks saturation BEFORE offering bytes: when the tunnel buffer is full
     * the encoded frame is parked in the FIFO queue — Workerman is never asked
     * to accept bytes into a full buffer, so nothing is silently discarded
     * mid-stream. The queue is byte-bounded; over-cap fails loud (log + close,
     * the reconnect path rebuilds cleanly) rather than corrupting streams.
     *
     * @param RelayFrameType $type    Frame type.
     * @param int            $seq     Channel/request id carried in the seq field.
     * @param string         $payload Raw payload bytes (<= 65535).
     *
     * @return bool True when the frame was accepted (sent or queued); false
     *              when there is no active tunnel or the connection is dying —
     *              callers may then stop feeding their source.
     *
     * @since 0.21.0
     */
    private function sendTunnelFrame(RelayFrameType $type, int $seq, string $payload): bool
    {
        if ($this->connection === null || $this->state !== self::STATE_ACTIVE) {
            return false;
        }

        $encoded = $this->codec->encode($type, $seq, $payload);

        if (!$this->tunnelBufferFull) {
            // Buffer not flagged full — Workerman appends without the drop
            // path. A false here therefore means the connection is closing/
            // closed (or the append itself failed), NOT backpressure.
            return $this->connection->send($encoded) !== false;
        }

        if ($this->tunnelSendQueueBytes + strlen($encoded) > self::MAX_TUNNEL_QUEUE_BYTES) {
            $this->logger->error('RelayConsumer: tunnel egress queue overflow — closing tunnel to avoid corruption', [
                'queued_bytes' => $this->tunnelSendQueueBytes,
                'incoming_bytes' => strlen($encoded),
                'cap_bytes' => self::MAX_TUNNEL_QUEUE_BYTES,
            ]);
            $this->closeTunnel();
            return false;
        }

        $this->tunnelSendQueue[] = $encoded;
        $this->tunnelSendQueueBytes += strlen($encoded);
        return true;
    }

    /**
     * Push queued frames into a drained tunnel buffer, preserving FIFO order.
     *
     * Stops at the first sign of re-saturation (flag flipped by the append's
     * own checkBufferWillFull, or a false send) leaving the remainder queued
     * for the next drain.
     *
     * @return void
     *
     * @since 0.21.0
     */
    private function flushTunnelQueue(): void
    {
        while ($this->tunnelSendQueue !== [] && !$this->tunnelBufferFull) {
            if ($this->connection === null || $this->state !== self::STATE_ACTIVE) {
                return; // Tunnel gone — the queue dies with it (reset on disconnect).
            }
            $encoded = $this->tunnelSendQueue[0];
            if ($this->connection->send($encoded) === false) {
                return; // Dying connection; handleDisconnect resets state.
            }
            array_shift($this->tunnelSendQueue);
            $this->tunnelSendQueueBytes -= strlen($encoded);
        }
    }

    /**
     * Tunnel send buffer emptied: flush parked frames, then release the
     * producers the stall held back (paused local connections and parked file
     * streams) — but only once the queue is fully drained and no longer
     * saturated, so resumes cannot immediately re-queue behind stale backlog.
     *
     * @return void
     *
     * @since 0.21.0
     */
    private function handleTunnelDrained(): void
    {
        $this->flushTunnelQueue();

        if ($this->tunnelBufferFull || $this->tunnelSendQueue !== []) {
            return;
        }

        $pendingChannelIds = array_keys($this->pausedForTunnelDrain);
        $this->pausedForTunnelDrain = [];

        foreach ($pendingChannelIds as $channelId) {
            $conn = $this->localConnections[$channelId] ?? null;
            if ($conn !== null && $conn->getStatus() === TcpConnection::STATUS_ESTABLISHED) {
                $conn->resumeRecv();
            }
        }

        $this->continuePendingFileStreams();
    }

    /**
     * Park a file-backed response mid-stream (tunnel saturated) or discard it
     * (tunnel dying) so it never truncates — resumes via
     * {@see continuePendingFileStreams()} on the next full drain.
     *
     * @param int            $requestId Hub-allocated request id.
     * @param resource       $handle    Open file handle at the next unread byte.
     * @param int            $remaining Unsent byte budget (PHP_INT_MAX = to EOF).
     * @param ServerResponse $response  Original response (for the END tail).
     *
     * @return void
     *
     * @since 0.21.0
     */
    private function parkFileStream(int $requestId, $handle, int $remaining, ServerResponse $response): void
    {
        $this->pendingFileStreams[$requestId] = [
            'handle' => $handle,
            'remaining' => $remaining,
            'response' => $response,
        ];
    }

    /**
     * Resume every parked file stream after the tunnel fully drained; each
     * stream re-enters {@see pumpFileStream()} and either finishes (END frame
     * emitted) or parks again on the next saturation.
     *
     * @return void
     *
     * @since 0.21.0
     */
    private function continuePendingFileStreams(): void
    {
        foreach ($this->pendingFileStreams as $requestId => $stream) {
            $this->pumpFileStream(
                (int) $requestId,
                $stream['handle'],
                $stream['remaining'],
                $stream['response'],
            );
        }
    }

    /**
     * Emit the END chunk + P8 cancel for a file-backed response — inline when
     * the whole body streamed, deferred by {@see pumpFileStream()} when the
     * body was parked (an END before the final BODY would tell the hub the
     * response is complete while bytes are still queued behind it).
     *
     * @param int $requestId Hub-allocated request id.
     *
     * @return void
     *
     * @since 0.21.0
     */
    private function finishHttpResponseStream(int $requestId): void
    {
        $this->sendHttpResponseFrame($requestId, RelayHttpResponseCodec::encodeEnd());
        $this->sendCancel($requestId);
    }

    /**
     * Pause hub tunnel recv while any hub->local backlog exists (M2).
     *
     * The old code paused on the first saturation sighting per DATA frame and
     * resumed from a one-shot handler on that one local; with per-channel
     * backlogs the gate must consider ALL channels — resume only when the last
     * backlog flushed. Idempotent: the vendored Workerman pauseRecv/resumeRecv
     * are a plain flag ({@see TcpConnection::$isPaused}), not a paired counter,
     * so balancing is the caller's job — {@see $tunnelRecvPaused} mirrors the
     * flag and each transition fires at most one call.
     *
     * @return void
     *
     * @since 0.21.0
     */
    private function recomputeTunnelRecvGate(): void
    {
        $blocked = $this->pendingLocalData !== [];

        if ($blocked && !$this->tunnelRecvPaused) {
            if ($this->connection !== null && $this->connection->getStatus() === TcpConnection::STATUS_ESTABLISHED) {
                $this->connection->pauseRecv();
                $this->tunnelRecvPaused = true;
            }
            return;
        }

        if (!$blocked && $this->tunnelRecvPaused) {
            if ($this->connection !== null && $this->connection->getStatus() === TcpConnection::STATUS_ESTABLISHED) {
                $this->connection->resumeRecv();
            }
            $this->tunnelRecvPaused = false;
        }
    }

    /**
     * Drop all tunnel egress/ingress flow-control state (M2).
     *
     * Called on every tunnel teardown: parked queue bytes belong to a dead
     * session, parked file handles must be closed (resident worker — fd leak
     * otherwise), and the recv-pause mirror must reset so the next connection
     * starts unpaused.
     *
     * @return void
     *
     * @since 0.21.0
     */
    private function resetTunnelFlowControl(): void
    {
        foreach ($this->pendingFileStreams as $stream) {
            if (is_resource($stream['handle'])) {
                fclose($stream['handle']);
            }
        }

        $this->tunnelBufferFull = false;
        $this->tunnelSendQueue = [];
        $this->tunnelSendQueueBytes = 0;
        $this->pendingFileStreams = [];
        $this->localBufferFull = [];
        $this->pendingLocalData = [];
        $this->pendingLocalBytes = 0;
        $this->channelScreen = [];
        $this->tunnelRecvPaused = false;
    }

    /**
     * Encode and send a tunnel-scoped binary frame (channel 0) to the hub.
     *
     * Used for HEARTBEAT and other non-client-scoped frames. Client-scoped DATA
     * uses {@see sendDataFrame()} so the channel id is preserved.
     *
     * Tunnel-scoped frames carry no channel of their own, so there is no local
     * producer to pause — but they still ride the same byte-ordered egress
     * gate as everything else: under saturation they queue behind the DATA
     * frames already parked (M2; previously a HEARTBEAT hitting a full buffer
     * was silently dropped, and Workerman's drop-on-full send made any such
     * "drop" a corruption point rather than a delay). A frame this gate
     * refuses means the tunnel itself is gone — observable via the warning.
     *
     * @param RelayFrameType $type    Frame type.
     * @param string         $payload Raw payload bytes (<= 65535).
     *
     * @return void
     *
     * @since 0.5.0
     */
    private function sendFrame(RelayFrameType $type, string $payload): void
    {
        // Tunnel-scoped frames carry no channel — channel id 0.
        if (!$this->sendTunnelFrame($type, 0, $payload)) {
            $this->logger->warning('RelayConsumer: tunnel-scoped frame dropped, tunnel not accepting', [
                'type' => $type->label(),
            ]);
        }
    }

    /**
     * Relay one client->hub DATA chunk through the tunnel egress gate.
     *
     * The channel id travels in the frame's `seq` field so the hub routes the
     * response back to the correct client.
     *
     * Back-pressure (M2, replaces the SV-2.3 send()-===false design): when
     * the tunnel's send buffer is saturated the chunk is PARKED in the FIFO
     * egress queue by {@see sendTunnelFrame()} — never offered to the full
     * buffer, so Workerman can never discard it — and the LOCAL connection
     * that produced the bytes is paused up front, so the source stops
     * generating more. All paused channels resume together from the ONE
     * always-armed tunnel drain handler ({@see handleTunnelDrained()}) once
     * the queue itself has flushed, which is why every paused channel id is
     * tracked in {@see $pausedForTunnelDrain} instead of in a per-call
     * callback (the tunnel has only one onBufferDrain slot).
     *
     * @param int    $channelId Owning channel id.
     * @param string $payload   Raw payload bytes (<= 65535).
     *
     * @return bool True if the chunk was sent or queued (byte-faithful either
     *              way); false only when the tunnel itself is gone — the
     *              caller may stop feeding and the reconnect path rebuilds.
     *
     * @since 0.5.0
     */
    private function sendDataFrame(int $channelId, string $payload): bool
    {
        $accepted = $this->sendTunnelFrame(RelayFrameType::DATA, $channelId, $payload);

        if ($accepted && $this->tunnelBufferFull) {
            $local = $this->localConnections[$channelId] ?? null;
            if ($local !== null) {
                $local->pauseRecv();
                $this->pausedForTunnelDrain[$channelId] = true;
            }
        }

        return $accepted;
    }

    /**
     * Close the hub tunnel connection (triggers the onClose reconnect path).
     *
     * @return void
     *
     * @since 0.5.0
     */
    private function closeTunnel(): void
    {
        $this->state = self::STATE_DISCONNECTED;
        if ($this->connection !== null) {
            $this->connection->close();
        }
    }

    /**
     * Log the relay session end with duration and reason.
     *
     * Guard clause: silently no-ops if the session was never started or if the
     * session-end log has already been emitted (e.g. onDisconnectedFrame called
     * closeTunnel which triggered handleDisconnect).
     *
     * @param string $reason Disconnect reason string.
     *
     * @return void
     */
    private function logSessionEnd(string $reason): void
    {
        if ($this->sessionStartTime === 0 || $this->sessionEndLogged) {
            return;
        }

        $durationNs = hrtime(true) - $this->sessionStartTime;
        $durationSeconds = $durationNs / 1_000_000_000.0;

        $this->logger->info('Relay session ended', [
            'relay_session_id' => $this->relaySessionId,
            'session_duration_seconds' => $durationSeconds,
            'disconnect_reason' => $reason,
        ]);

        $this->sessionEndLogged = true;
    }

    /**
     * Handle tunnel disconnection: clean up and schedule a reconnect.
     *
     * @return void
     *
     * @since 0.5.0
     */
    private function handleDisconnect(): void
    {
        // Log unexpected connection close (not initiated by hub DISCONNECTED frame).
        $this->logSessionEnd('connection_closed');

        $this->state = self::STATE_DISCONNECTED;
        $this->lastDisconnectTime = new \DateTimeImmutable();
        $this->connection = null;
        $this->recvBuffer = '';
        // M1: the liveness clock belongs to the DEAD tunnel — a fresh tunnel
        // must not inherit a stale stamp (it would reap instantly on its first
        // tick). Re-armed by the first inbound byte (onHubMessage).
        $this->lastTunnelInboundAt = null;
        // Abandon any in-flight chunked-request assemblies — their tunnel is gone.
        $this->requestAccumulators = [];
        // M2: the parked egress queue, local backlogs, parked file streams and
        // the recv-pause mirror all belong to the DEAD tunnel — release them
        // (fclose parked handles, drop unflushed frames, clear the pause flag so
        // the next tunnel starts unpaused) instead of leaking across reconnects.
        $this->resetTunnelFlowControl();

        // F-1b: the deadline belongs to the DEAD tunnel; never leave an armed
        // alarm to bite the next one (re-arm happens in the onConnect closure).
        $this->cancelHelloAckDeadline();

        if ($this->heartbeatTimer !== null) {
            Timer::del($this->heartbeatTimer);
            $this->heartbeatTimer = null;
        }

        $this->closeAllLocalConnections();

        // Surface the down state (with lastDisconnectTime) before deciding on a
        // reconnect, so the admin health panel reflects the disconnect even if
        // the consumer is stopping and will not reconnect.
        $this->writeRelayState();

        if (!$this->running) {
            return;
        }

        $this->reconnectAttempts++;
        $this->scheduleReconnect();
    }

    /**
     * Schedule a reconnection attempt.
     *
     * @return void
     *
     * @since 0.5.0
     */
    private function scheduleReconnect(): void
    {
        if (!$this->running) {
            return;
        }

        if ($this->reconnectTimer !== null) {
            return;
        }

        // Exponential backoff: base_delay * 2^attempts, capped at maxDelay
        $baseDelay = $this->config->reconnectDelay;
        $maxDelay = $this->config->reconnectMaxDelay;
        $jitterFactor = $this->config->reconnectJitterFactor;
        $attempts = $this->reconnectAttempts;

        $exponentialDelay = min($baseDelay * (2 ** $attempts), $maxDelay);
        // Apply ±jitterFactor as a multiplier (e.g., 0.3 → 0.7 to 1.3)
        $jitterMultiplier = 1 + $jitterFactor * (((mt_rand() / mt_getrandmax()) * 2) - 1);
        $delay = $exponentialDelay * $jitterMultiplier;

        $this->logger->info('RelayConsumer scheduling reconnect', [
            'delay' => round($delay, 2),
            'attempts' => $attempts,
            'base_delay' => $baseDelay,
            'max_delay' => $maxDelay,
            'jitter_factor' => $jitterFactor,
        ]);

        // Persist the not-connected state + attempt count (and any recorded
        // connect-failure reason) so the admin health panel can show why the
        // tunnel is down / retrying.
        $this->writeRelayState();

        try {
            // One-shot ($persistent = false): Workerman timers REPEAT by
            // default, and this callback nulls $this->reconnectTimer so the
            // repeating timer could never be deleted — every reconnect ever
            // scheduled kept firing connect() forever at its original delay,
            // silently replacing a healthy tunnel (~10s flap per orphaned
            // timer, worse as they accumulated across disconnects).
            $this->reconnectTimer = Timer::add($delay, function (): void {
                $this->reconnectTimer = null;
                if ($this->running) {
                    $this->connect();
                }
            }, [], false);
        } catch (Throwable $e) {
            // Workerman Timer unavailable (e.g. outside the event loop). Without
            // a loop there is nothing to reconnect to; skip silently.
            $this->reconnectTimer = null;
            $this->logger->debug('RelayConsumer: reconnect timer unavailable', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Arm (exactly once, replacing any stale arming) the HELLO_ACK deadline
     * for the tunnel that just sent its HELLO. F-1b/A3 belt layer 3.
     */
    private function armHelloAckDeadline(): void
    {
        $this->cancelHelloAckDeadline();

        $timerId = $this->scheduleHelloAckTimer(self::HELLO_ACK_TIMEOUT_SECONDS);
        if ($timerId !== null) {
            $this->helloAckTimer = $timerId;
        }
    }

    /**
     * Timer seam: one-shot alarm that enforces the HELLO_ACK deadline. The
     * class is final — no test overrides this seam. The arm wiring is pinned
     * structurally by the source scan in
     * RelayConsumerTest::testHelloAckDeadlineWiringIsPinned() and
     * behaviorally through the public enforce seam below, which tests call
     * directly without a running event loop (the Workerman Timer facade only
     * works inside a worker, same constraint the reconnect-scheduling arm
     * above already accepts).
     */
    protected function scheduleHelloAckTimer(float $delaySeconds): ?int
    {
        try {
            /** @var int $timerId */
            $timerId = Timer::add($delaySeconds, function (): void {
                $this->enforceHelloAckDeadline();
            }, [], false);

            return $timerId;
        } catch (Throwable $e) {
            // No loop → no live tunnel either; the deadline is a belt, and a
            // belt that cannot fasten must never be the reason startup fails.
            $this->logger->debug('RelayConsumer: HELLO_ACK deadline scheduling unavailable; continuing unarmed', [
                'error' => $e->getMessage(),
            ]);

            return null;
        }
    }

    /**
     * Cancel the HELLO_ACK deadline: the tunnel went active, died, or the
     * consumer is stopping. Field clears FIRST — an already-fired or
     * unrunnable alarm is equally gone; only the deletion is opportunistic.
     */
    private function cancelHelloAckDeadline(): void
    {
        if ($this->helloAckTimer === null) {
            return;
        }

        $timerId = $this->helloAckTimer;
        $this->helloAckTimer = null;

        try {
            Timer::del($timerId);
        } catch (Throwable $e) {
            $this->logger->debug('RelayConsumer: HELLO_ACK deadline deletion skipped', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Enforce the HELLO_ACK deadline: still stuck in HANDSHAKING (HELLO sent,
     * no ACK) means the transport lied about being usable — tear it down
     * VISIBLY; closeTunnel → onClose → handleDisconnect runs the bounded
     * reconnect ladder. Void once active or already gone. Public for direct
     * invocation from tests, mirroring {@see self::checkTunnelLiveness()}.
     */
    public function enforceHelloAckDeadline(): bool
    {
        $this->helloAckTimer = null;

        if ($this->state !== self::STATE_HANDSHAKING) {
            return false;
        }

        $this->logger->warning(
            'RelayConsumer: no HELLO_ACK after sending HELLO; tearing tunnel down and reconnecting',
            ['timeout_seconds' => self::HELLO_ACK_TIMEOUT_SECONDS]
        );
        $this->closeTunnel();

        return true;
    }

    /**
     * M1 (asphp review): read-side liveness watchdog for the relay tunnel.
     *
     * Before this cure the tunnel had NO inbound liveness check at all:
     * HEARTBEAT frames are fire-and-forget, a failed tunnel-scoped send only
     * warns, and the count=1 relay worker kept stamping {@see writeRelayState()}
     * healthy on every heartbeat tick while frames vanished into a one-way
     * blackhole (the NAT idle-expiry case this relay exists to serve). Death
     * detection depended solely on saturating the 16 MiB egress cap, and the
     * configured {@see RelayConfig::$pingTimeout} knob had zero consumers.
     *
     * Semantics (measured against the hub side, which is why the threshold is
     * interval + timeout and NOT the bare timeout): the hub master does not
     * reply to our HEARTBEAT frames (its Tunnel::onHeartbeat only touches its
     * own bookkeeping) — on a healthy idle tunnel the inbound clock is moved
     * ONLY by the hub's own keepalive sweep, once per heartbeat cycle. A bare
     * timeout of 10s against a 30s cycle would therefore reap perfectly live
     * tunnels every sweep. The limit is thus ONE full heartbeat cycle plus the
     * configured grace: silence beyond it can only mean the peer stopped
     * talking (or the socket is one-way dead), which is exactly a zombie.
     *
     * Reap path = {@see closeTunnel()}: Workerman fires the tunnel's onClose →
     * {@see handleDisconnect()}, which runs the full teardown (flow-control
     * reset, local-connection close, down-state persist) and arms the
     * exponential-backoff reconnect ladder. Any inbound byte clears the clock
     * ({@see onHubMessage()}).
     *
     * @param float|null $nowHrtime Test seam: monotonic seconds to compare
     *                              against (defaults to hrtime() now).
     *
     * @return bool True when the tunnel was declared dead and closed.
     */
    public function checkTunnelLiveness(?float $nowHrtime = null): bool
    {
        $timeout = $this->config->pingTimeout;
        if ($timeout < 1 || $this->state !== self::STATE_ACTIVE || $this->lastTunnelInboundAt === null) {
            return false;
        }

        $now = $nowHrtime ?? (hrtime(true) / 1_000_000_000.0);
        $limit = $this->config->pingInterval + $timeout;
        $silence = $now - $this->lastTunnelInboundAt;
        if ($silence <= $limit) {
            return false;
        }

        $this->logger->warning('RelayConsumer: tunnel inbound silence exceeded the liveness limit — reaping zombie', [
            'silent_seconds' => round($silence, 1),
            'limit_seconds' => $limit,
            'ping_interval' => $this->config->pingInterval,
            'ping_timeout' => $timeout,
        ]);
        $this->closeTunnel();

        return true;
    }

    /**
     * Start the heartbeat timer that periodically sends HEARTBEAT frames.
     *
     * @return void
     *
     * @since 0.5.0
     */
    private function startHeartbeatTimer(): void
    {
        if ($this->heartbeatTimer !== null) {
            Timer::del($this->heartbeatTimer);
            $this->heartbeatTimer = null;
        }

        $interval = $this->config->pingInterval;
        // Arm-interval firewall — see MAX_ARMABLE_TIMER_SECONDS for the why.
        $interval = min($interval, self::MAX_ARMABLE_TIMER_SECONDS);

        try {
            $this->heartbeatTimer = Timer::add($interval, function (): void {
                // M1: read-side liveness watchdog, riding the same cadence as
                // the keepalive itself. A zombie tunnel (NAT idle-expiry — the
                // exact case this relay serves) swallows our fire-and-forget
                // frames forever while the write side stays error-free; only
                // the inbound clock can see it. If the sweep reaps, stop the
                // tick here: handleDisconnect already persisted the down state.
                if ($this->checkTunnelLiveness()) {
                    return;
                }

                $this->sendFrame(RelayFrameType::HEARTBEAT, '');
                // S40: refresh the persisted snapshot on the same cadence the
                // state file advertises as `staleAfterSeconds`. Without a
                // periodic write the file would only ever be stamped at
                // HELLO_ACK, so a long-lived healthy tunnel would look stale to
                // the readers' staleness gate — and, conversely, a fork killed
                // mid-session could never be distinguished from a quiet one.
                $this->writeRelayState();
            });
        } catch (Throwable $e) {
            // Workerman Timer unavailable (e.g. outside the event loop / unit
            // tests). The tunnel still works; only periodic heartbeats are
            // skipped until a real loop is running.
            $this->heartbeatTimer = null;
            $this->logger->debug('RelayConsumer: heartbeat timer unavailable', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Decode a JSON frame payload into an associative array (empty on failure).
     *
     * @param string $payload JSON payload bytes.
     *
     * @return array<string, mixed>
     *
     * @since 0.5.0
     */
    private function decodeJsonPayload(string $payload): array
    {
        if ($payload === '') {
            return [];
        }

        try {
            // DECODE-ADOPT (wave-5): shared inbound seam at the site's existing
            // depth-8 ceiling. Malformed -> null -> empty array (identical to the
            // historical throw+catch answer); over-depth rethrows JsonException
            // and lands in the SAME catch below — zero observable change, one
            // fewer hand-rolled decode.
            /** @var mixed $decoded */
            $decoded = Json::decodeInbound($payload, 8);
        } catch (Throwable) {
            return [];
        }

        return is_array($decoded) ? $decoded : [];
    }
}
