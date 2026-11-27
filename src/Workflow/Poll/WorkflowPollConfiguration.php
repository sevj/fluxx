<?php

declare(strict_types=1);

namespace Fluxx\Workflow\Poll;

use InvalidArgumentException;

/**
 * How often a polling step asks again, and how long it may wait in all.
 *
 * @see \Fluxx\Workflow\WorkflowStepDefinition::poll()
 */
final readonly class WorkflowPollConfiguration
{
    public function __construct(
        private int $everySeconds,
        private int $timeoutSeconds,
    ) {
        if ($this->everySeconds < 1) {
            throw new InvalidArgumentException('A polling interval must be positive.');
        }

        if ($this->timeoutSeconds < $this->everySeconds) {
            throw new InvalidArgumentException('A polling timeout must be at least its interval.');
        }
    }

    public function everySeconds(): int
    {
        return $this->everySeconds;
    }

    /**
     * Measured from the first attempt.
     */
    public function timeoutSeconds(): int
    {
        return $this->timeoutSeconds;
    }
}
