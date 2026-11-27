<?php

declare(strict_types=1);

namespace Fluxx\Entity\Enum;

enum WorkflowLoopRunStatus: string
{
    case Running = 'running';
    case Completed = 'completed';
    case CompletedWithWarnings = 'completed_with_warnings';
    case Failed = 'failed';
    case Cancelled = 'cancelled';
}
