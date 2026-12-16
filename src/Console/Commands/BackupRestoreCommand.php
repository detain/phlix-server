<?php

/**
 * Phlix media server component: Commands.
 *
 * @copyright 2026 Joe Huss <detain@interserver.net>
 * @license   MPL-2.0
 */

declare(strict_types=1);

namespace Phlix\Console\Commands;

use Phlix\Admin\BackupManager;
use Phlix\Admin\RestoreResult;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

/**
 * `backup:restore <id> --confirm=<id>` — restore the server from a stored backup.
 *
 * Thin console wrapper around {@see BackupManager::restore()}, the CLI parity
 * leg of platform-05: the destructive door that previously existed only over
 * HTTP now runs from `bin/phlix` too, and both inherit the identical gate from
 * the manager (restore() refuses without a confirm token that echoes the
 * backup ID, snapshots the current database before importing, and stages
 * configs as `.php.new`). The command never re-implements the law — it threads
 * the inputs and relays the RestoreResult, so a refusal without `--confirm`
 * exits non-zero exactly like the wire's 400 arm, never a silent half-action.
 * The backing {@see BackupManager} is resolved lazily through the injected
 * factory so constructing this command never builds the DI container.
 */
#[AsCommand(
    name: 'backup:restore',
    description: 'Restore the server from a stored backup (destructive — requires --confirm echoing the backup ID)'
)]
final class BackupRestoreCommand extends Command
{
    /** @var callable(): BackupManager Lazy factory for the backing manager. */
    private $backupManagerFactory;

    /**
     * @param callable(): BackupManager $backupManagerFactory Lazy factory
     *        returning the backing {@see BackupManager}. Invoked only inside
     *        {@see execute()}, never at registration time.
     */
    public function __construct(callable $backupManagerFactory)
    {
        $this->backupManagerFactory = $backupManagerFactory;
        parent::__construct();
    }

    /**
     * Declare the required backup-ID argument and the confirm-token option.
     */
    #[\Override]
    protected function configure(): void
    {
        $this->addArgument('backup', InputArgument::REQUIRED, 'ID of the stored backup to restore')
            ->addOption(
                'confirm',
                null,
                InputOption::VALUE_REQUIRED,
                'Destructive-action guard: pass the backup ID back verbatim'
            );
    }

    /**
     * Run the restore and relay the manager's verdict.
     *
     * @return int {@see Command::SUCCESS} (0) only when the restore succeeded;
     *         {@see Command::FAILURE} (1) for a refusal (missing or wrong
     *         confirm token), any failed RestoreResult arm, or a throw.
     */
    #[\Override]
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $backupIdRaw = $input->getArgument('backup');
        $backupId = is_string($backupIdRaw) ? $backupIdRaw : '';
        if ($backupId === '') {
            $output->writeln('<error>Backup restore failed: no backup ID was provided.</error>');

            return Command::FAILURE;
        }

        $confirmRaw = $input->getOption('confirm');
        $confirmToken = is_string($confirmRaw) ? $confirmRaw : null;

        try {
            $manager = ($this->backupManagerFactory)();
            $result = $manager->restore($backupId, $confirmToken);
        } catch (Throwable $e) {
            $output->writeln('<error>Backup restore failed: ' . $e->getMessage() . '</error>');

            return Command::FAILURE;
        }

        return $this->report($result, $output);
    }

    /**
     * Render one RestoreResult as console output + exit code. Success prints
     * the manager's message verbatim (it names the pre-restore snapshot and the
     * staged-configs law); every failure prints the message under an <error>
     * block plus the detail line when present, and exits FAILURE.
     */
    private function report(RestoreResult $result, OutputInterface $output): int
    {
        if ($result->success) {
            $output->writeln($result->message);

            return Command::SUCCESS;
        }

        $output->writeln('<error>Backup restore failed: ' . $result->message . '</error>');
        if ($result->error !== null && $result->error !== '') {
            $output->writeln('  ' . $result->error);
        }

        return Command::FAILURE;
    }
}
