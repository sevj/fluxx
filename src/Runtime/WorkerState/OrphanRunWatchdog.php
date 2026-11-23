<?php

declare(strict_types=1);

namespace Fluxx\Runtime\WorkerState;

use DateTimeImmutable;
use Doctrine\ORM\EntityManagerInterface;
use Fluxx\Operations\OrphanRunFinisher;
use Fluxx\Runtime\FluxxTransports;
use Fluxx\Settings\RuntimeSettingsManager;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\Messenger\Event\WorkerRunningEvent;

/**
 * Automatically finalizes orphaned runs (see {@see OrphanRunFinisher}).
 *
 * Listens to worker idle ticks on the Fluxx transports and runs the finisher at
 * most once per interval, so a worker death (crash, OOM, container loss) is
 * healed by the next worker cycle without any operator action. Exceptions are
 * swallowed: healing is best-effort and must never break message consumption.
 *
 * The check loads runs into the worker's entity manager between two messages, after Messenger
 * cleared it: it is cleared again, or the next handler would get these runs with the state they
 * had at the check (a report request saw its run still running and built nothing).
 */
final class OrphanRunWatchdog implements EventSubscriberInterface
{
    private const CHECK_INTERVAL_SECONDS = 60;

    private ?DateTimeImmutable $lastCheckAt = null;

    public function __construct(
        private OrphanRunFinisher $orphanRunFinisher,
        private RuntimeSettingsManager $runtimeSettingsManager,
        private FluxxTransports $transports,
        private EntityManagerInterface $entityManager,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            WorkerRunningEvent::class => 'onWorkerRunning',
        ];
    }

    public function onWorkerRunning(WorkerRunningEvent $event): void
    {
        if (
            !$this->transports->includesFluxxTransport($event->getWorker()->getMetadata()->getTransportNames())
            || !$event->isWorkerIdle()
        ) {
            return;
        }

        $now = new DateTimeImmutable();

        if ($this->lastCheckAt !== null && $now->getTimestamp() - $this->lastCheckAt->getTimestamp() < self::CHECK_INTERVAL_SECONDS) {
            return;
        }

        $this->lastCheckAt = $now;

        try {
            $this->orphanRunFinisher->finishOrphanRuns($this->runtimeSettingsManager->get()->staleLockTimeoutSeconds);
        } catch (\Throwable) {
            $this->lastCheckAt = null;
        } finally {
            $this->entityManager->clear();
        }
    }
}
