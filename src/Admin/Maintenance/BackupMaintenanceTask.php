<?php

/**
 * Phlix media server component: Admin.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Admin\Maintenance;

use Phlix\Admin\BackupManager;
use Throwable;

/**
 * Drainer for the queued backup pair (platform-003, MODE_QUEUED doctrine).
 *
 * ## What it is
 *
 * BackupController's queued door (platform-003) enqueues `backup-create` and
 * `backup-restore` rows instead of running the multi-minute archive on an HTTP
 * worker. This class is the other half of that promise: run once from a context
 * that IS allowed to block (the phlix-background-timers process, same host as
 * {@see MaintenanceQueueWorker}), it claims the oldest reserved row via
 * {@see MaintenanceJobRepository::claimNextBackup()} and executes the raw
 * createBackup()/restore() inline, recording the outcome on the job row.
 *
 * ## Why it lives OUTSIDE MaintenanceTask::ALL
 *
 * Three independent traps, each pinned by a committed test:
 *
 *  1. {@see MaintenanceTaskCoverageTest} audits ALL against runner arms, HTTP
 *     routes, and controller handlers — backup names are NOT admin "run now"
 *     tasks and would demand route/controller legs that must not exist (a queued
 *     backup arrives via /admin/backup/*, not /admin/maintenance/*).
 *  2. {@see MaintenanceQueueWorker} markFailed()s any claimed name that is not
 *     MaintenanceTask::isValid() — and its claim is claimNext(), which now skips
 *     the reserved pair precisely so this drainer can own it.
 *  3. The five-place vocabulary gate exists to keep names honest; adding rows
 *     that bypass its consumers would erode the gate itself.
 *
 * So the pair is a parallel vocabulary: same table, same status machine, same
 * atomic-claim law — a different drainer, gated by the repository's own split
 * (claimNext excludes, claimNextBackup includes). The Application.php timer arm
 * that calls drain() on the background-timers fork is a separate wiring row.
 *
 * @package Phlix\Admin\Maintenance
 * @since 2.0
 */
final class BackupMaintenanceTask
{
    /** Queue vocabulary aliases — the constants live in the repository (storage law). */
    public const TASK_CREATE = MaintenanceJobRepository::RESERVED_TASK_CREATE;
    public const TASK_RESTORE = MaintenanceJobRepository::RESERVED_TASK_RESTORE;

    /** Rows one drain() pass may execute, so a burst cannot hog the timer tick. */
    public const DRAIN_BATCH_LIMIT = 8;

    public function __construct(
        private readonly MaintenanceJobRepository $jobs,
        private readonly BackupManager $manager
    ) {
    }

    /**
     * Claim and execute AT MOST one reserved job.
     *
     * @return array<string, mixed>|null The finished job row ([] when the row
     *                                    was pruned before the re-read), or
     *                                    null when the reserved queue was empty.
     */
    public function runOnce(): ?array
    {
        $job = $this->jobs->claimNextBackup();
        if ($job === null) {
            return null;
        }

        $jobId = is_string($job['id'] ?? null) ? $job['id'] : '';
        $task = is_string($job['task'] ?? null) ? $job['task'] : '';
        $params = is_array($job['params'] ?? null) ? $job['params'] : [];

        try {
            match ($task) {
                self::TASK_CREATE => $this->executeCreate($jobId, $params),
                self::TASK_RESTORE => $this->executeRestore($jobId, $params),
                default => $this->jobs->markFailed($jobId, 'Unowned backup queue task: ' . $task),
            };
        } catch (Throwable $e) {
            // createBackup()/restore() fail loudly; the row must not sit `running`
            // forever. The class name leads the message so the admin UI shows what
            // actually broke, bounded like every other failure leg.
            $this->jobs->markFailed($jobId, $e::class . ': ' . $e->getMessage());
        }

        // An executed job reports [] when its post-completion re-read misses (a
        // concurrent prune), reserving null for "the reserved queue was empty" —
        // drain() relies on that distinction to keep walking a busy queue.
        return $this->jobs->findById($jobId) ?? [];
    }

    /**
     * Drain up to $maxJobs reserved rows (per-task dedup keeps either family to
     * one pending row, so a small bound is all the fairness the tick needs).
     *
     * @return int Rows executed this pass.
     */
    public function drain(int $maxJobs = self::DRAIN_BATCH_LIMIT): int
    {
        $ran = 0;
        $limit = max(1, min(self::DRAIN_BATCH_LIMIT, $maxJobs));

        for ($i = 0; $i < $limit; $i++) {
            if ($this->runOnce() === null) {
                break;
            }
            $ran++;
        }

        return $ran;
    }

    /**
     * @param array<string, mixed> $params
     */
    private function executeCreate(string $jobId, array $params): void
    {
        $label = $params['label'] ?? null;
        if ($label !== null && !is_string($label)) {
            $this->jobs->markFailed($jobId, 'Backup job label is not a string');

            return;
        }

        $backup = $this->manager->createBackup($label);
        $this->jobs->markCompleted($jobId, [
            'backup_id' => is_string($backup['backup_id'] ?? null) ? $backup['backup_id'] : '',
            'file_path' => is_string($backup['file_path'] ?? null) ? $backup['file_path'] : '',
            'size_bytes' => is_int($backup['size_bytes'] ?? null) ? $backup['size_bytes'] : 0,
        ]);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function executeRestore(string $jobId, array $params): void
    {
        $backupId = $params['backup_id'] ?? null;
        if (!is_string($backupId) || $backupId === '') {
            $this->jobs->markFailed($jobId, 'Backup restore job carries no backup_id');

            return;
        }

        // platform-05: the confirm token travels inside the job params so the
        // queued door enforces the same destructive-safety law as the inline
        // HTTP arm and the CLI. A job enqueued without one (or with a token that
        // does not echo the backup ID) fails at the manager gate — the database
        // is never touched — and the refusal detail lands on the job row.
        $confirmRaw = $params['confirm_token'] ?? null;
        $confirmToken = is_string($confirmRaw) ? $confirmRaw : null;

        $result = $this->manager->restore($backupId, $confirmToken);
        if ($result->success) {
            $this->jobs->markCompleted($jobId, ['message' => $result->message]);

            return;
        }

        // Prefer the detailed error; fall back to the human message so the admin
        // row never fails with an empty reason.
        $error = $result->error;
        $this->jobs->markFailed($jobId, $error !== null && $error !== '' ? $error : $result->message);
    }
}
