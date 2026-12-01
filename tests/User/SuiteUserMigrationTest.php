<?php

declare(strict_types=1);

namespace Fluxx\Tests\User;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Fluxx\User\SuiteUserMigrator;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Switchyard\Kit\User\AccessLevel;
use Switchyard\Kit\User\User as SuiteUser;
use Switchyard\Kit\User\UserManager;
use Switchyard\Kit\User\UserStore;
use Symfony\Component\PasswordHasher\Hasher\PasswordHasherFactory;

final class SuiteUserMigrationTest extends TestCase
{
    private Connection $connection;
    private UserManager $users;

    protected function setUp(): void
    {
        if (!\extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('Requires pdo_sqlite.');
        }

        $this->connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->users = new UserManager(new UserStore($this->connection), new PasswordHasherFactory([]));
    }

    #[Test]
    public function aFluxxAdminBecomesASuiteAdminAndAnyOtherUserAViewerOfFluxxWithTheirPassword(): void
    {
        $this->legacyTable([
            ['Ops@Example.com', '["ROLE_USER","ROLE_ADMIN"]', '$2y$13$adminhash', 'Ops', 1, '2024-03-04 05:06:07'],
            ['anna@example.com', '["ROLE_USER","ROLE_FLUXX_USER"]', '$2y$13$annahash', null, 0, '2025-01-02 03:04:05'],
        ]);

        $result = $this->migrator()->migrateAll();

        self::assertSame(['ops@example.com', 'anna@example.com'], $result['copied']);
        self::assertSame([], $result['skipped']);

        $suiteAdmin = $this->users->findByEmail('ops@example.com');
        self::assertInstanceOf(SuiteUser::class, $suiteAdmin);
        self::assertTrue($suiteAdmin->suiteAdmin);
        self::assertSame('$2y$13$adminhash', $suiteAdmin->password);
        self::assertSame('Ops', $suiteAdmin->displayName);
        self::assertTrue($suiteAdmin->enabled);
        self::assertSame('2024-03-04', $suiteAdmin->createdAt->format('Y-m-d'));

        $suiteViewer = $this->users->findByEmail('anna@example.com');
        self::assertInstanceOf(SuiteUser::class, $suiteViewer);
        self::assertFalse($suiteViewer->suiteAdmin);
        self::assertSame(AccessLevel::Viewer, $suiteViewer->accessTo('fluxx'));
        self::assertSame('$2y$13$annahash', $suiteViewer->password);
        self::assertFalse($suiteViewer->enabled);
    }

    #[Test]
    public function aUserTheSuiteAlreadyKnowsIsLeftAsItIs(): void
    {
        $this->users->setup();
        $this->users->import('ops@example.com', '$2y$13$suitehash', access: ['fluxx' => AccessLevel::Operator]);
        $this->legacyTable([['ops@example.com', '["ROLE_USER","ROLE_ADMIN"]', '$2y$13$fluxxhash', null, 1, '2024-03-04 05:06:07']]);

        $result = $this->migrator()->migrateAll();

        self::assertSame([], $result['copied']);
        self::assertSame(['ops@example.com'], $result['skipped']);
        $kept = $this->users->findByEmail('ops@example.com');
        self::assertInstanceOf(SuiteUser::class, $kept);
        self::assertSame('$2y$13$suitehash', $kept->password);
        self::assertFalse($kept->suiteAdmin);
    }

    #[Test]
    public function theLegacyTableIsDroppedOnlyWhenAsked(): void
    {
        $migrator = $this->migrator();
        self::assertFalse($migrator->hasLegacyTable());
        self::assertSame(['copied' => [], 'skipped' => []], $migrator->migrateAll(), 'nothing to do without the table');

        $this->legacyTable([['anna@example.com', '[]', '$2y$13$annahash', null, 1, '2025-01-02 03:04:05']]);
        $migrator->migrateAll();
        self::assertTrue($migrator->hasLegacyTable());

        $migrator->dropLegacyTable();
        self::assertFalse($migrator->hasLegacyTable());
        self::assertNotNull($this->users->findByEmail('anna@example.com'));
    }

    #[Test]
    public function theSchemaFilterOfTheApplicationDoesNotHideTheLegacyTable(): void
    {
        // As on a host coming from 1.x: switchyard:setup has created the suite's users already.
        $this->users->setup();
        $this->legacyTable([['anna@example.com', '[]', '$2y$13$annahash', null, 1, '2025-01-02 03:04:05']]);
        $configuration = $this->connection->getConfiguration();
        $filter = static fn (string $table): bool => 1 === preg_match('~^(?!(switchyard|fluxx)_)~', $table);
        $configuration->setSchemaAssetsFilter($filter);
        $migrator = $this->migrator();

        self::assertTrue($migrator->hasLegacyTable());
        self::assertSame(['anna@example.com'], $migrator->migrateAll()['copied']);

        $migrator->dropLegacyTable();
        self::assertSame($filter, $configuration->getSchemaAssetsFilter(), 'The application\'s filter is given back.');

        $configuration->setSchemaAssetsFilter(static fn (): bool => true);
        self::assertFalse($this->connection->createSchemaManager()->tablesExist([SuiteUserMigrator::LEGACY_TABLE]));
    }

    private function migrator(): SuiteUserMigrator
    {
        return new SuiteUserMigrator($this->connection, $this->users);
    }

    /**
     * The Fluxx 1.x table, as its last mapping created it.
     *
     * @param list<array{string, string, string, ?string, int, string}> $rows
     */
    private function legacyTable(array $rows): void
    {
        $this->connection->executeStatement('CREATE TABLE fluxx_user (id INTEGER PRIMARY KEY AUTOINCREMENT, email VARCHAR(180) NOT NULL, roles CLOB NOT NULL, password VARCHAR(255) NOT NULL, display_name VARCHAR(180) DEFAULT NULL, enabled BOOLEAN DEFAULT 1 NOT NULL, created_at DATETIME NOT NULL)');

        foreach ($rows as [$email, $roles, $password, $name, $enabled, $createdAt]) {
            $this->connection->insert('fluxx_user', ['email' => $email, 'roles' => $roles, 'password' => $password, 'display_name' => $name, 'enabled' => $enabled, 'created_at' => $createdAt]);
        }
    }
}
