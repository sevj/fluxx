<?php

declare(strict_types=1);

namespace Fluxx\Persistence;

use Doctrine\Bundle\DoctrineBundle\Attribute\AsDoctrineListener;
use Doctrine\ORM\Event\LoadClassMetadataEventArgs;
use Doctrine\ORM\Events;

/**
 * Gives Fluxx's entities the configured table prefix: the table, and the names of its indexes and unique
 * constraints, which carry the table's name. Other entities are left as they are.
 */
#[AsDoctrineListener(event: Events::loadClassMetadata)]
final readonly class TablePrefixListener
{
    public function __construct(private FluxxTables $tables)
    {
    }

    public function loadClassMetadata(LoadClassMetadataEventArgs $event): void
    {
        $metadata = $event->getClassMetadata();
        $prefix = $this->tables->prefix();

        if (FluxxTables::DEFAULT_PREFIX === $prefix || !str_starts_with($metadata->getName(), 'Fluxx\\Entity\\')) {
            return;
        }

        $table = $metadata->getTableName();
        if (str_starts_with($table, FluxxTables::DEFAULT_PREFIX)) {
            $metadata->setPrimaryTable(['name' => $prefix.substr($table, \strlen(FluxxTables::DEFAULT_PREFIX))]);
        }

        foreach (['indexes', 'uniqueConstraints'] as $kind) {
            if (!isset($metadata->table[$kind])) {
                continue;
            }
            $renamed = [];
            foreach ($metadata->table[$kind] as $name => $definition) {
                $renamed[str_replace('_'.FluxxTables::DEFAULT_PREFIX, '_'.$prefix, (string) $name)] = $definition;
            }
            $metadata->table[$kind] = $renamed;
        }
    }
}
