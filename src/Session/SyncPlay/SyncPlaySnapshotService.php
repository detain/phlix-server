<?php

/**
 * Phlix media server component: SyncPlay.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Session\SyncPlay;

use Phlix\Common\Database\ConnectionPool;
use Phlix\Shared\Database\UpsertSyntax;
use Workerman\MySQL\Connection;

/**
 * SyncPlaySnapshotService - Manages SyncPlay group state snapshots in the database.
 *
 * This service provides a read-only view of SyncPlay group state for HTTP/REST
 * workers. The authoritative state lives in the WS worker's SyncPlayManager
 * (count=1 process). After each mutation, the WS worker publishes a lightweight
 * snapshot to this table. REST controllers read from this snapshot instead of
 * creating their own ephemeral SyncPlayManager instances.
 *
 * ## Architecture
 *
 * - WS worker (count=1): Owns the authoritative SyncPlayManager. Calls
 *   publishSnapshot() after every mutation (createGroup, joinGroup, leaveGroup,
 *   playback commands) to update the shared snapshot table.
 * - HTTP workers (count=14): Stateless. Use this service to read group state
 *   for REST API responses (listGroups, getGroupState).
 *
 * ## Snapshot Contents
 *
 * Each snapshot contains:
 * - Lightweight fields for list queries (id, name, member_count, etc.)
 * - Full serialized_state (GroupState::serialize()) for detailed group reads
 * - A monotonic `rev` counter (migration 130) ordering the durable writes
 *
 * ## Monotonic rev + CAS on outbound publish (auth-007)
 *
 * Every durable write to a snapshot row bumps its `rev` exactly once. A
 * publish taken from a view this service previously READ (via getGroupState()
 * or loadSerialized() — the REST read-modify-write rails) is a compare-and-
 * swap UPDATE guarded by `rev < newRev`: if a newer write landed since that
 * read, the guard matches zero rows and publishGroup() throws instead of
 * silently reverting the fresher state. A snapshot write failure surfacing is
 * the controller's documented law (a 200 that lied about durability is worse
 * than a 500); the REST client retries against fresh truth.
 *
 * Writers with no provenance read — the WS authority (which never reads this
 * table; the bridge is its inbound channel and its issued_at_ms staleness
 * gate is a separate, untouched law) and the REST create rail (brand-new
 * id) — keep the always-win upsert, with the duplicate arm advancing rev via
 * a table-qualified `syncplay_snapshots.rev + 1` so their bumps remain
 * monotonic for any later CAS read.
 *
 * The rev is internal to this durable store: it is never added to any
 * returned shape (getGroupState() returns getState(), loadSerialized()
 * returns the serialize() payload) and it never rides a bridge frame in this
 * step — the inbound envelope law (SyncPlayBridge::frame()) is untouched.
 *
 * @package Phlix\Session\SyncPlay
 * @since 3.5
 */
class SyncPlaySnapshotService
{
    /** @var Connection|null Lazy DB connection */
    private ?Connection $db = null;

    /**
     * Provenance map: group id => the `rev` value the LAST read of that row
     * served to this process. Keyed by group id; stamped only by real reads
     * (getGroupState()/loadSerialized()), cleared on removeGroup(). A publish
     * with a stamp takes the CAS path; without one it takes the always-win
     * upsert (WS authority / fresh create), per the class docblock.
     *
     * @var array<string, int>
     */
    private array $servedRev = [];

    /**
     * Publish a snapshot for a single group.
     *
     * Called by the WS worker after each mutation. Upserts the snapshot row.
     *
     * SH-016 context for the size question this file's history keeps
     * circling: the re-encoded blob is the SUM of the per-field budgets the
     * ingest boundaries enforce upstream (GroupState::MAX_* constants — chat
     * bodies, display names, per-item media_id/media_info encoded budgets,
     * on top of the pre-existing 50-member / 1000-item count caps). No
     * single later mutation can be surprised by an uncapped field written
     * before the caps existed on a fresh worker; pre-cap durable rows
     * rehydrate from the snapshot itself and ride forward unchanged.
     *
     * @param GroupState $group The group state to snapshot
     * @return void
     * @throws \RuntimeException when this instance previously READ the row and
     *         a newer durable write has since advanced it (auth-007 CAS loss) —
     *         the stale view is NOT written and cannot revert group state
     */
    public function publishGroup(GroupState $group): void
    {
        $db = $this->getDb();

        $state = $group->serialize();
        $memberCount = $group->getMemberCount();

        // Build lightweight fields from the GroupState object
        $groupId = $group->getId();
        $groupName = $group->getName();
        $hasPassword = $group->hasPassword() ? 1 : 0;
        $currentMediaId = $group->getCurrentMediaId();
        $isPlaying = $group->isPlaying() ? 1 : 0;
        $playbackPosition = $group->getPlaybackPosition();
        $playbackState = $group->getPlaybackState();
        $updatedAt = time();
        $serializedState = json_encode($state, JSON_THROW_ON_ERROR);

        $servedRev = $this->servedRev[$groupId] ?? null;
        if ($servedRev !== null) {
            // CAS path: the view was built from a read of this row, so the
            // write must land strictly ahead of the rev that read saw. Zero
            // affected rows means a newer durable write exists (or the row
            // was deleted since — re-inserting from a stale base would
            // resurrect exactly the state a delete retired, so the CAS
            // deliberately does not insert on absence); either way the stale
            // view must NOT be written, and per the controller's durability
            // law the loss surfaces loudly rather than silently reverting.
            $newRev = $servedRev + 1;
            /** @var mixed $affected */
            $affected = $db->query(
                "UPDATE syncplay_snapshots SET
                    group_name = ?, member_count = ?, has_password = ?,
                    current_media_id = ?, is_playing = ?, playback_position = ?,
                    playback_state = ?, serialized_state = ?, updated_at = ?, rev = ?
                 WHERE group_id = ? AND rev < ?",
                [
                    $groupName,
                    $memberCount,
                    $hasPassword,
                    $currentMediaId,
                    $isPlaying,
                    $playbackPosition,
                    $playbackState,
                    $serializedState,
                    $updatedAt,
                    $newRev,
                    $groupId,
                    $newRev,
                ]
            );

            // Normalize defensively: workerman's UPDATE arm returns the
            // affected-row int, but a non-numeric answer is treated as LOST
            // (fail-closed — an unverifiable write is never claimed as won).
            $updated = is_numeric($affected) ? (int) $affected : 0;

            if ($updated < 1) {
                throw new \RuntimeException(
                    'SyncPlay snapshot publish lost its CAS for group ' . $groupId
                    . ' — a newer durable write (or a delete) advanced the row past rev '
                    . $servedRev . '; the stale view was not written [auth-007]'
                );
            }

            $this->servedRev[$groupId] = $newRev;

            return;
        }

        // Always-win path (no provenance read in this process): the WS
        // authority, or a REST create for a brand-new id. The duplicate arm
        // still bumps rev monotonically (table-qualified `syncplay_snapshots.rev + 1`
        // — under the `AS new_row` alias an unqualified ref is ambiguous) so a
        // later CAS reader sees every durable write counted; a fresh row enters at 1.
        $db->query(
            UpsertSyntax::adapt("INSERT INTO syncplay_snapshots
                (group_id, group_name, member_count, has_password, current_media_id,
                 is_playing, playback_position, playback_state, serialized_state, updated_at, rev)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)
              AS new_row
             ON DUPLICATE KEY UPDATE
                group_name = new_row.group_name,
                member_count = new_row.member_count,
                has_password = new_row.has_password,
                current_media_id = new_row.current_media_id,
                is_playing = new_row.is_playing,
                playback_position = new_row.playback_position,
                playback_state = new_row.playback_state,
                serialized_state = new_row.serialized_state,
                updated_at = new_row.updated_at,
                rev = syncplay_snapshots.rev + 1"),
            [
                $groupId,
                $groupName,
                $memberCount,
                $hasPassword,
                $currentMediaId,
                $isPlaying,
                $playbackPosition,
                $playbackState,
                $serializedState,
                $updatedAt,
            ]
        );
    }

    /**
     * Remove a group snapshot.
     *
     * Called when a group is deleted (empty group timeout, explicit leave of last member).
     *
     * @param string $groupId The group ID to remove
     * @return void
     */
    public function removeGroup(string $groupId): void
    {
        $db = $this->getDb();
        $db->query("DELETE FROM syncplay_snapshots WHERE group_id = ?", [$groupId]);
        // The row generation is gone: drop its provenance stamp so a later
        // publish for a RE-CREATED id carries no stale base (it re-hydrates
        // through a fresh read, or creates always-win at rev 1 again).
        unset($this->servedRev[$groupId]);
    }

    /**
     * List all group snapshots (lightweight summary).
     *
     * Returns the lightweight fields needed for listGroups REST responses.
     *
     * @return array<int, array{id: string, name: string, member_count: int, has_password: bool,
     *     current_media: string|null, is_playing: bool}> Group summaries
     */
    public function listGroups(): array
    {
        $db = $this->getDb();

        /** @var array<array<string, mixed>> $rows */
        $rows = $db->query(
            "SELECT group_id, group_name, member_count, has_password,
                    current_media_id, is_playing
             FROM syncplay_snapshots
             ORDER BY updated_at DESC"
        );

        $groups = [];
        foreach ($rows as $row) {
            /** @var array<string, mixed> $row */
            $memberCount = $row['member_count'];
            $hasPassword = $row['has_password'];
            $isPlaying = $row['is_playing'];
            $currentMediaId = $row['current_media_id'];
            $groupId = $row['group_id'];
            $groupName = $row['group_name'];

            $groups[] = [
                'id' => is_string($groupId) ? $groupId : '',
                'name' => is_string($groupName) ? $groupName : '',
                'member_count' => is_numeric($memberCount) ? (int) $memberCount : 0,
                'has_password' => (bool) $hasPassword,
                'current_media' => is_string($currentMediaId) ? $currentMediaId : null,
                'is_playing' => (bool) $isPlaying,
            ];
        }

        return $groups;
    }

    /**
     * Group id → member user-ids, for every snapshotted room (MED-2 visibility).
     *
     * Reads the members dict keys out of `serialized_state` server-side
     * (MySQL JSON_EXTRACT over the real JSON column — no state blobs cross
     * the wire for a membership question). The member keys are the JWT-subject
     * user ids exactly as {@see \Phlix\Session\SyncPlay\GroupState} indexes them,
     * which is what the REST read rails compare `$request->userId` against.
     *
     * @return array<string, list<string>> group id → list of member user ids
     */
    public function listGroupMemberships(): array
    {
        $db = $this->getDb();

        /** @var array<array<string, mixed>> $rows */
        $rows = $db->query(
            "SELECT group_id, JSON_EXTRACT(serialized_state, '\$.members') AS members
             FROM syncplay_snapshots"
        );

        $memberships = [];
        foreach ($rows as $row) {
            $groupId = $row['group_id'] ?? null;
            if (!is_string($groupId)) {
                continue;
            }

            $members = $row['members'] ?? null;
            if (is_string($members)) {
                $decoded = json_decode($members, true);
                $members = is_array($decoded) ? $decoded : [];
            }

            $ids = [];
            if (is_array($members)) {
                foreach (array_keys($members) as $memberId) {
                    if (is_string($memberId)) {
                        $ids[] = $memberId;
                    }
                }
            }
            $memberships[$groupId] = $ids;
        }

        return $memberships;
    }

    /**
     * Get a single group snapshot by ID.
     *
     * Returns the full serialized state, deserialized into the same format
     * that GroupState::getState() returns.
     *
     * @param string $groupId The group ID to fetch
     * @return array<string, mixed>|null The full group state or null if not found
     */
    public function getGroupState(string $groupId): ?array
    {
        $db = $this->getDb();

        /** @var array<array<string, mixed>> $rows */
        $rows = $db->query(
            "SELECT serialized_state, rev FROM syncplay_snapshots WHERE group_id = ?",
            [$groupId]
        );

        if (empty($rows)) {
            return null;
        }

        /** @var array<string, mixed> $firstRow */
        $firstRow = $rows[0];
        $this->stampServedRev($groupId, $firstRow);
        $serialized = $firstRow['serialized_state'] ?? null;
        if (!is_string($serialized)) {
            return null;
        }

        try {
            /** @var array<string, mixed> $data */
            $data = json_decode($serialized, true, 512, JSON_THROW_ON_ERROR);
            return GroupState::deserialize($data)->getState();
        } catch (\Throwable) {
            // If deserialization fails, fall back to raw snapshot fields
            return $this->getRawSnapshot($groupId);
        }
    }

    /**
     * Load the raw serialized_state array for one group (no getState() reshape).
     *
     * S445 write-through: the REST rails read-modify-write over the snapshot
     * store, so the mutation path needs the exact {@see GroupState::serialize()}
     * payload back (password hash, member records with their persisted
     * connection ids) to hydrate its worker-local manager before mutating.
     * This is a REST-side read of the REST-owned durable store - the WS worker
     * never calls it (it ingests bridge frames instead).
     *
     * @param string $groupId The group ID to load
     * @return array<string, mixed>|null Serialized group state or null if absent/unreadable
     */
    public function loadSerialized(string $groupId): ?array
    {
        $db = $this->getDb();

        /** @var array<array<string, mixed>> $rows */
        $rows = $db->query(
            "SELECT serialized_state, rev FROM syncplay_snapshots WHERE group_id = ?",
            [$groupId]
        );

        if (empty($rows)) {
            return null;
        }

        /** @var array<string, mixed> $firstRow */
        $firstRow = $rows[0];
        $this->stampServedRev($groupId, $firstRow);
        $serialized = $firstRow['serialized_state'] ?? null;
        if (!is_string($serialized)) {
            return null;
        }

        try {
            /** @var mixed $decoded */
            $decoded = json_decode($serialized, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return null;
        }

        if (!is_array($decoded)) {
            return null;
        }

        // A JSON object decodes (assoc) to a top-level array whose keys are
        // always strings; the nested values are validated downstream by
        // GroupState::deserialize.
        /** @var array<string, mixed> $state */
        $state = $decoded;

        return $state;
    }

    /**
     * Get raw snapshot fields without full deserialization.
     *
     * Fallback when serialized_state cannot be deserialized.
     *
     * @param string $groupId The group ID
     * @return array<string, mixed>|null Raw snapshot or null
     */
    private function getRawSnapshot(string $groupId): ?array
    {
        $db = $this->getDb();

        /** @var array<array<string, mixed>> $rows */
        $rows = $db->query(
            "SELECT * FROM syncplay_snapshots WHERE group_id = ?",
            [$groupId]
        );

        if (empty($rows)) {
            return null;
        }

        /** @var array<string, mixed> $row */
        $row = $rows[0];

        // Extract typed values with safe defaults
        $memberCount = $row['member_count'];
        $currentMediaId = $row['current_media_id'];
        $playbackPosition = $row['playback_position'];
        $updatedAt = $row['updated_at'];
        $groupId = $row['group_id'];
        $groupName = $row['group_name'];
        $playbackState = $row['playback_state'];

        return [
            'group_id' => is_string($groupId) ? $groupId : '',
            'group_name' => is_string($groupName) ? $groupName : '',
            'member_count' => is_numeric($memberCount) ? (int) $memberCount : 0,
            'members' => [], // Not available in lightweight snapshot
            'host_id' => null,
            'current_media_id' => is_string($currentMediaId) ? $currentMediaId : null,
            'current_media_duration' => 0,
            'playback_position' => is_numeric($playbackPosition) ? (int) $playbackPosition : 0,
            'playback_state' => is_string($playbackState) ? $playbackState : 'stopped',
            'queue' => [],
            'created_at' => is_numeric($updatedAt) ? (int) $updatedAt : 0,
            'last_activity_at' => is_numeric($updatedAt) ? (int) $updatedAt : 0,
        ];
    }

    /**
     * Record the rev a row-read served, for the CAS arm of publishGroup().
     *
     * Silent on absent/non-numeric rev (a store predating migration 130, or
     * a mocked read): without a number to order against, the next publish
     * for the group takes the always-win path rather than guessing a base —
     * which is exactly the pre-auth-007 behavior, so nothing regresses.
     *
     * @param array<string, mixed> $row
     */
    private function stampServedRev(string $groupId, array $row): void
    {
        $rev = $row['rev'] ?? null;
        if (is_numeric($rev)) {
            $this->servedRev[$groupId] = (int) $rev;
        }
    }

    /**
     * Get the database connection (lazy initialization).
     *
     * @return Connection
     */
    private function getDb(): Connection
    {
        if ($this->db === null) {
            $this->db = ConnectionPool::getConnection('mysql');
        }

        return $this->db;
    }
}
