<?php

declare(strict_types=1);

namespace Fluxx\Workflow\Cancellation;

use Doctrine\ORM\EntityManagerInterface;
use Fluxx\Entity\Enum\WorkflowLoopRunStatus;
use Fluxx\Entity\Enum\WorkflowStepRunStatus;
use Fluxx\Entity\WorkflowLoopRun;
use Fluxx\Repository\WorkflowRunRepository;
use Fluxx\Repository\WorkflowStepRunRepository;
use Fluxx\Workflow\Lock\WorkflowExecutionLockManager;
use RuntimeException;

final readonly class WorkflowCancellationService
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private WorkflowRunRepository $workflowRunRepository,
        private WorkflowStepRunRepository $workflowStepRunRepository,
        private WorkflowExecutionLockManager $workflowExecutionLockManager,
    ) {
    }

    public function cancel(
        string $runId,
        string $trigger = 'ui',
        ?string $reason = null,
        ?string $operatorUser = null,
    ): bool {
        $workflowRun = $this->workflowRunRepository->findOneByRunId($runId);

        if ($workflowRun === null) {
            throw new RuntimeException(sprintf('Workflow run "%s" was not found.', $runId));
        }

        // Same lock as the runtime's finalization, taken first: a cancel landing while a worker finalizes
        // the run waits for it instead of deadlocking on the execution lock row.
        return $this->entityManager->wrapInTransaction(function () use ($workflowRun, $trigger, $reason, $operatorUser): bool {
            $stepRuns = $this->workflowStepRunRepository->lockRunAndFindStepRunsOrdered($workflowRun);

            $this->entityManager->refresh($workflowRun);

            if (!$workflowRun->status()->isActive()) {
                return false;
            }

            $metadata = $workflowRun->metadata();
            unset($metadata['error']);
            $metadata['cancellation'] = [
                'trigger' => $trigger,
                'reason' => $reason,
                'operator_user' => $operatorUser,
                'cancelled_at' => (new \DateTimeImmutable())->format(DATE_ATOM),
            ];
            $workflowRun->replaceMetadata($metadata);
            $workflowRun->markCancelled();

            // Every step run, not only the latest of each step: inner steps of a loop have one per iteration.
            foreach ($stepRuns as $stepRun) {
                if (in_array($stepRun->status(), [
                    WorkflowStepRunStatus::Pending,
                    WorkflowStepRunStatus::Relaunched,
                    WorkflowStepRunStatus::Retrying,
                    WorkflowStepRunStatus::Waiting,
                ], true)) {
                    $stepRun->markCancelled();
                }
            }

            /** @var list<WorkflowLoopRun> $runningLoops */
            $runningLoops = $this->entityManager->createQueryBuilder()
                ->select('loop_run')
                ->from(WorkflowLoopRun::class, 'loop_run')
                ->where('loop_run.workflowRun = :workflowRun')
                ->andWhere('loop_run.status = :running')
                ->setParameter('workflowRun', $workflowRun)
                ->setParameter('running', WorkflowLoopRunStatus::Running)
                ->getQuery()
                ->getResult();

            foreach ($runningLoops as $loopRun) {
                $loopRun->finish(WorkflowLoopRunStatus::Cancelled);
            }

            $this->workflowExecutionLockManager->releaseForRun($workflowRun, 'cancelled');
            $this->entityManager->flush();

            return true;
        });
    }
}
