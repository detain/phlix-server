<?php

/**
 * Phlix media server component: WebSocket.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Server\WebSocket;

use Workerman\Worker;
use Workerman\Connection\TcpConnection;
use Workerman\Protocols\Http\Request;
use Phlix\Admin\SettingsRepository;
use Phlix\Auth\AuthManager;
use Phlix\Auth\CookiePolicy;
use Phlix\Common\Http\TrustedProxyResolver;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Logger\LogChannels;
use Phlix\Common\RateLimit\RateLimiterInterface;
use Phlix\Server\Http\Controllers\AuthController;
use Phlix\Server\WebSocket\SyncPlay\JoinPasswordThrottle;
use Phlix\Session\SyncPlay\SyncPlayManager;
use Phlix\Stats\Metrics\MetricsCollector;

/**
 * WebSocket server implementation for real-time communication.
 *
 * This class manages the Workerman-based WebSocket server, handling
 * client connections, message routing, and connection lifecycle events.
 *
 * @author Phlix Media Server Team
 * @version 1.0.0
 * @description WebSocket server using Workerman for real-time bidirectional communication.
 * @see Connection For WebSocket connection representation
 * @see MessageHandler For message routing
 * @see ConnectionPool For connection management
 */
class WebSocketServer
{
    /**
     * Liveness heartbeat cadence for the listening WS worker (S-server-once-27).
     *
     * The WS worker is best-effort by design (start.php's setup catch: "The WS
     * worker is best-effort; never block the HTTP server"), so a persistent
     * listener failure was invisible to every shipped probe: compose/k8s hit
     * `GET /health`, which only proves the HTTP fleet is alive. The heartbeat
     * lets the HTTP workers answer "is the :8097 listener's own process loop
     * still running?" from a cheap file read — see {@see self::isLivenessFresh()}.
     *
     * @since 1.0.x (S-server-once-27)
     */
    public const LIVENESS_HEARTBEAT_SECONDS = 5;

    /**
     * How long a heartbeat may go unwritten before the listener counts as down.
     *
     * Three heartbeat periods' worth of grace: one missed tick is tolerable
     * (loop jitter), a second consecutive miss is already suspicious, and by
     * the third the worker is treated as dead. A crash loops back into this
     * window; Workerman's master respawn re-runs onStart, which writes a fresh
     * stamp, so recovery is self-healing with no cross-process handshake.
     *
     * @since 1.0.x (S-server-once-27)
     */
    public const LIVENESS_STALE_SECONDS = 15;

    /**
     * Env override for the stamp path (tests, custom volumes). Empty counts as unset.
     *
     * @since 1.0.x (S-server-once-27)
     */
    public const LIVENESS_FILE_ENV = 'PHLIX_WS_LIVENESS_FILE';

    /** @var Worker The underlying Workerman worker instance */
    private Worker $worker;

    /** @var MessageHandler Handles incoming WebSocket messages */
    private MessageHandler $handler;

    /** @var ConnectionPool Manages active WebSocket connections */
    private ConnectionPool $connections;

    /** @var SyncPlayManager|null SyncPlay manager for group state */
    private ?SyncPlayManager $syncPlayManager = null;

    /** @var array<string, mixed> Server configuration */
    private array $config;

    /** @var MetricsCollector|null Metrics collector for connection tracking */
    private ?MetricsCollector $metrics = null;

    /**
     * Handshake-stage authenticator, or null when no JWT secret is configured.
     *
     * When a `jwt_secret` is present in the config this is a
     * {@see SyncPlayAuthMiddleware} with auth REQUIRED — token-less/invalid
     * handshakes are rejected. When null (no secret — dev) connections are
     * allowed anonymously (SV-4.7 Gap 2/3).
     *
     * @var SyncPlayAuthMiddleware|null
     */
    private ?SyncPlayAuthMiddleware $authMiddleware = null;

    /**
     * Per-surface connect-rate limiter for the `:8097` WS worker (SV-4.15(h));
     * the worker-local in-memory
     * {@see \Phlix\Common\RateLimit\RateLimitProfiles::WS_CONNECT} instance in the
     * resident `start.php` path. Null when unset (all direct-construction call
     * sites and tests) — the connect hook then applies no throttling.
     *
     * In-memory is already GLOBAL here: the :8097 WS worker runs `count=1`, so
     * per-worker == server-wide. A trip is enforced INLINE (there is no HTTP
     * response after the WS-upgrade hook, so the central 429 mapping cannot
     * apply): the connection is removed from the pool and closed, and the hook
     * returns WITHOUT throwing (a throw out of onWebSocketConnect triggers
     * Workerman's `Worker::stopAll()`, killing the worker).
     *
     * @var RateLimiterInterface|null
     */
    private ?RateLimiterInterface $wsConnectLimiter = null;

    /**
     * Trusted-proxy-aware client-IP resolver for the WS-connect limiter key
     * (SV-4.15 MEDIUM). Lazily built once per worker (immutable config, not
     * request state). See {@see onWebSocketConnect()} for why the TCP peer alone
     * is useless behind the loopback HAProxy front.
     *
     * @var TrustedProxyResolver|null
     */
    private ?TrustedProxyResolver $trustedProxyResolver = null;

    /**
     * Connection IDs for which an S2 metrics record was actually OPENED — i.e.
     * the WebSocket handshake completed and {@see onWebSocketConnect()} called
     * {@see MetricsCollector::openConnection()} with the resolved client IP.
     *
     * {@see onConnect()} fires at TCP-accept for EVERY socket, including bare-TCP
     * peers that never upgrade to WebSocket (HAProxy `:8097` health checks, port
     * scanners, aborted handshakes). Those are pooled but get NO metrics record.
     * {@see onClose()} and the {@see touchActiveConnections()} timer must
     * therefore gate their `touchConnection()` calls on membership here: touching
     * a never-opened id would make {@see MetricsRegistry::touchConnection()}'s
     * `!isset` fallback INVENT a phantom `kind => 'http'`, `remote_ip => null`
     * row under this WS worker's namespaced `worker_id` — the regression from
     * commit 882a8f06, which moved the open from {@see onConnect()} (always ran)
     * to {@see onWebSocketConnect()} (only after upgrade).
     *
     * Bounded by live connections: an id is added when its record is opened and
     * removed on close/reject, mirroring the {@see ConnectionPool} lifecycle — no
     * unbounded growth in the resident worker.
     *
     * @var array<string, true>
     */
    private array $openedConnectionIds = [];

    /**
     * Creates a new WebSocket server instance.
     *
     * @param array<string, mixed> $config Server configuration with 'host' and 'port' keys
     * @param MessageHandler|null $handler Optional message handler (for SP1 singletons)
     * @param Worker|null $worker Optional pre-created listening worker to attach
     *        the connection-lifecycle callbacks to. In the resident `start.php`
     *        path this MUST be the same worker that actually accepts connections
     *        on :8097 — otherwise the callbacks (and, critically, the pong
     *        handler the Websocket protocol resolves via
     *        `$connection->worker->onWebSocketPong`) bind to a throwaway worker
     *        that never listens, so the pool is never populated and half-open
     *        detection (S-F28) cannot function. When null, the server owns a
     *        freshly created worker (standalone / test / {@see run()} path).
     * @param AuthManager|null $authManager Optional HTTP-parity liveness seam
     *        forwarded to the handshake authenticator (M35): the resident
     *        `start.php` path passes the container's AuthManager so a disabled,
     *        deleted, or revocation-watermarked account's otherwise-valid access
     *        token is refused at the handshake — the same law every HTTP request
     *        passes. Null (direct construction, tests, dev) keeps the
     *        crypto + access-type law only.
     * @param SettingsRepository|null $queryTokenSettings Admin-row store for
     *        the query-carrier gate's tier-2 read (`auth.ws_query_token`, the
     *        2026-11-10 wiring): the resident `start.php` path passes the
     *        container's repository so an admin flip lands on the very next
     *        query handshake without a restart. Null (standalone, tests, the
     *        CP-008 real-socket harness) keeps the row tier unavailable — the
     *        PHASE B shipped default (deny) answers, byte-ident to the
     *        pre-wiring posture.
     *
     * @example
     * ```php
     * $server = new WebSocketServer([
     *     'host' => '0.0.0.0',
     *     'port' => 8097,
     * ]);
     * $server->run();
     * ```
     */
    public function __construct(
        array $config,
        ?MessageHandler $handler = null,
        ?Worker $worker = null,
        ?AuthManager $authManager = null,
        ?SettingsRepository $queryTokenSettings = null
    ) {
        $this->config = $config;
        $this->connections = ConnectionPool::getInstance();
        $this->handler = $handler ?? new MessageHandler($this->connections);

        // SV-4.7: build the handshake-stage authenticator when a JWT secret is
        // configured. With a secret, auth is REQUIRED (token-less/invalid
        // handshakes are rejected); with no secret the middleware stays null and
        // connections are allowed anonymously (dev).
        $jwtSecret = $this->config['jwt_secret'] ?? null;
        if (is_string($jwtSecret) && $jwtSecret !== '') {
            // CP-007/CP-024 + the 2026-11-10 admin-control wiring: the config
            // surface contributes ONLY the env tier (PHLIX_WS_QUERY_TOKEN via
            // websocket.query_token). An absent, empty or non-string value is
            // operator SILENCE — never a synthesized 'deny' string — so the
            // middleware's resolver (env > admin row auth.ws_query_token >
            // PHASE B default deny, {@see QueryTokenGatePolicy}) can hear the
            // admin tier. The row store arrives via $queryTokenSettings;
            // null (standalone/test boots) keeps the shipped PHASE B default
            // the answer, byte-ident to the pre-wiring posture.
            $queryTokenEnv = $this->config['query_token'] ?? null;
            $this->authMiddleware = new SyncPlayAuthMiddleware(
                $jwtSecret,
                true,
                $authManager,
                is_string($queryTokenEnv) && $queryTokenEnv !== '' ? $queryTokenEnv : null,
                $queryTokenSettings,
            );
        }

        if ($worker !== null) {
            // Resident path (start.php): attach to the ACTUAL listening worker.
            // The caller owns onWorkerStart (it builds the per-worker container
            // and invokes onStart() itself), so we do NOT overwrite it here — we
            // only bind the connection-lifecycle callbacks onto the real listener.
            $this->worker = $worker;
        } else {
            // Standalone path (tests / run()): own the worker
            // fully, including its onWorkerStart lifecycle.
            $host = $config['host'] ?? '0.0.0.0';
            $port = $config['port'] ?? 8097;
            $hostStr = is_string($host) ? $host : '0.0.0.0';
            $portStr = is_numeric($port) ? (string)(int)$port : '8097';

            $this->worker = new Worker("websocket://{$hostStr}:{$portStr}");
            $this->worker->onWorkerStart = [$this, 'onStart'];
        }

        $this->bindConnectionCallbacks();
    }

    /**
     * Bind the connection-lifecycle callbacks onto the listening worker.
     *
     * Workerman reads these at runtime off the ACCEPTING worker
     * (`$connection->worker`): onConnect populates the pool, onMessage routes to
     * the handler, onClose reaps, and — the S-F28 load-bearing one —
     * onWebSocketPong is resolved by the Websocket protocol as
     * `$connection->worker->onWebSocketPong` to clear the outstanding-ping count.
     * They MUST live on the same worker that accepts connections; see the
     * constructor for why the resident path injects that worker rather than
     * letting this class create its own (which, being built after Worker::runAll()
     * inside a forked child, would never listen).
     *
     * onWebSocketPong is a dynamic Workerman worker callback (Worker is
     * #[AllowDynamicProperties]).
     *
     * @return void
     */
    private function bindConnectionCallbacks(): void
    {
        $this->worker->onConnect = [$this, 'onConnect'];
        $this->worker->onMessage = [$this, 'onMessage'];
        $this->worker->onClose = [$this, 'onClose'];
        $this->worker->onError = [$this, 'onError'];
        // SV-4.7: authenticate at the WS-HANDSHAKE stage (not TCP-accept). The
        // Websocket protocol resolves this off the accepting worker
        // (`$connection->worker->onWebSocketConnect`) and passes the parsed
        // upgrade Request whose query string (`?token=`) is populated — unlike
        // onConnect's $_GET at TCP-accept.
        $this->worker->onWebSocketConnect = [$this, 'onWebSocketConnect'];
        /**
         * @psalm-suppress UndefinedPropertyAssignment `onWebSocketPong` is a real
         *   Workerman callback slot — the protocol resolves it as
         *   `$connection->worker->onWebSocketPong` in
         *   vendor/workerman/workerman/src/Protocols/Websocket.php:215 — but Worker
         *   does not declare the property, so no static analyser can see it.
         *
         * No PHPStan ignore accompanies this: phpstan 2.3.1 (the version the CI
         * gate resolved to in the 2026-10 lock churn) reports nothing on this
         * line — the property-not-found rule no longer fires here — so the
         * "phpstan-ignore property.notFound" trailing comment that 2.2.5
         * required became an `ignore.unmatchedIdentifier` violation and reddened
         * the gate. (Had an ignore still been needed, it would belong on THIS
         * line as a trailing comment, not as a "phpstan-ignore-next-line" tag
         * inside this docblock: PHPStan resolves "next line" relative to the
         * tag's own line, so inside a multi-line docblock it lands on a comment
         * line and reports `ignore.unmatchedLine` instead. And note this whole
         * paragraph: phpstan parses "phpstan-ignore" annotations even inside
         * docblocks, so naming one in prose requires dropping the at-sign.)
         */
        $this->worker->onWebSocketPong = [$this, 'onWebSocketPong'];
    }

    /**
     * The underlying listening worker these callbacks/timers are bound to.
     *
     * Exposed so callers (and the dual-entrypoint regression test) can assert
     * that the callback surface — especially onWebSocketPong — is attached to the
     * same worker instance that accepts connections.
     *
     * @return Worker The Workerman worker this server is wired to.
     */
    public function getWorker(): Worker
    {
        return $this->worker;
    }

    /**
     * Resolve the cross-process liveness stamp path (S-server-once-27).
     *
     * Precedence **env > repo `var/`**, mirroring {@see \Phlix\Config\JobQueuePaths}
     * (empty-string env counts as unset). The default lands under the repo's
     * `var/` tree, which the shipped systemd unit already grants as a
     * `ReadWritePaths=` entry and the Docker image already mounts writable —
     * no new unit/runtime grants are needed for the heartbeat. Both the writer
     * (this class, inside the WS worker) and the reader (`GET /readiness`,
     * inside an HTTP worker) call the SAME resolver, so the path can never
     * drift apart between the two processes.
     *
     * @since 1.0.x (S-server-once-27)
     */
    public static function livenessFilePath(): string
    {
        $env = getenv(self::LIVENESS_FILE_ENV);
        if (is_string($env) && trim($env) !== '') {
            return rtrim(trim($env), '/');
        }

        return dirname(__DIR__, 3) . '/var/ws-liveness';
    }

    /**
     * Write the current liveness heartbeat atomically (S-server-once-27).
     *
     * tmp + rename, the estate's cross-process visibility idiom
     * (MaintenanceHeartbeat precedent): a reader can never observe a torn
     * write. Called once from onStart and then every
     * {@see self::LIVENESS_HEARTBEAT_SECONDS} from a Timer INSIDE the WS
     * worker, so the stamp's freshness is a direct witness that the worker
     * process that owns the :8097 listener is still running its event loop —
     * a wedged or dead worker stops refreshing it.
     *
     * @return bool Whether the stamp is now current. Failure is non-fatal by
     *               design (a read-only volume must not kill the WS server);
     *               it simply leaves the readiness signal reporting the
     *               listener down once the previous stamp ages out.
     *
     * @since 1.0.x (S-server-once-27)
     */
    public static function writeLivenessStamp(?string $path = null): bool
    {
        $path ??= self::livenessFilePath();
        $dir = dirname($path);
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return false;
        }

        $tmp = $dir . '/' . basename($path) . '.' . getmypid() . '.tmp';
        if (@file_put_contents($tmp, (string) time()) === false) {
            return false;
        }

        return @rename($tmp, $path);
    }

    /**
     * Is the WebSocket listener's heartbeat current? (S-server-once-27)
     *
     * Reader side, cheap enough for a probe loop: one small local-file stat +
     * read. Missing, unreadable, or non-positive stamps count as DOWN; an
     * age within {@see self::LIVENESS_STALE_SECONDS} counts as UP.
     *
     * @param int|null $now      Injected clock (seconds since epoch) for tests.
     * @param int|null $window   Injected staleness bound in seconds for tests.
     * @param string|null $path  Injected stamp path for tests.
     *
     * @since 1.0.x (S-server-once-27)
     */
    public static function isLivenessFresh(?int $now = null, ?int $window = null, ?string $path = null): bool
    {
        $path ??= self::livenessFilePath();
        $contents = @file_get_contents($path);
        if (!is_string($contents) || !preg_match('/\A[1-9][0-9]*\z/', $contents)) {
            return false;
        }

        $age = ($now ?? time()) - (int) $contents;

        return $age <= ($window ?? self::LIVENESS_STALE_SECONDS);
    }

    /**
     * Arm the liveness heartbeat on this server's worker (S-server-once-27).
     *
     * Writes the stamp immediately (the moment the listener's worker has
     * started is exactly the moment "listening" became true), then rewrites it
     * every {@see self::LIVENESS_HEARTBEAT_SECONDS} via Timer so a later hang
     * or crash goes stale, and chains an onWorkerStop that UNLINKS the stamp
     * so an operator-initiated stop of the WS listener flips readiness
     * immediately instead of after the grace window. Any stop handler already
     * assigned is preserved and invoked first, mirroring
     * {@see \Phlix\Common\Database\ConnectionPool::armWorkerStopCleanup()}.
     */
    private function armLivenessHeartbeat(): void
    {
        $path = self::livenessFilePath();
        self::writeLivenessStamp($path);

        if (class_exists(\Workerman\Timer::class)) {
            \Workerman\Timer::add(self::LIVENESS_HEARTBEAT_SECONDS, static function () use ($path): void {
                self::writeLivenessStamp($path);
            });
        }

        $previous = $this->worker->onWorkerStop;
        $this->worker->onWorkerStop = static function (Worker $w) use ($previous, $path): void {
            if (is_callable($previous)) {
                $previous($w);
            }
            @unlink($path);
        };
    }

    /**
     * Called when the worker process starts.
     *
     * Initializes logging and starts the connection cleanup timer.
     *
     * @return void
     */
    public function onStart(): void
    {
        $host = $this->config['host'] ?? '0.0.0.0';
        $port = $this->config['port'] ?? 8097;
        $logger = LoggerFactory::get(LogChannels::WEBSOCKET);
        $logger->info('WebSocket server started', [
            'host' => is_string($host) ? $host : '0.0.0.0',
            'port' => is_numeric($port) ? (int)$port : 8097,
        ]);

        // S-server-once-27: cross-process liveness heartbeat. This runs inside
        // the worker that OWNS the listening socket (resident path: start.php
        // calls onStart from the WS worker's onWorkerStart; standalone path:
        // it is the onWorkerStart callback), so stamp freshness witnesses the
        // listener's own process loop. See armLivenessHeartbeat().
        $this->armLivenessHeartbeat();

        $staleConnectionTimeoutRaw = $this->config['stale_connection_timeout'] ?? 300;
        $staleConnectionTimeout = is_numeric($staleConnectionTimeoutRaw) ? (int) $staleConnectionTimeoutRaw : 300;

        $staleGroupTimeoutRaw = $this->config['stale_group_timeout'] ?? 3600;
        $staleGroupTimeout = is_numeric($staleGroupTimeoutRaw) ? (int) $staleGroupTimeoutRaw : 3600;

        // Start cleanup timer for stale connections (every 60 seconds).
        // M2: routed through the server's finalizing reap (reapConnection) —
        // the pool-level sweep bypassed the R16-02 teardown arm; see
        // reapStaleConnections().
        if (class_exists(\Workerman\Timer::class)) {
            \Workerman\Timer::add(60, function () use ($staleConnectionTimeout): void {
                $this->reapStaleConnections($staleConnectionTimeout);
            });

            // Start cleanup timer for stale SyncPlay groups (every 5 minutes)
            $syncPlayManager = $this->syncPlayManager;
            if ($syncPlayManager !== null) {
                \Workerman\Timer::add(300, function () use ($syncPlayManager, $staleGroupTimeout): void {
                    $removed = $syncPlayManager->cleanupStaleGroups($staleGroupTimeout);
                    if ($removed > 0) {
                        $logger = LoggerFactory::get(LogChannels::WEBSOCKET);
                        $logger->info('Cleaned up stale SyncPlay groups', [
                            'removed' => $removed,
                        ]);
                    }
                });
            }

            // S-F28: application-level ping timer. Each tick pings every live
            // connection and reaps any whose peer has not answered within the
            // non-response limit — this detects half-open sockets that the
            // receive-side-only stale-connection reaper cannot see.
            //
            // Reap latency: a silently-gone peer is reaped on the sweep that
            // OBSERVES pendingPings >= limit, which is the (limit + 1)th sweep
            // (each of the first `limit` sweeps only increments the counter). So
            // with the defaults (interval 30s, limit 2) a dead peer is reaped
            // after ~(limit + 1) x interval ≈ 90s, not ~2x.
            $pingIntervalRaw = $this->config['ping_interval'] ?? 30;
            $pingInterval = is_numeric($pingIntervalRaw) ? (int) $pingIntervalRaw : 30;
            if ($pingInterval < 1) {
                $pingInterval = 30;
            }

            $pingLimitRaw = $this->config['ping_not_response_limit'] ?? 2;
            $pingLimit = is_numeric($pingLimitRaw) ? (int) $pingLimitRaw : 2;
            if ($pingLimit < 1) {
                $pingLimit = 2;
            }

            \Workerman\Timer::add($pingInterval, function () use ($pingLimit): void {
                $this->pingConnections($pingLimit);
            });
        }
    }

    /**
     * Notify and reap connections that have been idle past the given maximum.
     *
     * M2 (asphp review): this sweep used to live in ConnectionPool, which
     * closed stale wrappers with sendMessage + close + remove() directly —
     * bypassing the R16-02 teardown arm. Workerman's close() DEFERS destroy()
     * (and with it onClose) while the send buffer still holds bytes, and once
     * remove() has un-pooled the wrapper, a late onClose finds no pool entry,
     * so SyncPlay vacate and the final metrics touch were silently skipped:
     * the idle member lingered in its group as a ghost until the hourly
     * stale-group cleanup, and its opened-connection marker leaked forever.
     * The sweep therefore belongs to the SERVER, whose reapConnection is the
     * single finalizing close path (same shape as the ping sweep's reap).
     *
     * Wire-identical to the old pool sweep: each stale peer receives the same
     * `timeout` message immediately before its socket closes; the strict
     * greater-than idle boundary is unchanged.
     *
     * Clock domain (review server__asphp, INFO-SERVER-01): both sides of the
     * idle comparison are wall-clock — this sweep's time() versus the
     * unix-second stamp Connection records on activity. The domain is part of
     * the interface: ConnectionInterface::getLastActivity() is declared to
     * return unix seconds. A backward NTP step longer than the idle threshold
     * can therefore make live sockets look stale (they are reaped; clients
     * reconnect, and the count-based ping sweep keeps liveness honest within
     * ~(limit + 1) x interval seconds regardless of the clock); a forward step
     * merely delays the reap. Moving the pair to hrtime(true) would remove the
     * skew but relocate the unit contract, so the sensitivity is disclosed
     * here rather than silently accepted or unilaterally changed.
     *
     * @param int $maxIdleTime Maximum idle time in seconds (timer default: 300).
     * @return void
     */
    public function reapStaleConnections(int $maxIdleTime): void
    {
        $now = time();

        // all() hands back a snapshot copy, so reaping (which mutates the pool)
        // during iteration is safe — same pattern as pingConnections().
        foreach ($this->connections->all() as $wsConnection) {
            if (!$wsConnection instanceof Connection) {
                continue;
            }

            if ($now - $wsConnection->getLastActivity() <= $maxIdleTime) {
                continue;
            }

            // auth-036: constant instead of the bare literal — wire bytes
            // unchanged (WebSocketEvents::TIMEOUT === 'timeout'; the reap
            // teardown test pins the frame on the wire).
            $wsConnection->sendMessage(WebSocketEvents::TIMEOUT, ['message' => 'Connection timed out']);
            $this->reapConnection($wsConnection);
        }
    }

    /**
     * Ping every live connection and reap those whose peer has stopped answering.
     *
     * Armed on a periodic timer by {@see onStart()}. A connection that has not
     * answered {@see $notRespondedLimit} consecutive pings is treated as a
     * half-open socket and closed + removed from the pool; every other
     * connection is pinged (incrementing its outstanding-ping count until a pong
     * resets it via {@see onWebSocketPong()}).
     *
     * auth-025 (live revalidation): before a connection is pinged, an
     * authenticated socket that was admitted through the auth middleware is
     * re-validated through the SAME seam the handshake uses
     * ({@see SyncPlayAuthMiddleware::revalidateConnection()} →
     * AuthManager::validateAccessToken, 5s-cached account state). A revoked,
     * disabled, or deleted identity sees its socket force-closed on the next
     * tick (worst case 30s + 5s) with the STANDARD reaper teardown — close +
     * pool removal + SyncPlay vacate + final metrics touch — via the same
     * reapConnection() path the half-open sweep uses; no new wire vocabulary.
     * Sockets not admitted through this middleware (no stashed credential) and
     * dev/anonymous connections are untouched, exactly as before the cure.
     *
     * @param int $notRespondedLimit Outstanding-ping count at which a connection
     *                               is considered dead and reaped.
     * @return void
     */
    public function pingConnections(int $notRespondedLimit): void
    {
        foreach ($this->connections->all() as $wsConnection) {
            if (!$wsConnection instanceof Connection) {
                continue;
            }

            if ($wsConnection->getPendingPings() >= $notRespondedLimit) {
                // Half-open socket: pings went unanswered past the limit. Reap it.
                $this->reapConnection($wsConnection);
                continue;
            }

            // auth-025: authorization is not handshake-frozen on :8097. The
            // account-liveness check rides the existing ping tick.
            if (
                $this->authMiddleware !== null
                && $wsConnection->isAuthenticated()
                && !$this->authMiddleware->revalidateConnection($wsConnection)
            ) {
                LoggerFactory::get(LogChannels::WEBSOCKET)->warning(
                    'WebSocket live-revalidation refused: connection reaped',
                    [
                        'connection_id' => $wsConnection->getId(),
                        'user_id' => $wsConnection->getUserId(),
                    ]
                );
                $this->reapConnection($wsConnection);
                continue;
            }

            $wsConnection->ping();
        }
    }

    /**
     * Close and un-pool a connection that the ping sweep declared dead.
     *
     * R16-02: the teardown side effects (SyncPlay vacate + final metrics touch)
     * are completed SYNCHRONOUSLY BEFORE close/remove, because Workerman's
     * {@see TcpConnection::close()} DEFERS {@see TcpConnection::destroy()} — and
     * with it the worker's onClose callback — while its sendBuffer still holds
     * bytes. A half-open socket is exactly the case whose send buffer cannot
     * drain (every write is retransmitted into a void that never ACKs), so the
     * deferred onClose may fire minutes late or never; and once this reap has
     * removed the pool wrapper, {@see onClose()}'s findConnection() lookup
     * returns null even when it does fire, so the whole onClose arm — vacate
     * included — is skipped. Before this fix the member therefore lingered in
     * its active SyncPlay group as a ghost (and possibly as the group host).
     *
     * The synchronous-close case (empty buffer → onClose fires inside close())
     * stays correct: {@see finalizeConnectionTeardown()} is idempotent, so the
     * onClose arm that runs during close() finds the vacate already applied
     * (SyncPlayManager::onConnectionClose is mapping-gated) and the metrics
     * marker already consumed.
     *
     * @param Connection $wsConnection The wrapper to reap.
     * @return void
     */
    private function reapConnection(Connection $wsConnection): void
    {
        try {
            $this->finalizeConnectionTeardown($wsConnection);
        } finally {
            $this->connections->remove($wsConnection->getId());
            $wsConnection->close();
        }
    }

    /**
     * Run the close-time side effects that must not depend on onClose firing.
     *
     * Two effects, both idempotent:
     * 1. SyncPlay vacate — {@see SyncPlayManager::onConnectionClose()} resolves
     *    the connection through its live connection→member map, which
     *    leaveGroup() clears on the first pass, so a second call is a no-op
     *    (pinned by WebSocketServerReapTeardownTest).
     * 2. The S2 final metrics touch — record the FINAL cumulative byte counts,
     *    but ONLY for a connection whose metrics record was actually OPENED at
     *    the WS handshake ({@see onWebSocketConnect()}). A bare-TCP peer that
     *    never upgraded (HAProxy :8097 health check, port scanner, aborted
     *    handshake) was pooled by onConnect() but never opened as a metrics row;
     *    touching it would make MetricsRegistry::touchConnection()'s !isset
     *    fallback INVENT a phantom kind=http / remote_ip=null row under this WS
     *    worker's namespaced worker_id (regression from 882a8f06). The touch is
     *    guarded by (and consumes) the opened-id marker, so a second pass is a
     *    no-op. We deliberately do NOT closeConnection() — that unset the
     *    registry row before the next flush could persist it, so a WebSocket's
     *    bytes never reached metrics_connections. Leaving the final touch in
     *    place lets the coming flush write the real totals; the flush service
     *    then TTL-prunes the now idle row (its last_seen_at ages past
     *    connection_ttl) from the registry AND the table, so it drops out of the
     *    live panel ~ttl seconds after close without leaking worker memory.
     *
     * @param Connection $wsConnection The closing connection wrapper.
     * @return void
     */
    private function finalizeConnectionTeardown(Connection $wsConnection): void
    {
        // SRV-3: contain a vacate/DB-publish failure so it can never unwind the
        // rest of teardown (metrics touch, marker unset, pool removal, close).
        if ($this->syncPlayManager !== null) {
            try {
                $this->syncPlayManager->onConnectionClose($wsConnection->getId());
            } catch (\Throwable $e) {
                LoggerFactory::get(LogChannels::WEBSOCKET)->error('SyncPlay vacate failed during teardown', [
                    'connection_id' => $wsConnection->getId(),
                    'error' => $e->getMessage(),
                ]);
            }
        }

        $connectionId = $wsConnection->getId();
        if ($this->metrics !== null && isset($this->openedConnectionIds[$connectionId])) {
            $tcp = $wsConnection->getConnection();
            $this->metrics->touchConnection(
                $connectionId,
                $tcp->bytesRead,
                $tcp->bytesWritten,
            );
        }
        unset($this->openedConnectionIds[$connectionId]);
    }

    /**
     * Called by the WebSocket protocol layer when a peer answers a ping.
     *
     * Clears the connection's outstanding-ping count so the ping timer does not
     * reap a peer that is alive and responding.
     *
     * @param TcpConnection $connection The Workerman TCP connection that ponged.
     * @param string        $data       The pong payload (echo of the ping data).
     * @return void
     */
    public function onWebSocketPong(TcpConnection $connection, string $data): void
    {
        $wsConnection = $this->findConnection($connection);
        if ($wsConnection !== null) {
            $wsConnection->recordPong();
        }
    }

    /**
     * Called when a new client connects (TCP-accept stage).
     *
     * Creates the {@see Connection} wrapper, registers it in the pool and sends
     * the welcome message. Authentication is NOT performed here: at TCP-accept
     * the WS handshake has not run yet, so the `?token=` query string is not
     * available (reading `$_GET` here returns empty/stale data). Authentication
     * happens at the handshake stage in {@see onWebSocketConnect()} (SV-4.7).
     *
     * @param TcpConnection $connection The Workerman TCP connection
     * @return void
     */
    public function onConnect(TcpConnection $connection): void
    {
        $wsConnection = new Connection($connection);
        $this->connections->add($wsConnection);

        $logger = LoggerFactory::get(LogChannels::WEBSOCKET);
        $logger->debug('New WebSocket connection', [
            'connection_id' => $wsConnection->getId(),
            'authenticated' => $wsConnection->isAuthenticated(),
            'user_id' => $wsConnection->getUserId(),
        ]);

        // auth-036: constant instead of the bare literal — wire bytes unchanged
        // (WebSocketEvents::CONNECTED === 'connected').
        $wsConnection->sendMessage(WebSocketEvents::CONNECTED, [
            'connection_id' => $wsConnection->getId(),
            'timestamp' => time(),
        ]);

        // S2 metrics: the connection is NOT opened here. At TCP-accept the WS
        // upgrade request (and its X-Forwarded-For) has not been parsed yet, so the
        // only IP available is the loopback HAProxy peer — recording it would stamp
        // every WS row with 127.0.0.1. The metrics record is opened in
        // {@see onWebSocketConnect()} instead, where the REAL client IP is resolved
        // (item5+).
    }

    /**
     * Called at the WebSocket HANDSHAKE stage, after the upgrade request is
     * parsed (SV-4.7).
     *
     * This is the correct lifecycle stage for connect-time authentication: the
     * Websocket protocol resolves this callback off the accepting worker and
     * passes the parsed upgrade {@see Request}, whose query string carries the
     * `?token=<jwt>` the client supplied — unlike {@see onConnect()}'s $_GET at
     * TCP-accept, which is empty/stale under Workerman.
     *
     * Enforcement (Gap 2/3):
     * - No JWT secret configured ($authMiddleware === null) → allow anonymous
     *   connections (dev).
     * - Secret configured → resolve the handshake credential from the
     *   transitional carriers ({@see SyncPlayAuthMiddleware::resolveHandshakeToken()}:
     *   `Sec-WebSocket-Protocol: bearer, <jwt>` preferred, legacy `?token=<jwt>`
     *   fallback, disagreement between the two rejected) and the third
     *   carrier, the Origin-gated `phlix_session` cookie (COOKIE-DESIGN.md
     *   §2.3), then delegate to
     *   {@see SyncPlayAuthMiddleware::authenticateConnection()} (auth REQUIRED):
     *   a valid token marks the connection authenticated with
     *   its derived user id; a missing/invalid/expired token causes the handshake
     *   to be REJECTED — the connection is removed from the pool and closed.
     * - A client that offered the `bearer` subprotocol and passes the gate on an
     *   EXPLICIT carrier gets it echoed on the 101 ({@see echoBearerSubprotocol()});
     *   a COOKIE-authenticated handshake answers no bearer marker (§2.3).
     *
     * Origin posture (INFO-SERVER-31, superseded by CP-006 §2.3): the EXPLICIT
     * carriers (`bearer` subprotocol, legacy `?token=`) remain deliberately
     * origin-agnostic — the estate's native clients (Roku, Tizen, console,
     * mobile) send no `Origin` at all, presenting a valid explicit credential
     * is the whole gate, and an origin allow-list could not strengthen it.
     * What changed is the THIRD carrier: the `phlix_session` cookie is an
     * AMBIENT credential, so it is accepted only when the upgrade request
     * passes the same state-changing request-origin law the HTTP rails enforce
     * (same-site Origin/Referer, Sec-Fetch-Site belt; absent-origin fails
     * closed). The relay :8804 surface stays bearer-subprotocol-only — no jar
     * rides it (COOKIE-DESIGN.md §2.3).
     *
     * @param TcpConnection $connection The Workerman TCP connection.
     * @param Request       $request    The parsed WebSocket upgrade request.
     * @return void
     */
    public function onWebSocketConnect(TcpConnection $connection, Request $request): void
    {
        $wsConnection = $this->findConnection($connection);
        if ($wsConnection === null) {
            // onConnect populates the pool before the handshake; if the wrapper
            // is somehow absent there is nothing to authenticate.
            return;
        }

        // Resolve the REAL client IP ONCE, up front — it feeds BOTH the S2 metrics
        // record (item5+) and the connect rate-limiter key (SV-4.15 MEDIUM).
        //
        // The :8097 WS worker is fronted by HAProxy over loopback (see
        // deploy/haproxy.cfg) with NO PROXY-protocol, so $connection->getRemoteIp()
        // is ALWAYS the proxy's loopback address for EVERY client. Recording that
        // would stamp every WS metrics row with 127.0.0.1, and keying the limiter on
        // it would collapse the whole server into ONE bucket (an availability bug
        // worse than no limit). Instead we derive the REAL client from the trusted
        // upgrade-request headers (HAProxy/nginx set X-Forwarded-For / X-Real-IP)
        // using the SAME trusted-proxy-aware resolution as the HTTP limiters. If the
        // peer is not a trusted proxy the resolver safely falls back to the peer
        // address. This resolution is only possible HERE (not in onConnect): the
        // upgrade request is not parsed until the handshake.
        $this->trustedProxyResolver ??= new TrustedProxyResolver();
        $clientIp = $this->trustedProxyResolver->resolve(
            $connection->getRemoteIp(),
            self::upgradeHeader($request, 'x-forwarded-for'),
            self::upgradeHeader($request, 'x-real-ip'),
        );

        // S-server-auth-28: hand the resolved client IP down to the SyncPlay
        // join-password throttle. The manager only ever sees the connection
        // wrapper, so the stamp rides the wrapper's session data under
        // JoinPasswordThrottle::CLIENT_IP_SESSION_KEY — that is what lets the
        // throttle keep a cross-connection (client IP, group) failed-join
        // tally (phlix-server-auth-048 cure: cycling sockets no longer refreshes
        // the guess budget). Peers that never complete the handshake never
        // join anything, so an un-stamped wrapper only occurs off the WS path.
        $wsConnection->set(JoinPasswordThrottle::CLIENT_IP_SESSION_KEY, $clientIp);

        // S2 metrics: open the connection record with the RESOLVED client IP
        // (item5+). Deferred from onConnect (TCP-accept) to here so the row carries
        // the real client address instead of the loopback proxy peer. user_id is the
        // pre-auth value (null until the auth gate below marks the connection),
        // matching the previous onConnect timing.
        if ($this->metrics !== null) {
            $this->metrics->openConnection(
                $wsConnection->getId(),
                'websocket',
                $wsConnection->getUserId(),
                $clientIp,
                null,
                null,
            );
            // Mark this id as having a real metrics record so onClose() and the
            // touchActiveConnections() timer will touch it — and so bare-TCP
            // peers that never reach here are NOT touched (no phantom row).
            $this->openedConnectionIds[$wsConnection->getId()] = true;
        }

        // SV-4.15(h): per-IP connect throttle, enforced BEFORE the auth gate so
        // it protects the anonymous/dev path too. WS != HTTP — there is no HTTP
        // response after the upgrade hook, so the central 429 mapping (SV-4.15(c))
        // does NOT apply here; the check is INLINE and must NOT throw (a throw out
        // of onWebSocketConnect triggers Workerman's Worker::stopAll(), killing the
        // :8097 worker — see the protocol handshake in Workerman\Protocols\Websocket).
        // On a trip we mirror the existing reject idiom below: remove the pool
        // wrapper + close the connection + return. We deliberately use a plain
        // close() (no WS 1013 frame): this hook fires BEFORE the 101 upgrade
        // response is sent, so the socket is not yet a WebSocket at the byte layer
        // and a raw close frame would be malformed/out-of-order — a TCP close is
        // the correct rejection at this stage.
        if ($this->wsConnectLimiter !== null) {
            $state = $this->wsConnectLimiter->hit('ws_connect:' . $clientIp);
            if ($state->limited) {
                LoggerFactory::get(LogChannels::WEBSOCKET)->warning(
                    'WebSocket connect rate-limited',
                    ['client_ip' => $clientIp, 'reset_at' => $state->resetAt],
                );
                $this->connections->remove($wsConnection->getId());
                // Reject: the pool wrapper is gone so onClose can't reap the
                // opened-id tracking entry — drop it here to keep the set bounded.
                unset($this->openedConnectionIds[$wsConnection->getId()]);
                $connection->close();
                return;
            }
        }

        // No secret configured (dev): allow the connection anonymously.
        // Subprotocol negotiation is transport-level and independent of auth,
        // so the 101 echo still applies on this path.
        if ($this->authMiddleware === null) {
            $this->echoBearerSubprotocol($connection, $request);
            return;
        }

        // Transitional dual-carrier handshake law (estate policy
        // WEBSOCKET_URL_QUERY_REFUSED; phlix-syncplay SPEC.md §8.4 — `:8097`
        // CURRENT=?token query, TARGET=bearer subprotocol). Mirrors the carrier
        // phlix-hub `:8804` ships (S237: SyncPlayRelayWorker +
        // ClientRelayWorker::extractClientToken): the JWT rides the
        // `Sec-WebSocket-Protocol: bearer, <jwt>` subprotocol — browsers cannot
        // set Authorization on a WebSocket upgrade — or, until clients retire
        // it, the legacy `?token=<jwt>` query. Header wins; both present with
        // DIFFERENT tokens rejects pre-101 so a half-migrated client fails
        // loudly instead of authenticating on a credential other than the one
        // it presents. See SyncPlayAuthMiddleware::resolveHandshakeToken().
        //
        // CP-006 (COOKIE-DESIGN.md §2.3) adds the THIRD carrier for same-origin
        // browser sockets: the ambient `phlix_session` jar, admitted only under
        // the state-changing request-origin law the HTTP rails enforce (SSOT
        // CookiePolicy::stateChangingRequestOriginAllowed — same-site
        // Origin/Referer with the Sec-Fetch-Site belt). Browsers send the jar
        // and the origin headers on the upgrade automatically; native clients
        // carry no jar, so the gate never runs for them. A cookie PRESENTED
        // without origin headers fails CLOSED: the §2.3 'absent-or-same-site
        // (mirror of validateCsrfOrigin)' reading is the mirror exactly, and
        // that law refuses both-absent — an ambient credential smuggled with
        // no origin context is the shape it exists to reject.
        $tokenRaw = $request->get('token');
        $sessionRaw = $request->cookie(AuthController::SESSION_COOKIE);
        $sessionCookie = is_string($sessionRaw) ? $sessionRaw : null;

        $sessionCookieAllowed = false;
        if ($sessionCookie !== null && $sessionCookie !== '') {
            $sessionCookieAllowed = CookiePolicy::stateChangingRequestOriginAllowed(
                self::upgradeHeader($request, 'origin'),
                self::upgradeHeader($request, 'referer'),
                self::upgradeHeader($request, 'host'),
                self::upgradeHeader($request, 'sec-fetch-site'),
            );
        }

        $resolved = SyncPlayAuthMiddleware::resolveHandshakeToken(
            self::upgradeHeader($request, 'sec-websocket-protocol'),
            is_string($tokenRaw) ? $tokenRaw : null,
            $sessionCookie,
            $sessionCookieAllowed,
        );

        if ($resolved['mismatch']) {
            // Forensics keep the requested path but NEVER the credential: the
            // URI passes through redactTokenQuery so even a legacy query
            // client's token cannot land in the log line.
            LoggerFactory::get(LogChannels::WEBSOCKET)->warning(
                'WebSocket handshake rejected: bearer subprotocol token disagrees with ?token= query',
                [
                    'client_ip' => $clientIp,
                    'uri' => SyncPlayAuthMiddleware::redactTokenQuery($request->uri()),
                ],
            );
            $this->connections->remove($wsConnection->getId());
            unset($this->openedConnectionIds[$wsConnection->getId()]);
            $connection->close();
            return;
        }

        // CP-007/CP-024 (COOKIE-DESIGN.md §4.1, PHASE B shipped) + the
        // 2026-11-10 admin-control wiring: the legacy `?token=` query carrier
        // answers to its retirement gate and the gate's SHIPPED DEFAULT IS
        // DENY (CP-024 — the PHASE A telemetry census timed the flip and
        // mobile, the last query producer, flipped at phlix-mobile-client
        // bdbe1e1). The answer resolves live per handshake via
        // {@see QueryTokenGatePolicy}: explicit PHLIX_WS_QUERY_TOKEN first,
        // then the admin row auth.ws_query_token, then the deny default —
        // only the first consumes the env tier, and the row read NEVER runs
        // on bearer or admitted-cookie legs. Under allow every query-carrier
        // handshake still logs one redacted telemetry line; under the shipped
        // deny the same leg refuses the handshake pre-101 using the existing
        // reject idiom (pool reap + TCP close; there is no 101 yet to carry an
        // envelope, so zero new wire codes). The condition is the RESOLVED
        // carrier, so the bearer and admitted-cookie legs never pass through
        // here (CP-006 precedence law, §2.3 — UNMOVED), and a mismatched or
        // credential-less handshake keeps its own established story above and
        // below this block. The log context carries the URI only through
        // redactTokenQuery — token bytes never reach a log line. The two
        // literals below name the env seam for historical continuity; a
        // disposition may now also come from the admin row or the default.
        if ($resolved['carrier'] === 'query') {
            $queryCarrierAllowed = $this->authMiddleware->queryTokenCarrierAllowed();
            LoggerFactory::get(LogChannels::WEBSOCKET)->warning(
                $queryCarrierAllowed
                    ? 'WebSocket handshake used the legacy ?token= query carrier (PHLIX_WS_QUERY_TOKEN=allow)'
                    : 'WebSocket handshake rejected: legacy ?token= query carrier refused (PHLIX_WS_QUERY_TOKEN=deny)',
                [
                    'client_ip' => $clientIp,
                    'uri' => SyncPlayAuthMiddleware::redactTokenQuery($request->uri()),
                ],
            );
            if (!$queryCarrierAllowed) {
                $this->connections->remove($wsConnection->getId());
                // As above: reap the opened-id tracking entry on the reject path.
                unset($this->openedConnectionIds[$wsConnection->getId()]);
                $connection->close();
                return;
            }
        }

        if (!$this->authMiddleware->authenticateConnection($wsConnection, $resolved['token'])) {
            // Secret configured + missing/invalid token: reject the handshake.
            $this->connections->remove($wsConnection->getId());
            // As above: reap the opened-id tracking entry on the reject path.
            unset($this->openedConnectionIds[$wsConnection->getId()]);
            $connection->close();
            return;
        }

        $this->echoBearerSubprotocol($connection, $request, $resolved['carrier']);
    }

    /**
     * Echo the negotiated `bearer` subprotocol back on the 101 response.
     *
     * RFC 6455 §4.1/§4.2.2: a client that offered subprotocols and gets none
     * selected back fails the connection outright (WHATWG WebSocket §2.4 — the
     * measured 1006 on the ui carrier `new WebSocket(url, ['bearer', token])`).
     * Workerman composes the 101 AFTER this callback returns and appends every
     * entry of `$connection->headers` verbatim — that array is the only echo
     * extension point on this path
     * (vendor/workerman/workerman/src/Protocols/Websocket.php:449-455).
     *
     * The echo is gated on the client HAVING OFFERED `bearer` (selecting a
     * protocol the client never offered is itself the §4.1 violation, so query
     * carriers that negotiate nothing keep receiving no echo) and answers with
     * the MARKER only — never the token (a credential is not a protocol-id;
     * echoing it would re-publish on the response wire the secret the carrier
     * law exists to keep off URLs). Same law phlix-hub S355 ships.
     *
     * CP-006 (COOKIE-DESIGN.md §2.3) adds the carrier condition: the marker
     * law stays with the carrier the handshake ACTUALLY accepted, so a
     * COOKIE-authenticated handshake answers no bearer marker — an echo would
     * tell the client its (unavailable) subprotocol credential was honoured
     * when it was the ambient jar that authenticated. `$carrier` is passed
     * from the resolver verdict; the dev anonymous path (no resolver ran)
     * keeps the offered-gate echo unchanged.
     */
    private function echoBearerSubprotocol(TcpConnection $connection, Request $request, ?string $carrier = null): void
    {
        if ($carrier === 'cookie') {
            return;
        }

        if (!SyncPlayAuthMiddleware::offersBearerSubprotocol(self::upgradeHeader($request, 'sec-websocket-protocol'))) {
            return;
        }

        $connection->headers[] = SyncPlayAuthMiddleware::BEARER_SUBPROTOCOL_ECHO;
    }

    /**
     * Read a single header value from the parsed WS upgrade request as a string,
     * or null when absent/non-scalar. {@see Request::header()} returns `mixed`,
     * so we coerce defensively for the {@see TrustedProxyResolver}.
     */
    private static function upgradeHeader(Request $request, string $name): ?string
    {
        $value = $request->header($name);
        return is_string($value) ? $value : null;
    }

    /**
     * Called when a message is received from a client.
     *
     * @param TcpConnection $connection The Workerman TCP connection
     * @param string $data The raw message data
     * @return void
     */
    public function onMessage(TcpConnection $connection, string $data): void
    {
        $wsConnection = $this->findConnection($connection);

        if (!$wsConnection) {
            return;
        }

        $this->handler->handle($wsConnection, $data);
    }

    /**
     * Called when a client disconnects.
     *
     * Removes the connection from the pool and broadcasts disconnection
     * to other clients if the user was authenticated.
     *
     * @param TcpConnection $connection The Workerman TCP connection
     * @return void
     */
    public function onClose(TcpConnection $connection): void
    {
        $wsConnection = $this->findConnection($connection);

        if ($wsConnection) {
            $logger = LoggerFactory::get(LogChannels::WEBSOCKET);
            $logger->info('WebSocket connection closed', [
                'connection_id' => $wsConnection->getId(),
                'user_id' => $wsConnection->getUserId(),
                'authenticated' => $wsConnection->isAuthenticated(),
            ]);

            // SyncPlay vacate + final metrics touch via the shared teardown arm
            // (single source with the ping-sweep reaper — R16-02). Both effects
            // are idempotent, so a reaper that already ran them is a no-op here.
            $this->finalizeConnectionTeardown($wsConnection);

            $this->connections->remove($wsConnection->getId());

            // Broadcast disconnection if authenticated. SRV-44: the payload
            // carries only the opaque connection_id — user_id was dropped so a
            // peer cannot learn which account went offline (no in-estate client
            // consumes the field; DEP-7 grep clean). A failing broadcast must
            // not propagate out of the close callback.
            if ($wsConnection->isAuthenticated()) {
                try {
                    $this->handler->broadcast('client_disconnected', [
                        'connection_id' => $wsConnection->getId(),
                    ], [$wsConnection->getId()]);
                } catch (\Throwable $e) {
                    $logger->warning('client_disconnected broadcast failed', ['error' => $e->getMessage()]);
                }
            }

            // (The final metrics touch moved into finalizeConnectionTeardown above;
            // its rationale docblock lives there — single source with the reaper.)
        }
    }

    /**
     * Push the current cumulative byte counts of every live WebSocket connection
     * into the metrics registry.
     *
     * Armed on a periodic timer by start.php's WS worker (between flushes) so the
     * admin live-connection panel reflects real per-connection throughput for the
     * whole connection lifetime — previously the only touch was in
     * {@see onClose()}, so an open connection showed a permanent zero row and its
     * bytes were then deleted before any flush could persist them. No-op when the
     * collector is absent; the collector itself no-ops when metrics is disabled.
     *
     * @return void
     */
    public function touchActiveConnections(): void
    {
        if ($this->metrics === null) {
            return;
        }
        foreach ($this->connections->all() as $wsConnection) {
            if (!$wsConnection instanceof Connection) {
                continue;
            }
            // Skip connections that never upgraded to WebSocket (no metrics record
            // was opened): touching them would fabricate a phantom kind=http row via
            // MetricsRegistry::touchConnection()'s !isset fallback (882a8f06 regression).
            if (!isset($this->openedConnectionIds[$wsConnection->getId()])) {
                continue;
            }
            $tcp = $wsConnection->getConnection();
            $this->metrics->touchConnection(
                $wsConnection->getId(),
                $tcp->bytesRead,
                $tcp->bytesWritten,
            );
        }
    }

    /**
     * Called when a connection error occurs.
     *
     * @param TcpConnection $connection The Workerman TCP connection
     * @param int $code Error code
     * @param string $reason Error reason description
     * @return void
     */
    public function onError(TcpConnection $connection, int $code, string $reason): void
    {
        $logger = LoggerFactory::get(LogChannels::WEBSOCKET);
        $logger->error('WebSocket error', [
            'code' => $code,
            'reason' => $reason,
        ]);
    }

    /**
     * Finds the Connection wrapper for a TcpConnection.
     *
     * @param TcpConnection $connection The Workerman TCP connection
     * @return Connection|null The Connection wrapper or null if not found
     */
    private function findConnection(TcpConnection $connection): ?Connection
    {
        $wsConnection = $this->connections->getByObjectId($connection);

        return $wsConnection instanceof Connection ? $wsConnection : null;
    }

    /**
     * Gets the message handler for this server.
     *
     * @return MessageHandler The message handler instance
     */
    public function getHandler(): MessageHandler
    {
        return $this->handler;
    }

    /**
     * Sets the SyncPlay manager for group state management.
     *
     * This must be called before onStart() to enable the stale groups
     * cleanup timer.
     *
     * @param \Phlix\Session\SyncPlay\SyncPlayManager $manager The SyncPlay manager
     * @return void
     */
    public function setSyncPlayManager(\Phlix\Session\SyncPlay\SyncPlayManager $manager): void
    {
        $this->syncPlayManager = $manager;
    }

    /**
     * Sets the metrics collector for connection tracking.
     *
     * @param MetricsCollector $metrics The metrics collector
     * @return void
     */
    public function setMetricsCollector(MetricsCollector $metrics): void
    {
        $this->metrics = $metrics;
    }

    /**
     * Sets the connect-rate limiter enforced at the WS handshake (SV-4.15(h)).
     *
     * Injected by the resident `start.php` WS worker from the container's
     * {@see \Phlix\Common\RateLimit\RateLimitProfiles::WS_CONNECT} in-memory
     * profile. When left unset the connect hook applies no throttling, so
     * existing direct-construction call sites and tests keep working unchanged.
     *
     * @param RateLimiterInterface $limiter The connect-rate limiter.
     * @return void
     */
    public function setWsConnectLimiter(RateLimiterInterface $limiter): void
    {
        $this->wsConnectLimiter = $limiter;
    }

    /**
     * Starts the WebSocket server.
     *
     * This method blocks as it runs the Workerman event loop.
     *
     * @return void
     */
    public function run(): void
    {
        Worker::runAll();
    }
}
