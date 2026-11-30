<?php

declare(strict_types=1);

namespace Fluxx\Tests\Integration;

use Doctrine\DBAL\DriverManager;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Events;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Fluxx\Entity\WorkflowRun;
use Fluxx\Switchyard\RunEnds;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Switchyard\Contracts\Schedule\TargetFinished;
use Switchyard\Contracts\Schedule\TargetStatus;

final class RunEndsDatabaseTest extends TestCase
{
    private EntityManager $entityManager;
    private TargetRecorder $events;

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

        $this->events = new TargetRecorder();
        $this->entityManager->getEventManager()->addEventListener([Events::postUpdate, Events::postFlush], new RunEnds($this->events));
    }

    #[Test]
    public function aRunThatEndsTellsTheSchedulerOnceSaved(): void
    {
        $run = new WorkflowRun(runId: 'run-1', workflowName: 'orders_sync', sourceSystem: 'ERP', targetSystem: 'Shop', trigger: 'headway');
        $this->entityManager->persist($run);
        $this->entityManager->flush();
        $run->markRunning();
        $this->entityManager->flush();

        self::assertCount(0, $this->events->finished, 'a running run has not finished');

        $run->markFailed('partner refused the batch');
        self::assertCount(0, $this->events->finished, 'nothing before the change is saved');
        $this->entityManager->flush();
        $this->entityManager->flush();

        self::assertCount(1, $this->events->finished, 'once per end, not per flush');
        $finished = $this->events->finished[0];
        self::assertSame('fluxx:run:run-1', (string) $finished->started);
        self::assertSame(TargetStatus::Failed, $finished->status);
    }

    #[Test]
    public function aCompletedRunHasSucceeded(): void
    {
        $run = new WorkflowRun(runId: 'run-2', workflowName: 'orders_sync', sourceSystem: 'ERP', targetSystem: 'Shop', trigger: 'headway');
        $this->entityManager->persist($run);
        $this->entityManager->flush();
        $run->markCompleted();
        $this->entityManager->flush();

        self::assertCount(1, $this->events->finished);
        self::assertSame(TargetStatus::Succeeded, $this->events->finished[0]->status);
    }
}

final class TargetRecorder implements EventDispatcherInterface
{
    /** @var list<TargetFinished> */
    public array $finished = [];

    public function dispatch(object $event): object
    {
        if ($event instanceof TargetFinished) {
            $this->finished[] = $event;
        }

        return $event;
    }
}
