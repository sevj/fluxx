<?php

declare(strict_types=1);

namespace Fluxx\Tests\Switchyard;

use Fluxx\Entity\WorkflowRun;
use Fluxx\Repository\RunStartsInterface;
use Fluxx\Switchyard\Link\FluxxRunStarts;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Switchyard\Contracts\Link\LinkActivity;

final class FluxxRunStartsTest extends TestCase
{
    use SuitePageDoubles;

    #[Test]
    public function theRunsAnObjectStartedCountOnItsStartsLink(): void
    {
        $first = self::createdAt(self::workflowRun('r1', 'insee_organisation_webhook', 'api', ['cause' => 'tollbooth:reception:01A']), '2026-12-01 10:00');
        $first->markCompleted();
        $second = self::createdAt(self::workflowRun('r2', 'insee_organisation_webhook', 'api', ['cause' => 'tollbooth:reception:01A']), '2026-12-01 11:00');
        $second->markFailed('timeout');
        $other = self::createdAt(self::workflowRun('r3', 'insee_organisation_webhook', 'api', ['cause' => 'tollbooth:reception:01B']), '2026-12-01 12:00');
        $scheduled = self::createdAt(self::workflowRun('r4', 'efficy_sync', 'headway', ['cause' => 'headway:execution:9']), '2026-12-01 12:00');
        $inner = self::createdAt(self::workflowRun('r5', 'efficy_sync', 'api', ['cause' => 'fluxx:step:r1/start']), '2026-12-01 12:00');
        $none = self::createdAt(self::workflowRun('r6', 'efficy_sync', 'cli'), '2026-12-01 12:00');
        $odd = self::createdAt(self::workflowRun('r7', 'efficy_sync', 'api', ['cause' => 'not a reference']), '2026-12-01 12:00');
        $runs = new class([$first, $second, $other, $scheduled, $inner, $none, $odd]) implements RunStartsInterface {
            /** @param list<WorkflowRun> $runs */
            public function __construct(private readonly array $runs)
            {
            }

            public function findCreatedSince(\DateTimeImmutable $since, int $limit): array
            {
                return $this->runs;
            }
        };

        $activity = [...(new FluxxRunStarts($runs))->activity(new \DateTimeImmutable('2026-12-01'))];

        self::assertSame([
            ['tollbooth:reception:01A|starts|fluxx:workflow:insee_organisation_webhook', 2, 1, '11:00', '11:00'],
            ['tollbooth:reception:01B|starts|fluxx:workflow:insee_organisation_webhook', 1, 0, '12:00', null],
        ], array_map(static fn (LinkActivity $a): array => [$a->link->key(), $a->count, $a->failed, $a->lastAt?->format('H:i'), $a->lastFailedAt?->format('H:i')], $activity), 'a run Headway scheduled, a run started by another run, without a cause or with an odd one is not counted here');
    }

    private static function createdAt(WorkflowRun $run, string $at): WorkflowRun
    {
        new \ReflectionProperty(WorkflowRun::class, 'createdAt')->setValue($run, new \DateTimeImmutable($at));

        return $run;
    }
}
