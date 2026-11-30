<?php

declare(strict_types=1);

namespace Fluxx\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\ORM\Query;
use Doctrine\Persistence\ManagerRegistry;
use Fluxx\Entity\Enum\WorkflowRunStatus;
use Fluxx\Entity\Enum\WorkflowStepRunStatus;
use Fluxx\Entity\WorkflowRun;
use Fluxx\Entity\WorkflowStepRun;
use Fluxx\Persistence\FluxxTables;

/**
 * @extends ServiceEntityRepository<WorkflowStepRun>
 */
final class WorkflowStepRunRepository extends ServiceEntityRepository implements WorkflowStepRunLookupInterface
{
    public function __construct(ManagerRegistry $registry, private readonly FluxxTables $tables = new FluxxTables())
    {
        parent::__construct($registry, WorkflowStepRun::class);
    }

    /**
     * @return list<WorkflowStepRun>
     */
    public function findByWorkflowRunOrdered(WorkflowRun $workflowRun): array
    {
        return $this->createQueryBuilder('workflow_step_run')
            ->andWhere('workflow_step_run.workflowRun = :workflowRun')
            ->setParameter('workflowRun', $workflowRun)
            ->orderBy('workflow_step_run.position', \SortDirection::Ascending)
            ->addOrderBy('workflow_step_run.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    public function lockRunAndFindStepRunsOrdered(WorkflowRun $workflowRun): array
    {
        $connection = $this->getEntityManager()->getConnection();

        // FOR NO KEY UPDATE: the payloads stored in the same transaction hold a key share lock on the
        // run through their foreign key, which FOR UPDATE would wait for and deadlock between workers.
        // MySQL and SQLite have no such mode and only get the fresh read.
        if (null !== $workflowRun->id() && $connection->getDatabasePlatform() instanceof PostgreSQLPlatform) {
            $connection->executeQuery(
                'SELECT id FROM '.$this->tables->name('workflow_run').' WHERE id = :id FOR NO KEY UPDATE',
                ['id' => $workflowRun->id()],
            )->fetchOne();
        }

        return $this->createQueryBuilder('workflow_step_run')
            ->andWhere('workflow_step_run.workflowRun = :workflowRun')
            ->setParameter('workflowRun', $workflowRun)
            ->orderBy('workflow_step_run.position', \SortDirection::Ascending)
            ->addOrderBy('workflow_step_run.id', \SortDirection::Ascending)
            ->getQuery()
            ->setHint(Query::HINT_REFRESH, true)
            ->getResult();
    }

    public function findLatestByWorkflowRunAndType(
        WorkflowRun $workflowRun,
        string $stepType,
    ): ?WorkflowStepRun {
        /** @var WorkflowStepRun|null $stepRun */
        $stepRun = $this->createQueryBuilder('workflow_step_run')
            ->andWhere('workflow_step_run.workflowRun = :workflowRun')
            ->andWhere('workflow_step_run.stepType = :stepType')
            ->setParameter('workflowRun', $workflowRun)
            ->setParameter('stepType', $stepType)
            ->orderBy('workflow_step_run.id', \SortDirection::Descending)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $stepRun;
    }

    public function findLatestByWorkflowRunAndStepName(WorkflowRun $workflowRun, string $stepName, ?int $iteration = null): ?WorkflowStepRun
    {
        $queryBuilder = $this->createQueryBuilder('workflow_step_run')
            ->andWhere('workflow_step_run.workflowRun = :workflowRun')
            ->andWhere('workflow_step_run.stepName = :stepName')
            ->setParameter('workflowRun', $workflowRun)
            ->setParameter('stepName', $stepName);

        if (null !== $iteration) {
            $queryBuilder->andWhere('workflow_step_run.iteration = :iteration')->setParameter('iteration', $iteration);
        }

        /** @var WorkflowStepRun|null $stepRun */
        $stepRun = $queryBuilder
            ->orderBy('workflow_step_run.id', \SortDirection::Descending)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $stepRun;
    }

    /**
     * @param list<string> $stepNames
     *
     * @return array<string, WorkflowStepRun>
     */
    public function findCompletedByWorkflowRunAndStepNames(WorkflowRun $workflowRun, array $stepNames, ?int $iteration = null): array
    {
        if ([] === $stepNames) {
            return [];
        }

        $queryBuilder = $this->createQueryBuilder('workflow_step_run')
            ->andWhere('workflow_step_run.workflowRun = :workflowRun')
            ->andWhere('workflow_step_run.stepName IN (:stepNames)')
            ->andWhere('workflow_step_run.status IN (:statuses)')
            ->setParameter('workflowRun', $workflowRun)
            ->setParameter('stepNames', $stepNames)
            ->setParameter('statuses', [WorkflowStepRunStatus::Completed, WorkflowStepRunStatus::CompletedWithWarnings]);

        if (null !== $iteration) {
            $queryBuilder->andWhere('workflow_step_run.iteration = :iteration')->setParameter('iteration', $iteration);
        }

        /** @var list<WorkflowStepRun> $stepRuns */
        $stepRuns = $queryBuilder
            ->orderBy('workflow_step_run.id', \SortDirection::Descending)
            ->getQuery()
            ->getResult();

        $grouped = [];

        foreach ($stepRuns as $stepRun) {
            $grouped[$stepRun->stepName()] ??= $stepRun;
        }

        return $grouped;
    }

    /**
     * @param list<WorkflowRun> $workflowRuns
     *
     * @return array<string, list<WorkflowStepRun>>
     */
    public function findByWorkflowRunsGrouped(array $workflowRuns): array
    {
        if ([] === $workflowRuns) {
            return [];
        }

        /** @var list<WorkflowStepRun> $stepRuns */
        $stepRuns = $this->createQueryBuilder('workflow_step_run')
            ->andWhere('workflow_step_run.workflowRun IN (:workflowRuns)')
            ->setParameter('workflowRuns', $workflowRuns)
            ->orderBy('workflow_step_run.position', \SortDirection::Ascending)
            ->addOrderBy('workflow_step_run.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        $grouped = [];

        foreach ($stepRuns as $stepRun) {
            $grouped[$stepRun->workflowRun()->runId()][] = $stepRun;
        }

        return $grouped;
    }

    /**
     * The step runs a view of active runs needs: every step of the workflow graph, and only the batches of loops
     * that are not finished. A long loop keeps thousands of finished batches that such a view never shows.
     *
     * @param list<WorkflowRun> $workflowRuns
     *
     * @return array<string, list<WorkflowStepRun>> by run id
     */
    public function findOuterAndUnfinishedByWorkflowRunsGrouped(array $workflowRuns): array
    {
        if ([] === $workflowRuns) {
            return [];
        }

        /** @var list<WorkflowStepRun> $stepRuns */
        $stepRuns = $this->createQueryBuilder('workflow_step_run')
            ->andWhere('workflow_step_run.workflowRun IN (:workflowRuns)')
            ->andWhere('workflow_step_run.iteration IS NULL OR workflow_step_run.status IN (:unfinished)')
            ->setParameter('workflowRuns', $workflowRuns)
            ->setParameter('unfinished', [
                WorkflowStepRunStatus::Pending,
                WorkflowStepRunStatus::Relaunched,
                WorkflowStepRunStatus::Retrying,
                WorkflowStepRunStatus::Waiting,
                WorkflowStepRunStatus::Running,
            ])
            ->orderBy('workflow_step_run.position', \SortDirection::Ascending)
            ->addOrderBy('workflow_step_run.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();

        $grouped = [];

        foreach ($stepRuns as $stepRun) {
            $grouped[$stepRun->workflowRun()->runId()][] = $stepRun;
        }

        return $grouped;
    }

    /**
     * When something last happened in each run, over all its step runs, without loading them.
     *
     * @param list<WorkflowRun> $workflowRuns
     *
     * @return array<string, \DateTimeImmutable> by run id
     */
    public function findLastStepActivityByWorkflowRuns(array $workflowRuns): array
    {
        if ([] === $workflowRuns) {
            return [];
        }

        $rows = $this->createQueryBuilder('workflow_step_run')
            ->select('IDENTITY(workflow_step_run.workflowRun) AS workflow_run_id')
            ->addSelect('MAX(COALESCE(workflow_step_run.finishedAt, workflow_step_run.startedAt, workflow_step_run.createdAt)) AS last_activity_at')
            ->andWhere('workflow_step_run.workflowRun IN (:workflowRuns)')
            ->setParameter('workflowRuns', $workflowRuns)
            ->groupBy('workflow_step_run.workflowRun')
            ->getQuery()
            ->getArrayResult();

        $runIdsById = [];

        foreach ($workflowRuns as $workflowRun) {
            $runIdsById[$workflowRun->id()] = $workflowRun->runId();
        }

        $lastActivity = [];

        foreach ($rows as $row) {
            $runId = $runIdsById[(int) $row['workflow_run_id']] ?? null;

            if (null !== $runId && null !== $row['last_activity_at']) {
                $lastActivity[$runId] = new \DateTimeImmutable((string) $row['last_activity_at']);
            }
        }

        return $lastActivity;
    }

    /**
     * @return list<WorkflowStepRun>
     */
    public function findRecentActivity(int $limit = 40): array
    {
        /** @var list<WorkflowStepRun> $stepRuns */
        $stepRuns = $this->createQueryBuilder('workflow_step_run')
            ->innerJoin('workflow_step_run.workflowRun', 'workflow_run')
            ->addSelect('workflow_run')
            ->orderBy('workflow_step_run.id', \SortDirection::Descending)
            ->setMaxResults(max($limit, 1))
            ->getQuery()
            ->getResult();

        return $stepRuns;
    }

    /**
     * @param int|null $iteration for an inner step of a loop, the iteration; null takes its latest step run
     */
    public function findOneByWorkflowNameRunIdAndStepName(string $workflowName, string $runId, string $stepName, ?int $iteration = null): ?WorkflowStepRun
    {
        $queryBuilder = $this->createQueryBuilder('workflow_step_run')
            ->innerJoin('workflow_step_run.workflowRun', 'workflow_run')
            ->addSelect('workflow_run')
            ->andWhere('workflow_run.workflowName = :workflowName')
            ->andWhere('workflow_run.runId = :runId')
            ->andWhere('workflow_step_run.stepName = :stepName')
            ->setParameter('workflowName', $workflowName)
            ->setParameter('runId', $runId)
            ->setParameter('stepName', $stepName);

        if (null !== $iteration) {
            $queryBuilder->andWhere('workflow_step_run.iteration = :iteration')->setParameter('iteration', $iteration);
        }

        /** @var WorkflowStepRun|null $stepRun */
        $stepRun = $queryBuilder
            ->orderBy('workflow_step_run.id', \SortDirection::Descending)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $stepRun;
    }

    public function findLatestCompletedByWorkflowNameAndStepNameAndIdempotenceKey(
        string $workflowName,
        string $stepName,
        string $idempotenceKey,
    ): ?WorkflowStepRun {
        /** @var WorkflowStepRun|null $stepRun */
        $stepRun = $this->createQueryBuilder('workflow_step_run')
            ->innerJoin('workflow_step_run.workflowRun', 'workflow_run')
            ->addSelect('workflow_run')
            ->andWhere('workflow_run.workflowName = :workflowName')
            ->andWhere('workflow_step_run.stepName = :stepName')
            ->andWhere('workflow_step_run.idempotenceKey = :idempotenceKey')
            ->andWhere('workflow_step_run.status = :status')
            ->setParameter('workflowName', $workflowName)
            ->setParameter('stepName', $stepName)
            ->setParameter('idempotenceKey', $idempotenceKey)
            ->setParameter('status', WorkflowStepRunStatus::Completed)
            ->orderBy('workflow_step_run.id', \SortDirection::Descending)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $stepRun;
    }

    /**
     * @param list<string> $workflowNames
     *
     * @return list<WorkflowStepRun>
     */
    public function findFailedByWorkflowNames(array $workflowNames): array
    {
        if ([] === $workflowNames) {
            return [];
        }

        /** @var list<WorkflowStepRun> $stepRuns */
        return $this->createQueryBuilder('workflow_step_run')
            ->innerJoin('workflow_step_run.workflowRun', 'workflow_run')
            ->addSelect('workflow_run')
            ->andWhere('workflow_run.workflowName IN (:workflowNames)')
            ->andWhere('workflow_step_run.status = :stepStatus')
            ->andWhere('workflow_run.status IN (:runStatuses)')
            ->setParameter('workflowNames', array_values(array_unique($workflowNames)))
            ->setParameter('stepStatus', WorkflowStepRunStatus::Failed)
            ->setParameter('runStatuses', [
                WorkflowRunStatus::Failed,
                WorkflowRunStatus::PartiallyFailed,
            ])
            ->orderBy('workflow_run.workflowName', \SortDirection::Ascending)
            ->addOrderBy('workflow_step_run.finishedAt', \SortDirection::Descending)
            ->addOrderBy('workflow_run.createdAt', \SortDirection::Descending)
            ->addOrderBy('workflow_step_run.id', \SortDirection::Descending)
            ->getQuery()
            ->getResult();
    }
}
