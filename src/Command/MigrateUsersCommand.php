<?php

declare(strict_types=1);

namespace Fluxx\Command;

use Fluxx\User\SuiteUserMigrator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'fluxx:user:migrate', description: 'Copy the users of a Fluxx 1.x database into the Switchyard suite\'s users, passwords included.')]
final class MigrateUsersCommand extends Command
{
    public function __construct(private readonly SuiteUserMigrator $migrator)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('drop', null, InputOption::VALUE_NONE, 'Drop the fluxx_user table once its users are in the suite.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        if (!$this->migrator->hasLegacyTable()) {
            $io->success('No fluxx_user table: nothing to migrate.');

            return Command::SUCCESS;
        }

        $result = $this->migrator->migrateAll();

        foreach ($result['copied'] as $email) {
            $io->writeln(\sprintf('  copied   %s', $email));
        }

        foreach ($result['skipped'] as $email) {
            $io->writeln(\sprintf('  skipped  %s (already a suite user, or not a valid email)', $email));
        }

        $io->success(\sprintf('%d user(s) copied, %d left as they were. Fluxx admins are suite admins, the other users view Fluxx.', \count($result['copied']), \count($result['skipped'])));

        if ($input->getOption('drop')) {
            $this->migrator->dropLegacyTable();
            $io->success('The fluxx_user table is dropped.');
        } else {
            $io->note('Run it again with --drop to remove the fluxx_user table, which Fluxx no longer uses.');
        }

        return Command::SUCCESS;
    }
}
