<?php

declare(strict_types=1);

namespace Fluxx\Workflow\Loop;

use Fluxx\Workflow\WorkflowStepDefinition;

/**
 * The inner steps of a loop and how many iterations it may run, and run at once.
 *
 * @see WorkflowStepDefinition::loop()
 */
final readonly class WorkflowLoopConfiguration
{
    /**
     * @param list<WorkflowStepDefinition> $steps
     */
    public function __construct(
        private array $steps,
        private int $maxIterations,
        private int $maxInFlight = 1,
        private bool $pruneCompletedIterations = false,
        private ?string $output = null,
    ) {
        if ([] === $this->steps) {
            throw new \InvalidArgumentException('A loop needs at least one inner step.');
        }

        if ($this->maxIterations < 1) {
            throw new \InvalidArgumentException('A loop max iterations must be positive.');
        }

        if ($this->maxInFlight < 1 || $this->maxInFlight > $this->maxIterations) {
            throw new \InvalidArgumentException('A loop max in flight must be between 1 and its max iterations.');
        }
    }

    /**
     * @return list<WorkflowStepDefinition>
     */
    public function steps(): array
    {
        return $this->steps;
    }

    public function maxIterations(): int
    {
        return $this->maxIterations;
    }

    /**
     * How many iterations may be open at the same time; 1 runs them one after another.
     */
    public function maxInFlight(): int
    {
        return $this->maxInFlight;
    }

    /**
     * Whether the payloads of an iteration are deleted once it completes.
     */
    public function pruneCompletedIterations(): bool
    {
        return $this->pruneCompletedIterations;
    }

    /**
     * The inner step whose records, added up over every iteration, the steps after the loop read.
     */
    public function output(): ?string
    {
        return $this->output;
    }
}
