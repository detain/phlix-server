<?php

/**
 * Phlix media server component: Commands.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Console\Commands;

use Phlix\Auth\UserRepository;
use Phlix\Common\Token;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

use function file_get_contents;
use function is_file;
use function is_resource;
use function is_readable;
use function is_string;
use function rtrim;
use function stream_get_contents;

/**
 * `user:reset-password {user} [--password= | --password-file=]` — reset a user's password.
 *
 * Resolves the user via {@see UserRepository::findByUsername()}, falling back
 * to {@see UserRepository::findByEmail()}. When `--password` is supplied it is
 * used verbatim; otherwise a strong random password is generated and printed.
 *
 * SH-032 parity with {@see UserCreateCommand}: `--password=` stays supported but
 * lands the plain secret in shell history and every local `ps`/`/proc/<pid>/cmdline`
 * reader; `--password-file=` (or `--password-file=-` to read a pipe/stdin) keeps
 * it off argv. An explicit non-empty `--password` wins over the file form.
 * The password is then stored via {@see UserRepository::update()}, which
 * Argon2ID-hashes it and stamps `tokens_not_valid_after` (revoking every live
 * session), and the force-change latch is lifted via
 * {@see UserRepository::setMustChangePassword()} — riders R-SERVER-02: the
 * operator issuing this command HOLDS the new password, so the latch must not
 * survive the reset. Out of the admin reset-password lockout this command is
 * the OPERATOR escape hatch; the member-side exit shipped with
 * S-server-once-33 is the single-use token an admin reset EMAILS, redeemed at
 * POST /api/v1/auth/reset-password (the old two-step "CLI + direct SQL write"
 * story stays retired — this command lifts the latch itself). The backing
 * {@see UserRepository} is resolved lazily
 * through the injected factory so constructing this command never builds the
 * DI container.
 */
#[AsCommand(name: 'user:reset-password', description: "Reset a user's password by username or email")]
final class UserResetPasswordCommand extends Command
{
    /** @var callable(): UserRepository Lazy factory for the backing repository. */
    private $userRepositoryFactory;

    /**
     * @param callable(): UserRepository $userRepositoryFactory Lazy factory
     *        returning the backing {@see UserRepository}. Invoked only inside
     *        {@see execute()}, never at registration time.
     */
    public function __construct(callable $userRepositoryFactory)
    {
        $this->userRepositoryFactory = $userRepositoryFactory;
        parent::__construct();
    }

    /**
     * Declare the required `user` argument and the optional `--password` /
     * `--password-file` options.
     */
    #[\Override]
    protected function configure(): void
    {
        $this->addArgument('user', InputArgument::REQUIRED, 'The username or email of the user to reset');
        $this->addOption(
            'password',
            null,
            InputOption::VALUE_REQUIRED,
            'The new password (a strong random one is generated and printed when omitted).'
            . ' Visible to shell history and ps — prefer --password-file= for anything but'
            . ' throwaway local accounts'
        );
        $this->addOption(
            'password-file',
            null,
            InputOption::VALUE_REQUIRED,
            'Read the password from this file instead of argv ("-" = stdin). A trailing'
            . ' newline is trimmed. An explicit non-empty --password wins'
        );
    }

    /**
     * Reset the resolved user's password.
     *
     * @return int {@see Command::INVALID} (2) when `--password-file` cannot be
     *         read or yields an empty password; {@see Command::SUCCESS} (0) on a
     *         successful reset; or {@see Command::FAILURE} (1) when the user
     *         cannot be found, the row lacks a usable id, or the update throws.
     */
    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $userArg = $input->getArgument('user');
        $identifier = is_string($userArg) ? $userArg : '';

        try {
            $repository = ($this->userRepositoryFactory)();

            $user = $repository->findByUsername($identifier);
            if ($user === null) {
                $user = $repository->findByEmail($identifier);
            }

            if ($user === null) {
                $output->writeln('<error>User not found: ' . $identifier . '</error>');

                return Command::FAILURE;
            }

            $id = $user['id'] ?? null;
            if (!is_string($id) || $id === '') {
                $output->writeln('<error>User record is missing a valid id.</error>');

                return Command::FAILURE;
            }

            // SH-032 parity with user:create: a non-empty explicit --password
            // wins; otherwise the secret may arrive through the file/stdin seam
            // so it never touches argv; with neither, a strong password is
            // generated and printed.
            $password = self::stringOption($input, 'password');
            $passwordFile = self::stringOption($input, 'password-file');
            $generated = false;
            if ($password === '') {
                if ($passwordFile === '') {
                    $password = Token::resetToken();
                    $generated = true;
                } else {
                    $fromFile = self::passwordFromFile($input, $passwordFile);
                    if ($fromFile === null) {
                        $output->writeln('<error>Cannot read --password-file: ' . $passwordFile . '</error>');

                        return Command::INVALID;
                    }

                    if ($fromFile === '') {
                        $output->writeln('<error>Password from --password-file is empty.</error>');

                        return Command::INVALID;
                    }

                    $password = $fromFile;
                }
            }

            $repository->update($id, ['password' => $password]);
            // R-SERVER-02: a CLI reset is the shipped escape hatch — the
            // operator holds the new password, so the force-change latch
            // (set by the admin reset-password endpoint, or ever stamped)
            // must not survive the write it was waiting on. Lifting it HERE
            // turns the old two-step (CLI + direct SQL) recovery into one
            // documented command.
            $repository->setMustChangePassword($id, false);
        } catch (Throwable $e) {
            $output->writeln('<error>Password reset failed: ' . $e->getMessage() . '</error>');

            return Command::FAILURE;
        }

        $output->writeln('Password reset for user "' . $identifier . '".');
        if ($generated) {
            $output->writeln('Generated password: ' . $password);
        }

        return Command::SUCCESS;
    }

    /**
     * Read the secret from a file (or stdin for "-"), trimming one trailing
     * newline pair so a saved `echo >file` password is byte-correct. Null when
     * the source is unreadable — the caller renders the operator-facing error.
     */
    private static function passwordFromFile(InputInterface $input, string $path): ?string
    {
        if ($path === '-') {
            $stream = $input instanceof StreamableInputInterface ? $input->getStream() : null;
            if (is_resource($stream)) {
                $data = stream_get_contents($stream);

                return $data === false ? null : rtrim($data, "\r\n");
            }

            $data = @file_get_contents('php://stdin');

            return $data === false ? null : rtrim($data, "\r\n");
        }

        if (!is_file($path) || !is_readable($path)) {
            return null;
        }

        $data = @file_get_contents($path);

        return $data === false ? null : rtrim($data, "\r\n");
    }

    private static function stringOption(InputInterface $input, string $name): string
    {
        $value = $input->getOption($name);

        return is_string($value) ? $value : '';
    }
}
