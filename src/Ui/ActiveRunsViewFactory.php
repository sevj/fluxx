<?php

declare(strict_types=1);

namespace Fluxx\Ui;

use Fluxx\Entity\Enum\WorkflowStepRunStatus;
use Fluxx\Entity\Enum\WorkflowStepType;
use Fluxx\Entity\WorkflowLoopRun;
use Fluxx\Entity\WorkflowRun;
use Fluxx\Entity\WorkflowStepRun;
use Fluxx\StepType\StepTypeRegistry;
use Fluxx\Workflow\Progress\StepProgress;
use Fluxx\Workflow\SynchronizationRegistry;
use Fluxx\Workflow\WorkflowDefinition;

final readonly class ActiveRunsViewFactory
{
    private const ACTIVITY_WINDOW_MINUTES = 15;
    private const IN_PROGRESS_STEP_STATUSES = [
        WorkflowStepRunStatus::Running,
        WorkflowStepRunStatus::Relaunched,
        WorkflowStepRunStatus::Waiting,
    ];

    /** An inner step of a loop holds a batch in these statuses. */
    private const BUSY_INNER_STATUSES = [
        WorkflowStepRunStatus::Pending,
        WorkflowStepRunStatus::Running,
        WorkflowStepRunStatus::Retrying,
        WorkflowStepRunStatus::Waiting,
    ];

    public function __construct(
        private SynchronizationRegistry $registry,
        private StepTypeRegistry $stepTypeRegistry,
    ) {
    }

    /**
     * @param array<string, StepProgress>    $stepProgress       live progress indexed by step code
     * @param array<string, WorkflowLoopRun> $loopRuns           loop runs of the run, by loop code
     * @param list<WorkflowStepRun>          $stepRuns           the steps of the workflow graph, and at least the unfinished batches of loops
     * @param \DateTimeImmutable|null        $lastStepActivityAt when a step of the run last did something, finished batches
     *                                                           included; computed from $stepRuns when not given
     */
    public function row(
        WorkflowRun $run,
        array $stepRuns,
        array $workerNames,
        bool $hasLiveWorker,
        int $staleSeconds,
        \DateTimeImmutable $now,
        array $stepProgress = [],
        array $loopRuns = [],
        ?\DateTimeImmutable $lastStepActivityAt = null,
    ): ActiveRunRowView {
        $definition = $this->registry->has($run->workflowName())
            ? $this->registry->get($run->workflowName())->definition()
            : null;
        // Inner steps of loops are shown within their loop: the run progresses step by step of its own graph.
        $innerStepRuns = array_values(array_filter($stepRuns, static fn (WorkflowStepRun $stepRun): bool => null !== $stepRun->iteration()));
        $latestByStepName = $this->indexLatestByStepName(array_filter($stepRuns, static fn (WorkflowStepRun $stepRun): bool => null === $stepRun->iteration()));
        $totalSteps = max(\count($definition?->steps() ?? []), \count($latestByStepName));

        $completedSteps = 0.0;
        $failedSteps = 0;
        $currentSteps = [];

        foreach ($latestByStepName as $stepRun) {
            $status = $stepRun->status();

            if ($status->isCompleted()) {
                ++$completedSteps;
                continue;
            }

            if (WorkflowStepRunStatus::Failed === $status) {
                ++$failedSteps;
                continue;
            }

            if (\in_array($status, self::IN_PROGRESS_STEP_STATUSES, true) && null === $stepRun->finishedAt()) {
                $loop = null !== $definition && $stepRun->stepType() === WorkflowStepType::Loop->value
                    ? $this->loopView($definition, $stepRun->stepName(), $innerStepRuns, $loopRuns[$stepRun->stepName()] ?? null)
                    : null;
                // A running loop counts for the share of its batches already done.
                $completedSteps += null !== $loop?->percent() ? $loop->percent() / 100 : 0.0;
                $currentSteps[] = $this->stepView($stepRun, $definition, $now, $stepProgress[$stepRun->stepName()] ?? null, $loop);
            }
        }

        $progressPercent = $totalSteps > 0
            ? min(100.0, round(($completedSteps / $totalSteps) * 100.0, 1))
            : 0.0;
        $completedSteps = (int) floor($completedSteps);

        $lastActivityAt = $this->resolveLastActivityAt($run, $stepRuns);
        $lastActivityAt = null !== $lastStepActivityAt && $lastStepActivityAt > $lastActivityAt ? $lastStepActivityAt : $lastActivityAt;
        $isOrphaned = !$hasLiveWorker
            && $lastActivityAt < $now->modify(\sprintf('-%d seconds', max($staleSeconds, 1)));

        return new ActiveRunRowView(
            runId: $run->runId(),
            workflowCode: $run->workflowName(),
            workflowName: $definition?->name(),
            sourceSystem: $run->sourceSystem(),
            targetSystem: $run->targetSystem(),
            trigger: $run->trigger(),
            status: $run->status()->value,
            createdAt: $run->createdAt(),
            startedAt: $run->startedAt(),
            durationLabel: $this->formatDuration($this->elapsedMs($run->startedAt() ?? $run->createdAt(), $now)),
            totalSteps: $totalSteps,
            completedSteps: $completedSteps,
            failedSteps: $failedSteps,
            progressPercent: $progressPercent,
            currentSteps: $currentSteps,
            workerNames: $workerNames,
            isOrphaned: $isOrphaned,
            lockKey: $run->lockKey(),
        );
    }

    public function activity(WorkflowStepRun $stepRun, \DateTimeImmutable $now): ?ActiveRunActivityView
    {
        $occurredAt = $stepRun->finishedAt() ?? $stepRun->startedAt() ?? $stepRun->createdAt();

        if ($occurredAt < $now->modify('-'.self::ACTIVITY_WINDOW_MINUTES.' minutes')) {
            return null;
        }

        $workflowCode = $stepRun->workflowRun()->workflowName();
        $definition = $this->registry->has($workflowCode)
            ? $this->registry->get($workflowCode)->definition()
            : null;
        $stepType = $this->stepTypeRegistry->get($stepRun->stepType());

        return new ActiveRunActivityView(
            occurredAt: $occurredAt,
            kind: $this->activityKind($stepRun),
            stepCode: $stepRun->stepName(),
            stepName: $this->resolveStepName($definition, $stepRun->stepName()),
            runId: $stepRun->workflowRun()->runId(),
            workflowCode: $workflowCode,
            workflowName: $definition?->name(),
            typeTone: $stepType->toneClass(),
            typeToneStyle: $stepType->toneStyle(),
            errorMessage: $stepRun->errorMessage(),
        );
    }

    /**
     * @param list<WorkflowStepRun> $stepRuns
     *
     * @return array<string, WorkflowStepRun>
     */
    private function indexLatestByStepName(array $stepRuns): array
    {
        $latest = [];

        foreach ($stepRuns as $stepRun) {
            $latest[$stepRun->stepName()] = $stepRun;
        }

        return $latest;
    }

    /**
     * @param list<WorkflowStepRun> $innerStepRuns
     */
    private function loopView(WorkflowDefinition $definition, string $loopCode, array $innerStepRuns, ?WorkflowLoopRun $loopRun): ?ActiveRunLoopView
    {
        $innerSteps = $definition->step($loopCode)->loopConfiguration()?->steps() ?? [];

        if ([] === $innerSteps) {
            return null;
        }

        $terminalCode = $definition->loopTerminal($loopCode)->code();
        $latest = [];

        foreach ($innerStepRuns as $stepRun) {
            $latest[$stepRun->stepName()][(int) $stepRun->iteration()] = $stepRun;
        }

        $completed = \count(array_filter($latest[$terminalCode] ?? [], static fn (WorkflowStepRun $stepRun): bool => $stepRun->status()->isCompleted()));
        $inFlight = [];

        foreach ($innerSteps as $innerStep) {
            $busy = array_keys(array_filter(
                $latest[$innerStep->code()] ?? [],
                static fn (WorkflowStepRun $stepRun): bool => \in_array($stepRun->status(), self::BUSY_INNER_STATUSES, true),
            ));

            if ([] !== $busy) {
                sort($busy);
                $inFlight[] = ['code' => $innerStep->code(), 'name' => $innerStep->name(), 'iterations' => self::ranges($busy)];
            }
        }

        $opened = max([0, ...array_map(static fn (array $byIteration): int => max(array_keys($byIteration)), $latest)]);

        return new ActiveRunLoopView(
            completedIterations: $loopRun?->completedCount() ?? $completed,
            totalIterations: $loopRun?->totalHint(),
            openedIterations: $loopRun?->openedCount() ?? $opened,
            inFlight: $inFlight,
            failedIteration: $loopRun?->failedIteration(),
            waitingForWork: [] !== array_filter(
                $latest[$definition->loopDriver($loopCode)->code()] ?? [],
                static fn (WorkflowStepRun $stepRun): bool => WorkflowStepRunStatus::Waiting === $stepRun->status(),
            ),
        );
    }

    /**
     * @param list<int> $iterations sorted
     */
    private static function ranges(array $iterations): string
    {
        $ranges = [];
        $start = $previous = array_shift($iterations);

        foreach ([...$iterations, null] as $iteration) {
            if ($iteration === $previous + 1) {
                $previous = $iteration;

                continue;
            }

            $ranges[] = $start === $previous ? (string) $start : \sprintf('%d–%d', $start, $previous);
            $start = $previous = $iteration;
        }

        return implode(', ', $ranges);
    }

    private function stepView(
        WorkflowStepRun $stepRun,
        ?WorkflowDefinition $definition,
        \DateTimeImmutable $now,
        ?StepProgress $progress,
        ?ActiveRunLoopView $loop = null,
    ): ActiveRunStepView {
        $startedAt = $stepRun->startedAt();

        return new ActiveRunStepView(
            code: $stepRun->stepName(),
            name: $this->resolveStepName($definition, $stepRun->stepName()),
            status: $stepRun->status()->value,
            typeTone: $this->stepTypeRegistry->get($stepRun->stepType())->toneClass(),
            typeToneStyle: $this->stepTypeRegistry->get($stepRun->stepType())->toneStyle(),
            startedAt: $startedAt,
            elapsedLabel: null !== $startedAt
                ? $this->formatDuration($this->elapsedMs($startedAt, $now))
                : null,
            progress: $progress,
            loop: $loop,
            pollAttempts: $stepRun->pollAttempts(),
            nextAttemptAt: WorkflowStepRunStatus::Waiting === $stepRun->status() ? $stepRun->nextRetryAt() : null,
            pollMessage: WorkflowStepRunStatus::Waiting === $stepRun->status() ? $stepRun->pollMessage() : null,
        );
    }

    private function activityKind(WorkflowStepRun $stepRun): string
    {
        return match ($stepRun->status()) {
            WorkflowStepRunStatus::Completed, WorkflowStepRunStatus::CompletedWithWarnings => 'completed',
            WorkflowStepRunStatus::Failed => 'failed',
            WorkflowStepRunStatus::Running => 'running',
            WorkflowStepRunStatus::Retrying, WorkflowStepRunStatus::Relaunched => 'retrying',
            WorkflowStepRunStatus::Waiting => 'waiting',
            default => 'pending',
        };
    }

    private function resolveStepName(?WorkflowDefinition $definition, string $stepCode): string
    {
        foreach ($definition?->allSteps() ?? [] as $step) {
            if ($step->code() === $stepCode) {
                return $step->name();
            }
        }

        return $stepCode;
    }

    /**
     * @param list<WorkflowStepRun> $stepRuns
     */
    private function resolveLastActivityAt(WorkflowRun $run, array $stepRuns): \DateTimeImmutable
    {
        $lastActivityAt = $run->startedAt() ?? $run->createdAt();

        foreach ($stepRuns as $stepRun) {
            $activityAt = $stepRun->finishedAt() ?? $stepRun->startedAt() ?? $stepRun->createdAt();

            if ($activityAt > $lastActivityAt) {
                $lastActivityAt = $activityAt;
            }
        }

        return $lastActivityAt;
    }

    private function elapsedMs(\DateTimeImmutable $from, \DateTimeImmutable $to): int
    {
        return max(0, (int) $to->format('Uv') - (int) $from->format('Uv'));
    }

    private function formatDuration(int $durationMs): string
    {
        $seconds = (int) floor($durationMs / 1000);

        if ($seconds < 60) {
            return \sprintf('%ds', $seconds);
        }

        $minutes = (int) floor($seconds / 60);
        $remainingSeconds = $seconds % 60;

        if ($minutes < 60) {
            return \sprintf('%dm %02ds', $minutes, $remainingSeconds);
        }

        $hours = (int) floor($minutes / 60);
        $remainingMinutes = $minutes % 60;

        return \sprintf('%dh %02dm', $hours, $remainingMinutes);
    }
}
