<?php

declare(strict_types=1);

namespace Fluxx\Entity\Enum;

enum WorkflowRunStatus: string
{
    case Pending = 'pending';
    case Relaunched = 'relaunched';
    case Retrying = 'retrying';
    case Waiting = 'waiting';
    case Running = 'running';
    case Cancelled = 'cancelled';
    case Completed = 'completed';
    case CompletedWithWarnings = 'completed_with_warnings';
    case Failed = 'failed';
    case PartiallyFailed = 'partially_failed';
    case PayloadsPruned = 'payloads_pruned';

    /**
     * Whether a run in this status can still change on its own.
     */
    /**
     * False while the run waits for a worker to run its first step: queued, or relaunched and not
     * picked up yet. However long it waits, it is not abandoned.
     */
    public function hasStarted(): bool
    {
        return !\in_array($this, [self::Pending, self::Relaunched], true);
    }

    public function isActive(): bool
    {
        return \in_array($this, [self::Pending, self::Relaunched, self::Retrying, self::Waiting, self::Running], true);
    }

    /**
     * Whether a run in this status can be relaunched without forcing it: it has
     * finished, and its payloads are still available.
     */
    public function isRelaunchable(): bool
    {
        return \in_array($this, [self::Completed, self::CompletedWithWarnings, self::Failed, self::PartiallyFailed, self::Cancelled], true);
    }

    /**
     * Whether every step of a run in this status has finished successfully,
     * with or without warnings.
     */
    public function isCompleted(): bool
    {
        return self::Completed === $this || self::CompletedWithWarnings === $this;
    }
}
