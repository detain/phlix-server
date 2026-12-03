<?php

/**
 * Phlix media server component: WebSocket.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Server\WebSocket;

/**
 * WebSocket event type constants.
 *
 * This class defines all available WebSocket event types used for
 * real-time communication between server and clients.
 *
 * @author Phlix Media Server Team
 * @version 1.0.0
 * @description Defines all WebSocket event type constants for real-time communication.
 *
 * @see WebSocketServer For event handling
 * @see MessageHandler For message routing
 */
final class WebSocketEvents
{
    /*
    |--------------------------------------------------------------------------
    | Connection Events
    |--------------------------------------------------------------------------
    */

    /** @var string Fired when a client successfully connects */
    public const CONNECTED = 'connected';

    /** @var string Fired when a client disconnects from the server */
    public const DISCONNECTED = 'disconnected';

    /** @var string Broadcast when an authenticated client disconnects */
    public const CLIENT_DISCONNECTED = 'client_disconnected';

    /**
     * @var string Sent to an idle peer immediately before the reaper closes
     *      its socket (auth-036: canonizes the pre-existing client-visible
     *      wire literal — the bytes were already 'timeout').
     */
    public const TIMEOUT = 'timeout';

    /*
    |--------------------------------------------------------------------------
    | Authentication Events
    |--------------------------------------------------------------------------
    */

    /** @var string Client requests authentication */
    public const AUTH_REQUEST = 'auth_request';

    /** @var string Authentication was successful */
    public const AUTH_SUCCESS = 'auth_success';

    /** @var string Authentication failed */
    public const AUTH_FAILURE = 'auth_failure';

    /*
    |--------------------------------------------------------------------------
    | Session Events
    |--------------------------------------------------------------------------
    */

    /** @var string A new playback session has started */
    public const SESSION_START = 'session_start';

    /** @var string A playback session has ended */
    public const SESSION_END = 'session_end';

    /** @var string Client joined a session */
    public const SESSION_JOIN = 'session_join';

    /** @var string Client left a session */
    public const SESSION_LEAVE = 'session_leave';

    /*
    |--------------------------------------------------------------------------
    | Playback Events
    |--------------------------------------------------------------------------
    */

    /** @var string Playback started */
    public const PLAYBACK_START = 'playback_start';

    /** @var string Playback paused */
    public const PLAYBACK_PAUSE = 'playback_pause';

    /** @var string Playback stopped */
    public const PLAYBACK_STOP = 'playback_stop';

    /** @var string Playback progress update */
    public const PLAYBACK_PROGRESS = 'playback_progress';

    /** @var string Playback seek performed */
    public const PLAYBACK_SEEK = 'playback_seek';

    /*
    |--------------------------------------------------------------------------
    | SyncPlay Events
    |--------------------------------------------------------------------------
    */

    /** @var string Request to create a SyncPlay group */
    public const SYNCPLAY_CREATE_GROUP = 'syncplay_create_group';

    /** @var string Request to join a SyncPlay group */
    public const SYNCPLAY_JOIN_GROUP = 'syncplay_join_group';

    /** @var string Request to leave a SyncPlay group */
    public const SYNCPLAY_LEAVE_GROUP = 'syncplay_leave_group';

    /** @var string SyncPlay state synchronization */
    public const SYNCPLAY_SYNC_STATE = 'syncplay_sync_state';

    /** @var string SyncPlay sync request */
    public const SYNCPLAY_SYNC_REQUEST = 'syncplay_sync_request';

    /*
    |--------------------------------------------------------------------------
    | General Events
    |--------------------------------------------------------------------------
    */

    /** @var string General error event */
    public const ERROR = 'error';

    /** @var string Ping request */
    public const PING = 'ping';

    /** @var string Pong response */
    public const PONG = 'pong';

    /** @var string General notification */
    public const NOTIFICATION = 'notification';

    /** @var string Library content has been updated */
    public const LIBRARY_UPDATED = 'library_updated';

    /*
    |--------------------------------------------------------------------------
    | Dashboard Events
    |--------------------------------------------------------------------------
    */

    /** @var string Dashboard now playing update broadcast */
    public const DASHBOARD_NOW_PLAYING = 'dashboard_now_playing';

    /** @var string Client subscribes to dashboard now-playing updates */
    public const SUBSCRIBE_DASHBOARD = 'subscribe_dashboard';

    /*
    |--------------------------------------------------------------------------
    | Privileged-vs-public event classification (SV-4.7)
    |--------------------------------------------------------------------------
    |
    | The authoritative split the WebSocket auth gate ({@see MessageHandler::handle})
    | keys off. PUBLIC events may be sent by any (even unauthenticated) client;
    | PRIVILEGED events require an authenticated connection and are rejected with a
    | NOT_AUTHENTICATED error otherwise. Every SyncPlay control message (wire types
    | prefixed with {@see SYNCPLAY_PREFIX}) is privileged.
    */

    /**
     * Wire-type prefix shared by every SyncPlay control message
     * ({@see \Phlix\Session\SyncPlay\Messages}). All such messages are privileged.
     *
     * @var string
     */
    public const SYNCPLAY_PREFIX = 'syncplay_';

    /**
     * Events any client may send without authenticating.
     *
     * @var list<string>
     */
    private const PUBLIC_EVENTS = [
        self::PING,
        self::PONG,
        self::AUTH_REQUEST,
        self::CONNECTED,
    ];

    /**
     * Non-SyncPlay events that require an authenticated connection. SyncPlay
     * control types are covered by the {@see SYNCPLAY_PREFIX} check, not this list.
     *
     * @var list<string>
     */
    private const PRIVILEGED_EVENTS = [
        self::SUBSCRIBE_DASHBOARD,
        self::DASHBOARD_NOW_PLAYING,
        self::PLAYBACK_START,
        self::PLAYBACK_PAUSE,
        self::PLAYBACK_STOP,
        self::PLAYBACK_PROGRESS,
        self::PLAYBACK_SEEK,
        self::SESSION_START,
        self::SESSION_END,
        self::SESSION_JOIN,
        self::SESSION_LEAVE,
    ];

    /**
     * Whether an event type may be sent by an unauthenticated client.
     *
     * @param string $type The wire event type.
     * @return bool True for ping/pong/auth_request/connected.
     */
    public static function isPublic(string $type): bool
    {
        return in_array($type, self::PUBLIC_EVENTS, true);
    }

    /**
     * Whether an event type requires an authenticated connection.
     *
     * Privileged = every SyncPlay control message (prefixed with
     * {@see SYNCPLAY_PREFIX}) plus the explicit {@see PRIVILEGED_EVENTS} set
     * (dashboard subscription, playback/session updates). Public events
     * ({@see isPublic}) are never privileged.
     *
     * @param string $type The wire event type.
     * @return bool True if the event must be gated behind authentication.
     */
    public static function isPrivileged(string $type): bool
    {
        if (self::isPublic($type)) {
            return false;
        }

        if (str_starts_with($type, self::SYNCPLAY_PREFIX)) {
            return true;
        }

        return in_array($type, self::PRIVILEGED_EVENTS, true);
    }

    /**
     * Private constructor to prevent instantiation.
     *
     * This class only contains constants and should not be instantiated.
     *
     * @codeCoverageIgnore
     */
    private function __construct()
    {
        // Prevent instantiation - constants only
    }
}
