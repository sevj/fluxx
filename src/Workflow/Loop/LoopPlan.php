<?php

declare(strict_types=1);

namespace Fluxx\Workflow\Loop;

final readonly class LoopPlan
{
    /**
     * @param list<LoopStepStart> $starts
     */
    public function __construct(
        public array $starts,
        public LoopOutcome $outcome,
    ) {
    }

    public function opened(): ?LoopStepStart
    {
        foreach ($this->starts as $start) {
            if ($start->opensIteration) {
                return $start;
            }
        }

        return null;
    }
}
