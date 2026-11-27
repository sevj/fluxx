<?php

declare(strict_types=1);

namespace Fluxx\Operations;

use DateTimeImmutable;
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
        $stepRunsByRunId = $this->workflowStepRunRepository->findByWorkflowRunsGrouped($candidates);
        $redispatched = [];

        foreach ($candidates as $run) {
            if (in_array($run->runId(), $processingRunIds, true)) {
                continue;
            }

            foreach ($stepRunsByRunId[$run->runId()] ?? [] as $stepRun) {
                if (!self::isLost($stepRun, $staleThreshold)) {
                    continue;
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

    private static function isLost(WorkflowStepRun $stepRun, DateTimeImmutable $staleThreshold): bool
    {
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
