<?php

declare(strict_types=1);

namespace Fluxx\Ui;

final readonly class WorkflowExecutionStepOverview
{
    public function __construct(
        private string $type,
        private string $typeLabel,
        private string $typeTone,
        private ?string $typeToneStyle,
        private string $code,
        private string $name,
        private string $status,
        private int $processedCount,
        private int $successCount,
        private int $errorCount,
        private ?int $durationMs,
        private ?int $memoryPeakBytes,
        private ?string $idempotenceKey,
        private string $deduplicationStatus,
        private ?string $deduplicatedFromRunId,
        private ?\DateTimeImmutable $startedAt = null,
        private ?\DateTimeImmutable $finishedAt = null,
        private ?string $loopCode = null,
        private ?int $batchCount = null,
        private int $failedBatchCount = 0,
        private int $activeBatchCount = 0,
        private ?int $maxDurationMs = null,
        private bool $hasRun = true,
    ) {
    }

    /**
     * False for a step of the definition the run never reached: it has no step run, so no detail page.
     */
    public function hasRun(): bool
    {
        return $this->hasRun;
    }

    /**
     * For the inner step of a loop: the loop it belongs to. Its row then sums up every batch.
     */
    public function loopCode(): ?string
    {
        return $this->loopCode;
    }

    public function isBatchSummary(): bool
    {
        return null !== $this->batchCount;
    }

    /**
     * How many batches ran this inner step. Its duration is then the average per batch.
     */
    public function batchCount(): ?int
    {
        return $this->batchCount;
    }

    public function failedBatchCount(): int
    {
        return $this->failedBatchCount;
    }

    public function activeBatchCount(): int
    {
        return $this->activeBatchCount;
    }

    public function maxDurationMs(): ?int
    {
        return $this->maxDurationMs;
    }

    public function startedAt(): ?\DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function finishedAt(): ?\DateTimeImmutable
    {
        return $this->finishedAt;
    }

    public function type(): string
    {
        return $this->type;
    }

    public function code(): string
    {
        return $this->code;
    }

    public function typeLabel(): string
    {
        return $this->typeLabel;
    }

    public function typeTone(): string
    {
        return $this->typeTone;
    }

    public function typeToneStyle(): ?string
    {
        return $this->typeToneStyle;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function status(): string
    {
        return $this->status;
    }

    public function processedCount(): int
    {
        return $this->processedCount;
    }

    public function successCount(): int
    {
        return $this->successCount;
    }

    public function errorCount(): int
    {
        return $this->errorCount;
    }

    public function durationMs(): ?int
    {
        return $this->durationMs;
    }

    public function memoryPeakBytes(): ?int
    {
        return $this->memoryPeakBytes;
    }

    public function idempotenceKey(): ?string
    {
        return $this->idempotenceKey;
    }

    public function deduplicationStatus(): string
    {
        return $this->deduplicationStatus;
    }

    public function deduplicatedFromRunId(): ?string
    {
        return $this->deduplicatedFromRunId;
    }
}
