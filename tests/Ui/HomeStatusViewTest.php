<?php

declare(strict_types=1);

namespace Fluxx\Tests\Ui;

use Fluxx\Ui\HomeProblemView;
use Fluxx\Ui\HomeRowView;
use Fluxx\Ui\HomeStatusView;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Switchyard\Ui\Chart\DayPulse;

final class HomeStatusViewTest extends TestCase
{
    #[Test]
    public function aFailureMakesTheVerdictAndTheOldestTellsSinceWhen(): void
    {
        $status = HomeStatusView::of([
            new HomeProblemView('Late', null, new \DateTimeImmutable('2026-11-30 14:17'), '/b'),
            new HomeProblemView('Early', null, new \DateTimeImmutable('2026-11-30 14:02'), '/a'),
        ], $this->pulse([10 => 3]), 2, 1, []);

        self::assertSame(HomeStatusView::FAILING, $status->state());
        self::assertSame('Early', $status->problems()[0]->label());
        self::assertEquals(new \DateTimeImmutable('2026-11-30 14:02'), $status->failingSince());
        self::assertSame(0, $status->recoveredToday(), 'a failure still failing was not followed by a success');
    }

    #[Test]
    public function theListsShowFiveLines(): void
    {
        $problems = array_map(static fn (int $i): HomeProblemView => new HomeProblemView('W'.$i, null, new \DateTimeImmutable('2026-11-30 10:0'.$i), '/'.$i), range(1, 7));
        $rows = array_map(static fn (int $i): HomeRowView => new HomeRowView('R'.$i, 'Running', null, '/r'.$i, 'running'), range(1, 7));

        $status = HomeStatusView::of($problems, $this->pulse(), 7, 7, $rows);

        self::assertCount(7, $status->problems());
        self::assertSame(['W1', 'W2', 'W3', 'W4', 'W5'], array_map(static fn (HomeProblemView $p): string => $p->label(), $status->shownProblems()));
        self::assertCount(5, $status->rows());
    }

    #[Test]
    public function todaysFailuresNoLongerFailingAreToldAsRecovered(): void
    {
        $status = HomeStatusView::of([], $this->pulse([10 => 3, 11 => 1]), 3, 0, []);

        self::assertSame(HomeStatusView::CALM, $status->state());
        self::assertSame(4, $status->recoveredToday());
    }

    #[Test]
    public function noWorkflowIsTheEmptyState(): void
    {
        self::assertSame(HomeStatusView::EMPTY, HomeStatusView::of([], $this->pulse(), 0, 0, [])->state());
    }

    /**
     * @param array<int, int> $failed
     */
    private function pulse(array $failed = []): DayPulse
    {
        return new DayPulse(new \DateTimeImmutable('2026-11-30 14:30'), [9 => 40, 10 => 20, 11 => 12], $failed);
    }
}
