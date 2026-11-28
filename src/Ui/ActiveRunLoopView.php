<?php

declare(strict_types=1);

namespace Fluxx\Ui;

/**
 * Where a running loop stands: batches completed out of the expected total, and the batches each inner step works on.
 */
final readonly class ActiveRunLoopView
{
    /**
     * @param list<array{code: string, name: string, iterations: string}> $inFlight inner steps busy right now, with the
     *                                                                              batches they work on ("37", "37–38")
     */
    public function __construct(
        private int $completedIterations,
        private ?int $totalIterations,
        private int $openedIterations,
        private array $inFlight,
        private ?int $failedIteration = null,
        private bool $waitingForWork = false,
    ) {
    }

    /**
     * The driver found nothing to read and waits for the batches in flight to add work.
     */
    public function isWaitingForWork(): bool
    {
        return $this->waitingForWork;
    }

    public function completedIterations(): int
    {
        return $this->completedIterations;
    }

    public function totalIterations(): ?int
    {
        return $this->totalIterations;
    }

    public function openedIterations(): int
    {
        return $this->openedIterations;
    }

    /**
     * The batch shown as current: the oldest one still in flight, else the last opened.
     */
    public function currentIteration(): int
    {
        return min($this->completedIterations + 1, max($this->openedIterations, 1));
    }

    public function percent(): ?int
    {
        if (null === $this->totalIterations || $this->totalIterations <= 0) {
            return null;
        }

        return (int) min(100, floor($this->completedIterations / $this->totalIterations * 100));
    }

    /**
     * @return list<array{code: string, name: string, iterations: string}>
     */
    public function inFlight(): array
    {
        return $this->inFlight;
    }

    public function isPipelined(): bool
    {
        return \count($this->inFlight) > 1 || [] !== array_filter($this->inFlight, static fn (array $step): bool => str_contains($step['iterations'], '–'));
    }

    public function failedIteration(): ?int
    {
        return $this->failedIteration;
    }
}
