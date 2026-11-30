<?php

declare(strict_types=1);

namespace Fluxx\Ui;

final readonly class RunDetailView
{
    /**
     * @param list<WorkflowExecutionStepOverview> $steps
     * @param array<string, mixed>                $parameters
     * @param list<RunRelaunchView>               $relaunches
     * @param list<string>                        $startedFrom
     */
    public function __construct(
        private string $workflowCode,
        private string $workflowName,
        private string $sourceSystem,
        private string $targetSystem,
        private string $runId,
        private string $trigger,
        private string $status,
        private bool $synchronous,
        private ?string $lockKey,
        private ?string $lockScope,
        private ?string $relaunchMode,
        private ?string $originalRunId,
        private ?string $restartStepCode,
        private ?string $batchId,
        private \DateTimeImmutable $createdAt,
        private ?\DateTimeImmutable $startedAt,
        private ?\DateTimeImmutable $finishedAt,
        private ?string $errorMessage,
        private ?string $errorCategory,
        private ?string $errorCode,
        private ?string $errorClass,
        /** @var array<string, mixed>|null */
        private ?array $errorContext,
        private ?\DateTimeImmutable $errorOccurredAt,
        private ?string $relaunchReason,
        private ?string $relaunchOperator,
        private ?string $relaunchTrigger,
        private ?string $cancelReason,
        private ?string $cancelOperator,
        private ?string $cancelTrigger,
        private ?string $cancelledAt,
        private int $stepCount,
        private int $processedTotal,
        private int $successTotal,
        private int $errorTotal,
        private array $steps,
        private RunTimelineView $timeline,
        private bool $active,
        private array $parameters,
        private array $relaunches,
        private bool $hasReport = false,
        private ?RunReportView $report = null,
        private bool $reportRebuildable = false,
        private string $activeTab = RunDetails::TAB_EXECUTION,
        private ?string $cause = null,
        private array $startedFrom = [],
    ) {
    }

    /**
     * What started the run in another Switchyard product, as a "product:type:id" reference.
     */
    public function cause(): ?string
    {
        return $this->cause;
    }

    /**
     * The run and each of its steps as references, for what they started in the other products (sy_caused): a
     * Signalbox call is caused by the step that made it, an alert by the run.
     *
     * @return list<string>
     */
    public function startedFrom(): array
    {
        return $this->startedFrom;
    }

    public function workflowCode(): string
    {
        return $this->workflowCode;
    }

    public function workflowName(): string
    {
        return $this->workflowName;
    }

    public function sourceSystem(): string
    {
        return $this->sourceSystem;
    }

    public function targetSystem(): string
    {
        return $this->targetSystem;
    }

    public function runId(): string
    {
        return $this->runId;
    }

    public function trigger(): string
    {
        return $this->trigger;
    }

    public function status(): string
    {
        return $this->status;
    }

    public function synchronous(): bool
    {
        return $this->synchronous;
    }

    public function lockKey(): ?string
    {
        return $this->lockKey;
    }

    public function lockScope(): ?string
    {
        return $this->lockScope;
    }

    public function relaunchMode(): ?string
    {
        return $this->relaunchMode;
    }

    public function originalRunId(): ?string
    {
        return $this->originalRunId;
    }

    public function restartStepCode(): ?string
    {
        return $this->restartStepCode;
    }

    public function batchId(): ?string
    {
        return $this->batchId;
    }

    public function createdAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function startedAt(): ?\DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function finishedAt(): ?\DateTimeImmutable
    {
        return $this->finishedAt;
    }

    public function errorMessage(): ?string
    {
        return $this->errorMessage;
    }

    public function errorCategory(): ?string
    {
        return $this->errorCategory;
    }

    public function errorCode(): ?string
    {
        return $this->errorCode;
    }

    public function errorClass(): ?string
    {
        return $this->errorClass;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function errorContext(): ?array
    {
        return $this->errorContext;
    }

    public function errorOccurredAt(): ?\DateTimeImmutable
    {
        return $this->errorOccurredAt;
    }

    public function relaunchReason(): ?string
    {
        return $this->relaunchReason;
    }

    public function relaunchOperator(): ?string
    {
        return $this->relaunchOperator;
    }

    public function relaunchTrigger(): ?string
    {
        return $this->relaunchTrigger;
    }

    public function cancelReason(): ?string
    {
        return $this->cancelReason;
    }

    public function cancelOperator(): ?string
    {
        return $this->cancelOperator;
    }

    public function cancelTrigger(): ?string
    {
        return $this->cancelTrigger;
    }

    public function cancelledAt(): ?string
    {
        return $this->cancelledAt;
    }

    public function stepCount(): int
    {
        return $this->stepCount;
    }

    public function processedTotal(): int
    {
        return $this->processedTotal;
    }

    public function successTotal(): int
    {
        return $this->successTotal;
    }

    public function errorTotal(): int
    {
        return $this->errorTotal;
    }

    /**
     * @return list<WorkflowExecutionStepOverview>
     */
    public function steps(): array
    {
        return $this->steps;
    }

    public function timeline(): RunTimelineView
    {
        return $this->timeline;
    }

    public function isActive(): bool
    {
        return $this->active;
    }

    public function parametersJson(): ?string
    {
        if ([] === $this->parameters) {
            return null;
        }

        return json_encode($this->parameters, \JSON_PRETTY_PRINT | \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES) ?: null;
    }

    /**
     * @return list<RunRelaunchView>
     */
    public function relaunches(): array
    {
        return $this->relaunches;
    }

    /**
     * True when a report is stored for the run, even one the page cannot read.
     */
    public function hasReport(): bool
    {
        return $this->hasReport;
    }

    /**
     * Null when no report is stored, when the stored one has to be rebuilt, or when the report tab is not shown.
     */
    public function report(): ?RunReportView
    {
        return $this->report;
    }

    public function isReportRebuildable(): bool
    {
        return $this->reportRebuildable;
    }

    public function activeTab(): string
    {
        return $this->activeTab;
    }
}
