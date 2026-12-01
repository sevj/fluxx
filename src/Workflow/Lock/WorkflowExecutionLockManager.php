<?php

declare(strict_types=1);

namespace Fluxx\Workflow\Lock;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Fluxx\Entity\Enum\WorkflowExecutionLockScope;
use Fluxx\Entity\Enum\WorkflowRunStatus;
use Fluxx\Entity\WorkflowExecutionLock;
use Fluxx\Entity\WorkflowRun;
use Fluxx\Repository\WorkflowExecutionLockStoreInterface;
use Fluxx\Repository\WorkflowRunLookupInterface;
use Fluxx\Settings\RuntimeSettingsManager;
use Fluxx\Workflow\WorkflowDefinition;
use Psr\Clock\ClockInterface;
use Switchyard\Contracts\Failure\RetryLaterFailure;

final readonly class WorkflowExecutionLockManager implements WorkflowExecutionLockManagerInterface
{
    public function __construct(
        private EntityManagerInterface $entityManager,
        private WorkflowExecutionLockStoreInterface $workflowExecutionLockRepository,
        private WorkflowRunLookupInterface $workflowRunRepository,
        private WorkflowRunAbandonmentDetector $abandonmentDetector,
        private RuntimeSettingsManager $runtimeSettingsManager,
        private int $conflictRetrySeconds = 30,
        private ?ClockInterface $clock = null,
    ) {
    }

    public function acquire(WorkflowRun $workflowRun, WorkflowDefinition $definition): ?WorkflowExecutionLock
    {
        $configuration = $definition->lock();

        if (null === $configuration) {
            return null;
        }

        $lockKey = $this->buildLockKey($workflowRun, $configuration);
        $activeLock = $this->workflowExecutionLockRepository->findActiveByLockKey($lockKey);

        if (null !== $activeLock && $activeLock->ownerRunId() !== $workflowRun->runId()) {
            if ($this->shouldRecoverStaleLock($activeLock, $configuration)) {
                $activeLock->release('stale_recovered');
                // Doctrine runs inserts before updates: the key must be freed before the new lock claims it.
                $this->entityManager->flush();
            } else {
                throw $this->conflict($workflowRun, $definition->code(), $lockKey, $activeLock->ownerRunId());
            }
        }

        $lock = new WorkflowExecutionLock(
            workflowName: $definition->code(),
            ownerRunId: $workflowRun->runId(),
            lockKey: $lockKey,
            scope: $configuration->scope(),
            businessPartitionKey: null !== $configuration->businessPartitionMetadataKey()
                ? (string) ($workflowRun->metadata()[$configuration->businessPartitionMetadataKey()] ?? '')
                : null,
        );

        $workflowRun->attachExecutionLock($lock->lockKey(), $lock->scope());

        $this->entityManager->persist($lock);

        return $lock;
    }

    public function releaseForRun(WorkflowRun $workflowRun, string $reason): void
    {
        $lock = $this->workflowExecutionLockRepository->findActiveByOwnerRunId($workflowRun->runId());

        if (null === $lock) {
            return;
        }

        $lock->release($reason);
    }

    public function flushFailure(WorkflowRun $workflowRun, UniqueConstraintViolationException $exception): \Throwable
    {
        $lockKey = $workflowRun->lockKey();

        if (null === $lockKey || !str_contains($exception->getMessage(), 'active_lock_key')) {
            return $exception;
        }

        return $this->conflict(
            $workflowRun,
            $workflowRun->workflowName(),
            $lockKey,
            $this->workflowExecutionLockRepository->findActiveByLockKey($lockKey)?->ownerRunId() ?? 'unknown',
        );
    }

    private function conflict(WorkflowRun $workflowRun, string $workflowCode, string $lockKey, string $activeRunId): WorkflowExecutionLockConflict
    {
        // Waiting would never end when the lock belongs to the run whose step starts this one, or to one of its
        // ancestors: that run is itself waiting for this step.
        if (!interface_exists(RetryLaterFailure::class) || $this->startedFrom($workflowRun, $activeRunId)) {
            return new WorkflowExecutionLockConflict($workflowCode, $lockKey, $activeRunId);
        }

        // The end of the active run is unknown: a stale lock is recovered by acquire() itself, so this is a live run.
        $now = $this->clock?->now() ?? new \DateTimeImmutable();

        return new RetryableWorkflowExecutionLockConflict($workflowCode, $lockKey, $activeRunId, $now->modify(\sprintf('+%d seconds', max(1, $this->conflictRetrySeconds))));
    }

    /**
     * Whether $runId is the run, or an ancestor of the run, whose step started $workflowRun ("fluxx:step:<run>/<step>"
     * causes, followed up a bounded number of levels).
     */
    private function startedFrom(WorkflowRun $workflowRun, string $runId): bool
    {
        $cause = $workflowRun->metadata()['cause'] ?? null;

        for ($level = 0; $level < 20 && \is_string($cause) && 1 === preg_match('#^fluxx:step:([^/]+)/#', $cause, $match); ++$level) {
            if ($match[1] === $runId) {
                return true;
            }
            $cause = $this->workflowRunRepository->findOneByRunId($match[1])?->metadata()['cause'] ?? null;
        }

        return false;
    }

    private function shouldRecoverStaleLock(
        WorkflowExecutionLock $lock,
        WorkflowExecutionLockConfiguration $configuration,
    ): bool {
        $ownerRun = $this->workflowRunRepository->findOneByRunId($lock->ownerRunId());

        if (null === $ownerRun) {
            return true;
        }

        if (\in_array($ownerRun->status(), [
            WorkflowRunStatus::Completed,
            WorkflowRunStatus::CompletedWithWarnings,
            WorkflowRunStatus::Cancelled,
            WorkflowRunStatus::Failed,
            WorkflowRunStatus::PartiallyFailed,
        ], true)) {
            return true;
        }

        $staleTimeoutSeconds = min(
            $configuration->staleTimeoutSeconds(),
            $this->runtimeSettingsManager->get()->staleLockTimeoutSeconds,
        );

        return $this->abandonmentDetector->isAbandoned(
            $ownerRun,
            new \DateTimeImmutable(\sprintf('-%d seconds', $staleTimeoutSeconds)),
        );
    }

    private function buildLockKey(
        WorkflowRun $workflowRun,
        WorkflowExecutionLockConfiguration $configuration,
    ): string {
        $segments = [$workflowRun->workflowName()];

        switch ($configuration->scope()) {
            case WorkflowExecutionLockScope::Workflow:
                break;

            case WorkflowExecutionLockScope::WorkflowSource:
                $segments[] = $workflowRun->sourceSystem();
                break;

            case WorkflowExecutionLockScope::WorkflowSourceTarget:
                $segments[] = $workflowRun->sourceSystem();
                $segments[] = $workflowRun->targetSystem();
                break;

            case WorkflowExecutionLockScope::WorkflowBusinessPartition:
                $metadataKey = $configuration->businessPartitionMetadataKey();
                $partitionValue = null !== $metadataKey ? $workflowRun->metadata()[$metadataKey] ?? null : null;

                if (!\is_scalar($partitionValue) || '' === (string) $partitionValue) {
                    throw new \InvalidArgumentException(\sprintf('Workflow "%s" requires metadata key "%s" to build its execution lock.', $workflowRun->workflowName(), (string) $metadataKey));
                }

                $segments[] = (string) $partitionValue;
                break;
        }

        return implode(':', $segments);
    }
}
