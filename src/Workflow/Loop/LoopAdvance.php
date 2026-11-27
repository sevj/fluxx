<?php

declare(strict_types=1);

namespace Fluxx\Workflow\Loop;

use Fluxx\Entity\Enum\WorkflowLoopRunStatus;

/**
 * What a loop did after one of its steps finished: the inner steps it claimed, and how it ended if it did.
 */
final readonly class LoopAdvance
{
    /**
     * @param list<array{code: string, type: string, iteration: int}> $nextSteps
     */
    public function __construct(
        public array $nextSteps = [],
        public ?WorkflowLoopRunStatus $finishedAs = null,
    ) {
    }

    public function completed(): bool
    {
        return $this->finishedAs === WorkflowLoopRunStatus::Completed || $this->finishedAs === WorkflowLoopRunStatus::CompletedWithWarnings;
    }
}
