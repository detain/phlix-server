<?php

/**
 * Phlix media server component: Dlna.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Dlna;

use Phlix\Casting\CastPollBudget;
use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Session\PlaybackController;
use Workerman\Timer;

/**
 * Active "play to" session with a remote DLNA renderer.
 *
 * Manages the full lifecycle of sending media to a DLNA renderer:
 * - Sets the media URI via SetAVTransportURI
 * - Controls playback (play, pause, stop, seek)
 * - Polls renderer position via getPositionInfo() every 5 seconds
 * - Syncs position with local PlaybackController
 *
 * Uses Workerman Timer for background polling while session is active.
 *
 * @since 0.12.0
 */
class PlayToSession
{
    /** Session state: idle (no media set) */
    public const STATE_IDLE = 'idle';

    /** Session state: buffering (transitioning to playing) */
    public const STATE_BUFFERING = 'buffering';

    /** Session state: playing */
    public const STATE_PLAYING = 'playing';

    /** Session state: paused */
    public const STATE_PAUSED = 'paused';

    /** Session state: stopped */
    public const STATE_STOPPED = 'stopped';

    /** Polling interval in seconds */
    private const POLL_INTERVAL = 5;

    /**
     * Consecutive position-poll failures tolerated before the session is torn down.
     * A renderer that stops answering position queries must not spin forever nor have
     * its last known (or a bogus zero) progress repeatedly persisted.
     */
    private const MAX_CONSECUTIVE_POLL_FAILURES = 3;

    /** @var string Unique session identifier */
    private string $sessionId;

    /** @var string Renderer identifier (UDN) */
    private string $rendererId;

    /** @var string Renderer friendly name */
    private string $rendererName;

    /** @var RendererControlClient HTTP SOAP client for renderer control */
    private RendererControlClient $client;

    /** @var PlaybackController Phlix playback controller for position sync */
    private PlaybackController $playbackController;

    /** @var StructuredLogger Logger instance */
    private StructuredLogger $logger;

    /** @var string Current session state */
    private string $state = self::STATE_IDLE;

    /** @var string|null Current media item ID */
    private ?string $itemId = null;

    /** @var string|null Current media URI */
    private ?string $uri = null;

    /** @var int Current position in ticks */
    private int $position = 0;

    /** @var int|null Polling timer ID */
    private ?int $pollTimer = null;

    /** @var int Consecutive failed position polls since the last success */
    private int $consecutivePollFailures = 0;

    /** @var callable|null State change callback */
    private $onStateChange = null;

    /** @var callable(PlayToSession): void|null Self-teardown notifier (Device-M1) */
    private $onSelfDestruct = null;

    /** @var callable(): bool|null Shared-store liveness touch (Device-M1); false = row gone */
    private $onTouch = null;

    /** @var bool Whether the self-destruct notifier has already fired (fires at most once) */
    private bool $destructFired = false;

    /**
     * @param string $sessionId Unique session identifier
     * @param string $rendererId Renderer identifier (UDN)
     * @param string $rendererName Renderer friendly name
     * @param RendererControlClient $client HTTP SOAP client for renderer control
     * @param PlaybackController $playbackController Phlix playback controller
     * @param StructuredLogger|null $logger Optional logger instance
     *
     * @since 0.12.0
     */
    public function __construct(
        string $sessionId,
        string $rendererId,
        string $rendererName,
        RendererControlClient $client,
        PlaybackController $playbackController,
        ?StructuredLogger $logger = null
    ) {
        $this->sessionId = $sessionId;
        $this->rendererId = $rendererId;
        $this->rendererName = $rendererName;
        $this->client = $client;
        $this->playbackController = $playbackController;
        $this->logger = $logger ?? $this->createDefaultLogger();
    }

    /**
     * The shared DLNA-channel logger — not a private one in a temp directory.
     *
     * The old body `mkdir()`ed a `sys_get_temp_dir()/phlix_dlna_play_to_session_<uniqid>`
     * directory on every construction and pointed a private `StructuredLogger`
     * at a log file inside it — a per-instance leak that survived for the life
     * of the worker. `LoggerFactory::get()` returns one cached instance per
     * channel, so the whole family shares a single logger.
     *
     * @return StructuredLogger The shared DLNA channel logger, routed by
     *         `config/logger.php` to `.logs/app.log` and `.logs/error.log` —
     *         an install-dir destination that creates no directory.
     */
    private function createDefaultLogger(): StructuredLogger
    {
        return LoggerFactory::get(LogChannels::DLNA);
    }

    /**
     * Set the media item to play on the renderer.
     *
     * @param string $itemId Media item ID
     * @param string $uri Media URI (HLS URL)
     * @param string $metadata DIDL-Lite metadata
     *
     * @return void
     *
     * @since 0.12.0
     */
    public function setMediaItem(string $itemId, string $uri, string $metadata): void
    {
        $this->itemId = $itemId;
        $this->uri = $uri;
        $this->position = 0;

        $this->logger->info('Setting media item on renderer', [
            'session_id' => $this->sessionId,
            'renderer_id' => $this->rendererId,
            'item_id' => $itemId,
            'uri' => $uri,
        ]);

        $result = $this->client->setAvTransportUri($uri, $metadata);

        if (RendererControlClient::failed($result)) {
            $this->logger->error('Failed to set media URI', [
                'error' => RendererControlClient::errorDescription($result),
            ]);
            $this->setState(self::STATE_IDLE);
            return;
        }

        $this->setState(self::STATE_BUFFERING);
    }

    /**
     * Start playback.
     *
     * @return void
     *
     * @since 0.12.0
     */
    public function play(): void
    {
        $this->logger->info('Starting playback', [
            'session_id' => $this->sessionId,
            'renderer_id' => $this->rendererId,
        ]);

        $result = $this->client->play();

        if (RendererControlClient::failed($result)) {
            $this->logger->error('Failed to start playback', [
                'error' => RendererControlClient::errorDescription($result),
            ]);
            return;
        }

        $this->consecutivePollFailures = 0;
        $this->setState(self::STATE_PLAYING);
        $this->startPolling();
    }

    /**
     * Pause playback.
     *
     * @return void
     *
     * @since 0.12.0
     */
    public function pause(): void
    {
        $this->logger->info('Pausing playback', [
            'session_id' => $this->sessionId,
            'renderer_id' => $this->rendererId,
        ]);

        $result = $this->client->pause();

        if (RendererControlClient::failed($result)) {
            $this->logger->error('Failed to pause playback', [
                'error' => RendererControlClient::errorDescription($result),
            ]);
            return;
        }

        $this->setState(self::STATE_PAUSED);
        $this->stopPolling();
    }

    /**
     * Stop playback.
     *
     * @return void
     *
     * @since 0.12.0
     */
    public function stop(): void
    {
        $this->logger->info('Stopping playback', [
            'session_id' => $this->sessionId,
            'renderer_id' => $this->rendererId,
        ]);

        $result = $this->client->stop();

        if (RendererControlClient::failed($result)) {
            $this->logger->error('Failed to stop playback', [
                'error' => RendererControlClient::errorDescription($result),
            ]);
            return;
        }

        $this->setState(self::STATE_STOPPED);
        $this->stopPolling();
        $this->position = 0;
    }

    /**
     * Seek to position.
     *
     * @param int $positionTicks Position in ticks (100-nanosecond units)
     *
     * @return void
     *
     * @since 0.12.0
     */
    public function seek(int $positionTicks): void
    {
        $this->position = $positionTicks;

        // Convert ticks to HH:MM:SS format
        $target = $this->ticksToTimeString($positionTicks);

        $this->logger->info('Seeking', [
            'session_id' => $this->sessionId,
            'renderer_id' => $this->rendererId,
            'position_ticks' => $positionTicks,
            'target' => $target,
        ]);

        $result = $this->client->seek($target);

        if (RendererControlClient::failed($result)) {
            $this->logger->error('Failed to seek', [
                'error' => RendererControlClient::errorDescription($result),
            ]);
            return;
        }
    }

    /**
     * Get current session state.
     *
     * @return string Current state (idle, buffering, playing, paused, stopped)
     *
     * @since 0.12.0
     */
    public function getState(): string
    {
        return $this->state;
    }

    /**
     * Get current position in ticks.
     *
     * @return int Position in ticks
     *
     * @since 0.12.0
     */
    public function getPosition(): int
    {
        return $this->position;
    }

    /**
     * Sync position from renderer.
     *
     * Polls the renderer for current position via getPositionInfo()
     * and updates local state. Also reports to PlaybackController.
     *
     * @return void
     *
     * @since 0.12.0
     */
    public function syncFromRenderer(): void
    {
        // [S-server-devices-05] Admission control: when the process-wide
        // poll budget is already spent on other sessions' blocking fetches,
        // skip this beat WITHOUT charging a strike — a local congestion skip
        // is not a renderer failure. The next tick retries in POLL_INTERVAL.
        if (!CastPollBudget::tryBegin()) {
            return;
        }

        try {
            $result = $this->client->getPositionInfo();
        } finally {
            CastPollBudget::end();
        }

        if (RendererControlClient::failed($result)) {
            $this->consecutivePollFailures++;

            $this->logger->warning('Failed to get position info', [
                'error' => RendererControlClient::errorDescription($result),
                'consecutive_failures' => $this->consecutivePollFailures,
            ]);

            // Keep the last known position — never persist a fabricated zero, and stop
            // polling a renderer that has gone unresponsive.
            if ($this->consecutivePollFailures >= self::MAX_CONSECUTIVE_POLL_FAILURES) {
                $this->logger->error('Renderer position polling failed repeatedly, ending session', [
                    'session_id' => $this->sessionId,
                    'renderer_id' => $this->rendererId,
                ]);
                $this->destroy();
            }

            return;
        }

        $this->consecutivePollFailures = 0;

        // Device-M1: a successful poll is fleet-visible liveness. If our row is
        // gone (replaced by another worker's start, or swept), THIS object is
        // the orphan — abandon quietly; the renderer now answers to whoever
        // holds the live row, and a device Stop here would kill their playback.
        if ($this->onTouch !== null && !($this->onTouch)()) {
            $this->logger->info('Renderer session row gone, abandoning local session', [
                'session_id' => $this->sessionId,
                'renderer_id' => $this->rendererId,
            ]);
            $this->abandon();
            return;
        }

        // Parse RelTime from response; a missing/blank RelTime is NOT a position of zero —
        // leave the last known position untouched rather than corrupting watch history.
        $relTimeRaw = $result['RelTime'] ?? $result['relTime'] ?? null;

        if (!is_string($relTimeRaw) || $relTimeRaw === '' || $relTimeRaw === '00:00:00' && $this->position !== 0) {
            return;
        }

        $newPosition = $this->timeStringToTicks($relTimeRaw);

        if ($newPosition !== $this->position) {
            $this->position = $newPosition;
            $this->reportProgress();
        }
    }

    /**
     * Get the renderer ID.
     *
     * @return string Renderer ID (UDN)
     *
     * @since 0.12.0
     */
    public function getRendererId(): string
    {
        return $this->rendererId;
    }

    /**
     * Get the renderer name.
     *
     * @return string Renderer friendly name
     *
     * @since 0.12.0
     */
    public function getRendererName(): string
    {
        return $this->rendererName;
    }

    /**
     * Get the session ID.
     *
     * @return string Session ID
     *
     * @since 0.12.0
     */
    public function getSessionId(): string
    {
        return $this->sessionId;
    }

    /**
     * Set state change callback.
     *
     * @param callable $callback Callback function(state: string): void
     *
     * @return void
     *
     * @since 0.12.0
     */
    public function onStateChange(callable $callback): void
    {
        $this->onStateChange = $callback;
    }

    /**
     * Register the manager-side self-teardown notifier (Device-M1).
     *
     * Fired exactly once from {@see destroy()}/{@see abandon()} so the owning
     * manager can evict this object from its map and delete the shared-store
     * row — closing the hole where a timer-driven `destroy()` left a stale
     * map entry nobody could reach or stop.
     *
     * @param callable(PlayToSession): void $handler
     *
     * @return void
     *
     * @since 1.5.0
     */
    public function setSelfDestructHandler(callable $handler): void
    {
        $this->onSelfDestruct = $handler;
    }

    /**
     * Register the shared-store liveness touch (Device-M1).
     *
     * Called after every successful position poll. A `false` answer means the
     * `casting_sessions` row for THIS session id is gone — replaced by another
     * worker's start or swept as stale — and the honest response is to
     * {@see abandon()} WITHOUT a device Stop: the renderer, if it is playing
     * anything, now belongs to whoever replaced us.
     *
     * @param callable(): bool $handler
     *
     * @return void
     *
     * @since 1.5.0
     */
    public function setTouchHandler(callable $handler): void
    {
        $this->onTouch = $handler;
    }

    /**
     * Re-attach constructor: restore the media context on a session rebuilt
     * from a stored row, WITHOUT sending any device command.
     *
     * The stored `media_item_id`/`uri` are what keep progress reporting alive
     * after a cross-worker re-attach (the old object died with another
     * worker); position continues to come from the renderer itself on the next
     * poll, which is the truth for a device we never controlled.
     *
     * @param string $itemId Media item ID the session casts
     * @param string $uri Media URI the session casts
     *
     * @return void
     *
     * @since 1.5.0
     */
    public function restoreMediaContext(string $itemId, string $uri): void
    {
        $this->itemId = $itemId;
        $this->uri = $uri;
    }

    /**
     * Re-attach constructor: resume position polling on a rebuilt session.
     *
     * Public seam over the private {@see startPolling()} so a manager can put
     * a re-attached session back on the poll cadence without re-issuing
     * SetAVTransportURI/Play (a status check must never restart playback).
     *
     * @return void
     *
     * @since 1.5.0
     */
    public function resumePolling(): void
    {
        $this->startPolling();
    }

    /**
     * Abandon the session WITHOUT touching the device (Device-M1).
     *
     * For the row-gone path: this worker's object is the orphan, the device may
     * be actively serving a REPLACEMENT session, so only local state — timer,
     * context, map entry — may be torn down here. {@see destroy()} keeps its
     * existing device-Stop semantics for genuine stops.
     *
     * @return void
     *
     * @since 1.5.0
     */
    public function abandon(): void
    {
        $this->consecutivePollFailures = 0;
        $this->stopPolling();
        $this->setState(self::STATE_IDLE);
        $this->itemId = null;
        $this->uri = null;
        $this->fireSelfDestruct();
    }

    /**
     * Destroy the session and clean up.
     *
     * @return void
     *
     * @since 0.12.0
     */
    public function destroy(): void
    {
        $this->consecutivePollFailures = 0;
        $this->stopPolling();
        $this->stop();
        $this->setState(self::STATE_IDLE);
        $this->itemId = null;
        $this->uri = null;
        $this->fireSelfDestruct();
    }

    /**
     * Fire the self-destruct notifier at most once.
     */
    private function fireSelfDestruct(): void
    {
        if ($this->onSelfDestruct === null || $this->destructFired) {
            return;
        }

        $this->destructFired = true;
        ($this->onSelfDestruct)($this);
    }

    /**
     * Set the session state.
     *
     * @param string $state New state
     *
     * @return void
     */
    private function setState(string $state): void
    {
        if ($this->state === $state) {
            return;
        }

        $this->state = $state;

        $this->logger->debug('Session state changed', [
            'session_id' => $this->sessionId,
            'state' => $state,
        ]);

        if ($this->onStateChange !== null) {
            ($this->onStateChange)($state);
        }
    }

    /**
     * Start polling renderer position.
     *
     * @return void
     */
    private function startPolling(): void
    {
        if ($this->pollTimer !== null) {
            return;
        }

        try {
            $this->pollTimer = Timer::add(self::POLL_INTERVAL, function (): void {
                $this->syncFromRenderer();
            });

            $this->logger->debug('Started position polling', [
                'session_id' => $this->sessionId,
                'interval' => self::POLL_INTERVAL,
            ]);
        } catch (\Throwable $e) {
            // Timer not available (not in Workerman environment)
            $this->logger->debug('Position polling not available', [
                'session_id' => $this->sessionId,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Stop polling renderer position.
     *
     * @return void
     */
    private function stopPolling(): void
    {
        if ($this->pollTimer === null) {
            return;
        }

        try {
            Timer::del($this->pollTimer);
        } catch (\Throwable $e) {
            // Ignore timer errors when not in Workerman environment
        }
        $this->pollTimer = null;

        $this->logger->debug('Stopped position polling', [
            'session_id' => $this->sessionId,
        ]);
    }

    /**
     * Report progress to PlaybackController.
     *
     * @return void
     */
    private function reportProgress(): void
    {
        if ($this->itemId === null || $this->uri === null) {
            return;
        }

        try {
            $this->playbackController->reportProgress(
                $this->sessionId,
                $this->itemId,
                $this->position,
                0, // Duration unknown from position info
                $this->state === self::STATE_PAUSED
            );
        } catch (\Throwable $e) {
            $this->logger->warning('Failed to report progress', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Convert ticks to HH:MM:SS time string.
     *
     * @param int $ticks Position in ticks
     *
     * @return string Time string in HH:MM:SS format
     */
    private function ticksToTimeString(int $ticks): string
    {
        if ($ticks <= 0) {
            return '00:00:00';
        }

        // Convert ticks to seconds (1 second = 10000000 ticks)
        $totalSeconds = (int)($ticks / 10000000);

        $hours = floor($totalSeconds / 3600);
        $minutes = floor(($totalSeconds % 3600) / 60);
        $seconds = $totalSeconds % 60;

        return sprintf('%02d:%02d:%02d', $hours, $minutes, $seconds);
    }

    /**
     * Convert HH:MM:SS time string to ticks.
     *
     * @param string $time Time string in HH:MM:SS format
     *
     * @return int Position in ticks
     */
    private function timeStringToTicks(string $time): int
    {
        $parts = explode(':', $time);

        if (count($parts) !== 3) {
            return 0;
        }

        $hours = (int)$parts[0];
        $minutes = (int)$parts[1];
        $seconds = (int)$parts[2];

        $totalSeconds = $hours * 3600 + $minutes * 60 + $seconds;

        return $totalSeconds * 10000000;
    }
}
