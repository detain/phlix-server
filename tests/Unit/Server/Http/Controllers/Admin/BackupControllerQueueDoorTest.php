<?php

/**
 * Platform-003 — BackupController's queued door.
 *
 * With the MaintenanceJobRepository seam wired, create()/restore() enqueue the
 * reserved backup pair and answer with a queued reference (status 200 — the
 * 202/request-timeout wire posture is a relayed http-group row, not assumed
 * here). Label and ID guard arms still run BEFORE the door, and a controller
 * built without the seam — every pre-existing construction site — keeps the
 * inline path byte-identical.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Tests\Unit\Server\Http\Controllers\Admin;

use Phlix\Admin\BackupManager;
use Phlix\Admin\Maintenance\BackupMaintenanceTask;
use Phlix\Admin\Maintenance\MaintenanceJobRepository;
use Phlix\Admin\RestoreResult;
use Phlix\Server\Http\Controllers\Admin\BackupController;
use Phlix\Server\Http\Request;
use Phlix\Server\Http\Response;
use PHPUnit\Framework\TestCase;

final class BackupControllerQueueDoorTest extends TestCase
{
    /** @var array{task: mixed, params: mixed, requested_by: mixed}|null Last enqueue() the fake repository saw. */
    private ?array $enqueued = null;

    private function request(array $body = []): Request
    {
        $request = new Request();
        $request->method = 'POST';
        $request->path = '/api/v1/admin/backup/create';
        $request->userId = 'admin-1';
        $request->body = $body;
        $request->query = [];

        return $request;
    }

    /**
     * Fake repository whose enqueue() answers $envelopeShape and records the call
     * into $this->enqueued.
     *
     * @param array<string, mixed> $envelopeShape
     */
    private function repository(array $envelopeShape): MaintenanceJobRepository
    {
        $this->enqueued = null;
        $repo = $this->createMock(MaintenanceJobRepository::class);
        $repo->method('enqueue')
            ->willReturnCallback(
                /** @param array<string, mixed> $params */
                function (mixed $task, mixed $params, mixed $requestedBy) use ($envelopeShape): array {
                    $this->enqueued = ['task' => $task, 'params' => $params, 'requested_by' => $requestedBy];

                    return $envelopeShape;
                }
            );

        return $repo;
    }

    private function decode(Response $response): array
    {
        $decoded = json_decode($response->body, true);
        self::assertIsArray($decoded, 'Every response must be a JSON object: ' . $response->body);

        return $decoded;
    }

    public function test_create_with_the_seam_enqueues_and_answers_with_a_queued_reference(): void
    {
        $repo = $this->repository(
            ['job' => ['id' => 'j9', 'task' => BackupMaintenanceTask::TASK_CREATE], 'created' => true]
        );

        $manager = $this->createMock(BackupManager::class);
        $manager->expects(self::never())->method('createBackup');

        $response = (new BackupController($manager, $repo))->create($this->request(['label' => 'nightly']), []);

        self::assertSame(200, $response->statusCode);
        $body = $this->decode($response);
        self::assertTrue($body['success']);
        self::assertTrue($body['queued']);
        self::assertSame('backup-create', $body['task']);
        self::assertSame('j9', $body['job_id']);

        self::assertSame(
            BackupMaintenanceTask::TASK_CREATE,
            (is_array($this->enqueued) ? $this->enqueued['task'] : null)
        );
        self::assertSame(['label' => 'nightly'], (is_array($this->enqueued) ? $this->enqueued['params'] : null));
        self::assertSame('admin-1', (is_array($this->enqueued) ? $this->enqueued['requested_by'] : null));
    }

    public function test_create_without_a_label_enqueues_empty_params(): void
    {
        $repo = $this->repository(
            ['job' => ['id' => 'j9', 'task' => BackupMaintenanceTask::TASK_CREATE], 'created' => true]
        );

        $manager = $this->createMock(BackupManager::class);
        $manager->expects(self::never())->method('createBackup');

        $response = (new BackupController($manager, $repo))->create($this->request([]), []);

        self::assertSame(200, $response->statusCode);
        self::assertSame([], (is_array($this->enqueued) ? $this->enqueued['params'] : null));
    }

    public function test_a_rejected_label_never_reaches_the_door(): void
    {
        $repo = $this->createMock(MaintenanceJobRepository::class);
        $repo->expects(self::never())->method('enqueue');

        $manager = $this->createMock(BackupManager::class);

        $response = (new BackupController($manager, $repo))
            ->create($this->request(['label' => '../evil']), []);

        self::assertSame(400, $response->statusCode);
        $body = $this->decode($response);
        self::assertSame('Invalid label', $body['error']);
    }

    public function test_a_non_string_label_never_reaches_the_door(): void
    {
        $repo = $this->createMock(MaintenanceJobRepository::class);
        $repo->expects(self::never())->method('enqueue');

        $manager = $this->createMock(BackupManager::class);

        $response = (new BackupController($manager, $repo))
            ->create($this->request(['label' => 7]), []);

        self::assertSame(400, $response->statusCode);
        $body = $this->decode($response);
        self::assertSame('Backup label must be text.', $body['message']);
    }

    public function test_restore_with_the_seam_enqueues_the_backup_id_and_confirm_token(): void
    {
        $repo = $this->repository(
            ['job' => ['id' => 'j8', 'task' => BackupMaintenanceTask::TASK_RESTORE], 'created' => true]
        );

        $manager = $this->createMock(BackupManager::class);
        $manager->expects(self::never())->method('restore');

        $response = (new BackupController($manager, $repo))
            ->restore($this->request(['confirm' => 'bk-1']), ['id' => 'bk-1']);

        self::assertSame(200, $response->statusCode);
        $body = $this->decode($response);
        self::assertTrue($body['queued']);
        self::assertSame('backup-restore', $body['task']);
        self::assertSame('j8', $body['job_id']);

        self::assertSame(
            BackupMaintenanceTask::TASK_RESTORE,
            (is_array($this->enqueued) ? $this->enqueued['task'] : null)
        );
        // platform-05: the confirm token rides the job params so the queued
        // worker answers with the same gate as the inline and CLI doors.
        self::assertSame(
            ['backup_id' => 'bk-1', 'confirm_token' => 'bk-1'],
            (is_array($this->enqueued) ? $this->enqueued['params'] : null)
        );
        self::assertSame('admin-1', (is_array($this->enqueued) ? $this->enqueued['requested_by'] : null));
    }

    public function test_restore_without_a_confirm_enqueues_a_null_token_for_the_gate_to_refuse(): void
    {
        $repo = $this->repository(
            ['job' => ['id' => 'j7', 'task' => BackupMaintenanceTask::TASK_RESTORE], 'created' => true]
        );

        $manager = $this->createMock(BackupManager::class);
        $manager->expects(self::never())->method('restore');

        $response = (new BackupController($manager, $repo))
            ->restore($this->request(), ['id' => 'bk-1']);

        self::assertSame(200, $response->statusCode);
        // The door never pre-refuses — one gate, in the manager, for all three
        // consumers. A missing body field reaches it as null.
        self::assertSame(
            ['backup_id' => 'bk-1', 'confirm_token' => null],
            (is_array($this->enqueued) ? $this->enqueued['params'] : null)
        );
    }

    public function test_a_non_string_confirm_is_handed_to_the_gate_as_null(): void
    {
        $repo = $this->repository(
            ['job' => ['id' => 'j6', 'task' => BackupMaintenanceTask::TASK_RESTORE], 'created' => true]
        );

        $manager = $this->createMock(BackupManager::class);
        $manager->expects(self::never())->method('restore');

        $response = (new BackupController($manager, $repo))
            ->restore($this->request(['confirm' => 7]), ['id' => 'bk-1']);

        self::assertSame(200, $response->statusCode);
        self::assertSame(
            ['backup_id' => 'bk-1', 'confirm_token' => null],
            (is_array($this->enqueued) ? $this->enqueued['params'] : null)
        );
    }

    public function test_restore_without_an_id_short_circuits_before_the_door(): void
    {
        $repo = $this->createMock(MaintenanceJobRepository::class);
        $repo->expects(self::never())->method('enqueue');

        $manager = $this->createMock(BackupManager::class);

        $response = (new BackupController($manager, $repo))->restore($this->request(), []);

        self::assertSame(400, $response->statusCode);
    }

    public function test_a_double_click_echoes_the_existing_job_row(): void
    {
        $repo = $this->repository(
            ['job' => ['id' => 'j5', 'task' => BackupMaintenanceTask::TASK_CREATE], 'created' => false]
        );

        $manager = $this->createMock(BackupManager::class);
        $manager->expects(self::never())->method('createBackup');

        $response = (new BackupController($manager, $repo))
            ->create($this->request(['label' => 'nightly']), []);

        $body = $this->decode($response);
        self::assertSame('j5', $body['job_id'], 'the pending row is echoed, not duplicated');
    }

    public function test_the_unwired_controller_still_runs_the_inline_path(): void
    {
        // Every pre-existing construction site (console default, out-of-lock
        // tests, DI before the server-core binding row lands) builds the
        // one-argument shape; that path must be untouched.
        $shape = ['backup_id' => 'bk-1', 'file_path' => '/var/backups/bk-1.tar.gz', 'size_bytes' => 5];

        $manager = $this->createMock(BackupManager::class);
        $manager->expects(self::once())
            ->method('createBackup')
            ->with('nightly')
            ->willReturn($shape);

        $response = (new BackupController($manager))->create($this->request(['label' => 'nightly']), []);

        self::assertSame(200, $response->statusCode);
        $body = $this->decode($response);
        self::assertTrue($body['success']);
        self::assertArrayNotHasKey('queued', $body);
        self::assertSame($shape, $body['data']);
    }

    /**
     * platform-05 inline door: the confirm token is threaded to the manager and
     * a gate refusal is answered like every other client-correctable input
     * error — 400, {success:false, message, error} grammar, zero new wire
     * codes, byte-ident shape to the existing 400 arms.
     */
    public function test_inline_restore_threads_the_token_and_answers_400_on_refusal(): void
    {
        $manager = $this->createMock(BackupManager::class);
        $manager->expects(self::once())
            ->method('restore')
            ->with('bk-1', 'bk-1')
            ->willReturn(RestoreResult::failure(BackupManager::RESTORE_CONFIRMATION_REQUIRED, 'echo the ID'));

        $response = (new BackupController($manager))
            ->restore($this->request(['confirm' => 'bk-1']), ['id' => 'bk-1']);

        self::assertSame(400, $response->statusCode);
        $body = $this->decode($response);
        self::assertFalse($body['success']);
        self::assertSame('Confirmation required', $body['message']);
        self::assertSame('echo the ID', $body['error']);
    }

    /**
     * platform-05 inline door, non-refusal arm: every other restore failure
     * keeps the unchanged 500 — the status fork is equality against the refusal
     * message, never a heuristic.
     */
    public function test_inline_restore_other_failure_keeps_the_500_arm(): void
    {
        $manager = $this->createMock(BackupManager::class);
        $manager->method('restore')
            ->willReturn(RestoreResult::failure('Backup not found', 'No backup found with ID: bk-1'));

        $response = (new BackupController($manager))
            ->restore($this->request(['confirm' => 'bk-1']), ['id' => 'bk-1']);

        self::assertSame(500, $response->statusCode);
        $body = $this->decode($response);
        self::assertFalse($body['success']);
        self::assertSame('Backup not found', $body['message']);
    }

    /**
     * platform-05 inline door, success arm: unchanged 200 envelope carrying the
     * richer message (the snapshot path is operator-facing).
     */
    public function test_inline_restore_success_envelope_is_unchanged(): void
    {
        $manager = $this->createMock(BackupManager::class);
        $manager->method('restore')
            ->willReturn(RestoreResult::success('done'));

        $response = (new BackupController($manager))
            ->restore($this->request(['confirm' => 'bk-1']), ['id' => 'bk-1']);

        self::assertSame(200, $response->statusCode);
        $body = $this->decode($response);
        self::assertTrue($body['success']);
        self::assertSame('done', $body['message']);
        self::assertArrayNotHasKey('error', $body);
    }
}
