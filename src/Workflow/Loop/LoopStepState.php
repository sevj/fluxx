<?php

declare(strict_types=1);

namespace Fluxx\Workflow\Loop;

use Fluxx\Entity\Enum\WorkflowStepRunStatus;

/**
 * Where one inner step stands for one iteration, as far as scheduling is concerned.
 */
enum LoopStepState: string
{
    /** Claimed and not finished: pending, running, retrying, waiting. It holds a concurrency slot. */
    case Active = 'active';
    case Completed = 'completed';
    /** Failed or cancelled: the iteration cannot complete. */
    case Failed = 'failed';

    public static function fromStepRunStatus(WorkflowStepRunStatus $status): self
    {
        return match (true) {
            $status->isCompleted() => self::Completed,
            WorkflowStepRunStatus::Failed === $status, WorkflowStepRunStatus::Cancelled === $status => self::Failed,
            default => self::Active,
        };
    }
}
