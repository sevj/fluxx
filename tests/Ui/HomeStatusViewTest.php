<?php

declare(strict_types=1);

namespace Fluxx\Tests\Ui;

use Fluxx\Ui\ActiveRunRowView;
use Fluxx\Ui\HomeProblemView;
use Fluxx\Ui\HomeStatusView;
use Fluxx\Ui\WorkflowOverview;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class HomeStatusViewTest extends TestCase
{
    #[Test]
    public function aFailureWinsOverARunGoingOnAndTheOldestTellsSinceWhen(): void
    {
        $status = HomeStatusView::of([
            new HomeProblemView('Late', null, new \DateTimeImmutable('2026-11-30 14:17'), '/b'),
            new HomeProblemView('Early', null, new \DateTimeImmutable('2026-11-30 14:02'), '/a'),
        ], [$this->activeRun(10)], [$this->workflow('a', '2026-11-30 14:00')]);

        self::assertSame(HomeStatusView::FAILING, $status->state());
        self::assertSame('Early', $status->problems()[0]->label());
        self::assertEquals(new \DateTimeImmutable('2026-11-30 14:02'), $status->failingSince());
    }

    #[Test]
    public function aRunGoingOnWinsOverTheCalm(): void
    {
        $status = HomeStatusView::of([], [$this->activeRun(4, 1), $this->activeRun(2)], [$this->workflow('a', '2026-11-30 14:00')]);

        self::assertSame(HomeStatusView::RUNNING, $status->state());
        self::assertSame(2, $status->runningCount());
        self::assertSame(['done', 'current', 'todo', 'todo'], $status->segments());
    }

    #[Test]
    public function aRunWithManyStepsHasNoSegments(): void
    {
        self::assertSame([], HomeStatusView::of([], [$this->activeRun(30, 4)], [])->segments());
    }

    #[Test]
    public function theCalmNamesTheWorkflowThatRanLast(): void
    {
        $status = HomeStatusView::of([], [], [
            $this->workflow('old', '2026-11-30 09:00'),
            $this->workflow('never', null),
            $this->workflow('recent', '2026-11-30 14:45'),
        ]);

        self::assertSame(HomeStatusView::CALM, $status->state());
        self::assertSame('recent', $status->lastWorkflow()?->code());
    }

    #[Test]
    public function noWorkflowIsTheEmptyState(): void
    {
        self::assertSame(HomeStatusView::EMPTY, HomeStatusView::of([], [], [])->state());
    }

    private function activeRun(int $steps, int $done = 0): ActiveRunRowView
    {
        return new ActiveRunRowView('r', 'w', 'W', 'a', 'b', 'manual', 'running', new \DateTimeImmutable(), null, '1s', $steps, $done, 0, 0.0, [], [], false);
    }

    private function workflow(string $code, ?string $lastAt): WorkflowOverview
    {
        return new WorkflowOverview($code, ucfirst($code), 'a', 'b', null === $lastAt ? null : new \DateTimeImmutable($lastAt), 1, 0, null);
    }
}
