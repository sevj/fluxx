<?php

declare(strict_types=1);

namespace Fluxx\Workflow\Loop;

use Doctrine\ORM\EntityManagerInterface;
use Fluxx\Entity\Enum\WorkflowLoopRunStatus;
use Fluxx\Entity\Enum\WorkflowStepRunStatus;
use Fluxx\Entity\WorkflowLoopRun;
use Fluxx\Entity\WorkflowPayload;
use Fluxx\Entity\WorkflowRun;
use Fluxx\Entity\WorkflowStepRun;
use Fluxx\Workflow\Error\BusinessWorkflowException;
use Fluxx\Workflow\Error\WorkflowErrorPayloadFactory;
use Fluxx\Workflow\WorkflowDefinition;
use Fluxx\Workflow\WorkflowStepDefinition;

/**
 * Starts loops and moves them on each time one of their inner steps finishes.
 *
 * Every call runs in the transaction that saves the outcome of a step, after the run row has been
 * locked: the inner steps it returns are already claimed (their step runs exist), so two workers
 * finishing steps of the same loop at the same moment never claim the same step twice.
 */
final class LoopScheduler
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly WorkflowErrorPayloadFactory $errorPayloadFactory,
        private readonly LoopPlanner $planner = new LoopPlanner(),
    ) {
    }

    /**
     * The loop node became runnable: record its loop run and open its first iteration.
     *
     * @param list<WorkflowStepRun> $stepRuns every step run of the run, read under the run lock
     */
    public function start(WorkflowRun $workflowRun, WorkflowDefinition $definition, WorkflowStepDefinition $loop, array $stepRuns): LoopAdvance
    {
        $configuration = $loop->loopConfiguration() ?? throw new \InvalidArgumentException(sprintf('Step "%s" is not a loop.', $loop->code()));
        // A relaunch that resumes the loop from an iteration has recorded its loop run already.
        $loopRun = $this->findLoopRun($workflowRun, $loop->code());

        if ($loopRun !== null && $loopRun->status() !== WorkflowLoopRunStatus::Running) {
            return new LoopAdvance();
        }

        $loopStepRun = self::loopStepRunOf($stepRuns, $loop->code());

        if ($loopStepRun === null) {
            $loopStepRun = new WorkflowStepRun($workflowRun, $loop->type(), $loop->code(), $definition->positionOf($loop->code()));
            $this->entityManager->persist($loopStepRun);
            $stepRuns[] = $loopStepRun;
        }

        $loopStepRun->markRunning();

        if ($loopRun === null) {
            $loopRun = new WorkflowLoopRun($workflowRun, $loop->code(), $configuration->maxIterations(), $configuration->maxInFlight());
            $this->entityManager->persist($loopRun);
        }

        // Planning again never claims a step already claimed: a duplicate start message changes nothing.
        return $this->plan($workflowRun, $definition, $loopRun, $stepRuns);
    }

    /**
     * An inner step finished, completed or failed for good.
     *
     * @param list<WorkflowStepRun> $stepRuns every step run of the run, read under the run lock
     */
    public function advance(
        WorkflowRun $workflowRun,
        WorkflowDefinition $definition,
        WorkflowStepRun $finishedStepRun,
        ?LoopControl $control,
        array $stepRuns,
        bool $nothingLeft = false,
    ): LoopAdvance {
        $loop = $definition->loopOf($finishedStepRun->stepName())
            ?? throw new \InvalidArgumentException(sprintf('Step "%s" is not an inner step of a loop.', $finishedStepRun->stepName()));
        $loopRun = $this->findLoopRun($workflowRun, $loop->code());

        if ($loopRun === null || $loopRun->status() !== WorkflowLoopRunStatus::Running) {
            return new LoopAdvance();
        }

        $iteration = $finishedStepRun->iteration() ?? throw new \InvalidArgumentException('An inner step run needs an iteration.');

        if ($control !== null && $finishedStepRun->stepName() === $definition->loopDriver($loop->code())->code()) {
            if ($control->hasNext()) {
                $loopRun->recordNext($control->cursor() ?? [], $control->total());
            } else {
                // An idle driver that found nothing left opened no batch: the previous one is the last.
                $loopRun->recordLast($nothingLeft ? $iteration - 1 : $iteration);
            }
        }

        $advance = $this->plan($workflowRun, $definition, $loopRun, $stepRuns);

        if ($loop->loopConfiguration()?->pruneCompletedIterations() === true
            && $finishedStepRun->stepName() === $definition->loopTerminal($loop->code())->code()
            && $finishedStepRun->status()->isCompleted()) {
            $this->prunePayloadsOfIteration($workflowRun, $definition, $loop->code(), $iteration);
        }

        return $advance;
    }

    /**
     * @param list<WorkflowStepRun> $stepRuns
     */
    private function plan(WorkflowRun $workflowRun, WorkflowDefinition $definition, WorkflowLoopRun $loopRun, array $stepRuns): LoopAdvance
    {
        $loopCode = $loopRun->loopCode();
        $innerStepRuns = self::innerStepRunsOf($definition, $loopCode, $stepRuns);
        $progress = new LoopProgress();

        foreach ($innerStepRuns as $stepRun) {
            $progress->set((int) $stepRun->iteration(), $stepRun->stepName(), LoopStepState::fromStepRunStatus($stepRun->status()));
        }

        $plan = $this->planner->plan($definition, $loopCode, $loopRun->state(), $progress);
        $nextSteps = [];

        foreach ($plan->starts as $start) {
            $step = $definition->step($start->stepCode);
            $stepRun = new WorkflowStepRun(
                workflowRun: $workflowRun,
                stepType: $step->type(),
                stepName: $step->code(),
                position: $definition->positionOf($step->code()),
                iteration: $start->iteration,
                loopCursor: $start->opensIteration ? $start->cursor : null,
            );
            $this->entityManager->persist($stepRun);

            if ($start->opensIteration) {
                $loopRun->open($start->iteration);
            }

            $nextSteps[] = ['code' => $step->code(), 'type' => $step->type(), 'iteration' => $start->iteration];
        }

        $terminalCode = $definition->loopTerminal($loopCode)->code();
        $completedCount = count(array_filter(
            $innerStepRuns,
            static fn (WorkflowStepRun $stepRun): bool => $stepRun->stepName() === $terminalCode && $stepRun->status()->isCompleted(),
        ));
        $loopRun->recordProgress($completedCount, $progress->firstFailedIteration());

        $finishedAs = match ($plan->outcome) {
            LoopOutcome::Running => null,
            LoopOutcome::Completed => $this->complete($loopRun, $innerStepRuns, $terminalCode, $stepRuns),
            LoopOutcome::Failed => $this->fail($loopRun, $stepRuns, $this->iterationFailure($loopRun, $innerStepRuns, (int) $progress->firstFailedIteration())),
            LoopOutcome::MaxIterationsExceeded => $this->fail($loopRun, $stepRuns, new BusinessWorkflowException(sprintf(
                'Loop "%s" asked for iteration %d, past its max of %d iterations.',
                $loopCode,
                $loopRun->openedCount() + 1,
                $loopRun->maxIterations(),
            ), 'loop_max_iterations')),
        };

        return new LoopAdvance($nextSteps, $finishedAs);
    }

    /**
     * @param list<WorkflowStepRun> $innerStepRuns
     * @param list<WorkflowStepRun> $stepRuns
     */
    private function complete(WorkflowLoopRun $loopRun, array $innerStepRuns, string $terminalCode, array $stepRuns): WorkflowLoopRunStatus
    {
        $processed = 0;
        $success = 0;
        $errors = 0;
        $withWarnings = false;

        foreach ($innerStepRuns as $stepRun) {
            $withWarnings = $withWarnings || $stepRun->status() === WorkflowStepRunStatus::CompletedWithWarnings;

            if ($stepRun->stepName() === $terminalCode) {
                $processed += $stepRun->processedCount();
                $success += $stepRun->successCount();
                $errors += $stepRun->errorCount();
            }
        }

        $status = $withWarnings ? WorkflowLoopRunStatus::CompletedWithWarnings : WorkflowLoopRunStatus::Completed;
        $loopRun->finish($status);
        $loopStepRun = self::loopStepRunOf($stepRuns, $loopRun->loopCode());
        if ($loopStepRun !== null) {
            $markOutcome = $withWarnings ? $loopStepRun->markCompletedWithWarnings(...) : $loopStepRun->markCompleted(...);
            $markOutcome(processedCount: $processed, successCount: $success, errorCount: $errors, durationMs: self::elapsedMs($loopRun), memoryPeakBytes: null);
        }

        return $status;
    }

    /**
     * @param list<WorkflowStepRun> $stepRuns
     */
    /**
     * Wall-clock time of the loop: its batches overlap, so their durations do not add up to it.
     */
    private static function elapsedMs(WorkflowLoopRun $loopRun): int
    {
        return max(0, (int) round(((float) (new \DateTimeImmutable())->format('U.u') - (float) $loopRun->startedAt()->format('U.u')) * 1000));
    }

    private function fail(WorkflowLoopRun $loopRun, array $stepRuns, BusinessWorkflowException $failure): WorkflowLoopRunStatus
    {
        $loopRun->finish(WorkflowLoopRunStatus::Failed);
        self::loopStepRunOf($stepRuns, $loopRun->loopCode())?->markFailed(
            errorMessage: $failure->getMessage(),
            errorCount: 1,
            durationMs: self::elapsedMs($loopRun),
            errorPayload: $this->errorPayloadFactory->fromThrowable($failure),
        );

        return WorkflowLoopRunStatus::Failed;
    }

    /**
     * @param list<WorkflowStepRun> $innerStepRuns
     */
    private function iterationFailure(WorkflowLoopRun $loopRun, array $innerStepRuns, int $iteration): BusinessWorkflowException
    {
        foreach ($innerStepRuns as $stepRun) {
            if ($stepRun->iteration() === $iteration && LoopStepState::fromStepRunStatus($stepRun->status()) === LoopStepState::Failed) {
                return new BusinessWorkflowException(sprintf(
                    'Iteration %d of loop "%s" failed at step "%s": %s',
                    $iteration,
                    $loopRun->loopCode(),
                    $stepRun->stepName(),
                    $stepRun->errorMessage() ?? $stepRun->status()->value,
                ), 'loop_iteration_failed', ['iteration' => $iteration, 'step' => $stepRun->stepName()]);
            }
        }

        return new BusinessWorkflowException(sprintf('Iteration %d of loop "%s" failed.', $iteration, $loopRun->loopCode()), 'loop_iteration_failed');
    }

    private function prunePayloadsOfIteration(WorkflowRun $workflowRun, WorkflowDefinition $definition, string $loopCode, int $iteration): void
    {
        $innerCodes = array_map(
            static fn (WorkflowStepDefinition $step): string => $step->code(),
            $definition->step($loopCode)->loopConfiguration()?->steps() ?? [],
        );

        $this->entityManager->createQueryBuilder()
            ->delete(WorkflowPayload::class, 'workflow_payload')
            ->where('workflow_payload.workflowRun = :workflowRun')
            ->andWhere('workflow_payload.targetStepName IN (:innerCodes)')
            ->andWhere('workflow_payload.sourceStepRun IN (SELECT source_step_run.id FROM ' . WorkflowStepRun::class . ' source_step_run WHERE source_step_run.workflowRun = :workflowRun AND source_step_run.iteration = :iteration)')
            ->setParameter('workflowRun', $workflowRun)
            ->setParameter('innerCodes', $innerCodes)
            ->setParameter('iteration', $iteration)
            ->getQuery()
            ->execute();
    }

    private function findLoopRun(WorkflowRun $workflowRun, string $loopCode): ?WorkflowLoopRun
    {
        foreach ($this->entityManager->getUnitOfWork()->getScheduledEntityInsertions() as $entity) {
            if ($entity instanceof WorkflowLoopRun && $entity->workflowRun() === $workflowRun && $entity->loopCode() === $loopCode) {
                return $entity;
            }
        }

        /** @var WorkflowLoopRun|null $loopRun */
        $loopRun = $this->entityManager->createQueryBuilder()
            ->select('loop_run')
            ->from(WorkflowLoopRun::class, 'loop_run')
            ->where('loop_run.workflowRun = :workflowRun')
            ->andWhere('loop_run.loopCode = :loopCode')
            ->setParameter('workflowRun', $workflowRun)
            ->setParameter('loopCode', $loopCode)
            ->getQuery()
            ->getOneOrNullResult();

        return $loopRun;
    }

    /**
     * @param list<WorkflowStepRun> $stepRuns
     * @return list<WorkflowStepRun>
     */
    private static function innerStepRunsOf(WorkflowDefinition $definition, string $loopCode, array $stepRuns): array
    {
        $innerCodes = [];

        foreach ($definition->step($loopCode)->loopConfiguration()?->steps() ?? [] as $innerStep) {
            $innerCodes[$innerStep->code()] = true;
        }

        return array_values(array_filter(
            $stepRuns,
            static fn (WorkflowStepRun $stepRun): bool => $stepRun->iteration() !== null && isset($innerCodes[$stepRun->stepName()]),
        ));
    }

    /**
     * @param list<WorkflowStepRun> $stepRuns
     */
    private static function loopStepRunOf(array $stepRuns, string $loopCode): ?WorkflowStepRun
    {
        $latest = null;

        foreach ($stepRuns as $stepRun) {
            if ($stepRun->stepName() === $loopCode && $stepRun->iteration() === null) {
                $latest = $stepRun;
            }
        }

        return $latest;
    }
}
