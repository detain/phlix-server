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

    public function test_restore_with_the_seam_enqueues_the_backup_id(): void
    {
        $repo = $this->repository(
            ['job' => ['id' => 'j8', 'task' => BackupMaintenanceTask::TASK_RESTORE], 'created' => true]
        );

        $manager = $this->createMock(BackupManager::class);
        $manager->expects(self::never())->method('restore');

        $response = (new BackupController($manager, $repo))
            ->restore($this->request(), ['id' => 'bk-1']);

        self::assertSame(200, $response->statusCode);
        $body = $this->decode($response);
        self::assertTrue($body['queued']);
        self::assertSame('backup-restore', $body['task']);
        self::assertSame('j8', $body['job_id']);

        self::assertSame(
            BackupMaintenanceTask::TASK_RESTORE,
            (is_array($this->enqueued) ? $this->enqueued['task'] : null)
        );
        self::assertSame(['backup_id' => 'bk-1'], (is_array($this->enqueued) ? $this->enqueued['params'] : null));
        self::assertSame('admin-1', (is_array($this->enqueued) ? $this->enqueued['requested_by'] : null));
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
}
