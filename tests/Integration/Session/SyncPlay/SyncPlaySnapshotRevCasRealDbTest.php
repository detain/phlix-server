<?php

/**
 * Phlix media server component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Integration\Session\SyncPlay;

use Phlix\Session\SyncPlay\GroupState;
use Phlix\Session\SyncPlay\SyncPlaySnapshotService;
use Phlix\Tests\Support\Database\RequiresRealDatabase;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Workerman\MySQL\Connection;

/**
 * auth-007 — the monotonic `rev` + CAS arms of SyncPlaySnapshotService against
 * the REAL syncplay_snapshots table (migration 130).
 *
 * The unit venue (SyncPlayBridgeApplyTest, auth-007 section) proves the
 * statement shapes against a scripted connection; this file is the plan's
 * named acceptance leg: a stale view's publish LOSES the CAS and cannot
 * revert group state — checked where it matters, in the stored row itself
 * (rev column + serialized payload + lightweight columns).
 *
 * Red-first at the parent commit: publishGroup was a blind upsert — the stale
 * publish neither throws nor preserves the newer row (rev never advances,
 * playback reverts), reddening testStalePublishLosesTheCasAndCannotRevertState.
 *
 * Two service INSTANCES model two REST worker processes (the shared-store
 * pattern of SyncPlayIdentitySharedStoreIntegrationTest): process-local
 * provenance maps are exactly the race this CAS closes across processes.
 *
 * Store shared: every assertion is scoped to the ids this lane creates, and
 * tearDown purges them — same contract as the sibling real-DB suites. The
 * rev-column probe skips honestly (rather than erroring) on a schema where
 * migration 130 has not been applied yet.
 */
final class SyncPlaySnapshotRevCasRealDbTest extends TestCase
{
    use RequiresRealDatabase;

    /** Lane marker for auth-007; kept code-resident per lane contract. */
    private const LANE_TOKEN = 'AUTH007REVCASL4NEM8';

    private ?Connection $db = null;

    /** @var list<string> created group ids to purge from the shared snapshot table */
    private array $createdGroupIds = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        $this->db = $this->requireRealDatabase('skipping SyncPlay auth-007 real-DB CAS test. Runs in CI.');
        $this->assertNotNull($this->db);

        $schema = $this->db->query(
            "SELECT COUNT(*) AS c FROM information_schema.COLUMNS
              WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'syncplay_snapshots' AND COLUMN_NAME = 'rev'"
        );
        $row = is_array($schema) ? ($schema[0] ?? null) : null;
        $present = is_array($row) && is_numeric($row['c'] ?? null) && (int) $row['c'] > 0;
        if (!$present) {
            $this->markTestSkipped('syncplay_snapshots.rev is absent — migration 130 not applied on this venue.');
        }
    }

    #[\Override]
    protected function tearDown(): void
    {
        $db = $this->db;
        if ($db !== null) {
            foreach ($this->createdGroupIds as $groupId) {
                $db->query('DELETE FROM syncplay_snapshots WHERE group_id = ?', [$groupId]);
            }
        }
        $this->createdGroupIds = [];

        parent::tearDown();
    }

    /**
     * THE acceptance leg: read → newer write wins the CAS → the stale reader
     * publishes → RuntimeException, and the stored row keeps the NEWER state
     * untouched (rev, payload, and lightweight columns all unmoved). A fresh
     * re-read then lets the same writer win at the advanced rev.
     */
    public function testStalePublishLosesTheCasAndCannotRevertState(): void
    {
        $this->assertNotSame('', self::LANE_TOKEN);

        $id = $this->laneId('stale');
        $reader = new SyncPlaySnapshotService();
        $writer = new SyncPlaySnapshotService();

        // 1) REST create rail shape: publish with no provenance read → the
        //    always-win upsert inserts the row at rev 1.
        $reader->publishGroup($this->room($id, 'Rev Room', 100));
        $this->assertSame(1, $this->storedRev($id), 'a fresh durable row enters at rev 1');

        // 2) Both processes hydrate the same generation (rev 1).
        $this->assertNotNull($reader->loadSerialized($id));
        $this->assertNotNull($writer->loadSerialized($id));

        // 3) The writer mutates and publishes first: CAS base 1 → wins at 2.
        $writer->publishGroup($this->room($id, 'Rev Room', 200));
        $this->assertSame(2, $this->storedRev($id), 'a CAS win advances rev exactly once');

        // 4) The reader's stale view (base 1) publishes: ZERO rows match the
        //    `rev <` gate, the loss SURFACES, and nothing was written.
        try {
            $reader->publishGroup($this->room($id, 'Rev Room', 100));
            $this->fail(
                'a publish from a superseded view must throw — at the parent commit this blind-clobbered the row'
            );
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('auth-007', $e->getMessage());
            $this->assertStringContainsString($id, $e->getMessage());
        }

        $this->assertSame(2, $this->storedRev($id), 'the loser must not touch the rev');
        $stored = $this->storedRow($id);
        $this->assertSame(
            200,
            (int) $stored['playback_position'],
            'the lightweight column must keep the WINNER position'
        );
        $decoded = json_decode((string) $stored['serialized_state'], true);
        $this->assertIsArray($decoded);
        $this->assertSame(
            200,
            $decoded['playback_position'] ?? null,
            'the stored payload must NOT be reverted by the stale publish'
        );

        // 5) The lesson is recoverable the documented way: re-hydrate, mutate,
        //    publish — the same reader now wins against fresh truth.
        $this->assertNotNull($reader->loadSerialized($id));
        $reader->publishGroup($this->room($id, 'Rev Room', 300));
        $this->assertSame(3, $this->storedRev($id), 'the re-hydrated rail advances monotonically');
        $this->assertSame(300, (int) $this->storedRow($id)['playback_position']);
    }

    /**
     * The WS-authority shape: a process that never reads keeps the always-win
     * upsert, but its bumps stay monotonic (rev = rev + 1 on the duplicate
     * arm), so every durable write is counted and later CAS readers gate
     * against a rev that reflects ALL of them.
     */
    public function testAlwaysWinPublishesBumpRevMonotonically(): void
    {
        $id = $this->laneId('bump');

        $first = new SyncPlaySnapshotService();
        $first->publishGroup($this->room($id, 'Bump Room', 10));
        $this->assertSame(1, $this->storedRev($id));

        // A SECOND never-read instance (fresh WS-shaped service) clobbers by
        // design — it is the authority — and the rev still advances.
        $second = new SyncPlaySnapshotService();
        $second->publishGroup($this->room($id, 'Bump Room', 20));
        $this->assertSame(2, $this->storedRev($id), 'the duplicate arm must bump rev with every durable write');

        $third = new SyncPlaySnapshotService();
        $third->publishGroup($this->room($id, 'Bump Room', 30));
        $this->assertSame(3, $this->storedRev($id));
        $this->assertSame(
            30,
            (int) $this->storedRow($id)['playback_position'],
            'always-win semantics of the authority are preserved'
        );
    }

    /**
     * removeGroup() clears the provenance stamp: a re-created id starts a
     * fresh generation at rev 1 through the always-win arm, not a CAS against
     * a dead row's rev.
     */
    public function testRemoveClearsProvenanceAndRecreateStartsAtRevOne(): void
    {
        $id = $this->laneId('recreate');
        $service = new SyncPlaySnapshotService();

        $service->publishGroup($this->room($id, 'Gone Room', 1));
        $this->assertNotNull($service->loadSerialized($id)); // stamps rev 1
        $service->publishGroup($this->room($id, 'Gone Room', 2)); // CAS 1 → 2
        $this->assertSame(2, $this->storedRev($id));

        $service->removeGroup($id);
        $service->publishGroup($this->room($id, 'Gone Room', 1)); // re-create: stamp was dropped

        $this->assertSame(
            1,
            $this->storedRev($id),
            'a re-created row enters at rev 1 — the deleted generation stamp is gone'
        );
    }

    // -----------------------------------------------------------------
    // Venue plumbing
    // -----------------------------------------------------------------

    /**
     * A minimal live room with one member — playback_position is the visible
     * facet the stale-revert assertions ride on.
     */
    private function room(string $id, string $name, int $position): GroupState
    {
        return GroupState::deserialize([
            'id' => $id,
            'name' => $name,
            'members' => ['u1' => ['name' => 'One', 'connection_id' => null, 'joined_at' => 1, 'is_active' => true]],
            'host_id' => 'u1',
            'playback_position' => $position,
        ]);
    }

    /**
     * @return array<string, mixed> the full stored row (raw SQL, bypasses any
     *         service instance so the probe can never stamp a CAS base)
     */
    private function storedRow(string $id): array
    {
        $this->assertNotNull($this->db);
        /** @var array<array<string, mixed>> $rows */
        $rows = $this->db->query(
            'SELECT rev, playback_position, serialized_state FROM syncplay_snapshots WHERE group_id = ?',
            [$id]
        );
        $this->assertNotEmpty($rows, "row for $id must exist");

        return $rows[0];
    }

    private function storedRev(string $id): int
    {
        $rev = $this->storedRow($id)['rev'];
        $this->assertIsNumeric($rev);

        return (int) $rev;
    }

    private function laneId(string $tag): string
    {
        $id = 'sp_auth007_' . $tag . '_' . bin2hex(random_bytes(5));
        $this->createdGroupIds[] = $id;

        return $id;
    }
}
