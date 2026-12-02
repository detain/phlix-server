<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Console\Commands;

use Phlix\Admin\BackupManager;
use Phlix\Console\Commands\BackupCreateCommand;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

class BackupCreateCommandTest extends TestCase
{
    private function tester(BackupManager $manager): CommandTester
    {
        $application = new Application();
        $application->add(new BackupCreateCommand(fn(): BackupManager => $manager));

        return new CommandTester($application->find('backup:create'));
    }

    public function testCreatesBackupWithoutLabel(): void
    {
        $manager = $this->createMock(BackupManager::class);
        $manager->expects($this->once())
            ->method('createBackup')
            ->with(null)
            ->willReturn([
                'backup_id' => 'bk-1',
                'file_path' => '/backups/backup_2026.tar.gz',
                'size_bytes' => 4096,
            ]);

        $tester = $this->tester($manager);
        $exitCode = $tester->execute([]);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Backup created.', $display);
        $this->assertStringContainsString('bk-1', $display);
        $this->assertStringContainsString('/backups/backup_2026.tar.gz', $display);
        $this->assertStringContainsString('4096 bytes', $display);
    }

    public function testCreatesBackupWithLabel(): void
    {
        $manager = $this->createMock(BackupManager::class);
        $manager->expects($this->once())
            ->method('createBackup')
            ->with('nightly')
            ->willReturn([
                'backup_id' => 'bk-2',
                'file_path' => '/backups/nightly_backup.tar.gz',
                'size_bytes' => 8192,
            ]);

        $tester = $this->tester($manager);
        $exitCode = $tester->execute(['--label' => 'nightly']);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringContainsString('bk-2', $tester->getDisplay());
    }

    public function testFailureExitsOne(): void
    {
        $manager = $this->createMock(BackupManager::class);
        $manager->method('createBackup')->willThrowException(new RuntimeException('mysqldump failed'));

        $tester = $this->tester($manager);
        $exitCode = $tester->execute([]);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('Backup creation failed: mysqldump failed', $tester->getDisplay());
    }

    /**
     * r1-pin (S-server-platform-01): the console mirror of the wire refusal.
     * An uncontainable label ('a/b/c' — the manager would silently rename it to
     * 'c') must be refused BEFORE the manager runs (never() below) with
     * Command::FAILURE and the dedicated refusal wording. Without the pre-check
     * arm the drive would reach createBackup (violating never()) and the
     * printed message would differ, so this pins the arm's exact behavior.
     */
    public function testRefusesUncontainableLabelBeforeTouchingTheManager(): void
    {
        $manager = $this->createMock(BackupManager::class);
        $manager->expects($this->never())->method('createBackup');

        $tester = $this->tester($manager);
        $exitCode = $tester->execute(['--label' => 'a/b/c']);

        $this->assertSame(Command::FAILURE, $exitCode);
        $display = $tester->getDisplay();
        $this->assertStringContainsString(
            'Backup creation failed: the label may only contain letters, digits, spaces, dots, '
                . 'dashes and underscores, and must carry at least one letter or number.',
            $display
        );
        // The manager's belt wording must NOT be what fired — the console arm is first.
        $this->assertStringNotContainsString('carries no usable characters', $display);
    }
}
