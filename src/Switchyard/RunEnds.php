<?php

declare(strict_types=1);

namespace Fluxx\Switchyard;

use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Fluxx\Entity\WorkflowRun;
use Psr\EventDispatcher\EventDispatcherInterface;
use Switchyard\Contracts\Reference\ObjectReference;
use Switchyard\Contracts\Schedule\TargetFinished;

/**
 * Dispatches a TargetFinished when a run ends (completed, failed or cancelled), once the change is saved, so a
 * scheduler that started it (Headway) ends its own run at once instead of on its next poll.
 */
final class RunEnds
{
    /** @var array<string, TargetFinished> per run, the last end seen before the flush */
    private array $pending = [];

    public function __construct(private readonly EventDispatcherInterface $events)
    {
    }

    public function postUpdate(PostUpdateEventArgs $args): void
    {
        $run = $args->getObject();

        if (!$run instanceof WorkflowRun || !isset($args->getObjectManager()->getUnitOfWork()->getEntityChangeSet($run)['status'])) {
            return;
        }

        $status = FluxxSchedulableTargets::targetStatus($run->status());
        if ($status->isFinished()) {
            $this->pending[$run->runId()] = new TargetFinished(new ObjectReference('fluxx', 'run', $run->runId()), $status);
        } else {
            unset($this->pending[$run->runId()]);
        }
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        $pending = $this->pending;
        $this->pending = [];

        foreach ($pending as $finished) {
            $this->events->dispatch($finished);
        }
    }
}
