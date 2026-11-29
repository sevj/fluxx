<?php

declare(strict_types=1);

namespace Fluxx\Switchyard\Inbound;

use Doctrine\ORM\Event\PostFlushEventArgs;
use Doctrine\ORM\Event\PostUpdateEventArgs;
use Fluxx\Entity\Enum\WorkflowRunStatus;
use Fluxx\Entity\WorkflowRun;
use Fluxx\Workflow\SynchronizationRegistry;

/**
 * Settles the receptions a run read once its end is saved: handled when it completed, failed with its error
 * when it failed or partly failed (the ones a step rejected are failed already), given back when it was
 * cancelled. Only for the workflows that have a reading step.
 *
 * @internal
 */
final class InboundRunEnd
{
    private const array ENDS = [WorkflowRunStatus::Completed, WorkflowRunStatus::CompletedWithWarnings, WorkflowRunStatus::Failed, WorkflowRunStatus::PartiallyFailed, WorkflowRunStatus::Cancelled];

    /** @var list<array{string, ?bool, ?string}> run id, succeeded (null: cancelled), reason */
    private array $pending = [];

    /** @var array<string, bool> */
    private array $reads = [];

    public function __construct(
        private readonly InboundReceptions $receptions,
        private readonly SynchronizationRegistry $workflows,
    ) {
    }

    public function postUpdate(PostUpdateEventArgs $args): void
    {
        $run = $args->getObject();
        if (!$run instanceof WorkflowRun || !\in_array($run->status(), self::ENDS, true) || !$this->reads($run->workflowName())) {
            return;
        }
        if (null === ($args->getObjectManager()->getUnitOfWork()->getEntityChangeSet($run)['status'] ?? null)) {
            return;
        }

        $this->pending[] = match ($run->status()) {
            WorkflowRunStatus::Completed, WorkflowRunStatus::CompletedWithWarnings => [$run->runId(), true, null],
            WorkflowRunStatus::Cancelled => [$run->runId(), null, null],
            default => [$run->runId(), false, self::reason($run)],
        };
    }

    public function postFlush(PostFlushEventArgs $args): void
    {
        $pending = $this->pending;
        $this->pending = [];

        foreach ($pending as [$runId, $succeeded, $reason]) {
            if (null === $succeeded) {
                $this->receptions->release($runId);
            } else {
                $this->receptions->finish($runId, $succeeded, $reason);
            }
        }
    }

    private function reads(string $workflow): bool
    {
        if (!isset($this->reads[$workflow])) {
            $this->reads[$workflow] = false;
            if ($this->workflows->has($workflow)) {
                foreach ($this->workflows->get($workflow)->definition()->steps() as $step) {
                    if ($step->handler() instanceof InboundReceptionsStep) {
                        $this->reads[$workflow] = true;
                        break;
                    }
                }
            }
        }

        return $this->reads[$workflow];
    }

    private static function reason(WorkflowRun $run): string
    {
        $error = trim(strtok((string) $run->errorMessage(), "\n") ?: '');

        return \sprintf('Run %s of %s %s%s', $run->runId(), $run->workflowName(), WorkflowRunStatus::PartiallyFailed === $run->status() ? 'partially failed' : 'failed', '' === $error ? '' : ': '.mb_substr($error, 0, 200));
    }
}
