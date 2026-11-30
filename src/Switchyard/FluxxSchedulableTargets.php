<?php

declare(strict_types=1);

namespace Fluxx\Switchyard;

use Fluxx\Entity\Enum\WorkflowRunStatus;
use Fluxx\Repository\WorkflowRunLookupInterface;
use Fluxx\Workflow\FluxxEngineInterface;
use Fluxx\Workflow\SynchronizationRegistry;
use Switchyard\Contracts\Reference\ObjectReference;
use Switchyard\Contracts\Schedule\SchedulableTarget;
use Switchyard\Contracts\Schedule\SchedulableTargetProviderInterface;
use Switchyard\Contracts\Schedule\TargetStatus;

/**
 * Every workflow, as something a Switchyard product may start: Headway on a schedule, Tollbooth for what a
 * partner sent. A run it starts has the starting product as its trigger ("headway", "tollbooth") and keeps
 * the reference of what started it. Registered only when switchyard-contracts is installed.
 */
final readonly class FluxxSchedulableTargets implements SchedulableTargetProviderInterface
{
    public const string TRIGGER = 'headway';
    private const string PREFIX = 'fluxx.workflow.';

    public function __construct(
        private SynchronizationRegistry $workflows,
        private FluxxEngineInterface $engine,
        private WorkflowRunLookupInterface $runs,
    ) {
    }

    public function targets(): array
    {
        $targets = [];
        foreach ($this->workflows->all() as $workflow) {
            $definition = $workflow->definition();
            $targets[] = new SchedulableTarget(
                self::PREFIX.$definition->code(),
                $definition->name(),
                [],
                'fluxx.workflow.run',
                $definition->description(),
            );
        }

        return $targets;
    }

    public function start(string $targetId, array $parameters, ObjectReference $cause): ObjectReference
    {
        if (!str_starts_with($targetId, self::PREFIX) || !$this->workflows->has($code = substr($targetId, \strlen(self::PREFIX)))) {
            throw new \InvalidArgumentException(\sprintf('"%s" is not a Fluxx workflow.', $targetId));
        }

        $metadata = ['cause' => (string) $cause];
        if ([] !== $parameters) {
            $metadata['parameters'] = $parameters;
        }

        $trigger = 1 === preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $cause->product) ? $cause->product : self::TRIGGER;

        return new ObjectReference('fluxx', 'run', $this->engine->run($code, $trigger, null, $metadata));
    }

    public function status(ObjectReference $started): ?TargetStatus
    {
        if ('fluxx' !== $started->product || 'run' !== $started->type) {
            return null;
        }

        $status = $this->runs->findOneByRunId($started->id)?->status();

        return null === $status ? null : self::targetStatus($status);
    }

    /**
     * Where a run stands, in the words of a scheduler.
     */
    public static function targetStatus(WorkflowRunStatus $status): TargetStatus
    {
        return match ($status) {
            WorkflowRunStatus::Completed, WorkflowRunStatus::CompletedWithWarnings, WorkflowRunStatus::PayloadsPruned => TargetStatus::Succeeded,
            WorkflowRunStatus::Failed, WorkflowRunStatus::PartiallyFailed => TargetStatus::Failed,
            WorkflowRunStatus::Cancelled => TargetStatus::Cancelled,
            WorkflowRunStatus::Pending, WorkflowRunStatus::Relaunched, WorkflowRunStatus::Retrying, WorkflowRunStatus::Waiting, WorkflowRunStatus::Running => TargetStatus::Running,
        };
    }
}
