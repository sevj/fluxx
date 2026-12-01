<?php

declare(strict_types=1);

namespace Fluxx\User;

use Doctrine\DBAL\Connection;
use Switchyard\Kit\User\AccessLevel;
use Switchyard\Kit\User\UserManager;
use Switchyard\Kit\User\UserRuleException;

/**
 * Copies the users of a Fluxx 1.x database (table `fluxx_user`) into the Switchyard suite's users,
 * password hashes included, then drops that table when asked.
 *
 * A Fluxx admin (ROLE_ADMIN) becomes a suite admin; any other user becomes a viewer of Fluxx. Users the
 * suite already knows (same email) are left as they are. The table is read with SQL: Fluxx no longer maps it.
 */
final readonly class SuiteUserMigrator
{
    public const string PRODUCT = 'fluxx';
    public const string LEGACY_TABLE = 'fluxx_user';

    public function __construct(
        private Connection $connection,
        private UserManager $suiteUsers,
    ) {
    }

    public function hasLegacyTable(): bool
    {
        return $this->unfiltered($this->legacyTableExists(...));
    }

    /**
     * @return array{copied: list<string>, skipped: list<string>}
     */
    public function migrateAll(): array
    {
        return $this->unfiltered(function (): array {
            $copied = [];
            $skipped = [];

            if (!$this->legacyTableExists()) {
                return ['copied' => $copied, 'skipped' => $skipped];
            }

            $this->suiteUsers->setup();

            foreach ($this->connection->fetchAllAssociative(\sprintf('SELECT * FROM %s ORDER BY id', self::LEGACY_TABLE)) as $row) {
                $email = mb_strtolower(trim(self::text($row['email'] ?? null)));

                if ($this->copy($email, $row)) {
                    $copied[] = $email;
                } else {
                    $skipped[] = $email;
                }
            }

            return ['copied' => $copied, 'skipped' => $skipped];
        });
    }

    public function dropLegacyTable(): void
    {
        $this->unfiltered(function (): void {
            if ($this->legacyTableExists()) {
                $this->connection->createSchemaManager()->dropTable(self::LEGACY_TABLE);
            }
        });
    }

    private function legacyTableExists(): bool
    {
        return $this->connection->createSchemaManager()->tablesExist([self::LEGACY_TABLE]);
    }

    /**
     * @param array<string, mixed> $row
     */
    private function copy(string $email, array $row): bool
    {
        $roles = json_decode(self::text($row['roles'] ?? null), true);
        $admin = \is_array($roles) && \in_array('ROLE_ADMIN', $roles, true);
        $createdAt = \is_string($row['created_at'] ?? null) ? new \DateTimeImmutable($row['created_at']) : null;
        $name = $row['display_name'] ?? null;

        try {
            return null !== $this->suiteUsers->import(
                email: $email,
                passwordHash: self::text($row['password'] ?? null),
                displayName: \is_string($name) ? $name : null,
                suiteAdmin: $admin,
                access: $admin ? [] : [self::PRODUCT => AccessLevel::Viewer],
                enabled: (bool) ($row['enabled'] ?? true),
                createdAt: $createdAt,
            );
        } catch (UserRuleException) {
            return false;
        }
    }

    /**
     * Without the application's schema assets filter (`doctrine.dbal.schema_filter`): the filter Switchyard
     * suggests keeps `fluxx_*` and `switchyard_*` out of `doctrine:migrations:diff`, and would hide
     * `fluxx_user` here (no user copied, nothing said) and `switchyard_user` from the suite's user store
     * (which would create it again).
     *
     * @template T
     *
     * @param \Closure(): T $work
     *
     * @return T
     */
    private function unfiltered(\Closure $work): mixed
    {
        $configuration = $this->connection->getConfiguration();
        $filter = $configuration->getSchemaAssetsFilter();
        $configuration->setSchemaAssetsFilter(static fn (): bool => true);

        try {
            return $work();
        } finally {
            $configuration->setSchemaAssetsFilter($filter);
        }
    }

    private static function text(mixed $value): string
    {
        return \is_string($value) ? $value : '';
    }
}
