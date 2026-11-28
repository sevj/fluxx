<?php

declare(strict_types=1);

namespace Fluxx\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;
use Fluxx\Entity\WorkflowLoopRun;
use Fluxx\Entity\WorkflowRun;

/**
 * @extends ServiceEntityRepository<WorkflowLoopRun>
 */
final class WorkflowLoopRunRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, WorkflowLoopRun::class);
    }

    /**
     * @return list<WorkflowLoopRun>
     */
    public function findByWorkflowRun(WorkflowRun $workflowRun): array
    {
        return $this->findBy(['workflowRun' => $workflowRun], ['id' => 'ASC']);
    }

    /**
     * @param list<WorkflowRun> $workflowRuns
     *
     * @return array<string, array<string, WorkflowLoopRun>> loop runs by run id, then by loop code
     */
    public function findByWorkflowRunsGrouped(array $workflowRuns): array
    {
        if ([] === $workflowRuns) {
            return [];
        }

        /** @var list<WorkflowLoopRun> $loopRuns */
        $loopRuns = $this->createQueryBuilder('loop_run')
            ->andWhere('loop_run.workflowRun IN (:workflowRuns)')
            ->setParameter('workflowRuns', $workflowRuns)
            ->getQuery()
            ->getResult();
        $grouped = [];

        foreach ($loopRuns as $loopRun) {
            $grouped[$loopRun->workflowRun()->runId()][$loopRun->loopCode()] = $loopRun;
        }

        return $grouped;
    }
}
