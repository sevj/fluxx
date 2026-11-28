<?php

declare(strict_types=1);

namespace Fluxx\Switchyard;

use Fluxx\Entity\Enum\WorkflowRunStatus;
use Switchyard\Kit\Navigation\Tone;

/**
 * A run status as a suite tone, as templates/_status.html.twig draws it. The kit has no striped
 * tone: a partial outcome takes the tone of its outcome (completed with warnings is ok, partially
 * failed is bad).
 */
final class RunStatusTone
{
    public static function of(WorkflowRunStatus $status): Tone
    {
        return match ($status) {
            WorkflowRunStatus::Pending => Tone::Neutral,
            WorkflowRunStatus::Relaunched => Tone::Info,
            WorkflowRunStatus::Retrying => Tone::Warning,
            WorkflowRunStatus::Waiting => Tone::Waiting,
            WorkflowRunStatus::Running => Tone::Running,
            WorkflowRunStatus::Completed, WorkflowRunStatus::CompletedWithWarnings => Tone::Ok,
            WorkflowRunStatus::Failed, WorkflowRunStatus::PartiallyFailed => Tone::Bad,
            WorkflowRunStatus::Cancelled, WorkflowRunStatus::PayloadsPruned => Tone::Off,
        };
    }
}
