<?php

/**
 * Phlix media server component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Session\SyncPlay;

use PHPUnit\Framework\TestCase;
use Phlix\Session\SyncPlay\GroupState;
use Phlix\Session\SyncPlay\SyncPlayBridge;
use Phlix\Session\SyncPlay\SyncPlayManager;
use Phlix\Session\SyncPlay\SyncPlaySnapshotService;
use Phlix\Server\WebSocket\ConnectionPool;
use Phlix\Tests\Unit\Server\WebSocket\TestConnection;
use Workerman\MySQL\Connection;

/**
 * S445 — the WS-side APPLY semantics of the write-through bridge, on two real
 * managers with a shared serialized mirror handed across (the transport leg
 * is SyncPlayBridgeTest; the served-state leg is the Integration suite).
 *
 * Contract under test: frames are idempotent (stamp-gated), adopt absent
 * groups wholesale, and MERGE into live groups — REST owns membership and
 * host, the live worker keeps its playback facets and its own connection ids.
 */
final class SyncPlayBridgeApplyTest extends TestCase
{
    /**
     * @param array<string, mixed> $overrides serialized-state key overrides
     * @return array<string, mixed>
     */
    private function serializedGroup(string $id, string $name = 'Room', array $overrides = []): array
    {
        $group = GroupState::deserialize(array_merge([
            'id' => $id,
            'name' => $name,
            'members' => ['u1' => ['name' => 'One', 'connection_id' => null, 'joined_at' => 1, 'is_active' => true]],
            'host_id' => 'u1',
        ], $overrides));

        return $group->serialize();
    }

    /**
     * @param array<string, mixed> $serialized
     */
    private function upsertFrame(array $serialized, int $stamp): array
    {
        return SyncPlayBridge::frame(SyncPlayBridge::OP_GROUP_UPSERT, ['group' => $serialized], $stamp);
    }

    private function deleteFrame(string $groupId, int $stamp): array
    {
        return SyncPlayBridge::frame(SyncPlayBridge::OP_GROUP_DELETE, ['group_id' => $groupId], $stamp);
    }

    public function testAnAbsentGroupIsAdoptedWholesaleAndIndexed(): void
    {
        $ws = new SyncPlayManager();

        $applied = $ws->applyBridgeFrame($this->upsertFrame($this->serializedGroup('sp_adopt', 'Adopted'), 100));

        $this->assertTrue($applied);
        $state = $ws->getGroupState('sp_adopt');
        $this->assertNotNull($state, 'adopted group must be live on the receiving worker');
        $this->assertSame('Adopted', $state['group_name']);
        $this->assertSame(['u1'], array_keys($state['members']));
        $this->assertSame('sp_adopt', $ws->getMemberGroup('u1'));
        $this->assertContains('sp_adopt', array_column($ws->listGroups(), 'id'));
    }

    public function testReDeliveryOfTheSameStampIsAnIdempotentSkip(): void
    {
        $ws = new SyncPlayManager();
        $frame = $this->upsertFrame($this->serializedGroup('sp_dup'), 500);

        $this->assertTrue($ws->applyBridgeFrame($frame));
        $this->assertTrue($ws->applyBridgeFrame($frame));
        $this->assertSame(1, $ws->getStats()['total_groups']);
    }

    public function testLateDeliveryIsGatedByTheStamp(): void
    {
        $ws = new SyncPlayManager();
        $newer = $this->serializedGroup('sp_gate', 'Newer', [
            'members' => [
                'u1' => ['name' => 'One', 'connection_id' => null, 'joined_at' => 1, 'is_active' => true],
                'u2' => ['name' => 'Two', 'connection_id' => null, 'joined_at' => 2, 'is_active' => true],
            ],
        ]);
        $older = $this->serializedGroup('sp_gate', 'Older');

        $this->assertTrue($ws->applyBridgeFrame($this->upsertFrame($newer, 2000)));
        $this->assertTrue($ws->applyBridgeFrame($this->upsertFrame($older, 1000)), 'stale frames report applied-or-skipped');

        $state = $ws->getGroupState('sp_gate');
        $this->assertNotNull($state);
        $this->assertSame(['u1', 'u2'], array_keys($state['members']), 'the stale frame must not resurrect the old membership');
    }

    public function testMergePreservesWsOwnedFacetsAndLiveConnections(): void
    {
        $ws = new SyncPlayManager();
        // The live worker: owns the group with a real WS connection + playback state.
        $create = $ws->createGroup('Live Room', null, 'u1', 'One', 'conn-live-u1');
        $this->assertTrue($create['success']);
        /** @var array{group: array{group_id: string}} $create */
        $groupId = $create['group']['group_id'];
        $ws->getGroup($groupId)?->setCurrentMedia('media-9', 100);
        $ws->getGroup($groupId)?->setPlaybackPosition(4321);

        // REST publishes from its mirror: same membership set PLUS a second
        // member, but the mirror's copy carries stale/absent connection ids
        // and no media (the mirror predates the WS-side playback write).
        $merged = $this->serializedGroup($groupId, 'Live Room', [
            'members' => [
                'u1' => ['name' => 'One Renamed', 'connection_id' => null, 'joined_at' => 1, 'is_active' => true],
                'u2' => ['name' => 'Two', 'connection_id' => null, 'joined_at' => 2, 'is_active' => true],
            ],
            'current_media_id' => null,
            'playback_position' => 0,
        ]);

        $this->assertTrue($ws->applyBridgeFrame($this->upsertFrame($merged, 7777)));

        $state = $ws->getGroupState($groupId);
        $this->assertNotNull($state);
        $this->assertSame(['u1', 'u2'], array_keys($state['members']), 'REST owns the membership set');
        $this->assertSame('One Renamed', $state['members']['u1']['name']);
        $this->assertSame('media-9', $state['current_media_id'], 'WS owns playback — the mirror must not blank it');
        $this->assertSame(4321, $state['playback_position']);
        $this->assertSame('conn-live-u1', $ws->getGroup($groupId)?->getMember('u1')['connection_id'] ?? null, 'live conn wins over the mirror null');
        $this->assertSame($groupId, $ws->getMemberGroup('u2'), 'the new member is indexed for broadcasts');
    }

    public function testMergeRemovesMembersThatRestDropped(): void
    {
        $ws = new SyncPlayManager();
        $create = $ws->createGroup('Shrink', null, 'u1', 'One', 'conn-1');
        /** @var array{group: array{group_id: string}} $create */
        $groupId = $create['group']['group_id'];
        $ws->joinGroup($groupId, 'u2', 'Two', null, 'conn-2');

        $withoutU2 = $this->serializedGroup($groupId, 'Shrink'); // members: u1 only
        $this->assertTrue($ws->applyBridgeFrame($this->upsertFrame($withoutU2, 3000)));

        $state = $ws->getGroupState($groupId);
        $this->assertNotNull($state);
        $this->assertSame(['u1'], array_keys($state['members']));
        $this->assertNull($ws->getMemberGroup('u2'));
    }

    public function testDeleteTombstonesAndBlocksResurrectionByAStaleUpsert(): void
    {
        $ws = new SyncPlayManager();
        $this->assertTrue($ws->applyBridgeFrame($this->upsertFrame($this->serializedGroup('sp_dead'), 1000)));

        $this->assertTrue($ws->applyBridgeFrame($this->deleteFrame('sp_dead', 2000)));
        $this->assertNull($ws->getGroupState('sp_dead'));
        $this->assertNull($ws->getMemberGroup('u1'));

        // Late-arriving pre-delete upsert (lower stamp): must NOT resurrect.
        $this->assertTrue($ws->applyBridgeFrame($this->upsertFrame($this->serializedGroup('sp_dead'), 1500)));
        $this->assertNull($ws->getGroupState('sp_dead'), 'a stale upsert must not resurrect a tombstoned group');

        // A genuinely newer upsert (post-recreate) must be adopted again.
        $this->assertTrue($ws->applyBridgeFrame($this->upsertFrame($this->serializedGroup('sp_dead'), 2500)));
        $this->assertNotNull($ws->getGroupState('sp_dead'));
    }

    public function testTombstonesArePrunedByTheStaleGroupSweep(): void
    {
        $ws = new SyncPlayManager();
        // Epoch-old stamp: tombstone with nothing live behind it.
        $this->assertTrue($ws->applyBridgeFrame($this->deleteFrame('sp_ancient', 1000)));
        $this->assertNull($ws->getGroupState('sp_ancient'));

        // Still gated immediately after (tombstone present): stale upsert skipped.
        $this->assertTrue($ws->applyBridgeFrame($this->upsertFrame($this->serializedGroup('sp_ancient'), 999)));
        $this->assertNull($ws->getGroupState('sp_ancient'));

        // Prune the epoch-old tombstone…
        $ws->cleanupStaleGroups(1);

        // …the map is bounded; the same ancient frame is "older than any live
        // truth" and re-applying is harmless (documented posture), while the
        // stamp gate stays intact for anything recent.
        $this->assertTrue($ws->applyBridgeFrame($this->upsertFrame($this->serializedGroup('sp_ancient'), 998)));
        $this->assertNotNull($ws->getGroupState('sp_ancient'));
    }

    public function testTheMaxGroupsCapAlsoGatesBridgeAdoptionOfNewGroups(): void
    {
        $ws = new SyncPlayManager();
        for ($i = 0; $i < 100; $i++) {
            $created = $ws->createGroup('Cap ' . $i, null, 'cap-user-' . $i, 'Cap');
            $this->assertTrue($created['success']);
        }

        $refused = $ws->applyBridgeFrame($this->upsertFrame($this->serializedGroup('sp_over_cap'), 100));
        $this->assertFalse($refused, 'the bridge must not be a back door around MAX_GROUPS');
        $this->assertNull($ws->getGroupState('sp_over_cap'));

        // Merging INTO an already-live group is still allowed at the cap.
        $existingId = $ws->getMemberGroup('cap-user-0');
        $this->assertNotNull($existingId);
        $this->assertTrue($ws->applyBridgeFrame($this->upsertFrame($this->serializedGroup($existingId, 'Cap 0'), 200)));
    }

    public function testMalformedFramesAreRefusedNotHalfApplied(): void
    {
        $ws = new SyncPlayManager();

        $this->assertFalse($ws->applyBridgeFrame(['op' => SyncPlayBridge::OP_GROUP_UPSERT, 'issued_at_ms' => 'not-an-int']));
        $this->assertFalse($ws->applyBridgeFrame(['op' => 'bogus', 'issued_at_ms' => 1]));
        $this->assertFalse($ws->applyBridgeFrame([
            'op' => SyncPlayBridge::OP_GROUP_UPSERT,
            'issued_at_ms' => 1,
            'group' => ['id' => 'sp_bad'], // deserialize throws on missing name -> false
        ]));
        $this->assertNull($ws->getGroupState('sp_bad'));
    }

    public function testAdoptGroupFromSerializedInstallsTheRestHydrateBaseWithoutTouchingStamps(): void
    {
        $rest = new SyncPlayManager();

        $this->assertTrue($rest->adoptGroupFromSerialized($this->serializedGroup('sp_hydrate', 'Mirror')));
        $state = $rest->getGroupState('sp_hydrate');
        $this->assertNotNull($state);
        $this->assertSame(['u1'], array_keys($state['members']));
        $this->assertSame('sp_hydrate', $rest->getMemberGroup('u1'));

        // Hydration is not bridge traffic: a later frame stamped anything still applies.
        $this->assertTrue($rest->applyBridgeFrame($this->upsertFrame($this->serializedGroup('sp_hydrate', 'Mirror'), 1)));
    }

    // =================================================================
    // MED-1(2) — a merge may NOT silently evict a member this worker still
    // holds a LIVE socket for; MED-1(3) — a blob cannot install a ghost host.
    // =================================================================

    #[\Override]
    protected function tearDown(): void
    {
        ConnectionPool::getInstance()->clear();
    }

    public function testMergeOmittingALiveConnectedMemberKeepsThemAndLogs(): void
    {
        $pool = ConnectionPool::getInstance();
        $live = new TestConnection('sock-live');
        $pool->add($live);

        $ws = new SyncPlayManager();
        $created = $ws->createGroup('Live Room', null, 'u1', 'One', 'sock-live');
        $groupId = $created['group']['group_id'];
        $this->assertIsString($groupId);

        // Forged-style blob: membership rewritten to a stranger, u1 omitted.
        $blob = GroupState::deserialize([
            'id' => $groupId,
            'name' => 'Hijacked',
            'members' => ['u9' => ['name' => 'Nine', 'connection_id' => null, 'joined_at' => 1, 'is_active' => true]],
            'host_id' => 'u9',
        ])->serialize();

        $this->assertTrue($ws->applyBridgeFrame($this->upsertFrame($blob, 900)));

        $state = $ws->getGroupState($groupId);
        $this->assertNotNull($state);
        $this->assertArrayHasKey('u1', $state['members'], 'a live-socketed member must never be silently evicted');
        $this->assertArrayHasKey('u9', $state['members'], 'the REST-owned additions still merge');
        $this->assertSame('u9', $state['host_id'], 'host facet stays REST-owned (u9 is a member, so it is legal)');
    }

    public function testMergeStillEvictsMembersWithoutALiveSocketOnThisWorker(): void
    {
        $ws = new SyncPlayManager();
        $created = $ws->createGroup('Phantom Room', null, 'u1', 'One', 'sock-ghost');
        $groupId = $created['group']['group_id'];
        $this->assertIsString($groupId);

        // 'sock-ghost' is deliberately NOT registered in the ConnectionPool —
        // parity with today's behavior for phantom/idle entries: REST owns them.
        $blob = GroupState::deserialize([
            'id' => $groupId,
            'name' => 'Cleared',
            'members' => [],
            'host_id' => null,
        ])->serialize();

        $this->assertTrue($ws->applyBridgeFrame($this->upsertFrame($blob, 900)));

        $state = $ws->getGroupState($groupId);
        $this->assertNotNull($state);
        $this->assertSame([], $state['members'], 'non-live members remain fully REST-evictable');
        $this->assertNull($ws->getMemberGroup('u1'));
    }

    public function testAdoptedBlobClaimingAGhostHostIsCorrectedByElection(): void
    {
        $ws = new SyncPlayManager();

        // Raw (not helper-built) blob: helpers round-trip through deserialize(),
        // which now repairs host∈members itself — so forge the shape directly.
        $forged = [
            'id' => 'sp_ghost_host',
            'name' => 'Claimed',
            'password_hash' => null,
            'members' => [
                'u2' => ['name' => 'Two', 'connection_id' => null, 'joined_at' => 5, 'is_active' => true],
                'u1' => ['name' => 'One', 'connection_id' => null, 'joined_at' => 2, 'is_active' => true],
            ],
            'host_id' => 'attacker-never-a-member',
        ];

        $this->assertTrue($ws->applyBridgeFrame($this->upsertFrame($forged, 100)));

        $state = $ws->getGroupState('sp_ghost_host');
        $this->assertNotNull($state);
        $this->assertSame('u1', $state['host_id'], 'a ghost host claim collapses to the oldest-member election');
    }

    // =================================================================
    // auth-007 — the durable snapshot publish is a CAS on a monotonic rev.
    // The inbound bridge law (issued_at_ms staleness gate on the envelope)
    // is untouched by this step; these pins cover (a) the apply path's
    // tolerance of an ADDITIVE unknown key inside the group blob (which is
    // how a rev may ride the internal frame in a later leg without a
    // bridge-version bump) and (b) the service-side CAS arms against a
    // scripted connection — the real-store legs live in
    // tests/Integration/Session/SyncPlay/SyncPlaySnapshotRevCasRealDbTest.
    // =================================================================

    public function testAnAdditiveUnknownKeyInTheUpsertBlobIsToleratedAndDropped(): void
    {
        $plain = $this->serializedGroup('sp_addkey');
        $withRev = $plain;
        $withRev['rev'] = 7; // internal revision token — additive payload key

        $ws = new SyncPlayManager();
        $this->assertTrue($ws->applyBridgeFrame($this->upsertFrame($withRev, 100)));

        // Same blob WITHOUT the extra key through a second worker: the two
        // installed states must be byte-identical — the rev neither lands nor
        // perturbs anything (deserialize reads explicit keys only).
        $control = new SyncPlayManager();
        $this->assertTrue($control->applyBridgeFrame($this->upsertFrame($plain, 100)));
        $this->assertSame(
            $control->getGroupState('sp_addkey'),
            $ws->getGroupState('sp_addkey'),
            'an additive blob key must not alter the installed state'
        );

        // And the round-trip pin the service relies on: re-serializing a blob
        // that carried a rev emits the canonical 15-key shape — no rev.
        $this->assertSame($plain, GroupState::deserialize($withRev)->serialize());
    }

    public function testPublishFromAStaleReadThrowsAndWritesNothingElse(): void
    {
        $service = new SyncPlaySnapshotService();
        $group = GroupState::deserialize($this->serializedGroup('sp_cas', 'Room'));

        /** @var list<array{0: string, 1: mixed}> $seen */
        $seen = [];
        $db = $this->mockSnapshotDb($seen, [
            [['serialized_state' => json_encode($group->serialize(), JSON_THROW_ON_ERROR), 'rev' => 1]], // the read
            0, // the guarded UPDATE: zero rows = a newer write exists
        ]);
        $this->injectConnection($service, $db);

        $this->assertNotNull($service->loadSerialized('sp_cas'));

        try {
            $service->publishGroup($group);
            $this->fail('a publish built from a superseded read must throw, not silently revert the newer row');
        } catch (\RuntimeException $e) {
            $this->assertStringContainsString('sp_cas', $e->getMessage());
            $this->assertStringContainsString('auth-007', $e->getMessage());
        }

        // Exactly the read + one guarded UPDATE — the loss path must not fall
        // back to the blind upsert (that would be the very clobber we cure).
        $this->assertCount(2, $seen);
        $this->assertStringContainsString('SELECT serialized_state, rev FROM syncplay_snapshots', $seen[0][0]);
        $this->assertStringStartsWith('UPDATE syncplay_snapshots SET', $seen[1][0]);
        $this->assertStringContainsString('WHERE group_id = ? AND rev < ?', $seen[1][0]);
    }

    public function testPublishFromAFreshReadWinsTheCasAndAdvancesTheStamp(): void
    {
        $service = new SyncPlaySnapshotService();
        $group = GroupState::deserialize($this->serializedGroup('sp_cas', 'Room'));

        /** @var list<array{0: string, 1: mixed}> $seen */
        $seen = [];
        $db = $this->mockSnapshotDb($seen, [
            [['serialized_state' => json_encode($group->serialize(), JSON_THROW_ON_ERROR), 'rev' => 1]], // the read
            1, // CAS win
            1, // second CAS win (the stamp must have advanced)
        ]);
        $this->injectConnection($service, $db);

        $this->assertNotNull($service->loadSerialized('sp_cas'));

        $service->publishGroup($group);
        $service->publishGroup($group);

        // Publish #1: base rev 1 → writes rev 2 and gates with `rev < 2`.
        $this->assertStringStartsWith('UPDATE syncplay_snapshots SET', $seen[1][0]);
        /** @var list<int|string> $p1 */
        $p1 = $seen[1][1];
        $this->assertSame(2, $p1[9], 'the SET rev param must be the read rev + 1');
        $this->assertSame('sp_cas', $p1[10]);
        $this->assertSame(2, $p1[11], 'the WHERE gate must reject any row at or past the new rev');

        // Publish #2 without an intervening read: the successful stamp moved
        // to 2, so this CAS must carry rev 3 — the sequence advances through
        // a single reader without ever re-using a consumed rev.
        /** @var list<int|string> $p2 */
        $p2 = $seen[2][1];
        $this->assertSame(3, $p2[9]);
        $this->assertSame(3, $p2[11]);
    }

    public function testPublishWithoutAProvenanceReadTakesTheAlwaysWinUpsert(): void
    {
        $service = new SyncPlaySnapshotService();
        $group = GroupState::deserialize($this->serializedGroup('sp_fresh', 'New Room'));

        /** @var list<array{0: string, 1: mixed}> $seen */
        $seen = [];
        $db = $this->mockSnapshotDb($seen, [1]);
        $this->injectConnection($service, $db);

        $service->publishGroup($group);

        // One statement, the upsert arm, fresh rows entering at rev 1 and the
        // duplicate arm bumping monotonically — the WS authority's always-win
        // posture (it never reads the store, so it never gets gated).
        $this->assertCount(1, $seen);
        $this->assertStringContainsString('INSERT INTO syncplay_snapshots', $seen[0][0]);
        $this->assertStringContainsString('updated_at, rev) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)', $seen[0][0]);
        $this->assertStringContainsString('rev = syncplay_snapshots.rev + 1', $seen[0][0]);
        $this->assertStringContainsString('ON DUPLICATE KEY UPDATE', $seen[0][0]);
    }

    public function testGroupStateNeverLeaksRevToTheWireShape(): void
    {
        $service = new SyncPlaySnapshotService();
        $group = GroupState::deserialize($this->serializedGroup('sp_shape', 'Shape'));

        /** @var list<array{0: string, 1: mixed}> $seen */
        $seen = [];
        $db = $this->mockSnapshotDb($seen, [
            [['serialized_state' => json_encode($group->serialize(), JSON_THROW_ON_ERROR), 'rev' => 9]],
        ]);
        $this->injectConnection($service, $db);

        $served = $service->getGroupState('sp_shape');
        $this->assertNotNull($served);
        $this->assertArrayNotHasKey(
            'rev',
            $served,
            'the rev column is internal to the durable store — the REST wire shape is unchanged'
        );
        $this->assertSame($group->getState(), $served);
    }

    /**
     * @param list<mixed> $returns scripted query() results, in call order
     * @param list<array{0: string, 1: mixed}> $seen captures [sql, params] per call
     */
    private function mockSnapshotDb(array &$seen, array $returns): Connection
    {
        $i = 0;
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            /** @param mixed $params */
            static function ($sql = '', $params = null) use (&$seen, &$i, $returns) {
                $seen[] = [(string) preg_replace('/\s+/', ' ', trim((string) $sql)), $params];
                $result = $returns[$i] ?? null;
                $i++;

                return $result;
            }
        );

        return $db;
    }

    private function injectConnection(SyncPlaySnapshotService $service, Connection $db): void
    {
        $prop = new \ReflectionProperty(SyncPlaySnapshotService::class, 'db');
        $prop->setValue($service, $db);
    }
}
