<?php

declare(strict_types=1);

namespace Fluxx\Tests\Runtime\WorkerState;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\Persistence\ManagerRegistry;
use Fluxx\Runtime\FluxxTransports;
use Fluxx\Runtime\WorkerState\EntityManagerReopener;
use Fluxx\Runtime\WorkerState\RuntimeWorkerStateRecorder;
use Fluxx\Runtime\WorkerState\WorkerRuntimeSubscriber;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Event\WorkerMessageFailedEvent;

final class EntityManagerReopenerTest extends TestCase
{
    #[Test]
    public function it_resets_only_the_managers_a_failed_flush_closed(): void
    {
        $closed = $this->createStub(EntityManagerInterface::class);
        $closed->method('isOpen')->willReturn(false);
        $open = $this->createStub(EntityManagerInterface::class);
        $open->method('isOpen')->willReturn(true);
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManagers')->willReturn(['default' => $closed, 'reporting' => $open]);
        $registry->expects(self::once())->method('resetManager')->with('default');

        (new EntityManagerReopener($registry))->reopenClosedManagers();
    }

    #[Test]
    public function a_failed_message_reopens_the_manager_before_the_worker_records_its_state(): void
    {
        $closed = $this->createStub(EntityManagerInterface::class);
        $closed->method('isOpen')->willReturn(false);
        $registry = $this->createMock(ManagerRegistry::class);
        $registry->method('getManagers')->willReturn(['default' => $closed]);
        $registry->expects(self::once())->method('resetManager')->with('default');
        $subscriber = new WorkerRuntimeSubscriber(
            (new \ReflectionClass(RuntimeWorkerStateRecorder::class))->newInstanceWithoutConstructor(),
            new FluxxTransports(mainName: 'fluxx'),
            new EntityManagerReopener($registry),
        );

        // A message of another transport: the worker records nothing, but the manager is reopened all the same.
        $subscriber->onMessageFailed(new WorkerMessageFailedEvent(new Envelope(new \stdClass()), 'other', new \RuntimeException('boom')));
    }
}
