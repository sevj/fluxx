<?php

declare(strict_types=1);

namespace Fluxx\Workflow;

use Fluxx\Entity\Enum\WorkflowStepType;
use Fluxx\Workflow\Lock\WorkflowExecutionLockConfiguration;
use Fluxx\Workflow\Report\WorkflowReportConfiguration;
use Fluxx\Workflow\Retry\WorkflowRetryPolicy;
use InvalidArgumentException;

/**
 * A graph of steps. A loop is one step of this graph; its inner steps form a graph of their own,
 * and graph lookups on an inner step stay within its loop.
 */
final readonly class WorkflowDefinition
{
    /**
     * Every step, inner steps included, by code.
     *
     * @var array<string, WorkflowStepDefinition>
     */
    private array $stepMap;

    /**
     * Every step in order, each loop followed by its inner steps.
     *
     * @var list<WorkflowStepDefinition>
     */
    private array $allSteps;

    /**
     * Code of the loop of each inner step.
     *
     * @var array<string, string>
     */
    private array $loopCodeByInnerStep;

    /**
     * @param list<WorkflowStepDefinition> $steps
     */
    public function __construct(
        private string $code,
        private string $name,
        private string $sourceSystem,
        private string $targetSystem,
        private array $steps,
        private ?WorkflowExecutionLockConfiguration $lock = null,
        private ?WorkflowRetryPolicy $retryPolicy = null,
        private ?string $description = null,
        private ?string $category = null,
        private ?WorkflowReportConfiguration $report = null,
    ) {
        $stepMap = [];
        $allSteps = [];
        $loopCodeByInnerStep = [];

        foreach ($this->steps as $step) {
            $this->register($stepMap, $allSteps, $step);

            foreach ($step->loopConfiguration()?->steps() ?? [] as $innerStep) {
                if ($innerStep->isLoop()) {
                    throw new InvalidArgumentException(sprintf(
                        'Workflow "%s" loop "%s" contains loop "%s": loops cannot be nested.',
                        $this->code,
                        $step->code(),
                        $innerStep->code(),
                    ));
                }

                $this->register($stepMap, $allSteps, $innerStep);
                $loopCodeByInnerStep[$innerStep->code()] = $step->code();
            }
        }

        $this->stepMap = $stepMap;
        $this->allSteps = $allSteps;
        $this->loopCodeByInnerStep = $loopCodeByInnerStep;

        $this->assertDependenciesStayInScope();
        $this->assertNoCycles($this->steps);

        foreach ($this->steps as $step) {
            if ($step->isLoop()) {
                $this->assertNoCycles($step->loopConfiguration()->steps());
                $this->assertLoopShape($step);
            } elseif ($step->concurrency() !== null) {
                throw new InvalidArgumentException(sprintf(
                    'Workflow "%s" step "%s" sets a concurrency, which only applies to the inner steps of a loop.',
                    $this->code,
                    $step->code(),
                ));
            }
        }

        $this->assertReadsAreAncestors();
    }

    public function code(): string
    {
        return $this->code;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function sourceSystem(): string
    {
        return $this->sourceSystem;
    }

    public function targetSystem(): string
    {
        return $this->targetSystem;
    }

    public function lock(): ?WorkflowExecutionLockConfiguration
    {
        return $this->lock;
    }

    public function retryPolicy(): ?WorkflowRetryPolicy
    {
        return $this->retryPolicy;
    }

    public function description(): ?string
    {
        return $this->description;
    }

    public function category(): ?string
    {
        return $this->category;
    }

    /**
     * Without it, no report is built for the runs of this workflow.
     */
    public function report(): ?WorkflowReportConfiguration
    {
        return $this->report;
    }

    /**
     * Steps of the workflow graph; a loop counts as one step, without its inner steps.
     *
     * @return list<WorkflowStepDefinition>
     */
    public function steps(): array
    {
        return $this->steps;
    }

    /**
     * Every step in order, each loop followed by its inner steps.
     *
     * @return list<WorkflowStepDefinition>
     */
    public function allSteps(): array
    {
        return $this->allSteps;
    }

    /**
     * @return list<WorkflowStepDefinition>
     */
    public function rootSteps(): array
    {
        return array_values(array_filter(
            $this->steps,
            static fn (WorkflowStepDefinition $step): bool => $step->isRoot(),
        ));
    }

    public function step(string $stepCode): WorkflowStepDefinition
    {
        if (!isset($this->stepMap[$stepCode])) {
            throw new InvalidArgumentException(sprintf(
                'Workflow "%s" does not define step "%s".',
                $this->code,
                $stepCode,
            ));
        }

        return $this->stepMap[$stepCode];
    }

    /**
     * The loop an inner step belongs to, or null for a step of the workflow graph.
     */
    public function loopOf(string $stepCode): ?WorkflowStepDefinition
    {
        $this->step($stepCode);
        $loopCode = $this->loopCodeByInnerStep[$stepCode] ?? null;

        return $loopCode === null ? null : $this->stepMap[$loopCode];
    }

    /**
     * The first inner step of a loop: it receives the cursor and decides whether another iteration follows.
     */
    public function loopDriver(string $loopCode): WorkflowStepDefinition
    {
        foreach ($this->loopSteps($loopCode) as $innerStep) {
            if ($innerStep->isRoot()) {
                return $innerStep;
            }
        }

        throw new \LogicException(sprintf('Loop "%s" has no driver.', $loopCode));
    }

    /**
     * The last inner step of a loop: an iteration is complete when it is.
     */
    public function loopTerminal(string $loopCode): WorkflowStepDefinition
    {
        foreach ($this->loopSteps($loopCode) as $innerStep) {
            if ($this->downstreamSteps($innerStep->code()) === []) {
                return $innerStep;
            }
        }

        throw new \LogicException(sprintf('Loop "%s" has no terminal step.', $loopCode));
    }

    /**
     * Steps that depend on the given one, within the same graph: the workflow graph, or the loop of an inner step.
     *
     * @return list<WorkflowStepDefinition>
     */
    public function downstreamSteps(string $stepCode): array
    {
        return array_values(array_filter(
            $this->scopeOf($stepCode),
            static fn (WorkflowStepDefinition $step): bool => in_array($stepCode, $step->dependsOn(), true),
        ));
    }

    /**
     * The step and every step that depends on it, directly or not, within the same graph.
     *
     * @return list<WorkflowStepDefinition>
     */
    public function descendantsOf(string $stepCode): array
    {
        $this->step($stepCode);
        $descendantCodes = [$stepCode => true];
        $queue = [$stepCode];

        while ($queue !== []) {
            $current = array_shift($queue);

            foreach ($this->downstreamSteps($current) as $downstreamStep) {
                if (isset($descendantCodes[$downstreamStep->code()])) {
                    continue;
                }

                $descendantCodes[$downstreamStep->code()] = true;
                $queue[] = $downstreamStep->code();
            }
        }

        return array_values(array_filter(
            $this->scopeOf($stepCode),
            static fn (WorkflowStepDefinition $step): bool => isset($descendantCodes[$step->code()]),
        ));
    }

    /**
     * Every step the given one depends on, directly or not. For an inner step: its ancestors within the loop,
     * the loop itself and the ancestors of the loop.
     *
     * @return list<WorkflowStepDefinition>
     */
    public function ancestorsOf(string $stepCode): array
    {
        $step = $this->step($stepCode);
        $ancestorCodes = [];

        $collect = function (WorkflowStepDefinition $definition) use (&$collect, &$ancestorCodes): void {
            foreach ($definition->dependsOn() as $dependencyCode) {
                if (isset($ancestorCodes[$dependencyCode])) {
                    continue;
                }

                $ancestorCodes[$dependencyCode] = true;
                $collect($this->step($dependencyCode));
            }
        };

        $collect($step);

        $loop = $this->loopOf($stepCode);

        if ($loop !== null) {
            $ancestorCodes[$loop->code()] = true;
            $collect($loop);
        }

        return array_values(array_filter(
            $this->allSteps,
            static fn (WorkflowStepDefinition $candidate): bool => isset($ancestorCodes[$candidate->code()]),
        ));
    }

    public function positionOf(string $stepCode): int
    {
        foreach ($this->allSteps as $index => $step) {
            if ($step->code() === $stepCode) {
                return $index + 1;
            }
        }

        throw new InvalidArgumentException(sprintf(
            'Workflow "%s" does not define step "%s".',
            $this->code,
            $stepCode,
        ));
    }

    /**
     * @param array<string, WorkflowStepDefinition> $stepMap
     * @param list<WorkflowStepDefinition> $allSteps
     */
    private function register(array &$stepMap, array &$allSteps, WorkflowStepDefinition $step): void
    {
        if (isset($stepMap[$step->code()])) {
            throw new InvalidArgumentException(sprintf(
                'Workflow "%s" defines duplicate step code "%s".',
                $this->code,
                $step->code(),
            ));
        }

        $stepMap[$step->code()] = $step;
        $allSteps[] = $step;
    }

    /**
     * @return list<WorkflowStepDefinition>
     */
    private function loopSteps(string $loopCode): array
    {
        return $this->step($loopCode)->loopConfiguration()?->steps() ?? throw new InvalidArgumentException(sprintf(
            'Workflow "%s" step "%s" is not a loop.',
            $this->code,
            $loopCode,
        ));
    }

    /**
     * @return list<WorkflowStepDefinition>
     */
    private function scopeOf(string $stepCode): array
    {
        $loop = $this->loopOf($stepCode);

        return $loop === null ? $this->steps : $loop->loopConfiguration()->steps();
    }

    private function assertDependenciesStayInScope(): void
    {
        foreach ($this->allSteps as $step) {
            $loopCode = $this->loopCodeByInnerStep[$step->code()] ?? null;

            foreach ($step->dependsOn() as $dependencyCode) {
                if (!isset($this->stepMap[$dependencyCode])) {
                    throw new InvalidArgumentException(sprintf(
                        'Workflow "%s" step "%s" depends on unknown step "%s".',
                        $this->code,
                        $step->code(),
                        $dependencyCode,
                    ));
                }

                $dependencyLoopCode = $this->loopCodeByInnerStep[$dependencyCode] ?? null;

                if ($dependencyLoopCode === $loopCode) {
                    continue;
                }

                if ($loopCode === null) {
                    throw new InvalidArgumentException(sprintf(
                        'Workflow "%s" step "%s" depends on "%s", an inner step of loop "%s": depend on the loop instead.',
                        $this->code,
                        $step->code(),
                        $dependencyCode,
                        $dependencyLoopCode,
                    ));
                }

                throw new InvalidArgumentException(sprintf(
                    'Workflow "%s" inner step "%s" of loop "%s" depends on "%s", outside the loop: put that dependency on the loop.',
                    $this->code,
                    $step->code(),
                    $loopCode,
                    $dependencyCode,
                ));
            }
        }
    }

    private function assertLoopShape(WorkflowStepDefinition $loop): void
    {
        $innerSteps = $loop->loopConfiguration()->steps();
        $roots = array_values(array_filter($innerSteps, static fn (WorkflowStepDefinition $step): bool => $step->isRoot()));
        $terminals = array_values(array_filter($innerSteps, fn (WorkflowStepDefinition $step): bool => $this->downstreamSteps($step->code()) === []));

        if (count($roots) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'Workflow "%s" loop "%s" must start with a single inner step, its driver; found %d.',
                $this->code,
                $loop->code(),
                count($roots),
            ));
        }

        if (count($terminals) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'Workflow "%s" loop "%s" must end with a single inner step; found %d.',
                $this->code,
                $loop->code(),
                count($terminals),
            ));
        }

        foreach ($innerSteps as $innerStep) {
            if ($innerStep->idempotence() !== null) {
                throw new InvalidArgumentException(sprintf(
                    'Workflow "%s" inner step "%s" of loop "%s" cannot be idempotent: every iteration processes its own batch.',
                    $this->code,
                    $innerStep->code(),
                    $loop->code(),
                ));
            }
        }

        $driver = $roots[0];

        if (in_array($driver->typeEnum(), [WorkflowStepType::Join, WorkflowStepType::Check, WorkflowStepType::Poll], true)) {
            throw new InvalidArgumentException(sprintf(
                'Workflow "%s" loop "%s" driver "%s" cannot be a %s step: it must return a LoopControl.',
                $this->code,
                $loop->code(),
                $driver->code(),
                $driver->type(),
            ));
        }

        if (($driver->concurrency() ?? 1) !== 1) {
            throw new InvalidArgumentException(sprintf(
                'Workflow "%s" loop "%s" driver "%s" runs one iteration at a time: each needs the cursor of the previous one.',
                $this->code,
                $loop->code(),
                $driver->code(),
            ));
        }
    }

    private function assertReadsAreAncestors(): void
    {
        foreach ($this->allSteps as $step) {
            if ($step->reads() === []) {
                continue;
            }

            $ancestorCodes = array_map(
                static fn (WorkflowStepDefinition $ancestor): string => $ancestor->code(),
                $this->ancestorsOf($step->code()),
            );

            foreach ($step->reads() as $readCode) {
                if (!in_array($readCode, $ancestorCodes, true)) {
                    throw new InvalidArgumentException(sprintf(
                        'Workflow "%s" step "%s" reads "%s", which is not one of its ancestors.',
                        $this->code,
                        $step->code(),
                        $readCode,
                    ));
                }

                if ($this->stepMap[$readCode]->isLoop()) {
                    throw new InvalidArgumentException(sprintf(
                        'Workflow "%s" step "%s" reads loop "%s", which produces no records: report counts instead.',
                        $this->code,
                        $step->code(),
                        $readCode,
                    ));
                }
            }
        }
    }

    /**
     * @param list<WorkflowStepDefinition> $steps steps of one graph
     */
    private function assertNoCycles(array $steps): void
    {
        $stepMap = [];
        $color = [];

        foreach ($steps as $step) {
            $stepMap[$step->code()] = $step;
            $color[$step->code()] = 0;
        }

        $visit = function (string $code, array $path) use (&$visit, &$color, $stepMap): void {
            $state = $color[$code] ?? 0;

            if ($state === 2) {
                return;
            }

            if ($state === 1) {
                throw new InvalidArgumentException(sprintf(
                    'Workflow "%s" defines a cyclic step dependency: %s.',
                    $this->code,
                    implode(' -> ', array_merge($path, [$code])),
                ));
            }

            $color[$code] = 1;
            $path[] = $code;

            foreach ($stepMap[$code]->dependsOn() as $dependencyCode) {
                $visit($dependencyCode, $path);
            }

            $color[$code] = 2;
        };

        foreach ($stepMap as $code => $_) {
            $visit($code, []);
        }
    }
}
