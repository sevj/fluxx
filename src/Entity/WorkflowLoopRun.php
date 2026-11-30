<?php

declare(strict_types=1);

namespace Fluxx\Entity;

use Doctrine\ORM\Mapping as ORM;
use Fluxx\Entity\Enum\WorkflowLoopRunStatus;
use Fluxx\Repository\WorkflowLoopRunRepository;
use Fluxx\Workflow\Loop\LoopRunState;
use Switchyard\Kit\Doctrine\UtcDateTimeImmutableType;

/**
 * One loop of one run: how many iterations it opened, the cursor of the next one, and how it ended.
 * Its step run, the one of the loop node, is what the rest of the run sees.
 */
#[ORM\Entity(repositoryClass: WorkflowLoopRunRepository::class)]
#[ORM\Table(name: 'fluxx_workflow_loop_run')]
#[ORM\UniqueConstraint(name: 'uniq_fluxx_workflow_loop_run_code', columns: ['workflow_run_id', 'loop_code'])]
class WorkflowLoopRun
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\ManyToOne(targetEntity: WorkflowRun::class)]
    #[ORM\JoinColumn(nullable: false, onDelete: 'CASCADE')]
    private WorkflowRun $workflowRun;

    #[ORM\Column(length: 180)]
    private string $loopCode;

    #[ORM\Column(enumType: WorkflowLoopRunStatus::class, length: 30)]
    private WorkflowLoopRunStatus $status;

    #[ORM\Column]
    private int $maxIterations;

    #[ORM\Column]
    private int $maxInFlight;

    #[ORM\Column(options: ['default' => 0])]
    private int $openedCount = 0;

    #[ORM\Column(options: ['default' => 0])]
    private int $completedCount = 0;

    /** @var array<string, mixed>|null */
    #[ORM\Column(type: 'json', nullable: true)]
    private ?array $nextCursor = null;

    #[ORM\Column(nullable: true)]
    private ?int $lastIteration = null;

    #[ORM\Column(nullable: true)]
    private ?int $totalHint = null;

    #[ORM\Column(nullable: true)]
    private ?int $failedIteration = null;

    #[ORM\Column(type: UtcDateTimeImmutableType::NAME)]
    private \DateTimeImmutable $startedAt;

    #[ORM\Column(type: UtcDateTimeImmutableType::NAME, nullable: true)]
    private ?\DateTimeImmutable $finishedAt = null;

    public function __construct(WorkflowRun $workflowRun, string $loopCode, int $maxIterations, int $maxInFlight)
    {
        $this->workflowRun = $workflowRun;
        $this->loopCode = $loopCode;
        $this->maxIterations = $maxIterations;
        $this->maxInFlight = $maxInFlight;
        $this->status = WorkflowLoopRunStatus::Running;
        $this->startedAt = new \DateTimeImmutable();
    }

    /**
     * The loop of a relaunched run that resumes from $fromIteration: the iterations before it are preserved,
     * and the driver of $fromIteration receives $cursor again.
     *
     * @param array<string, mixed>|null $cursor
     */
    public static function resumed(
        WorkflowRun $workflowRun,
        string $loopCode,
        int $maxIterations,
        int $maxInFlight,
        int $fromIteration,
        ?array $cursor,
        ?int $totalHint,
    ): self {
        $loopRun = new self($workflowRun, $loopCode, $maxIterations, $maxInFlight);
        $loopRun->openedCount = $fromIteration - 1;
        $loopRun->completedCount = $fromIteration - 1;
        $loopRun->nextCursor = $cursor ?? [];
        $loopRun->totalHint = $totalHint;

        return $loopRun;
    }

    public function id(): ?int
    {
        return $this->id;
    }

    public function workflowRun(): WorkflowRun
    {
        return $this->workflowRun;
    }

    public function loopCode(): string
    {
        return $this->loopCode;
    }

    public function status(): WorkflowLoopRunStatus
    {
        return $this->status;
    }

    public function maxIterations(): int
    {
        return $this->maxIterations;
    }

    public function maxInFlight(): int
    {
        return $this->maxInFlight;
    }

    public function openedCount(): int
    {
        return $this->openedCount;
    }

    public function completedCount(): int
    {
        return $this->completedCount;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function nextCursor(): ?array
    {
        return $this->nextCursor;
    }

    public function lastIteration(): ?int
    {
        return $this->lastIteration;
    }

    public function totalHint(): ?int
    {
        return $this->totalHint;
    }

    public function failedIteration(): ?int
    {
        return $this->failedIteration;
    }

    public function startedAt(): \DateTimeImmutable
    {
        return $this->startedAt;
    }

    public function finishedAt(): ?\DateTimeImmutable
    {
        return $this->finishedAt;
    }

    public function state(): LoopRunState
    {
        return new LoopRunState($this->openedCount, $this->nextCursor, $this->lastIteration);
    }

    /**
     * The cursor has been handed to the driver of the iteration just opened.
     */
    public function open(int $iteration): void
    {
        $this->openedCount = max($this->openedCount, $iteration);
        $this->nextCursor = null;
    }

    /**
     * @param array<string, mixed> $cursor
     */
    public function recordNext(array $cursor, ?int $total): void
    {
        $this->nextCursor = $cursor;
        $this->totalHint = $total ?? $this->totalHint;
    }

    public function recordLast(int $iteration): void
    {
        $this->lastIteration = $iteration;
        $this->nextCursor = null;
        $this->totalHint = $iteration;
    }

    public function recordProgress(int $completedCount, ?int $failedIteration): void
    {
        $this->completedCount = $completedCount;
        $this->failedIteration = $failedIteration;
    }

    public function finish(WorkflowLoopRunStatus $status, ?\DateTimeImmutable $finishedAt = null): void
    {
        $this->status = $status;
        $this->finishedAt = $finishedAt ?? new \DateTimeImmutable();
    }
}
