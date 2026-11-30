<?php

declare(strict_types=1);

namespace Fluxx\Workflow\Error;

/**
 * A step that cannot run yet because a rate limit it declared is reached: it waits until then, as `waiting`,
 * with no attempt counted. Switchyard's RetryLaterFailure (Signalbox's held calls) is waited for the same way.
 */
final class StepHeldException extends \RuntimeException
{
    public function __construct(
        private readonly \DateTimeImmutable $retryAt,
        private readonly string $reason,
    ) {
        parent::__construct($reason);
    }

    public function retryAt(): \DateTimeImmutable
    {
        return $this->retryAt;
    }

    public function reason(): string
    {
        return $this->reason;
    }
}
