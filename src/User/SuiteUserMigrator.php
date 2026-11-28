<?php

declare(strict_types=1);

namespace Fluxx\User;

use Doctrine\Persistence\ObjectRepository;
use Fluxx\Entity\User as FluxxUser;
use Switchyard\Kit\User\AccessLevel;
use Switchyard\Kit\User\UserManager;
use Switchyard\Kit\User\UserRuleException;

/**
 * Copies Fluxx 1.x users into the Switchyard suite's users, password hashes included.
 *
 * A Fluxx admin (ROLE_ADMIN) becomes a suite admin; any other user becomes a viewer of Fluxx. Users the
 * suite already knows (same email) are left as they are.
 */
final readonly class SuiteUserMigrator
{
    public const string PRODUCT = 'fluxx';

    /**
     * @param ObjectRepository<FluxxUser> $legacyUsers
     */
    public function __construct(
        private ObjectRepository $legacyUsers,
        private UserManager $suiteUsers,
    ) {
    }

    /**
     * @return array{copied: list<string>, skipped: list<string>}
     */
    public function migrateAll(): array
    {
        $this->ensureSuiteTable();
        $copied = [];
        $skipped = [];

        foreach ($this->legacyUsers->findBy([], ['id' => 'ASC']) as $user) {
            if ($this->copy($user)) {
                $copied[] = $user->email();
            } else {
                $skipped[] = $user->email();
            }
        }

        return ['copied' => $copied, 'skipped' => $skipped];
    }

    /**
     * Copies the Fluxx user with this email, if there is one and the suite does not know it yet.
     */
    public function migrateOne(string $email): bool
    {
        $user = $this->legacyUsers->findOneBy(['email' => mb_strtolower(trim($email))]);

        if (!$user instanceof FluxxUser) {
            return false;
        }

        $this->ensureSuiteTable();

        return $this->copy($user);
    }

    private function copy(FluxxUser $user): bool
    {
        $admin = \in_array('ROLE_ADMIN', $user->getRoles(), true);

        try {
            return null !== $this->suiteUsers->import(
                email: $user->email(),
                passwordHash: $user->getPassword(),
                displayName: $user->displayName(),
                suiteAdmin: $admin,
                access: $admin ? [] : [self::PRODUCT => AccessLevel::Viewer],
                enabled: $user->enabled(),
                createdAt: $user->createdAt(),
            );
        } catch (UserRuleException) {
            return false;
        }
    }

    public function ensureSuiteTable(): void
    {
        $this->suiteUsers->setup();
    }
}
