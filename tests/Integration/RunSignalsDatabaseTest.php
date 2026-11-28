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
use Fluxx\Switchyard\RunSignals;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\EventDispatcher\EventDispatcherInterface;
use Switchyard\Contracts\Signal\SignalEvent;

final class RunSignalsDatabaseTest extends TestCase
{
    private EntityManager $entityManager;
    private RecordingDispatcher $events;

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

        $this->events = new RecordingDispatcher();
        $signals = new RunSignals($this->events);
        $this->entityManager->getEventManager()->addEventListener([Events::postUpdate, Events::postFlush], $signals);
    }

    #[Test]
    public function aRunThatEndsFailedRaisesOneSignalForItsWorkflowOnceSaved(): void
    {
        $run = new WorkflowRun(runId: 'run-1', workflowName: 'orders_sync', sourceSystem: 'ERP', targetSystem: 'Shop', trigger: 'schedule');
        $run->markRunning();
        $this->entityManager->persist($run);
        $this->entityManager->flush();

        $run->markFailed("partner refused the batch\nstack trace…");
        self::assertCount(0, $this->events->dispatched, 'nothing before the change is saved');
        $this->entityManager->flush();

        self::assertCount(1, $this->events->dispatched);
        $signal = $this->events->dispatched[0];
        self::assertSame('fluxx.run.failed', $signal->type);
        self::assertSame('fluxx:workflow:orders_sync', (string) $signal->subject);
        self::assertSame('Run run-1 of orders_sync failed: partner refused the batch', $signal->message);
        self::assertSame(['workflow' => 'orders_sync', 'trigger' => 'schedule', 'run' => 'run-1'], $signal->attributes);

        $run->markRunning();
        $this->entityManager->flush();
        $run->markPartiallyFailed();
        $this->entityManager->flush();
        $this->entityManager->flush();

        self::assertCount(2, $this->events->dispatched, 'once per transition, not per flush');
        self::assertSame('fluxx.run.partially_failed', $this->events->dispatched[1]->type);
    }

    #[Test]
    public function otherEndingsRaiseNothing(): void
    {
        $run = new WorkflowRun(runId: 'run-2', workflowName: 'orders_sync', sourceSystem: 'ERP', targetSystem: 'Shop', trigger: 'manual');
        $this->entityManager->persist($run);
        $this->entityManager->flush();
        $run->markCompleted();
        $this->entityManager->flush();

        self::assertCount(0, $this->events->dispatched);
    }
}

final class RecordingDispatcher implements EventDispatcherInterface
{
    /** @var list<SignalEvent> */
    public array $dispatched = [];

    public function dispatch(object $event): object
    {
        if ($event instanceof SignalEvent) {
            $this->dispatched[] = $event;
        }

        return $event;
    }
}
