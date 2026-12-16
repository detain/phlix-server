<?php

declare(strict_types=1);

namespace Phlix\Tests\Integration\Media\Library;

use Phlix\Admin\SettingsRepository;
use Phlix\Media\Library\LibraryManager;
use Phlix\Media\Library\LibraryRescanSweep;
use Phlix\Media\Library\ScanJobRepository;
use Phlix\Tests\Support\Database\RequiresRealDatabase;
use PHPUnit\Framework\TestCase;
use Workerman\MySQL\Connection;

/**
 * S-server-once-30 — the sweep's enqueue fires at the interval against a real
 * MySQL, asserted as ROW COUNTS in the existing `library_scan_jobs` queue.
 *
 * ## Why this needs a real database
 *
 * The dedupe behind "the queue cannot flood" is a single
 * `INSERT ... SELECT ... WHERE NOT EXISTS` evaluated by MySQL; a mock can only
 * echo back the SQL the test expected. The persistence half of the due-decision
 * (the `server_settings` row surviving a "restart") is equally only provable
 * through real rows. The clock is still FAKE where it matters — every
 * {@see LibraryRescanSweep::runIfDue()} call injects its `$now` — so the test
 * observes interval behaviour in milliseconds, not minutes.
 *
 * ## The controls
 *
 *  - a due fan-out leaves exactly ONE `rescan` row per library;
 *  - a non-due sweep (last-run fresh) adds nothing and moves nothing;
 *  - a STALE last-run while a job is still active re-runs the fan-out but the
 *    dedupe refuses — the row count stays 1 per library (no flood, ever);
 *  - after completion, the next stale sweep enqueues again (the sweep does not
 *    become permanently dead after one use);
 *  - a reconstructed SettingsRepository over the same database still sees the
 *    persisted last-run (the restart-carry-over path TraktSyncBoot proved,
 *    proved here for this class' own state key).
 */
final class LibraryRescanSweepRealDbTest extends TestCase
{
    use RequiresRealDatabase;

    private Connection $db;

    /** @var list<string> Library ids seeded by THIS run, cleaned in tearDown. */
    private array $libraryIds = [];

    #[\Override]
    protected function setUp(): void
    {
        $this->db = $this->requireRealDatabase(
            'skipping S-server-once-30 rescan-sweep real-DB test. Runs in CI.'
        );

        try {
            $this->db->query('SELECT 1 FROM library_scan_jobs LIMIT 1');
        } catch (\Throwable) {
            $this->markTestSkipped('migration 027 (library_scan_jobs) not applied on this box');
        }

        // Own state key only — never a foreign row.
        $this->db->query(
            'DELETE FROM server_settings WHERE setting_key = ?',
            [LibraryRescanSweep::STATE_LAST_RUN_AT],
        );
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->db->query(
            'DELETE FROM server_settings WHERE setting_key = ?',
            [LibraryRescanSweep::STATE_LAST_RUN_AT],
        );
        foreach ($this->libraryIds as $libraryId) {
            // ON DELETE CASCADE takes this run's job rows with it.
            $this->db->query('DELETE FROM libraries WHERE id = ?', [$libraryId]);
        }
        $this->libraryIds = [];
    }

    private function makeLibrary(string $suffix): string
    {
        $id = substr(sprintf('exec30-%s-%s', substr(md5(uniqid('', true)), 0, 12), $suffix), 0, 36);
        $this->db->query(
            'INSERT INTO libraries (id, name, type, paths) VALUES (?, ?, ?, ?)',
            [$id, 'S-once-30 fixture ' . $suffix, 'movie', json_encode(['/tmp/exec30-nonexistent'])],
        );
        $this->libraryIds[] = $id;

        return $id;
    }

    /** @return list<string> */
    private function activeRescanIds(string $libraryId): array
    {
        $rows = $this->db->query(
            "SELECT id FROM library_scan_jobs WHERE library_id = ? AND type = 'rescan'"
            . " AND status IN ('queued', 'running')",
            [$libraryId],
        );
        $ids = [];
        foreach (is_array($rows) ? $rows : [] as $row) {
            if (is_array($row) && is_string($row['id'] ?? null)) {
                $ids[] = $row['id'];
            }
        }

        return $ids;
    }

    private function countRescans(string $libraryId): int
    {
        $rows = $this->db->query(
            "SELECT COUNT(*) AS n FROM library_scan_jobs WHERE library_id = ? AND type = 'rescan'",
            [$libraryId],
        );
        if (!is_array($rows) || !isset($rows[0]) || !is_array($rows[0])) {
            return -1;
        }
        $n = $rows[0]['n'] ?? null;

        return is_numeric($n) ? (int) $n : -1;
    }

    /**
     * The production fan-out shape: the REAL repository queue, a catalogue stub
     * whose getAllLibraries() returns the seeded rows (the walk itself belongs
     * to the count=1 library-scan worker — this test never runs it).
     *
     * @param list<string> $libraryIds
     *
     * @return callable(): array{seen: int, enqueued: int, skipped_active: int}
     */
    private function productionFanOut(array $libraryIds, ScanJobRepository $jobs): callable
    {
        $libraries = $this->createMock(LibraryManager::class);
        $libraries->method('getAllLibraries')->willReturnCallback(
            static fn (): array => array_map(
                static fn (string $id): array => ['id' => $id, 'name' => 'exec30 ' . $id],
                $libraryIds,
            ),
        );

        return static fn (): array
            => LibraryRescanSweep::enqueueRescansForAllLibraries($libraries, $jobs);
    }

    public function testDueSweepEnqueuesExactlyOneRescanRowPerLibrary(): void
    {
        $libraryA = $this->makeLibrary('a');
        $libraryB = $this->makeLibrary('b');
        $settings = new SettingsRepository($this->db);
        $jobs = new ScanJobRepository($this->db);

        $summary = null;
        $ran = LibraryRescanSweep::runIfDue(
            $settings,
            3600,
            function () use ($libraryA, $libraryB, $jobs, &$summary): void {
                $summary = $this->productionFanOut([$libraryA, $libraryB], $jobs)();
            },
            time() + 10_000_000,
        );

        $this->assertTrue($ran);
        $this->assertSame(['seen' => 2, 'enqueued' => 2, 'skipped_active' => 0], $summary);
        $this->assertSame(1, $this->countRescans($libraryA));
        $this->assertSame(1, $this->countRescans($libraryB));

        // And the rows are genuinely QUEUED for the worker, stamped via the
        // sweep path — read back through the repository, not just counted.
        $active = $this->activeRescanIds($libraryA);
        $this->assertCount(1, $active);
        $row = $jobs->findById($active[0]);
        $this->assertIsArray($row);
        $this->assertSame('rescan', $row['type'] ?? null);
        $this->assertSame('queued', $row['status'] ?? null);
    }

    public function testImmediateSecondSweepAddsNothingBecauseTheIntervalDecides(): void
    {
        $libraryId = $this->makeLibrary('interval');
        $settings = new SettingsRepository($this->db);
        $jobs = new ScanJobRepository($this->db);
        $fanOut = $this->productionFanOut([$libraryId], $jobs);

        $first = LibraryRescanSweep::runIfDue($settings, 3600, $fanOut);
        $this->assertTrue($first);

        // No fake now: real time(), one second after the persisted completion —
        // the sweep cadence must NOT out-decide the interval.
        $second = LibraryRescanSweep::runIfDue($settings, 3600, $fanOut);

        $this->assertFalse($second, 'a sweep before the interval elapsed must not fan out');
        $this->assertSame(1, $this->countRescans($libraryId));
    }

    public function testStaleSweepWithAnActiveJobRefusesRefillTheQueue(): void
    {
        $libraryId = $this->makeLibrary('flood');
        $settings = new SettingsRepository($this->db);
        $jobs = new ScanJobRepository($this->db);
        $fanOut = $this->productionFanOut([$libraryId], $jobs);

        $this->assertTrue(LibraryRescanSweep::runIfDue($settings, 3600, $fanOut));

        // Backdate the persisted last-run so the next sweep is genuinely due —
        // the FIRST job is still queued, and the dedupe is what keeps the queue
        // from accumulating a rescan per interval while the worker lags.
        $settings->set(LibraryRescanSweep::STATE_LAST_RUN_AT, time() - 7200, 'int');
        $summary = null;
        $ran = LibraryRescanSweep::runIfDue(
            $settings,
            3600,
            function () use ($libraryId, $jobs, &$summary): void {
                $summary = $this->productionFanOut([$libraryId], $jobs)();
            },
        );

        $this->assertTrue($ran, 'the sweep ran its fan-out — it was due');
        $this->assertSame(['seen' => 1, 'enqueued' => 0, 'skipped_active' => 1], $summary);
        $this->assertSame(1, $this->countRescans($libraryId), 'the queue cannot flood behind an active job');
    }

    public function testCompletedRescanAllowsTheNextIntervalToEnqueueAgain(): void
    {
        $libraryId = $this->makeLibrary('rerun');
        $settings = new SettingsRepository($this->db);
        $jobs = new ScanJobRepository($this->db);
        $fanOut = $this->productionFanOut([$libraryId], $jobs);

        $this->assertTrue(LibraryRescanSweep::runIfDue($settings, 3600, $fanOut));
        foreach ($this->activeRescanIds($libraryId) as $jobId) {
            $jobs->markCompleted($jobId);
        }

        $settings->set(LibraryRescanSweep::STATE_LAST_RUN_AT, time() - 7200, 'int');
        $ran = LibraryRescanSweep::runIfDue($settings, 3600, $fanOut);

        $this->assertTrue($ran, 'the sweep must not become permanently dead after one use');
        $this->assertSame(2, $this->countRescans($libraryId));
    }

    public function testReconstructedRepositoriesCarryThePersistedLastRunAcrossRestarts(): void
    {
        $libraryId = $this->makeLibrary('restart');

        // "Process one": fresh objects, sweep runs once.
        $before = new SettingsRepository($this->db);
        $jobsBefore = new ScanJobRepository($this->db);
        $this->assertTrue(LibraryRescanSweep::runIfDue(
            $before,
            3600,
            $this->productionFanOut([$libraryId], $jobsBefore),
        ));

        // "Process two": brand-new objects over the same store (the restart);
        // the persisted row must silence a non-due sweep exactly as before.
        $after = new SettingsRepository($this->db);
        $jobsAfter = new ScanJobRepository($this->db);
        $ranAgain = LibraryRescanSweep::runIfDue(
            $after,
            3600,
            $this->productionFanOut([$libraryId], $jobsAfter),
        );

        $this->assertFalse($ranAgain);
        $this->assertSame(1, $this->countRescans($libraryId));

        // The state row is really a server_settings row (not process memory).
        $rows = $this->db->query(
            'SELECT setting_value FROM server_settings WHERE setting_key = ?',
            [LibraryRescanSweep::STATE_LAST_RUN_AT],
        );
        $this->assertIsArray($rows);
        if (count($rows) !== 1) {
            $this->fail('the persisted last-run row must survive the reconstructed repositories (restart law)');
        }
        $this->assertMatchesRegularExpression('/^[0-9]+$/', (string) $rows[0]['setting_value']);
    }

    public function testThrowingFanOutLeavesTheStaleLastRunSoTheNextSweepRetries(): void
    {
        $settings = new SettingsRepository($this->db);

        try {
            LibraryRescanSweep::runIfDue(
                $settings,
                3600,
                static function (): void {
                    throw new \RuntimeException('exec30 injected fan-out failure');
                },
            );
            $this->fail('the injected failure must propagate out of runIfDue');
        } catch (\RuntimeException $e) {
            $this->assertSame('exec30 injected fan-out failure', $e->getMessage());
        }

        $row = $settings->getOverride(LibraryRescanSweep::STATE_LAST_RUN_AT);
        $this->assertNull($row, 'a failed fan-out is never recorded as a success');

        // ...and the very next sweep is due again (retry, not a lost interval).
        $ran = LibraryRescanSweep::runIfDue($settings, 3600, static function (): void {
        });
        $this->assertTrue($ran);
    }
}
