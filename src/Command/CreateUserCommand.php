<?php

declare(strict_types=1);

namespace Fluxx\Command;

use Fluxx\User\SuiteUserMigrator;
use Switchyard\Kit\User\AccessLevel;
use Switchyard\Kit\User\UserManager;
use Switchyard\Kit\User\UserRuleException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Kept for Fluxx 1.x scripts: creates a user of the Switchyard suite, an admin of the suite with
 * --admin, else a viewer of Fluxx. `switchyard:user:create` does the same with every option.
 */
#[AsCommand(name: 'fluxx:user:create', description: 'Create a user of the Switchyard suite who can open Fluxx.')]
final class CreateUserCommand extends Command
{
    public function __construct(
        private readonly UserManager $users,
        private readonly ?TranslatorInterface $translator = null,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('email', InputArgument::REQUIRED, 'User email.')
            ->addArgument('password', InputArgument::REQUIRED, 'Plain password.')
            ->addOption('display-name', null, InputOption::VALUE_REQUIRED, 'Optional display name.')
            ->addOption('admin', null, InputOption::VALUE_NONE, 'Make the user an admin of the suite (every product, users and settings).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $admin = (bool) $input->getOption('admin');
        $displayName = $input->getOption('display-name');
        $email = $input->getArgument('email');
        $password = $input->getArgument('password');

        try {
            $user = $this->users->create(
                email: \is_string($email) ? $email : '',
                plainPassword: \is_string($password) ? $password : '',
                displayName: \is_string($displayName) && '' !== $displayName ? $displayName : null,
                suiteAdmin: $admin,
                access: $admin ? [] : [SuiteUserMigrator::PRODUCT => AccessLevel::Viewer],
            );
        } catch (UserRuleException $exception) {
            $io->error(null !== $this->translator ? $this->translator->trans($exception->getMessage(), [], 'switchyard', 'en') : $exception->getMessage());

            return Command::FAILURE;
        }

        $io->success(\sprintf('User "%s" created in the Switchyard suite (%s).', $user->email, $admin ? 'suite admin' : 'viewer of Fluxx'));
        $io->note('fluxx:user:create is kept for Fluxx 1.x scripts; switchyard:user:create has every option.');

        return Command::SUCCESS;
    }
}
