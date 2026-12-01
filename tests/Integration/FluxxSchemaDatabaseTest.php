<?php

declare(strict_types=1);

namespace Fluxx\Tests\Integration;

use Doctrine\Common\EventManager;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Events;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\Persistence\ManagerRegistry;
use Fluxx\Entity\WorkflowRun;
use Fluxx\Entity\WorkflowStepRun;
use Fluxx\Persistence\FluxxSchema;
use Fluxx\Persistence\FluxxTables;
use Fluxx\Persistence\TablePrefixListener;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Fluxx's tables through switchyard-kit's schema provider. Runs against SQLite by default; set
 * FLUXX_TEST_DATABASE_URL to use another database: its Fluxx tables are dropped, so point it at a
 * throwaway one.
 */
final class FluxxSchemaDatabaseTest extends TestCase
{
    private const array TABLES = ['setting', 'workflow_run', 'workflow_step_run', 'workflow_loop_run', 'workflow_run_report', 'workflow_payload', 'workflow_payload_content', 'workflow_execution_lock', 'runtime_worker_state'];

    private Connection $connection;

    protected function setUp(): void
    {
        $url = getenv('FLUXX_TEST_DATABASE_URL') ?: null;

        if (null === $url && !\extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('Requires pdo_sqlite or FLUXX_TEST_DATABASE_URL.');
        }

        $this->connection = DriverManager::getConnection(
            null !== $url
                ? (new DsnParser(['postgresql' => 'pdo_pgsql', 'mysql' => 'pdo_mysql']))->parse($url)
                : ['driver' => 'pdo_sqlite', 'memory' => true],
        );
        $this->dropTables();
    }

    protected function tearDown(): void
    {
        $this->dropTables();
        $this->connection->close();
    }

    #[Test]
    public function aFreshInstallCreatesFluxxsTablesAndThenHasNothingLeft(): void
    {
        $schema = $this->schema();

        self::assertSame(array_map(static fn (string $table): string => 'fluxx_'.$table, self::sorted()), $this->sortedTables($schema->tables()));
        self::assertNotSame([], $schema->pendingSql());

        $schema->apply();

        self::assertTrue($this->connection->createSchemaManager()->tablesExist(['fluxx_workflow_run', 'fluxx_workflow_step_run']));
        self::assertSame([], $this->schema()->pendingSql(), 'The comparison is stable once the tables exist.');
    }

    #[Test]
    public function itLeavesOtherTablesAlone(): void
    {
        $this->connection->executeStatement('CREATE TABLE host_orders (id INTEGER NOT NULL, PRIMARY KEY (id))');

        try {
            $this->schema()->apply();
            $sql = implode("\n", $this->schema()->pendingSql());

            self::assertTrue($this->connection->createSchemaManager()->tablesExist(['host_orders']));
            self::assertStringNotContainsString('host_orders', $sql);
        } finally {
            $this->connection->executeStatement('DROP TABLE host_orders');
        }
    }

    #[Test]
    public function datesAreWrittenAndReadInUtcWhateverPhpsZone(): void
    {
        $this->schema()->apply();
        $zone = date_default_timezone_get();
        date_default_timezone_set('Europe/Paris');

        try {
            $entityManager = $this->entityManager();
            $run = new WorkflowRun(runId: 'run-utc', workflowName: 'contacts', sourceSystem: 'crm', targetSystem: 'erp', trigger: 'manual');
            // 10:00 in Paris in November is 09:00 UTC.
            $run->markRunning(new \DateTimeImmutable('2026-11-30 10:00:00'));
            $entityManager->persist($run);
            $entityManager->flush();

            $stored = $this->connection->fetchOne("SELECT started_at FROM fluxx_workflow_run WHERE run_id = 'run-utc'");
            self::assertIsString($stored);
            self::assertSame('2026-11-30 09:00:00', substr($stored, 0, 19));

            $entityManager->clear();
            $read = $entityManager->createQuery('SELECT run FROM '.WorkflowRun::class.' run WHERE run.runId = :runId')
                ->setParameter('runId', 'run-utc')
                ->getOneOrNullResult();
            self::assertInstanceOf(WorkflowRun::class, $read);
            self::assertSame('2026-11-30T09:00:00+00:00', $read->startedAt()?->format(\DATE_ATOM));
        } finally {
            date_default_timezone_set($zone);
        }
    }

    #[Test]
    public function aPrefixRenamesTheTablesAndTheirIndexes(): void
    {
        $schema = $this->schema('ops_');

        self::assertSame(array_map(static fn (string $table): string => 'ops_'.$table, self::sorted()), $this->sortedTables($schema->tables()));
        $sql = implode("\n", $schema->pendingSql());
        self::assertStringContainsString('uniq_ops_workflow_run_run_id', $sql);
        self::assertStringNotContainsString('fluxx_', $sql);

        $schema->apply();
        self::assertSame([], $this->schema('ops_')->pendingSql());
        self::assertSame('ops_workflow_payload', new FluxxTables('ops_')->name('workflow_payload'));
    }

    #[Test]
    public function upgradingFrom200GivesEveryStepRunASlotAndKeepsTheLatestOfADuplicate(): void
    {
        $this->schema('ops_')->apply();
        $this->connection->executeStatement('DROP INDEX uniq_ops_workflow_step_run_slot'.($this->isMysql() ? ' ON ops_workflow_step_run' : ''));

        // Step runs as 2.0.0 could record them, a race having recorded "join" and the second "map" twice.
        $entityManager = $this->entityManager('ops_');
        $run = new WorkflowRun('run-1', 'orders', 'ERP', 'CRM', 'manual');
        $entityManager->persist($run);
        $rows = [['join', null], ['join', null], ['map', 1], ['map', 2], ['map', 2], ['open', null]];
        $stepRuns = [];
        foreach ($rows as [$step, $iteration]) {
            $entityManager->persist($stepRuns[] = new WorkflowStepRun($run, 'transform', $step, 1, iteration: $iteration));
        }
        $entityManager->flush();
        $ids = array_map(static fn (WorkflowStepRun $stepRun): int => (int) $stepRun->id(), $stepRuns);
        $this->connection->executeStatement('ALTER TABLE ops_workflow_step_run DROP COLUMN iteration_key');
        $this->connection->executeStatement("DELETE FROM switchyard_schema_version WHERE step = '2.0.1-step-run-slot'");

        $this->schema('ops_')->apply();

        $keys = array_map(
            fn (int $id): int => self::integer($this->connection->fetchOne('SELECT iteration_key FROM ops_workflow_step_run WHERE id = ?', [$id])),
            $ids,
        );
        self::assertSame([-1 - $ids[0], -1, 1, -1 - $ids[3], 2, -1], $keys, 'The latest step run of each slot takes it, the older keep their history.');
        self::assertSame([], $this->schema('ops_')->pendingSql(), 'The upgraded table matches the entities.');

        $this->expectException(UniqueConstraintViolationException::class);
        $this->connection->executeStatement(
            'UPDATE ops_workflow_step_run SET iteration_key = -1 WHERE id = ?',
            [$ids[0]],
        );
    }

    #[Test]
    public function upgradingFrom121AddsTheLoopColumnsBeforeTheSlot(): void
    {
        $ids = $this->stepRunsOf121();

        $this->schema('ops_')->apply();

        $this->assertUpgradedFrom121($ids);
    }

    #[Test]
    public function theDumpedSqlUpgradesFrom121InOneGo(): void
    {
        $ids = $this->stepRunsOf121();

        foreach ($this->schema('ops_')->pendingSql() as $statement) {
            $this->connection->executeStatement($statement);
        }

        $this->assertUpgradedFrom121($ids);
    }

    /**
     * Step runs as Fluxx 1.21 recorded them, "join" twice by a race, in a table without the columns and the
     * loop run table 1.22 added nor the slot of 2.0.1.
     *
     * @return list<int>
     */
    private function stepRunsOf121(): array
    {
        $this->schema('ops_')->apply();
        $on = $this->isMysql() ? ' ON ops_workflow_step_run' : '';
        $this->connection->executeStatement('DROP INDEX uniq_ops_workflow_step_run_slot'.$on);

        $entityManager = $this->entityManager('ops_');
        $run = new WorkflowRun('run-1', 'orders', 'ERP', 'CRM', 'manual');
        $entityManager->persist($run);
        $stepRuns = [];
        foreach (['join', 'join', 'open'] as $step) {
            $entityManager->persist($stepRuns[] = new WorkflowStepRun($run, 'transform', $step, 1));
        }
        $entityManager->flush();

        $this->connection->executeStatement('DROP INDEX idx_ops_workflow_step_run_iteration'.$on);
        foreach (['iteration_key', 'iteration', 'loop_cursor', 'poll_attempts', 'poll_started_at', 'poll_message'] as $column) {
            $this->connection->executeStatement('ALTER TABLE ops_workflow_step_run DROP COLUMN '.$column);
        }
        $this->connection->executeStatement('DROP TABLE ops_workflow_loop_run');
        $this->connection->executeStatement('DROP TABLE switchyard_schema_version');

        return array_map(static fn (WorkflowStepRun $stepRun): int => (int) $stepRun->id(), $stepRuns);
    }

    /**
     * @param list<int> $ids
     */
    private function assertUpgradedFrom121(array $ids): void
    {
        $keys = array_map(
            fn (int $id): int => self::integer($this->connection->fetchOne('SELECT iteration_key FROM ops_workflow_step_run WHERE id = ?', [$id])),
            $ids,
        );
        self::assertSame([-1 - $ids[0], -1, -1], $keys, 'The latest "join" takes the slot, the older keeps its history.');
        self::assertTrue($this->connection->createSchemaManager()->tablesExist(['ops_workflow_loop_run']));
        self::assertSame([], $this->schema('ops_')->pendingSql(), 'The upgraded tables match the entities.');
    }

    private static function integer(mixed $value): int
    {
        self::assertIsNumeric($value);

        return (int) $value;
    }

    private function isMysql(): bool
    {
        return $this->connection->getDatabasePlatform() instanceof AbstractMySQLPlatform;
    }

    private function schema(string $prefix = 'fluxx_'): FluxxSchema
    {
        $entityManager = $this->entityManager($prefix);
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($entityManager);

        return new FluxxSchema($registry);
    }

    private function entityManager(string $prefix = 'fluxx_'): EntityManager
    {
        $configuration = ORMSetup::createAttributeMetadataConfig([__DIR__.'/../../src/Entity'], true);
        $configuration->setNamingStrategy(new UnderscoreNamingStrategy(\CASE_LOWER));
        $configuration->enableNativeLazyObjects(true);

        $events = new EventManager();
        $events->addEventListener(Events::loadClassMetadata, new TablePrefixListener(new FluxxTables($prefix)));

        return new EntityManager($this->connection, $configuration, $events);
    }

    private function dropTables(): void
    {
        $manager = $this->connection->createSchemaManager();
        foreach (['fluxx_', 'ops_'] as $prefix) {
            // Children before parents, for the foreign keys.
            foreach (['workflow_payload', 'workflow_payload_content', 'workflow_run_report', 'workflow_loop_run', 'workflow_step_run', 'workflow_execution_lock', 'workflow_run', 'runtime_worker_state', 'setting'] as $table) {
                if ($manager->tablesExist([$prefix.$table])) {
                    $this->connection->executeStatement('DROP TABLE '.$prefix.$table);
                }
            }
        }
        if ($manager->tablesExist(['switchyard_schema_version'])) {
            $this->connection->executeStatement('DROP TABLE switchyard_schema_version');
        }
    }

    /**
     * @return list<string>
     */
    private static function sorted(): array
    {
        $tables = self::TABLES;
        sort($tables);

        return $tables;
    }

    /**
     * @param list<string> $tables
     *
     * @return list<string>
     */
    private function sortedTables(array $tables): array
    {
        sort($tables);

        return $tables;
    }
}
