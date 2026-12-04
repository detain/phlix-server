<?php

/**
 * Phlix media server component: SyncPlay.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Session\SyncPlay;

use Phlix\Shared\Security\CredentialDigest;

/**
 * GroupState - Manages state for a SyncPlay group
 *
 * This class encapsulates all state for a single SyncPlay watching group,
 * including member management, playback state, queue management, and chat.
 *
 * ## Playback States
 *
 * - STATE_PLAYING: Media is actively playing
 * - STATE_PAUSED: Media is paused
 * - STATE_BUFFERING: Media is buffering (waiting for data)
 * - STATE_STOPPED: No media is loaded or playback is stopped
 *
 * ## Host Election
 *
 * When the host leaves the group, a new host is automatically elected
 * based on the oldest member (longest time in the group). This ensures
 * continuity even when the original host disconnects.
 *
 * ## Position Tolerance
 *
 * Position tolerance (default 2000ms) is used to determine if a member's
 * playback position is "in sync" with the group. Members outside this
 * tolerance may need to seek to catch up.
 *
 * ## S446 — Member Sync Policy: NUDGE, never force-seek
 *
 * The group records each member's LAST SELF-REPORTED playback position in
 * milliseconds ({@see recordMemberPosition()}), fed by the live
 * playback_sync ingest in SyncPlayManager::handlePlaybackSync(). On that
 * report the server evaluates {@see isMemberInSync()} — the predicate S291
 * removed as unreachably dead and whose liveness this storage makes
 * legitimate — and the DECIDED out-of-sync reaction is a NUDGE: one soft,
 * corrective playback_sync directive (drift + rate guidance keys) aimed at
 * the drifting member only. Per the owner ruling (2026-09-12) the server
 * NEVER issues a hostile seek in response to a member's own report: a
 * force-seek is hostile UX and seek frames stay reserved for host commands.
 *
 * Thresholds are DERIVED, never invented:
 * - sync window: {@see POSITION_TOLERANCE} (2000ms), the constant already
 *   documented for exactly this purpose;
 * - nudge cooldown: {@see NUDGE_COOLDOWN_MS} (1000ms) — the sync
 *   subsystem's own round-trip bound, TimeSync::MAX_ACCEPTABLE_RTT, so a
 *   second directive is never emitted before the member could plausibly
 *   have acted on the first;
 * - report staleness: {@see MEMBER_POSITION_STALENESS_MS} (300s) — the
 *   estate's existing stale-connection budget (config server.php
 *   'stale_connection_timeout' => 300, mirrored by the WS worker's 300s
 *   SyncPlay group-cleanup tick);
 * - guidance rate step: {@see NUDGE_RATE_STEP} (0.1) — the same 0.1 factor
 *   TimeSync already uses for drift correction (DRIFT_CORRECTION_FACTOR).
 *
 * ## INCIDENT playjump — the anchor is stamped; readers advance it at read time
 *
 * The stored playback position is an ANCHOR: host play/pause/seek writes it,
 * nothing else moves it. Before the cure, playback_sync echoes answered with
 * that raw value while state=playing, so every ~5s echo dragged
 * drift-correcting clients backward to a stale second — the "jump back a few
 * seconds" incident. Every anchor write therefore also stamps
 * {@see $playbackPositionAtMs}; consumers needing the group's CURRENT
 * position read {@see getAdvancedPlaybackPosition()} — anchor + elapsed at
 * 1×, clamped [0, duration] when known — and the S446 in-sync predicate
 * judges that same advanced anchor when handed the tick it already holds.
 * The echo, the nudge's drift_ms, and the predicate share ONE reference tick
 * per ingest, so a frame can never carry position and drift that disagree.
 *
 * S-auth-25 completes the cure on the OTHER broadcast surface: getState()
 * (the join reply + REST snapshot) used to embed the RAW anchor while the
 * echo chain shipped the advanced one — the joiner seeked to a stale second
 * and rubber-banded (finding auth-008). It now rides the same advanced
 * anchor, projected in whole-second quanta (join-sync agreement is bounded
 * by POSITION_TOLERANCE; sub-second live jitter never leaks into pinned
 * wire values). The anchor pair also gained a PROCESS-LOCAL monotonic twin
 * (finding auth-024): reads that hold both clocks cap the claimed wall
 * elapsed by the monotonic elapsed, so an NTP step or VM resume can no
 * longer teleport the authoritative position forward. serialize() carries
 * neither the twin nor the projection — the mirror stays the raw anchor,
 * exactly as before.
 *
 * Position storage is LIVE-ONLY worker state (mirrored in nothing): it is
 * absent from getState(), serialize()/deserialize() and the bridge merge,
 * so a write-through mirror frame (S445) can replace membership/host facets
 * but can neither fabricate nor clobber a member's reported position. Only
 * the wholesale paths that replace the GroupState object itself (adopt of
 * an unseen group, bridge delete) reset it — legitimately, because the live
 * reports died with the object.
 *
 * @author Phlix Development Team
 *
 * @see SyncPlayManager For group lifecycle management
 * @see TimeSync For time synchronization
 */
class GroupState
{
    /**
     * Playback state: Media is actively playing.
     */
    public const STATE_PLAYING = 'playing';

    /**
     * Playback state: Media is paused.
     */
    public const STATE_PAUSED = 'paused';

    /**
     * Playback state: Media is buffering.
     */
    public const STATE_BUFFERING = 'buffering';

    /**
     * Playback state: No media loaded or playback stopped.
     */
    public const STATE_STOPPED = 'stopped';

    /**
     * Maximum number of members allowed per group.
     */
    public const MAX_MEMBERS = 50;

    /**
     * Maximum number of items allowed in a group's playback queue.
     *
     * LOW-2 — mirrors the MAX_QUEUE_SIZE = 1000 ceiling the repo's job stores
     * (MetadataWriteJobStore, SimilarityJobStore, CollectionJobStore) already
     * enforce. Queue mutations REFUSE at the cap; they never silently evict
     * or grow without bound.
     */
    public const MAX_QUEUE_SIZE = 1000;

    /**
     * SH-016 — per-field length caps for the unbounded-copy vectors on the
     * SyncPlay command path. Without them one 10 MiB frame could embed a
     * megabyte-scale chat body in the rolling 100-message buffer, megabyte
     * display names in every member record, or megabyte opaque media_info in
     * each queue item — and every later mutation re-encodes and re-UPSERTs
     * the WHOLE state blob carrying them (SyncPlaySnapshotService).
     *
     * These are the canonical homes; enforcement is split by the review's
     * reject/truncate ruling with the semantic each vector deserves:
     *  - chat body: TRUNCATED (mb_strcut on a codepoint boundary) at the
     *    boundary AND here as the belt — a direct API caller cannot bypass
     *    the cap, and the stored bytes are exactly the broadcast bytes;
     *  - group/member names: REFUSED by SyncPlayManager::createGroup()/
     *    joinGroup() through the existing syncplay.create_failed /
     *    syncplay.join_failed envelopes (both the REST and WS rails inherit;
     *    no new wire codes);
     *  - queue media_id/media_info: REFUSED wholesale by the WS parser under
     *    the LOW-2 all-or-nothing law via the existing
     *    syncplay.queue_limit_exceeded envelope (the message disambiguates
     *    the arm; media_info is budgeted on its ENCODED size because the
     *    snapshot column is JSON — the same probe also refuses values
     *    json_encode cannot represent, e.g. a 1e999-decoded INF).
     */
    public const MAX_NAME_BYTES = 128;
    public const MAX_CHAT_MESSAGE_BYTES = 2048;
    public const MAX_MEDIA_ID_BYTES = 64;
    public const MAX_MEDIA_INFO_BYTES = 4096;

    /**
     * Default playback position tolerance in milliseconds.
     *
     * Members whose position differs from host by more than this
     * are considered "out of sync".
     */
    public const POSITION_TOLERANCE = 2000;

    /**
     * S446 — sentinel proving this class is the code home of the decided
     * out-of-sync policy (NUDGE over force-seek, owner ruling 2026-09-12).
     * The companion test-home sentinel lives in
     * tests/Unit/Session/SyncPlay/SyncPlayMemberSyncNudgeTest.php; the two
     * together are the token's only code homes.
     */
    public const SYNC_NUDGE_POLICY_ID = 'S446NUDGEPOIX9Q4';

    /**
     * S446 — minimum spacing between two corrective nudges to the SAME
     * member, in milliseconds.
     *
     * DERIVED, not invented: equal to TimeSync::MAX_ACCEPTABLE_RTT (1000ms)
     * — the sync subsystem's own bound for one full round trip. Re-issuing
     * a directive faster than the member could possibly have acknowledged
     * the previous one would be spam, so one round-trip envelope is the
     * natural rate floor.
     */
    public const NUDGE_COOLDOWN_MS = 1000;

    /**
     * S446 — age past which a member's stored position is no longer
     * actionable, in milliseconds.
     *
     * DERIVED, not invented: equal to the estate's existing stale-connection
     * budget — config/server.php 'websocket.stale_connection_timeout' => 300
     * seconds, the same figure the WS worker's SyncPlay group-cleanup tick
     * runs on. A position older than that belongs to a member the server
     * would already treat as disconnected, so it must never trigger a nudge.
     */
    public const MEMBER_POSITION_STALENESS_MS = 300_000;

    /**
     * S446 — soft speed-up / slow-down delta the nudge recommends, as a
     * fraction of normal rate (1 + 0.1 / 1 - 0.1).
     *
     * DERIVED, not invented: 0.1 is the correction factor the SyncPlay time
     * authority already applies to clock drift (TimeSync::DRIFT_CORRECTION_FACTOR).
     * It is guidance only — the client may ignore it; it is not a seek.
     */
    public const NUDGE_RATE_STEP = 0.1;

    /** @var string Unique group identifier (format: sp_*) */
    private string $id;

    /** @var string Display name of the group */
    private string $name;

    /** @var string|null SHA256 hash of the group password, null if no password */
    private ?string $passwordHash = null;

    /** @var array<string, array{name: string, connection_id: string|null, joined_at: int, is_active: bool, is_host?: bool}> Group members indexed by member ID */
    private array $members = [];

    /** @var string|null The member ID of the current host, null if no host */
    private ?string $hostId = null;

    /** @var string|null The current media item ID being played */
    private ?string $currentMediaId = null;

    /** @var int Duration of the current media in milliseconds */
    private int $currentMediaDuration = 0;

    /** @var int Current playback position in milliseconds */
    private int $playbackPosition = 0;

    /**
     * INCIDENT playjump — wall-clock millisecond stamp (Messages::nowMs()
     * scale) of the last write to {@see $playbackPosition}. The anchor
     * itself moves only on explicit host play/pause/seek; this stamp is what
     * makes the group's authoritative position ADVANCEABLE between those
     * events, instead of echoing frozen while members keep playing.
     *
     * A facet OF THE ANCHOR (unlike the live-only S446 member positions,
     * which measure per-member reports rather than group truth): it rides
     * serialize()/deserialize() so a worker handoff keeps advancing the
     * echo instead of re-freezing it at the restore instant — measured in
     * GroupStateAnchorAdvanceTest::testRestoredPlayingGroupKeepsAdvancing
     * AcrossAWorkerHandoff, RED under the live-only draft (a restore lost
     * 90s of advancement = the rubber-band once per deploy). Blobs predating
     * this field self-heal to restore-time-now: they can only under-claim
     * elapsed, never inject a forward leap.
     *
     * @var int Anchor write time in Unix milliseconds
     */
    private int $playbackPositionAtMs;

    /**
     * S-auth-25 (finding auth-024) — monotonic millisecond stamp (Messages::
     * nowHrtimeMs() scale) taken ALONGSIDE {@see $playbackPositionAtMs}
     * whenever the anchor was written with the LIVE clock.
     *
     * The wall delta between an anchor and a later read can teleport on a
     * forward NTP step or VM resume — the whole point of the anchor advance
     * is that it tracks real playback, and a stepped clock would lie. A
     * paired stamp lets a reader that holds BOTH clocks cap the claimed wall
     * elapsed by the monotonic elapsed since the same anchor.
     *
     * PROCESS-LOCAL BY CONSTRUCTION: hrtime() is meaningless across a fork,
     * so this stamp never rides serialize()/deserialize() (a restored group
     * falls back to the pure wall-carry law until its next in-process anchor
     * write) and never crosses the S445 bridge. Wall-only synthetics (tests
     * injecting an explicit $anchorAtMs) leave it null: an anchor whose epoch
     * stamp never had a live monotonic twin has no comparable pair — the cap
     * law stays inert for it instead of inventing one.
     *
     * @var int|null Anchor write time in monotonic milliseconds, or null
     */
    private ?int $anchorHrtimeMs = null;

    /** @var string Current playback state (one of STATE_*) */
    private string $playbackState = self::STATE_STOPPED;

    /** @var array<int, array{media_id: string, media_info: array<string, mixed>, added_at: int, added_by: string|null}> Playback queue items */
    private array $playbackQueue = [];

    /** @var array<int, array{member_id: string, message: string, timestamp: int}> Chat messages (max 100 stored) */
    private array $chatMessages = [];

    /** @var int Unix timestamp when the group was created */
    private int $createdAt;

    /** @var int Unix timestamp of the last group activity */
    private int $lastActivityAt;

    /** @var int Position tolerance in milliseconds for sync detection */
    private int $positionTolerance;

    /**
     * S446 — last self-reported playback position per member, LIVE-ONLY.
     *
     * Keyed by member ID; `position` is milliseconds (frames have carried ms
     * since S417), `at_ms` is the wall-clock millisecond stamp the report was
     * ingested at. Never serialized, never mirrored over the S445 bridge,
     * never part of getState() — see the class policy docblock.
     *
     * @var array<string, array{position: int, at_ms: int}>
     */
    private array $memberPositions = [];

    /**
     * S446 — wall-clock millisecond stamp of the last nudge slot claimed per
     * member ({@see claimNudgeSlot()}). LIVE-ONLY like {@see $memberPositions}.
     *
     * @var array<string, int>
     */
    private array $lastNudgeAtMs = [];

    public function __construct(
        string $id,
        string $name,
        ?string $passwordHash = null,
        int $positionTolerance = self::POSITION_TOLERANCE
    ) {
        $this->id = $id;
        $this->name = $name;
        $this->passwordHash = $passwordHash;
        $this->positionTolerance = $positionTolerance;
        $this->createdAt = time();
        $this->lastActivityAt = time();
        $this->playbackPositionAtMs = Messages::nowMs();
        // S-auth-25: a live-clock anchor gets its monotonic twin immediately
        // (same clock regime as the stamp it pairs with — see the property).
        $this->anchorHrtimeMs = Messages::nowHrtimeMs();
    }

    /**
     * Get the unique group identifier.
     *
     * @return string Group ID (format: sp_*)
     */
    public function getId(): string
    {
        return $this->id;
    }

    /**
     * Get the group's display name.
     *
     * @return string The group name
     */
    public function getName(): string
    {
        return $this->name;
    }

    /**
     * Check if the group is password protected.
     *
     * @return bool True if a password is required to join
     */
    public function hasPassword(): bool
    {
        return $this->passwordHash !== null;
    }

    /**
     * Verify a password against the group's password.
     *
     * If the group has no password, this always returns true.
     * Uses timing-safe comparison to prevent timing attacks.
     *
     * @param string $password The password to verify
     * @return bool True if password is correct or no password required
     */
    public function verifyPassword(string $password): bool
    {
        if ($this->passwordHash === null) {
            return true;
        }

        return CredentialDigest::match($password, $this->passwordHash);
    }

    /**
     * Canonical group-gate digest shape: exactly 64 lowercase hex characters
     * (a SHA-256 digest as SPEC §4/§8.2 defines `password_hash`). Every stored
     * hash — server-hashed plaintext or wire-supplied digest normalized by the
     * boundary parser — satisfies this, so it doubles as the storage invariant
     * enforced by GroupState::deserialize() and the manager's fail-fast guards.
     */
    public static function isCanonicalPasswordHash(string $hash): bool
    {
        return preg_match('/^[0-9a-f]{64}$/', $hash) === 1;
    }

    /**
     * Verify a wire-supplied SHA-256 hex gate against the stored hash VERBATIM.
     *
     * HIGH-1 (SPEC §4): the `password_hash` field carries the CLIENT's own
     * SHA-256 hex digest, so the server must compare it as-is — re-hashing a
     * hash would reject every spec-compliant client (and the pre-fix parser
     * that ignored the field entirely is what made pw-rooms silently public).
     *
     * A non-canonical digest can never match: the stored gate is canonical by
     * construction (createGroup hashes via hash('sha256'), the wire parser
     * validates-then-normalizes, deserialize refuses malformed blobs), so
     * returning false here is a belt-and-braces fail-CLOSED for direct callers.
     *
     * @param string $passwordHash Supplied digest (canonical lowercase 64-hex)
     * @return bool True when the group is open or the digest matches
     */
    public function verifyPasswordHash(string $passwordHash): bool
    {
        if ($this->passwordHash === null) {
            return true;
        }

        if (!self::isCanonicalPasswordHash($passwordHash)) {
            return false;
        }

        return hash_equals($this->passwordHash, $passwordHash);
    }

    /**
     * Get all members of the group.
     *
     * @return array<string, array{name: string, connection_id: string|null, joined_at: int, is_active: bool,
     *     is_host?: bool}> Members indexed by ID
     */
    public function getMembers(): array
    {
        return $this->members;
    }

    /**
     * Get the number of members in the group.
     *
     * @return int Member count
     */
    public function getMemberCount(): int
    {
        return count($this->members);
    }

    /**
     * Check if a member exists in the group.
     *
     * @param string $memberId The member ID to check
     * @return bool True if member exists
     */
    public function hasMember(string $memberId): bool
    {
        return isset($this->members[$memberId]);
    }

    /**
     * Get a specific member's data.
     *
     * @param string $memberId The member ID to retrieve
     * @return array{name: string, connection_id: string|null, joined_at: int, is_active: bool, is_host?: bool}|null
     * Member data array or null if not found
     */
    public function getMember(string $memberId): ?array
    {
        return $this->members[$memberId] ?? null;
    }

    /**
     * Add a member to the group.
     *
     * @param string $memberId Unique identifier for the member
     * @param array{name?: string, connection_id?: string|null} $memberData Member data including name and optional
     * connection_id
     * @return bool True if added successfully, false if at capacity or duplicate
     */
    public function addMember(string $memberId, array $memberData): bool
    {
        if (count($this->members) >= self::MAX_MEMBERS) {
            return false;
        }

        if (isset($this->members[$memberId])) {
            return false;
        }

        $this->members[$memberId] = [
            'name' => $memberData['name'] ?? 'Unknown',
            'connection_id' => $memberData['connection_id'] ?? null,
            'joined_at' => time(),
            'is_active' => true,
        ];

        $this->lastActivityAt = time();

        return true;
    }

    /**
     * Remove a member from the group.
     *
     * If the removed member was the host, a new host will be automatically
     * elected from the remaining members.
     *
     * @param string $memberId The member ID to remove
     * @return bool True if removed, false if member not found
     */
    public function removeMember(string $memberId): bool
    {
        if (!isset($this->members[$memberId])) {
            return false;
        }

        unset($this->members[$memberId]);
        // S446 — a departed member's live position and nudge stamp die with it;
        // stale entries must never be handed to a re-joining identity.
        unset($this->memberPositions[$memberId], $this->lastNudgeAtMs[$memberId]);

        // If host left, elect new host
        if ($this->hostId === $memberId) {
            $this->electNewHost();
        }

        $this->lastActivityAt = time();

        return true;
    }

    /**
     * Update a member's data.
     *
     * Only the fields known to the member shape are accepted; unknown keys are
     * ignored to preserve the typed structure.
     *
     * @param string $memberId The member ID to update
     * @param array<string, mixed> $updates Key-value pairs to update
     * @return bool True if updated, false if member not found
     */
    public function updateMember(string $memberId, array $updates): bool
    {
        if (!isset($this->members[$memberId])) {
            return false;
        }

        $current = $this->members[$memberId];

        if (array_key_exists('name', $updates) && is_string($updates['name'])) {
            $current['name'] = $updates['name'];
        }
        if (array_key_exists('connection_id', $updates)) {
            $rawConn = $updates['connection_id'];
            $current['connection_id'] = is_string($rawConn) ? $rawConn : null;
        }
        if (array_key_exists('joined_at', $updates) && is_int($updates['joined_at'])) {
            $current['joined_at'] = $updates['joined_at'];
        }
        if (array_key_exists('is_active', $updates) && is_bool($updates['is_active'])) {
            $current['is_active'] = $updates['is_active'];
        }
        if (array_key_exists('is_host', $updates) && is_bool($updates['is_host'])) {
            $current['is_host'] = $updates['is_host'];
        }

        $this->members[$memberId] = $current;
        $this->lastActivityAt = time();

        return true;
    }

    /**
     * Get the current host's member ID.
     *
     * @return string|null The host's member ID, or null if no host
     */
    public function getHostId(): ?string
    {
        return $this->hostId;
    }

    /**
     * Set a member as the group host.
     *
     * @param string $hostId The member ID to set as host
     * @return bool True if set successfully, false if member not found
     */
    public function setHost(string $hostId): bool
    {
        if (!isset($this->members[$hostId])) {
            return false;
        }

        $this->hostId = $hostId;
        $this->members[$hostId]['is_host'] = true;

        $this->lastActivityAt = time();

        return true;
    }

    /**
     * Elect a new host when the current host leaves.
     *
     * The new host is selected based on the oldest member (earliest joined).
     * S-auth-25 (finding auth-056): joined_at is a whole-second stamp, so
     * members who join inside the same second (the QR-scan family joining a
     * living room together) tie — under the old strict-less-than law the
     * winner was whichever entry the members dict happened to iterate FIRST,
     * and that insertion order is not stable across a worker handoff /
     * restore. Ties now break on the member ID's lexicographic order, which
     * is a total order every worker agrees on: same members, same host, no
     * matter the dict order. Members with no joined_at keep the old floor
     * semantics (treated as 0 — oldest possible).
     *
     * If no members remain, returns null.
     *
     * @return string|null The new host's member ID, or null if group is empty
     */
    public function electNewHost(): ?string
    {
        if (empty($this->members)) {
            $this->hostId = null;
            return null;
        }

        // Get the oldest member as fallback
        $oldestMember = null;
        $oldestTime = PHP_INT_MAX;

        foreach ($this->members as $id => $member) {
            $joinedAt = $member['joined_at'] ?? 0;
            if (
                $joinedAt < $oldestTime
                || ($joinedAt === $oldestTime
                    && $oldestMember !== null
                    && strcmp((string) $id, (string) $oldestMember) < 0)
            ) {
                $oldestTime = $joinedAt;
                $oldestMember = $id;
            }
        }

        if ($this->hostId !== null && isset($this->members[$this->hostId])) {
            $this->members[$this->hostId]['is_host'] = false;
        }

        $this->hostId = $oldestMember;

        if ($oldestMember !== null) {
            $this->members[$oldestMember]['is_host'] = true;
        }

        return $this->hostId;
    }

    /**
     * Check if a member is the group host.
     *
     * @param string $memberId The member ID to check
     * @return bool True if the member is the host
     */
    public function isHost(string $memberId): bool
    {
        return $this->hostId === $memberId;
    }

    /**
     * Get the current media item ID.
     *
     * @return string|null The media ID or null if no media is loaded
     */
    public function getCurrentMediaId(): ?string
    {
        return $this->currentMediaId;
    }

    /**
     * Get the duration of the current media.
     *
     * @return int Duration in milliseconds
     */
    public function getCurrentMediaDuration(): int
    {
        return $this->currentMediaDuration;
    }

    /**
     * Get the raw ANCHOR playback position — the last explicit host
     * play/pause/seek value, never extrapolated.
     *
     * INCIDENT playjump: consumers that need the group's CURRENT
     * authoritative position (the playback_sync echo chain) must use
     * {@see getAdvancedPlaybackPosition()}. S-auth-25 (finding auth-008):
     * the getState()/REST/broadcast projection now rides that advanced
     * anchor too (quantized to whole-second quanta — see
     * {@see projectedBroadcastPosition()}), so a joiner whose reply carries
     * a raw anchor while every later echo carries an advanced position no
     * longer rubber-bands; this getter stays the raw-anchor reading for
     * callers that deliberately want the stored value (drift bookkeeping,
     * the projection's own anchor leg).
     *
     * @return int Position in milliseconds
     *
     * @see getAdvancedPlaybackPosition() For the anchor-advanced reading
     */
    public function getPlaybackPosition(): int
    {
        return $this->playbackPosition;
    }

    /**
     * The anchor-ADVANCED authoritative group position (INCIDENT playjump cure).
     *
     *     while playing:  pos = anchor + elapsed × 1
     *     otherwise:      pos = raw anchor (unchanged)
     *
     * elapsed is clamped at zero, so a clock predating the anchor stamp can
     * never rewind the anchor, and the result is clamped to [0, duration]
     * when a duration is known. The advance is exact-millisecond by design:
     * whole-second quantization would leave two echoes inside one second
     * identical — the frozen-anchor defect in miniature. (The broadcast/REST
     * projection applies its own second-quantum on top — see
     * {@see projectedBroadcastPosition()} — but the realtime chain that
     * compares two reads, like this one, keeps full millisecond truth.)
     * No server state or wire payload carries a group playback rate, so the
     * multiplier is 1 by law; if a rate concept ever lands it enters here
     * and only here.
     *
     * S-auth-25 (finding auth-024) — monotonic cap: when the caller also
     * hands the LIVE monotonic reading ($nowHrtimeMs, Messages::nowHrtimeMs()
     * scale) AND this anchor was written by the live clock in THIS process
     * (so its monotonic twin exists), the claimed wall elapsed is capped by
     * the monotonic elapsed since the same anchor. A forward NTP step or a
     * VM resume can then no longer teleport the authoritative position ahead
     * of real playback time. Reads without the twin (the manager's injected
     * seam clocks, restored anchors) keep the pure wall law byte-exact.
     *
     * Reading is pure: neither the anchor nor its stamps move.
     *
     * @param int      $nowMs       Wall-clock milliseconds (Messages::nowMs() scale)
     * @param int|null $nowHrtimeMs Monotonic milliseconds (Messages::nowHrtimeMs()
     *                              scale) read at the same instant; enables the
     *                              auth-024 forward-step cap when comparable
     * @return int Position in milliseconds
     *
     * @see getPlaybackPosition() For the raw anchor
     */
    public function getAdvancedPlaybackPosition(int $nowMs, ?int $nowHrtimeMs = null): int
    {
        if ($this->playbackState !== self::STATE_PLAYING) {
            return $this->playbackPosition;
        }

        $elapsed = max(0, $nowMs - $this->playbackPositionAtMs);

        if ($nowHrtimeMs !== null && $this->anchorHrtimeMs !== null) {
            $elapsed = min($elapsed, max(0, $nowHrtimeMs - $this->anchorHrtimeMs));
        }

        $advanced = $this->playbackPosition + $elapsed;

        if ($this->currentMediaDuration > 0 && $advanced > $this->currentMediaDuration) {
            return $this->currentMediaDuration;
        }

        return max(0, $advanced);
    }

    /**
     * The broadcast/REST projection of the group position (S-auth-25,
     * finding auth-008).
     *
     * getState() used to embed the RAW anchor while the echo and nudge
     * chains shipped this advanced value — a joiner therefore seeked to a
     * stale second and every later correction dragged it forward again. The
     * projection now rides the same authority as the echo chain, capped by
     * the monotonic law, with one addition: the advance over the raw anchor
     * is floored to whole-second quanta. Why quanta are safe HERE and not in
     * the realtime comparison chain: no consumer compares two projections
     * inside a second (a group poll that found the position unchanged acts
     * exactly as a sub-second-unchanged one), the join reply is followed by
     * the first sync within seconds anyway, and POSITION_TOLERANCE (2000ms)
     * dwarfs the ≤999ms flooring. What it buys: every wire snapshot is a
     * deterministic function of (anchor, whole seconds elapsed) — live
     * microsecond jitter never leaks into pinned wire values, broadcast or
     * REST.
     *
     * @param int|null $nowMs       Wall-clock ms (default: the live clock)
     * @param int|null $nowHrtimeMs Monotonic ms (default: the live clock)
     * @return int Projected position in milliseconds
     */
    public function projectedBroadcastPosition(?int $nowMs = null, ?int $nowHrtimeMs = null): int
    {
        $advanced = $this->getAdvancedPlaybackPosition(
            $nowMs ?? Messages::nowMs(),
            $nowHrtimeMs ?? Messages::nowHrtimeMs()
        );

        $delta = $advanced - $this->playbackPosition;
        if ($delta > 0) {
            $delta -= $delta % 1000;
        }

        return max(0, $this->playbackPosition + $delta);
    }

    /**
     * Get the current playback state.
     *
     * @return string One of STATE_PLAYING, STATE_PAUSED, STATE_BUFFERING, STATE_STOPPED
     */
    public function getPlaybackState(): string
    {
        return $this->playbackState;
    }

    /**
     * Check if media is currently playing.
     *
     * @return bool True if playback state is STATE_PLAYING
     */
    public function isPlaying(): bool
    {
        return $this->playbackState === self::STATE_PLAYING;
    }

    /**
     * Set the current media item to play.
     *
     * @param string|null $mediaId The media item ID, or null to clear
     * @param int $duration Duration in milliseconds (default: 0)
     * @param int|null $anchorAtMs Anchor stamp, ms (default: the live clock)
     * @param int|null $anchorHrtimeMs Monotonic anchor twin, ms (S-auth-25;
     *                     default: the live monotonic clock when $anchorAtMs
     *                     is defaulted; explicit null with an injected wall
     *                     stamp keeps the anchor wall-only and the mono cap
     *                     law inert for it)
     * @return void
     */
    public function setCurrentMedia(
        ?string $mediaId,
        int $duration = 0,
        ?int $anchorAtMs = null,
        ?int $anchorHrtimeMs = null
    ): void {
        $this->currentMediaId = $mediaId;
        $this->currentMediaDuration = $duration;
        $this->playbackPosition = 0;
        $this->stampAnchor($anchorAtMs, $anchorHrtimeMs);
        $this->playbackState = self::STATE_STOPPED;
        // S446 — reported positions are meaningless across a media change
        // (they measure a different timeline); drop them with the position
        // they were relative to. Fresh reports re-populate on the next tick.
        $this->memberPositions = [];
        $this->lastNudgeAtMs = [];
        $this->lastActivityAt = time();
    }

    /**
     * Update the playback state and position.
     *
     * @param string $state One of STATE_PLAYING, STATE_PAUSED, STATE_BUFFERING, STATE_STOPPED
     * @param int $position Current position in milliseconds
     * @param int|null $anchorAtMs Anchor stamp, ms (default: the live clock) —
     *                             injected only by deterministic tests
     * @param int|null $anchorHrtimeMs Monotonic anchor twin, ms (S-auth-25;
     *                     see {@see setCurrentMedia()} for the pairing law)
     * @return void
     */
    public function updatePlayback(
        string $state,
        int $position,
        ?int $anchorAtMs = null,
        ?int $anchorHrtimeMs = null
    ): void {
        $this->playbackState = $state;
        $this->playbackPosition = $position;
        $this->stampAnchor($anchorAtMs, $anchorHrtimeMs);
        $this->lastActivityAt = time();
    }

    /**
     * Set the playback position without changing state.
     *
     * Used during synchronization when receiving seek commands.
     *
     * @param int $position New position in milliseconds
     * @param int|null $anchorAtMs Anchor stamp, ms (default: the live clock)
     * @param int|null $anchorHrtimeMs Monotonic anchor twin, ms (S-auth-25;
     *                     see {@see setCurrentMedia()} for the pairing law)
     * @return void
     */
    public function setPlaybackPosition(int $position, ?int $anchorAtMs = null, ?int $anchorHrtimeMs = null): void
    {
        $this->playbackPosition = $position;
        $this->stampAnchor($anchorAtMs, $anchorHrtimeMs);
        $this->lastActivityAt = time();
    }

    /**
     * Stamp the anchor's clock pair (S-auth-25, finding auth-024).
     *
     * The pairing law:
     *  - live default (no wall stamp injected): BOTH stamps taken from the
     *    live clocks at the same instant — the anchor is mono-comparable;
     *  - explicit wall stamp, no twin: wall-only synthetic anchor — mono
     *    stays null so the cap law is inert for it (a test fabricating an
     *    epoch stamp has no honest monotonic twin to pair with);
     *  - explicit wall stamp WITH explicit twin: the caller supplies both
     *    readings of one fake instant — used by the hrtime injection test.
     *
     * @param int|null $anchorAtMs Wall-clock anchor stamp, ms
     * @param int|null $anchorHrtimeMs Monotonic anchor twin, ms
     */
    private function stampAnchor(?int $anchorAtMs, ?int $anchorHrtimeMs): void
    {
        if ($anchorAtMs === null) {
            $this->playbackPositionAtMs = Messages::nowMs();
            $this->anchorHrtimeMs = Messages::nowHrtimeMs();
            return;
        }

        $this->playbackPositionAtMs = $anchorAtMs;
        $this->anchorHrtimeMs = $anchorHrtimeMs;
    }

    // -----------------------------------------------------------------
    // S446 — per-member reported position storage + the live sync predicate
    // -----------------------------------------------------------------

    /**
     * Record a member's self-reported playback position (LIVE-ONLY state).
     *
     * Fed by the playback_sync ingest in SyncPlayManager. Only existing,
     * active members can hold a position; a report for an unknown member is
     * rejected with false rather than silently fabricating live state — the
     * caller has already resolved server-derived identity, so false means a
     * race (member left concurrently) and the report is simply dropped.
     *
     * A stored report is GROUP LIVENESS: like every other mutator here it
     * stamps {@see $lastActivityAt}, so a watch party mid-film — whose only
     * inbound traffic is the 5 s position report while no host command
     * lands — survives the stale sweep (playback-lag cure C1, INV-B
     * 2026-11-05). This mirrors the hub relay, which stamps roomActivity on
     * every echo ({@see phlix-hub src/SyncPlay/SyncPlayRelayWorker.php});
     * before this stamp the :8097 sweep tore down actively-watching groups
     * at GROUP_TIMEOUT of host-command silence.
     *
     * @param string $memberId  Server-derived member identity
     * @param int    $positionMs Reported playback position in milliseconds
     * @param int    $nowMs      Wall-clock milliseconds of ingestion (caller-supplied
     *                           so the predicate is a pure function of injected time)
     * @return bool True when stored, false for a non-member
     */
    public function recordMemberPosition(string $memberId, int $positionMs, int $nowMs): bool
    {
        if (!isset($this->members[$memberId])) {
            return false;
        }

        $this->memberPositions[$memberId] = [
            'position' => $positionMs,
            'at_ms' => $nowMs,
        ];
        $this->lastActivityAt = time();

        return true;
    }

    /**
     * Read back a member's stored live position, if any.
     *
     * @return array{position: int, at_ms: int}|null Null when the member never reported
     */
    public function getMemberPosition(string $memberId): ?array
    {
        return $this->memberPositions[$memberId] ?? null;
    }

    /**
     * The sync predicate S291 removed as unreachable dead code — revived with
     * the liveness that removal was waiting for: per-member position storage
     * ({@see recordMemberPosition()}) and a decided out-of-sync reaction
     * (NUDGE, see the class policy docblock and SyncPlayManager::
     * handlePlaybackSync()).
     *
     * Semantics are S291's verbatim: a group that is not actively PLAYING is
     * trivially in sync (drift does not accumulate against a stopped clock),
     * and any candidate position within the group's position tolerance of the
     * authoritative playback position is in sync.
     *
     * With no clock injected this judges the RAW anchor — the verbatim
     * S291 semantics, kept byte-for-byte for every existing caller. Given
     * the ingest tick it judges the ADVANCED anchor (INCIDENT playjump
     * one-reference rule): the echo position, the nudge drift_ms and this
     * predicate are then all computed from the same instant, so a member
     * playing faithfully against the advancing group is never nudged.
     *
     * @param int      $memberPosition A candidate member position in milliseconds
     * @param int|null $nowMs          Wall-clock ms of the judging instant, or null
     *                                 for the raw-anchor (S291 verbatim) reading
     * @return bool True when in sync (or when there is nothing to sync to)
     */
    public function isInSync(int $memberPosition, ?int $nowMs = null): bool
    {
        if ($this->playbackState !== self::STATE_PLAYING) {
            return true;
        }

        $anchor = $nowMs === null
            ? $this->playbackPosition
            : $this->getAdvancedPlaybackPosition($nowMs);

        return abs($memberPosition - $anchor) <= $this->positionTolerance;
    }

    /**
     * Predicate over the member's STORED live position — the consumption
     * site the policy docblock exists for. The member position and the
     * group anchor are judged on the SAME tick ($nowMs drives both the
     * staleness window and the anchor advance — INCIDENT playjump one-
     * reference rule).
     *
     * Unknown (never reported) or too-old-to-act-on (past
     * {@see MEMBER_POSITION_STALENESS_MS}) positions answer "in sync":
     * the server never nudges on absence of evidence, only on evidence of
     * drift. A rewound clock likewise cannot manufacture extra nudges —
     * staleness ages only forward.
     *
     * @param string $memberId Server-derived member identity
     * @param int    $nowMs    Wall-clock milliseconds (injected for determinism)
     * @return bool True when the member must NOT be nudged
     */
    public function isMemberInSync(string $memberId, int $nowMs): bool
    {
        $stored = $this->memberPositions[$memberId] ?? null;
        if ($stored === null) {
            return true;
        }

        if (($nowMs - $stored['at_ms']) > self::MEMBER_POSITION_STALENESS_MS) {
            return true;
        }

        return $this->isInSync($stored['position'], $nowMs);
    }

    /**
     * Atomically claim this member's nudge slot if the cooldown has elapsed.
     *
     * Check-and-set in one call, so the same ingest tick can never emit two
     * directives and back-to-back reports inside the cooldown window can
     * never emit more than one. Callers MUST evaluate isMemberInSync() first
     * and only claim in order to actually send: a claim burns the slot even
     * if the send afterwards fails, which is deliberate — the slot rate-limits
     * the reaction channel, not a successful write.
     *
     * Boundary: exactly NUDGE_COOLDOWN_MS after the previous claim the slot
     * is available again (>= semantics).
     *
     * @param string $memberId Server-derived member identity
     * @param int    $nowMs    Wall-clock milliseconds (injected for determinism)
     * @return bool True when the caller owns the slot and may send one nudge
     */
    public function claimNudgeSlot(string $memberId, int $nowMs): bool
    {
        $last = $this->lastNudgeAtMs[$memberId] ?? null;
        if ($last !== null && ($nowMs - $last) < self::NUDGE_COOLDOWN_MS) {
            return false;
        }

        $this->lastNudgeAtMs[$memberId] = $nowMs;

        return true;
    }

    /**
     * Get the current playback queue.
     *
     * @return array<int, array{media_id: string, media_info: array<string, mixed>, added_at: int,
     *     added_by: string|null}> Queue items
     */
    public function getPlaybackQueue(): array
    {
        return $this->playbackQueue;
    }

    /**
     * Add an item to the playback queue.
     *
     * LOW-2 — the queue is capped at {@see MAX_QUEUE_SIZE}; an add at the cap
     * is REFUSED (false), never silently accepted or evicting older items.
     *
     * @param string $mediaId The media item ID to add
     * @param array<string, mixed> $mediaInfo Additional media information (title, thumbnail, etc.)
     * @return bool True when the item was appended, false when the queue is full
     */
    public function addToQueue(string $mediaId, array $mediaInfo): bool
    {
        if (count($this->playbackQueue) >= self::MAX_QUEUE_SIZE) {
            return false;
        }

        $this->playbackQueue[] = [
            'media_id' => $mediaId,
            'media_info' => $mediaInfo,
            'added_at' => time(),
            'added_by' => $this->hostId,
        ];
        $this->lastActivityAt = time();

        return true;
    }

    /**
     * Remove an item from the playback queue.
     *
     * @param string $mediaId The media ID to remove
     * @return bool True if found and removed
     */
    public function removeFromQueue(string $mediaId): bool
    {
        foreach ($this->playbackQueue as $index => $item) {
            if ($item['media_id'] === $mediaId) {
                array_splice($this->playbackQueue, $index, 1);
                $this->lastActivityAt = time();
                return true;
            }
        }
        return false;
    }

    /**
     * Clear all items from the playback queue.
     *
     * @return void
     */
    public function clearQueue(): void
    {
        $this->playbackQueue = [];
        $this->lastActivityAt = time();
    }

    /**
     * Get the next item in the queue without removing it.
     *
     * @return array{media_id: string, media_info: array<string, mixed>, added_at: int, added_by: string|null}|null The
     * first queue item or null if queue is empty
     */
    public function getNextInQueue(): ?array
    {
        return $this->playbackQueue[0] ?? null;
    }

    /**
     * Get recent chat messages.
     *
     * Returns the most recent messages up to the specified limit.
     * Messages are returned in chronological order (oldest first).
     *
     * @param int $limit Maximum number of messages to return (default: 50, max: 100)
     * @return array<int, array{member_id: string, message: string, timestamp: int}> Chat messages
     */
    public function getChatMessages(int $limit = 50): array
    {
        return array_slice($this->chatMessages, -$limit);
    }

    /**
     * Add a chat message to the group chat.
     *
     * Messages are stored in a rolling buffer of up to 100 messages.
     * Older messages are automatically discarded when the limit is exceeded.
     *
     * @param string $memberId The ID of the member sending the message
     * @param string $message The chat message content
     * @return void
     */
    public function addChatMessage(string $memberId, string $message): void
    {
        // SH-016 belt — the WS boundary already truncates to the budget;
        // enforcing here too means no future direct caller can smuggle an
        // oversized body into the rolling buffer (whose whole blob every
        // later snapshot mutation re-encodes). mb_strcut keeps the cut on a
        // codepoint boundary. Idempotent on already-bounded text, so the
        // stored bytes and the broadcast bytes stay identical.
        $message = strlen($message) > self::MAX_CHAT_MESSAGE_BYTES
            ? mb_strcut($message, 0, self::MAX_CHAT_MESSAGE_BYTES, 'UTF-8')
            : $message;

        $this->chatMessages[] = [
            'member_id' => $memberId,
            'message' => $message,
            'timestamp' => time(),
        ];

        // Keep only last 100 messages
        if (count($this->chatMessages) > 100) {
            array_shift($this->chatMessages);
        }

        $this->lastActivityAt = time();
    }

    /**
     * Get the timestamp when the group was created.
     *
     * @return int Unix timestamp
     */
    public function getCreatedAt(): int
    {
        return $this->createdAt;
    }

    /**
     * Get the timestamp of the last group activity.
     *
     * Activity includes member joins/leaves, playback commands, and chat messages.
     * Used for stale group cleanup.
     *
     * @return int Unix timestamp
     */
    public function getLastActivityAt(): int
    {
        return $this->lastActivityAt;
    }

    /**
     * Get the position tolerance setting.
     *
     * @return int Tolerance in milliseconds
     */
    public function getPositionTolerance(): int
    {
        return $this->positionTolerance;
    }

    /**
     * Get the full group state for broadcasting to clients.
     *
     * Returns a comprehensive state array including members dictionary,
     * playback info, queue, and timestamps.
     *
     * S-auth-25 (finding auth-008): 'playback_position' carries the
     * projection — the advanced anchor floored to whole-second quanta
     * ({@see projectedBroadcastPosition()}) — not the raw anchor, so the
     * join reply and the joiner's first sync agree instead of rubber-banding.
     * The optional clock params exist for the same-tick determinism law in
     * tests; production always calls this bare.
     *
     * @param int|null $nowMs       Wall-clock ms (default: the live clock)
     * @param int|null $nowHrtimeMs Monotonic ms (default: the live clock)
     * @return array<string, mixed> Full group state
     *
     * @example
     * ```php
     * $state = $group->getState();
     * // ['group_id' => 'sp_abc123', 'group_name' => 'Movie Night', 'members' => ['member_id' => [...]], ...]
     * ```
     */
    public function getState(?int $nowMs = null, ?int $nowHrtimeMs = null): array
    {
        $membersDict = [];
        foreach ($this->members as $id => $member) {
            $membersDict[$id] = [
                'id' => $id,
                'name' => $member['name'] ?? 'Unknown',
                'is_host' => $id === $this->hostId,
                'joined_at' => $member['joined_at'] ?? time(),
            ];
        }

        return [
            'group_id' => $this->id,
            'group_name' => $this->name,
            'member_count' => $this->getMemberCount(),
            'members' => $membersDict,
            'host_id' => $this->hostId,
            'current_media_id' => $this->currentMediaId,
            'current_media_duration' => $this->currentMediaDuration,
            'playback_position' => $this->projectedBroadcastPosition($nowMs, $nowHrtimeMs),
            'playback_state' => $this->playbackState,
            'queue' => $this->playbackQueue,
            'created_at' => $this->createdAt,
            'last_activity_at' => $this->lastActivityAt,
        ];
    }

    /**
     * Serialize group state for persistence.
     *
     * Creates an array representation of the group state that can be
     * stored and later restored using deserialize().
     *
     * @return array<string, mixed> Serialized group state
     *
     * @see deserialize() For restoring serialized state
     */
    public function serialize(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'password_hash' => $this->passwordHash,
            'members' => $this->members,
            'host_id' => $this->hostId,
            'current_media_id' => $this->currentMediaId,
            'current_media_duration' => $this->currentMediaDuration,
            'playback_position' => $this->playbackPosition,
            // INCIDENT playjump — the anchor's stamp rides the anchor: a
            // worker handoff must keep advancing the echo, not re-freeze it
            // (see $playbackPositionAtMs). getState() deliberately does NOT
            // carry it — the public broadcast shape is unchanged.
            // S-auth-25: the monotonic twin ($anchorHrtimeMs) is
            // process-local BY LAW and rides NOTHING — hrtime is meaningless
            // across a fork, so a restored group falls back to the pure
            // wall-carry advance until its next in-process anchor write.
            'playback_position_at_ms' => $this->playbackPositionAtMs,
            'playback_state' => $this->playbackState,
            'playback_queue' => $this->playbackQueue,
            'chat_messages' => $this->chatMessages,
            'created_at' => $this->createdAt,
            'last_activity_at' => $this->lastActivityAt,
            'position_tolerance' => $this->positionTolerance,
        ];
    }

    /**
     * Restore a group state from serialized data.
     *
     * Reconstructs a GroupState instance from data previously created
     * by serialize().
     *
     * @param array<string, mixed> $data Serialized group state
     * @return self Restored group state instance
     *
     * @see serialize() For creating serializable state
     */
    public static function deserialize(array $data): self
    {
        $id = $data['id'] ?? null;
        $name = $data['name'] ?? null;
        if (!is_string($id) || !is_string($name)) {
            throw new \InvalidArgumentException('GroupState::deserialize requires string id and name');
        }

        $passwordHashRaw = $data['password_hash'] ?? null;
        // HIGH-1/MED-1 — the stored gate is canonical hex or absent. A blob that
        // smuggles in anything else is REFUSED outright, never coerced to null:
        // nulling a malformed hash would silently make a protected room public,
        // the exact fail-open this deserializer exists to gate.
        if ($passwordHashRaw === null) {
            $passwordHash = null;
        } elseif (is_string($passwordHashRaw) && self::isCanonicalPasswordHash($passwordHashRaw)) {
            $passwordHash = $passwordHashRaw;
        } else {
            throw new \InvalidArgumentException(
                'GroupState::deserialize requires password_hash to be a canonical 64-char hex digest or null'
            );
        }

        $positionToleranceRaw = $data['position_tolerance'] ?? self::POSITION_TOLERANCE;
        $positionTolerance = is_int($positionToleranceRaw) ? $positionToleranceRaw : self::POSITION_TOLERANCE;

        $group = new self($id, $name, $passwordHash, $positionTolerance);

        $group->members = self::deserializeMembers($data['members'] ?? []);

        $hostIdRaw = $data['host_id'] ?? null;
        $group->hostId = is_string($hostIdRaw) ? $hostIdRaw : null;

        // MED-1(3) — host ∈ members is a class invariant that must survive
        // deserialization of EXTERNALLY-SOURCED blobs (the S445 bridge socket,
        // a REST snapshot row). A claimed host absent from the membership set is
        // dropped and the oldest member elected through the same election the
        // live leave-path uses; per-member is_host flags are then normalized
        // against the resolved host so a forged blob can neither self-elect a
        // ghost host nor mark non-host members as host.
        if ($group->hostId !== null && !isset($group->members[$group->hostId])) {
            $group->hostId = null;
        }
        if ($group->hostId === null && $group->members !== []) {
            $group->electNewHost();
        }
        foreach ($group->members as $memberIdKey => $memberShape) {
            if (array_key_exists('is_host', $memberShape)) {
                $group->members[$memberIdKey]['is_host'] = ((string) $memberIdKey) === $group->hostId;
            }
        }

        $currentMediaIdRaw = $data['current_media_id'] ?? null;
        $group->currentMediaId = is_string($currentMediaIdRaw) ? $currentMediaIdRaw : null;

        $currentMediaDurationRaw = $data['current_media_duration'] ?? 0;
        $group->currentMediaDuration = is_int($currentMediaDurationRaw) ? $currentMediaDurationRaw : 0;

        $playbackPositionRaw = $data['playback_position'] ?? 0;
        $group->playbackPosition = is_int($playbackPositionRaw) ? $playbackPositionRaw : 0;

        // INCIDENT playjump — the anchor stamp survives the round trip so a
        // worker handoff keeps advancing the echo instead of re-freezing it
        // (measured: the live-only draft lost 90s of advancement across a
        // restore — the rubber-band once per deploy). Blobs predating the
        // field, and malformed ones (non-int, negative), self-heal to
        // restore-time-now: they can only under-claim elapsed, never inject
        // a forward leap from a clock no live worker vouches for.
        $playbackPositionAtRaw = $data['playback_position_at_ms'] ?? null;
        $group->playbackPositionAtMs = is_int($playbackPositionAtRaw) && $playbackPositionAtRaw >= 0
            ? $playbackPositionAtRaw
            : Messages::nowMs();

        // S-auth-25 (finding auth-024) — the monotonic twin NEVER restores:
        // the blob's epoch stamp was taken in another process, so no hrtime
        // reading here can be compared to it. Null keeps the anchor
        // wall-only (cap law inert, advance law unchanged) until the next
        // in-process anchor write re-pairs the clocks.
        $group->anchorHrtimeMs = null;

        $playbackStateRaw = $data['playback_state'] ?? self::STATE_STOPPED;
        $group->playbackState = is_string($playbackStateRaw) ? $playbackStateRaw : self::STATE_STOPPED;

        $group->playbackQueue = self::deserializeQueue($data['playback_queue'] ?? []);
        $group->chatMessages = self::deserializeChatMessages($data['chat_messages'] ?? []);

        $createdAtRaw = $data['created_at'] ?? null;
        $group->createdAt = is_int($createdAtRaw) ? $createdAtRaw : time();

        $lastActivityRaw = $data['last_activity_at'] ?? null;
        $group->lastActivityAt = is_int($lastActivityRaw) ? $lastActivityRaw : time();

        return $group;
    }

    /**
     * Narrow a raw `members` payload into the typed members shape.
     *
     * @param mixed $raw
     * @return array<string, array{name: string, connection_id: string|null, joined_at: int, is_active: bool,
     *     is_host?: bool}>
     */
    private static function deserializeMembers(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $key => $member) {
            if (!is_string($key) || !is_array($member)) {
                continue;
            }

            $name = $member['name'] ?? 'Unknown';
            $connId = $member['connection_id'] ?? null;
            $joinedAt = $member['joined_at'] ?? 0;
            $isActive = $member['is_active'] ?? true;

            $entry = [
                'name' => is_string($name) ? $name : 'Unknown',
                'connection_id' => is_string($connId) ? $connId : null,
                'joined_at' => is_int($joinedAt) ? $joinedAt : 0,
                'is_active' => is_bool($isActive) ? $isActive : true,
            ];

            if (isset($member['is_host']) && is_bool($member['is_host'])) {
                $entry['is_host'] = $member['is_host'];
            }

            $out[$key] = $entry;
        }

        return $out;
    }

    /**
     * Narrow a raw `playback_queue` payload into the typed queue shape.
     *
     * @param mixed $raw
     * @return array<int, array{media_id: string, media_info: array<string, mixed>, added_at: int,
     *     added_by: string|null}>
     */
    private static function deserializeQueue(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $item) {
            if (!is_array($item)) {
                continue;
            }
            $mediaId = $item['media_id'] ?? null;
            if (!is_string($mediaId)) {
                continue;
            }
            $mediaInfo = $item['media_info'] ?? [];
            $addedAt = $item['added_at'] ?? 0;
            $addedBy = $item['added_by'] ?? null;

            $mediaInfoOut = [];
            if (is_array($mediaInfo)) {
                foreach ($mediaInfo as $infoKey => $infoValue) {
                    if (is_string($infoKey)) {
                        $mediaInfoOut[$infoKey] = $infoValue;
                    }
                }
            }

            $out[] = [
                'media_id' => $mediaId,
                'media_info' => $mediaInfoOut,
                'added_at' => is_int($addedAt) ? $addedAt : 0,
                'added_by' => is_string($addedBy) ? $addedBy : null,
            ];
        }

        return $out;
    }

    /**
     * Narrow a raw `chat_messages` payload into the typed chat shape.
     *
     * @param mixed $raw
     * @return array<int, array{member_id: string, message: string, timestamp: int}>
     */
    private static function deserializeChatMessages(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }

        $out = [];
        foreach ($raw as $msg) {
            if (!is_array($msg)) {
                continue;
            }
            $memberId = $msg['member_id'] ?? null;
            $message = $msg['message'] ?? null;
            $timestamp = $msg['timestamp'] ?? null;
            if (is_string($memberId) && is_string($message) && is_int($timestamp)) {
                $out[] = [
                    'member_id' => $memberId,
                    'message' => $message,
                    'timestamp' => $timestamp,
                ];
            }
        }

        return $out;
    }

    /**
     * Create a SHA256 hash of a password.
     *
     * @param string $password The plaintext password
     * @return string 64-character hex string (SHA256)
     */
    public static function hashPassword(string $password): string
    {
        return CredentialDigest::digest($password);
    }
}
