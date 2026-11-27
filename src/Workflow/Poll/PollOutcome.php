<?php

declare(strict_types=1);

namespace Fluxx\Workflow\Poll;

use DateTimeImmutable;

/**
 * Returned by a polling step: whether what it waits for is ready.
 */
final readonly class PollOutcome
{
    private function __construct(
        private bool $ready,
        private ?string $message,
        private ?DateTimeImmutable $retryAt,
    ) {
    }

    /**
     * The step completes and its records flow downstream.
     */
    public static function ready(): self
    {
        return new self(true, null, null);
    }

    /**
     * Nothing flows downstream; the step is asked again after its interval, or at $retryAt.
     */
    public static function notYet(?string $message = null, ?DateTimeImmutable $retryAt = null): self
    {
        return new self(false, $message, $retryAt);
    }

    public function isReady(): bool
    {
        return $this->ready;
    }

    public function message(): ?string
    {
        return $this->message;
    }

    public function retryAt(): ?DateTimeImmutable
    {
        return $this->retryAt;
    }
}
