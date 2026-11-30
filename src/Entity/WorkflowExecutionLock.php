<?php

declare(strict_types=1);

namespace Fluxx\Entity;

use Doctrine\ORM\Mapping as ORM;
use Fluxx\Entity\Enum\WorkflowExecutionLockScope;
use Fluxx\Repository\WorkflowExecutionLockRepository;
use Switchyard\Kit\Doctrine\UtcDateTimeImmutableType;

#[ORM\Entity(repositoryClass: WorkflowExecutionLockRepository::class)]
#[ORM\Table(name: 'fluxx_workflow_execution_lock')]
#[ORM\Index(name: 'idx_fluxx_workflow_execution_lock_key', columns: ['lock_key'])]
#[ORM\Index(name: 'idx_fluxx_workflow_execution_lock_owner_run_id', columns: ['owner_run_id'])]
#[ORM\UniqueConstraint(name: 'uniq_fluxx_execution_lock_active_lock_key', columns: ['active_lock_key'])]
class WorkflowExecutionLock
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 180)]
    private string $workflowName;

    #[ORM\Column(length: 64)]
    private string $ownerRunId;

    #[ORM\Column(length: 190)]
    private string $lockKey;

    /**
     * Holds the lock key while the lock is active and null afterwards: its unique
     * index allows a single active lock per key on every supported database.
     */
    #[ORM\Column(length: 190, nullable: true)]
    private ?string $activeLockKey;

    #[ORM\Column(enumType: WorkflowExecutionLockScope::class, length: 40)]
    private WorkflowExecutionLockScope $scope;

    #[ORM\Column(length: 180, nullable: true)]
    private ?string $businessPartitionKey = null;

    #[ORM\Column(type: UtcDateTimeImmutableType::NAME)]
    private \DateTimeImmutable $acquiredAt;

    #[ORM\Column(type: UtcDateTimeImmutableType::NAME, nullable: true)]
    private ?\DateTimeImmutable $releasedAt = null;

    #[ORM\Column(length: 50, nullable: true)]
    private ?string $releaseReason = null;

    public function __construct(
        string $workflowName,
        string $ownerRunId,
        string $lockKey,
        WorkflowExecutionLockScope $scope,
        ?string $businessPartitionKey = null,
    ) {
        $this->workflowName = $workflowName;
        $this->ownerRunId = $ownerRunId;
        $this->lockKey = $lockKey;
        $this->activeLockKey = $lockKey;
        $this->scope = $scope;
        $this->businessPartitionKey = $businessPartitionKey;
        $this->acquiredAt = new \DateTimeImmutable();
    }

    public function id(): ?int
    {
        return $this->id;
    }

    public function workflowName(): string
    {
        return $this->workflowName;
    }

    public function ownerRunId(): string
    {
        return $this->ownerRunId;
    }

    public function lockKey(): string
    {
        return $this->lockKey;
    }

    public function scope(): WorkflowExecutionLockScope
    {
        return $this->scope;
    }

    public function businessPartitionKey(): ?string
    {
        return $this->businessPartitionKey;
    }

    public function acquiredAt(): \DateTimeImmutable
    {
        return $this->acquiredAt;
    }

    public function releasedAt(): ?\DateTimeImmutable
    {
        return $this->releasedAt;
    }

    public function releaseReason(): ?string
    {
        return $this->releaseReason;
    }

    public function isActive(): bool
    {
        return null === $this->releasedAt;
    }

    public function release(string $reason, ?\DateTimeImmutable $releasedAt = null): void
    {
        if (null !== $this->releasedAt) {
            return;
        }

        $this->activeLockKey = null;
        $this->releasedAt = $releasedAt ?? new \DateTimeImmutable();
        $this->releaseReason = $reason;
    }
}
