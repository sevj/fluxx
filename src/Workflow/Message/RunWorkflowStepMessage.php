<?php

declare(strict_types=1);

namespace Fluxx\Workflow\Message;

final readonly class RunWorkflowStepMessage
{
    /**
     * @param int|null $iteration for an inner step of a loop, the iteration it runs for
     */
    public function __construct(
        private string $runId,
        private string $stepCode,
        private ?int $iteration = null,
    ) {
    }

    public function runId(): string
    {
        return $this->runId;
    }

    public function stepCode(): string
    {
        return $this->stepCode;
    }

    public function iteration(): ?int
    {
        // Messages serialized before 1.22 have no such property.
        return $this->iteration ?? null;
    }
}
