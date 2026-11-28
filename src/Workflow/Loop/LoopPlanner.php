<?php

declare(strict_types=1);

namespace Fluxx\Workflow\Loop;

use Fluxx\Workflow\WorkflowDefinition;
use Fluxx\Workflow\WorkflowStepDefinition;

/**
 * Decides, from the state of a loop, which inner steps to start now and whether the loop is over.
 *
 * It has no side effect: the caller holds the loop run lock, claims every start it returns by
 * creating its step run, then dispatches them after commit. Planning again from the new state
 * never returns a step already claimed.
 */
final class LoopPlanner
{
    public function plan(WorkflowDefinition $definition, string $loopCode, LoopRunState $state, LoopProgress $progress): LoopPlan
    {
        $configuration = $definition->step($loopCode)->loopConfiguration()
            ?? throw new \InvalidArgumentException(\sprintf('Step "%s" is not a loop.', $loopCode));
        $driver = $definition->loopDriver($loopCode);
        $terminal = $definition->loopTerminal($loopCode);

        // A driver that found nothing left closes the loop on the batch before its own: nothing runs past it.
        $runnableCount = null === $state->lastIteration ? $state->openedCount : min($state->openedCount, $state->lastIteration);
        $starts = $this->startInnerSteps($definition, $loopCode, $driver, $runnableCount, $progress);
        $completedCount = $this->completedIterationCount($terminal, $state->openedCount, $progress);

        // Iterations in flight run to completion; no iteration opens after a failure.
        if (null !== $progress->firstFailedIteration()) {
            $stillActive = $progress->hasActiveStep() || [] !== $starts;

            return new LoopPlan($starts, $stillActive ? LoopOutcome::Running : LoopOutcome::Failed);
        }

        if (null !== $state->lastIteration) {
            return new LoopPlan($starts, $completedCount >= $state->lastIteration ? LoopOutcome::Completed : LoopOutcome::Running);
        }

        $canOpen = 0 === $state->openedCount
            || (null !== $state->nextCursor && LoopStepState::Completed === $progress->state($state->openedCount, $driver->code()));

        if (!$canOpen || $state->openedCount - $completedCount >= $configuration->maxInFlight()) {
            return new LoopPlan($starts, LoopOutcome::Running);
        }

        // Past the last allowed iteration, the loop fails once the iterations in flight have finished.
        if ($state->openedCount >= $configuration->maxIterations()) {
            $stillActive = $progress->hasActiveStep() || [] !== $starts;

            return new LoopPlan($starts, $stillActive ? LoopOutcome::Running : LoopOutcome::MaxIterationsExceeded);
        }

        $starts[] = new LoopStepStart($driver->code(), $state->openedCount + 1, opensIteration: true, cursor: $state->nextCursor);

        return new LoopPlan($starts, LoopOutcome::Running);
    }

    /**
     * Inner steps after the driver whose dependencies completed within their iteration, lowest iterations first,
     * as long as their concurrency allows.
     *
     * @return list<LoopStepStart>
     */
    private function startInnerSteps(
        WorkflowDefinition $definition,
        string $loopCode,
        WorkflowStepDefinition $driver,
        int $openedCount,
        LoopProgress $progress,
    ): array {
        $starts = [];

        foreach ($definition->allSteps() as $step) {
            if ($step->code() === $driver->code() || $definition->loopOf($step->code())?->code() !== $loopCode) {
                continue;
            }

            $active = $progress->activeCount($step->code());
            $concurrency = $step->concurrency();

            for ($iteration = 1; $iteration <= $openedCount; ++$iteration) {
                if (null !== $concurrency && $active >= $concurrency) {
                    break;
                }

                if (null !== $progress->state($iteration, $step->code()) || !$this->dependenciesCompleted($step, $iteration, $progress)) {
                    continue;
                }

                // Strictly ordered: an iteration waits for the previous one to complete this step.
                if (1 === $concurrency && $iteration > 1 && LoopStepState::Completed !== $progress->state($iteration - 1, $step->code())) {
                    break;
                }

                $starts[] = new LoopStepStart($step->code(), $iteration);
                ++$active;
            }
        }

        return $starts;
    }

    private function dependenciesCompleted(WorkflowStepDefinition $step, int $iteration, LoopProgress $progress): bool
    {
        foreach ($step->dependsOn() as $dependencyCode) {
            if (LoopStepState::Completed !== $progress->state($iteration, $dependencyCode)) {
                return false;
            }
        }

        return true;
    }

    private function completedIterationCount(WorkflowStepDefinition $terminal, int $openedCount, LoopProgress $progress): int
    {
        $count = 0;

        for ($iteration = 1; $iteration <= $openedCount; ++$iteration) {
            if (LoopStepState::Completed === $progress->state($iteration, $terminal->code())) {
                ++$count;
            }
        }

        return $count;
    }
}
