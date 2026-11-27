<?php

declare(strict_types=1);

namespace Fluxx\Ui;

use DateTimeImmutable;
use Fluxx\Workflow\Progress\StepProgress;

final readonly class ActiveRunStepView
{
    public function __construct(
        private string $code,
        private string $name,
        private string $status,
        private string $typeTone,
        private ?string $typeToneStyle,
        private ?DateTimeImmutable $startedAt,
        private ?string $elapsedLabel,
        private ?StepProgress $progress = null,
        private ?ActiveRunLoopView $loop = null,
        private int $pollAttempts = 0,
        private ?DateTimeImmutable $nextAttemptAt = null,
        private ?string $pollMessage = null,
    ) {
    }

    /**
     * For a loop: the batches done and in flight.
     */
    public function loop(): ?ActiveRunLoopView
    {
        return $this->loop;
    }

    public function isWaiting(): bool
    {
        return $this->status === 'waiting';
    }

    public function pollAttempts(): int
    {
        return $this->pollAttempts;
    }

    public function nextAttemptAt(): ?DateTimeImmutable
    {
        return $this->nextAttemptAt;
    }

    public function pollMessage(): ?string
    {
        return $this->pollMessage;
    }

    public function code(): string
    {
        return $this->code;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function status(): string
    {
        return $this->status;
    }

    public function typeTone(): string
    {
        return $this->typeTone;
    }

    public function typeToneStyle(): ?string
    {
        return $this->typeToneStyle;
    }

    public function startedAt(): ?DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function elapsedLabel(): ?string
    {
        return $this->elapsedLabel;
    }

    public function progress(): ?StepProgress
    {
        return $this->progress;
    }
}
