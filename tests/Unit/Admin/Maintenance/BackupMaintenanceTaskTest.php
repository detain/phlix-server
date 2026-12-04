<?php

/**
 * Platform-003 — the queued backup pair: reserved-vocabulary claiming, the
 * claimNext exclusion walk, and the BackupMaintenanceTask drain outcomes.
 *
 * The pair (`backup-create`/`backup-restore`) deliberately lives OUTSIDE
 * MaintenanceTask::ALL (coverage-gate and worker-trap reasoning is documented
 * on the drainer class); these tests are the enforcement half of that law.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Admin\Maintenance;

use Phlix\Admin\BackupManager;
use Phlix\Admin\Maintenance\BackupMaintenanceTask;
use Phlix\Admin\Maintenance\MaintenanceJobRepository;
use Phlix\Admin\Maintenance\MaintenanceTask;
use Phlix\Admin\RestoreResult;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Workerman\MySQL\Connection;

final class BackupMaintenanceTaskTest extends TestCase
{
    /** @var list<array{sql: string, params: array<int, mixed>}> */
    private array $queries = [];

    /**
     * @param callable(string, array<int, mixed>): mixed $answer
     *
     * Same intersection-type law as MaintenanceJobRepositoryTest: a native
     * return type can only name Connection, so callers must not `->expects()`
     * on the result — assertions ride the captured $this->queries instead.
     */
    private function connection(callable $answer): Connection
    {
        $db = $this->createMock(Connection::class);
        $db->method('query')->willReturnCallback(
            function (mixed $sql = null, mixed $params = null) use ($answer): mixed {
                $text = is_string($sql) ? $sql : '';
                $bound = is_array($params) ? $params : [];
                $this->queries[] = ['sql' => $text, 'params' => $bound];

                return $answer($text, $bound);
            }
        );

        return $db;
    }

    /**
     * A decoded job row as the repository hands it back after findById.
     *
     * @param array<string, mixed> $params
     *
     * @return array<string, mixed>
     */
    private function decodedRow(string $id, string $task, array $params, string $status = 'running'): array
    {
        return [
            'id' => $id,
            'task' => $task,
            'status' => $status,
            'params' => $params,
            'result' => null,
            'error' => null,
            'requested_by' => 'admin-1',
            'queued_at' => '2026-12-02 10:00:00',
            'started_at' => '2026-12-02 10:00:01',
            'completed_at' => null,
        ];
    }

    /**
     * Raw maintenance_jobs row shape the fake Connection hands the repository.
     *
     * @return array<string, mixed>
     */
    private function rawRow(string $id, string $task, string $status): array
    {
        return [
            'id' => $id,
            'task' => $task,
            'status' => $status,
            'params_json' => '{}',
            'result_json' => null,
            'error' => null,
            'requested_by' => 'admin-1',
            'queued_at' => '2026-12-02 10:00:00',
            'started_at' => null,
            'completed_at' => null,
        ];
    }

    // -----------------------------------------------------------------
    // claimNextBackup — the reserved-pair gate
    // -----------------------------------------------------------------

    public function test_claim_next_backup_selects_only_the_reserved_pair(): void
    {
        $db = $this->connection(function (string $sql): mixed {
            if (str_contains($sql, 'AND task IN (?, ?)')) {
                return [['id' => 'b7']];
            }
            if (str_starts_with($sql, 'UPDATE maintenance_jobs')) {
                return 1;
            }
            if (str_contains($sql, 'SELECT * FROM maintenance_jobs WHERE id = ?')) {
                return [$this->rawRow('b7', MaintenanceJobRepository::RESERVED_TASK_CREATE, 'running')];
            }

            return [];
        });

        $job = (new MaintenanceJobRepository($db))->claimNextBackup();

        self::assertIsArray($job);
        self::assertSame('b7', $job['id']);

        $select = $this->queries[0] ?? [];
        self::assertStringContainsString(
            "SELECT id FROM maintenance_jobs WHERE status = 'queued'",
            (string) ($select['sql'] ?? '')
        );
        self::assertSame(
            [MaintenanceJobRepository::RESERVED_TASK_CREATE, MaintenanceJobRepository::RESERVED_TASK_RESTORE],
            $select['params'] ?? null,
            'the pair is bound, never interpolated'
        );
        self::assertSame("WHERE id = ? AND status = 'queued'", $this->updateWhereClause());
    }

    public function test_claim_next_backup_returns_null_on_an_empty_queue(): void
    {
        $db = $this->connection(static fn (string $sql): mixed => []);

        self::assertNull((new MaintenanceJobRepository($db))->claimNextBackup());

        foreach ($this->queries as $q) {
            self::assertStringNotContainsString('UPDATE maintenance_jobs', $q['sql']);
        }
    }

    public function test_claim_next_backup_honours_the_lost_race(): void
    {
        $db = $this->connection(static fn (string $sql): mixed => match (true) {
            str_contains($sql, 'AND task IN (?, ?)') => [['id' => 'b1']],
            str_starts_with($sql, 'UPDATE maintenance_jobs') => 0,
            default => [],
        });

        self::assertNull((new MaintenanceJobRepository($db))->claimNextBackup());

        foreach ($this->queries as $q) {
            self::assertStringNotContainsString('SELECT * FROM maintenance_jobs WHERE id = ?', $q['sql']);
        }
    }

    // -----------------------------------------------------------------
    // claimNext — the exclusion walk (worker cannot steal the pair)
    // -----------------------------------------------------------------

    public function test_claim_next_skips_reserved_rows_on_the_offset_walk(): void
    {
        $db = $this->connection(function (string $sql, array $bound): mixed {
            if (str_contains($sql, 'SELECT id, task FROM maintenance_jobs')) {
                if (str_contains($sql, 'OFFSET 0')) {
                    return [['id' => 'b1', 'task' => MaintenanceJobRepository::RESERVED_TASK_CREATE]];
                }
                if (str_contains($sql, 'OFFSET 1')) {
                    return [['id' => 'm1', 'task' => MaintenanceTask::DEDUPE_PATHS]];
                }

                return [];
            }
            if (str_starts_with($sql, 'UPDATE maintenance_jobs')) {
                // Faithful to the fixture: both candidate rows are genuinely
                // 'queued', so whichever id the conditional UPDATE carries wins.
                // The conviction lives in the re-read below and the ledger —
                // a production bug that claimed the reserved head would still
                // "win" its UPDATE against this fake and then be caught out.
                return 1;
            }
            if (str_contains($sql, 'SELECT * FROM maintenance_jobs WHERE id = ?')) {
                // Bound to the claimed id: a fake that answered every re-read
                // with m1's row would bless a claimer that grabbed b1 anyway.
                return $bound === ['m1']
                    ? [$this->rawRow('m1', MaintenanceTask::DEDUPE_PATHS, 'running')]
                    : [];
            }

            return [];
        });

        $job = (new MaintenanceJobRepository($db))->claimNext();

        self::assertIsArray($job);
        self::assertSame('m1', $job['id'], 'the reserved head row is walked past, the normal row is claimed');

        // The walk ledger: exactly the two positional probes, then a claim that
        // binds the SECOND id — the reserved head's id must appear in no binding.
        $walk = $this->selects();
        self::assertCount(2, $walk, 'the walk stops at the first claimable row');
        self::assertStringContainsString('LIMIT 1 OFFSET 0', (string) ($walk[0]['sql'] ?? ''));
        self::assertStringContainsString('LIMIT 1 OFFSET 1', (string) ($walk[1]['sql'] ?? ''));

        $updates = array_values(array_filter(
            $this->queries,
            static fn (array $q): bool => str_starts_with($q['sql'], 'UPDATE maintenance_jobs')
        ));
        self::assertCount(1, $updates, 'exactly one conditional claim was attempted');
        self::assertSame(['m1'], $updates[0]['params'] ?? null, 'the claim binds the walked-past row, never the head');

        foreach ($this->queries as $q) {
            self::assertNotContains('b1', $q['params'], 'the reserved head is never touched by id');
        }
    }

    public function test_claim_next_still_claims_legacy_rows_that_carry_no_task_column(): void
    {
        // Pre-existing double shape (MaintenanceJobRepositoryTest) returns bare
        // ['id'=>…]; the exclusion must not turn missing vocabulary into a stall.
        $db = $this->connection(function (string $sql): mixed {
            if (str_contains($sql, 'SELECT id, task FROM maintenance_jobs')) {
                return [['id' => 'job-9']];
            }
            if (str_starts_with($sql, 'UPDATE maintenance_jobs')) {
                return 1;
            }
            if (str_contains($sql, 'SELECT * FROM maintenance_jobs WHERE id = ?')) {
                return [$this->rawRow('job-9', MaintenanceTask::STORAGE_SNAPSHOT, 'running')];
            }

            return [];
        });

        $job = (new MaintenanceJobRepository($db))->claimNext();

        self::assertIsArray($job);
        self::assertSame('job-9', $job['id']);
        self::assertCount(1, $this->selects(), 'a claimable head needs exactly one SELECT, no walk');
    }

    // -----------------------------------------------------------------
    // Vocabulary isolation law
    // -----------------------------------------------------------------

    public function test_the_reserved_pair_is_absent_from_the_maintenance_vocabulary(): void
    {
        self::assertNotContains(MaintenanceJobRepository::RESERVED_TASK_CREATE, MaintenanceTask::ALL);
        self::assertNotContains(MaintenanceJobRepository::RESERVED_TASK_RESTORE, MaintenanceTask::ALL);
        self::assertFalse(MaintenanceTask::isValid(BackupMaintenanceTask::TASK_CREATE));
        self::assertFalse(MaintenanceTask::isValid(BackupMaintenanceTask::TASK_RESTORE));
        self::assertContains(BackupMaintenanceTask::TASK_CREATE, MaintenanceJobRepository::RESERVED_BACKUP_TASKS);
        self::assertContains(BackupMaintenanceTask::TASK_RESTORE, MaintenanceJobRepository::RESERVED_BACKUP_TASKS);
    }

    // -----------------------------------------------------------------
    // BackupMaintenanceTask::runOnce — drain outcomes
    // -----------------------------------------------------------------

    public function test_run_once_executes_a_create_job_and_completes_it(): void
    {
        $finished = $this->decodedRow('j1', BackupMaintenanceTask::TASK_CREATE, ['label' => 'nightly'], 'completed');

        $jobs = $this->createMock(MaintenanceJobRepository::class);
        $jobs->method('claimNextBackup')->willReturn(
            $this->decodedRow('j1', BackupMaintenanceTask::TASK_CREATE, ['label' => 'nightly'])
        );
        $jobs->expects(self::once())
            ->method('markCompleted')
            ->with('j1', ['backup_id' => 'bk-1', 'file_path' => '/var/backups/bk-1.tar.gz', 'size_bytes' => 123]);
        $jobs->method('findById')->willReturn($finished);

        $manager = $this->createMock(BackupManager::class);
        $manager->expects(self::once())
            ->method('createBackup')
            ->with('nightly')
            ->willReturn(['backup_id' => 'bk-1', 'file_path' => '/var/backups/bk-1.tar.gz', 'size_bytes' => 123]);

        $task = new BackupMaintenanceTask($jobs, $manager);

        self::assertSame($finished, $task->runOnce());
    }

    public function test_run_once_executes_a_restore_job_and_completes_it(): void
    {
        $jobs = $this->createMock(MaintenanceJobRepository::class);
        $jobs->method('claimNextBackup')->willReturn(
            // platform-05: the queued door carries the confirm token in the job
            // params; the worker threads it verbatim to the manager's gate.
            $this->decodedRow('j2', BackupMaintenanceTask::TASK_RESTORE, ['backup_id' => 'bk-9', 'confirm_token' => 'bk-9'])
        );
        $jobs->expects(self::once())->method('markCompleted')->with('j2', ['message' => 'Restore finished.']);
        $jobs->method('findById')->willReturn(null);

        $manager = $this->createMock(BackupManager::class);
        $manager->expects(self::once())
            ->method('restore')
            ->with('bk-9', 'bk-9')
            ->willReturn(RestoreResult::success('Restore finished.'));

        self::assertSame([], (new BackupMaintenanceTask($jobs, $manager))->runOnce());
    }

    public function test_restore_failure_records_the_error_leg(): void
    {
        $jobs = $this->createMock(MaintenanceJobRepository::class);
        $jobs->method('claimNextBackup')->willReturn(
            $this->decodedRow('j3', BackupMaintenanceTask::TASK_RESTORE, ['backup_id' => 'bk-9'])
        );
        $jobs->expects(self::once())->method('markFailed')->with('j3', 'checksum mismatch');
        $jobs->method('findById')->willReturn(null);

        $manager = $this->createMock(BackupManager::class);
        $manager->method('restore')->willReturn(RestoreResult::failure('Restore failed.', 'checksum mismatch'));

        (new BackupMaintenanceTask($jobs, $manager))->runOnce();
    }

    public function test_restore_failure_falls_back_to_the_message_without_an_error(): void
    {
        $jobs = $this->createMock(MaintenanceJobRepository::class);
        $jobs->method('claimNextBackup')->willReturn(
            $this->decodedRow('j4', BackupMaintenanceTask::TASK_RESTORE, ['backup_id' => 'bk-9'])
        );
        $jobs->expects(self::once())->method('markFailed')->with('j4', 'Backup not found');
        $jobs->method('findById')->willReturn(null);

        $manager = $this->createMock(BackupManager::class);
        $manager->method('restore')->willReturn(RestoreResult::failure('Backup not found'));

        (new BackupMaintenanceTask($jobs, $manager))->runOnce();
    }

    public function test_a_create_job_with_a_non_string_label_fails_without_running(): void
    {
        $jobs = $this->createMock(MaintenanceJobRepository::class);
        $jobs->method('claimNextBackup')->willReturn(
            $this->decodedRow('j5', BackupMaintenanceTask::TASK_CREATE, ['label' => 42])
        );
        $jobs->expects(self::once())->method('markFailed')->with('j5', 'Backup job label is not a string');
        $jobs->method('findById')->willReturn(null);

        $manager = $this->createMock(BackupManager::class);
        $manager->expects(self::never())->method('createBackup');

        (new BackupMaintenanceTask($jobs, $manager))->runOnce();
    }

    public function test_a_restore_job_without_a_backup_id_fails_without_running(): void
    {
        $jobs = $this->createMock(MaintenanceJobRepository::class);
        $jobs->method('claimNextBackup')->willReturn(
            $this->decodedRow('j6', BackupMaintenanceTask::TASK_RESTORE, [])
        );
        $jobs->expects(self::once())->method('markFailed')->with('j6', 'Backup restore job carries no backup_id');
        $jobs->method('findById')->willReturn(null);

        $manager = $this->createMock(BackupManager::class);
        $manager->expects(self::never())->method('restore');

        (new BackupMaintenanceTask($jobs, $manager))->runOnce();
    }

    public function test_an_unowned_queue_name_fails_loudly(): void
    {
        $jobs = $this->createMock(MaintenanceJobRepository::class);
        $jobs->method('claimNextBackup')->willReturn(
            $this->decodedRow('j7', 'backup-orbit', [])
        );
        $jobs->expects(self::once())
            ->method('markFailed')
            ->with('j7', 'Unowned backup queue task: backup-orbit');
        $jobs->method('findById')->willReturn(null);

        $manager = $this->createMock(BackupManager::class);

        (new BackupMaintenanceTask($jobs, $manager))->runOnce();
    }

    public function test_a_manager_throw_never_leaves_the_row_running(): void
    {
        $jobs = $this->createMock(MaintenanceJobRepository::class);
        $jobs->method('claimNextBackup')->willReturn(
            $this->decodedRow('j8', BackupMaintenanceTask::TASK_CREATE, [])
        );
        $jobs->expects(self::once())
            ->method('markFailed')
            ->with('j8', 'RuntimeException: mysqldump exited with code 2');
        $jobs->method('findById')->willReturn(null);

        $manager = $this->createMock(BackupManager::class);
        $manager->method('createBackup')->willThrowException(new RuntimeException('mysqldump exited with code 2'));

        (new BackupMaintenanceTask($jobs, $manager))->runOnce();
    }

    public function test_run_once_on_an_empty_queue_does_nothing(): void
    {
        $jobs = $this->createMock(MaintenanceJobRepository::class);
        $jobs->method('claimNextBackup')->willReturn(null);
        $jobs->expects(self::never())->method('markCompleted');
        $jobs->expects(self::never())->method('markFailed');

        $manager = $this->createMock(BackupManager::class);

        self::assertNull((new BackupMaintenanceTask($jobs, $manager))->runOnce());
    }

    public function test_drain_executes_each_claimed_row_and_stops_at_the_end_of_the_queue(): void
    {
        $claims = 0;
        $jobs = $this->createMock(MaintenanceJobRepository::class);
        $jobs->method('claimNextBackup')->willReturnCallback(
            function () use (&$claims): ?array {
                $claims++;
                if ($claims > 2) {
                    return null;
                }

                return $this->decodedRow('j' . $claims, BackupMaintenanceTask::TASK_CREATE, []);
            }
        );
        $jobs->method('markCompleted')->willReturnCallback(function (): void {
        });
        $jobs->method('findById')->willReturn(null);

        $manager = $this->createMock(BackupManager::class);
        $manager->method('createBackup')->willReturn(
            ['backup_id' => 'bk-1', 'file_path' => '/x', 'size_bytes' => 1]
        );

        self::assertSame(2, (new BackupMaintenanceTask($jobs, $manager))->drain(5));
        self::assertSame(3, $claims, 'the third claim proves the queue ran dry');
    }

    public function test_drain_respects_a_smaller_limit(): void
    {
        $claims = 0;
        $jobs = $this->createMock(MaintenanceJobRepository::class);
        $jobs->method('claimNextBackup')->willReturnCallback(
            function () use (&$claims): array {
                $claims++;

                return $this->decodedRow('j' . $claims, BackupMaintenanceTask::TASK_CREATE, []);
            }
        );
        $jobs->method('markCompleted')->willReturnCallback(function (): void {
        });
        $jobs->method('findById')->willReturn(null);

        $manager = $this->createMock(BackupManager::class);
        $manager->method('createBackup')->willReturn(
            ['backup_id' => 'bk-1', 'file_path' => '/x', 'size_bytes' => 1]
        );

        self::assertSame(1, (new BackupMaintenanceTask($jobs, $manager))->drain(1));
        self::assertSame(1, $claims, 'one row per tick keeps the fairness bound the class docblock sells');
    }

    /**
     * @return array<int, array{sql: string, params: array<int, mixed>}>
     */
    private function selects(): array
    {
        return array_values(array_filter(
            $this->queries,
            static fn (array $q): bool => str_starts_with($q['sql'], 'SELECT id')
        ));
    }

    /**
     * The exact conditional-UPDATE tail issued by the last claim call, or ''
     * when there was none — the atomic-claim law is pinned through this.
     */
    private function updateWhereClause(): string
    {
        foreach (array_reverse($this->queries) as $q) {
            if (str_starts_with($q['sql'], 'UPDATE maintenance_jobs')) {
                $tail = " WHERE id = ? AND status = 'queued'";

                return str_ends_with($q['sql'], $tail) ? ltrim($tail) : '';
            }
        }

        return '';
    }
}
