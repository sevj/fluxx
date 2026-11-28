<?php

declare(strict_types=1);

namespace Fluxx\Ui;

use Fluxx\Entity\Enum\WorkflowRunStatus;
use Fluxx\Entity\Enum\WorkflowStepRunStatus;
use Fluxx\Entity\Enum\WorkflowStepType;
use Fluxx\Entity\WorkflowRun;
use Fluxx\Entity\WorkflowStepRun;
use Fluxx\StepType\StepTypeRegistry;
use Fluxx\Workflow\SynchronizationRegistry;
use Fluxx\Workflow\WorkflowDefinition;

final readonly class RunTimeline
{
    public function __construct(
        private SynchronizationRegistry $registry,
        private StepTypeRegistry $stepTypeRegistry,
    ) {
    }

    /**
     * @param list<WorkflowStepRun> $stepRuns
     */
    public function for(WorkflowRun $run, array $stepRuns): RunTimelineView
    {
        $now = new \DateTimeImmutable();
        $terminalStatuses = [
            WorkflowRunStatus::Completed,
            WorkflowRunStatus::CompletedWithWarnings,
            WorkflowRunStatus::Failed,
            WorkflowRunStatus::PartiallyFailed,
            WorkflowRunStatus::Cancelled,
        ];
        $isTerminal = \in_array($run->status(), $terminalStatuses, true);

        $definition = $this->registry->has($run->workflowName())
            ? $this->registry->get($run->workflowName())->definition()
            : null;

        $windowStart = $run->startedAt() ?? $run->createdAt();
        $windowEnd = $isTerminal ? ($run->finishedAt() ?? $now) : $now;
        $isLive = !$isTerminal;

        // One row per step of the workflow graph: the iterations of a loop are drawn within its row.
        $innerStepRuns = array_values(array_filter($stepRuns, static fn (WorkflowStepRun $stepRun): bool => null !== $stepRun->iteration()));
        $stepRuns = array_values(array_filter($stepRuns, static fn (WorkflowStepRun $stepRun): bool => null === $stepRun->iteration()));

        $indexed = $this->indexStepRuns($stepRuns);
        $widthMs = $this->resolveWidthMs($indexed, $isTerminal, $now);
        $dependencies = $this->resolveDependencies($indexed, $definition);
        $levels = $this->resolveLevels($dependencies);

        // Real start times when the steps have them; otherwise the position a step would
        // have if it started as soon as its dependencies finished.
        $origin = $windowStart;
        foreach ($indexed as $stepRun) {
            if (null !== $stepRun->startedAt() && $stepRun->startedAt() < $origin) {
                $origin = $stepRun->startedAt();
            }
        }

        $simulatedOffsetMs = $this->resolveStartOffsets($indexed, $dependencies, $widthMs);
        $startOffsetMs = [];
        foreach ($indexed as $code => $stepRun) {
            $startOffsetMs[$code] = null !== $stepRun->startedAt()
                ? $this->dateDiffMs($stepRun->startedAt(), $origin)
                : ($simulatedOffsetMs[$code] ?? 0);
        }

        $totalMs = 1;
        foreach ($widthMs as $code => $width) {
            if (null === $width) {
                continue;
            }
            $end = ($startOffsetMs[$code] ?? 0) + $width;
            if ($end > $totalMs) {
                $totalMs = $end;
            }
        }

        foreach ($innerStepRuns as $innerStepRun) {
            $innerWidth = $this->widthOf($innerStepRun, $isTerminal, $now);

            if (null !== $innerStepRun->startedAt() && null !== $innerWidth) {
                $totalMs = max($totalMs, $this->dateDiffMs($innerStepRun->startedAt(), $origin) + $innerWidth);
            }
        }

        $hasTiming = false;
        foreach ($widthMs as $width) {
            if (null !== $width && $width > 0) {
                $hasTiming = true;
                break;
            }
        }

        $stepViews = [];
        foreach ($stepRuns as $stepRun) {
            $code = $stepRun->stepName();
            $stepType = $this->stepTypeRegistry->get($stepRun->stepType());
            $startedAt = $stepRun->startedAt();
            $finishedAt = $stepRun->finishedAt();
            $isRunning = null !== $startedAt && null === $finishedAt && !$isTerminal;
            $width = $widthMs[$code] ?? null;
            $offset = $startOffsetMs[$code] ?? 0;

            $leftPercent = null;
            $widthPercent = null;

            if (null !== $width) {
                $leftPercent = max(0.0, min(100.0, ($offset / $totalMs) * 100.0));
                $rawWidth = ($width / $totalMs) * 100.0;
                $rawWidth = max(0.0, min(max(0.0, 100.0 - $leftPercent), $rawWidth));
                $widthPercent = max($width > 0 ? 0.5 : 0.0, $rawWidth);
            }

            $stepViews[] = new RunTimelineStepView(
                code: $code,
                name: $this->resolveStepName($definition, $code),
                status: $stepRun->status()->value,
                typeTone: $stepType->toneClass(),
                typeToneStyle: $stepType->toneStyle(),
                position: $stepRun->position(),
                startedAt: $startedAt,
                finishedAt: $finishedAt,
                durationMs: $stepRun->durationMs(),
                leftPercent: $leftPercent,
                widthPercent: $widthPercent,
                isRunning: $isRunning,
                level: $levels[$code] ?? 0,
                loop: null !== $definition && $stepRun->stepType() === WorkflowStepType::Loop->value
                    ? $this->loopView($definition, $code, $innerStepRuns, $origin, $totalMs, $isTerminal, $now)
                    : null,
            );
        }

        // Chronological order: parallel branches end up as neighbouring rows with overlapping bars.
        usort($stepViews, static function (RunTimelineStepView $a, RunTimelineStepView $b) use ($startOffsetMs): int {
            return [$startOffsetMs[$a->code()] ?? 0, $a->level(), $a->position()]
                <=> [$startOffsetMs[$b->code()] ?? 0, $b->level(), $b->position()];
        });

        return new RunTimelineView(
            windowStart: $windowStart,
            windowEnd: $windowEnd,
            totalDurationMs: $totalMs,
            isLive: $isLive,
            hasTiming: $hasTiming,
            steps: $stepViews,
        );
    }

    /**
     * @param list<WorkflowStepRun> $stepRuns
     *
     * @return array<string, WorkflowStepRun>
     */
    private function indexStepRuns(array $stepRuns): array
    {
        $indexed = [];
        foreach ($stepRuns as $stepRun) {
            $indexed[$stepRun->stepName()] = $stepRun;
        }

        return $indexed;
    }

    /**
     * @param array<string, WorkflowStepRun> $indexed
     *
     * @return array<string, ?int>
     */
    private function resolveWidthMs(array $indexed, bool $isTerminal, \DateTimeImmutable $now): array
    {
        $widths = [];
        foreach ($indexed as $code => $stepRun) {
            $finishedAt = $stepRun->finishedAt();
            $startedAt = $stepRun->startedAt();
            $duration = $stepRun->durationMs();

            if (null !== $duration) {
                $widths[$code] = max(0, $duration);
                continue;
            }

            if (null !== $startedAt && null !== $finishedAt) {
                $widths[$code] = max(0, $this->dateDiffMs($finishedAt, $startedAt));
                continue;
            }

            if (null !== $startedAt && !$isTerminal) {
                $widths[$code] = max(0, $this->dateDiffMs($now, $startedAt));
                continue;
            }

            $widths[$code] = null;
        }

        return $widths;
    }

    /**
     * @param array<string, list<string>> $dependencies
     *
     * @return array<string, int>
     */
    private function resolveLevels(array $dependencies): array
    {
        $levels = [];

        $resolve = static function (string $code, array $trail) use (&$resolve, &$levels, $dependencies): int {
            if (isset($levels[$code])) {
                return $levels[$code];
            }

            $level = 0;
            foreach ($dependencies[$code] ?? [] as $depCode) {
                if (isset($trail[$depCode]) || !isset($dependencies[$depCode])) {
                    continue;
                }

                $level = max($level, $resolve($depCode, $trail + [$code => true]) + 1);
            }

            return $levels[$code] = $level;
        };

        foreach (array_keys($dependencies) as $code) {
            $resolve($code, []);
        }

        return $levels;
    }

    /**
     * @param array<string, WorkflowStepRun> $indexed
     * @param array<string, list<string>>    $dependencies
     * @param array<string, ?int>            $widthMs
     *
     * @return array<string, int>
     */
    private function resolveStartOffsets(array $indexed, array $dependencies, array $widthMs): array
    {
        $offsets = [];
        $pending = array_keys($indexed);

        while ([] !== $pending) {
            $progressed = false;

            foreach ($pending as $index => $code) {
                $deps = $dependencies[$code] ?? [];
                $ready = true;

                foreach ($deps as $depCode) {
                    if (!isset($offsets[$depCode])) {
                        $ready = false;
                        break;
                    }
                }

                if (!$ready) {
                    continue;
                }

                $offset = 0;
                foreach ($deps as $depCode) {
                    $depWidth = $widthMs[$depCode] ?? 0;
                    $candidate = ($offsets[$depCode] ?? 0) + max(0, $depWidth);
                    if ($candidate > $offset) {
                        $offset = $candidate;
                    }
                }

                $offsets[$code] = $offset;
                unset($pending[$index]);
                $progressed = true;
            }

            if (!$progressed) {
                foreach ($pending as $code) {
                    $offsets[$code] = 0;
                }
                break;
            }
        }

        return $offsets;
    }

    /**
     * @param array<string, WorkflowStepRun> $indexed
     *
     * @return array<string, list<string>>
     */
    private function resolveDependencies(array $indexed, ?WorkflowDefinition $definition): array
    {
        $dependencies = [];

        if (null === $definition) {
            return $dependencies;
        }

        foreach ($definition->steps() as $stepDefinition) {
            $code = $stepDefinition->code();
            if (!isset($indexed[$code])) {
                continue;
            }

            $deps = [];
            foreach ($stepDefinition->dependsOn() as $depCode) {
                if (isset($indexed[$depCode])) {
                    $deps[] = $depCode;
                }
            }
            $dependencies[$code] = $deps;
        }

        return $dependencies;
    }

    private function resolveStepName(?WorkflowDefinition $definition, string $stepCode): string
    {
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

    private function widthOf(WorkflowStepRun $stepRun, bool $isTerminal, \DateTimeImmutable $now): ?int
    {
        return $this->resolveWidthMs([$stepRun->stepName() => $stepRun], $isTerminal, $now)[$stepRun->stepName()];
    }

    /**
     * Lanes of a loop on the run's time axis, and its iterations folded for reading: completed ones become ranges,
     * while failed, running and the latest ones stay on their own.
     *
     * @param list<WorkflowStepRun> $innerStepRuns
     */
    private function loopView(
        WorkflowDefinition $definition,
        string $loopCode,
        array $innerStepRuns,
        \DateTimeImmutable $origin,
        int $totalMs,
        bool $isTerminal,
        \DateTimeImmutable $now,
    ): ?RunTimelineLoopView {
        $innerSteps = $definition->step($loopCode)->loopConfiguration()?->steps() ?? [];

        if ([] === $innerSteps) {
            return null;
        }

        $latest = [];

        foreach ($innerStepRuns as $stepRun) {
            // The request of an idle driver that found nothing left is no batch.
            if (($stepRun->metadata()['loop_end'] ?? null) === null) {
                $latest[(int) $stepRun->iteration()][$stepRun->stepName()] = $stepRun;
            }
        }

        ksort($latest);
        $lanes = [];

        foreach ($innerSteps as $innerStep) {
            $type = $this->stepTypeRegistry->get($innerStep->type());
            $segments = [];

            foreach ($latest as $iteration => $byStep) {
                $stepRun = $byStep[$innerStep->code()] ?? null;
                $width = null === $stepRun ? null : $this->widthOf($stepRun, $isTerminal, $now);

                if (null === $stepRun?->startedAt() || null === $width || ($stepRun->metadata()['relaunch']['status'] ?? null) === 'preserved') {
                    continue;
                }

                $left = max(0.0, min(100.0, $this->dateDiffMs($stepRun->startedAt(), $origin) / $totalMs * 100.0));
                $segments[] = [
                    'iteration' => $iteration,
                    'status' => $stepRun->status()->value,
                    'leftPercent' => $left,
                    'widthPercent' => max(0.4, min(100.0 - $left, $width / $totalMs * 100.0)),
                    'durationMs' => $stepRun->durationMs(),
                ];
            }

            $lanes[] = [
                'code' => $innerStep->code(),
                'name' => $innerStep->name(),
                'typeTone' => $type->toneClass(),
                'typeToneStyle' => $type->toneStyle(),
                'segments' => $segments,
            ];
        }

        $terminalCode = $definition->loopTerminal($loopCode)->code();
        $states = [];

        foreach ($latest as $iteration => $byStep) {
            $statuses = array_map(static fn (WorkflowStepRun $stepRun): WorkflowStepRunStatus => $stepRun->status(), $byStep);
            $failed = array_filter($byStep, static fn (WorkflowStepRun $stepRun): bool => \in_array($stepRun->status(), [WorkflowStepRunStatus::Failed, WorkflowStepRunStatus::Cancelled], true));
            $states[$iteration] = [
                'status' => match (true) {
                    [] !== $failed => 'failed',
                    ($byStep[$terminalCode] ?? null)?->status()->isCompleted() === true => 'completed',
                    $isTerminal => 'cancelled',
                    \in_array(WorkflowStepRunStatus::Waiting, $statuses, true) => 'waiting',
                    default => 'running',
                },
                'preserved' => [] === array_filter($byStep, static fn (WorkflowStepRun $stepRun): bool => ($stepRun->metadata()['relaunch']['status'] ?? null) !== 'preserved'),
                'steps' => array_values(array_map(
                    static fn (WorkflowStepRun $stepRun): array => ['code' => $stepRun->stepName(), 'status' => $stepRun->status()->value],
                    $byStep,
                )),
                'error' => [] === $failed ? null : array_values($failed)[0]->errorMessage(),
            ];
        }

        return new RunTimelineLoopView(
            loopCode: $loopCode,
            lanes: $lanes,
            iterations: self::foldIterations($states),
            completedCount: \count(array_filter($states, static fn (array $state): bool => 'completed' === $state['status'])),
            openedCount: [] === $latest ? 0 : (int) array_key_last($latest),
            totalHint: null,
            failedIteration: array_key_first(array_filter($states, static fn (array $state): bool => 'failed' === $state['status'])),
        );
    }

    /**
     * Consecutive completed iterations with the same origin (run or preserved) become one range, except the three latest.
     *
     * @param array<int, array{status: string, preserved: bool, steps: list<array{code: string, status: string}>, error: ?string}> $states
     *
     * @return list<array{from: int, to: int, status: string, preserved: bool, steps: list<array{code: string, status: string}>, error: ?string}>
     */
    private static function foldIterations(array $states): array
    {
        $keepFrom = max(1, (int) array_key_last($states ?: [0 => null]) - 2);
        $folded = [];

        foreach ($states as $iteration => $state) {
            $previous = [] === $folded ? null : $folded[array_key_last($folded)];
            $foldable = 'completed' === $state['status'] && $iteration < $keepFrom;

            if ($foldable && null !== $previous && 'completed' === $previous['status'] && $previous['preserved'] === $state['preserved'] && $previous['to'] === $iteration - 1 && $previous['to'] < $keepFrom) {
                $folded[array_key_last($folded)]['to'] = $iteration;
                $folded[array_key_last($folded)]['steps'] = [];

                continue;
            }

            $folded[] = ['from' => $iteration, 'to' => $iteration] + $state;
        }

        return $folded;
    }

    private function dateDiffMs(\DateTimeImmutable $end, \DateTimeImmutable $start): int
    {
        return max(0, (int) $end->format('Uv') - (int) $start->format('Uv'));
    }
}
