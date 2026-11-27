<?php

declare(strict_types=1);

namespace Fluxx\Workflow\Relaunch;

use Fluxx\Workflow\WorkflowDefinition;
use InvalidArgumentException;

final class WorkflowRelaunchPlanner
{
    /**
     * @param int|null $fromIteration with a loop as restart step: the iteration it resumes from, keeping the ones before
     */
    public function plan(
        WorkflowDefinition $definition,
        WorkflowRelaunchMode $mode,
        ?string $restartStepCode = null,
        ?int $fromIteration = null,
    ): WorkflowRelaunchPlan {
        if ($fromIteration !== null && $mode === WorkflowRelaunchMode::Full) {
            throw new InvalidArgumentException('An iteration to resume from needs a loop as restart step.');
        }

        if ($mode === WorkflowRelaunchMode::Full) {
            return new WorkflowRelaunchPlan(
                mode: $mode,
                entryStepCodes: array_map(
                    static fn ($step): string => $step->code(),
                    $definition->rootSteps(),
                ),
                targetStepCodes: array_map(
                    static fn ($step): string => $step->code(),
                    $definition->steps(),
                ),
                preservedStepCodes: [],
            );
        }

        if ($restartStepCode === null || trim($restartStepCode) === '') {
            throw new InvalidArgumentException(sprintf(
                'A restart step is required for relaunch mode "%s".',
                $mode->value,
            ));
        }

        $restartStepCode = trim($restartStepCode);
        $loop = $definition->loopOf($restartStepCode);

        if ($loop !== null) {
            throw new InvalidArgumentException(sprintf(
                'Step "%s" belongs to loop "%s": relaunch the loop, from the iteration to replay.',
                $restartStepCode,
                $loop->code(),
            ));
        }

        if ($fromIteration !== null && !$definition->step($restartStepCode)->isLoop()) {
            throw new InvalidArgumentException(sprintf('Step "%s" is not a loop: it has no iteration to resume from.', $restartStepCode));
        }

        if ($fromIteration !== null && $fromIteration < 1) {
            throw new InvalidArgumentException('The iteration to resume from must be positive.');
        }

        return new WorkflowRelaunchPlan(
            mode: $mode,
            entryStepCodes: [$restartStepCode],
            targetStepCodes: array_map(
                static fn ($step): string => $step->code(),
                $definition->descendantsOf($restartStepCode),
            ),
            preservedStepCodes: array_map(
                static fn ($step): string => $step->code(),
                $definition->ancestorsOf($restartStepCode),
            ),
            loopRestarts: $fromIteration !== null && $fromIteration > 1 ? [$restartStepCode => $fromIteration] : [],
        );
    }

    /**
     * Restarts every step that did not complete, from the first ones whose dependencies all
     * completed, and keeps every completed step outside their descendants, whatever its branch.
     *
     * A loop it restarts resumes from the iteration given in $loopResumeIterations, its first incomplete one,
     * and keeps the iterations before it.
     *
     * @param list<string> $completedStepCodes
     * @param array<string, int> $loopResumeIterations
     */
    public function planResume(WorkflowDefinition $definition, array $completedStepCodes, array $loopResumeIterations = []): WorkflowRelaunchPlan
    {
        $completed = array_fill_keys($completedStepCodes, true);
        $entryStepCodes = [];

        foreach ($definition->steps() as $step) {
            if (isset($completed[$step->code()])) {
                continue;
            }

            $dependenciesCompleted = array_filter(
                $step->dependsOn(),
                static fn (string $dependencyCode): bool => !isset($completed[$dependencyCode]),
            ) === [];

            if ($dependenciesCompleted) {
                $entryStepCodes[] = $step->code();
            }
        }

        if ($entryStepCodes === []) {
            throw new InvalidArgumentException(sprintf(
                'Workflow "%s" has no step left to resume.',
                $definition->code(),
            ));
        }

        $targets = [];
        foreach ($entryStepCodes as $entryStepCode) {
            foreach ($definition->descendantsOf($entryStepCode) as $descendant) {
                $targets[$descendant->code()] = true;
            }
        }

        $targetStepCodes = [];
        $preservedStepCodes = [];
        foreach ($definition->steps() as $step) {
            if (isset($targets[$step->code()])) {
                $targetStepCodes[] = $step->code();
            } else {
                $preservedStepCodes[] = $step->code();
            }
        }

        return new WorkflowRelaunchPlan(
            mode: WorkflowRelaunchMode::Resume,
            entryStepCodes: $entryStepCodes,
            targetStepCodes: $targetStepCodes,
            preservedStepCodes: $preservedStepCodes,
            loopRestarts: array_filter(
                $loopResumeIterations,
                static fn (int $iteration, string $loopCode): bool => $iteration > 1 && in_array($loopCode, $entryStepCodes, true),
                ARRAY_FILTER_USE_BOTH,
            ),
        );
    }
}
