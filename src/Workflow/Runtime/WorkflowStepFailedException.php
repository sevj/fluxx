<?php

declare(strict_types=1);

namespace Fluxx\Workflow\Runtime;

use Symfony\Component\Messenger\Exception\UnrecoverableExceptionInterface;

/**
 * Raised once a step failure has been recorded as final: Fluxx has already applied
 * its own retry policy, so the Messenger retry strategy must not redeliver the message.
 */
final class WorkflowStepFailedException extends \RuntimeException implements UnrecoverableExceptionInterface
{
    /**
     * @param list<array{code: string, type: string, iteration: int|null}> $nextSteps steps to dispatch all
     *                                                                                the same: inner steps of other iterations of a loop that a failed iteration let go on
     */
    public function __construct(
        private readonly \Throwable $failure,
        private readonly array $nextSteps = [],
    ) {
        parent::__construct($failure->getMessage(), 0, $failure);
    }

    public function failure(): \Throwable
    {
        return $this->failure;
    }

    /**
     * @return list<array{code: string, type: string, iteration: int|null}>
     */
    public function nextSteps(): array
    {
        return $this->nextSteps;
    }
}
