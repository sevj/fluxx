<?php

declare(strict_types=1);

namespace Fluxx\Tests\Integration;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Events;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Fluxx\Entity\Enum\WorkflowStepType;
use Fluxx\Entity\WorkflowRun;
use Fluxx\Switchyard\Inbound\InboundReceptions;
use Fluxx\Switchyard\Inbound\InboundRunEnd;
use Fluxx\Tests\Switchyard\Inbound\FakeReceptionFeed;
use Fluxx\Workflow\Context\WorkflowContext;
use Fluxx\Workflow\Step\WorkflowStepInput;
use Fluxx\Workflow\SynchronizationRegistry;
use Fluxx\Workflow\WorkflowDefinition;
use Fluxx\Workflow\WorkflowInterface;
use Fluxx\Workflow\WorkflowStepDefinition;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class InboundRunEndDatabaseTest extends TestCase
{
    private EntityManager $entityManager;
    private FakeReceptionFeed $feed;
    private InboundReceptions $receptions;

    protected function setUp(): void
    {
        if (!\extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('Requires pdo_sqlite.');
        }

        $configuration = ORMSetup::createAttributeMetadataConfig([__DIR__.'/../../src/Entity'], true);
        $configuration->setNamingStrategy(new UnderscoreNamingStrategy(\CASE_LOWER));
        $configuration->enableNativeLazyObjects(true);
        $connection = DriverManager::getConnection(['driver' => 'pdo_sqlite', 'memory' => true]);
        $this->entityManager = new EntityManager($connection, $configuration);
        (new SchemaTool($this->entityManager))->createSchema($this->entityManager->getMetadataFactory()->getAllMetadata());

        $this->feed = new FakeReceptionFeed();
        $this->receptions = new InboundReceptions([$this->feed]);
        $registry = new SynchronizationRegistry([self::workflow('price_lists_import', $this->receptions), self::workflow('orders_sync', null)]);
        $this->entityManager->getEventManager()->addEventListener([Events::postUpdate, Events::postFlush], new InboundRunEnd($this->receptions, $registry));
    }

    #[Test]
    public function aCompletedRunHandlesWhatItReadOnceSaved(): void
    {
        $run = $this->runThatRead('run-1', ['r1', 'r2']);

        $run->markCompleted();
        self::assertSame([], $this->feed->settled, 'nothing before the end is saved');
        $this->entityManager->flush();

        self::assertSame(['r1' => 'handled', 'r2' => 'handled'], $this->feed->settled);
    }

    #[Test]
    public function aFailedRunFailsWhatItReadWithItsErrorAndARejectedOneKeepsItsReason(): void
    {
        $run = $this->runThatRead('run-2', ['r1', 'r2']);
        $this->receptions->reject(self::context('run-2'), ['reception' => 'r2', 'source' => 'price_lists'], 'not a CSV');

        $run->markFailed("the shop refused the prices\ntrace…");
        $this->entityManager->flush();

        self::assertSame(['r2' => 'failed: not a CSV', 'r1' => 'failed: Run run-2 of price_lists_import failed: the shop refused the prices'], $this->feed->settled);
    }

    #[Test]
    public function aCancelledRunGivesItsReceptionsBackForTheNextOne(): void
    {
        $run = $this->runThatRead('run-3', ['r1']);

        $run->markCancelled();
        $this->entityManager->flush();

        self::assertSame([], $this->feed->settled);
        self::assertSame('', $this->feed->held['r1'], 'waiting again');
    }

    #[Test]
    public function aWorkflowWithoutAReadingStepAsksNothing(): void
    {
        $run = new WorkflowRun(runId: 'run-4', workflowName: 'orders_sync', sourceSystem: 'ERP', targetSystem: 'Shop', trigger: 'schedule');
        $this->entityManager->persist($run);
        $this->entityManager->flush();
        $run->markCompleted();
        $this->entityManager->flush();

        self::assertSame([], $this->feed->calls);
    }

    /**
     * @param list<string> $ids
     */
    private function runThatRead(string $runId, array $ids): WorkflowRun
    {
        foreach ($ids as $id) {
            $this->feed->receive('price_lists', $id, 'sku;price');
        }
        $run = new WorkflowRun(runId: $runId, workflowName: 'price_lists_import', sourceSystem: 'Supplier', targetSystem: 'Shop', trigger: 'schedule');
        $run->markRunning();
        $this->entityManager->persist($run);
        $this->entityManager->flush();
        $this->receptions->read('price_lists')->execute(self::context($runId), new WorkflowStepInput());

        return $run;
    }

    private static function context(string $runId): WorkflowContext
    {
        return new WorkflowContext('price_lists_import', 'Price lists import', 'Supplier', 'Shop', $runId);
    }

    private static function workflow(string $code, ?InboundReceptions $receptions): WorkflowInterface
    {
        return new readonly class($code, $receptions) implements WorkflowInterface {
            public function __construct(private string $code, private ?InboundReceptions $receptions)
            {
            }

            public function definition(): WorkflowDefinition
            {
                $steps = null === $this->receptions ? [] : [new WorkflowStepDefinition('read', 'Read the price lists', WorkflowStepType::Read, $this->receptions->read('price_lists'))];

                return new WorkflowDefinition($this->code, $this->code, 'Supplier', 'Shop', $steps);
            }
        };
    }
}
