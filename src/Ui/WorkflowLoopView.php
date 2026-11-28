<?php

declare(strict_types=1);

namespace Fluxx\Ui;

/**
 * A loop of the workflow graph: its limits and the graph of its inner steps, laid out like the workflow graph.
 */
final readonly class WorkflowLoopView
{
    /**
     * @param list<WorkflowStepRowView>   $stepRows
     * @param list<WorkflowGraphEdgeView> $graphEdges
     */
    public function __construct(
        private string $code,
        private string $name,
        private int $maxIterations,
        private int $maxInFlight,
        private bool $pruneCompletedIterations,
        private array $stepRows,
        private array $graphEdges,
        private int $graphColumnCount,
        private int $graphRowCount,
    ) {
    }

    public function code(): string
    {
        return $this->code;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function maxIterations(): int
    {
        return $this->maxIterations;
    }

    public function maxInFlight(): int
    {
        return $this->maxInFlight;
    }

    public function isPipelined(): bool
    {
        return $this->maxInFlight > 1;
    }

    public function pruneCompletedIterations(): bool
    {
        return $this->pruneCompletedIterations;
    }

    /**
     * @return list<WorkflowStepRowView>
     */
    public function stepRows(): array
    {
        return $this->stepRows;
    }

    /**
     * @return list<WorkflowGraphEdgeView>
     */
    public function graphEdges(): array
    {
        return $this->graphEdges;
    }

    public function graphColumnCount(): int
    {
        return $this->graphColumnCount;
    }

    public function graphRowCount(): int
    {
        return $this->graphRowCount;
    }

    public function graphViewBox(): string
    {
        return \sprintf('0 0 %d %d', $this->graphColumnCount * 220, $this->graphRowCount * 120);
    }
}
