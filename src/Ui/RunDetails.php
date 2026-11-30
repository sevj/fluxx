<?php

declare(strict_types=1);

namespace Fluxx\Ui;

use Fluxx\Entity\Enum\WorkflowRunStatus;
use Fluxx\Entity\Enum\WorkflowStepRunStatus;
use Fluxx\Entity\Enum\WorkflowStepType;
use Fluxx\Entity\WorkflowRun;
use Fluxx\Entity\WorkflowRunReport;
use Fluxx\Entity\WorkflowStepRun;
use Fluxx\Repository\WorkflowRunReportRepository;
use Fluxx\Repository\WorkflowRunRepository;
use Fluxx\Repository\WorkflowStepRunRepository;
use Fluxx\StepType\StepTypeRegistry;
use Fluxx\Workflow\Report\RunReportBuilder;
use Fluxx\Workflow\SynchronizationRegistry;

final readonly class RunDetails
{
    public const TAB_EXECUTION = 'execution';
    public const TAB_REPORT = 'report';

    public function __construct(
        private SynchronizationRegistry $registry,
        private StepTypeRegistry $stepTypeRegistry,
        private WorkflowRunRepository $workflowRunRepository,
        private WorkflowStepRunRepository $workflowStepRunRepository,
        private RunTimeline $runTimeline,
        private WorkflowRunReportRepository $workflowRunReportRepository,
    ) {
    }

    /**
     * @param string|null $requestedTab the tab asked in the URL; without one, a run that completed with
     *                                  warnings opens on its report so the warnings are seen
     */
    public function forWorkflowCodeAndRunId(string $workflowCode, string $runId, ?string $requestedTab = null): RunDetailView
    {
        $workflow = $this->registry->get($workflowCode);
        $definition = $workflow->definition();
        $run = $this->workflowRunRepository->findOneByRunId($runId);

        if (null === $run) {
            throw new \InvalidArgumentException(\sprintf('Run "%s" was not found.', $runId));
        }

        $errorPayload = $run->errorPayload();
        $relaunchMetadata = $run->relaunchMetadata();
        $cancellationMetadata = $run->cancellationMetadata();
        $stepRuns = $this->workflowStepRunRepository->findByWorkflowRunOrdered($run);
        $timeline = $this->runTimeline->for($run, $stepRuns);
        $storedReport = $this->workflowRunReportRepository->findOneByRun($run);
        $activeTab = self::resolveTab(null !== $storedReport, $requestedTab, WorkflowRunStatus::CompletedWithWarnings === $run->status());

        return new RunDetailView(
            workflowCode: $definition->code(),
            workflowName: $definition->name(),
            sourceSystem: $definition->sourceSystem(),
            targetSystem: $definition->targetSystem(),
            runId: $run->runId(),
            trigger: $run->trigger(),
            status: $run->status()->value,
            synchronous: $run->isSynchronous(),
            lockKey: $run->lockKey(),
            lockScope: $run->lockScope()?->value,
            relaunchMode: self::readString($relaunchMetadata, 'mode'),
            originalRunId: self::readString($relaunchMetadata, 'original_run_id'),
            restartStepCode: self::readString($relaunchMetadata, 'restart_step_code'),
            batchId: $run->batchId(),
            createdAt: $run->createdAt(),
            startedAt: $run->startedAt(),
            finishedAt: $run->finishedAt(),
            errorMessage: $run->errorMessage(),
            errorCategory: self::readString($errorPayload, 'category'),
            errorCode: self::readString($errorPayload, 'code'),
            errorClass: self::readString($errorPayload, 'class'),
            errorContext: self::readArray($errorPayload, 'context'),
            errorOccurredAt: self::readDate($errorPayload, 'occurred_at'),
            relaunchReason: self::readString($relaunchMetadata, 'reason'),
            relaunchOperator: self::readString($relaunchMetadata, 'operator_user'),
            relaunchTrigger: self::readString($relaunchMetadata, 'trigger'),
            cancelReason: self::readString($cancellationMetadata, 'reason'),
            cancelOperator: self::readString($cancellationMetadata, 'operator_user'),
            cancelTrigger: self::readString($cancellationMetadata, 'trigger'),
            cancelledAt: self::readString($cancellationMetadata, 'cancelled_at'),
            stepCount: $run->stepRuns()->count(),
            processedTotal: $this->sumStepCount($run, static fn ($step) => $step->processedCount()),
            successTotal: $this->sumStepCount($run, static fn ($step) => $step->successCount()),
            errorTotal: $this->sumStepCount($run, static fn ($step) => $step->errorCount()),
            steps: $this->buildStepViews($run, $stepRuns),
            timeline: $timeline,
            active: $run->status()->isActive(),
            parameters: $run->launchParameters(),
            relaunches: array_map(
                static fn (WorkflowRun $relaunch): RunRelaunchView => new RunRelaunchView(
                    runId: $relaunch->runId(),
                    status: $relaunch->status()->value,
                    createdAt: $relaunch->createdAt(),
                ),
                $this->workflowRunRepository->findRelaunchesOf($run),
            ),
            hasReport: null !== $storedReport,
            report: null !== $storedReport && self::TAB_REPORT === $activeTab ? self::readReport($storedReport, $timeline) : null,
            reportRebuildable: RunReportBuilder::isReportableWith($run, $stepRuns),
            activeTab: $activeTab,
            cause: $run->cause(),
            startedFrom: self::startedFrom($run, $stepRuns),
        );
    }

    /**
     * @param list<WorkflowStepRun> $stepRuns
     *
     * @return list<string>
     */
    private static function startedFrom(WorkflowRun $run, array $stepRuns): array
    {
        $references = ['fluxx:run:'.$run->runId()];
        foreach ($stepRuns as $stepRun) {
            // StepCause names a step by its run and code, whatever the loop iteration.
            $references[] = 'fluxx:step:'.$run->runId().'/'.$stepRun->stepName();
        }

        return array_values(array_unique($references));
    }

    private static function resolveTab(bool $hasReport, ?string $requestedTab, bool $completedWithWarnings): string
    {
        if (!$hasReport) {
            return self::TAB_EXECUTION;
        }

        return match ($requestedTab) {
            self::TAB_REPORT => self::TAB_REPORT,
            self::TAB_EXECUTION => self::TAB_EXECUTION,
            default => $completedWithWarnings ? self::TAB_REPORT : self::TAB_EXECUTION,
        };
    }

    /**
     * A report the page cannot read is shown as unavailable instead of breaking the page.
     */
    private static function readReport(WorkflowRunReport $report, RunTimelineView $timeline): ?RunReportView
    {
        try {
            return RunReportView::fromStored($report, $timeline);
        } catch (UnreadableRunReportException|\TypeError|\ValueError) {
            return null;
        }
    }

    /**
     * @param array<string, mixed>|null $payload
     */
    private static function readString(?array $payload, string $key): ?string
    {
        $value = $payload[$key] ?? null;

        return \is_string($value) && '' !== $value ? $value : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function readArray(?array $payload, string $key): ?array
    {
        if (!\is_array($payload)) {
            return null;
        }

        $value = $payload[$key] ?? null;

        if (!\is_array($value) || [] === $value) {
            return null;
        }

        return $value;
    }

    /**
     * @param array<string, mixed>|null $payload
     */
    private static function readDate(?array $payload, string $key): ?\DateTimeImmutable
    {
        $value = $payload[$key] ?? null;

        if (!\is_string($value)) {
            return null;
        }

        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * @param callable(WorkflowStepRun): int $selector
     */
    private function sumStepCount(WorkflowRun $run, callable $selector): int
    {
        $total = 0;

        foreach ($run->stepRuns() as $stepRun) {
            // A loop step run adds up its iterations, which are counted already.
            if ($stepRun->stepType() !== WorkflowStepType::Loop->value) {
                $total += $selector($stepRun);
            }
        }

        return $total;
    }

    /**
     * @param list<WorkflowStepRun> $stepRuns
     *
     * @return list<WorkflowExecutionStepOverview>
     */
    private function buildStepViews(WorkflowRun $run, array $stepRuns): array
    {
        // Execution order: steps that started first come first, steps that never started keep
        // their definition position at the end.
        $stepRuns = array_values($stepRuns);
        usort($stepRuns, static function (WorkflowStepRun $a, WorkflowStepRun $b): int {
            return [null === $a->startedAt(), $a->startedAt(), $a->position()]
                <=> [null === $b->startedAt(), $b->startedAt(), $b->position()];
        });

        $views = [];
        $definition = $this->registry->has($run->workflowName()) ? $this->registry->get($run->workflowName())->definition() : null;
        // The inner steps of a loop run once per batch: one row per inner step sums up its batches, under the loop.
        $batchesByStep = [];

        foreach ($stepRuns as $stepRun) {
            if (null !== $stepRun->iteration() && ($stepRun->metadata()['loop_end'] ?? null) === null) {
                $batchesByStep[$stepRun->stepName()][$stepRun->iteration()] = $stepRun;
            }
        }

        foreach ($stepRuns as $stepRun) {
            if (null !== $stepRun->iteration()) {
                continue;
            }

            $views[] = $this->stepView($run, $stepRun);

            $loop = null !== $definition && $stepRun->stepType() === WorkflowStepType::Loop->value
                ? (array_values(array_filter($definition->steps(), static fn ($step): bool => $step->code() === $stepRun->stepName()))[0] ?? null)
                : null;

            foreach ($loop?->loopConfiguration()?->steps() ?? [] as $innerStep) {
                if (isset($batchesByStep[$innerStep->code()])) {
                    $views[] = $this->batchSummaryView($run, $stepRun->stepName(), $innerStep->code(), array_values($batchesByStep[$innerStep->code()]));
                }
            }
        }

        return $views;
    }

    /**
     * @param list<WorkflowStepRun> $batches the latest step run of an inner step for each batch
     */
    private function batchSummaryView(WorkflowRun $run, string $loopCode, string $stepCode, array $batches): WorkflowExecutionStepOverview
    {
        $stepType = $this->stepTypeRegistry->get($batches[0]->stepType());
        $statuses = array_map(static fn (WorkflowStepRun $stepRun): WorkflowStepRunStatus => $stepRun->status(), $batches);
        $failed = \count(array_filter($statuses, static fn (WorkflowStepRunStatus $status): bool => \in_array($status, [WorkflowStepRunStatus::Failed, WorkflowStepRunStatus::Cancelled], true)));
        $active = \count(array_filter($statuses, static fn (WorkflowStepRunStatus $status): bool => !$status->isCompleted() && !\in_array($status, [WorkflowStepRunStatus::Failed, WorkflowStepRunStatus::Cancelled], true)));
        $durations = array_values(array_filter(array_map(static fn (WorkflowStepRun $stepRun): ?int => $stepRun->durationMs(), $batches), static fn (?int $duration): bool => null !== $duration));
        $memoryPeaks = array_filter(array_map(static fn (WorkflowStepRun $stepRun): ?int => $stepRun->memoryPeakBytes(), $batches), static fn (?int $peak): bool => null !== $peak);
        $startedAt = array_filter(array_map(static fn (WorkflowStepRun $stepRun): ?\DateTimeImmutable => $stepRun->startedAt(), $batches));
        $finishedAt = array_filter(array_map(static fn (WorkflowStepRun $stepRun): ?\DateTimeImmutable => $stepRun->finishedAt(), $batches));
        $sum = static fn (callable $count): int => array_sum(array_map($count, $batches));

        return new WorkflowExecutionStepOverview(
            type: $batches[0]->stepType(),
            typeLabel: $stepType->label(),
            typeTone: $stepType->toneClass(),
            typeToneStyle: $stepType->toneStyle(),
            code: $stepCode,
            name: $this->resolveStepName($run, $stepCode),
            status: match (true) {
                $failed > 0 => WorkflowStepRunStatus::Failed->value,
                \in_array(WorkflowStepRunStatus::Running, $statuses, true), \in_array(WorkflowStepRunStatus::Pending, $statuses, true) => WorkflowStepRunStatus::Running->value,
                \in_array(WorkflowStepRunStatus::Retrying, $statuses, true) => WorkflowStepRunStatus::Retrying->value,
                \in_array(WorkflowStepRunStatus::Waiting, $statuses, true) => WorkflowStepRunStatus::Waiting->value,
                \in_array(WorkflowStepRunStatus::CompletedWithWarnings, $statuses, true) => WorkflowStepRunStatus::CompletedWithWarnings->value,
                default => WorkflowStepRunStatus::Completed->value,
            },
            processedCount: $sum(static fn (WorkflowStepRun $stepRun): int => $stepRun->processedCount()),
            successCount: $sum(static fn (WorkflowStepRun $stepRun): int => $stepRun->successCount()),
            errorCount: $sum(static fn (WorkflowStepRun $stepRun): int => $stepRun->errorCount()),
            durationMs: [] === $durations ? null : (int) round(array_sum($durations) / \count($durations)),
            memoryPeakBytes: [] === $memoryPeaks ? null : max($memoryPeaks),
            idempotenceKey: null,
            deduplicationStatus: $batches[0]->deduplicationStatus()->value,
            deduplicatedFromRunId: null,
            startedAt: [] === $startedAt ? null : min($startedAt),
            finishedAt: $active > 0 || [] === $finishedAt ? null : max($finishedAt),
            loopCode: $loopCode,
            batchCount: \count($batches),
            failedBatchCount: $failed,
            activeBatchCount: $active,
            maxDurationMs: [] === $durations ? null : max($durations),
        );
    }

    private function stepView(WorkflowRun $run, WorkflowStepRun $stepRun): WorkflowExecutionStepOverview
    {
        $stepType = $this->stepTypeRegistry->get($stepRun->stepType());

        return new WorkflowExecutionStepOverview(
            type: $stepRun->stepType(),
            typeLabel: $stepType->label(),
            typeTone: $stepType->toneClass(),
            typeToneStyle: $stepType->toneStyle(),
            code: $stepRun->stepName(),
            name: $this->resolveStepName($run, $stepRun->stepName()),
            status: $stepRun->status()->value,
            processedCount: $stepRun->processedCount(),
            successCount: $stepRun->successCount(),
            errorCount: $stepRun->errorCount(),
            durationMs: $stepRun->durationMs(),
            memoryPeakBytes: $stepRun->memoryPeakBytes(),
            idempotenceKey: $stepRun->idempotenceKey(),
            deduplicationStatus: $stepRun->deduplicationStatus()->value,
            deduplicatedFromRunId: $stepRun->deduplicatedFromStepRun()?->workflowRun()->runId(),
            startedAt: $stepRun->startedAt(),
            finishedAt: $stepRun->finishedAt(),
        );
    }

    private function resolveStepName(WorkflowRun $run, string $stepCode): string
    {
        $definition = $this->registry->has($run->workflowName())
            ? $this->registry->get($run->workflowName())->definition()
            : null;

        if (null === $definition) {
            return $stepCode;
        }

        foreach ($definition->allSteps() as $step) {
            if ($step->code() === $stepCode) {
                return $step->name();
            }
        }

        return $stepCode;
    }
}
