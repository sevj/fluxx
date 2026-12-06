<?php

declare(strict_types=1);

namespace Fluxx\Ui;

use Switchyard\Ui\Chart\DayPulse;

/**
 * Fluxx's day, as its home page tells it: a verdict (something is failing, all is well, or nothing is declared),
 * the runs of the day hour by hour, what needs someone and what goes on.
 */
final readonly class HomeStatusView
{
    public const string FAILING = 'failing';
    public const string CALM = 'calm';
    public const string EMPTY = 'empty';

    /** The lines a list shows before its link to the full screen. */
    public const int LINES = 5;

    /**
     * @param list<HomeProblemView> $problems
     * @param list<HomeRowView>     $rows
     */
    private function __construct(
        private string $state,
        private array $problems,
        private DayPulse $pulse,
        private int $runningCount,
        private array $rows,
    ) {
    }

    /**
     * @param list<HomeProblemView> $problems     in any order: they are sorted here, oldest first
     * @param int                   $workflows    how many workflows are declared
     * @param int                   $runningCount how many runs are going on
     * @param list<HomeRowView>     $rows         the runs going on, then the latest that ended
     */
    public static function of(array $problems, DayPulse $pulse, int $workflows, int $runningCount, array $rows): self
    {
        usort($problems, static fn (HomeProblemView $a, HomeProblemView $b): int => $a->at() <=> $b->at());

        $state = match (true) {
            [] !== $problems => self::FAILING,
            0 === $workflows => self::EMPTY,
            default => self::CALM,
        };

        return new self($state, $problems, $pulse, $runningCount, \array_slice($rows, 0, self::LINES));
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

    /**
     * The problems the page lists, the oldest first.
     *
     * @return list<HomeProblemView>
     */
    public function shownProblems(): array
    {
        return \array_slice($this->problems, 0, self::LINES);
    }

    /** When the first problem began. */
    public function failingSince(): ?\DateTimeImmutable
    {
        return ($this->problems[0] ?? null)?->at();
    }

    public function pulse(): DayPulse
    {
        return $this->pulse;
    }

    public function runningCount(): int
    {
        return $this->runningCount;
    }

    /**
     * Runs that failed today while no workflow is failing any more: a later run of each succeeded.
     */
    public function recoveredToday(): int
    {
        return [] === $this->problems ? $this->pulse->failures() : 0;
    }

    /**
     * @return list<HomeRowView>
     */
    public function rows(): array
    {
        return $this->rows;
    }
}
