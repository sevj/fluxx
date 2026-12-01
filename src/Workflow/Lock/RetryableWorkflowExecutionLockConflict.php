<?php

declare(strict_types=1);

namespace Fluxx\Workflow\Lock;

use Switchyard\Contracts\Failure\RetryLaterFailure;

/**
 * A lock conflict told as "not now, at that time" (switchyard-contracts' RetryLaterFailure): a Fluxx step that
 * started the run waits instead of failing, and another product (Tollbooth's inbound handling) holds what it was
 * doing. Only built when switchyard-contracts is installed, which Fluxx suggests and does not require.
 */
final class RetryableWorkflowExecutionLockConflict extends WorkflowExecutionLockConflict implements RetryLaterFailure
{
    public function __construct(
        string $workflowCode,
        string $lockKey,
        string $activeRunId,
        private readonly \DateTimeImmutable $retryAt,
    ) {
        parent::__construct($workflowCode, $lockKey, $activeRunId);
    }

    public function retryAt(): \DateTimeImmutable
    {
        return $this->retryAt;
    }

    public function reason(): string
    {
        return \sprintf('run %s is running on %s', $this->activeRunId(), $this->lockKey());
    }

    public function isBusinessFailure(): bool
    {
        return false;
    }
}
