<?php

declare(strict_types=1);

namespace Fluxx\User;

use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\PasswordUpgraderInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/**
 * The `fluxx_users` provider since Fluxx 2.1: the Switchyard suite's users, with each Fluxx 1.x user copied
 * into them the first time they sign in, so hosts keep their firewall configuration and nobody resets a
 * password.
 *
 * @implements UserProviderInterface<UserInterface>
 */
final readonly class MigratingUserProvider implements UserProviderInterface, PasswordUpgraderInterface
{
    /**
     * @param UserProviderInterface<UserInterface> $suiteUsers
     */
    public function __construct(
        private UserProviderInterface $suiteUsers,
        private SuiteUserMigrator $migrator,
    ) {
    }

    public function loadUserByIdentifier(string $identifier): UserInterface
    {
        // A host upgraded from Fluxx 2.0 may sign in before creating the suite's table.
        $this->migrator->ensureSuiteTable();

        try {
            return $this->suiteUsers->loadUserByIdentifier($identifier);
        } catch (UserNotFoundException $exception) {
            if (!$this->migrator->migrateOne($identifier)) {
                throw $exception;
            }
        }

        return $this->suiteUsers->loadUserByIdentifier($identifier);
    }

    public function refreshUser(UserInterface $user): UserInterface
    {
        return $this->suiteUsers->refreshUser($user);
    }

    public function supportsClass(string $class): bool
    {
        return $this->suiteUsers->supportsClass($class);
    }

    public function upgradePassword(PasswordAuthenticatedUserInterface $user, string $newHashedPassword): void
    {
        if ($this->suiteUsers instanceof PasswordUpgraderInterface) {
            $this->suiteUsers->upgradePassword($user, $newHashedPassword);
        }
    }
}
