<?php

declare(strict_types=1);

namespace Fluxx\Ui;

/**
 * What Fluxx's home page says, in one sentence: something is failing, something is running, or all is well.
 * A failure wins over a run going on, which wins over the calm.
 */
final readonly class HomeStatusView
{
    public const string FAILING = 'failing';
    public const string RUNNING = 'running';
    public const string CALM = 'calm';
    public const string EMPTY = 'empty';

    /** Above this many steps the progress is one bar, not one segment per step. */
    private const int MAX_SEGMENTS = 12;

    /**
     * @param list<HomeProblemView> $problems
     */
    private function __construct(
        private string $state,
        private array $problems,
        private ?ActiveRunRowView $run,
        private int $runningCount,
        private ?WorkflowOverview $lastWorkflow,
    ) {
    }

    /**
     * @param list<HomeProblemView>  $problems  in any order: they are sorted here
     * @param list<ActiveRunRowView> $running   the runs going on, latest started first
     * @param list<WorkflowOverview> $workflows every declared workflow
     */
    public static function of(array $problems, array $running, array $workflows): self
    {
        usort($problems, static fn (HomeProblemView $a, HomeProblemView $b): int => $a->at() <=> $b->at());

        $last = null;
        foreach ($workflows as $workflow) {
            if (null !== $workflow->lastExecutionAt() && (null === $last || $workflow->lastExecutionAt() > $last->lastExecutionAt())) {
                $last = $workflow;
            }
        }

        $state = match (true) {
            [] !== $problems => self::FAILING,
            [] !== $running => self::RUNNING,
            [] === $workflows => self::EMPTY,
            default => self::CALM,
        };

        return new self($state, $problems, $running[0] ?? null, \count($running), $last);
    }

    public function state(): string
    {
        return $this->state;
    }

    /**
     * @return list<HomeProblemView>
     */
    public function problems(): array
    {
        return $this->problems;
    }

    /** When the first problem began. */
    public function failingSince(): ?\DateTimeImmutable
    {
        return ($this->problems[0] ?? null)?->at();
    }

    /** The run the sentence names: the latest started. */
    public function run(): ?ActiveRunRowView
    {
        return $this->run;
    }

    public function runningCount(): int
    {
        return $this->runningCount;
    }

    /** The step the named run is on, if one is going on. */
    public function currentStepName(): ?string
    {
        return ($this->run?->currentSteps()[0] ?? null)?->name();
    }

    /**
     * One segment per step, `done`, `current` or `todo`; none when the run has too many steps to draw them.
     *
     * @return list<string>
     */
    public function segments(): array
    {
        if (null === $this->run || $this->run->totalSteps() < 1 || $this->run->totalSteps() > self::MAX_SEGMENTS) {
            return [];
        }

        $done = $this->run->completedSteps();
        $segments = [];
        for ($i = 0; $i < $this->run->totalSteps(); ++$i) {
            $segments[] = $i < $done ? 'done' : ($i === $done ? 'current' : 'todo');
        }

        return $segments;
    }

    /** The workflow that ran last, for the calm sentence. */
    public function lastWorkflow(): ?WorkflowOverview
    {
        return $this->lastWorkflow;
    }
}
