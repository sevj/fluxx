<?php

declare(strict_types=1);

namespace Fluxx\Tests\Switchyard;

use Fluxx\Entity\WorkflowRun;
use Fluxx\Repository\WorkflowRunLookupInterface;
use Fluxx\Switchyard\FluxxSchedulableTargets;
use Fluxx\Tests\Fixture\FixtureWorkflow;
use Fluxx\Workflow\FluxxEngineInterface;
use Fluxx\Workflow\SynchronizationRegistry;
use Fluxx\Workflow\WorkflowDefinition;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Switchyard\Contracts\Reference\ObjectReference;
use Switchyard\Contracts\Schedule\TargetStatus;

final class FluxxSchedulableTargetsTest extends TestCase
{
    /**
     * @var \ArrayObject<int, array{string, string, array<string, mixed>}>
     */
    private \ArrayObject $started;

    /**
     * @var array<string, WorkflowRun>
     */
    private array $runs = [];

    #[Test]
    public function everyWorkflowIsATarget(): void
    {
        $targets = $this->targets()->targets();

        self::assertCount(1, $targets);
        self::assertSame('fluxx.workflow.catalog_sync', $targets[0]->id);
        self::assertSame('Catalog sync', $targets[0]->label);
    }

    #[Test]
    public function startingATargetRunsTheWorkflowWithTheHeadwayTriggerAndItsCause(): void
    {
        $started = $this->targets()->start('fluxx.workflow.catalog_sync', ['channel' => 'shopify'], new ObjectReference('headway', 'execution', '01JDZ3V8'));

        self::assertSame('fluxx:run:run-42', (string) $started);
        self::assertSame([['catalog_sync', 'headway', ['cause' => 'headway:execution:01JDZ3V8', 'parameters' => ['channel' => 'shopify']]]], $this->started->getArrayCopy());
    }

    #[Test]
    public function theTriggerIsTheProductThatStartedTheRun(): void
    {
        $this->targets()->start('fluxx.workflow.catalog_sync', ['reception' => '0193a'], new ObjectReference('tollbooth', 'reception', '0193a'));

        self::assertSame([['catalog_sync', 'tollbooth', ['cause' => 'tollbooth:reception:0193a', 'parameters' => ['reception' => '0193a']]]], $this->started->getArrayCopy());
    }

    #[Test]
    public function anUnknownTargetIsRefused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->targets()->start('fluxx.workflow.unknown', [], new ObjectReference('headway', 'execution', '1'));
    }

    #[Test]
    public function theStatusOfAStartedRunFollowsTheRun(): void
    {
        $run = new WorkflowRun(runId: 'run-42', workflowName: 'catalog_sync', sourceSystem: 'PIM', targetSystem: 'Shopify', trigger: 'headway', metadata: ['cause' => 'headway:execution:01JDZ3V8']);
        $this->runs['run-42'] = $run;
        $targets = $this->targets();
        $reference = new ObjectReference('fluxx', 'run', 'run-42');

        self::assertSame(TargetStatus::Running, $targets->status($reference));
        $run->markCompletedWithWarnings();
        self::assertSame(TargetStatus::Succeeded, $targets->status($reference));
        $run->markPartiallyFailed('3 pages refused');
        self::assertSame(TargetStatus::Failed, $targets->status($reference));
        self::assertNull($targets->status(new ObjectReference('fluxx', 'run', 'gone')));
        self::assertNull($targets->status(new ObjectReference('headway', 'execution', 'run-42')));
        self::assertSame('headway:execution:01JDZ3V8', $run->cause());
        self::assertArrayNotHasKey('cause', $run->launchParameters());
    }

    private function targets(): FluxxSchedulableTargets
    {
        $this->started ??= new \ArrayObject();
        $engine = new class($this->started) implements FluxxEngineInterface {
            /**
             * @param \ArrayObject<int, array{string, string, array<string, mixed>}> $started
             */
            public function __construct(private \ArrayObject $started)
            {
            }

            public function run(string $workflowCode, string $trigger = 'manual', ?string $batchId = null, array $metadata = []): string
            {
                $this->started[] = [$workflowCode, $trigger, $metadata];

                return 'run-42';
            }
        };
        $runs = new class($this->runs) implements WorkflowRunLookupInterface {
            /**
             * @param array<string, WorkflowRun> $runs
             */
            public function __construct(private array &$runs)
            {
            }

            public function findOneByRunId(string $runId): ?WorkflowRun
            {
                return $this->runs[$runId] ?? null;
            }

            public function findPersistedRunStateByRunId(string $runId): ?array
            {
                return null;
            }
        };

        return new FluxxSchedulableTargets(
            new SynchronizationRegistry([new FixtureWorkflow(new WorkflowDefinition('catalog_sync', 'Catalog sync', 'PIM', 'Shopify', []))]),
            $engine,
            $runs,
        );
    }
}
