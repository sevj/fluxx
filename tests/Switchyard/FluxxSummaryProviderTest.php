<?php

declare(strict_types=1);

namespace Fluxx\Tests\Switchyard;

use Fluxx\Switchyard\FluxxSummaryProvider;
use Fluxx\Tests\Fixture\InMemorySuiteRunLookup;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Switchyard\Kit\Navigation\Tone;
use Switchyard\Kit\Summary\SummaryFigure;
use Switchyard\Kit\Summary\SummaryLine;

final class FluxxSummaryProviderTest extends TestCase
{
    use SuitePageDoubles;

    #[Test]
    public function itShowsTodaysRunsFailuresAndActiveRuns(): void
    {
        $runs = new InMemorySuiteRunLookup(runsToday: 128, failedToday: 3, active: 2);
        $summary = new FluxxSummaryProvider($runs, self::translator(), $this->urls(), $this->viewer())->summary();
        $today = (new \DateTimeImmutable('today'))->format('Y-m-d');

        self::assertSame('fluxx', new FluxxSummaryProvider($runs, self::translator(), $this->urls(), $this->viewer())->product());
        self::assertSame(
            [
                ['Runs today', '128', null, '/fluxx_run_index?from='.$today],
                ['Failed today', '3', Tone::Bad, '/fluxx_run_index?errors=with&from='.$today],
                ['Active runs', '2', Tone::Running, '/fluxx_run_active'],
            ],
            array_map(static fn (SummaryFigure $figure): array => [$figure->label, $figure->value, $figure->tone, $figure->url], $summary->figures),
        );
        self::assertEquals(new \DateTimeImmutable('today'), $runs->calls[0][1][0]);
    }

    #[Test]
    public function noFailureAndNoActiveRunKeepTheNeutralTone(): void
    {
        $summary = new FluxxSummaryProvider(new InMemorySuiteRunLookup(runsToday: 4), self::translator(), $this->urls(), $this->viewer())->summary();

        self::assertSame([null, null, null], array_map(static fn (SummaryFigure $figure): ?Tone => $figure->tone, $summary->figures));
        self::assertSame(['4', '0', '0'], array_map(static fn (SummaryFigure $figure): string => $figure->value, $summary->figures));
        self::assertSame([], $summary->lines);
    }

    #[Test]
    public function itListsTheLatestFailuresOfThePastWeekWithTheirRunAndTime(): void
    {
        $failed = self::workflowRun('3f2a9c1b');
        $failed->markFailed('timeout', new \DateTimeImmutable('2026-11-28 13:02'));
        $partial = self::workflowRun('77aa0001', 'orders_export');
        $partial->markPartiallyFailed('2 rows rejected', new \DateTimeImmutable('2026-11-28 11:40'));
        $runs = new InMemorySuiteRunLookup(failures: [$failed, $partial, self::workflowRun('x1'), self::workflowRun('x2')]);

        $summary = new FluxxSummaryProvider($runs, self::translator(), $this->urls(), $this->viewer())->summary();

        self::assertSame(
            [
                ['catalog_sync failed', Tone::Bad, '/fluxx_workflow_run_show?workflowCode=catalog_sync&runId=3f2a9c1b', '2026-11-28 13:02'],
                ['orders_export partially failed', Tone::Bad, '/fluxx_workflow_run_show?workflowCode=orders_export&runId=77aa0001', '2026-11-28 11:40'],
            ],
            array_map(static fn (SummaryLine $line): array => [$line->text, $line->tone, $line->url, $line->at?->format('Y-m-d H:i')], \array_slice($summary->lines, 0, 2)),
        );
        self::assertCount(FluxxSummaryProvider::MAX_LINES, $summary->lines);
        [$method, [$since, $limit]] = $runs->calls[2];
        self::assertSame('findLatestFailures', $method);
        self::assertSame(3, $limit);
        self::assertInstanceOf(\DateTimeImmutable::class, $since);
        self::assertEqualsWithDelta((new \DateTimeImmutable('-7 days'))->getTimestamp(), $since->getTimestamp(), 5);
    }

    #[Test]
    public function itSpeaksFrench(): void
    {
        $failed = self::workflowRun('3f2a9c1b');
        $failed->markFailed();
        $summary = new FluxxSummaryProvider(new InMemorySuiteRunLookup(failures: [$failed]), self::translator('fr'), $this->urls(), $this->viewer())->summary();

        self::assertSame(['Exécutions du jour', 'Échecs du jour', 'Runs en cours'], array_map(static fn (SummaryFigure $figure): string => $figure->label, $summary->figures));
        self::assertSame('catalog_sync a échoué', $summary->lines[0]->text);
    }

    #[Test]
    public function aUserWhoCannotViewFluxxGetsAnEmptyCardWithoutAnyQuery(): void
    {
        $runs = new InMemorySuiteRunLookup(runsToday: 128);
        $summary = new FluxxSummaryProvider($runs, self::translator(), $this->urls(), $this->viewer(false))->summary();

        self::assertSame([], $summary->figures);
        self::assertSame([], $summary->lines);
        self::assertSame([], $runs->calls);
    }
}
