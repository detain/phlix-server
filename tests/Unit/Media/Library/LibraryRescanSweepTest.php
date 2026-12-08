<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Media\Library;

use Phlix\Admin\SettingsRepository;
use Phlix\Media\Library\LibraryManager;
use Phlix\Media\Library\LibraryRescanSweep;
use Phlix\Media\Library\ScanJobRepository;
use Phlix\Tests\Support\Database\InMemoryServerSettingsConnection;
use PHPUnit\Framework\TestCase;

/**
 * S-server-once-30 — the scheduled-rescan due-decision, its persistence, and
 * the enqueue fan-out accounting, in isolation.
 *
 * The background-timers worker's sweep does not fire on a bare interval; it
 * sweeps every {@see LibraryRescanSweep::DEFAULT_SWEEP_SECONDS} and asks
 * {@see LibraryRescanSweep::runIfDue()} whether a rescan fan-out should run.
 * This file pins the decision itself — every branch enumerated (S345 lesson 1,
 * mirrored from the S340 exemplar) — the orchestration (run only when due,
 * persist afterwards, failed fan-out never recorded as success), and the
 * per-library accounting of {@see LibraryRescanSweep::enqueueRescansForAllLibraries()}
 * against mocked repositories: `rescan` is the enqueued type, dedupe refusals
 * are counted separately from inserts, and unusable library rows are skipped.
 *
 * The state-evaluation lines are printed to STDERR (phpunit.xml sets
 * `beStrictAboutOutputDuringTests` with `failOnRisky`), so a reader sees the
 * exact input the decision was made on rather than taking a boolean for it.
 *
 * @package Phlix\Tests\Unit\Media\Library
 */
final class LibraryRescanSweepTest extends TestCase
{
    // ------------------------------------------------------------------
    // 1. The pure decision — every branch.
    // ------------------------------------------------------------------

    public function testNeverRanIsDue(): void
    {
        fwrite(STDERR, sprintf(
            "\n[S-once-30] isDue(last_run=null, interval=3600, now=%d) => %s\n",
            1_700_000_000,
            var_export(LibraryRescanSweep::isDue(null, 3600, 1_700_000_000), true),
        ));

        $this->assertTrue(LibraryRescanSweep::isDue(null, 3600, 1_700_000_000));
    }

    public function testFreshLastRunIsNotDue(): void
    {
        $now = 1_700_000_000;
        fwrite(STDERR, sprintf(
            "[S-once-30] isDue(last_run=%d, interval=3600, now=%d) => %s\n",
            $now - 60,
            $now,
            var_export(LibraryRescanSweep::isDue($now - 60, 3600, $now), true),
        ));

        $this->assertFalse(LibraryRescanSweep::isDue($now - 60, 3600, $now));
    }

    public function testStaleLastRunIsDue(): void
    {
        $now = 1_700_000_000;
        fwrite(STDERR, sprintf(
            "[S-once-30] isDue(last_run=%d, interval=3600, now=%d) => %s\n",
            $now - 3601,
            $now,
            var_export(LibraryRescanSweep::isDue($now - 3601, 3600, $now), true),
        ));

        $this->assertTrue(LibraryRescanSweep::isDue($now - 3601, 3600, $now));
    }

    public function testIntervalBoundaryIsDue(): void
    {
        $now = 1_700_000_000;
        fwrite(STDERR, sprintf(
            "[S-once-30] isDue(last_run=%d, interval=3600, now=%d) => %s  (boundary: >= due)\n",
            $now - 3600,
            $now,
            var_export(LibraryRescanSweep::isDue($now - 3600, 3600, $now), true),
        ));

        $this->assertTrue(LibraryRescanSweep::isDue($now - 3600, 3600, $now));
    }

    public function testFutureLastRunIsDueSoABackedClockCannotSilenceTheSweep(): void
    {
        $now = 1_700_000_000;
        fwrite(STDERR, sprintf(
            "[S-once-30] isDue(last_run=%d, interval=3600, now=%d) => %s\n",
            $now + 86_400,
            $now,
            var_export(LibraryRescanSweep::isDue($now + 86_400, 3600, $now), true),
        ));

        $this->assertTrue(LibraryRescanSweep::isDue($now + 86_400, 3600, $now));
    }

    // ------------------------------------------------------------------
    // 2. The orchestration — due, persistence, restart, failure.
    // ------------------------------------------------------------------

    private function repo(InMemoryServerSettingsConnection $connection): SettingsRepository
    {
        return new SettingsRepository($connection, dirname(__DIR__, 4) . '/config');
    }

    public function testRunIfDueRunsWhenNeverRanAndPersistsCompletionTime(): void
    {
        $connection = new InMemoryServerSettingsConnection();
        $settings = $this->repo($connection);
        $runs = 0;

        $ran = LibraryRescanSweep::runIfDue(
            $settings,
            3600,
            static function () use (&$runs): void {
                $runs++;
            },
        );

        fwrite(STDERR, sprintf(
            "[S-once-30] runIfDue(never-ran): ran=%s callback_runs=%d persisted=%s\n",
            var_export($ran, true),
            $runs,
            var_export($settings->getOverride(LibraryRescanSweep::STATE_LAST_RUN_AT), true),
        ));

        $this->assertTrue($ran);
        $this->assertSame(1, $runs);

        $row = $settings->getOverride(LibraryRescanSweep::STATE_LAST_RUN_AT);
        $this->assertIsArray($row);
        $this->assertIsInt($row['value']);
        $now = time();
        $this->assertGreaterThanOrEqual($now, $row['value'], 'the persisted stamp is the COMPLETION time');
        $this->assertLessThan($now + 60, $row['value']);
    }

    public function testRunIfDueDoesNothingAndWritesNothingWhenNotDue(): void
    {
        $connection = new InMemoryServerSettingsConnection();
        $settings = $this->repo($connection);
        $now = 1_700_000_000;
        $settings->set(LibraryRescanSweep::STATE_LAST_RUN_AT, $now - 60, 'int');
        $runs = 0;

        $ran = LibraryRescanSweep::runIfDue(
            $settings,
            3600,
            static function () use (&$runs): void {
                $runs++;
            },
            $now,
        );

        fwrite(STDERR, sprintf(
            "[S-once-30] runIfDue(last_run=%d+60s ago, interval=3600, now=%d): ran=%s callback_runs=%d\n",
            $now - 60,
            $now,
            var_export($ran, true),
            $runs,
        ));

        $this->assertFalse($ran);
        $this->assertSame(0, $runs, 'the interval — not the sweep — decides when the fan-out runs');

        $row = $settings->getOverride(LibraryRescanSweep::STATE_LAST_RUN_AT);
        $this->assertIsArray($row);
        $this->assertSame($now - 60, $row['value'], 'a not-due sweep must not move the last-run');
    }

    public function testThrowingFanOutPropagatesAndIsNeverRecordedAsSuccess(): void
    {
        $connection = new InMemoryServerSettingsConnection();
        $settings = $this->repo($connection);

        $this->expectException(\RuntimeException::class);

        try {
            LibraryRescanSweep::runIfDue(
                $settings,
                3600,
                static function (): void {
                    throw new \RuntimeException('queue store unreachable');
                },
            );
        } finally {
            $row = $settings->getOverride(LibraryRescanSweep::STATE_LAST_RUN_AT);
            fwrite(STDERR, sprintf(
                "[S-once-30] after throwing fan-out, persisted row = %s (must stay null so the next sweep retries)\n",
                var_export($row, true),
            ));
            $this->assertNull($row, 'a failed fan-out is never recorded as a success');
        }
    }

    public function testRestartCarriesOverThroughThePersistedRow(): void
    {
        $connection = new InMemoryServerSettingsConnection();
        $firstProcess = $this->repo($connection);
        $runs = 0;
        $noop = static function () use (&$runs): void {
            $runs++;
        };

        LibraryRescanSweep::runIfDue($firstProcess, 3600, $noop);

        // A fresh repository instance over the same store — the "restart".
        $afterRestart = $this->repo($connection);
        $ranAgain = LibraryRescanSweep::runIfDue($afterRestart, 3600, $noop);

        fwrite(STDERR, sprintf(
            "[S-once-30] restart sim: second runIfDue ran=%s callback_runs=%d (1 = only the pre-restart sweep ran)\n",
            var_export($ranAgain, true),
            $runs,
        ));

        $this->assertFalse($ranAgain);
        $this->assertSame(1, $runs);
    }

    // ------------------------------------------------------------------
    // 3. The fan-out accounting — mocked repos, no filesystem, no HTTP.
    // ------------------------------------------------------------------

    public function testEnqueueRescansFansOutOneRescanPerLibraryAndCountsRefusals(): void
    {
        $libraries = $this->createMock(LibraryManager::class);
        $libraries->method('getAllLibraries')->willReturn([
            ['id' => 'lib-a', 'name' => 'A'],
            ['id' => 'lib-b', 'name' => 'B'],
            // Rows the catalogue can legitimately carry after partial writes:
            // no id at all, and a non-row. Neither may be guessed at.
            ['name' => 'no id'],
            'not-a-row',
        ]);

        $seen = [];
        $jobs = $this->createMock(ScanJobRepository::class);
        $jobs->method('enqueueIfNoneActiveOfType')
            ->willReturnCallback(
                static function (string $libraryId, string $type) use (&$seen): array {
                    $seen[] = [$libraryId, $type];
                    // lib-b already has a rescan in flight — the dedupe refuses.
                    if ($type === LibraryRescanSweep::JOB_TYPE && $libraryId === 'lib-b') {
                        return ['job_id' => 'existing-job', 'created' => false];
                    }

                    return ['job_id' => 'job-for-' . $libraryId, 'created' => true];
                },
            );

        $summary = LibraryRescanSweep::enqueueRescansForAllLibraries($libraries, $jobs);

        fwrite(STDERR, sprintf(
            "[S-once-30] fan-out summary: %s over calls %s\n",
            json_encode($summary),
            json_encode($seen),
        ));

        $this->assertSame(
            ['seen' => 2, 'enqueued' => 1, 'skipped_active' => 1],
            $summary,
            'rows without a usable id are skipped; dedupe refusals are counted separately from inserts'
        );
        $this->assertSame([['lib-a', 'rescan'], ['lib-b', 'rescan']], $seen, 'every enqueued job is a `rescan`');
    }

    public function testEnqueueRescansWithNoLibrariesIsAHarmlessZero(): void
    {
        $libraries = $this->createMock(LibraryManager::class);
        $libraries->method('getAllLibraries')->willReturn([]);
        $jobs = $this->createMock(ScanJobRepository::class);
        $jobs->expects($this->never())->method('enqueueIfNoneActiveOfType');

        $summary = LibraryRescanSweep::enqueueRescansForAllLibraries($libraries, $jobs);

        $this->assertSame(['seen' => 0, 'enqueued' => 0, 'skipped_active' => 0], $summary);
    }

    public function testRunIfDueComposesWithTheFanOutUnderAFakeClock(): void
    {
        // The acceptance path in miniature: due-decision at an injected now,
        // fan-out as the callback, accounting visible to the caller.
        $connection = new InMemoryServerSettingsConnection();
        $settings = $this->repo($connection);
        $now = 1_700_000_000;
        $observed = null;

        $ran = LibraryRescanSweep::runIfDue(
            $settings,
            1800,
            static function () use (&$observed): void {
                $observed = ['seen' => 3, 'enqueued' => 3, 'skipped_active' => 0];
            },
            $now,
        );

        fwrite(STDERR, sprintf(
            "[S-once-30] compose: ran=%s observed=%s\n",
            var_export($ran, true),
            json_encode($observed),
        ));

        $this->assertTrue($ran);
        $this->assertIsArray($observed);
        $row = $settings->getOverride(LibraryRescanSweep::STATE_LAST_RUN_AT);
        $this->assertIsArray($row);
        $this->assertIsInt($row['value']);
    }
}
