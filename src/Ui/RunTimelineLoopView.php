<?php

declare(strict_types=1);

namespace Fluxx\Ui;

/**
 * The iterations of a loop in a run timeline: one lane per inner step, one bar per batch on the run's time axis,
 * and the batches listed with completed ones folded into ranges.
 */
final readonly class RunTimelineLoopView
{
    /**
     * @param list<array{code: string, name: string, typeTone: string, typeToneStyle: ?string, segments: list<array{iteration: int, status: string, leftPercent: float, widthPercent: float, durationMs: ?int}>}> $lanes
     * @param list<array{from: int, to: int, status: string, preserved: bool, steps: list<array{code: string, status: string}>, error: ?string}>                                                                  $iterations
     */
    public function __construct(
        private string $loopCode,
        private array $lanes,
        private array $iterations,
        private int $completedCount,
        private int $openedCount,
        private ?int $totalHint,
        private ?int $failedIteration,
    ) {
    }

    public function loopCode(): string
    {
        return $this->loopCode;
    }

    /**
     * @return list<array{code: string, name: string, typeTone: string, typeToneStyle: ?string, segments: list<array{iteration: int, status: string, leftPercent: float, widthPercent: float, durationMs: ?int}>}>
     */
    public function lanes(): array
    {
        return $this->lanes;
    }

    /**
     * @return list<array{from: int, to: int, status: string, preserved: bool, steps: list<array{code: string, status: string}>, error: ?string}>
     */
    public function iterations(): array
    {
        return $this->iterations;
    }

    public function completedCount(): int
    {
        return $this->completedCount;
    }

    public function openedCount(): int
    {
        return $this->openedCount;
    }

    public function totalHint(): ?int
    {
        return $this->totalHint;
    }

    public function failedIteration(): ?int
    {
        return $this->failedIteration;
    }
}
