<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Session\SyncPlay;

use PHPUnit\Framework\TestCase;
use Phlix\Session\SyncPlay\GroupState;

class GroupStateTest extends TestCase
{
    public function testCanCreateGroupState(): void
    {
        $group = new GroupState('group_123', 'Test Group');

        $this->assertInstanceOf(GroupState::class, $group);
        $this->assertEquals('group_123', $group->getId());
        $this->assertEquals('Test Group', $group->getName());
    }

    public function testGroupHasNoPasswordByDefault(): void
    {
        $group = new GroupState('group_123', 'Test Group');

        $this->assertFalse($group->hasPassword());
    }

    public function testGroupWithPasswordHasPassword(): void
    {
        $group = new GroupState('group_123', 'Test Group', GroupState::hashPassword('secret'));

        $this->assertTrue($group->hasPassword());
    }

    public function testVerifyPasswordReturnsTrueForCorrectPassword(): void
    {
        $group = new GroupState('group_123', 'Test Group', GroupState::hashPassword('secret'));

        $this->assertTrue($group->verifyPassword('secret'));
    }

    public function testVerifyPasswordReturnsFalseForIncorrectPassword(): void
    {
        $group = new GroupState('group_123', 'Test Group', GroupState::hashPassword('secret'));

        $this->assertFalse($group->verifyPassword('wrong'));
    }

    public function testVerifyPasswordReturnsTrueWhenNoPasswordSet(): void
    {
        $group = new GroupState('group_123', 'Test Group');

        $this->assertTrue($group->verifyPassword('any'));
        $this->assertTrue($group->verifyPassword(''));
    }

    public function testAddMemberIncreasesMemberCount(): void
    {
        $group = new GroupState('group_123', 'Test Group');

        $this->assertEquals(0, $group->getMemberCount());

        $group->addMember('member_1', ['name' => 'User 1']);

        $this->assertEquals(1, $group->getMemberCount());
    }

    public function testAddMemberReturnsFalseWhenGroupIsFull(): void
    {
        $group = new GroupState('group_123', 'Test Group');

        // Add max members
        for ($i = 0; $i < GroupState::MAX_MEMBERS; $i++) {
            $group->addMember("member_{$i}", ['name' => "User {$i}"]);
        }

        $result = $group->addMember('extra_member', ['name' => 'Extra']);

        $this->assertFalse($result);
    }

    public function testAddMemberReturnsFalseForDuplicateMember(): void
    {
        $group = new GroupState('group_123', 'Test Group');

        $group->addMember('member_1', ['name' => 'User 1']);
        $result = $group->addMember('member_1', ['name' => 'User 1']);

        $this->assertFalse($result);
    }

    public function testHasMemberReturnsTrueForExistingMember(): void
    {
        $group = new GroupState('group_123', 'Test Group');
        $group->addMember('member_1', ['name' => 'User 1']);

        $this->assertTrue($group->hasMember('member_1'));
        $this->assertFalse($group->hasMember('member_2'));
    }

    public function testGetMemberReturnsMemberData(): void
    {
        $group = new GroupState('group_123', 'Test Group');
        $group->addMember('member_1', ['name' => 'User 1']);

        $member = $group->getMember('member_1');

        $this->assertNotNull($member);
        $this->assertEquals('User 1', $member['name']);
        $this->assertArrayHasKey('joined_at', $member);
    }

    public function testRemoveMemberDecreasesMemberCount(): void
    {
        $group = new GroupState('group_123', 'Test Group');
        $group->addMember('member_1', ['name' => 'User 1']);

        $this->assertEquals(1, $group->getMemberCount());

        $group->removeMember('member_1');

        $this->assertEquals(0, $group->getMemberCount());
    }

    public function testRemoveNonExistentMemberReturnsFalse(): void
    {
        $group = new GroupState('group_123', 'Test Group');

        $result = $group->removeMember('nonexistent');

        $this->assertFalse($result);
    }

    public function testRemoveHostElectsNewHost(): void
    {
        $group = new GroupState('group_123', 'Test Group');
        $group->addMember('host_1', ['name' => 'Host 1']);
        $group->addMember('member_2', ['name' => 'Member 2']);
        $group->setHost('host_1');

        $this->assertTrue($group->isHost('host_1'));

        $group->removeMember('host_1');

        // New host should be elected
        $newHost = $group->getHostId();
        $this->assertNotNull($newHost);
        $this->assertTrue($group->isHost($newHost));
    }

    public function testSetHostReturnsFalseForNonMember(): void
    {
        $group = new GroupState('group_123', 'Test Group');

        $result = $group->setHost('nonexistent');

        $this->assertFalse($result);
    }

    public function testSetHostUpdatesHostStatus(): void
    {
        $group = new GroupState('group_123', 'Test Group');
        $group->addMember('member_1', ['name' => 'User 1']);

        $group->setHost('member_1');

        $this->assertTrue($group->isHost('member_1'));
        $this->assertEquals('member_1', $group->getHostId());
    }

    public function testElectNewHostReturnsOldestMember(): void
    {
        $group = new GroupState('group_123', 'Test Group');
        $group->addMember('member_1', ['name' => 'User 1']);
        $group->addMember('member_2', ['name' => 'User 2']);

        // member_1 was added first (older)
        $newHost = $group->electNewHost();

        $this->assertEquals('member_1', $newHost);
    }

    public function testElectNewHostReturnsNullForEmptyGroup(): void
    {
        $group = new GroupState('group_123', 'Test Group');

        $newHost = $group->electNewHost();

        $this->assertNull($newHost);
    }

    public function testUpdateMemberUpdatesMemberData(): void
    {
        $group = new GroupState('group_123', 'Test Group');
        $group->addMember('member_1', ['name' => 'User 1']);

        $group->updateMember('member_1', ['is_active' => false]);

        $member = $group->getMember('member_1');
        /** @var array{name: string, connection_id: string|null, joined_at: int, is_active: bool} $member */
        $this->assertFalse($member['is_active']);
    }

    public function testSetCurrentMediaUpdatesMediaInfo(): void
    {
        $group = new GroupState('group_123', 'Test Group');

        $group->setCurrentMedia('media_123', 60000);

        $this->assertEquals('media_123', $group->getCurrentMediaId());
        $this->assertEquals(60000, $group->getCurrentMediaDuration());
        $this->assertEquals(0, $group->getPlaybackPosition());
        $this->assertEquals(GroupState::STATE_STOPPED, $group->getPlaybackState());
    }

    public function testUpdatePlaybackUpdatesState(): void
    {
        $group = new GroupState('group_123', 'Test Group');
        $group->setCurrentMedia('media_123', 60000);

        $group->updatePlayback(GroupState::STATE_PLAYING, 5000);

        $this->assertEquals(GroupState::STATE_PLAYING, $group->getPlaybackState());
        $this->assertEquals(5000, $group->getPlaybackPosition());
        $this->assertTrue($group->isPlaying());
    }

    public function testAddToQueueAddsItem(): void
    {
        $group = new GroupState('group_123', 'Test Group');

        $group->addToQueue('media_1', ['name' => 'Video 1']);

        $queue = $group->getPlaybackQueue();
        $this->assertCount(1, $queue);
        $this->assertEquals('media_1', $queue[0]['media_id']);
    }

    public function testRemoveFromQueueRemovesItem(): void
    {
        $group = new GroupState('group_123', 'Test Group');
        $group->addToQueue('media_1', ['name' => 'Video 1']);
        $group->addToQueue('media_2', ['name' => 'Video 2']);

        $result = $group->removeFromQueue('media_1');

        $this->assertTrue($result);
        $queue = $group->getPlaybackQueue();
        $this->assertCount(1, $queue);
        $this->assertEquals('media_2', $queue[0]['media_id']);
    }

    public function testGetNextInQueueReturnsFirstItem(): void
    {
        $group = new GroupState('group_123', 'Test Group');
        $group->addToQueue('media_1', ['name' => 'Video 1']);
        $group->addToQueue('media_2', ['name' => 'Video 2']);

        $next = $group->getNextInQueue();
        /** @var array{media_id: string, media_info: array<string, mixed>, added_at: int, added_by: string|null} $next */
        $this->assertEquals('media_1', $next['media_id']);
    }

    public function testClearQueueRemovesAllItems(): void
    {
        $group = new GroupState('group_123', 'Test Group');
        $group->addToQueue('media_1', ['name' => 'Video 1']);
        $group->addToQueue('media_2', ['name' => 'Video 2']);

        $group->clearQueue();

        $this->assertEmpty($group->getPlaybackQueue());
    }

    public function testAddChatMessageAddsMessage(): void
    {
        $group = new GroupState('group_123', 'Test Group');

        $group->addChatMessage('member_1', 'Hello');

        $messages = $group->getChatMessages();
        $this->assertCount(1, $messages);
        $this->assertEquals('Hello', $messages[0]['message']);
    }

    public function testChatMessageLimitIsEnforced(): void
    {
        $group = new GroupState('group_123', 'Test Group');

        // Add 100 messages (over the limit)
        for ($i = 0; $i < 100; $i++) {
            $group->addChatMessage('member_1', "Message {$i}");
        }

        $messages = $group->getChatMessages(100);
        $this->assertCount(100, $messages);

        // Add one more - should not exceed 100
        $group->addChatMessage('member_1', 'Extra message');
        $messages = $group->getChatMessages(100);
        $this->assertCount(100, $messages);
    }

    /**
     * S446 — CONSCIOUS RETIREMENT of S291's dead-code guard
     * (testIsInSyncRemainsRemovedAsUnreachableDeadCode).
     *
     * That guard pinned isInSync()/isMemberInSync() absent until the day
     * someone re-introduces them "carrying a decided out-of-sync policy".
     * That day is S446: per-member position storage exists
     * (recordMemberPosition), the predicate is live again (isInSync /
     * isMemberInSync), and the owner-ruled policy is NUDGE-over-force-seek
     * (2026-09-12). The guard's precondition — "no policy, no storage" — is
     * gone, so the guard is replaced HERE by the behavioural tests below,
     * and its two AC directions are exercised end to end by
     * SyncPlayMemberSyncNudgeTest::testOutOfSyncReportYieldsExactlyOneBoundedNudge
     * and ::testInSyncReportYieldsNoNudge. Deleting the guard without the
     * replacement tests, or vice versa, is the drift this note forbids.
     */
    public function testMemberPositionIsStoredPerMemberInMilliseconds(): void
    {
        $group = new GroupState('group_123', 'Test Group');
        $group->addMember('member_1', ['name' => 'One']);
        $group->addMember('member_2', ['name' => 'Two']);

        $this->assertTrue($group->recordMemberPosition('member_1', 5000, 111));
        $this->assertTrue($group->recordMemberPosition('member_2', 7000, 222));

        $this->assertSame(['position' => 5000, 'at_ms' => 111], $group->getMemberPosition('member_1'));
        $this->assertSame(['position' => 7000, 'at_ms' => 222], $group->getMemberPosition('member_2'));

        $this->assertFalse(
            $group->recordMemberPosition('ghost', 1, 1),
            'a report from a non-member must be refused, never fabricate live state'
        );
        $this->assertNull($group->getMemberPosition('ghost'));

        $group->removeMember('member_1');
        $this->assertNull(
            $group->getMemberPosition('member_1'),
            'a departed member position must die with the member, not haunt a re-join'
        );
    }

    public function testRevivedIsInSyncPredicateUsesTheExistingPositionTolerance(): void
    {
        $group = new GroupState('group_123', 'Test Group');
        $group->setCurrentMedia('media_1', 60000);
        $group->updatePlayback(GroupState::STATE_PLAYING, 10000);

        // Window is the group's own tolerance (default POSITION_TOLERANCE=2000ms):
        // boundary inclusive, 1ms past it out.
        $this->assertTrue($group->isInSync(10000 + $group->getPositionTolerance()));
        $this->assertTrue($group->isInSync(10000 - $group->getPositionTolerance()));
        $this->assertFalse($group->isInSync(10000 + $group->getPositionTolerance() + 1));

        // S291's verbatim semantics: a not-playing group has nothing to drift against.
        $group->updatePlayback(GroupState::STATE_PAUSED, 10000);
        $this->assertTrue($group->isInSync(0));
    }

    public function testIsMemberInSyncJudgesTheStoredPosition(): void
    {
        $group = new GroupState('group_123', 'Test Group');
        $group->addMember('member_1', ['name' => 'One']);
        $group->setCurrentMedia('media_1', 60000);
        $group->updatePlayback(GroupState::STATE_PLAYING, 10000);

        // No evidence at all is never evidence of drift.
        $this->assertTrue($group->isMemberInSync('member_1', 50000));

        $this->assertTrue($group->recordMemberPosition('member_1', 16000, 50000));
        $this->assertFalse($group->isMemberInSync('member_1', 50000), '6s behind > 2s tolerance');

        // Past the staleness budget the report is no longer actionable (fail-in-sync).
        $this->assertTrue(
            $group->isMemberInSync('member_1', 50000 + GroupState::MEMBER_POSITION_STALENESS_MS + 1),
            'a stale report must never convict'
        );
    }

    public function testNudgeSlotClaimIsBoundedPerMember(): void
    {
        $group = new GroupState('group_123', 'Test Group');
        $group->addMember('member_1', ['name' => 'One']);
        $group->addMember('member_2', ['name' => 'Two']);

        $this->assertTrue($group->claimNudgeSlot('member_1', 100000));
        $this->assertFalse($group->claimNudgeSlot('member_1', 100999), 'inside the cooldown window');
        $this->assertTrue($group->claimNudgeSlot('member_1', 101000), 'boundary: exactly cooldown elapses');
        // Cooldown is per member, not global.
        $this->assertTrue($group->claimNudgeSlot('member_2', 101001));
    }

    public function testMemberPositionsAreLiveOnlyAndNeverSerialized(): void
    {
        $group = new GroupState('group_123', 'Test Group');
        $group->addMember('member_1', ['name' => 'One']);
        $group->setHost('member_1');
        $group->recordMemberPosition('member_1', 5000, 123456);

        // The bridge mirror and the public broadcast ride serialize()/getState();
        // positions must be invisible to both (S446 worker-local live state rule).
        $serialized = $group->serialize();
        $this->assertArrayNotHasKey('member_positions', $serialized);
        foreach ($serialized['members'] as $member) {
            $this->assertArrayNotHasKey('position', $member);
        }
        $this->assertArrayNotHasKey('member_positions', $group->getState());

        // A deserialize→serialize round trip (what a REST mirror does) cannot
        // fabricate or smuggle positions either.
        $roundTripped = GroupState::deserialize($serialized);
        $this->assertNull($roundTripped->getMemberPosition('member_1'));
    }

    public function testGetStateReturnsCompleteState(): void
    {
        $group = new GroupState('group_123', 'Test Group');
        $group->addMember('member_1', ['name' => 'User 1']);
        $group->setHost('member_1');
        $group->setCurrentMedia('media_1', 60000);
        $group->updatePlayback(GroupState::STATE_PLAYING, 5000);

        $state = $group->getState();

        $this->assertEquals('group_123', $state['group_id']);
        $this->assertEquals('Test Group', $state['group_name']);
        $this->assertEquals(1, $state['member_count']);
        $this->assertEquals('member_1', $state['host_id']);
        $this->assertEquals('media_1', $state['current_media_id']);
        $this->assertEquals(60000, $state['current_media_duration']);
        $this->assertEquals(5000, $state['playback_position']);
        $this->assertEquals('playing', $state['playback_state']);
    }

    public function testSerializeAndDeserializeRestoresState(): void
    {
        $group = new GroupState('group_123', 'Test Group', GroupState::hashPassword('secret'));
        $group->addMember('member_1', ['name' => 'User 1']);
        $group->setHost('member_1');
        $group->setCurrentMedia('media_1', 60000);
        $group->updatePlayback(GroupState::STATE_PLAYING, 5000);
        $group->addToQueue('media_2', ['name' => 'Video 2']);
        $group->addChatMessage('member_1', 'Hello');

        $serialized = $group->serialize();
        $restored = GroupState::deserialize($serialized);

        $this->assertEquals($group->getId(), $restored->getId());
        $this->assertEquals($group->getName(), $restored->getName());
        $this->assertTrue($restored->hasPassword());
        $this->assertEquals($group->getMemberCount(), $restored->getMemberCount());
        $this->assertEquals($group->getHostId(), $restored->getHostId());
        $this->assertEquals($group->getCurrentMediaId(), $restored->getCurrentMediaId());
        $this->assertEquals($group->getPlaybackState(), $restored->getPlaybackState());
        $this->assertEquals(count($group->getPlaybackQueue()), count($restored->getPlaybackQueue()));
    }

    public function testHashPasswordProducesConsistentHash(): void
    {
        $hash1 = GroupState::hashPassword('password');
        $hash2 = GroupState::hashPassword('password');

        $this->assertEquals($hash1, $hash2);
        $this->assertEquals(64, strlen($hash1)); // SHA256
    }

    public function testGetCreatedAtReturnsTimestamp(): void
    {
        $group = new GroupState('group_123', 'Test Group');

        $this->assertLessThanOrEqual(time(), $group->getCreatedAt());
        $this->assertGreaterThan(0, $group->getCreatedAt());
    }

    public function testGetLastActivityAtUpdatesOnActions(): void
    {
        $group = new GroupState('group_123', 'Test Group');

        // auth-042: the old pin was vacuous — usleep(1000) sits INSIDE the
        // whole-second time() resolution, and the assertion tolerated the
        // unchanged value, so it held even with the refresh removed.
        // Backdate explicitly, perform the action, demand strict progress.
        $backdated = time() - 60;
        $property = new \ReflectionProperty(GroupState::class, 'lastActivityAt');
        $property->setValue($group, $backdated);

        $group->addMember('member_1', ['name' => 'User 1']);

        $this->assertGreaterThan($backdated, $group->getLastActivityAt());
    }

    public function testGetPositionTolerance(): void
    {
        $group1 = new GroupState('group_123', 'Test Group');
        $group2 = new GroupState('group_123', 'Test Group', null, 5000);

        $this->assertEquals(GroupState::POSITION_TOLERANCE, $group1->getPositionTolerance());
        $this->assertEquals(5000, $group2->getPositionTolerance());
    }

    // =================================================================
    // LOW-2 — capped playback queue.
    // =================================================================

    public function testAddToQueueIsCappedAtMaxQueueSize(): void
    {
        $group = new GroupState('group_123', 'Queue Cap');

        for ($i = 1; $i <= GroupState::MAX_QUEUE_SIZE; $i++) {
            $this->assertTrue($group->addToQueue('m' . $i, []), "item {$i} must be accepted");
        }

        $this->assertFalse($group->addToQueue('overflow', []), 'the cap must refuse, not grow');
        $this->assertCount(GroupState::MAX_QUEUE_SIZE, $group->getPlaybackQueue());
        $this->assertSame('m1', $group->getPlaybackQueue()[0]['media_id'], 'refusal must not evict older items');
    }

    // =================================================================
    // HIGH-1 — canonical digest gate helpers.
    // =================================================================

    public function testIsCanonicalPasswordHashShapeLaw(): void
    {
        $this->assertTrue(GroupState::isCanonicalPasswordHash(hash('sha256', 'x')));
        $this->assertFalse(GroupState::isCanonicalPasswordHash(strtoupper(hash('sha256', 'x'))));
        $this->assertFalse(GroupState::isCanonicalPasswordHash('nope'));
        $this->assertFalse(GroupState::isCanonicalPasswordHash(substr(hash('sha256', 'x'), 0, 63)));
        $this->assertFalse(GroupState::isCanonicalPasswordHash(hash('sha256', 'x') . '0'));
        $this->assertFalse(GroupState::isCanonicalPasswordHash(str_repeat('g', 64)));
    }

    public function testVerifyPasswordHashComparesVerbatimAndFailsClosed(): void
    {
        $hash = hash('sha256', 'gate');
        $protected = new GroupState('g1', 'Protected', $hash);
        $open = new GroupState('g2', 'Open');

        $this->assertTrue($protected->verifyPasswordHash($hash));
        $this->assertFalse($protected->verifyPasswordHash(hash('sha256', 'other')));
        $this->assertFalse($protected->verifyPasswordHash($hash . $hash), 'non-canonical never matches');
        $this->assertTrue($open->verifyPasswordHash($hash), 'open groups accept any digest');

        // The two gate shapes agree: plaintext verify sees the same room.
        $this->assertTrue($protected->verifyPassword('gate'));
    }

    // =================================================================
    // MED-1(3) — deserialize invariants on externally-sourced blobs.
    // =================================================================

    public function testDeserializeRefusesMalformedPasswordHashShapes(): void
    {
        $base = [
            'id' => 'g1',
            'name' => 'Blob',
            'members' => ['u1' => ['name' => 'One', 'connection_id' => null, 'joined_at' => 1, 'is_active' => true]],
            'host_id' => 'u1',
        ];

        foreach (['garbage', strtoupper(hash('sha256', 'x')), 12345, ['h']] as $malformed) {
            try {
                GroupState::deserialize(array_merge($base, ['password_hash' => $malformed]));
                $this->fail('a malformed password_hash blob must be refused, never silently nulled');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testDeserializeAcceptsNullAndCanonicalPasswordHash(): void
    {
        $hash = hash('sha256', 'ok');
        $open = GroupState::deserialize(['id' => 'g1', 'name' => 'Blob', 'password_hash' => null]);
        $this->assertFalse($open->hasPassword());

        $protected = GroupState::deserialize(['id' => 'g2', 'name' => 'Blob', 'password_hash' => $hash]);
        $this->assertTrue($protected->hasPassword());
        $this->assertSame($hash, $protected->serialize()['password_hash']);
    }

    public function testDeserializeElectsOldestMemberWhenHostIsNotAMember(): void
    {
        $group = GroupState::deserialize([
            'id' => 'g1',
            'name' => 'Ghost Host',
            'members' => [
                'u2' => [
                    'name' => 'Two', 'connection_id' => null, 'joined_at' => 5,
                    'is_active' => true, 'is_host' => false,
                ],
                'u1' => [
                    'name' => 'One', 'connection_id' => null, 'joined_at' => 2,
                    'is_active' => true, 'is_host' => false,
                ],
            ],
            'host_id' => 'attacker-not-a-member',
        ]);

        $this->assertSame('u1', $group->getHostId(), 'a ghost host claim must collapse to the oldest-member election');
        $members = $group->getMembers();
        $this->assertTrue($members['u1']['is_host']);
        $this->assertFalse($members['u2']['is_host']);
    }

    public function testDeserializeNormalizesForgedIsHostFlagsAgainstResolvedHost(): void
    {
        $group = GroupState::deserialize([
            'id' => 'g1',
            'name' => 'Flag Forge',
            'members' => [
                'u1' => [
                    'name' => 'One', 'connection_id' => null, 'joined_at' => 1,
                    'is_active' => true, 'is_host' => false,
                ],
                'u2' => [
                    'name' => 'Two', 'connection_id' => null, 'joined_at' => 2,
                    'is_active' => true, 'is_host' => true,
                ],
            ],
            'host_id' => 'u1',
        ]);

        $members = $group->getMembers();
        $this->assertTrue($members['u1']['is_host'], 'the real host must carry the flag');
        $this->assertFalse($members['u2']['is_host'], 'a forged member-level is_host must be normalized away');
    }

    public function testDeserializeRepairsMissingHostForNonEmptyMembership(): void
    {
        $group = GroupState::deserialize([
            'id' => 'g1',
            'name' => 'Hostless',
            'members' => [
                'u1' => ['name' => 'One', 'connection_id' => null, 'joined_at' => 1, 'is_active' => true],
            ],
            'host_id' => null,
        ]);

        $this->assertSame('u1', $group->getHostId(), 'members without a host elect the oldest on install');
    }

    /**
     * SH-016 belt — addChatMessage itself caps the stored body at the
     * display budget, so no caller (present or future) can grow the rolling
     * buffer with megabyte strings that every later snapshot mutation
     * re-encodes. Stored bytes are exactly what the boundary would accept.
     */
    public function testAddChatMessageCapsTheStoredBodyAtTheBudget(): void
    {
        $group = new GroupState('g1', 'Belt Room');
        $group->addChatMessage('m1', str_repeat('x', GroupState::MAX_CHAT_MESSAGE_BYTES + 4096));

        $stored = $group->getChatMessages();
        $this->assertCount(1, $stored);
        $this->assertSame(GroupState::MAX_CHAT_MESSAGE_BYTES, strlen($stored[0]['message']));

        $short = 'within budget';
        $group->addChatMessage('m1', $short);
        $stored = $group->getChatMessages();
        $this->assertSame($short, $stored[1]['message'], 'in-budget text rides through untouched');
    }

    // =================================================================
    // S-auth-25 (auth-056) — deterministic host election on same-second ties.
    // joined_at rides whole-second time(); QR-scan families join inside one
    // second, so the old first-iterated-wins law made the host depend on
    // member insertion order. The cure is a total order: oldest wins, and on
    // equal joined_at the lexicographically smaller member id wins.
    // =================================================================

    /**
     * Force a member's joined_at past the whole-second addMember stamp so a
     * tie is guaranteed regardless of when the test crosses a second.
     */
    private function forceJoinedAt(GroupState $group, string $memberId, int $joinedAt): void
    {
        $property = new \ReflectionProperty(GroupState::class, 'members');
        $members = $property->getValue($group);
        $members[$memberId]['joined_at'] = $joinedAt;
        $property->setValue($group, $members);
    }

    public function testSameSecondJoinsElectTheLexicographicallySmallestId(): void
    {
        $group = new GroupState('group_123', 'Tie Test');
        $group->addMember('member_z', ['name' => 'Zoe']);
        $group->addMember('member_a', ['name' => 'Amy']);
        $group->addMember('member_h', ['name' => 'Host']);
        $group->setHost('member_h');

        $tied = time() - 100;
        $this->forceJoinedAt($group, 'member_z', $tied);
        $this->forceJoinedAt($group, 'member_a', $tied);

        // Old law red: first-iterated member_z won the tie.
        $this->assertSame('member_a', $group->electNewHost());
        $this->assertSame('member_a', $group->getState()['host_id']);
    }

    public function testSameSecondTieElectionIsStableAcrossRestoreOrder(): void
    {
        $group = new GroupState('group_123', 'Tie Test');
        $group->addMember('member_z', ['name' => 'Zoe']);
        $group->addMember('member_a', ['name' => 'Amy']);
        $group->addMember('member_h', ['name' => 'Host']);
        $group->setHost('member_h');

        $tied = time() - 100;
        foreach (['member_z', 'member_a', 'member_h'] as $memberId) {
            $this->forceJoinedAt($group, $memberId, $tied);
        }

        $blob = $group->serialize();

        $restored = GroupState::deserialize($blob);
        $this->assertSame('member_a', $restored->electNewHost());

        // Swap the members dict order — the same total order must win.
        $swapped = $blob;
        $members = $swapped['members'];
        $swapped['members'] = [
            'member_a' => $members['member_a'],
            'member_z' => $members['member_z'],
            'member_h' => $members['member_h'],
        ];
        $restoredSwap = GroupState::deserialize($swapped);
        $this->assertSame('member_a', $restoredSwap->electNewHost());
    }
}
