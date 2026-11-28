<?php

declare(strict_types=1);

namespace Fluxx\Command;

use Fluxx\User\SuiteUserMigrator;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

#[AsCommand(name: 'fluxx:user:migrate', description: 'Copy the Fluxx users into the Switchyard suite\'s users, passwords included.')]
final class MigrateUsersCommand extends Command
{
    public function __construct(private readonly SuiteUserMigrator $migrator)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $result = $this->migrator->migrateAll();

        foreach ($result['copied'] as $email) {
            $io->writeln(\sprintf('  copied   %s', $email));
        }

        foreach ($result['skipped'] as $email) {
            $io->writeln(\sprintf('  skipped  %s (already a suite user)', $email));
        }

        $io->success(\sprintf('%d user(s) copied, %d already in the suite. Fluxx admins are suite admins, the other users view Fluxx.', \count($result['copied']), \count($result['skipped'])));

        return Command::SUCCESS;
    }
}
