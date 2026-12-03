<?php

/**
 * Phlix media server component: Roku.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Roku;

use Phlix\Casting\CastPollBudget;
use Phlix\Common\Logger\LogChannels;
use Phlix\Common\Logger\LoggerFactory;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Session\PlaybackController;
use Workerman\Timer;

/**
 * Active Roku "send to" session.
 *
 * Manages the full lifecycle of sending media to a Roku device:
 * - Launches the built-in MediaPlayer channel if needed
 * - Sends media for playback
 * - Controls playback (play, pause, stop) via ECP keypress commands
 * - Polls player state every 5 seconds via Workerman Timer
 * - Syncs position with local PlaybackController
 *
 * @since 0.12.0
 */
class RokuSession
{
    /** Session state: idle */
    public const STATE_IDLE = 'idle';

    /** Session state: launching channel */
    public const STATE_LAUNCHING = 'launching';

    /** Session state: playing */
    public const STATE_PLAYING = 'playing';

    /** Session state: paused */
    public const STATE_PAUSED = 'paused';

    /** Polling interval in seconds */
    private const POLL_INTERVAL = 5;

    /**
     * Consecutive failed player-state polls tolerated before teardown (Device-M1).
     *
     * {@see getPlayerState()} swallows every throwable and answers `[]`, so an
     * unreachable Roku used to poll forever as an orphan timer (the exact leak
     * class the PlayTo 3-strike from d052b488 already closed for DLNA). `[]` is
     * also what a live-but-idle device parses to, and for a session that is the
     * same honest outcome: nothing left to report — tear down.
     */
    private const MAX_CONSECUTIVE_POLL_FAILURES = 3;

    /** @var string Unique session identifier */
    private string $sessionId;

    /** @var RokuDevice Target Roku device */
    private RokuDevice $device;

    /** @var RokuEcpClient HTTP ECP client */
    private RokuEcpClient $client;

    /** @var PlaybackController Phlix playback controller */
    private PlaybackController $playbackController;

    /** @var StructuredLogger Logger instance */
    private StructuredLogger $logger;

    /** @var string Current session state */
    private string $state = self::STATE_IDLE;

    /** @var string|null Current media URL */
    private ?string $mediaUrl = null;

    /** @var int Current position in ticks */
    private int $positionTicks = 0;

    /** @var int|null Polling timer ID */
    private ?int $pollTimer = null;

    /** @var int Consecutive failed polls since the last success (Device-M1) */
    private int $consecutivePollFailures = 0;

    /** @var callable(RokuSession): void|null Self-teardown notifier (Device-M1) */
    private $onSelfDestruct = null;

    /** @var callable(): bool|null Shared-store liveness touch (Device-M1); false = row gone */
    private $onTouch = null;

    /** @var bool Whether the self-destruct notifier has already fired (fires at most once) */
    private bool $destructFired = false;

    /**
     * @param string $sessionId Unique session identifier
     * @param RokuDevice $device Target Roku device
     * @param RokuEcpClient $client HTTP ECP client
     * @param PlaybackController $playbackController Phlix playback controller
     * @param StructuredLogger|null $logger Optional logger instance
     *
     * @since 0.12.0
     */
    public function __construct(
        string $sessionId,
        RokuDevice $device,
        RokuEcpClient $client,
        PlaybackController $playbackController,
        ?StructuredLogger $logger = null
    ) {
        $this->sessionId = $sessionId;
        $this->device = $device;
        $this->client = $client;
        $this->playbackController = $playbackController;
        $this->logger = $logger ?? $this->createDefaultLogger();
    }

    /**
     * The shared MEDIA-channel logger — not a private one in a temp directory.
     *
     * The old body `mkdir()`ed a `sys_get_temp_dir()/phlix_roku_session_<uniqid>`
     * directory on every construction and pointed a private `StructuredLogger`
     * at a log file inside it — a per-instance leak that survived for the life
     * of the worker. `LoggerFactory::get()` returns one cached instance per
     * channel, so the whole family shares a single logger.
     *
     * @return StructuredLogger The shared MEDIA channel logger, routed by
     *         `config/logger.php` to `.logs/app.log` and `.logs/error.log` —
     *         an install-dir destination that creates no directory.
     */
    private function createDefaultLogger(): StructuredLogger
    {
        return LoggerFactory::get(LogChannels::MEDIA);
    }

    /**
     * Play media on the Roku device.
     *
     * Launches the built-in MediaPlayer channel first (if needed),
     * then sends the media URL and metadata for playback.
     *
     * @param string $mediaUrl Media URL to play
     * @param string $mimeType MIME content type
     * @param string $title Media title for display
     * @param string $thumbnail Thumbnail URL
     *
     * @return array<string, mixed> Response data
     *
     * @since 0.12.0
     */
    public function playMedia(string $mediaUrl, string $mimeType, string $title, string $thumbnail): array
    {
        $this->mediaUrl = $mediaUrl;
        $this->state = self::STATE_LAUNCHING;

        $this->logger->info('Playing media on Roku', [
            'session_id' => $this->sessionId,
            'device_id' => $this->device->deviceId,
            'media_url' => $mediaUrl,
            'mime_type' => $mimeType,
        ]);

        try {
            // Play media - this launches MediaPlayer and sends the media
            $result = $this->client->playMedia($mediaUrl, $mimeType, $title, $thumbnail);

            $this->state = self::STATE_PLAYING;
            $this->consecutivePollFailures = 0;
            $this->startPolling();

            $this->logger->info('Media playing on Roku', [
                'session_id' => $this->sessionId,
            ]);

            return $result;
        } catch (\Throwable $e) {
            $this->logger->error('Failed to play media on Roku', [
                'session_id' => $this->sessionId,
                'error' => $e->getMessage(),
            ]);
            $this->state = self::STATE_IDLE;
            throw $e;
        }
    }

    /**
     * Send a keypress command.
     *
     * @param string $key Key name to send
     *
     * @return array<string, mixed> Response data
     *
     * @since 0.12.0
     */
    public function sendKey(string $key): array
    {
        $this->logger->info('Sending key to Roku', [
            'session_id' => $this->sessionId,
            'key' => $key,
        ]);

        try {
            return $this->client->sendKeypress($key);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to send key to Roku', [
                'session_id' => $this->sessionId,
                'key' => $key,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * Launch a channel by its ID.
     *
     * @param string $channelId Numeric Roku channel ID
     *
     * @return array<string, mixed> Response data
     *
     * @since 0.12.0
     */
    public function launchChannel(string $channelId): array
    {
        $this->logger->info('Launching channel on Roku', [
            'session_id' => $this->sessionId,
            'channel_id' => $channelId,
        ]);

        try {
            return $this->client->launchChannel($channelId);
        } catch (\Throwable $e) {
            $this->logger->error('Failed to launch channel on Roku', [
                'session_id' => $this->sessionId,
                'channel_id' => $channelId,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * Pause playback.
     *
     * @return array<string, mixed> Response data
     *
     * @since 0.12.0
     */
    public function pause(): array
    {
        $this->logger->info('Pausing playback', [
            'session_id' => $this->sessionId,
        ]);

        $result = $this->sendKey('Pause');

        $this->state = self::STATE_PAUSED;
        $this->stopPolling();

        return $result;
    }

    /**
     * Resume playback.
     *
     * @return array<string, mixed> Response data
     *
     * @since 0.12.0
     */
    public function play(): array
    {
        $this->logger->info('Resuming playback', [
            'session_id' => $this->sessionId,
        ]);

        $result = $this->sendKey('Play');

        $this->state = self::STATE_PLAYING;
        $this->startPolling();

        return $result;
    }

    /**
     * Stop playback.
     *
     * @return array<string, mixed> Response data
     *
     * @since 0.12.0
     */
    public function stop(): array
    {
        $this->logger->info('Stopping playback', [
            'session_id' => $this->sessionId,
        ]);

        try {
            $result = $this->sendKey('Back');

            $this->state = self::STATE_IDLE;
            $this->stopPolling();
            $this->positionTicks = 0;
            $this->mediaUrl = null;

            return $result;
        } catch (\Throwable $e) {
            $this->logger->error('Failed to stop playback', [
                'session_id' => $this->sessionId,
                'error' => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    /**
     * Get the current player state from the device.
     *
     * @return array<string, mixed> Player state
     *
     * @since 0.12.0
     */
    public function getPlayerState(): array
    {
        try {
            $state = $this->client->getPlayerState();

            // Update internal position if available
            if (isset($state['position'])) {
                // Position is in seconds, convert to ticks (1 tick = 100 nanoseconds)
                $position = is_numeric($state['position']) ? (int)$state['position'] : 0;
                $this->positionTicks = $position * 10000000;
                $this->reportProgress();
            }

            // Update state from player
            if (isset($state['state'])) {
                $playerState = is_string($state['state']) ? $state['state'] : 'Unknown';
                $this->updateStateFromPlayerState($playerState);
            }

            return $state;
        } catch (\Throwable $e) {
            $this->logger->warning('Failed to get player state', [
                'session_id' => $this->sessionId,
                'error' => $e->getMessage(),
            ]);
            return [];
        }
    }

    /**
     * Get current session state.
     *
     * @return string Current state (idle, launching, playing, paused)
     *
     * @since 0.12.0
     */
    public function getState(): string
    {
        return $this->state;
    }

    /**
     * Get session ID.
     *
     * @return string Session identifier
     *
     * @since 0.12.0
     */
    public function getSessionId(): string
    {
        return $this->sessionId;
    }

    /**
     * Get target device.
     *
     * @return RokuDevice Target device
     *
     * @since 0.12.0
     */
    public function getDevice(): RokuDevice
    {
        return $this->device;
    }

    /**
     * Register the manager-side self-teardown notifier (Device-M1).
     *
     * Fired at most once from {@see abandon()} so the owning manager evicts this
     * object from its map and deletes the shared-store row.
     *
     * @param callable(RokuSession): void $handler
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
     * Called after every successful poll; `false` means this session's
     * `casting_sessions` row is gone (replaced/swept) and the local object must
     * {@see abandon()} WITHOUT sending any device command.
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
     * Re-attach constructor: restore the media URL that gates progress
     * reporting, WITHOUT sending any device command. Position is re-derived
     * from the device on the next poll — the device is the truth.
     *
     * @param string $mediaUrl Media URL the session streams
     *
     * @return void
     *
     * @since 1.5.0
     */
    public function restoreMediaContext(string $mediaUrl): void
    {
        $this->mediaUrl = $mediaUrl;
    }

    /**
     * Re-attach constructor: resume player-state polling on a rebuilt session
     * (public seam over the private {@see startPolling()}; re-attaching from a
     * status/control request must never relaunch media).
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
     * Used both by the strike horizon (device unreachable — a Stop command
     * would only fail again) and the row-gone path (the device may be serving a
     * REPLACEMENT session whose playback a Stop would kill). Local timer and
     * context only, then the self-destruct notifier.
     *
     * @return void
     *
     * @since 1.5.0
     */
    public function abandon(): void
    {
        $this->consecutivePollFailures = 0;
        $this->stopPolling();
        $this->state = self::STATE_IDLE;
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
     * One poll tick with orphan discipline (Device-M1).
     *
     * {@see getPlayerState()} cannot throw — its contract is `[]` on any
     * failure — so the empty answer doubles as the strike signal, mirroring the
     * DLNA session's `MAX_CONSECUTIVE_POLL_FAILURES` teardown. After a healthy
     * poll, the shared-store touch answers whether this row still exists; a
     * `false` means another worker's start replaced us (or the sweep collected
     * us) and this object must evict itself rather than poll forever.
     */
    private function pollPlayerStateOnce(): void
    {
        // [S-server-devices-05] Admission control: when the process-wide
        // poll budget is already spent on other sessions' blocking fetches,
        // skip this beat WITHOUT charging a strike — a local congestion skip
        // is not a device failure. The next tick retries in POLL_INTERVAL.
        if (!CastPollBudget::tryBegin()) {
            return;
        }

        try {
            $state = $this->getPlayerState();
        } finally {
            CastPollBudget::end();
        }

        if ($state === []) {
            $this->consecutivePollFailures++;

            if ($this->consecutivePollFailures >= self::MAX_CONSECUTIVE_POLL_FAILURES) {
                $this->logger->error('Roku player-state polling failed repeatedly, ending session', [
                    'session_id' => $this->sessionId,
                    'device_id' => $this->device->deviceId,
                ]);
                $this->abandon();
            }

            return;
        }

        $this->consecutivePollFailures = 0;

        if ($this->onTouch !== null && !($this->onTouch)()) {
            $this->logger->info('Roku session row gone, abandoning local session', [
                'session_id' => $this->sessionId,
                'device_id' => $this->device->deviceId,
            ]);
            $this->abandon();
        }
    }

    /**
     * Update internal state from player state string.
     *
     * @param string $playerState Player state from ECP
     *
     * @return void
     */
    private function updateStateFromPlayerState(string $playerState): void
    {
        $newState = match (strtolower($playerState)) {
            'play' => self::STATE_PLAYING,
            'pause' => self::STATE_PAUSED,
            'stop', 'idle' => self::STATE_IDLE,
            default => $this->state,
        };

        if ($newState !== $this->state) {
            $this->state = $newState;
            $this->logger->debug('Session state changed', [
                'session_id' => $this->sessionId,
                'state' => $this->state,
            ]);
        }
    }

    /**
     * Start polling player state.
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
                $this->pollPlayerStateOnce();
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
     * Stop polling player state.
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
        if ($this->mediaUrl === null) {
            return;
        }

        try {
            $this->playbackController->reportProgress(
                $this->sessionId,
                '',
                $this->positionTicks,
                0, // Duration unknown from player state
                $this->state === self::STATE_PAUSED
            );
        } catch (\Throwable $e) {
            $this->logger->warning('Failed to report progress', [
                'error' => $e->getMessage(),
            ]);
        }
    }
}
