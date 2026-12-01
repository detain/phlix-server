<?php

declare(strict_types=1);

namespace Phlix\Tests\Unit\Console\Commands;

use Phlix\Auth\UserRepository;
use Phlix\Console\Commands\UserResetPasswordCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Application;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;

class UserResetPasswordCommandTest extends TestCase
{
    private function tester(UserRepository $repository): CommandTester
    {
        $application = new Application();
        $application->add(new UserResetPasswordCommand(fn(): UserRepository => $repository));

        return new CommandTester($application->find('user:reset-password'));
    }

    public function testFoundByUsernameWithExplicitPassword(): void
    {
        $repository = $this->createMock(UserRepository::class);
        $repository->expects($this->once())
            ->method('findByUsername')
            ->with('alice')
            ->willReturn(['id' => 'user-1', 'username' => 'alice']);
        $repository->expects($this->never())->method('findByEmail');
        $repository->expects($this->once())
            ->method('update')
            ->with('user-1', ['password' => 'Sup3rSecret!']);
        // R-SERVER-02: a CLI reset lifts the force-change latch.
        $repository->expects($this->once())
            ->method('setMustChangePassword')
            ->with('user-1', false);

        $tester = $this->tester($repository);
        $exitCode = $tester->execute(['user' => 'alice', '--password' => 'Sup3rSecret!']);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Password reset for user "alice".', $display);
        // Explicit password must NOT be echoed back.
        $this->assertStringNotContainsString('Generated password:', $display);
    }

    public function testFoundByUsernameGeneratesPassword(): void
    {
        $captured = null;

        $repository = $this->createMock(UserRepository::class);
        $repository->method('findByUsername')->willReturn(['id' => 'user-1']);
        $repository->expects($this->once())
            ->method('update')
            ->with(
                'user-1',
                $this->callback(static function (array $data) use (&$captured): bool {
                    $captured = $data['password'] ?? null;

                    return is_string($captured) && $captured !== '';
                })
            );
        $repository->expects($this->once())
            ->method('setMustChangePassword')
            ->with('user-1', false);

        $tester = $this->tester($repository);
        $exitCode = $tester->execute(['user' => 'alice']);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Generated password: ', $display);
        // The generated password printed must be the same one passed to update().
        $this->assertIsString($captured);
        $this->assertStringContainsString('Generated password: ' . $captured, $display);
    }

    public function testFoundByEmailFallback(): void
    {
        $repository = $this->createMock(UserRepository::class);
        $repository->expects($this->once())
            ->method('findByUsername')
            ->with('alice@example.com')
            ->willReturn(null);
        $repository->expects($this->once())
            ->method('findByEmail')
            ->with('alice@example.com')
            ->willReturn(['id' => 'user-7']);
        $repository->expects($this->once())
            ->method('update')
            ->with('user-7', ['password' => 'hunter2hunter2']);
        $repository->expects($this->once())
            ->method('setMustChangePassword')
            ->with('user-7', false);

        $tester = $this->tester($repository);
        $exitCode = $tester->execute(['user' => 'alice@example.com', '--password' => 'hunter2hunter2']);

        $this->assertSame(Command::SUCCESS, $exitCode);
        $this->assertStringContainsString('Password reset for user "alice@example.com".', $tester->getDisplay());
    }

    public function testNotFoundExitsOne(): void
    {
        $repository = $this->createMock(UserRepository::class);
        $repository->method('findByUsername')->willReturn(null);
        $repository->method('findByEmail')->willReturn(null);
        $repository->expects($this->never())->method('update');
        $repository->expects($this->never())->method('setMustChangePassword');

        $tester = $this->tester($repository);
        $exitCode = $tester->execute(['user' => 'ghost']);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('User not found: ghost', $tester->getDisplay());
    }

    public function testRowMissingIdExitsOne(): void
    {
        $repository = $this->createMock(UserRepository::class);
        $repository->method('findByUsername')->willReturn(['username' => 'alice']);
        $repository->expects($this->never())->method('update');
        $repository->expects($this->never())->method('setMustChangePassword');

        $tester = $this->tester($repository);
        $exitCode = $tester->execute(['user' => 'alice']);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('missing a valid id', $tester->getDisplay());
    }

    /**
     * R-SERVER-02 (riders): the shipped two-step recovery ("CLI reset, then a
     * direct SQL write clearing must_change_password") locked operators into
     * hand-editing the users table — and an account that went through the
     * admin reset endpoint stayed login/refresh-blocked even after the CLI
     * "reset" that printed a working password. The cure: the CLI reset lifts
     * the latch itself, in ONE command, ordered strictly AFTER the password
     * write succeeds (a failed write must not clear the latch). RED on the
     * parent, which never touched the flag.
     */
    public function testResetLiftsTheForceChangeLatchAfterThePasswordWrite(): void
    {
        $order = [];

        $repository = $this->createMock(UserRepository::class);
        $repository->method('findByUsername')->willReturn(['id' => 'user-9']);
        $repository->method('update')->willReturnCallback(
            static function () use (&$order): void {
                $order[] = 'update';
            }
        );
        $repository->method('setMustChangePassword')->willReturnCallback(
            static function () use (&$order): void {
                $order[] = 'lift-latch';
            }
        );

        $tester = $this->tester($repository);
        $this->assertSame(Command::SUCCESS, $tester->execute(['user' => 'user-9', '--password' => 'x']));

        $this->assertSame(
            ['update', 'lift-latch'],
            $order,
            'the CLI reset must write the password first, then lift the latch'
        );
    }

    public function testRepositoryExceptionExitsOne(): void
    {
        $repository = $this->createMock(UserRepository::class);
        $repository->method('findByUsername')->willReturn(['id' => 'user-1']);
        $repository->method('update')
            ->willThrowException(new \RuntimeException('database is down'));
        // A failed write must NOT lift the latch (R-SERVER-02 clear is ordered
        // after the write precisely so a half-reset cannot open the door).
        $repository->expects($this->never())->method('setMustChangePassword');

        $tester = $this->tester($repository);
        $exitCode = $tester->execute(['user' => 'alice', '--password' => 'Sup3rSecret!']);

        $this->assertSame(Command::FAILURE, $exitCode);
        $this->assertStringContainsString('Password reset failed: database is down', $tester->getDisplay());
    }

    // -----------------------------------------------------------------
    // SH-032 parity with user:create: --password-file keeps the secret off
    // argv (shell history and /proc/<pid>/cmdline are world-readable on
    // shared hosts).
    // -----------------------------------------------------------------

    public function testPasswordFileIsReadAndTrimmedOfTrailingNewlines(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'phlix-pwfile-');
        self::assertIsString($path);
        file_put_contents($path, "s3cret-from-file\r\n");

        try {
            $repository = $this->createMock(UserRepository::class);
            $repository->method('findByUsername')->willReturn(['id' => 'user-1', 'username' => 'alice']);
            $repository->expects($this->once())
                ->method('update')
                ->with('user-1', ['password' => 's3cret-from-file']);
            $repository->expects($this->once())
                ->method('setMustChangePassword')
                ->with('user-1', false);

            $tester = $this->tester($repository);
            $exitCode = $tester->execute(['user' => 'alice', '--password-file' => $path]);

            $this->assertSame(Command::SUCCESS, $exitCode);
            $display = $tester->getDisplay();
            $this->assertStringContainsString('Password reset for user "alice".', $display);
            // The secret never echoes back (and the generated form stays silent).
            $this->assertStringNotContainsString('s3cret-from-file', $display);
            $this->assertStringNotContainsString('Generated password:', $display);
        } finally {
            @unlink($path);
        }
    }

    public function testPasswordFileDashReadsStdinStream(): void
    {
        // CommandTester builds its own ArrayInput internally and cannot
        // pre-seed the input stream, so this leg drives the command directly
        // with a StreamableInputInterface (the real bin/phlix posture: stdin).
        $stream = fopen('php://temp', 'r+');
        self::assertIsResource($stream);
        fwrite($stream, "stream-s3cret\n");
        rewind($stream);

        $repository = $this->createMock(UserRepository::class);
        $repository->method('findByUsername')->willReturn(['id' => 'user-2', 'username' => 'bob']);
        $repository->expects($this->once())
            ->method('update')
            ->with('user-2', ['password' => 'stream-s3cret']);
        $repository->expects($this->once())
            ->method('setMustChangePassword')
            ->with('user-2', false);

        $application = new Application();
        $application->add(new UserResetPasswordCommand(static fn(): UserRepository => $repository));
        $input = new ArrayInput(['user' => 'bob', '--password-file' => '-']);
        $input->setStream($stream);

        $exitCode = $application->find('user:reset-password')->run($input, new BufferedOutput());

        $this->assertSame(Command::SUCCESS, $exitCode);
        fclose($stream);
    }

    public function testExplicitPasswordWinsOverPasswordFile(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'phlix-pwfile-');
        self::assertIsString($path);
        file_put_contents($path, "ignored-from-file\n");

        try {
            $repository = $this->createMock(UserRepository::class);
            $repository->method('findByUsername')->willReturn(['id' => 'user-3']);
            $repository->expects($this->once())
                ->method('update')
                ->with('user-3', ['password' => 'Passw0rd!']);
            $repository->expects($this->once())
                ->method('setMustChangePassword')
                ->with('user-3', false);

            $tester = $this->tester($repository);
            $exitCode = $tester->execute([
                'user' => 'carol',
                '--password' => 'Passw0rd!',
                '--password-file' => $path,
            ]);

            $this->assertSame(Command::SUCCESS, $exitCode);
        } finally {
            @unlink($path);
        }
    }

    public function testUnreadablePasswordFileIsInvalid(): void
    {
        $repository = $this->createMock(UserRepository::class);
        $repository->method('findByUsername')->willReturn(['id' => 'user-4']);
        $repository->expects($this->never())->method('update');
        $repository->expects($this->never())->method('setMustChangePassword');

        $tester = $this->tester($repository);
        $exitCode = $tester->execute([
            'user' => 'dave',
            '--password-file' => '/definitely/not/a/real/phlix-password-file',
        ]);

        $this->assertSame(Command::INVALID, $exitCode);
        $display = $tester->getDisplay();
        $this->assertStringContainsString('Cannot read --password-file', $display);
        // The refusal must not fall through to the generated-password path.
        $this->assertStringNotContainsString('Generated password:', $display);
    }

    public function testEmptyPasswordFileIsInvalid(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'phlix-pwfile-');
        self::assertIsString($path);
        file_put_contents($path, "\n");

        try {
            $repository = $this->createMock(UserRepository::class);
            $repository->method('findByUsername')->willReturn(['id' => 'user-5']);
            $repository->expects($this->never())->method('update');
            $repository->expects($this->never())->method('setMustChangePassword');

            $tester = $this->tester($repository);
            $exitCode = $tester->execute(['user' => 'erin', '--password-file' => $path]);

            $this->assertSame(Command::INVALID, $exitCode);
            $display = $tester->getDisplay();
            $this->assertStringContainsString('Password from --password-file is empty.', $display);
            $this->assertStringNotContainsString('Generated password:', $display);
        } finally {
            @unlink($path);
        }
    }
}
