<?php

declare(strict_types=1);

namespace Fluxx\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Fluxx\Entity\RuntimeWorkerState;
use Symfony\Contracts\Service\ResetInterface;

/**
 * @extends ServiceEntityRepository<RuntimeWorkerState>
 */
final class RuntimeWorkerStateRepository extends ServiceEntityRepository implements RuntimeWorkerStateLookupInterface, ResetInterface
{
    /** Seconds the workers of a transport, once read, serve the request again: long-lived workers read what others write. */
    private const int MAX_AGE = 5;

    /**
     * The workers of each transport read in this request: the run board and the runtime snapshot of the suite's
     * health both ask for them on Fluxx's home.
     *
     * @var array<string, array{at: int, states: array<string, RuntimeWorkerState>}>
     */
    private array $byTransport = [];

    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, RuntimeWorkerState::class);
    }

    public function reset(): void
    {
        $this->byTransport = [];
    }

    public function findOneByWorkerName(string $workerName): ?RuntimeWorkerState
    {
        /** @var RuntimeWorkerState|null $workerState */
        $workerState = $this->findOneBy(['workerName' => $workerName]);

        return $workerState;
    }

    /**
     * @return array<string, RuntimeWorkerState>
     */
    public function findIndexedByTransportName(string $transportName): array
    {
        $read = $this->byTransport[$transportName] ?? null;
        if (null !== $read && time() - $read['at'] <= self::MAX_AGE) {
            return $read['states'];
        }
        $states = $this->readIndexedByTransportName($transportName);
        $this->byTransport[$transportName] = ['at' => time(), 'states' => $states];

        return $states;
    }

    /**
     * @return array<string, RuntimeWorkerState>
     */
    private function readIndexedByTransportName(string $transportName): array
    {
        /** @var list<RuntimeWorkerState> $workerStates */
        $workerStates = $this->createQueryBuilder('runtime_worker_state')
            ->andWhere('runtime_worker_state.transportName = :transportName')
            ->setParameter('transportName', $transportName)
            ->orderBy('runtime_worker_state.workerName', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        $indexed = [];

        foreach ($workerStates as $workerState) {
            $indexed[$workerState->workerName()] = $workerState;
        }

        return $indexed;
    }

    /**
     * Whether a worker is processing a message of this run: a fresh heartbeat, or a step it started since the
     * threshold. A worker sends no heartbeat while a step runs, so a long step alone does not make it dead.
     */
    public function hasActiveWorkerForRun(string $runId, \DateTimeImmutable $heartbeatThreshold): bool
    {
        return [] !== $this->findProcessingRunIds([$runId], $heartbeatThreshold, $heartbeatThreshold);
    }

    /**
     * Returns the distinct run identifiers from the provided list that a worker
     * is still claiming: either a fresh processing heartbeat (between two
     * dispatched steps) or a processing slot started recently (mid-step, where
     * no heartbeat is emitted until the handler returns).
     *
     * @param list<string> $runIds
     *
     * @return list<string>
     */
    /**
     * Workers recorded as processing a message of one of these runs, live or not.
     *
     * @param list<string> $runIds
     *
     * @return list<RuntimeWorkerState>
     */
    public function findProcessingByRunIds(array $runIds): array
    {
        if ([] === $runIds) {
            return [];
        }

        /** @var list<RuntimeWorkerState> $workerStates */
        $workerStates = $this->createQueryBuilder('runtime_worker_state')
            ->andWhere('runtime_worker_state.runId IN (:runIds)')
            ->andWhere('runtime_worker_state.status = :status')
            ->setParameter('runIds', array_values(array_unique($runIds)))
            ->setParameter('status', 'processing')
            ->getQuery()
            ->getResult();

        return $workerStates;
    }

    public function findProcessingRunIds(
        array $runIds,
        \DateTimeImmutable $heartbeatThreshold,
        \DateTimeImmutable $processingStartedThreshold,
    ): array {
        if ([] === $runIds) {
            return [];
        }

        /** @var list<RuntimeWorkerState> $workerStates */
        $workerStates = $this->createQueryBuilder('runtime_worker_state')
            ->andWhere('runtime_worker_state.runId IN (:runIds)')
            ->andWhere('runtime_worker_state.status = :status')
            ->setParameter('runIds', array_values(array_unique($runIds)))
            ->setParameter('status', 'processing')
            ->getQuery()
            ->getResult();

        $liveRunIds = [];

        foreach ($workerStates as $workerState) {
            $hasFreshHeartbeat = $workerState->lastHeartbeatAt() >= $heartbeatThreshold;
            $hasRecentProcessingStart = null !== $workerState->startedProcessingAt()
                && $workerState->startedProcessingAt() >= $processingStartedThreshold;

            if ($hasFreshHeartbeat || $hasRecentProcessingStart) {
                $liveRunIds[$workerState->runId()] = true;
            }
        }

        return array_keys($liveRunIds);
    }
}
