<?php

declare(strict_types=1);

namespace Fluxx\Operations;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Fluxx\Entity\Enum\WorkflowStepRunStatus;
use Fluxx\Entity\WorkflowRun;
use Fluxx\Entity\WorkflowStepRun;
use Fluxx\Repository\RuntimeWorkerStateRepository;
use Fluxx\Repository\WorkflowRunRepository;
use Fluxx\Repository\WorkflowStepRunRepository;
use Fluxx\Runtime\FluxxTransports;
use Fluxx\Settings\RuntimeSettingsManager;
use Fluxx\Workflow\MessageHandler\StepMessageDispatcher;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Sends again the messages a worker may have lost between committing a step and dispatching what follows it:
 * inner steps of a loop claimed for a batch but never started, and polling steps whose next attempt is long overdue.
 *
 * A message still waiting in a backlog would run the step twice; the threshold is the stale lock timeout, as for
 * orphaned runs, and steps are required to be safe to replay.
 */
final readonly class LostStepRedispatcher
{
    private const DEFAULT_MAX_RUNS = 50;

    public function __construct(
        private WorkflowRunRepository $workflowRunRepository,
        private WorkflowStepRunRepository $workflowStepRunRepository,
        private RuntimeWorkerStateRepository $runtimeWorkerStateRepository,
        private RuntimeSettingsManager $runtimeSettingsManager,
        private MessageBusInterface $messageBus,
        private ?EntityManagerInterface $entityManager = null,
        private FluxxTransports $transports = new FluxxTransports(),
    ) {
    }

    /**
     * @return list<array{runId: string, workflowCode: string, stepCode: string, iteration: ?int}>
     */
    public function redispatch(?int $staleSeconds = null, int $maxRuns = self::DEFAULT_MAX_RUNS): array
    {
        $staleSeconds ??= max($this->runtimeSettingsManager->get()->staleLockTimeoutSeconds, 1);
        $staleThreshold = (new DateTimeImmutable())->modify(sprintf('-%d seconds', $staleSeconds));
        $candidates = $this->workflowRunRepository->findStartedActiveRuns(max($maxRuns, 1));

        if ($candidates === []) {
            return [];
        }

        $processingRunIds = $this->runtimeWorkerStateRepository->findProcessingRunIds(
            array_map(static fn (WorkflowRun $run): string => $run->runId(), $candidates),
            $staleThreshold,
            $staleThreshold,
        );
        $stepRunsByRunId = $this->workflowStepRunRepository->findOuterAndUnfinishedByWorkflowRunsGrouped($candidates);
        $workerStates = $this->runtimeWorkerStateRepository->findProcessingByRunIds(
            array_map(static fn (WorkflowRun $run): string => $run->runId(), $candidates),
        );
        $redispatched = [];

        foreach ($candidates as $run) {
            $runIsProcessed = in_array($run->runId(), $processingRunIds, true);

            foreach ($stepRunsByRunId[$run->runId()] ?? [] as $stepRun) {
                if (!self::isLost($stepRun, $staleThreshold)) {
                    continue;
                }

                // Claimed batches and overdue waits are sent again only in a run no worker handles. A batch step left
                // running is judged on its own: other batches of the run may still go on while its worker is dead.
                $lost = $stepRun->status() === WorkflowStepRunStatus::Running
                    ? !self::isHeldByLiveWorker($stepRun, $workerStates, $staleThreshold)
                    : !$runIsProcessed;

                if (!$lost) {
                    continue;
                }

                // A step still marked running is skipped by the runtime: it becomes a retry first.
                if ($stepRun->status() === WorkflowStepRunStatus::Running) {
                    $stepRun->markInterrupted(new DateTimeImmutable(), 'The worker running this step stopped before saving its outcome: it is run again.');
                    $this->entityManager?->flush();
                }

                StepMessageDispatcher::dispatch(
                    $this->messageBus,
                    $run->runId(),
                    $stepRun->stepName(),
                    stamps: $this->transports->continuationStamps(),
                    iteration: $stepRun->iteration(),
                );
                $redispatched[] = [
                    'runId' => $run->runId(),
                    'workflowCode' => $run->workflowName(),
                    'stepCode' => $stepRun->stepName(),
                    'iteration' => $stepRun->iteration(),
                ];
            }
        }

        return $redispatched;
    }

    /**
     * Whether a live worker is on this very step run: processing its run and step, since the moment it started,
     * with a heartbeat or a processing start fresher than the threshold.
     *
     * @param list<\Fluxx\Entity\RuntimeWorkerState> $workerStates
     */
    private static function isHeldByLiveWorker(WorkflowStepRun $stepRun, array $workerStates, DateTimeImmutable $staleThreshold): bool
    {
        $runId = $stepRun->workflowRun()->runId();
        $startedAt = $stepRun->startedAt()?->getTimestamp() ?? 0;

        foreach ($workerStates as $workerState) {
            if ($workerState->runId() !== $runId || $workerState->stepCode() !== $stepRun->stepName()) {
                continue;
            }

            $processingStartedAt = $workerState->startedProcessingAt();

            // Another batch of the same step started later on that worker: it is not this one.
            if ($processingStartedAt === null || abs($processingStartedAt->getTimestamp() - $startedAt) > 5) {
                continue;
            }

            if ($workerState->lastHeartbeatAt() >= $staleThreshold || $processingStartedAt >= $staleThreshold) {
                return true;
            }
        }

        return false;
    }

    private static function isLost(WorkflowStepRun $stepRun, DateTimeImmutable $staleThreshold): bool
    {
        // A batch step still marked running in a run no live worker handles: its worker died mid-step (SIGKILL, OOM).
        if ($stepRun->status() === WorkflowStepRunStatus::Running && $stepRun->iteration() !== null) {
            return $stepRun->startedAt() !== null && $stepRun->startedAt() < $staleThreshold;
        }

        // Claimed by its loop, so its message was due right after the claim.
        if ($stepRun->status() === WorkflowStepRunStatus::Pending && $stepRun->iteration() !== null && $stepRun->startedAt() === null) {
            return $stepRun->createdAt() < $staleThreshold;
        }

        if ($stepRun->status() === WorkflowStepRunStatus::Waiting) {
            return $stepRun->nextRetryAt() !== null && $stepRun->nextRetryAt() < $staleThreshold;
        }

        return false;
    }
}
