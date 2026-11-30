<?php

declare(strict_types=1);

namespace Fluxx\Persistence;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Fluxx\Entity\WorkflowRun;
use Switchyard\Kit\Schema\DbalSchemaProvider;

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
}
