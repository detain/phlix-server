<?php

/**
 * Phlix media server component: SyncPlay.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Session\SyncPlay;

use Phlix\Auth\UserRepository;
use Phlix\Common\Logger\StructuredLogger;
use Phlix\Common\Token;
use Phlix\Server\WebSocket\Connection;
use Phlix\Server\WebSocket\ConnectionInterface;
use Phlix\Server\WebSocket\ConnectionPool;
use Phlix\Server\WebSocket\MessageHandler;
use Phlix\Server\WebSocket\SyncPlay\JoinPasswordThrottle;

/**
 * SyncPlayManager - Main manager for SyncPlay group watching functionality
 *
 * This class orchestrates synchronized group watching sessions where multiple users
 * can watch content together remotely. The host controls playback (play, pause, seek)
 * and all members receive synchronized playback commands.
 *
 * ## Architecture Overview
 *
 * SyncPlay uses a host-controlled model where only the group host can initiate
 * playback commands. Non-host members receive these commands via WebSocket
 * broadcasts and adjust their local playback to match.
 *
 * ## Time Synchronization
 *
 * The TimeSync component handles NTP-style time synchronization to ensure all
 * clients can calculate accurate playback positions despite network latency.
 *
 * ## Group Lifecycle
 *
 * 1. Host creates group → receives sp_* group ID
 * 2. Members join using group ID and optional password
 * 3. Host controls playback → broadcasts to all members
 * 4. Members leave or host leaves → group state updated
 * 5. Empty groups are automatically cleaned up
 *
 * ## Cross-process ingestion (S445 write-through bridge)
 *
 * In the WS worker this manager is the single authority on live group state
 * and never reads the DB; REST workers PUBLISH their persisted mutations as
 * frames to applyBridgeFrame(). In an HTTP worker the same class serves the
 * REST rails, which hydrate via adoptGroupFromSerialized() before mutating.
 * Model, ordering and loss posture: docs/dev/SYNCPLAY_WRITE_THROUGH_BRIDGE.md.
 *
 * ## Dialect SSOT (LW-082-c cite)
 *
 * The message vocabulary handled here (`syncplay_*` types) is defined by
 * {@see Messages} on this host; the canonical estate-wide catalog is
 * `Phlix\Shared\Relay\SyncPlayDialect` in the `phlix-shared` package master
 * — the single source the hub relay (`:8804`) and the `@phlix/syncplay`
 * client package are being aligned onto (rows LW-082-b/-d). Server-side
 * constant aliases onto it ride the next shared re-vendor; until then this
 * copy is authoritative at runtime and kept in lockstep by the wiring
 * guard tests, so treat any new type as a SHARED-MODULE + Messages edit.
 *
 * @author Phlix Development Team
 *
 * @see GroupState For individual group state management
 * @see TimeSync For time synchronization logic
 * @see Messages For WebSocket message type definitions
 */
class SyncPlayManager
{
    /**
     * Default position tolerance in milliseconds.
     *
     * If a member's playback position differs from the host's by more than
     * this tolerance, they are considered "out of sync".
     */
    private const DEFAULT_POSITION_TOLERANCE = 2000;

    /**
     * Maximum number of SyncPlay groups allowed per server instance.
     *
     * This limit prevents resource exhaustion on the server.
     */
    private const MAX_GROUPS = 100;

    /**
     * Group inactivity timeout in seconds.
     *
     * Groups with no activity (no members checking in) for this duration
     * will be automatically removed during cleanup.
     */
    private const GROUP_TIMEOUT = 3600;

    /** @var array<string, GroupState> Active groups indexed by group ID */
    private array $groups = [];

    /** @var array<string, string> Member ID to group ID mapping */
    private array $memberToGroup = [];

    /** @var array<string, string> Connection ID to member ID reverse mapping */
    private array $connectionToMember = [];

    /**
     * Process-wide aggregate estimator. The live wire advisory replies use
     * the PER-MEMBER estimators below (S-server-auth-26 / auth-022); this
     * instance exists for getStats() scaffolding (SPEC §4.5: stats, not a
     * §4 wire frame) and is fed the same honest observations so its snapshot
     * describes real measurements across all members.
     *
     * @var TimeSync Time synchronization handler for playback sync
     */
    private TimeSync $timeSync;

    /**
     * Per-member advisory estimators (S-server-auth-26 / auth-022).
     *
     * One TimeSync instance per authenticated member id, so two members
     * sharing a worker never share estimation state. Fed ONLY with what the
     * server honestly observes on that member's own time_ping traffic
     * (TimeSync::recordClockObservation()).
     *
     * Lifecycle, stated precisely: an entry is CREATED ON FIRST HONEST
     * OBSERVATION for any authenticated pinger — group membership is not
     * required, because handleTimePing observes without a group and only
     * handleTimeSync answers with one — and is REAPED at every
     * $memberToGroup teardown site. The key space is therefore a superset
     * of the joined-member set (an authenticated pinger with no group holds
     * an entry until it leaves through any indexed teardown path), bounded
     * by the distinct authenticated user-ids on this worker.
     *
     * @var array<string, TimeSync>
     */
    private array $memberTimeSyncs = [];

    /** @var MessageHandler|null WebSocket message handler for broadcasts */
    private ?MessageHandler $messageHandler = null;

    /** @var StructuredLogger|null Optional structured logger for debugging */
    private ?StructuredLogger $logger;

    /** @var int Position tolerance in milliseconds for sync detection */
    private int $positionTolerance;

    /** @var SyncPlaySnapshotService|null Snapshot service for DB publishing (SP5) */
    private ?SyncPlaySnapshotService $snapshotService = null;

    /**
     * MED-2 (SyncPlay audit): active-admin lookup used by the `group_list`
     * visibility filter. Null (legacy/unwired constructions) FAILS CLOSED —
     * nobody resolves as admin, so the members-only rule still holds.
     *
     * @var UserRepository|null
     */
    private ?UserRepository $adminUsers;

    /**
     * S445 write-through bridge: last applied frame stamp per group id
     * (group id → issued_at_ms of the newest applied/adopted bridge frame).
     * Re-delivered or out-of-order frames carry an older-or-equal stamp and
     * are dropped, which is what makes bridge application idempotent. An entry
     * whose group id is absent from $groups is a DELETE tombstone; stale
     * tombstones are pruned by cleanupStaleGroups().
     *
     * @var array<string, int>
     */
    private array $bridgeStamps = [];

    /**
     * R17-04: sliding-window ceiling on FAILED group-join password attempts
     * per connection. When a connection trips it, the socket is reject-closed
     * (same inline-close discipline as the WS_CONNECT handshake limiter).
     * Process-local by design: the `:8097` worker is count=1.
     */
    private JoinPasswordThrottle $joinPasswordThrottle;

    public function __construct(
        ?StructuredLogger $logger = null,
        int $positionTolerance = self::DEFAULT_POSITION_TOLERANCE,
        ?UserRepository $adminUsers = null
    ) {
        $this->logger = $logger;
        $this->positionTolerance = $positionTolerance;
        $this->adminUsers = $adminUsers;
        $this->timeSync = new TimeSync();
        $this->joinPasswordThrottle = new JoinPasswordThrottle();
    }

    /**
     * Initialize with a message handler for broadcasting.
     *
     * Sets up the message handler and registers all WebSocket event listeners
     * for SyncPlay message types.
     *
     * @param MessageHandler $messageHandler WebSocket message handler for broadcasts
     * @return void
     *
     * @example
     * ```php
     * $manager = new SyncPlayManager();
     * $manager->initialize($messageHandler);
     * ```
     */
    public function initialize(MessageHandler $messageHandler): void
    {
        $this->messageHandler = $messageHandler;
        $this->registerMessageHandlers();
    }

    /**
     * Set the snapshot service for DB publishing (SP5).
     *
     * The snapshot service is used to publish group state changes to the
     * database after each mutation. This allows HTTP/REST workers to read
     * the authoritative state from the WS worker.
     *
     * @param SyncPlaySnapshotService $service The snapshot service
     * @return void
     */
    public function setSnapshotService(SyncPlaySnapshotService $service): void
    {
        $this->snapshotService = $service;
    }

    /**
     * Publish a snapshot for a specific group to the database.
     *
     * Called internally after mutations if a snapshot service is configured.
     *
     * @param string $groupId The group ID to publish
     * @return void
     */
    private function publishSnapshot(string $groupId): void
    {
        if ($this->snapshotService === null) {
            return;
        }

        $group = $this->groups[$groupId] ?? null;
        if ($group !== null) {
            $this->snapshotService->publishGroup($group);
        }
    }

    /**
     * Remove a group snapshot from the database.
     *
     * @param string $groupId The group ID to remove
     * @return void
     */
    private function removeSnapshot(string $groupId): void
    {
        $this->snapshotService?->removeGroup($groupId);
    }

    // -----------------------------------------------------------------
    // S445 write-through bridge (REST → this manager)
    //
    // The WS worker (count=1) is the single authority on live in-memory
    // group state; it never reads the DB. REST workers persist to the
    // snapshot store and then PUBLISH one bridge frame per mutation; the
    // frame arrives here already validated by SyncPlayBridge::parse() via
    // SyncPlayBridgeListener. Application is idempotent (stamp-gated) and
    // merge-conservative: an existing live group keeps its WS-owned
    // facets (media, playback, queue, chat, live connection ids) and only
    // adopts the REST-owned facets the publisher just wrote (membership
    // set, host). A group the worker has never seen is adopted wholesale.
    // See docs/dev/SYNCPLAY_WRITE_THROUGH_BRIDGE.md.
    // -----------------------------------------------------------------

    /**
     * Apply one validated bridge frame (listener applier entry point).
     *
     * @param array<string, mixed> $frame output of SyncPlayBridge::parse()
     * @return bool true when the frame was applied or intentionally skipped
     *              (stale/duplicate); false only on malformed content
     */
    public function applyBridgeFrame(array $frame): bool
    {
        $op = $frame['op'] ?? null;
        $stamp = $frame['issued_at_ms'] ?? null;
        if (!is_string($op) || !is_int($stamp)) {
            return false;
        }

        if ($op === SyncPlayBridge::OP_GROUP_DELETE) {
            $groupId = $frame['group_id'] ?? null;

            return is_string($groupId) && $this->applyBridgeGroupDelete($groupId, $stamp);
        }

        if ($op === SyncPlayBridge::OP_GROUP_UPSERT) {
            $group = $frame['group'] ?? null;
            if (!is_array($group)) {
                return false;
            }

            // Frames reach here via SyncPlayBridge::parse(), which decoded a
            // JSON object — top-level keys are strings; GroupState::deserialize
            // validates the shape on install.
            /** @var array<string, mixed> $groupState */
            $groupState = $group;

            return $this->applyBridgeGroupUpsert($groupState, $stamp);
        }

        return false;
    }

    /**
     * Install a group from serialized state as the base for a REST
     * read-modify-write (HTTP side only — never called by the WS worker).
     *
     * The snapshot row is the REST-owned durable record; adopting it lets the
     * local manager run its UNCHANGED join/leave logic (password check,
     * capacity, idempotent re-join, host election) against live truth instead
     * of a per-process phantom. Stamps are bridge-traffic bookkeeping and are
     * deliberately untouched here.
     *
     * @param array<string, mixed> $serialized GroupState::serialize() shape
     * @return bool true when the group is now present in the local table
     */
    public function adoptGroupFromSerialized(array $serialized): bool
    {
        return $this->installSerializedGroup($serialized, true);
    }

    /**
     * Read the live GroupState object (persist/publish step of the REST rail
     * needs the object, not just the public getState() shape).
     */
    public function getGroup(string $groupId): ?GroupState
    {
        return $this->groups[$groupId] ?? null;
    }

    /**
     * Upsert semantics: merge REST-owned facets into the live group, or adopt
     * wholesale when this worker has never seen it (also self-heals a frame
     * lost while the WS worker was restarting, once ANY later mutation for
     * that group lands).
     *
     * @param array<string, mixed> $serialized GroupState::serialize() shape from the frame
     */
    private function applyBridgeGroupUpsert(array $serialized, int $stamp): bool
    {
        $groupId = $serialized['id'] ?? null;
        if (!is_string($groupId) || $groupId === '') {
            return false;
        }

        $last = $this->bridgeStamps[$groupId] ?? null;
        if ($last !== null && $stamp <= $last) {
            // Duplicate or late-delivered frame — re-applying could resurrect
            // facets a newer frame already superseded. Idempotent skip.
            return true;
        }

        if (!isset($this->groups[$groupId]) && count($this->groups) >= self::MAX_GROUPS) {
            // A bridge adopt of a NEW group is a join the live worker did not
            // gate itself — honor MAX_GROUPS all the same so the bridge can
            // never be a back door around the resource ceiling.
            $this->log('warning', 'Bridge upsert refused: group limit reached', ['group_id' => $groupId]);

            return false;
        }

        $applied = $this->installSerializedGroup($serialized, false);
        if ($applied) {
            $this->bridgeStamps[$groupId] = $stamp;
        }

        return $applied;
    }

    /**
     * Delete semantics: drop the live group and its member/connection
     * indexes, leaving a stamp as tombstone so a re-delivered (or reordered,
     * publish-1-after-publish-2) upsert for the same instant cannot resurrect
     * it through the staleness gate.
     */
    private function applyBridgeGroupDelete(string $groupId, int $stamp): bool
    {
        $last = $this->bridgeStamps[$groupId] ?? null;
        if ($last !== null && $stamp <= $last) {
            return true;
        }

        $group = $this->groups[$groupId] ?? null;
        if ($group !== null) {
            $this->unindexGroup($group, $groupId);
            unset($this->groups[$groupId]);
            $this->log('info', 'Group removed (bridge delete)', ['group_id' => $groupId]);
        }

        $this->bridgeStamps[$groupId] = $stamp;

        return true;
    }

    /**
     * Deserialize + install a group.
     *
     * On the WS-side apply path ($mergeIntoExisting = false) an already-live
     * group is merged facet-wise (REST owns membership; the live worker owns
     * playback and its own connection ids). On the REST-side hydrate path
     * ($mergeIntoExisting = true) the snapshot row simply IS the truth the
     * rail will modify, so it installs wholesale.
     *
     * @param array<string, mixed> $serialized
     */
    private function installSerializedGroup(array $serialized, bool $mergeIntoExisting): bool
    {
        try {
            $incoming = GroupState::deserialize($serialized);
        } catch (\Throwable $e) {
            $this->log('warning', 'Bridge frame carries un-deserializable group', [
                'error' => $e->getMessage(),
            ]);

            return false;
        }

        $groupId = $incoming->getId();
        $existing = $this->groups[$groupId] ?? null;

        if ($existing === null || $mergeIntoExisting) {
            if ($existing !== null) {
                $this->unindexGroup($existing, $groupId);
            }
            $this->groups[$groupId] = $incoming;
            $this->indexGroup($incoming, $groupId);

            return true;
        }

        // Merge: membership set + host are the REST-owned facets the publisher
        // just durably wrote. Everything else (media, playback, queue, chat,
        // activity clock, live connection ids) stays with the WS worker that
        // owns the sockets.
        foreach ($existing->getMembers() as $memberId => $member) {
            $memberId = (string) $memberId;
            if (!$incoming->hasMember($memberId)) {
                $connectionId = $member['connection_id'] ?? null;
                if ($this->isLiveConnectedMember($connectionId, $memberId)) {
                    // MED-1(2) — REFUSE THE SILENT EVICTION OF A LIVE SOCKET.
                    // REST owns the durable membership set, but a blob that omits
                    // a member this worker still holds an open connection for is
                    // precisely the "kick the room" shape the bridge tripwire
                    // exists to contain. The membership is KEPT and the omission
                    // logged loud. This stays convergent: a legitimate REST leave
                    // has already dropped the member from the durable snapshot,
                    // and the live copy sheds them when the socket ends — the
                    // member's own WS leave or onConnectionClose → leaveGroup →
                    // publish. Rejecting the whole frame instead was considered
                    // and dropped: it would block legitimate leaves just as hard
                    // as forged ones.
                    $this->log('warning', 'Bridge merge omitted a live-connected member; membership kept', [
                        'group_id' => $groupId,
                        'member_id' => $memberId,
                    ]);
                    continue;
                }
                $existing->removeMember($memberId);
                unset($this->memberToGroup[$memberId]);
                unset($this->memberTimeSyncs[$memberId]);
                if (is_string($connectionId) && ($this->connectionToMember[$connectionId] ?? null) === $memberId) {
                    unset($this->connectionToMember[$connectionId]);
                }
            }
        }

        foreach ($incoming->getMembers() as $memberId => $member) {
            $memberId = (string) $memberId;
            $memberName = is_string($member['name'] ?? null) ? $member['name'] : 'Unknown';
            $memberConnection = is_string($member['connection_id'] ?? null) ? $member['connection_id'] : null;

            if ($existing->hasMember($memberId)) {
                $liveConnection = $existing->getMember($memberId)['connection_id'] ?? null;
                $updates = ['name' => $memberName, 'is_active' => true];
                if (!is_string($liveConnection) && $memberConnection !== null) {
                    $updates['connection_id'] = $memberConnection;
                }
                $existing->updateMember($memberId, $updates);
                $this->memberToGroup[$memberId] = $groupId;
                if (is_string($liveConnection)) {
                    $this->connectionToMember[$liveConnection] = $memberId;
                }

                continue;
            }

            if ($existing->addMember($memberId, ['name' => $memberName, 'connection_id' => $memberConnection])) {
                $this->memberToGroup[$memberId] = $groupId;
                if ($memberConnection !== null) {
                    $this->connectionToMember[$memberConnection] = $memberId;
                }
            }
        }

        $hostId = $incoming->getHostId();
        if (is_string($hostId) && $existing->hasMember($hostId) && $existing->getHostId() !== $hostId) {
            $existing->setHost($hostId);
        }

        return true;
    }

    /**
     * Add a group's members (and known connections) to the reverse indexes.
     */
    private function indexGroup(GroupState $group, string $groupId): void
    {
        foreach ($group->getMembers() as $memberId => $member) {
            $this->memberToGroup[(string) $memberId] = $groupId;
            $connectionId = $member['connection_id'] ?? null;
            if (is_string($connectionId)) {
                $this->connectionToMember[$connectionId] = (string) $memberId;
            }
        }
    }

    /**
     * Drop a group's members (and its members' connections) from the reverse
     * indexes. Only removes a connection mapping that still points at this
     * group's member, so a newer join elsewhere is never clobbered.
     */
    private function unindexGroup(GroupState $group, string $groupId): void
    {
        foreach ($group->getMembers() as $memberId => $member) {
            $memberId = (string) $memberId;
            if (($this->memberToGroup[$memberId] ?? null) === $groupId) {
                unset($this->memberToGroup[$memberId]);
                unset($this->memberTimeSyncs[$memberId]);
            }
            $connectionId = $member['connection_id'] ?? null;
            if (is_string($connectionId) && ($this->connectionToMember[$connectionId] ?? null) === $memberId) {
                unset($this->connectionToMember[$connectionId]);
            }
        }
    }

    /**
     * Is this connection id an OPEN socket on this worker mapped to exactly this
     * member? That is the MED-1(2) eviction-guard condition: only members with a
     * real viewer behind a live socket are protected from a bridge merge that
     * omits them; phantom/idle entries stay fully REST-owned.
     */
    private function isLiveConnectedMember(mixed $connectionId, string $memberId): bool
    {
        if (!is_string($connectionId) || $connectionId === '') {
            return false;
        }

        if (($this->connectionToMember[$connectionId] ?? null) !== $memberId) {
            return false;
        }

        return ConnectionPool::getInstance()->get($connectionId) !== null;
    }

    /**
     * Register WebSocket message handlers for all SyncPlay message types.
     *
     * This method binds the message handler to handle incoming WebSocket messages
     * for group management and playback control.
     *
     * @return void
     */
    private function registerMessageHandlers(): void
    {
        if ($this->messageHandler === null) {
            return;
        }
        /** @var MessageHandler $messageHandler */
        $messageHandler = $this->messageHandler;

        $handler = function (ConnectionInterface $connection, array $payload) {
            $this->handleMessage($connection, $payload);
        };

        $messageHandler->on(Messages::TYPE_GROUP_CREATE, $handler);
        $messageHandler->on(Messages::TYPE_GROUP_JOIN, $handler);
        $messageHandler->on(Messages::TYPE_GROUP_LEAVE, $handler);
        $messageHandler->on(Messages::TYPE_PLAYBACK_PLAY, $handler);
        $messageHandler->on(Messages::TYPE_PLAYBACK_PAUSE, $handler);
        $messageHandler->on(Messages::TYPE_PLAYBACK_SEEK, $handler);
        $messageHandler->on(Messages::TYPE_PLAYBACK_QUEUE, $handler);
        $messageHandler->on(Messages::TYPE_CHAT_MESSAGE, $handler);
        $messageHandler->on(Messages::TYPE_CHAT_TYPING, $handler);
        $messageHandler->on(Messages::TYPE_TIME_PING, $handler);
        $messageHandler->on(Messages::TYPE_HOST_TRANSFER, $handler);
        $messageHandler->on(Messages::TYPE_PLAYBACK_SYNC, $handler);
        $messageHandler->on(Messages::TYPE_TIME_SYNC, $handler);
        $messageHandler->on(Messages::TYPE_GROUP_LIST, $handler);
    }

    /**
     * Handle incoming WebSocket message from a client connection.
     *
     * Routes the message to the appropriate handler based on message type.
     * All exceptions are caught: the peer receives a fixed generic
     * HANDLER_ERROR frame (R17-03 — exception text never reaches the wire)
     * while the real cause is logged server-side only.
     *
     * @param ConnectionInterface $connection The WebSocket connection that sent the message
     * @param array<string, mixed> $payload The decoded message payload
     * @return void
     *
     * @see Messages For all valid message type constants
     */
    protected function handleMessage(ConnectionInterface $connection, array $payload): void
    {
        $type = $payload['type'] ?? '';

        try {
            switch ($type) {
                case Messages::TYPE_GROUP_CREATE:
                    $this->handleGroupCreate($connection, $payload);
                    break;

                case Messages::TYPE_GROUP_JOIN:
                    $this->handleGroupJoin($connection, $payload);
                    break;

                case Messages::TYPE_GROUP_LEAVE:
                    $this->handleGroupLeave($connection, $payload);
                    break;

                case Messages::TYPE_PLAYBACK_PLAY:
                    $this->handlePlaybackPlay($connection, $payload);
                    break;

                case Messages::TYPE_PLAYBACK_PAUSE:
                    $this->handlePlaybackPause($connection, $payload);
                    break;

                case Messages::TYPE_PLAYBACK_SEEK:
                    $this->handlePlaybackSeek($connection, $payload);
                    break;

                case Messages::TYPE_PLAYBACK_QUEUE:
                    $this->handlePlaybackQueue($connection, $payload);
                    break;

                case Messages::TYPE_CHAT_MESSAGE:
                    $this->handleChatMessage($connection, $payload);
                    break;

                case Messages::TYPE_TIME_PING:
                    $this->handleTimePing($connection, $payload);
                    break;

                case Messages::TYPE_CHAT_TYPING:
                    $this->handleChatTyping($connection, $payload);
                    break;

                case Messages::TYPE_HOST_TRANSFER:
                    $this->handleHostTransfer($connection, $payload);
                    break;

                case Messages::TYPE_PLAYBACK_SYNC:
                    $this->handlePlaybackSync($connection, $payload);
                    break;

                case Messages::TYPE_TIME_SYNC:
                    $this->handleTimeSync($connection, $payload);
                    break;

                case Messages::TYPE_GROUP_LIST:
                    $this->handleGroupList($connection, $payload);
                    break;

                default:
                    $this->sendError($connection, 'UNKNOWN_MESSAGE', 'Unknown message type');
            }
        } catch (\Throwable $e) {
            // R17-03 law (review server__secnet, SRV-M21): the wire never
            // carries exception text. Exception strings in this codebase
            // class carry SQL fragments, file paths, and other users' data;
            // the real cause is logged server-side below and the peer gets
            // the SAME fixed generic sentence the guarded sibling layer
            // `MessageHandler::reportHandlerFailure()` sends, so a throwing
            // subhandler is indistinguishable on the wire from any other
            // transport failure — and indistinguishable to nobody in the log.
            $this->sendError($connection, 'HANDLER_ERROR', 'An internal error occurred while processing this message.');
            $this->log('error', 'Message handler error', [
                'type' => $type,
                'exception' => get_class($e),
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Create a new SyncPlay group.
     *
     * Creates a new group with the specified name and optional password protection.
     * If memberId and memberName are provided, the creator is automatically added
     * as the first member and designated as the host.
     *
     * @param string $name The display name for the group (max 255 chars recommended)
     * @param string|null $password Optional PLAINTEXT password to protect the group
     *     (hashed server-side; null for open groups)
     * @param string|null $memberId The member ID of the group creator (null if not joining)
     * @param string|null $memberName The display name of the creator (defaults to 'Host')
     * @param string|null $connectionId Socket id to bind the host's broadcasts to
     * @param string|null $passwordHash HIGH-1 (SPEC §4): canonical SHA-256 hex
     *     gate stored VERBATIM; wins over the plaintext $password when both are
     *     set. Non-canonical values throw (fail-fast API law).
     * @return array{success: true, group: array<string, mixed>}|array{success: false, error: string,
     *     error_code?: string} Result with group state or error
     *
     * @example
     * ```php
     * // Create a group without password
     * $result = $manager->createGroup('Movie Night');
     *
     * // Create a protected group with the creator as host
     * $result = $manager->createGroup('Private Watch Party', 'secret123', 'user_1', 'Host');
     * ```
     */
    public function createGroup(
        string $name,
        ?string $password = null,
        ?string $memberId = null,
        ?string $memberName = null,
        ?string $connectionId = null,
        ?string $passwordHash = null
    ): array {
        // HIGH-1 (SPEC §4): the spec gate `password_hash` is a canonical digest
        // stored VERBATIM; the legacy `password` plaintext is hashed
        // server-side. The boundary parser normalizes before calling; this
        // guard is the fail-fast API law — no non-canonical value can ever
        // become a stored gate through any rail.
        if ($passwordHash !== null && !GroupState::isCanonicalPasswordHash($passwordHash)) {
            throw new \InvalidArgumentException(
                'createGroup(): passwordHash must be a canonical 64-char lowercase hex digest'
            );
        }

        // SH-016 — display-name length cap at the domain choke point: both
        // rails (WS handleGroupCreate and REST SyncPlayController::create)
        // inherit it, and the refusal rides the existing syncplay.create_
        // failed envelope — no new wire codes. The slots are named so the
        // message tells the client which one was too long.
        foreach (['Group name' => $name, 'Member name' => $memberName ?? ''] as $slot => $candidate) {
            if (strlen((string) $candidate) > GroupState::MAX_NAME_BYTES) {
                return [
                    'success' => false,
                    'error' => sprintf('%s exceeds the %d-byte cap', $slot, GroupState::MAX_NAME_BYTES),
                    'error_code' => 'syncplay.create_failed',
                ];
            }
        }

        if (count($this->groups) >= self::MAX_GROUPS) {
            return [
                'success' => false,
                'error' => 'This server can\'t create more watch groups right now.',
                'error_code' => 'syncplay.group_limit_reached',
            ];
        }

        $groupId = $this->generateGroupId();
        $passwordHash = $passwordHash ?? ($password !== null ? GroupState::hashPassword($password) : null);

        $group = new GroupState(
            $groupId,
            $name,
            $passwordHash,
            $this->positionTolerance
        );

        // Add creator as first member and host
        if ($memberId !== null) {
            $group->addMember($memberId, [
                'name' => $memberName ?? 'Host',
                'connection_id' => $connectionId,
            ]);
            $group->setHost($memberId);
            $this->memberToGroup[$memberId] = $groupId;
            if ($connectionId !== null) {
                $this->connectionToMember[$connectionId] = $memberId;
            }
        }

        $this->groups[$groupId] = $group;

        $this->log('info', 'Group created', [
            'group_id' => $groupId,
            'name' => $name,
        ]);

        // SP5: Publish snapshot so HTTP workers can read the authoritative state
        $this->publishSnapshot($groupId);

        return [
            'success' => true,
            'group' => $group->getState(),
        ];
    }

    /**
     * Join an existing SyncPlay group.
     *
     * Adds a member to the specified group. If the group requires a password,
     * it must be provided and verified before joining succeeds.
     *
     * S289 — the join is IDEMPOTENT for an identity that is already a member: it
     * refreshes that member's display name, re-points its connection to the calling
     * socket, and returns success instead of an "already a member" error. One human
     * therefore never becomes two members — across the REST and WS transports, on a
     * reconnect, or across two tabs of one account (the most-recent connection
     * receives broadcasts).
     *
     * @param string $groupId The group ID to join (format: sp_*)
     * @param string $memberId Unique identifier for the member joining
     * @param string $memberName Display name for the member
     * @param string|null $password Optional PLAINTEXT password if group is protected
     * @param string|null $connectionId Socket id to bind the member's broadcasts to
     * @param string|null $passwordHash HIGH-1 (SPEC §4): the joiner's canonical
     *     SHA-256 hex gate, compared VERBATIM; wins over $password when both
     *     are set. Must be canonical or the call throws (fail-fast API law).
     * @return array{success: true, group: array<string, mixed>}|array{success: false, error: string,
     *     error_code?: string} Result with group state or error
     *
     * @example
     * ```php
     * $result = $manager->joinGroup('sp_abc123def456', 'member_2', 'Guest User');
     *
     * // Join a password-protected group
     * $result = $manager->joinGroup('sp_abc123', 'member_2', 'Guest', 'secret');
     * ```
     */
    public function joinGroup(
        string $groupId,
        string $memberId,
        string $memberName,
        ?string $password = null,
        ?string $connectionId = null,
        ?string $passwordHash = null
    ): array {
        if ($passwordHash !== null && !GroupState::isCanonicalPasswordHash($passwordHash)) {
            throw new \InvalidArgumentException(
                'joinGroup(): passwordHash must be a canonical 64-char lowercase hex digest'
            );
        }

        // SH-016 — display-name cap before the lookup: the guard covers the
        // S289 idempotent-rejoin branch too, where memberName REFRESHES the
        // stored record (an uncapped rename path otherwise). The refusal
        // rides the existing syncplay.join_failed envelope — no new codes.
        if (strlen($memberName) > GroupState::MAX_NAME_BYTES) {
            return [
                'success' => false,
                'error' => sprintf('Member name exceeds the %d-byte cap', GroupState::MAX_NAME_BYTES),
                'error_code' => 'syncplay.join_failed',
            ];
        }

        $group = $this->groups[$groupId] ?? null;

        if ($group === null) {
            return ['success' => false, 'error' => 'Group not found.', 'error_code' => 'syncplay.group_not_found'];
        }

        if ($group->hasMember($memberId)) {
            // S289 — a member whose (JWT-subject) identity is ALREADY in this group
            // re-joins IDEMPOTENTLY instead of erroring: keep the single member,
            // refresh the display name, and re-point that member's connection to the
            // CURRENT socket. This is what makes the same human over REST and WS, a
            // reconnect (S283 backoff opens a fresh connection id), or two tabs of one
            // account all collapse to EXACTLY ONE member — and, because
            // broadcastToGroup() resolves the one stored connection_id per member, the
            // most-recent connection is the one that receives broadcasts. No re-entry
            // password/capacity gate applies: they are already a member.
            if ($connectionId !== null) {
                $previousConn = $group->getMember($memberId)['connection_id'] ?? null;
                if (is_string($previousConn) && $previousConn !== $connectionId) {
                    unset($this->connectionToMember[$previousConn]);
                }
                $this->connectionToMember[$connectionId] = $memberId;
            }

            $updates = ['name' => $memberName, 'is_active' => true];
            if ($connectionId !== null) {
                $updates['connection_id'] = $connectionId;
            }
            $group->updateMember($memberId, $updates);

            $this->memberToGroup[$memberId] = $groupId;

            $this->publishSnapshot($groupId);

            return [
                'success' => true,
                'group' => $group->getState(),
            ];
        }

        // New member: verify entry conditions before admitting.
        // HIGH-1 (SPEC §4): a canonical wire digest presented by the client is
        // compared VERBATIM; the legacy plaintext field keeps its server-side
        // hash comparison. Either shape now gates the join — pre-fix, the WS
        // handlers read only `password`, so a spec client's gate arrived as
        // null and protected rooms joined over WS were effectively PUBLIC.
        if ($group->hasPassword()) {
            $gatePasses = $passwordHash !== null
                ? $group->verifyPasswordHash($passwordHash)
                : $group->verifyPassword($password ?? '');
            if (!$gatePasses) {
                return [
                    'success' => false,
                    // SH-041 R2: the un-dotted shape is a WIRE CONTRACT, not free
                    // copy — the vendored @phlix/ui consumer strict-equality
                    // matches this exact prose (src/api/syncplay.ts
                    // isSyncPlayInvalidPassword: body.error === 'Invalid
                    // password') to arm its re-prompt branch, on BOTH the REST
                    // passthrough and the WS frame message. Pinned by
                    // SyncPlayJoinRejectionWireContractTest. Do not punctuate.
                    'error' => 'Invalid password',
                    'error_code' => 'syncplay.invalid_password',
                ];
            }
        }

        if ($group->getMemberCount() >= GroupState::MAX_MEMBERS) {
            return ['success' => false, 'error' => 'Group is full.', 'error_code' => 'syncplay.group_full'];
        }

        // MED-3 — JOIN IMPLIES LEAVE. An identity re-homing to a second room must
        // first fully detach from its previous one (host election, empty-group
        // teardown, snapshot publish — all via the existing leaveGroup
        // mechanics). Without this, memberToGroup[$memberId] is simply
        // overwritten below and the old group keeps an unreachable ghost member:
        // permanently subscribed to the old room's broadcasts, polluting its
        // roster and capacity.
        $previousGroupId = $this->memberToGroup[$memberId] ?? null;
        if ($previousGroupId !== null && $previousGroupId !== $groupId) {
            $this->leaveGroup($memberId);
        }

        $memberData = [
            'name' => $memberName,
            'connection_id' => $connectionId,
        ];

        if (!$group->addMember($memberId, $memberData)) {
            return ['success' => false, 'error' => 'Failed to join group.'];
        }

        $this->memberToGroup[$memberId] = $groupId;
        if ($connectionId !== null) {
            $this->connectionToMember[$connectionId] = $memberId;
        }

        $this->log('info', 'Member joined group', [
            'group_id' => $groupId,
            'member_id' => $memberId,
        ]);

        // Broadcast join to group
        $this->broadcastToGroup($groupId, Messages::TYPE_INFO, [
            'message' => $this->announcementName($memberName) . ' joined the group',
            'member_id' => $memberId,
            'member_name' => $memberName,
        ], [$memberId]);

        // SP5: Publish snapshot so HTTP workers can read the authoritative state
        $this->publishSnapshot($groupId);

        return [
            'success' => true,
            'group' => $group->getState(),
        ];
    }

    /**
     * Display name used in join/leave ANNOUNCEMENT copy (review minor 51).
     *
     * A member without a usable display name announces as "A viewer" instead
     * of leaking the internal "Unknown" sentinel into human-facing chat text.
     * The wire member_name key and the roster keep their recorded value —
     * only the announcement sentence is affected.
     */
    private function announcementName(mixed $memberName): string
    {
        return is_string($memberName) && trim($memberName) !== '' && $memberName !== 'Unknown'
            ? $memberName
            : 'A viewer';
    }

    /**
     * Remove a member from their current SyncPlay group.
     *
     * If the member is the host and other members remain, a new host will be
     * automatically elected (oldest member). If no members remain, the group
     * is deleted.
     *
     * @param string $memberId The ID of the member leaving
     * @return array{success: true, message?: string}|array{success: false, error: string} Result with message or error
     *
     * @example
     * ```php
     * $result = $manager->leaveGroup('member_2');
     * ```
     */
    public function leaveGroup(string $memberId): array
    {
        $groupId = $this->memberToGroup[$memberId] ?? null;

        if ($groupId === null) {
            return ['success' => false, 'error' => 'Not in any group.'];
        }

        $group = $this->groups[$groupId] ?? null;

        if ($group === null) {
            unset($this->memberToGroup[$memberId]);
            unset($this->memberTimeSyncs[$memberId]);
            return ['success' => true];
        }

        $memberRecord = $group->getMember($memberId);
        $memberName = $memberRecord['name'] ?? 'Unknown';
        $wasHost = $group->isHost($memberId);
        $connectionId = $memberRecord['connection_id'] ?? null;

        $group->removeMember($memberId);
        unset($this->memberToGroup[$memberId]);
        unset($this->memberTimeSyncs[$memberId]);
        if ($connectionId !== null) {
            unset($this->connectionToMember[$connectionId]);
        }

        // Clean up empty groups
        if ($group->getMemberCount() === 0) {
            unset($this->groups[$groupId]);
            $this->log('info', 'Group removed (empty)', ['group_id' => $groupId]);
            // SP5: Remove snapshot since group is deleted
            $this->removeSnapshot($groupId);
        } elseif ($wasHost) {
            // Broadcast host change
            $newHostId = $group->getHostId();
            $this->broadcastToGroup($groupId, Messages::TYPE_HOST_ELECT, [
                'elected_id' => $newHostId,
                'elected_by' => $memberId,
            ]);
            // SP5: Publish snapshot since host changed
            $this->publishSnapshot($groupId);
        } else {
            // SP5: Publish snapshot since member was removed
            $this->publishSnapshot($groupId);
        }

        $this->log('info', 'Member left group', [
            'group_id' => $groupId,
            'member_id' => $memberId,
        ]);

        return [
            'success' => true,
            'message' => $this->announcementName($memberName) . ' left the group',
        ];
    }

    /**
     * Handle a WebSocket connection close event.
     *
     * Called by WebSocketServer when a connection closes. This maps the
     * connection back to its SyncPlay member (if any) and removes the
     * member from their group, triggering host re-election if necessary.
     *
     * @param string $connectionId The ID of the connection that closed
     * @return void
     */
    public function onConnectionClose(string $connectionId): void
    {
        // R17-04: drop the socket-side join-failure windows for this socket.
        // Runs BEFORE the mapping guard on purpose — a brute-forcer that never
        // joined a group still has throttle entries to expire, and clearing
        // them here is what keeps the socket map bounded across connection
        // churn. The cross-connection per-IP tally (S-server-auth-28) is
        // intentionally NOT cleared by socket churn — reconnecting is exactly
        // what it must survive — and is reclaimed by the throttle's own
        // window slide instead.
        $this->joinPasswordThrottle->reset($connectionId);

        $memberId = $this->connectionToMember[$connectionId] ?? null;
        if ($memberId === null) {
            return;
        }

        $this->leaveGroup($memberId);
    }

    /**
     * Get the current state of a SyncPlay group.
     *
     * Returns the full group state including members, playback info, and queue.
     *
     * @param string $groupId The group ID to retrieve
     * @return array<string, mixed>|null The group state array, or null if group not found
     *
     * @see GroupState::getState() For the structure of the returned array
     */
    public function getGroupState(string $groupId): ?array
    {
        $group = $this->groups[$groupId] ?? null;
        return $group?->getState();
    }

    /**
     * List all available SyncPlay groups — UNFILTERED internal accessor.
     *
     * Returns a summary of all groups including member count, password protection,
     * current media, and playback state. Does not include password-protected
     * details unless verified.
     *
     * MED-2 note: this is NOT a visibility-gated wire surface. The WS
     * `group_list` reply answers from {@see visibleGroupSummaries()} instead
     * (members-or-admin); nothing on a response path to an untrusted caller
     * may call this method directly.
     *
     * @return array<int, array{id: string, name: string, member_count: int, has_password: bool,
     *     current_media: string|null, is_playing: bool}> Array of group summaries
     *
     * @example
     * ```php
     * $groups = $manager->listGroups();
     * foreach ($groups as $group) {
     *     echo "{$group['name']}: {$group['member_count']} members\n";
     * }
     * ```
     */
    public function listGroups(): array
    {
        $list = [];

        foreach ($this->groups as $id => $group) {
            $list[] = $this->groupSummary($id, $group);
        }

        return $list;
    }

    /**
     * Handle playback play command from a group host.
     *
     * Only the host can initiate playback commands. The position is updated
     * and broadcast to all other group members. Per SP4 spec, host authorization
     * uses the server-derived member_id from the authenticated connection.
     *
     * @param ConnectionInterface $connection The WebSocket connection
     * @param array<string, mixed> $payload Payload containing position, server_time
     * @return void
     *
     * @fires Messages::TYPE_PLAYBACK_PLAY Sent to host directly, then broadcast to other members
     */
    private function handlePlaybackPlay(ConnectionInterface $connection, array $payload): void
    {
        $memberId = $connection->getUserId();
        if ($memberId === null) {
            $this->sendError($connection, 'NOT_AUTHENTICATED', 'Authentication required');
            return;
        }

        $groupId = $this->memberToGroup[$memberId] ?? null;
        $group = $groupId !== null ? ($this->groups[$groupId] ?? null) : null;

        if ($group === null || $groupId === null) {
            $this->sendError($connection, 'NOT_IN_GROUP', 'You are not in a group.');
            return;
        }

        if (!$group->isHost($memberId)) {
            $this->sendError($connection, 'NOT_HOST', 'Only the host can control playback');
            return;
        }

        $position = self::intFromMixed($payload['position'] ?? 0);
        // SPEC §4 named exception, auth-052 scale matrix: a sender-supplied
        // ms stamp is echoed VERBATIM (the sender's same-instant pair); when
        // absent, this server-stamped fallback carries UNIX SECONDS. Both
        // arms pinned per-scale by testServerTimeScaleMatrixPlayPauseSeek.
        $serverTime = self::intFromMixed($payload['server_time'] ?? time());

        $group->updatePlayback(GroupState::STATE_PLAYING, $position);

        // SP5: Publish snapshot so HTTP workers can see playback state
        $this->publishSnapshot($groupId);

        $playbackFrame = [
            'member_id' => $memberId,
            'position' => $position,
            'server_time' => $serverTime,
        ];

        // Send directly to host as confirmation of their command
        $connection->send(Messages::frame(Messages::TYPE_PLAYBACK_PLAY, $playbackFrame));

        // Broadcast to all OTHER members
        $this->broadcastToGroup($groupId, Messages::TYPE_PLAYBACK_PLAY, $playbackFrame, [$memberId]);
    }

    /**
     * Handle playback pause command from a group host.
     * Per SP4 spec, host authorization uses server-derived member_id.
     *
     * @param ConnectionInterface $connection The WebSocket connection
     * @param array<string, mixed> $payload Payload containing position, server_time
     * @return void
     *
     * @fires Messages::TYPE_PLAYBACK_PAUSE Broadcast to group members
     */
    private function handlePlaybackPause(ConnectionInterface $connection, array $payload): void
    {
        $memberId = $connection->getUserId();
        if ($memberId === null) {
            $this->sendError($connection, 'NOT_AUTHENTICATED', 'Authentication required');
            return;
        }

        $groupId = $this->memberToGroup[$memberId] ?? null;
        $group = $groupId !== null ? ($this->groups[$groupId] ?? null) : null;

        if ($group === null || $groupId === null) {
            $this->sendError($connection, 'NOT_IN_GROUP', 'You are not in a group.');
            return;
        }

        if (!$group->isHost($memberId)) {
            $this->sendError($connection, 'NOT_HOST', 'Only the host can control playback');
            return;
        }

        $position = self::intFromMixed($payload['position'] ?? 0);
        // SPEC §4 named exception, auth-052 scale matrix: a sender-supplied
        // ms stamp is echoed VERBATIM (the sender's same-instant pair); when
        // absent, this server-stamped fallback carries UNIX SECONDS. Both
        // arms pinned per-scale by testServerTimeScaleMatrixPlayPauseSeek.
        $serverTime = self::intFromMixed($payload['server_time'] ?? time());

        $group->updatePlayback(GroupState::STATE_PAUSED, $position);

        // SP5: Publish snapshot so HTTP workers can see playback state
        $this->publishSnapshot($groupId);

        $this->broadcastToGroup($groupId, Messages::TYPE_PLAYBACK_PAUSE, [
            'member_id' => $memberId,
            'position' => $position,
            'server_time' => $serverTime,
        ], [$memberId]);
    }

    /**
     * Handle playback seek command from a group host.
     * Per SP4 spec, host authorization uses server-derived member_id.
     *
     * @param ConnectionInterface $connection The WebSocket connection
     * @param array<string, mixed> $payload Payload containing from_position, to_position, server_time
     * @return void
     *
     * @fires Messages::TYPE_PLAYBACK_SEEK Broadcast to group members
     */
    private function handlePlaybackSeek(ConnectionInterface $connection, array $payload): void
    {
        $memberId = $connection->getUserId();
        if ($memberId === null) {
            $this->sendError($connection, 'NOT_AUTHENTICATED', 'Authentication required');
            return;
        }

        $groupId = $this->memberToGroup[$memberId] ?? null;
        $group = $groupId !== null ? ($this->groups[$groupId] ?? null) : null;

        if ($group === null || $groupId === null) {
            $this->sendError($connection, 'NOT_IN_GROUP', 'You are not in a group.');
            return;
        }

        if (!$group->isHost($memberId)) {
            $this->sendError($connection, 'NOT_HOST', 'Only the host can control playback');
            return;
        }

        $fromPosition = self::intFromMixed($payload['from_position'] ?? 0);
        $toPosition = self::intFromMixed($payload['to_position'] ?? 0);
        // SPEC §4 named exception, auth-052 scale matrix: a sender-supplied
        // ms stamp is echoed VERBATIM (the sender's same-instant pair); when
        // absent, this server-stamped fallback carries UNIX SECONDS. Both
        // arms pinned per-scale by testServerTimeScaleMatrixPlayPauseSeek.
        $serverTime = self::intFromMixed($payload['server_time'] ?? time());

        $group->setPlaybackPosition($toPosition);

        // SP5: Publish snapshot so HTTP workers can see playback state
        $this->publishSnapshot($groupId);

        $this->broadcastToGroup($groupId, Messages::TYPE_PLAYBACK_SEEK, [
            'member_id' => $memberId,
            'from_position' => $fromPosition,
            'to_position' => $toPosition,
            'server_time' => $serverTime,
        ], [$memberId]);
    }

    /**
     * Handle playback queue update from a group host.
     *
     * Replaces the group's current playback queue with the provided queue items.
     * Per SP4 spec, host authorization uses server-derived member_id.
     *
     * @param ConnectionInterface $connection The WebSocket connection
     * @param array<string, mixed> $payload Payload containing queue array
     * @return void
     *
     * @fires Messages::TYPE_PLAYBACK_QUEUE Broadcast to group members
     */
    private function handlePlaybackQueue(ConnectionInterface $connection, array $payload): void
    {
        $memberId = $connection->getUserId();
        if ($memberId === null) {
            $this->sendError($connection, 'NOT_AUTHENTICATED', 'Authentication required');
            return;
        }

        $groupId = $this->memberToGroup[$memberId] ?? null;
        $group = $groupId !== null ? ($this->groups[$groupId] ?? null) : null;

        if ($group === null || $groupId === null) {
            $this->sendError($connection, 'NOT_IN_GROUP', 'You are not in a group.');
            return;
        }

        if (!$group->isHost($memberId)) {
            $this->sendError($connection, 'NOT_HOST', 'Only the host can modify the queue');
            return;
        }

        $queueRaw = $payload['queue'] ?? [];

        // LOW-2 — parse the FULL replacement queue before touching live state:
        // the update is all-or-nothing, and an over-cap submission is refused
        // fail-loud with the current queue left UNTOUCHED (pre-fix the handler
        // cleared first, then grew the queue without bound).
        /** @var list<array{media_id: string, media_info: array<string, mixed>}> $parsedQueue */
        $parsedQueue = [];
        $fieldRefusal = null;
        if (is_array($queueRaw)) {
            foreach ($queueRaw as $item) {
                if (!is_array($item)) {
                    continue;
                }
                $mediaId = $item['media_id'] ?? null;
                if (!is_string($mediaId)) {
                    continue;
                }
                // SH-016 — per-field budgets for the value-for-value copies
                // this parser performs (the count cap alone let one frame
                // smuggle megabytes per item, re-UPSERTed by every later
                // mutation). media_info is budgeted on its ENCODED size
                // because the snapshot column is JSON: the probe doubles as
                // the "json_encode can represent this opaque payload" gate
                // (a 1e999-decoded INF would otherwise throw at publish).
                if (strlen($mediaId) > GroupState::MAX_MEDIA_ID_BYTES) {
                    $fieldRefusal = sprintf('media_id exceeds the %d-byte cap', GroupState::MAX_MEDIA_ID_BYTES);
                    break;
                }
                $mediaInfoRaw = $item['media_info'] ?? [];
                $mediaInfo = [];
                if (is_array($mediaInfoRaw)) {
                    foreach ($mediaInfoRaw as $infoKey => $infoValue) {
                        if (is_string($infoKey)) {
                            $mediaInfo[$infoKey] = $infoValue;
                        }
                    }
                }
                $encodedInfo = json_encode($mediaInfo);
                if ($encodedInfo === false || strlen($encodedInfo) > GroupState::MAX_MEDIA_INFO_BYTES) {
                    $fieldRefusal = sprintf(
                        'media_info exceeds the %d-byte encoded cap',
                        GroupState::MAX_MEDIA_INFO_BYTES
                    );
                    break;
                }
                $parsedQueue[] = ['media_id' => $mediaId, 'media_info' => $mediaInfo];
            }
        }

        if (count($parsedQueue) > GroupState::MAX_QUEUE_SIZE) {
            $this->sendError(
                $connection,
                'syncplay.queue_limit_exceeded', // queue overflow; group-count cap keeps group_limit_reached
                sprintf(
                    'Playback queue exceeds the %d-item cap; queue unchanged',
                    GroupState::MAX_QUEUE_SIZE
                )
            );
            return;
        }

        if ($fieldRefusal !== null) {
            // SH-016 — same all-or-nothing law as the count arm, same
            // registered code (queue-size refusals were minted as
            // queue_limit_exceeded; the message names the exact cap) — no
            // new wire codes, live queue untouched.
            $this->sendError(
                $connection,
                'syncplay.queue_limit_exceeded',
                $fieldRefusal . '; queue unchanged'
            );
            return;
        }

        // Update queue
        $group->clearQueue();
        foreach ($parsedQueue as $entry) {
            $group->addToQueue($entry['media_id'], $entry['media_info']);
        }

        $this->broadcastToGroup($groupId, Messages::TYPE_PLAYBACK_QUEUE, [
            'queue' => $group->getPlaybackQueue(),
        ]);

        // SP5/LOW-2 — Publish snapshot so HTTP workers can see the queue change.
        // Every other mutation site publishes; this one used to skip it, leaving
        // REST reads and rehydration staring at a stale queue.
        $this->publishSnapshot($groupId);
    }

    /**
     * Handle incoming chat message from a group member.
     *
     * Broadcasts the chat message to all other group members along with
     * the sender's name and timestamp.
     *
     * @param ConnectionInterface $connection The WebSocket connection
     * @param array<string, mixed> $payload Payload containing message (member_id is IGNORED — S289)
     * @return void
     *
     * @fires Messages::TYPE_CHAT_MESSAGE Broadcast to group members (excluding sender)
     */
    private function handleChatMessage(ConnectionInterface $connection, array $payload): void
    {
        // S289 — identity is the authenticated JWT subject, never the payload's
        // self-asserted member_id (mirrors handleGroupCreate()/handleGroupJoin()).
        $memberId = $connection->getUserId();
        if ($memberId === null) {
            $this->sendError($connection, 'NOT_AUTHENTICATED', 'Authentication required');
            return;
        }
        $groupId = $this->memberToGroup[$memberId] ?? null;
        $group = $groupId !== null ? ($this->groups[$groupId] ?? null) : null;

        if ($group === null || $groupId === null) {
            $this->sendError($connection, 'NOT_IN_GROUP', 'You are not in a group.');
            return;
        }

        $message = self::truncateUtf8(
            self::stringFromMixed($payload['message'] ?? ''),
            GroupState::MAX_CHAT_MESSAGE_BYTES
        );
        $memberRecord = $group->getMember($memberId);
        $memberName = $memberRecord['name'] ?? 'Unknown';

        if (trim($message) === '') {
            return;
        }

        $group->addChatMessage($memberId, $message);

        // S417: the frame envelope carries the authoritative millisecond timestamp
        // (Messages::frame via broadcastToGroup); the former seconds-level payload
        // duplicate of that key was dropped.
        $this->broadcastToGroup($groupId, Messages::TYPE_CHAT_MESSAGE, [
            'member_id' => $memberId,
            'member_name' => $memberName,
            'message' => $message,
        ]);
    }

    /**
     * Handle time synchronization ping from a client.
     *
     * Processes the ping and returns a pong with server timestamp for
     * calculating network latency and clock offset.
     *
     * S-server-auth-26 (auth-022) — after the byte-identical send, the
     * server additionally makes its OWN honest per-connection observation:
     * the apparent clock offset between this worker's receive stamp and the
     * client's own t1 stamp, fed into that member's advisory estimator
     * (and the process-wide aggregate). Nothing measured here is invented:
     * the observation is exactly t2 − t1 for this connection's traffic, the
     * rtt component stays unmeasured server-side (TimeSync::getEstimated
     * Latency() honest-zero contract), and connections without server-
     * derived member identity observe nothing — the pong stays byte-
     * identical for every sender, authenticated or not.
     *
     * @param ConnectionInterface $connection The WebSocket connection
     * @param array<string, mixed> $payload Payload containing client_time
     * @return void
     *
     * @see TimeSync::processPing() For ping/pong protocol details
     */
    private function handleTimePing(ConnectionInterface $connection, array $payload): void
    {
        $pong = $this->timeSync->processPing($payload);
        $message = Messages::timePong($pong['client_time'], $pong['server_time']);
        $connection->send($message);

        $this->observeClientClock($connection, $pong);
    }

    /**
     * The advisory estimator for one member, created lazily on first use.
     *
     * S-server-auth-26 (auth-022): two members on one worker MUST get
     * distinct estimation states, so each server-derived member id owns its
     * instance; teardown mirrors every $memberToGroup removal site.
     *
     * @param string $memberId Server-derived member identity
     */
    private function estimatorFor(string $memberId): TimeSync
    {
        return $this->memberTimeSyncs[$memberId] ??= new TimeSync();
    }

    /**
     * Record the server-side honest clock observation for one time_ping.
     *
     * Apparent offset = pong t2 (this worker's receive stamp, ms) − client
     * t1 (the sender's own stamp, normalized to ms inside the consumer-
     * boundary trust window the @phlix/syncplay library applies at parse —
     * magnitudes outside it are not believed, finding LW-050's rule). The
     * observation is advisory truth for THIS connection: two members with
     * different clock skews produce different series; a connection without
     * server-derived identity, or a stamp outside the trust window, feeds
     * nothing.
     *
     * @param ConnectionInterface $connection The member's connection
     * @param array{type: string, client_time: int, server_time: int,
     *               protocol_version: int} $pong The just-sent pong data
     */
    private function observeClientClock(ConnectionInterface $connection, array $pong): void
    {
        $memberId = $connection->getUserId();
        if ($memberId === null) {
            return;
        }

        $clientMs = self::clientTimeToMs($pong['client_time']);
        if ($clientMs === null) {
            return;
        }

        $apparentOffsetMs = $pong['server_time'] - $clientMs;
        $this->estimatorFor($memberId)->recordClockObservation($apparentOffsetMs);
        $this->timeSync->recordClockObservation($apparentOffsetMs);
    }

    /**
     * Normalize a client-supplied epoch stamp to milliseconds inside the
     * trust window (>= 1e12 accepted as ms; [1e9, 4e9) accepted as seconds
     * and scaled; anything else — e.g. a monotonic-uptime magnitude — is
     * refused). Mirrors the single consumer-boundary rule the TS client
     * library applies at parse (SPEC §4 delivery policy / LW-050).
     */
    private static function clientTimeToMs(int $clientTime): ?int
    {
        if ($clientTime >= 1_000_000_000_000 && $clientTime < 20_000_000_000_000) {
            return $clientTime;
        }
        if ($clientTime >= 1_000_000_000 && $clientTime < 4_000_000_000) {
            return $clientTime * 1000;
        }

        return null;
    }

    /**
     * Handle typing indicator from a group member.
     *
     * Broadcasts the typing status to all other group members to show
     * that a member is composing a message.
     *
     * @param ConnectionInterface $connection The WebSocket connection
     * @param array<string, mixed> $payload Payload containing is_typing (member_id is IGNORED — S289)
     * @return void
     *
     * @fires Messages::TYPE_CHAT_TYPING Broadcast to group members (excluding sender)
     */
    private function handleChatTyping(ConnectionInterface $connection, array $payload): void
    {
        // S289 — server-derived identity; payload member_id is not trusted.
        $memberId = $connection->getUserId();
        if ($memberId === null) {
            return;
        }
        $groupId = $this->memberToGroup[$memberId] ?? null;
        $group = $groupId !== null ? ($this->groups[$groupId] ?? null) : null;

        if ($group === null || $groupId === null) {
            return;
        }

        $isTyping = ($payload['is_typing'] ?? false) === true || $payload['is_typing'] === '1';

        $this->broadcastToGroup($groupId, Messages::TYPE_CHAT_TYPING, [
            'member_id' => $memberId,
            'is_typing' => $isTyping,
        ], [$memberId]);
    }

    /**
     * Handle voluntary host transfer request from the current host.
     *
     * Only the current host can initiate a transfer. The host designation
     * is passed to the new member and GROUP_STATE is broadcast to all members.
     * Per SP4 spec, host authorization uses server-derived member_id.
     *
     * @param ConnectionInterface $connection The WebSocket connection
     * @param array<string, mixed> $payload Payload containing new_host_id
     * @return void
     *
     * @fires Messages::TYPE_GROUP_STATE Broadcast to all group members after transfer
     */
    private function handleHostTransfer(ConnectionInterface $connection, array $payload): void
    {
        $memberId = $connection->getUserId();
        if ($memberId === null) {
            $this->sendError($connection, 'NOT_AUTHENTICATED', 'Authentication required');
            return;
        }

        $groupId = $this->memberToGroup[$memberId] ?? null;
        $group = $groupId !== null ? ($this->groups[$groupId] ?? null) : null;

        if ($group === null || $groupId === null) {
            $this->sendError($connection, 'NOT_IN_GROUP', 'You are not in a group.');
            return;
        }

        if (!$group->isHost($memberId)) {
            $this->sendError($connection, 'NOT_HOST', 'Only the host can transfer ownership');
            return;
        }

        $newHostId = self::stringFromMixed($payload['new_host_id'] ?? null);
        if ($newHostId === '') {
            $this->sendError($connection, 'INVALID_NEW_HOST', 'Missing new host member ID');
            return;
        }

        if (!$group->hasMember($newHostId)) {
            $this->sendError($connection, 'MEMBER_NOT_FOUND', 'New host is not a member of this group');
            return;
        }

        if ($newHostId === $memberId) {
            $this->sendError($connection, 'SAME_HOST', 'Cannot transfer to yourself');
            return;
        }

        $group->setHost($newHostId);

        $this->log('info', 'Host transferred', [
            'group_id' => $groupId,
            'old_host' => $memberId,
            'new_host' => $newHostId,
        ]);

        // SP5: Publish snapshot so HTTP workers can see host change
        $this->publishSnapshot($groupId);

        $this->broadcastToGroup($groupId, Messages::TYPE_GROUP_STATE, [
            'group' => $group->getState(),
        ]);
    }

    /**
     * Handle periodic playback sync request from a group member.
     *
     * Any member can request a playback sync. The group's current playback
     * state is answered so the requester (and every other member) can align
     * their position.
     *
     * S291 — the docblock previously promised this frame went "directly to the
     * requesting member", but the body has always broadcast it to the WHOLE
     * group via broadcastToGroup() (no exclude list). The wording is now pinned
     * to that behaviour; WsAuthenticationTest carries a case that reddens if the
     * send is ever narrowed back to a reply aimed only at the caller.
     *
     * S446 — this is also the LIVE INGEST SITE for per-member positions: the
     * reporter's own `position` (ms, frames have carried ms since S417) is no
     * longer discarded. It is stored via GroupState::recordMemberPosition()
     * and evaluated by the revived sync predicate; the DECIDED out-of-sync
     * reaction is a NUDGE — one rate-limited, corrective playback_sync frame
     * aimed at the drifting member carrying soft drift/rate guidance keys,
     * never a seek (owner ruling 2026-09-12; see the policy docblock on
     * GroupState). A payload without a usable numeric position stores nothing
     * and can never trigger a reaction — absence of evidence is not evidence
     * of drift, and legacy position-less sync requests keep their exact
     * pre-S446 behaviour (pure state echo).
     *
     * @param ConnectionInterface $connection The WebSocket connection
     * @param array<string, mixed> $payload Payload (member_id is IGNORED — S289;
     *                                       `position` ms is INGESTED — S446)
     * @return void
     *
     * @fires Messages::TYPE_PLAYBACK_SYNC Broadcast to every group member (not only the requester)
     * @fires Messages::TYPE_PLAYBACK_SYNC One additional NUDGE-shaped frame to the
     *         reporting member only, when out of sync and the cooldown slot is free (S446)
     */
    private function handlePlaybackSync(ConnectionInterface $connection, array $payload): void
    {
        // S289 — server-derived identity only. A payload member_id no longer
        // overrides the authenticated subject, so a spoofed id cannot request a sync
        // for a group the caller is not actually in.
        $memberId = $connection->getUserId();
        if ($memberId === null) {
            $this->sendError($connection, 'NOT_AUTHENTICATED', 'Authentication required');
            return;
        }

        $groupId = $this->memberToGroup[$memberId] ?? null;
        $group = $groupId !== null ? ($this->groups[$groupId] ?? null) : null;

        if ($group === null || $groupId === null) {
            $this->sendError($connection, 'NOT_IN_GROUP', 'You are not in a group.');
            return;
        }

        $hostId = $group->getHostId();
        $currentMediaId = $group->getCurrentMediaId();
        $isPlaying = $group->isPlaying();
        // SPEC §4 named exception, auth-052 scale matrix: server-AUTHORED
        // :8097 server_time is UNIX SECONDS (position beside it is ms — the
        // documented ≤1s same-instant deviation, OPEN owner row). Pinned by
        // testServerTimeScaleMatrixSyncEcho.
        $serverTime = time();

        // S446 — ingest the reporter's own position before echoing state, so the
        // predicate evaluates the freshest truth on the same injected clock tick.
        $nowMs = $this->syncNowMs();

        // INCIDENT playjump — the echoed position is the ANCHOR-ADVANCED one:
        // while playing, the group's authoritative position tracks the wall
        // clock, so an echo can never drag a drift-correcting client back to
        // the last explicit command's stale second. Payload keys are
        // unchanged — the VALUE law is what moved (GroupState::
        // getAdvancedPlaybackPosition()). Echo, ingest, predicate and nudge
        // below all hang off this ONE tick.
        $position = $group->getAdvancedPlaybackPosition($nowMs);

        $reportedPosition = self::reportedPositionMs($payload);
        if ($reportedPosition !== null) {
            $group->recordMemberPosition($memberId, $reportedPosition, $nowMs);
        }

        // Broadcast current playback state from host to all members
        $this->broadcastToGroup($groupId, Messages::TYPE_PLAYBACK_SYNC, [
            'member_id' => $hostId,
            'group_id' => $groupId,
            'current_media_id' => $currentMediaId,
            'position' => $position,
            'is_playing' => $isPlaying,
            'server_time' => $serverTime,
        ]);

        // S446 — out-of-sync policy, aimed at the reporter only, AFTER the
        // unchanged group echo. Order of the guards is deliberate: no report →
        // nothing to judge; in sync → nothing to say; slot claimed → already
        // said it recently.
        if ($reportedPosition !== null && !$group->isMemberInSync($memberId, $nowMs)) {
            $this->sendOutOfSyncNudge($connection, $group, $memberId, $groupId, $nowMs, $reportedPosition);
        }
    }

    /**
     * S446 — emit the decided out-of-sync reaction: a NUDGE, never a seek.
     *
     * Rides the existing playback_sync frame family via the Messages factory
     * (S417 outbound rule: {type, protocol_version: 1, ms timestamp}, additive
     * keys only — the client decoder requires nothing but `type`, so a client
     * that ignores the `nudge` object still sees the authoritative state echo).
     * The claim of the cooldown slot happens here, atomically with the
     * decision point, and gates the single send: at most one nudge per member
     * per GroupState::NUDGE_COOLDOWN_MS window, at most one per ingest tick.
     *
     * @param ConnectionInterface $connection The drifting member's connection
     * @param GroupState $group The live group state
     * @param string $memberId Server-derived identity of the drifting member
     * @param string $groupId The live group id
     * @param int $nowMs Wall-clock ms, same stamp the position was ingested at
     * @param int $reportedPositionMs The member's just-recorded position in ms
     * @return void
     */
    private function sendOutOfSyncNudge(
        ConnectionInterface $connection,
        GroupState $group,
        string $memberId,
        string $groupId,
        int $nowMs,
        int $reportedPositionMs
    ): void {
        if (!$group->claimNudgeSlot($memberId, $nowMs)) {
            return;
        }

        // INCIDENT playjump — one reference instant: the nudge's position and
        // drift both derive from the SAME anchor-advanced reading the group
        // echo of this tick carried (and that isMemberInSync judged before
        // the slot claim), so a frame can never carry a position and a
        // drift_ms that disagree.
        $authoritative = $group->getAdvancedPlaybackPosition($nowMs);
        $driftMs = $authoritative - $reportedPositionMs;
        $behind = $driftMs > 0;

        $connection->send(Messages::frame(Messages::TYPE_PLAYBACK_SYNC, [
            'member_id' => $memberId,
            'group_id' => $groupId,
            'current_media_id' => $group->getCurrentMediaId(),
            'position' => $authoritative,
            'is_playing' => $group->isPlaying(),
            // SPEC §4 named exception, auth-052 matrix: seconds stamp
            // (nudge leg), pinned by testServerTimeScaleMatrixNudge.
            'server_time' => time(),
            'nudge' => [
                'drift_ms' => $driftMs,
                'direction' => $behind ? 'behind' : 'ahead',
                'suggested_rate' => $behind
                    ? 1 + GroupState::NUDGE_RATE_STEP
                    : 1 - GroupState::NUDGE_RATE_STEP,
                'tolerance_ms' => $group->getPositionTolerance(),
                'cooldown_ms' => GroupState::NUDGE_COOLDOWN_MS,
            ],
        ]));

        $this->log('info', 'Sent out-of-sync nudge (S446)', [
            'group_id' => $groupId,
            'member_id' => $memberId,
            'drift_ms' => $driftMs,
        ]);
    }

    /**
     * S446 — narrow a playback_sync payload's `position` to a usable ms int.
     *
     * Accepts ints and numeric scalars >= 0 (JSON integers arrive as int;
     * tolerant clients may send floats or numeric strings). Anything else —
     * missing, bool, negative, non-numeric — yields null: NO record, NO
     * reaction. A member cannot be judged on a value that never was a report.
     *
     * @param array<string, mixed> $payload
     * @return int|null Position in milliseconds, or null when not usable
     */
    private static function reportedPositionMs(array $payload): ?int
    {
        $raw = $payload['position'] ?? null;

        $value = null;
        if (is_int($raw)) {
            $value = $raw;
        } elseif (is_float($raw) && is_finite($raw)) {
            $value = (int) $raw;
        } elseif (is_string($raw) && is_numeric($raw)) {
            $value = (int) $raw;
        }

        return ($value !== null && $value >= 0) ? $value : null;
    }

    /**
     * Clock seam for the playback_sync ingest tick (INCIDENT playjump).
     *
     * Production reads the uniform Messages::nowMs() millisecond clock — the
     * group-anchor stamp's scale; never time(), which would reintroduce the
     * two-scale class this incident is about. The test harness overrides it
     * (TestableSyncPlayManager) to drive the anchor advance deterministically.
     * Called ONCE per handlePlaybackSync invocation so echo, ingest,
     * predicate and nudge share a single instant.
     */
    protected function syncNowMs(): int
    {
        return Messages::nowMs();
    }

    /**
     * Handle time synchronization state request from a group member.
     *
     * Returns the current time sync status including clock offset and drift
     * information for accurate playback position calculation.
     *
     * @param ConnectionInterface $connection The WebSocket connection
     * @param array<string, mixed> $payload Payload (member_id is IGNORED — S289)
     * @return void
     *
     * @see TimeSync::getStatus() For the structure of the time sync status
     */
    private function handleTimeSync(ConnectionInterface $connection, array $payload): void
    {
        // S289 — server-derived identity only; payload member_id is not trusted.
        $memberId = $connection->getUserId();
        if ($memberId === null) {
            $this->sendError($connection, 'NOT_AUTHENTICATED', 'Authentication required');
            return;
        }

        $groupId = $this->memberToGroup[$memberId] ?? null;
        $group = $groupId !== null ? ($this->groups[$groupId] ?? null) : null;

        if ($group === null || $groupId === null) {
            $this->sendError($connection, 'NOT_IN_GROUP', 'You are not in a group.');
            return;
        }

        // S-server-auth-26 (auth-022) — the advisory describes THIS member:
        // their own estimator, fed only by their own time_ping traffic. The
        // reply field set is UNCHANGED; the values become real. server_time
        // keeps its SPEC §4 named seconds stamp on this verbatim arm (the
        // library delivers it as unit-named serverTimeSec).
        $timeStatus = $this->estimatorFor($memberId)->getStatus();

        $connection->send(Messages::frame(Messages::TYPE_TIME_SYNC, [
            'member_id' => $memberId,
            'group_id' => $groupId,
            // SPEC §4 named exception, auth-052 matrix: verbatim seconds
            // advisory arm (delivered as serverTimeSec), pinned by
            // testTwoMembersOnOneWorkerGetDistinctAdvisoryEstimates.
            'server_time' => time(),
            'offset_ms' => $timeStatus['offset'],
            'latency_ms' => $timeStatus['latency'],
            'drift_rate' => $timeStatus['drift_rate'],
            'is_stable' => $timeStatus['is_stable'],
        ]));
    }

    /**
     * Handle group list request from a client.
     *
     * Returns a list of all available SyncPlay groups that the client
     * can join. This allows clients to browse available groups before
     * attempting to join.
     *
     * @param ConnectionInterface $connection The WebSocket connection
     * @param array<string, mixed> $payload Unused payload (member_id derived from connection)
     * @return void
     *
     * @fires Messages::TYPE_GROUP_LIST Sent directly to the requesting member
     */
    private function handleGroupList(ConnectionInterface $connection, array $payload): void
    {
        $memberId = $connection->getUserId();
        if ($memberId === null) {
            $this->sendError($connection, 'NOT_AUTHENTICATED', 'Authentication required');
            return;
        }

        $groups = $this->visibleGroupSummaries($memberId);

        $connection->send(Messages::frame(Messages::TYPE_GROUP_LIST, [
            'groups' => $groups,
            'count' => count($groups),
        ]));
    }

    /**
     * MED-2 (SyncPlay audit) — room visibility is members-or-admin.
     *
     * Owner ruling: `group_list` exposes only rooms the requester is a member
     * of, unless the requester is an ACTIVE admin (the S1-hardened
     * {@see UserRepository::findAdminById()} predicate the REST admin paths
     * use — NOT the soft is_admin flag read). The admin lookup runs lazily
     * once, and only if the requester is outside at least one room.
     *
     * Consequence (deliberate): non-members lose room DISCOVERY — the ui
     * watch-party browse list shows only the viewer's own rooms. Joining a
     * KNOWN room by id (+password) is untouched; this gates reading, not
     * joining. {@see listGroups()} stays raw for admin/bridge internals.
     *
     * Fail-closed: with no admin repository wired, isAdmin is permanently
     * false, so the filter narrows exposure instead of widening it.
     *
     * @return array<int, array{id: string, name: string, member_count: int, has_password: bool,
     *     current_media: string|null, is_playing: bool}>
     */
    private function visibleGroupSummaries(string $memberId): array
    {
        $isAdmin = null;

        $visible = [];
        foreach ($this->groups as $id => $group) {
            if ($group->hasMember($memberId)) {
                $visible[] = $this->groupSummary($id, $group);
                continue;
            }

            // Cheapest correct order: only ask "is this an admin?" once a
            // foreign room actually shows up (DB hit, so amortize it).
            $isAdmin ??= $this->adminUsers?->findAdminById($memberId) !== null;
            if ($isAdmin) {
                $visible[] = $this->groupSummary($id, $group);
            }
        }

        return $visible;
    }

    /**
     * Wire-shaped summary of one group (the six keys group_list has always carried).
     *
     * @return array{id: string, name: string, member_count: int, has_password: bool,
     *     current_media: string|null, is_playing: bool}
     */
    private function groupSummary(string $id, GroupState $group): array
    {
        return [
            'id' => $id,
            'name' => $group->getName(),
            'member_count' => $group->getMemberCount(),
            'has_password' => $group->hasPassword(),
            'current_media' => $group->getCurrentMediaId(),
            'is_playing' => $group->isPlaying(),
        ];
    }

    /**
     * Handle group creation request via WebSocket.
     *
     * Creates a new group with the requesting member as the host.
     * Per SP4 spec, member_id is server-derived from the authenticated connection's userId.
     *
     * @param ConnectionInterface $connection The WebSocket connection
     * @param array<string, mixed> $payload Payload containing member_name, group_name, password
     * @return void
     *
     * @fires Messages::TYPE_GROUP_STATE Sent to the creating member on success
     * @fires Messages::TYPE_ERROR Sent on failure
     */
    private function handleGroupCreate(ConnectionInterface $connection, array $payload): void
    {
        $memberId = $connection->getUserId();
        if ($memberId === null) {
            $this->sendError($connection, 'NOT_AUTHENTICATED', 'Authentication required');
            return;
        }

        $memberName = self::stringFromMixed($payload['member_name'] ?? 'Host');
        $groupName = self::stringFromMixed($payload['group_name'] ?? 'New Group');

        // HIGH-1 — parse the wire gate at the boundary: SPEC §4's `password_hash`
        // (canonical digest, stored verbatim) or the legacy `password`
        // (plaintext, hashed server-side). A present-but-malformed digest is
        // REFUSED loudly; ignoring a gate you do not understand is exactly the
        // fail-open class this fix exists to kill.
        $gate = self::groupPasswordGate($payload);
        if ($gate['refusal'] !== null) {
            $this->sendError($connection, 'syncplay.create_failed', $gate['refusal']);
            return;
        }

        $result = $this->createGroup(
            $groupName,
            $gate['plaintext'],
            $memberId,
            $memberName,
            $connection->getId(),
            $gate['hash']
        );

        if ($result['success'] === true) {
            $connection->send(Messages::frame(Messages::TYPE_GROUP_STATE, [
                'group' => $result['group'],
                'your_id' => $memberId,
            ]));
        } else {
            // W2 (error-code doctrine): promote the specific registered twin when the
            // failure carries one; the coarse syncplay.create_failed wrap stays the
            // fallback. Twin flip: the legacy SCREAMING 'CREATE_FAILED' alias is no
            // longer emitted — old clients map both shapes to one key.
            $this->sendError($connection, $result['error_code'] ?? 'syncplay.create_failed', $result['error']);
        }
    }

    /**
     * Handle group join request via WebSocket.
     * Per SP4 spec, member_id is server-derived from the authenticated connection's userId.
     *
     * @param ConnectionInterface $connection The WebSocket connection
     * @param array<string, mixed> $payload Payload containing group_id, member_name, password
     * @return void
     *
     * @fires Messages::TYPE_GROUP_STATE Sent to the joining member on success
     * @fires Messages::TYPE_ERROR Sent on failure
     */
    private function handleGroupJoin(ConnectionInterface $connection, array $payload): void
    {
        $memberId = $connection->getUserId();
        if ($memberId === null) {
            $this->sendError($connection, 'NOT_AUTHENTICATED', 'Authentication required');
            return;
        }

        $groupId = self::stringFromMixed($payload['group_id'] ?? '');
        $memberName = self::stringFromMixed($payload['member_name'] ?? 'Host');

        // HIGH-1 — same boundary gate parse as handleGroupCreate(): spec
        // `password_hash` verbatim, legacy `password` hashed, malformed refused.
        $gate = self::groupPasswordGate($payload);
        if ($gate['refusal'] !== null) {
            $this->sendError($connection, 'syncplay.join_failed', $gate['refusal']);
            return;
        }

        $result = $this->joinGroup(
            $groupId,
            $memberId,
            $memberName,
            $gate['plaintext'],
            $connection->getId(),
            $gate['hash']
        );

        if ($result['success'] === true) {
            // R17-04: an admitted join clears the connection's failed-attempt
            // windows — honest re-joins (re-click, reconnect) stay free. The
            // per-IP guess tally (S-server-auth-28) deliberately survives:
            // a correct digest is never recorded as a failure, so an honest
            // member never needs it cleared.
            $this->joinPasswordThrottle->reset($connection->getId());
            $connection->send(Messages::frame(Messages::TYPE_GROUP_STATE, [
                'group' => $result['group'],
                'your_id' => $memberId,
            ]));
        } else {
            // R17-04 (budget widened by S-server-auth-28): a wrong password
            // counts against the per-(connection, group) sliding window
            // (~10/min) AND a cross-connection (client IP, group) failed-join
            // tally — cycling sockets no longer refresh the guess budget
            // against one room password (phlix-server-auth-048). The IP is
            // resolved at handshake and stamped on the wrapper by
            // WebSocketServer; without a stamp the socket window alone
            // applies. On a trip the peer is told why, then reject-closed —
            // the same inline-close discipline the WS_CONNECT handshake
            // limiter uses; brute-forcing digests is not a supported
            // interaction. onClose (via close) vacates membership as usual;
            // the socket-side throttle entry is dropped in
            // onConnectionClose(), while the per-IP tally survives and ages
            // out of its sliding window inside the throttle.
            $errorCode = $result['error_code'] ?? 'syncplay.join_failed';
            if ($errorCode === 'syncplay.invalid_password') {
                $clientIp = $connection->get(JoinPasswordThrottle::CLIENT_IP_SESSION_KEY);
                $tripped = $this->joinPasswordThrottle->recordFailure(
                    $connection->getId(),
                    time(),
                    $groupId,
                    is_string($clientIp) ? $clientIp : null
                );
                if ($tripped) {
                    $this->sendError(
                        $connection,
                        'syncplay.join_failed',
                        'Too many incorrect password attempts; closing connection'
                    );
                    $connection->close();
                    return;
                }
            }
            // W2 (error-code doctrine): promote the specific registered twin when the
            // failure carries one; the coarse syncplay.join_failed wrap stays the
            // fallback. Twin flip: the legacy SCREAMING 'JOIN_FAILED' alias is no
            // longer emitted — old clients map both shapes to one key.
            $this->sendError($connection, $errorCode, $result['error']);
        }
    }

    /**
     * Handle group leave request via WebSocket.
     *
     * @param ConnectionInterface $connection The WebSocket connection
     * @param array<string, mixed> $payload Payload (member_id is IGNORED — S289)
     * @return void
     *
     * @fires Messages::TYPE_INFO Sent on success
     * @fires Messages::TYPE_ERROR Sent on failure
     */
    private function handleGroupLeave(ConnectionInterface $connection, array $payload): void
    {
        // S289 — server-derived identity; payload member_id is not trusted.
        $memberId = $connection->getUserId();
        if ($memberId === null) {
            $this->sendError($connection, 'NOT_AUTHENTICATED', 'Authentication required');
            return;
        }

        $result = $this->leaveGroup($memberId);

        if ($result['success'] === true) {
            // S417: the leave ack joins the flat wire envelope (was nested sendMessage).
            $connection->send(Messages::info($result['message'] ?? 'Left group'));
        } else {
            // Twin flip: the legacy SCREAMING 'LEAVE_FAILED' alias is no longer
            // emitted; the dotted registry twin is the wire value. Message prose
            // is byte-identical.
            $this->sendError($connection, 'syncplay.leave_failed', $result['error']);
        }
    }

    /**
     * Broadcast a message to all members of a group.
     *
     * Sends a WebSocket message to all connected group members except those
     * in the excludeIds list.
     *
     * @param string $groupId The group ID to broadcast to
     * @param string $type The message type (see Messages constants)
     * @param array<string, mixed> $data The message data
     * @param array<string> $excludeIds Member IDs to exclude from the broadcast
     * @return void
     *
     * @see Messages For valid message type constants
     */
    private function broadcastToGroup(string $groupId, string $type, array $data, array $excludeIds = []): void
    {
        $group = $this->groups[$groupId] ?? null;
        if ($group === null) {
            return;
        }

        $flatFrame = Messages::frame($type, $data);

        foreach ($group->getMembers() as $memberId => $member) {
            if (in_array($memberId, $excludeIds, true)) {
                continue;
            }

            $connectionId = $member['connection_id'] ?? null;
            if ($connectionId === null) {
                continue;
            }

            $connection = ConnectionPool::getInstance()->get($connectionId);
            if ($connection === null) {
                continue;
            }

            // Review minor asphp-3: the backpressure law its three MessageHandler
            // broadcast siblings all apply — a full send buffer means Workerman
            // SILENTLY DISCARDS what we hand it, so a mid-group member would lose
            // exactly the frames that matter (play/seek) with no signal. Skipping
            // a full buffer is the same tradeoff the siblings make: the member's
            // next position-report re-converges it (the 2000 ms tolerance loop is
            // the repair path), and one slow client never alters what the others
            // receive.
            if ($connection instanceof Connection && $connection->isBufferFull()) {
                continue;
            }

            $connection->send($flatFrame);
        }
    }

    /**
     * Send an error message to a specific connection.
     *
     * @param ConnectionInterface $connection The WebSocket connection to send to
     * @param string $code Error code (e.g., 'NOT_IN_GROUP', 'NOT_HOST')
     * @param string $message Human-readable error message
     * @return void
     *
     * @see Messages::TYPE_ERROR For the error message format
     */
    private function sendError(ConnectionInterface $connection, string $code, string $message): void
    {
        $connection->send(Messages::error($code, $message));
    }

    /**
     * Get the TimeSync instance for this manager.
     *
     * The TimeSync component handles NTP-style time synchronization to ensure
     * accurate playback position calculation across network latency.
     *
     * S-server-auth-26 (auth-022): this is the process-wide AGGREGATE
     * instance (fed by every member's honest observations, read by
     * getStats()); the per-member advisory surface lives in
     * $memberTimeSyncs and is not exposed — advisory state is per-member
     * truth, not shared property.
     *
     * @return TimeSync The time synchronization handler
     *
     * @see TimeSync For time synchronization details
     */
    public function getTimeSync(): TimeSync
    {
        return $this->timeSync;
    }

    /**
     * Get the group ID that a member is currently in.
     *
     * @param string $memberId The member ID to look up
     * @return string|null The group ID if found, null if member is not in any group
     *
     * @example
     * ```php
     * $groupId = $manager->getMemberGroup('member_123');
     * if ($groupId !== null) {
     *     // Member is in a group
     * }
     * ```
     */
    public function getMemberGroup(string $memberId): ?string
    {
        return $this->memberToGroup[$memberId] ?? null;
    }

    /**
     * Generate a unique group ID
     */
    private function generateGroupId(): string
    {
        return Token::prefixed('sp_', 8);
    }

    /**
     * Clean up stale/inactive groups.
     *
     * Removes groups that have had no activity (no members checking in) for
     * longer than the specified timeout. Members are notified before removal.
     *
     * @param int $timeout Timeout in seconds (default: 3600 = 1 hour)
     * @return int The number of groups removed
     *
     * @example
     * ```php
     * // Clean up groups inactive for more than 2 hours
     * $removed = $manager->cleanupStaleGroups(7200);
     * echo "Removed {$removed} stale groups";
     * ```
     */
    public function cleanupStaleGroups(int $timeout = self::GROUP_TIMEOUT): int
    {
        $now = time();
        $removed = 0;

        foreach ($this->groups as $id => $group) {
            if ($now - $group->getLastActivityAt() > $timeout) {
                // Notify members
                $this->broadcastToGroup($id, Messages::TYPE_INFO, [
                    'message' => 'Group timed out due to inactivity.',
                ]);

                // SRV-M9: the removal must tear down the reverse indexes and
                // the durable row, mirroring the sibling teardown paths
                // (bridge-replace :354/:392, leave-empty :963). Before this,
                // only memberToGroup was (bluntly) unset: connectionToMember
                // entries stranded forever (the later socket close can never
                // recover them — leaveGroup early-returns once the member
                // mapping is gone), and the syncplay_snapshots row survived,
                // so REST rails served ghost rooms and the table grew
                // unboundedly on a resident worker. unindexGroup carries the
                // identity checks: a member who already joined a NEWER group
                // keeps that mapping (the old code clobbered it unconditionally).
                $this->unindexGroup($group, (string) $id);
                unset($this->groups[$id]);
                $this->removeSnapshot((string) $id);
                $this->log('info', 'Group removed (stale timeout)', ['group_id' => $id]);
                $removed++;
            }
        }

        // S445: prune DELETE tombstones once older than the same inactivity
        // budget — past that a re-delivered frame for them would be older than
        // any live truth anyway, and stamp-map growth stays bounded.
        $stampFloor = $now * 1000 - $timeout * 1000;
        foreach ($this->bridgeStamps as $stampedId => $stamp) {
            if (!isset($this->groups[$stampedId]) && $stamp < $stampFloor) {
                unset($this->bridgeStamps[$stampedId]);
            }
        }

        return $removed;
    }

    /**
     * Get statistics about the SyncPlay subsystem.
     *
     * SPEC §4.5 names time_sync_status stats SCAFFOLDING, not a §4 wire
     * frame: it reports the process-wide aggregate estimator (all members'
     * honest observations combined), not any one member's advisory — the
     * per-member surface is the time_sync unicast in handleTimeSync().
     *
     * @return array{total_groups: int, total_members: int, time_sync_status: array{offset: int, latency: int,
     * drift_rate: float, is_stable: bool, sample_count: int, last_sync: float}} Statistics
     *
     * @see TimeSync::getStatus() For the structure of time_sync_status
     */
    public function getStats(): array
    {
        return [
            'total_groups' => count($this->groups),
            'total_members' => count($this->memberToGroup),
            'time_sync_status' => $this->timeSync->getStatus(),
        ];
    }

    /**
     * Log a message using the configured logger.
     *
     * If no logger is configured, messages are silently discarded.
     *
     * @param string $level Log level (info, warning, error, etc.)
     * @param string $message Log message
     * @param array<string, mixed> $context Additional context data
     * @return void
     */
    private function log(string $level, string $message, array $context = []): void
    {
        if ($this->logger === null) {
            return;
        }

        $this->logger->log($level, "[SyncPlay] {$message}", $context);
    }

    /**
     * Coerce a mixed value to a string. Numeric values are stringified; null
     * and non-scalars collapse to the empty string. Centralises the WebSocket
     * payload narrowing so callers can rely on a typed string.
     */
    private static function stringFromMixed(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        if (is_bool($value)) {
            return $value ? '1' : '';
        }
        return '';
    }

    /**
     * SH-016 — cut a wire string to a BYTE budget on a UTF-8 codepoint
     * boundary (mb_strcut, never substr: a split codepoint would ship
     * invalid UTF-8 to every peer and into the JSON snapshot column).
     *
     * Post-json_decode input is valid UTF-8 by construction (the frame
     * parser refuses broken sequences), so the budget arithmetic holds.
     */
    private static function truncateUtf8(string $value, int $maxBytes): string
    {
        if (strlen($value) <= $maxBytes) {
            return $value;
        }
        return mb_strcut($value, 0, $maxBytes, 'UTF-8');
    }

    /**
     * Coerce a mixed value to a nullable string. Null and non-stringable
     * values become null; otherwise behaves like {@see self::stringFromMixed()}.
     */
    private static function stringOrNullFromMixed(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }
        return null;
    }

    /**
     * HIGH-1 (SPEC §4 + §8.2) — parse a group create/join wire payload into its
     * entry gate, boundary-style: everything downstream is already trusted.
     *
     * The spec field is `password_hash`: the client's own SHA-256 hex digest,
     * consumed VERBATIM (case-normalized to the canonical lowercase form the
     * store keeps). The pre-spec `password` field stays accepted for legacy
     * callers and is hashed server-side exactly as before; the spec field wins
     * when both are present. A present-but-malformed `password_hash` yields a
     * refusal, never a coercion — silently dropping a gate the server cannot
     * parse is how protected rooms became public.
     *
     * @param array<string, mixed> $payload
     * @return array{hash: string|null, plaintext: string|null, refusal: string|null}
     *     hash     — canonical lowercase hex digest to store/compare, null when absent
     *     plaintext— legacy password value for server-side hashing, null when absent
     *     refusal  — client-facing error prose, null when the gate parsed cleanly
     */
    private static function groupPasswordGate(array $payload): array
    {
        $rawHash = $payload['password_hash'] ?? null;
        if ($rawHash !== null) {
            $normalized = is_string($rawHash) ? strtolower($rawHash) : '';
            if (!GroupState::isCanonicalPasswordHash($normalized)) {
                return [
                    'hash' => null,
                    'plaintext' => null,
                    'refusal' => 'password_hash must be a 64-character hex SHA-256 digest',
                ];
            }

            return ['hash' => $normalized, 'plaintext' => null, 'refusal' => null];
        }

        return [
            'hash' => null,
            'plaintext' => self::stringOrNullFromMixed($payload['password'] ?? null),
            'refusal' => null,
        ];
    }

    /**
     * Coerce a mixed value to an int. Numeric strings and floats are accepted;
     * everything else falls back to 0.
     */
    private static function intFromMixed(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }
        if (is_float($value)) {
            return (int) $value;
        }
        if (is_string($value) && is_numeric($value)) {
            return (int) $value;
        }
        if (is_bool($value)) {
            return $value ? 1 : 0;
        }
        return 0;
    }
}
