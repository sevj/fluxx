<?php

declare(strict_types=1);

namespace Fluxx\Command;

use Fluxx\Persistence\FluxxSchema;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Creates or updates Fluxx's tables alone; `switchyard:setup` does the same for every installed product.
 */
#[AsCommand('fluxx:setup', 'Create or update Fluxx\'s tables')]
final class SetupCommand extends Command
{
    public function __construct(private readonly FluxxSchema $schema)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dump-sql', null, InputOption::VALUE_NONE, 'Print the SQL instead of running it, for a migration');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (true === $input->getOption('dump-sql')) {
            foreach ($this->schema->pendingSql() as $statement) {
                $output->writeln($statement.';');
            }

            return Command::SUCCESS;
        }

        $applied = $this->schema->apply();
        new SymfonyStyle($input, $output)->success([] === $applied
            ? 'Fluxx\'s tables are up to date.'
            : \sprintf('Fluxx\'s tables are up to date (%d %s run).', \count($applied), 1 === \count($applied) ? 'statement' : 'statements'));

        return Command::SUCCESS;
    }
}
