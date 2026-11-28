<?php

declare(strict_types=1);

namespace Fluxx\Switchyard;

use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Fluxx\Entity\Enum\WorkflowRunStatus;
use Fluxx\Entity\WorkflowRun;
use Psr\EventDispatcher\EventDispatcherInterface;
use Switchyard\Contracts\Reference\ObjectReference;
use Switchyard\Contracts\Signal\SignalEvent;

/**
 * Dispatches a SignalEvent when a run ends failed or partially failed, once the change is saved. Nobody
 * listens unless an alerting product (Flagman) is installed.
 */
final class RunSignals
{
    private const array TYPES = [
        WorkflowRunStatus::Failed->value => FluxxAlertTypes::RUN_FAILED,
        WorkflowRunStatus::PartiallyFailed->value => FluxxAlertTypes::RUN_PARTIALLY_FAILED,
    ];

    /** @var list<SignalEvent> */
    private array $pending = [];

    public function __construct(private readonly EventDispatcherInterface $events)
    {
    }

    public function postUpdate(PostUpdateEventArgs $args): void
    {
        $run = $args->getObject();

        if (!$run instanceof WorkflowRun || !isset(self::TYPES[$run->status()->value])) {
            return;
        }

        $change = $args->getObjectManager()->getUnitOfWork()->getEntityChangeSet($run)['status'] ?? null;

        if (null === $change) {
            return;
        }

        $this->pending[] = new SignalEvent(
            self::TYPES[$run->status()->value],
            new ObjectReference('fluxx', 'workflow', $run->workflowName()),
            self::message($run),
            ['workflow' => $run->workflowName(), 'trigger' => $run->trigger(), 'run' => $run->runId()],
            $run->finishedAt(),
        );
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        $pending = $this->pending;
        $this->pending = [];

        foreach ($pending as $signal) {
            $this->events->dispatch($signal);
        }
    }

    private static function message(WorkflowRun $run): string
    {
        $error = trim(strtok((string) $run->errorMessage(), "\n") ?: '');

        return \sprintf('Run %s of %s %s%s', $run->runId(), $run->workflowName(), WorkflowRunStatus::Failed === $run->status() ? 'failed' : 'partially failed', '' === $error ? '' : ': '.mb_substr($error, 0, 200));
    }
}
