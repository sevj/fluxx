<?php

declare(strict_types=1);

namespace Fluxx\Runtime\WorkerState;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;

/**
 * Doctrine closes an entity manager when a flush fails, and a closed manager refuses every later write. In a
 * long-running worker that turns one failed message into a dead worker: the manager is reset once the message
 * has failed, so that the next ones, and the worker's own bookkeeping, work again.
 */
final readonly class EntityManagerReopener
{
    public function __construct(
        private ?ManagerRegistry $managerRegistry = null,
    ) {
    }

    public function reopenClosedManagers(): void
    {
        if (null === $this->managerRegistry) {
            return;
        }

        foreach ($this->managerRegistry->getManagers() as $name => $manager) {
            if ($manager instanceof EntityManagerInterface && !$manager->isOpen()) {
                $this->managerRegistry->resetManager($name);
            }
        }
    }
}
