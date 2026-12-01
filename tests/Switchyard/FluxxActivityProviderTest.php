<?php

declare(strict_types=1);

namespace Fluxx\Tests\Switchyard;

use Fluxx\Entity\WorkflowRun;
use Fluxx\Repository\SuiteRunPagesInterface;
use Fluxx\Switchyard\FluxxActivityProvider;
use Fluxx\Tests\Fixture\InMemorySuiteRunLookup;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Switchyard\Kit\Activity\ActivityEntry;
use Switchyard\Kit\Navigation\Tone;

final class FluxxActivityProviderTest extends TestCase
{
    use SuitePageDoubles;

    #[Test]
    public function itMergesOutcomesAndRelaunchesNewestFirstWithWhoDidIt(): void
    {
        $failed = self::workflowRun('run-failed', trigger: 'cron');
        $failed->markFailed('timeout', new \DateTimeImmutable('2026-11-28 13:02'));
        $warnings = self::workflowRun('run-warnings', 'orders_export', trigger: 'api');
        $warnings->markCompletedWithWarnings(new \DateTimeImmutable('2026-11-28 12:00'));
        $partial = self::workflowRun('run-partial', trigger: 'ui', metadata: ['relaunch' => ['original_run_id' => 'run-0', 'trigger' => 'ui', 'operator_user' => 'ops@example.com']]);
        $partial->markPartiallyFailed('2 rows rejected', new \DateTimeImmutable('2026-11-28 11:00'));
        $cancelled = self::workflowRun('run-cancelled', trigger: 'cron', metadata: ['cancellation' => ['trigger' => 'cli', 'operator_user' => null]]);
        $cancelled->markCancelled(new \DateTimeImmutable('2026-11-28 10:00'));
        $relaunch = self::createdAt(self::workflowRun('run-relaunch', trigger: 'ui', metadata: ['relaunch' => ['original_run_id' => 'run-failed', 'trigger' => 'ui', 'operator_user' => 'admin@example.com']]), '2026-11-28 13:30');
        $runs = new InMemorySuiteRunLookup(outcomes: [$failed, $warnings, $partial, $cancelled], relaunches: [$relaunch]);

        $entries = [...new FluxxActivityProvider($runs, self::translator(), $this->urls(), $this->viewer())->recent(10)];

        self::assertSame([
            ['2026-11-28 13:30', 'catalog_sync relaunched', Tone::Info, '/fluxx_workflow_run_show?workflowCode=catalog_sync&runId=run-relaunch', 'admin@example.com'],
            ['2026-11-28 13:02', 'catalog_sync failed', Tone::Bad, '/fluxx_workflow_run_show?workflowCode=catalog_sync&runId=run-failed', 'cron'],
            ['2026-11-28 12:00', 'orders_export completed with warnings', Tone::Ok, '/fluxx_workflow_run_show?workflowCode=orders_export&runId=run-warnings', 'api'],
            ['2026-11-28 11:00', 'catalog_sync partially failed', Tone::Bad, '/fluxx_workflow_run_show?workflowCode=catalog_sync&runId=run-partial', 'ops@example.com'],
            ['2026-11-28 10:00', 'catalog_sync cancelled', Tone::Off, '/fluxx_workflow_run_show?workflowCode=catalog_sync&runId=run-cancelled', 'cli'],
        ], array_map(static fn (ActivityEntry $entry): array => [$entry->at->format('Y-m-d H:i'), $entry->text, $entry->tone, $entry->url, $entry->actor], $entries));
    }

    #[Test]
    public function onTheActivityPageEachRunIsTheSubjectOfItsLineAndBelongsToWhatStartedIt(): void
    {
        $started = self::workflowRun('run-api', trigger: 'tollbooth', metadata: ['cause' => 'tollbooth:call:01JD']);
        $started->markCompleted(new \DateTimeImmutable('2026-11-28 13:00'));
        $running = self::createdAt(self::workflowRun('run-going'), '2026-11-28 12:00');
        $pages = new class([$started, $running]) implements SuiteRunPagesInterface {
            /** @var list<array{?\DateTimeImmutable, int, bool}> */
            public array $asked = [];

            /** @param list<WorkflowRun> $runs */
            public function __construct(private readonly array $runs)
            {
            }

            public function findActivity(\DateTimeImmutable $since, ?\DateTimeImmutable $before, int $limit, bool $attention = false): array
            {
                $this->asked[] = [$before, $limit, $attention];

                return null === $before ? $this->runs : [];
            }
        };
        $provider = new FluxxActivityProvider(new InMemorySuiteRunLookup(), self::translator(), $this->urls(), $this->viewer(), $pages);

        $entries = [...$provider->page(null, 10)];

        self::assertSame([
            ['fluxx:run:run-api', 'tollbooth:call:01JD'],
            ['fluxx:run:run-going', null],
        ], array_map(static fn (ActivityEntry $entry): array => [(string) $entry->subject, null !== $entry->causedBy ? (string) $entry->causedBy : null], $entries));
        self::assertSame([], [...$provider->page(new \DateTimeImmutable('2026-11-28 11:00'), 10, true)]);
        self::assertEquals([[null, 10, false], [new \DateTimeImmutable('2026-11-28 11:00'), 10, true]], $pages->asked, 'what needs attention is asked to the runs');
        self::assertSame('2026-11-28 13:00', $entries[0]->at->format('Y-m-d H:i'), 'a run that ended is at its end');
        self::assertGreaterThan(new \DateTimeImmutable('-1 minute'), $entries[1]->at, 'a run going on stays at the top until it ends');
        self::assertSame([], [...(new FluxxActivityProvider(new InMemorySuiteRunLookup(), self::translator(), $this->urls(), $this->viewer(false), $pages))->page(null, 10)], 'nothing for a user who cannot view Fluxx');
    }

    #[Test]
    public function itKeepsTheNewestEntriesUpToTheLimitAndAsksForNoMore(): void
    {
        $old = self::workflowRun('old');
        $old->markFailed(finishedAt: new \DateTimeImmutable('2026-11-27 09:00'));
        $recent = self::workflowRun('recent');
        $recent->markFailed(finishedAt: new \DateTimeImmutable('2026-11-28 09:00'));
        $relaunch = self::createdAt(self::workflowRun('relaunch', metadata: ['relaunch' => ['original_run_id' => 'old', 'trigger' => 'cli']]), '2026-11-28 08:00');
        $runs = new InMemorySuiteRunLookup(outcomes: [$recent, $old], relaunches: [$relaunch]);

        $entries = [...new FluxxActivityProvider($runs, self::translator(), $this->urls(), $this->viewer())->recent(2)];

        self::assertSame(['2026-11-28 09:00 catalog_sync failed', '2026-11-28 08:00 catalog_sync relaunched'], array_map(static fn (ActivityEntry $entry): string => $entry->at->format('Y-m-d H:i').' '.$entry->text, $entries));
        self::assertSame(['findLatestOutcomes', 'findLatestRelaunches'], $runs->calledMethods());
        self::assertSame(2, $runs->calls[0][1][1]);
        self::assertSame(2, $runs->calls[1][1][1]);
        $since = $runs->calls[0][1][0];
        self::assertInstanceOf(\DateTimeImmutable::class, $since);
        self::assertEqualsWithDelta((new \DateTimeImmutable('-7 days'))->getTimestamp(), $since->getTimestamp(), 5);
    }

    #[Test]
    public function aRunWithoutKnownActorHasNone(): void
    {
        $cancelled = self::workflowRun('run-cancelled');
        $cancelled->markCancelled();

        $entries = [...new FluxxActivityProvider(new InMemorySuiteRunLookup(outcomes: [$cancelled]), self::translator('fr'), $this->urls(), $this->viewer())->recent(5)];

        self::assertCount(1, $entries);
        self::assertNull($entries[0]->actor);
        self::assertSame('catalog_sync annulé', $entries[0]->text);
    }

    #[Test]
    public function aUserWhoCannotViewFluxxSeesNoActivity(): void
    {
        $failed = self::workflowRun('run-failed');
        $failed->markFailed();
        $runs = new InMemorySuiteRunLookup(outcomes: [$failed]);

        self::assertSame([], [...new FluxxActivityProvider($runs, self::translator(), $this->urls(), $this->viewer(false))->recent(5)]);
        self::assertSame([], [...new FluxxActivityProvider($runs, self::translator(), $this->urls(), $this->viewer())->recent(0)]);
        self::assertSame([], $runs->calls);
        self::assertSame('fluxx', new FluxxActivityProvider($runs, self::translator(), $this->urls(), $this->viewer())->product());
    }

    private static function createdAt(WorkflowRun $run, string $at): WorkflowRun
    {
        new \ReflectionProperty(WorkflowRun::class, 'createdAt')->setValue($run, new \DateTimeImmutable($at));

        return $run;
    }
}
