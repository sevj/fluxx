<?php

declare(strict_types=1);

namespace Fluxx\Workflow\Loop;

/**
 * An inner step to claim and dispatch for one iteration.
 */
final readonly class LoopStepStart
{
    /**
     * @param array<string, mixed>|null $cursor for the driver only: the cursor it receives
     */
    public function __construct(
        public string $stepCode,
        public int $iteration,
        public bool $opensIteration = false,
        public ?array $cursor = null,
    ) {
    }
}
