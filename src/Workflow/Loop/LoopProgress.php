<?php

declare(strict_types=1);

namespace Fluxx\Workflow\Loop;

/**
 * The state of every inner step run of a loop, by iteration. A step absent from an iteration has not been claimed yet.
 */
final class LoopProgress
{
    /**
     * @var array<int, array<string, LoopStepState>>
     */
    private array $states = [];

    public function set(int $iteration, string $stepCode, LoopStepState $state): self
    {
        $this->states[$iteration][$stepCode] = $state;

        return $this;
    }

    public function state(int $iteration, string $stepCode): ?LoopStepState
    {
        return $this->states[$iteration][$stepCode] ?? null;
    }

    public function activeCount(string $stepCode): int
    {
        $count = 0;

        foreach ($this->states as $steps) {
            if (($steps[$stepCode] ?? null) === LoopStepState::Active) {
                ++$count;
            }
        }

        return $count;
    }

    public function hasActiveStep(): bool
    {
        foreach ($this->states as $steps) {
            if (\in_array(LoopStepState::Active, $steps, true)) {
                return true;
            }
        }

        return false;
    }

    public function firstFailedIteration(): ?int
    {
        $failed = null;

        foreach ($this->states as $iteration => $steps) {
            if (\in_array(LoopStepState::Failed, $steps, true)) {
                $failed = null === $failed ? $iteration : min($failed, $iteration);
            }
        }

        return $failed;
    }
}
