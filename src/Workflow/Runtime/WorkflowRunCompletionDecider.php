<?php

declare(strict_types=1);

namespace Fluxx\Workflow\Runtime;

use Fluxx\Entity\Enum\WorkflowRunStatus;
use Fluxx\Entity\Enum\WorkflowStepRunStatus;
use Fluxx\Entity\WorkflowStepRun;
use Fluxx\Workflow\WorkflowDefinition;

final class WorkflowRunCompletionDecider
{
    /**
     * @var array<string, string>
     */
    private array $stepStates = [];

    /**
     * @param array<string, WorkflowStepRun> $latestStepRunsByCode
     * @param list<string>                   $targetStepCodes
     */
    public function decide(WorkflowDefinition $definition, array $latestStepRunsByCode, array $targetStepCodes): ?WorkflowRunStatus
    {
        $this->stepStates = [];
        $completedCount = 0;
        $hasWarningStep = false;
        $failedCount = 0;
        $hasRunningStep = false;
        $hasRunnablePendingStep = false;
        $hasWaitingPendingStep = false;

        foreach ($targetStepCodes as $stepCode) {
            $stepState = $this->resolveStepState($definition, $latestStepRunsByCode, $stepCode);

            if ('completed' === $stepState) {
                ++$completedCount;
                $hasWarningStep = $hasWarningStep || WorkflowStepRunStatus::CompletedWithWarnings === $latestStepRunsByCode[$stepCode]->status();
                continue;
            }

            if ('failed' === $stepState) {
                ++$failedCount;
                continue;
            }

            if ('running' === $stepState || 'retrying' === $stepState) {
                $hasRunningStep = true;
                continue;
            }

            if ('runnable' === $stepState) {
                $hasRunnablePendingStep = true;
                continue;
            }

            if ('waiting' === $stepState) {
                $hasWaitingPendingStep = true;
            }
        }

        if ($completedCount === \count($targetStepCodes)) {
            return $hasWarningStep ? WorkflowRunStatus::CompletedWithWarnings : WorkflowRunStatus::Completed;
        }

        if ($hasRunningStep || $hasRunnablePendingStep || $hasWaitingPendingStep) {
            return null;
        }

        if (0 === $failedCount) {
            return null;
        }

        if ($completedCount > 0) {
            return WorkflowRunStatus::PartiallyFailed;
        }

        return WorkflowRunStatus::Failed;
    }

    /**
     * @param array<string, WorkflowStepRun> $latestStepRunsByCode
     */
    private function resolveStepState(
        WorkflowDefinition $definition,
        array $latestStepRunsByCode,
        string $stepCode,
    ): string {
        if (isset($this->stepStates[$stepCode])) {
            return $this->stepStates[$stepCode];
        }

        $stepRun = $latestStepRunsByCode[$stepCode] ?? null;
        $status = $stepRun?->status();

        if (true === $status?->isCompleted()) {
            return $this->stepStates[$stepCode] = 'completed';
        }

        if (WorkflowStepRunStatus::Failed === $status) {
            return $this->stepStates[$stepCode] = 'failed';
        }

        if (WorkflowStepRunStatus::Cancelled === $status) {
            return $this->stepStates[$stepCode] = 'failed';
        }

        if (WorkflowStepRunStatus::Running === $status || WorkflowStepRunStatus::Waiting === $status) {
            return $this->stepStates[$stepCode] = 'running';
        }

        if (WorkflowStepRunStatus::Retrying === $status) {
            return $this->stepStates[$stepCode] = 'retrying';
        }

        $dependencyStates = array_map(
            fn (string $dependencyCode): string => $this->resolveStepState($definition, $latestStepRunsByCode, $dependencyCode),
            $definition->step($stepCode)->dependsOn(),
        );

        if ([] === $dependencyStates || $this->allDependenciesCompleted($dependencyStates)) {
            return $this->stepStates[$stepCode] = 'runnable';
        }

        foreach ($dependencyStates as $dependencyState) {
            if (\in_array($dependencyState, ['running', 'retrying', 'waiting', 'runnable'], true)) {
                return $this->stepStates[$stepCode] = 'waiting';
            }
        }

        return $this->stepStates[$stepCode] = 'blocked';
    }

    /**
     * @param list<string> $dependencyStates
     */
    private function allDependenciesCompleted(array $dependencyStates): bool
    {
        foreach ($dependencyStates as $dependencyState) {
            if ('completed' !== $dependencyState) {
                return false;
            }
        }

        return true;
    }
}
