<?php

declare(strict_types=1);

namespace Fluxx\Operations;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Fluxx\Entity\Enum\WorkflowStepRunStatus;
use Fluxx\Entity\WorkflowRun;
use Fluxx\Entity\WorkflowStepRun;
use Fluxx\Repository\RuntimeWorkerStateRepository;
use Fluxx\Repository\WorkflowExecutionLockStoreInterface;
use Fluxx\Repository\WorkflowRunRepository;
use Fluxx\Repository\WorkflowStepRunRepository;
use Fluxx\Settings\RuntimeSettingsManager;

/**
 * Closes workflow runs that can no longer make progress.
 *
 * A run becomes an orphan when its worker died (crash, OOM, container loss)
 * or its messages were consumed elsewhere: it stays `running` or `retrying`
 * forever while nothing executes it anymore. A run that has not started
 * (`pending`, `relaunched`) is never an orphan: its first message waits in the
 * queue, and a long backlog must not fail it; one whose message was lost is
 * cancelled by hand. This operation finalizes
 * those runs as failed so the delivered steps become no-ops and the run fades
 * out of the live views.
 *
 * A run is skipped when a processing worker still claims it (fresh heartbeat
 * between steps, or a step started recently and still mid-flight), or when its
 * last recorded activity is younger than the staleness window.
 *
 * Synchronous (in-process) runs are treated with the activity signal alone:
 * they have no worker to claim them, but they keep recording step runs back to
 * back while their host process lives. A stalled synchronous run is therefore
 * finalized on the same activity criterion.
 */
final readonly class OrphanRunFinisher
{
    private const DEFAULT_MAX_RUNS = 50;

    public function __construct(
        private EntityManagerInterface $entityManager,
        private WorkflowRunRepository $workflowRunRepository,
        private WorkflowStepRunRepository $workflowStepRunRepository,
        private WorkflowExecutionLockStoreInterface $workflowExecutionLockRepository,
        private RuntimeWorkerStateRepository $runtimeWorkerStateRepository,
        private RuntimeSettingsManager $runtimeSettingsManager,
    ) {
    }

    /**
     * @param list<string> $sparedRunIds runs left alone this time, such as those whose lost steps were just sent again
     * @return list<array{runId: string, workflowCode: string, failedSteps: int, staleSeconds: int}>
     */
    public function finishOrphanRuns(?int $staleSeconds = null, int $maxRuns = self::DEFAULT_MAX_RUNS, array $sparedRunIds = []): array
    {
        $staleSeconds ??= max($this->runtimeSettingsManager->get()->staleLockTimeoutSeconds, 1);
        $now = new DateTimeImmutable();
        $staleThreshold = $now->modify(sprintf('-%d seconds', $staleSeconds));

        // Started runs only: a queued one is not an orphan, and must not use up the limit.
        $candidates = $this->workflowRunRepository->findStartedActiveRuns(max($maxRuns, 1));

        if ($candidates === []) {
            return [];
        }

        $processingRunIds = $this->runtimeWorkerStateRepository->findProcessingRunIds(
            array_map(static fn (WorkflowRun $run): string => $run->runId(), $candidates),
            $staleThreshold,
            $staleThreshold,
        );

        $processed = [];
        $finished = [];

        foreach ($candidates as $run) {
            // A run whose lost steps were just sent again gets its chance to go on.
            if (in_array($run->runId(), $processingRunIds, true) || in_array($run->runId(), $sparedRunIds, true)) {
                continue;
            }

            // Finished batches of loops matter only through the last activity they bring, read without loading them.
            $stepRuns = $this->workflowStepRunRepository->findOuterAndUnfinishedByWorkflowRunsGrouped([$run])[$run->runId()] ?? [];
            $lastStepActivityAt = $this->workflowStepRunRepository->findLastStepActivityByWorkflowRuns([$run])[$run->runId()] ?? null;

            $lastActivityAt = $run->lastActivityAt($stepRuns);

            if (($lastStepActivityAt !== null && $lastStepActivityAt > $lastActivityAt ? $lastStepActivityAt : $lastActivityAt) >= $staleThreshold) {
                continue;
            }

            if ($this->hasScheduledRetry($stepRuns, $now)) {
                continue;
            }

            $failedSteps = $this->failPendingStepRuns($stepRuns, $now, $staleSeconds);
            $run->markFailed(
                sprintf(
                    'Execution interrupted automatically: no worker activity for %d second(s).',
                    $staleSeconds,
                ),
                $now,
            );

            $lock = $this->workflowExecutionLockRepository->findActiveByOwnerRunId($run->runId());
            $lock?->release('orphan_run_finalized');

            $finished[] = [
                'runId' => $run->runId(),
                'workflowCode' => $run->workflowName(),
                'failedSteps' => $failedSteps,
                'staleSeconds' => $staleSeconds,
            ];
            $processed[] = $run;
        }

        if ($processed !== []) {
            $this->entityManager->flush();
        }

        return $finished;
    }

    /**
     * @param list<WorkflowStepRun> $stepRuns
     */
    private function hasScheduledRetry(array $stepRuns, DateTimeImmutable $now): bool
    {
        foreach ($stepRuns as $stepRun) {
            if (in_array($stepRun->status(), [WorkflowStepRunStatus::Retrying, WorkflowStepRunStatus::Waiting], true) && $stepRun->nextRetryAt() !== null && $stepRun->nextRetryAt() > $now) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param list<WorkflowStepRun> $stepRuns
     */
    private function failPendingStepRuns(array $stepRuns, DateTimeImmutable $finishedAt, int $staleSeconds): int
    {
        $failedSteps = 0;

        foreach ($stepRuns as $stepRun) {
            if ($stepRun->finishedAt() !== null) {
                continue;
            }

            if (!in_array($stepRun->status(), [
                WorkflowStepRunStatus::Running,
                WorkflowStepRunStatus::Relaunched,
                WorkflowStepRunStatus::Retrying,
                WorkflowStepRunStatus::Waiting,
                WorkflowStepRunStatus::Pending,
            ], true)) {
                continue;
            }

            $stepRun->markFailed(
                sprintf(
                    'Execution interrupted automatically: no worker activity for %d second(s).',
                    $staleSeconds,
                ),
                finishedAt: $finishedAt,
            );
            ++$failedSteps;
        }

        return $failedSteps;
    }
}
