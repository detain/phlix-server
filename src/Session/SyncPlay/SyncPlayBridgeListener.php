<?php

/**
 * Phlix media server component: SyncPlay.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Session\SyncPlay;

use Phlix\Common\Logger\StructuredLogger;
use Phlix\Server\Runtime\BootIdentity;
use Workerman\Events\EventInterface;

/**
 * SyncPlayBridgeListener - the WS-side half of the S445 write-through publish
 * transport (lives ONLY in the single authoritative WebSocket worker; the WS
 * worker stays a non-DB-reader — it ingests REST mutations as bridge frames).
 *
 * Binds a private unix socket (0600 — same-user supervisor topology; no new
 * public port), accepts one NDJSON frame per short-lived connection, validates
 * it through {@see SyncPlayBridge::parse()} (op allowlist, version, token,
 * shape — malformed or unauthorized lines are dropped with a warning, never
 * partially trusted), and hands the typed frame to the applier
 * (`SyncPlayManager::applyBridgeFrame()` in production).
 *
 * The read core is loop-agnostic: `poll()` drains whatever is pending without
 * a loop (tests, the smoke script), while `attachToLoop()` registers the same
 * internals as `onReadable` callbacks on the worker's live Workerman event
 * loop (`Worker::getEventLoop()` — verified non-null inside onWorkerStart;
 * the Swoole loop implementation registers arbitrary streams via Swoole\Event).
 *
 * ## Bounded, self-healing connection set (auth-016)
 *
 * The socket is private (0600, same-user), but a same-user process — or a
 * wedged publisher that connects and never writes — can otherwise pile up
 * unbounded open streams: `stream_socket_accept` hands one tracked resource +
 * per-client buffer per connection with no ceiling, and a connection that
 * never sends a byte is never EOF-detected, so its slot leaks forever. Two
 * bounds close that:
 *
 *  - {@see MAX_CLIENTS}: once that many publishers are tracked, further
 *    accepted connections are refused at the door (closed immediately, never
 *    tracked) rather than growing the set — a flood cannot exhaust the worker's
 *    descriptors. Legitimate publishers are short-lived (connect, one capped
 *    frame, close), so 64 is far above any real concurrent set.
 *  - {@see IDLE_TIMEOUT_SECONDS}: a tracked peer that has sent nothing for
 *    that long is dropped as idle. Because a silent peer emits no readable
 *    event, expiry is driven by a tick, not by traffic: `poll()` sweeps at the
 *    top of every call (the loop-attached venue's `poll()` timer), and
 *    `attachToLoop()` arms its own repeating sweep so the production WS worker
 *    (which has no `poll()` driver) ages idle peers out too. A lastSeen stamp
 *    refreshed on accept and on every byte read makes the healthy publisher
 *    path — writes then closes well inside the window — completely unaffected.
 *
 * @package Phlix\Session\SyncPlay
 * @since 3.5
 */
final class SyncPlayBridgeListener
{
    /**
     * Hard ceiling on concurrently tracked publisher connections. The
     * (MAX_CLIENTS + 1)-th accepted peer is refused at the door. Real
     * publishers are one-shot (connect → one frame → close), so this is far
     * above any honest concurrent set; it only bites under a flood or a leak.
     */
    public const MAX_CLIENTS = 64;

    /**
     * Seconds of total silence after which a tracked peer is dropped as idle.
     * A byte received resets the clock, so a live publisher never trips it.
     */
    public const IDLE_TIMEOUT_SECONDS = 30;

    /**
     * Cadence (seconds) of the idle sweep `attachToLoop()` arms for the
     * production loop-attached venue (which runs no `poll()` timer). Kept well
     * under {@see IDLE_TIMEOUT_SECONDS} so an idle peer is reaped close to the
     * horizon; `poll()` itself sweeps once per call.
     */
    private const IDLE_SWEEP_INTERVAL_SECONDS = 5.0;

    private string $socketPath;

    /** @var resource|null */
    private $server = null;

    /** @var callable(array<string, mixed>): void|null */
    private $applier = null;

    /** @var array<int, resource> connected publisher streams by resource id */
    private array $clients = [];

    /** @var array<int, string> per-client partial-line buffers */
    private array $buffers = [];

    /** @var array<int, true> streams currently registered on the loop */
    private array $loopRegistered = [];

    /** @var array<int, int> per-client monotonic seconds of last accept/byte-read */
    private array $lastSeenAt = [];

    private ?EventInterface $loop = null;

    /** @var int|null loop timer id for the idle sweep, armed only by attachToLoop() */
    private ?int $sweepTimerId = null;

    private ?StructuredLogger $logger;

    /** @var callable():int monotonic seconds source (injectable for tests) */
    private $monotonicClock;

    /**
     * @param string|null            $socketPath     Private bridge socket path.
     * @param StructuredLogger|null  $logger         Channel for drop/refuse warnings.
     * @param (callable():int)|null  $monotonicClock Seconds source for idle expiry;
     *                                               defaults to a monotonic clock
     *                                               (immune to NTP/DST), injectable
     *                                               so a fake clock can drive the
     *                                               horizon deterministically.
     */
    public function __construct(
        ?string $socketPath = null,
        ?StructuredLogger $logger = null,
        ?callable $monotonicClock = null
    ) {
        $this->socketPath = $socketPath ?? SyncPlayBridge::defaultSocketPath();
        $this->logger = $logger;
        $this->monotonicClock = $monotonicClock ?? static fn (): int => intdiv(hrtime(true), 1_000_000_000);
    }

    /**
     * Route validated frames to the live-state applier.
     *
     * @param callable(array<string, mixed>): void $applier
     */
    public function setApplier(callable $applier): void
    {
        $this->applier = $applier;
    }

    public function socketPath(): string
    {
        return $this->socketPath;
    }

    public function isListening(): bool
    {
        return $this->server !== null;
    }

    /**
     * Path of the best-effort owner sidecar written next to the socket.
     *
     * Deferred-item #15 (devops2 minor 2): two daemons started from the same
     * checkout used to collide on this repo-relative path with nothing but a
     * generic warning to correlate — the loser could not even name the owner.
     * The winner stamps its {@see BootIdentity} into `<socket>.owner` (0600,
     * same private boundary as the socket itself), so a collision message —
     * and the journal entry built from it — says exactly which instance owns
     * the rail. The sidecar is diagnostic metadata, never an authorization
     * input: frame trust stays with the token check in {@see SyncPlayBridge::parse()}.
     */
    public function ownerSidecarPath(): string
    {
        return $this->socketPath . '.owner';
    }

    /** The sidecar's one-line owner stamp, or null when absent/unreadable. */
    public function readOwnerStamp(): ?string
    {
        $raw = @file_get_contents($this->ownerSidecarPath());
        if ($raw === false || trim($raw) === '') {
            return null;
        }

        return trim($raw);
    }

    private function writeOwnerStamp(): void
    {
        // Best-effort by design: a sidecar that cannot be written must never
        // take the live bridge down — the loser's message then honestly reads
        // "owner stamp absent" instead of a fabricated identity.
        @file_put_contents($this->ownerSidecarPath(), BootIdentity::describe() . "\n");
        @chmod($this->ownerSidecarPath(), 0600);
    }

    /**
     * Bind the unix socket, clearing a stale socket file left by a dead worker.
     *
     * @throws \RuntimeException when another LIVE listener already owns the path
     *                           or the bind itself fails
     */
    public function listen(): void
    {
        if ($this->server !== null) {
            return;
        }

        if (file_exists($this->socketPath)) {
            if ($this->probeLiveListener()) {
                $owner = $this->readOwnerStamp() ?? 'owner stamp absent';
                throw new \RuntimeException(
                    "SyncPlayBridgeListener: a live listener already owns {$this->socketPath} ({$owner})"
                );
            }
            @unlink($this->socketPath);
        }

        $dir = dirname($this->socketPath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        $errno = 0;
        $errstr = '';
        $server = @stream_socket_server(
            'unix://' . $this->socketPath,
            $errno,
            $errstr,
            STREAM_SERVER_BIND | STREAM_SERVER_LISTEN
        );

        if ($server === false) {
            throw new \RuntimeException(
                "SyncPlayBridgeListener: cannot bind {$this->socketPath}: ({$errno}) {$errstr}"
            );
        }

        // Same-user auth boundary: owner-only access to the socket file.
        @chmod($this->socketPath, 0600);
        stream_set_blocking($server, false);

        $this->server = $server;
        $this->writeOwnerStamp();
        $this->logger?->info('[SyncPlayBridge] listener bound', [
            'socket' => $this->socketPath,
            'boot' => BootIdentity::describe(),
        ]);
    }

    /**
     * Drain pending accepts/reads once, without an event loop.
     *
     * @param int $maxFrames frame cap per call (a flood can never starve the loop)
     * @return int number of frames handed to the applier
     */
    public function poll(int $maxFrames = 64): int
    {
        if ($this->server === null) {
            return 0;
        }

        // Tick entry: age out silent peers before doing any work, so the
        // drop cannot be starved by a busy accept/read queue.
        $this->expireIdleClients();

        $applied = 0;

        foreach ($this->acceptPending() as $id) {
            $applied += $this->consume($id);
        }

        foreach ($this->clients as $id => $client) {
            if (!isset($this->loopRegistered[$id])) {
                // Non-loop venue: readiness-probe each client with a zero-timeout select.
                $read = [$client];
                $write = null;
                $except = null;
                if (@stream_select($read, $write, $except, 0) <= 0) {
                    continue;
                }
            }
            if (isset($this->clients[$id])) {
                $applied += $this->consume($id);
            }
            if ($applied >= $maxFrames) {
                break;
            }
        }

        return $applied;
    }

    /**
     * Register the listener on a Workerman event loop (the WS worker's live one).
     *
     * The caller passes `$worker->getEventLoop()` from inside `onWorkerStart`;
     * the static is null pre-fork (the vendor phpdoc under-types it), so the
     * parameter stays nullable and null simply declines registration — the
     * caller then drives poll() from a Timer.
     *
     * @return bool false when not attached (server not listening yet, or no loop)
     */
    public function attachToLoop(?EventInterface $loop): bool
    {
        if ($this->server === null || $loop === null) {
            return false;
        }
        $this->loop = $loop;

        $server = $this->server;
        $this->loopRegistered[(int) $server] = true;
        $loop->onReadable($server, function (): void {
            foreach ($this->acceptPending() as $id) {
                $this->consume($id);
            }
        });

        // The loop-attached venue runs no poll() driver, and a silent peer
        // generates no readable event of its own — idle expiry therefore
        // needs its own tick. Sweeping on a loop timer (not per event) keeps
        // the fully-silent flood case reaped even when nothing else moves.
        if ($this->sweepTimerId === null) {
            $this->sweepTimerId = $loop->repeat(
                self::IDLE_SWEEP_INTERVAL_SECONDS,
                function (): void {
                    $this->expireIdleClients();
                }
            );
        }

        return true;
    }

    /**
     * Close the listener and every open publisher connection.
     */
    public function close(): void
    {
        foreach (array_keys($this->clients) as $id) {
            $this->dropClient($id);
        }

        if ($this->loop !== null && $this->sweepTimerId !== null) {
            // Precise cancel only — the worker's loop hosts unrelated timers;
            // deleteAllTimer() would be sabotage.
            $this->loop->offRepeat($this->sweepTimerId);
            $this->sweepTimerId = null;
        }

        $wasBound = $this->server !== null;

        if ($this->server !== null) {
            // Hand the property back to null BEFORE closing: a closed resource
            // must never be the property's value, not even for a statement
            // (Psalm models fclose() as writing closed-resource through the
            // property type; the ordering is also just honest).
            $server = $this->server;
            $this->server = null;
            if ($this->loop !== null) {
                $this->loop->offReadable($server);
            }
            @fclose($server);
        }

        if ($this->socketPath !== '' && file_exists($this->socketPath)) {
            @unlink($this->socketPath);
        }
        // The owner sidecar is ours to remove only while we hold the bind —
        // a loser that never bound must not erase the live owner's stamp.
        if ($wasBound) {
            @unlink($this->ownerSidecarPath());
        }
    }

    /**
     * Accept all currently pending connections; each becomes a tracked client.
     *
     * @return list<int> client resource ids
     */
    private function acceptPending(): array
    {
        $accepted = [];
        $server = $this->server;
        if ($server === null) {
            return $accepted;
        }

        $write = null;
        $except = null;
        while (true) {
            // 2026-12-09 CI-greening: probe readiness before accepting.
            // A readability select on a listening socket answers instantly
            // (zero timeout) and reports exactly whether the kernel backlog
            // holds a pending connection; the speculative non-blocking accept
            // it replaces occasionally surfaced a PHP-level 'Accept failed:
            // Connection timed out' diagnostic under the paraunit-8 lattice
            // (deterministic at CI + local K=8, clean solo/serial). Gating on
            // readiness preserves this loop's documented semantics — accept
            // all CURRENTLY pending connections, then stop — while removing
            // the empty-backlog accept path the diagnostic came from.
            $readable = [$server];
            if (@stream_select($readable, $write, $except, 0) < 1) {
                break;
            }

            // Local handle: the warn() inside the refusal arm would otherwise
            // invalidate any narrowing on the property mid-loop.
            $client = @stream_socket_accept($server, 0);
            if ($client === false) {
                break;
            }

            // Cap: refuse (close immediately, never track) any peer beyond the
            // ceiling so a flood cannot grow the descriptor set. Keep draining
            // the queue so the refused backlog does not linger in the kernel.
            if (count($this->clients) >= self::MAX_CLIENTS) {
                $this->warn('refusing bridge connection: client cap reached', [
                    'cap' => self::MAX_CLIENTS,
                ]);
                @fclose($client);
                continue;
            }

            stream_set_blocking($client, false);
            stream_set_read_buffer($client, 0);

            $id = (int) $client;
            $this->clients[$id] = $client;
            $this->lastSeenAt[$id] = ($this->monotonicClock)();
            $accepted[] = $id;

            if ($this->loop !== null) {
                $this->loopRegistered[$id] = true;
                $this->loop->onReadable($client, function () use ($id): void {
                    $this->consume($id);
                });
            }
        }

        return $accepted;
    }

    /**
     * Drop every tracked peer that has been silent for IDLE_TIMEOUT_SECONDS.
     *
     * Driven by a tick, not by traffic (a silent peer sends nothing to react
     * to): called at the top of {@see poll()} and from the loop timer armed in
     * {@see attachToLoop()}. Iterates the lastSeen map; foreach copies it, so
     * dropClient()'s unset during iteration is safe.
     */
    private function expireIdleClients(): void
    {
        if ($this->lastSeenAt === []) {
            return;
        }

        $now = ($this->monotonicClock)();
        foreach ($this->lastSeenAt as $id => $seen) {
            if ($now - $seen >= self::IDLE_TIMEOUT_SECONDS) {
                $this->warn('dropping idle bridge client', [
                    'idle_seconds' => $now - $seen,
                    'limit' => self::IDLE_TIMEOUT_SECONDS,
                ]);
                $this->dropClient($id);
            }
        }
    }

    /**
     * Read everything pending from one client and dispatch complete lines.
     *
     * @param int $id client resource id
     * @return int frames applied
     */
    private function consume(int $id): int
    {
        $stream = $this->clients[$id] ?? null;
        if ($stream === null) {
            return 0;
        }

        $applied = 0;
        while (true) {
            $chunk = @fread($stream, 65535);
            if ($chunk === false || $chunk === '') {
                // EOF (client closed after the line) vs. a drained non-blocking
                // read: the stream metadata distinguishes them.
                if (stream_get_meta_data($stream)['eof']) {
                    $this->dropClient($id);
                }
                break;
            }

            // Traffic is liveness: a peer that writes stays, however long its
            // connection lives; the idle horizon only ever measures silence.
            $this->lastSeenAt[$id] = ($this->monotonicClock)();

            if (strlen($this->buffers[$id] ?? '') + strlen($chunk) > SyncPlayBridge::MAX_LINE_BYTES) {
                $this->warn('dropping oversized bridge stream', ['bytes' => strlen($chunk)]);
                $this->dropClient($id);
                break;
            }

            $this->buffers[$id] = ($this->buffers[$id] ?? '') . $chunk;

            while (true) {
                $newline = strpos($this->buffers[$id], "\n");
                if ($newline === false) {
                    break;
                }
                $line = substr($this->buffers[$id], 0, $newline);
                $this->buffers[$id] = substr($this->buffers[$id], $newline + 1);
                $applied += $this->dispatch($line) ? 1 : 0;
            }
        }

        return $applied;
    }

    /**
     * Parse one NDJSON line and hand the typed frame to the applier.
     */
    private function dispatch(string $line): bool
    {
        $frame = SyncPlayBridge::parse($line);
        if ($frame === null) {
            $this->warn('dropped malformed/unauthorized bridge line', ['length' => strlen(trim($line))]);

            return false;
        }

        $applier = $this->applier;
        if ($applier === null) {
            $this->warn('dropped bridge frame: no applier wired');

            return false;
        }

        try {
            $applier($frame);
        } catch (\Throwable $e) {
            $this->warn('bridge applier threw', ['error' => $e->getMessage(), 'op' => $frame['op']]);

            return false;
        }

        return true;
    }

    /**
     * Close one client and forget its buffer/loop registration.
     */
    private function dropClient(int $id): void
    {
        $client = $this->clients[$id] ?? null;
        if ($client !== null) {
            if ($this->loop !== null && isset($this->loopRegistered[$id])) {
                $this->loop->offReadable($client);
            }
            @fclose($client);
        }
        unset($this->clients[$id], $this->buffers[$id], $this->loopRegistered[$id], $this->lastSeenAt[$id]);
    }

    /**
     * Is another live process already accepting on this socket path?
     */
    private function probeLiveListener(): bool
    {
        $errno = 0;
        $errstr = '';
        $probe = @stream_socket_client('unix://' . $this->socketPath, $errno, $errstr, 0.25);
        if ($probe === false) {
            return false;
        }
        @fclose($probe);

        return true;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function warn(string $message, array $context = []): void
    {
        $this->logger?->warning("[SyncPlayBridge] {$message}", $context);
    }
}
