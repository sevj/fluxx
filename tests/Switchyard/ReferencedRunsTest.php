<?php

declare(strict_types=1);

namespace Fluxx\Tests\Switchyard;

use Fluxx\Entity\WorkflowRun;
use Fluxx\Repository\WorkflowRunBatchLookupInterface;
use Fluxx\Repository\WorkflowRunLookupInterface;
use Fluxx\Switchyard\ReferencedRuns;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Switchyard\Contracts\Reference\ObjectReference;

final class ReferencedRunsTest extends TestCase
{
    use SuitePageDoubles;

    #[Test]
    public function theRunsOfAListAreReadOnceUntilTheEndOfTheRequest(): void
    {
        $lookup = new class(['r1' => self::workflowRun('r1')]) implements WorkflowRunLookupInterface, WorkflowRunBatchLookupInterface {
            /** @var list<string> */
            public array $reads = [];

            /** @param array<string, WorkflowRun> $runs */
            public function __construct(private readonly array $runs)
            {
            }

            public function findOneByRunId(string $runId): ?WorkflowRun
            {
                $this->reads[] = $runId;

                return $this->runs[$runId] ?? null;
            }

            public function findPersistedRunStateByRunId(string $runId): ?array
            {
                return null;
            }

            public function findByRunIdsIndexed(array $runIds): array
            {
                $this->reads[] = implode(',', $runIds);

                return array_intersect_key($this->runs, array_flip($runIds));
            }
        };
        $runs = new ReferencedRuns($lookup);
        $references = array_map(ObjectReference::fromString(...), ['fluxx:run:r1', 'fluxx:step:r1/read', 'fluxx:step:gone/read', 'headway:execution:7']);

        $runs->preload($references);
        $runs->preload($references);

        self::assertSame(['r1', 'r1', null, null], array_map(static fn (ObjectReference $reference): ?string => $runs->of($reference)?->runId(), $references));
        self::assertSame(['r1,gone'], $lookup->reads);

        $runs->reset();
        self::assertNotNull($runs->of($references[0]));
        self::assertSame(['r1,gone', 'r1'], $lookup->reads, 'a run is read again for the next request');
    }
}
