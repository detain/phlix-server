<?php

/**
 * Phlix media server component: Tests.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Integration\Admin\Maintenance;

use Phlix\Admin\Maintenance\MaintenanceJobRepository;
use Phlix\Admin\Maintenance\MaintenanceTask;
use Phlix\Tests\Support\Database\UsesScratchDatabase;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * Real-MySQL single-claimer proofs for {@see MaintenanceJobRepository::claimNext()}
 * (platform-030).
 *
 * The unit file simulates the claim — it can show the guard clause returns null
 * on 0 affected rows, but never that a SECOND worker against a LIVE InnoDB row
 * is refused. This file pins exactly that on real MySQL with the production
 * migration 098 DDL (B2 venue shape): two connections racing one queued job
 * yield one winner and zero double-drain, a second claim WHILE the first
 * claim statement's transaction is still open blocks on the row lock instead
 * of double-claiming, and a third arm stages a stale REPEATABLE-READ snapshot
 * so the refusal must come from the guarded UPDATE's own re-check (and its
 * affected-rows verdict), not from the candidate SELECT — the shape that
 * makes the guard itself convictable rather than decorative.
 *
 * Assertions are behavioral (returned rows, affected-row outcomes, stored
 * status/counters), not SQL-text — the S-platform-03 claim reshuffle, when it
 * lands, inherits these as its regression net. Only NOT NULL-ness of the
 * MySQL-side started_at/completed_at timestamps is asserted; no test compares
 * PHP time against MySQL NOW(), so the estate's 00:00-04:00Z date-skew flake
 * class stays out of reach.
 *
 * The lock-wait sync primitive (1-second innodb_lock_wait_timeout on the
 * racer, error 1205 proves the block) is the same no-sleeps idiom as
 * AdminSettingsAuthLockB2Test.
 */
final class MaintenanceJobClaimRaceRealDbTest extends TestCase
{
    use UsesScratchDatabase;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();

        // S126 gate + scratch create/quintet/naming live in UsesScratchDatabase
        // (H-08): skip on genuine absence, LOUD on reachable-but-unusable.
        $this->openScratchDatabase(
            'skipping the real-MySQL maintenance single-claimer proof. Runs in CI.',
            'mjcl',
        );

        $ddl = file_get_contents(dirname(__DIR__, 4) . '/migrations/098_maintenance_jobs.sql');
        $this->assertIsString($ddl, 'migration 098 must be present to build the scratch queue');
        $this->db->query($ddl);
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->cleanupScratchDatabase();

        parent::tearDown();
    }

    public function test_one_queued_job_claims_once_and_second_connections_get_null(): void
    {
        $jobId = $this->enqueueOne();

        $winner = (new MaintenanceJobRepository($this->newScratchConnection()))->claimNext();
        $this->assertIsArray($winner);
        $this->assertSame($jobId, $winner['id']);
        $this->assertSame('running', $winner['status']);

        // Every later claimer, on fresh sessions or the seed session: nothing
        // queued remains, so the drain finds no work — zero double-drain.
        $this->assertNull((new MaintenanceJobRepository($this->newScratchConnection()))->claimNext());
        $this->assertNull((new MaintenanceJobRepository($this->db))->claimNext());

        $this->assertSame(0, $this->countWhere("status = 'queued'"));
        $this->assertSame(1, $this->countWhere('status = \'running\''), 'the job is running exactly once');
    }

    public function test_second_claimer_blocks_while_the_first_claim_is_uncommitted_then_is_refused(): void
    {
        $jobId = $this->enqueueOne();

        // Writer A: the claim UPDATE inside an open transaction — row locked,
        // status change not yet visible to anyone.
        $connA = $this->newScratchConnection();
        $connA->query('BEGIN');
        $affected = $connA->query(
            "UPDATE maintenance_jobs SET status = 'running', started_at = NOW()"
            . ' WHERE id = ? AND status = \'queued\'',
            [$jobId],
        );
        $this->assertSame(1, $affected, 'the holder must be the single affected claimer');

        // Writer B (separate connection): its guarded claim UPDATE targets the
        // same row and MUST block — proved by the 1-second lock-wait timeout.
        // What this arm pins is row-lock serialization on the queued-predicate
        // write path, plus — via the M-M2 vacuity probe — the full naive
        // check-then-act shape: with the candidate SELECT's status filter ALSO
        // removed, a second claimer slips past and double-claims the moment A
        // commits. An UPDATE-guard-only weakening (M-M1) is NOT convicted by
        // this arm (B's fresh-snapshot re-read is what refuses it here); that
        // shape falls to the stale-snapshot arm below.
        $connB = $this->newScratchConnection();
        $connB->query('SET SESSION innodb_lock_wait_timeout = 1');
        $repoB = new MaintenanceJobRepository($connB);

        $blocked = false;
        try {
            $repoB->claimNext();
        } catch (Throwable $e) {
            $blocked = true;
            $this->assertStringContainsString('Lock wait timeout exceeded', $e->getMessage());
        }

        $connA->query('COMMIT');
        $this->assertTrue($blocked, 'a second claimer must serialize on the row lock, never slip through');

        // After A commits, B's claim re-runs against the committed view: the
        // queued predicate no longer matches, so B gets null and the row stays
        // a single running job with started_at set by the winner.
        $connC = $this->newScratchConnection();
        $this->assertNull((new MaintenanceJobRepository($connC))->claimNext());
        $this->assertSame(1, $this->countWhere('status = \'running\''));

        $row = $this->storedRow($jobId);
        $this->assertNotNull($row['started_at'], 'the winner stamped started_at');
        $this->assertSame('running', $row['status']);

        // Completion rides the same discipline: the winner's markCompleted
        // lands; a stale claimer's markCompleted is a no-op on the running
        // predicate, so the result payload can never be double-written.
        (new MaintenanceJobRepository($connA))->markCompleted($jobId, ['by' => 'winner']);
        (new MaintenanceJobRepository($connB))->markCompleted($jobId, ['by' => 'loser']);

        $final = $this->storedRow($jobId);
        $this->assertSame('completed', $final['status']);
        $this->assertSame('{"by":"winner"}', $final['result_json']);
        $this->assertNotNull($final['completed_at']);
    }

    public function test_claimer_holding_a_stale_read_snapshot_is_refused_by_the_update_guard(): void
    {
        $jobId = $this->enqueueOne();

        // Writer B pins a stale REPEATABLE-READ snapshot: BEGIN, then one read
        // of the candidate list BEFORE anyone claims. This is the view a
        // resident drainer holds when a sibling worker claims the job between
        // its SELECT and its UPDATE — the candidate filter cannot save it, the
        // snapshot still says 'queued'.
        $connB = $this->newScratchConnection();
        $connB->query('BEGIN');
        $staged = $connB->query(
            "SELECT id FROM maintenance_jobs WHERE status = 'queued' ORDER BY queued_at ASC LIMIT 1",
        );
        $this->assertIsArray($staged);
        $this->assertCount(1, $staged, 'the staged snapshot must see the job as queued');
        $this->assertIsArray($staged[0]);
        $this->assertSame($jobId, $staged[0]['id']);

        // Winner A: a full claimNext on a separate (autocommit) session,
        // committed and visible to every current read from here on.
        $winner = (new MaintenanceJobRepository($this->newScratchConnection()))->claimNext();
        $this->assertIsArray($winner);
        $winnerStamp = $winner['started_at'];
        $this->assertIsString($winnerStamp, 'the winner must have stamped started_at');

        // Cross the MySQL NOW() second boundary (NOW() is second-granular and
        // the span here is >= 1.1s, so any rewrite after this point yields a
        // different started_at — meaning even a same-value status rewrite
        // CHANGES rows and reports affected=1). SQL-side values only; no PHP
        // clock is compared against NOW(), keeping this arm structurally
        // outside the 00:00-04:00Z date-skew flake class.
        usleep(1_100_000);

        // B claims inside its open stale snapshot. Its candidate SELECT replays
        // the 'queued' view (no short-circuit), so the refusal can only come
        // from the guarded UPDATE itself: a locking read sees the LATEST
        // committed row, the status = 'queued' predicate fails, affected = 0,
        // and the affected-rows verdict turns the lost race into null. Strip
        // either half and this pin reddens: M-M1 (guard weakened to WHERE id =
        // ?) rewrites started_at, reports affected = 1, and hands B the job;
        // M-M1' (verdict short-circuited) skips the null return and findById
        // serves B its stale row.
        $repoB = new MaintenanceJobRepository($connB);
        $this->assertNull(
            $repoB->claimNext(),
            'the UPDATE guard, not the snapshot, must refuse the stale-snapshot claimer',
        );

        // The refused claim must have changed nothing: the winner's stamp and
        // status stand, and the row never re-enters the queue.
        $connB->query('ROLLBACK');
        $row = $this->storedRow($jobId);
        $this->assertSame('running', $row['status']);
        $this->assertSame($winnerStamp, $row['started_at'], 'the winner started_at stamp is untouched');
        $this->assertSame(0, $this->countWhere("status = 'queued'"));
    }

    public function test_drain_loop_over_repeated_claim_calls_yields_exactly_one_winner(): void
    {
        $jobId = $this->enqueueOne();

        // Six claim attempts across three sessions — the shape three resident
        // tick timers would produce against one queued job.
        $sessions = [$this->db, $this->newScratchConnection(), $this->newScratchConnection()];
        $winners = [];
        foreach ([0, 1] as $round) {
            foreach ($sessions as $connection) {
                $claimed = (new MaintenanceJobRepository($connection))->claimNext();
                if ($claimed !== null) {
                    $winners[] = $claimed['id'];
                }
            }
        }

        $this->assertCount(1, $winners, 'exactly one of six concurrent claimers wins');
        $this->assertSame($jobId, $winners[0]);
        $this->assertSame(
            1,
            $this->countWhere("status IN ('running', 'completed', 'failed')"),
            'the job entered the drain exactly once',
        );
    }

    private function enqueueOne(): string
    {
        $enqueued = (new MaintenanceJobRepository($this->db))
            ->enqueue(MaintenanceTask::STORAGE_SNAPSHOT, ['reason' => 'race-proof']);
        $this->assertTrue($enqueued['created']);
        $jobId = $enqueued['job']['id'];
        $this->assertIsString($jobId);

        return $jobId;
    }

    private function countWhere(string $predicate): int
    {
        $rows = $this->db->query(
            'SELECT COUNT(*) AS c FROM maintenance_jobs WHERE ' . $predicate,
        );
        $this->assertIsArray($rows);
        $this->assertIsArray($rows[0]);

        return (int) $rows[0]['c'];
    }

    /**
     * @return array<string, mixed>
     */
    private function storedRow(string $jobId): array
    {
        $rows = $this->db->query('SELECT * FROM maintenance_jobs WHERE id = ?', [$jobId]);
        $this->assertIsArray($rows);
        $this->assertCount(1, $rows);
        $this->assertIsArray($rows[0]);

        return $rows[0];
    }
}
