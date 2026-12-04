<?php

declare(strict_types=1);

namespace Fluxx\Tests\Switchyard;

use Fluxx\Entity\Enum\WorkflowStepType;
use Fluxx\Entity\WorkflowRun;
use Fluxx\Repository\WorkflowRunLookupInterface;
use Fluxx\Switchyard\Inbound\InboundReceptions;
use Fluxx\Switchyard\Link\FileDropStep;
use Fluxx\Switchyard\Link\FluxxLinks;
use Fluxx\Switchyard\Link\PartnerCallStep;
use Fluxx\Switchyard\ReferencedRuns;
use Fluxx\Workflow\Result\WorkflowStepResult;
use Fluxx\Workflow\SynchronizationRegistry;
use Fluxx\Workflow\WorkflowDefinition;
use Fluxx\Workflow\WorkflowInterface;
use Fluxx\Workflow\WorkflowStepDefinition as S;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Switchyard\Contracts\Link\Link;
use Switchyard\Contracts\Reference\ObjectReference;
use Symfony\Component\HttpClient\MockHttpClient;

final class FluxxLinksTest extends TestCase
{
    use SuitePageDoubles;

    #[Test]
    public function aWorkflowDeclaresWhatItsStepsRead(): void
    {
        $keys = array_map(static fn (Link $link): string => $link->key(), iterator_to_array($this->links()->links(), false));

        self::assertSame([
            'fluxx:workflow:offers_import|reads|tollbooth:source:green_offers',
            'fluxx:workflow:stock_sync|calls|signalbox:client:wholesale_portal',
            'fluxx:workflow:stock_sync|calls|signalbox:channel:parcelway',
        ], $keys, 'the step inside the loop counts too');
    }

    #[Test]
    public function aLinkOnAStepClassStartsFromTheWorkflowsThatUseIt(): void
    {
        self::assertSame(['fluxx:workflow:stock_sync'], array_map('strval', iterator_to_array($this->links()->origins(PartnerCallStep::class), false)));
        self::assertSame([], iterator_to_array($this->links()->origins(self::class), false));
    }

    #[Test]
    public function aRunOrOneOfItsStepsCountsForItsWorkflow(): void
    {
        $links = $this->links();

        self::assertSame('fluxx:workflow:stock_sync', (string) $links->origin(new ObjectReference('fluxx', 'step', 'run-1/publish')));
        self::assertSame('fluxx:workflow:stock_sync', (string) $links->origin(new ObjectReference('fluxx', 'run', 'run-1')));
        self::assertNull($links->origin(new ObjectReference('fluxx', 'run', 'unknown')));
        self::assertNull($links->origin(new ObjectReference('headway', 'execution', 'run-1')));
    }

    #[Test]
    public function aPartnerCallGetsItsClient(): void
    {
        $step = new PartnerCallStep('publish', 'wholesale_portal', new MockHttpClient(), static fn (): WorkflowStepResult => new WorkflowStepResult(processedCount: 3));

        self::assertSame('Call wholesale_portal', $step->name());
        $this->expectException(\InvalidArgumentException::class);
        new PartnerCallStep('publish', 'Wholesale Portal', new MockHttpClient(), static fn (): WorkflowStepResult => new WorkflowStepResult());
    }

    private function links(): FluxxLinks
    {
        $done = static fn (): WorkflowStepResult => new WorkflowStepResult();
        $sync = new class(new PartnerCallStep('publish', 'wholesale_portal', new MockHttpClient(), $done), new FileDropStep('drop', 'parcelway', new \stdClass(), $done)) implements WorkflowInterface {
            /**
             * @param FileDropStep<\stdClass> $drop
             */
            public function __construct(private PartnerCallStep $call, private FileDropStep $drop)
            {
            }

            public function definition(): WorkflowDefinition
            {
                return new WorkflowDefinition('stock_sync', 'Stock sync', 'Shop', 'Portal', [
                    new S('publish', 'Publish', WorkflowStepType::Write, $this->call),
                    S::loop('files', 'Files', [new S('drop', 'Drop', WorkflowStepType::Write, $this->drop)], 10, ['publish']),
                ]);
            }
        };
        $offers = new class(new InboundReceptions([])) implements WorkflowInterface {
            public function __construct(private InboundReceptions $receptions)
            {
            }

            public function definition(): WorkflowDefinition
            {
                return new WorkflowDefinition('offers_import', 'Offers', 'Mailbox', 'Prices', [
                    new S('read', 'Read', WorkflowStepType::Read, $this->receptions->read('green_offers')),
                ]);
            }
        };

        $runs = $this->createStub(WorkflowRunLookupInterface::class);
        $runs->method('findOneByRunId')->willReturnCallback(static fn (string $id): ?WorkflowRun => 'run-1' === $id ? self::workflowRun('run-1', 'stock_sync') : null);

        return new FluxxLinks(new SynchronizationRegistry([$offers, $sync]), new ReferencedRuns($runs));
    }
}
