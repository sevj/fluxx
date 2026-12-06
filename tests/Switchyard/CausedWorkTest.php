<?php

declare(strict_types=1);

namespace Fluxx\Tests\Switchyard;

use Fluxx\Entity\WorkflowRun;
use Fluxx\Repository\WorkflowRunLookupInterface;
use Fluxx\Switchyard\FluxxReferenceResolver;
use Fluxx\Switchyard\ReferencedRuns;
use Fluxx\Switchyard\StepCause;
use Fluxx\Switchyard\StepOriginCause;
use Fluxx\Workflow\Runtime\StepInProgress;
use Fluxx\Workflow\SynchronizationRegistry;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Switchyard\Contracts\Reference\ObjectReference;
use Switchyard\Contracts\Reference\Tone;

/**
 * What Fluxx tells the other Switchyard products about the work it does: the run a step belongs to, and the
 * state of a run next to its link.
 */
final class CausedWorkTest extends TestCase
{
    use SuitePageDoubles;

    #[Test]
    public function aStepsUnitOfWorkIsItsRun(): void
    {
        $step = new StepInProgress();
        $cause = new StepCause($step);
        self::assertNull($cause->currentWork());

        $step->start('run-412', 'hubspot_company_write');
        self::assertSame('fluxx:step:run-412/hubspot_company_write', (string) $cause->currentCause());
        self::assertSame('fluxx:run:run-412', (string) $cause->currentWork());

        $step->end();
        self::assertNull($cause->currentWork());
    }

    #[Test]
    public function aRunsLinkCarriesItsStatus(): void
    {
        $running = self::workflowRun('run-412');
        $running->markRunning();
        $failed = self::workflowRun('run-409');
        $failed->markFailed('timeout', new \DateTimeImmutable('2026-12-01 14:13'));
        $runs = new class([$running, $failed]) implements WorkflowRunLookupInterface {
            /** @param list<WorkflowRun> $runs */
            public function __construct(private readonly array $runs)
            {
            }

            public function findOneByRunId(string $runId): ?WorkflowRun
            {
                foreach ($this->runs as $run) {
                    if ($run->runId() === $runId) {
                        return $run;
                    }
                }

                return null;
            }

            public function findPersistedRunStateByRunId(string $runId): ?array
            {
                return null;
            }
        };
        $resolver = new FluxxReferenceResolver(new ReferencedRuns($runs), new SynchronizationRegistry([]), $this->urls(), self::translator());

        $state = static fn (string $runId): array => [
            $resolver->resolve(new ObjectReference('fluxx', 'run', $runId))?->state?->label,
            $resolver->resolve(new ObjectReference('fluxx', 'run', $runId))?->state?->tone,
        ];
        self::assertSame(['Running', Tone::Running], $state('run-412'));
        self::assertSame(['Failed', Tone::Bad], $state('run-409'));
    }

    #[Test]
    public function aStepsOriginIsItsWorkflowReadOncePerRun(): void
    {
        $runs = new class([self::workflowRun('run-412', 'newsletter_export')]) implements WorkflowRunLookupInterface {
            public int $reads = 0;

            /** @param list<WorkflowRun> $runs */
            public function __construct(private readonly array $runs)
            {
            }

            public function findOneByRunId(string $runId): ?WorkflowRun
            {
                ++$this->reads;
                foreach ($this->runs as $run) {
                    if ($run->runId() === $runId) {
                        return $run;
                    }
                }

                return null;
            }

            public function findPersistedRunStateByRunId(string $runId): ?array
            {
                return null;
            }
        };
        $step = new StepInProgress();
        $cause = new StepOriginCause($step, $runs);
        self::assertNull($cause->currentOrigin());

        $step->start('run-412', 'publish_stock');
        self::assertSame('fluxx:step:run-412/publish_stock', (string) $cause->currentCause());
        self::assertSame('fluxx:run:run-412', (string) $cause->currentWork());
        self::assertSame('fluxx:workflow:newsletter_export', (string) $cause->currentOrigin());
        $cause->currentOrigin();
        self::assertSame(1, $runs->reads, 'A step sending again and again reads its run once.');

        $step->end();
        $step->start('run-gone', 'publish_stock');
        self::assertNull($cause->currentOrigin(), 'A run that cannot be read has no origin.');
    }
}
