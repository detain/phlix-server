<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Console\Commands;

use Phlix\Admin\BackupManager;
use Phlix\Admin\RestoreResult;
use Phlix\Console\Commands\BackupRestoreCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Workerman\MySQL\Connection;

/**
 * CLI parity leg of platform-05: `backup:restore <id> --confirm=<id>` must
 * carry the exact same destructive-safety door as the HTTP route. The gate
 * itself lives in {@see BackupManager::restore()} — these pins prove the
 * command threads the inputs and relays the verdict without re-implementing
 * (or diluting) the law.
 */
class BackupRestoreCommandTest extends TestCase
{
    private function tester(BackupManager $manager): CommandTester
    {
        $application = new Application();
        $application->add(new BackupRestoreCommand(fn(): BackupManager => $manager));

        return new CommandTester($application->find('backup:restore'));
    }

    /**
     * Without --confirm the command runs the REAL manager and the echo-token
     * gate refuses before the backups table is ever read — the console exits
     * non-zero with the same refusal wording the wire answers 400 with.
     */
    public function testRefusesWithoutConfirmTokenTouchingNothing(): void
    {
        $db = $this->createMock(Connection::class);
        $db->expects($this->never())->method('query');

        $tester = $this->tester(new BackupManager($db));
        $exitCode = $tester->execute(['backup' => 'bk-9']);

        $this->assertSame(Command::FAILURE, $exitCode);
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Backup restore failed: Confirmation required', $display);
        $this->assertStringContainsString("'bk-9'", $display, 'the refusal must echo the ID back — it is the token');
        $this->assertStringContainsString('--confirm=', $display, 'and name the flag that satisfies it');
    }

    /**
     * With --confirm echoing the ID, the token threads through to restore()
     * and a successful RestoreResult prints the manager's message verbatim
     * (the message is the one that names the snapshot + .php.new law) and the
     * command exits SUCCESS.
     */
    public function testThreadsConfirmTokenAndReportsSuccess(): void
    {
        $manager = $this->createMock(BackupManager::class);
        $manager->expects($this->once())
            ->method('restore')
            ->with('bk-9', 'bk-9')
            ->willReturn(RestoreResult::success('Backup \'bk-9\' restored successfully (pre-restore snapshot: /sink/pre_restore_snapshot_20261205_120000_bk-9.sql; configs staged as .php.new — effective on restart)'));

        $tester = $this->tester($manager);
        $exitCode = $tester->execute(['backup' => 'bk-9', '--confirm' => 'bk-9']);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $display = $tester->getDisplay();
        $this->assertStringContainsString('restored successfully', $display);
        $this->assertStringContainsString('pre_restore_snapshot', $display);
        $this->assertStringContainsString('.php.new — effective on restart', $display);
    }

    /**
     * A wrong --confirm is threaded as-is — the manager's equality gate is the
     * SSOT, the command never second-guesses it client-side.
     */
    public function testThreadsWrongConfirmTokenToTheGate(): void
    {
        $manager = $this->createMock(BackupManager::class);
        $manager->expects($this->once())
            ->method('restore')
            ->with('bk-9', 'not-the-id')
            ->willReturn(RestoreResult::failure(BackupManager::RESTORE_CONFIRMATION_REQUIRED, "restore() is destructive: it must be called with the confirmation token 'bk-9' (echo the backup ID — HTTP body field 'confirm', CLI flag --confirm=). Refusing to touch anything without it."));

        $tester = $this->tester($manager);
        $exitCode = $tester->execute(['backup' => 'bk-9', '--confirm' => 'not-the-id']);

        $this->assertSame(Command::FAILURE, $exitCode);
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Backup restore failed: Confirmation required', $display);
        $this->assertStringContainsString("'bk-9'", $display);
    }

    /**
     * Any failed RestoreResult exits non-zero with both the message and the
     * detail line — a doomed restore never looks like a shell success.
     */
    public function testFailedResultExitsOneWithMessageAndDetail(): void
    {
        $manager = $this->createMock(BackupManager::class);
        $manager->method('restore')
            ->willReturn(RestoreResult::failure('Backup not found', 'No backup found with ID: bk-x'));

        $tester = $this->tester($manager);
        $exitCode = $tester->execute(['backup' => 'bk-x', '--confirm' => 'bk-x']);

        $this->assertSame(Command::FAILURE, $exitCode);
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Backup restore failed: Backup not found', $display);
        $this->assertStringContainsString('No backup found with ID: bk-x', $display);
    }

    /**
     * A throw from the factory/manager (container down, disk gone) is caught
     * at the console door and reported — the command never leaks a stack trace
     * nor exits 0 on an incomplete action.
     */
    public function testThrowingManagerExitsOneWithItsMessage(): void
    {
        $manager = $this->createMock(BackupManager::class);
        $manager->method('restore')
            ->willThrowException(new \RuntimeException('mysqldump failed'));

        $tester = $this->tester($manager);
        $exitCode = $tester->execute(['backup' => 'bk-9', '--confirm' => 'bk-9']);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('Backup restore failed: mysqldump failed', $tester->getDisplay());
    }
}
