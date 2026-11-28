<?php

declare(strict_types=1);

namespace Fluxx\Tests\User;

use Doctrine\DBAL\DriverManager;
use Doctrine\Persistence\ObjectRepository;
use Fluxx\Entity\User as FluxxUser;
use Fluxx\User\MigratingUserProvider;
use Fluxx\User\SuiteUserMigrator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Switchyard\Kit\User\AccessLevel;
use Switchyard\Kit\User\User as SuiteUser;
use Switchyard\Kit\User\UserManager;
use Switchyard\Kit\User\UserProvider;
use Switchyard\Kit\User\UserStore;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactory;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;

final class SuiteUserMigrationTest extends TestCase
{
    private UserStore $store;

    protected function setUp(): void
    {
        if (!\extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('Requires pdo_sqlite.');
        }

        $this->store = new UserStore(DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]));
    }

    #[Test]
    public function aFluxxAdminBecomesASuiteAdminAndAnyOtherUserAViewerOfFluxxWithTheirPassword(): void
    {
        $admin = new FluxxUser('Ops@Example.com', '$2y$13$adminhash', ['ROLE_USER', 'ROLE_ADMIN'], 'Ops');
        $viewer = new FluxxUser('anna@example.com', '$2y$13$annahash', ['ROLE_USER', 'ROLE_FLUXX_USER']);
        $viewer->disable();

        $result = $this->migrator([$admin, $viewer])->migrateAll();

        self::assertSame(['ops@example.com', 'anna@example.com'], $result['copied']);
        self::assertSame([], $result['skipped']);

        $suiteAdmin = $this->store->findByEmail('ops@example.com');
        self::assertInstanceOf(SuiteUser::class, $suiteAdmin);
        self::assertTrue($suiteAdmin->suiteAdmin);
        self::assertSame('$2y$13$adminhash', $suiteAdmin->password);
        self::assertSame('Ops', $suiteAdmin->displayName);
        self::assertTrue($suiteAdmin->enabled);

        $suiteViewer = $this->store->findByEmail('anna@example.com');
        self::assertInstanceOf(SuiteUser::class, $suiteViewer);
        self::assertFalse($suiteViewer->suiteAdmin);
        self::assertSame(AccessLevel::Viewer, $suiteViewer->accessTo('fluxx'));
        self::assertSame('$2y$13$annahash', $suiteViewer->password);
        self::assertFalse($suiteViewer->enabled);
    }

    #[Test]
    public function aUserTheSuiteAlreadyKnowsIsLeftAsItIs(): void
    {
        $this->store->setup();
        $this->store->insert(new SuiteUser(null, 'ops@example.com', '$2y$13$suitehash', access: ['fluxx' => AccessLevel::Operator]));

        $result = $this->migrator([new FluxxUser('ops@example.com', '$2y$13$fluxxhash', ['ROLE_USER', 'ROLE_ADMIN'])])->migrateAll();

        self::assertSame([], $result['copied']);
        self::assertSame(['ops@example.com'], $result['skipped']);
        $kept = $this->store->findByEmail('ops@example.com');
        self::assertInstanceOf(SuiteUser::class, $kept);
        self::assertSame('$2y$13$suitehash', $kept->password);
        self::assertFalse($kept->suiteAdmin);
    }

    #[Test]
    public function theFluxxProviderCopiesAFluxxUserOnTheirFirstSignInOnly(): void
    {
        $provider = new MigratingUserProvider(
            new UserProvider($this->store, []),
            $this->migrator([new FluxxUser('anna@example.com', '$2y$13$annahash', ['ROLE_USER'])]),
        );

        $user = $provider->loadUserByIdentifier('anna@example.com');

        self::assertInstanceOf(SuiteUser::class, $user);
        self::assertSame('$2y$13$annahash', $user->getPassword());
        self::assertContains('ROLE_FLUXX_VIEWER', $user->getRoles());
        self::assertNotNull($this->store->findByEmail('anna@example.com'));

        $this->expectException(UserNotFoundException::class);
        $provider->loadUserByIdentifier('nobody@example.com');
    }

    /**
     * @param list<FluxxUser> $users
     */
    private function migrator(array $users): SuiteUserMigrator
    {
        return new SuiteUserMigrator(new InMemoryFluxxUsers($users), new UserManager($this->store, new PasswordHasherFactory([])));
    }
}

/**
 * @implements ObjectRepository<FluxxUser>
 */
final readonly class InMemoryFluxxUsers implements ObjectRepository
{
    /**
     * @param list<FluxxUser> $users
     */
    public function __construct(private array $users)
    {
    }

    public function find(mixed $id): ?object
    {
        return null;
    }

    public function findAll(): array
    {
        return $this->users;
    }

    public function findBy(array $criteria, ?array $orderBy = null, ?int $limit = null, ?int $offset = null): array
    {
        return array_values(array_filter($this->users, static fn (FluxxUser $user): bool => !isset($criteria['email']) || $user->email() === $criteria['email']));
    }

    /**
     * @param array<string, mixed>       $criteria
     * @param array<string, string>|null $orderBy
     */
    public function findOneBy(array $criteria, ?array $orderBy = null): ?object
    {
        return $this->findBy($criteria)[0] ?? null;
    }

    public function getClassName(): string
    {
        return FluxxUser::class;
    }
}
