<?php

declare(strict_types=1);

namespace Fluxx\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Fluxx\Entity\WorkflowRun;
use Fluxx\Entity\WorkflowStepRun;
use Switchyard\Kit\Schema\DbalSchemaProvider;
use Switchyard\Kit\Schema\UpgradeStep;

/**
 * Fluxx's tables for `switchyard:setup` and `fluxx:setup`: Doctrine ORM's SchemaTool reads them from
 * Fluxx's entities only, on the connection of the entity manager that maps them. Other tables of that
 * database are never touched, and a table Fluxx no longer maps is never dropped.
 */
final class FluxxSchema extends DbalSchemaProvider
{
    private readonly EntityManagerInterface $entityManager;

    public function __construct(ManagerRegistry $registry)
    {
        $entityManager = $registry->getManagerForClass(WorkflowRun::class);
        if (!$entityManager instanceof EntityManagerInterface) {
            throw new \LogicException('No Doctrine entity manager maps Fluxx\'s entities: check the doctrine.orm configuration (and fluxx.entity_manager).');
        }

        $this->entityManager = $entityManager;
        parent::__construct($entityManager->getConnection());
    }

    public function product(): string
    {
        return 'fluxx';
    }

    protected function schema(): Schema
    {
        $metadata = array_values(array_filter(
            $this->entityManager->getMetadataFactory()->getAllMetadata(),
            static fn (ClassMetadata $class): bool => str_starts_with($class->getName(), 'Fluxx\\Entity\\'),
        ));

        return new SchemaTool($this->entityManager)->getSchemaFromMetadata($metadata);
    }

    protected function upgradeSteps(): array
    {
        $stepRuns = $this->entityManager->getClassMetadata(WorkflowStepRun::class)->getTableName();

        return [
            // The unique slot of a step run. The key is filled before the index: step runs a race already
            // recorded twice keep their history under a key of their own (-1 - id, below every iteration and
            // the -1 of steps outside a loop), only the latest, the one Fluxx reads, taking the slot.
            new UpgradeStep('2.0.1-step-run-slot', [$stepRuns], static fn (Connection $connection): array => [
                ...self::loopColumns($connection, $stepRuns),
                \sprintf('ALTER TABLE %s ADD iteration_key INT DEFAULT %d NOT NULL', $stepRuns, WorkflowStepRun::NO_ITERATION),
                \sprintf('UPDATE %s SET iteration_key = iteration WHERE iteration IS NOT NULL', $stepRuns),
                \sprintf(
                    'UPDATE %1$s SET iteration_key = -1 - id WHERE id NOT IN (SELECT kept FROM (SELECT MAX(id) AS kept FROM %1$s GROUP BY workflow_run_id, step_name, iteration_key) latest)',
                    $stepRuns,
                ),
                // Named as TablePrefixListener names WorkflowStepRun::SLOT_CONSTRAINT under another prefix.
                \sprintf('CREATE UNIQUE INDEX uniq_%1$s_slot ON %1$s (workflow_run_id, step_name, iteration_key)', $stepRuns),
            ]),
        ];
    }

    /**
     * The step run columns and index Fluxx 1.22 added for loops and polling steps, when the table is older
     * (a host coming from 1.21 or before, which never applied upgrade-1.22.0-postgresql.sql): the slot reads
     * `iteration`, and the comparison leaves this table to the step.
     *
     * @return list<string>
     */
    private static function loopColumns(Connection $connection, string $stepRuns): array
    {
        $table = $connection->createSchemaManager()->introspectTable($stepRuns);
        $platform = $connection->getDatabasePlatform();
        $columns = [
            'iteration' => $platform->getIntegerTypeDeclarationSQL([]).' DEFAULT NULL',
            'loop_cursor' => $platform->getJsonTypeDeclarationSQL([]).' DEFAULT NULL',
            'poll_attempts' => $platform->getIntegerTypeDeclarationSQL([]).' DEFAULT 0 NOT NULL',
            'poll_started_at' => $platform->getDateTimeTypeDeclarationSQL([]).' DEFAULT NULL',
            'poll_message' => $platform->getClobTypeDeclarationSQL([]).' DEFAULT NULL',
        ];

        $statements = [];
        foreach ($columns as $column => $declaration) {
            if (!$table->hasColumn($column)) {
                $statements[] = \sprintf('ALTER TABLE %s ADD %s %s', $stepRuns, $column, $declaration);
            }
        }

        $index = \sprintf('idx_%s_iteration', $stepRuns);
        if (!$table->hasIndex($index)) {
            $statements[] = \sprintf('CREATE INDEX %1$s ON %2$s (workflow_run_id, step_name, iteration)', $index, $stepRuns);
        }

        return $statements;
    }
}
