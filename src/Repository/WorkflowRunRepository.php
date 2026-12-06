<?php

declare(strict_types=1);

namespace Fluxx\Repository;

use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Platforms\AbstractMySQLPlatform;
use Doctrine\DBAL\Platforms\PostgreSQLPlatform;
use Doctrine\DBAL\Platforms\SQLitePlatform;
use Doctrine\ORM\QueryBuilder;
use Doctrine\Persistence\ManagerRegistry;
use Fluxx\Entity\Enum\WorkflowRunStatus;
use Fluxx\Entity\WorkflowRun;
use Fluxx\Persistence\FluxxTables;
use Fluxx\Ui\WorkflowRunFilters;
use Switchyard\Kit\Doctrine\UtcDateTimeImmutableType;

/**
 * @extends ServiceEntityRepository<WorkflowRun>
 */
final class WorkflowRunRepository extends ServiceEntityRepository implements WorkflowRunLookupInterface, WorkflowRunBatchLookupInterface, SuiteRunLookupInterface, SuiteRunPagesInterface, RunStartsInterface
{
    private const int SPARE_RELAUNCH_CANDIDATES = 5;

    public function __construct(ManagerRegistry $registry, private readonly FluxxTables $tables = new FluxxTables())
    {
        parent::__construct($registry, WorkflowRun::class);
    }

    public function findOneByRunId(string $runId): ?WorkflowRun
    {
        // A run this request already loaded: the run page, then the suite's references to it, would read it twice.
        // findOneBy() would hand back this same managed object anyway, without refreshing it.
        $unitOfWork = $this->getEntityManager()->getUnitOfWork();
        foreach ($unitOfWork->getIdentityMap()[WorkflowRun::class] ?? [] as $loaded) {
            if ($loaded instanceof WorkflowRun && $loaded->runId() === $runId && !$unitOfWork->isScheduledForDelete($loaded)) {
                return $loaded;
            }
        }

        return $this->findOneBy(['runId' => $runId]);
    }

    /**
     * @return array{status: string, metadata: array<string, mixed>, finishedAt: ?\DateTimeImmutable}|null
     */
    public function findPersistedRunStateByRunId(string $runId): ?array
    {
        $row = $this->getEntityManager()->getConnection()->fetchAssociative(
            'SELECT status, metadata, finished_at FROM '.$this->tables->name('workflow_run').' WHERE run_id = :runId',
            ['runId' => $runId],
        );

        if (!\is_array($row)) {
            return null;
        }

        $metadata = json_decode((string) ($row['metadata'] ?? '[]'), true);

        return [
            'status' => (string) ($row['status'] ?? ''),
            'metadata' => \is_array($metadata) ? $metadata : [],
            'finishedAt' => isset($row['finished_at']) && \is_string($row['finished_at']) && '' !== $row['finished_at']
                ? new \DateTimeImmutable($row['finished_at'])
                : null,
        ];
    }

    /**
     * @param list<string> $runIds
     *
     * @return array<string, WorkflowRun>
     */
    public function findByRunIdsIndexed(array $runIds): array
    {
        if ([] === $runIds) {
            return [];
        }

        /** @var list<WorkflowRun> $runs */
        $runs = $this->createQueryBuilder('workflow_run')
            ->andWhere('workflow_run.runId IN (:runIds)')
            ->setParameter('runIds', array_values(array_unique($runIds)))
            ->getQuery()
            ->getResult();

        $indexed = [];

        foreach ($runs as $run) {
            $indexed[$run->runId()] = $run;
        }

        return $indexed;
    }

    /**
     * @return list<WorkflowRun>
     */
    public function findLatestByWorkflowName(string $workflowName, int $limit = 20): array
    {
        return $this->createQueryBuilder('workflow_run')
            ->andWhere('workflow_run.workflowName = :workflowName')
            ->setParameter('workflowName', $workflowName)
            ->orderBy('workflow_run.createdAt', \SortDirection::Descending)
            ->setMaxResults($limit)
            ->getQuery()
            ->getResult();
    }

    public function countByWorkflowName(string $workflowName): int
    {
        return (int) $this->createQueryBuilder('workflow_run')
            ->select('COUNT(workflow_run.id)')
            ->andWhere('workflow_run.workflowName = :workflowName')
            ->setParameter('workflowName', $workflowName)
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function findLatestOneByWorkflowName(string $workflowName): ?WorkflowRun
    {
        /** @var WorkflowRun|null $workflowRun */
        $workflowRun = $this->createQueryBuilder('workflow_run')
            ->andWhere('workflow_run.workflowName = :workflowName')
            ->setParameter('workflowName', $workflowName)
            ->orderBy('workflow_run.createdAt', \SortDirection::Descending)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $workflowRun;
    }

    /**
     * @return list<WorkflowRun>
     */
    public function findPaginatedByWorkflowName(string $workflowName, int $limit, int $offset): array
    {
        return $this->createQueryBuilder('workflow_run')
            ->andWhere('workflow_run.workflowName = :workflowName')
            ->setParameter('workflowName', $workflowName)
            ->orderBy('workflow_run.createdAt', \SortDirection::Descending)
            ->addOrderBy('workflow_run.id', \SortDirection::Descending)
            ->setFirstResult(max($offset, 0))
            ->setMaxResults(max($limit, 1))
            ->getQuery()
            ->getResult();
    }

    /**
     * Runs the observer must hear about: those created, started or finished since the given
     * instant, and every run still active. Runs whose payloads were pruned are left out: their
     * outcome was reported before, and their pruned status would hide it. Paginated on the id,
     * after the given one.
     *
     * @return list<WorkflowRun>
     */
    public function findObservableSince(\DateTimeImmutable $since, int $afterId, int $limit): array
    {
        $queryBuilder = $this->createQueryBuilder('workflow_run');

        return $queryBuilder
            ->andWhere('workflow_run.id > :afterId')
            ->andWhere('workflow_run.status != :pruned')
            ->andWhere($queryBuilder->expr()->orX(
                'workflow_run.createdAt >= :since',
                'workflow_run.startedAt >= :since',
                'workflow_run.finishedAt >= :since',
                'workflow_run.status IN (:active)',
            ))
            ->setParameter('afterId', $afterId)
            ->setParameter('pruned', WorkflowRunStatus::PayloadsPruned)
            ->setParameter('since', $since, UtcDateTimeImmutableType::NAME)
            ->setParameter('active', [
                WorkflowRunStatus::Pending,
                WorkflowRunStatus::Relaunched,
                WorkflowRunStatus::Retrying,
                WorkflowRunStatus::Waiting,
                WorkflowRunStatus::Running,
            ])
            ->orderBy('workflow_run.id', \SortDirection::Ascending)
            ->setMaxResults(max($limit, 1))
            ->getQuery()
            ->getResult();
    }

    /**
     * @return list<WorkflowRun>
     */
    public function findActiveRuns(int $limit = 50): array
    {
        return $this->createQueryBuilder('workflow_run')
            ->andWhere('workflow_run.status IN (:statuses)')
            ->setParameter('statuses', [
                WorkflowRunStatus::Pending,
                WorkflowRunStatus::Relaunched,
                WorkflowRunStatus::Retrying,
                WorkflowRunStatus::Waiting,
                WorkflowRunStatus::Running,
            ])
            ->orderBy('workflow_run.createdAt', \SortDirection::Ascending)
            ->addOrderBy('workflow_run.id', \SortDirection::Ascending)
            ->setFirstResult(0)
            ->setMaxResults(max($limit, 1))
            ->getQuery()
            ->getResult();
    }

    /**
     * Active runs a worker has started: runs still waiting for one to pick them
     * up (pending, or relaunched and not yet started) are left out.
     *
     * @return list<WorkflowRun>
     */
    public function findStartedActiveRuns(int $limit = 50): array
    {
        return $this->createQueryBuilder('workflow_run')
            ->andWhere('workflow_run.status IN (:statuses)')
            ->setParameter('statuses', [
                WorkflowRunStatus::Retrying,
                WorkflowRunStatus::Waiting,
                WorkflowRunStatus::Running,
            ])
            ->orderBy('workflow_run.createdAt', \SortDirection::Ascending)
            ->addOrderBy('workflow_run.id', \SortDirection::Ascending)
            ->setFirstResult(0)
            ->setMaxResults(max($limit, 1))
            ->getQuery()
            ->getResult();
    }

    public function countErroredByWorkflowName(string $workflowName): int
    {
        return (int) $this->createQueryBuilder('workflow_run')
            ->select('COUNT(workflow_run.id)')
            ->andWhere('workflow_run.workflowName = :workflowName')
            ->andWhere('workflow_run.status IN (:statuses)')
            ->setParameter('workflowName', $workflowName)
            ->setParameter('statuses', [
                WorkflowRunStatus::Failed,
                WorkflowRunStatus::PartiallyFailed,
            ])
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function findLatestErrorAtByWorkflowName(string $workflowName): ?\DateTimeImmutable
    {
        /** @var WorkflowRun|null $workflowRun */
        $workflowRun = $this->createQueryBuilder('workflow_run')
            ->andWhere('workflow_run.workflowName = :workflowName')
            ->andWhere('workflow_run.status IN (:statuses)')
            ->setParameter('workflowName', $workflowName)
            ->setParameter('statuses', [
                WorkflowRunStatus::Failed,
                WorkflowRunStatus::PartiallyFailed,
            ])
            ->orderBy('workflow_run.finishedAt', \SortDirection::Descending)
            ->addOrderBy('workflow_run.createdAt', \SortDirection::Descending)
            ->setMaxResults(1)
            ->getQuery()
            ->getOneOrNullResult();

        return $workflowRun?->finishedAt() ?? $workflowRun?->createdAt();
    }

    /**
     * @return list<WorkflowRun>
     */
    public function findCreatedSinceByWorkflowName(string $workflowName, \DateTimeImmutable $startAt): array
    {
        return $this->createQueryBuilder('workflow_run')
            ->andWhere('workflow_run.workflowName = :workflowName')
            ->andWhere('workflow_run.createdAt >= :startAt')
            ->setParameter('workflowName', $workflowName)
            ->setParameter('startAt', $startAt, UtcDateTimeImmutableType::NAME)
            ->orderBy('workflow_run.createdAt', \SortDirection::Ascending)
            ->addOrderBy('workflow_run.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * @return list<WorkflowRun>
     */
    public function findCreatedBetween(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        return $this->createQueryBuilder('workflow_run')
            ->andWhere('workflow_run.createdAt >= :from')
            ->andWhere('workflow_run.createdAt <= :to')
            ->setParameter('from', $from, UtcDateTimeImmutableType::NAME)
            ->setParameter('to', $to, UtcDateTimeImmutableType::NAME)
            ->orderBy('workflow_run.createdAt', \SortDirection::Ascending)
            ->addOrderBy('workflow_run.id', \SortDirection::Ascending)
            ->getQuery()
            ->getResult();
    }

    /**
     * @return array<string, array{executionCount: int, errorCount: int}>
     */
    public function aggregateCreatedSince(\DateTimeImmutable $startAt, string $bucket, ?string $workflowName = null): array
    {
        $connection = $this->getEntityManager()->getConnection();
        $bucketExpression = $this->bucketExpression('created_at', $bucket);
        $rows = $connection->fetchAllAssociative(
            \sprintf(
                'SELECT %1$s AS bucket_key, COUNT(*) AS execution_count, SUM(CASE WHEN status IN (:errorStatuses) THEN 1 ELSE 0 END) AS error_count
                 FROM '.$this->tables->name('workflow_run').'
                 WHERE created_at >= :startAt
                   %2$s
                 GROUP BY %1$s',
                $bucketExpression,
                $this->workflowNameCondition($workflowName),
            ),
            [
                ...$this->workflowNameParameter($workflowName),
                'startAt' => $startAt,
                'errorStatuses' => [
                    WorkflowRunStatus::Failed->value,
                    WorkflowRunStatus::PartiallyFailed->value,
                ],
            ],
            [
                'startAt' => UtcDateTimeImmutableType::NAME,
                'errorStatuses' => ArrayParameterType::STRING,
            ],
        );

        $bucketStats = [];

        foreach ($rows as $row) {
            $bucketKey = (string) ($row['bucket_key'] ?? '');

            if ('' === $bucketKey) {
                continue;
            }

            $bucketStats[$bucketKey] = [
                'executionCount' => (int) ($row['execution_count'] ?? 0),
                'errorCount' => (int) ($row['error_count'] ?? 0),
            ];
        }

        return $bucketStats;
    }

    /**
     * @return array{
     *     runCount: int,
     *     failedCount: int,
     *     partialFailedCount: int,
     *     relaunchCount: int,
     *     durationCount: int,
     *     durationTotal: int,
     *     durationP95: ?int
     * }
     */
    public function summarizeCreatedSince(\DateTimeImmutable $startAt, ?string $workflowName = null): array
    {
        $connection = $this->getEntityManager()->getConnection();
        $metadataTextExpression = $this->jsonTextExpression('metadata');
        $summary = $connection->fetchAssociative(
            \sprintf(
                'SELECT
                    COUNT(*) AS run_count,
                    SUM(CASE WHEN status = :failedStatus THEN 1 ELSE 0 END) AS failed_count,
                    SUM(CASE WHEN status = :partialFailedStatus THEN 1 ELSE 0 END) AS partial_failed_count,
                    SUM(CASE WHEN %s LIKE :relaunchMarker THEN 1 ELSE 0 END) AS relaunch_count
                 FROM '.$this->tables->name('workflow_run').'
                 WHERE created_at >= :startAt
                   %s',
                $metadataTextExpression,
                $this->workflowNameCondition($workflowName),
            ),
            [
                ...$this->workflowNameParameter($workflowName),
                'startAt' => $startAt,
                'failedStatus' => WorkflowRunStatus::Failed->value,
                'partialFailedStatus' => WorkflowRunStatus::PartiallyFailed->value,
                'relaunchMarker' => '%"relaunch":%',
            ],
            [
                'startAt' => UtcDateTimeImmutableType::NAME,
            ],
        ) ?: [];

        // The database sums the durations and finds the 95th percentile: a month of runs is thousands of rows.
        $duration = $this->durationExpression('started_at', 'finished_at');
        $finished = \sprintf(
            ' FROM '.$this->tables->name('workflow_run').'
             WHERE created_at >= :startAt
               %s
               AND status IN (:finishedStatuses)
               AND started_at IS NOT NULL
               AND finished_at IS NOT NULL',
            $this->workflowNameCondition($workflowName),
        );
        $parameters = [
            ...$this->workflowNameParameter($workflowName),
            'startAt' => $startAt,
            // A failed run ends when it gets cleaned up, sometimes days later: its duration means nothing.
            'finishedStatuses' => [
                WorkflowRunStatus::Completed->value,
                WorkflowRunStatus::CompletedWithWarnings->value,
                WorkflowRunStatus::PartiallyFailed->value,
            ],
        ];
        $types = [
            'startAt' => UtcDateTimeImmutableType::NAME,
            'finishedStatuses' => ArrayParameterType::STRING,
        ];
        $durations = $connection->fetchAssociative('SELECT COUNT(*) AS duration_count, SUM('.$duration.') AS duration_total'.$finished, $parameters, $types) ?: [];
        $durationCount = is_numeric($durations['duration_count'] ?? null) ? (int) $durations['duration_count'] : 0;
        $p95 = null;
        if ($durationCount > 0) {
            $value = $connection->fetchOne(
                $connection->getDatabasePlatform()->modifyLimitQuery('SELECT '.$duration.' AS duration_ms'.$finished.' ORDER BY duration_ms', 1, max((int) ceil($durationCount * 0.95) - 1, 0)),
                $parameters,
                $types,
            );
            $p95 = is_numeric($value) ? max((int) $value, 0) : null;
        }

        return [
            'runCount' => (int) ($summary['run_count'] ?? 0),
            'failedCount' => (int) ($summary['failed_count'] ?? 0),
            'partialFailedCount' => (int) ($summary['partial_failed_count'] ?? 0),
            'relaunchCount' => (int) ($summary['relaunch_count'] ?? 0),
            'durationCount' => $durationCount,
            'durationTotal' => is_numeric($durations['duration_total'] ?? null) ? max((int) $durations['duration_total'], 0) : 0,
            'durationP95' => $p95,
        ];
    }

    /**
     * @param list<string> $workflowNames
     *
     * @return array<string, array{
     *     executionCount: int,
     *     errorCount: int,
     *     lastExecutionAt: ?\DateTimeImmutable,
     *     lastErrorAt: ?\DateTimeImmutable
     * }>
     */
    public function summarizeByWorkflowNames(array $workflowNames): array
    {
        $workflowNames = array_values(array_unique(array_filter(
            $workflowNames,
            static fn (string $workflowName): bool => '' !== $workflowName,
        )));

        if ([] === $workflowNames) {
            return [];
        }

        $rows = $this->getEntityManager()->getConnection()->fetchAllAssociative(
            'SELECT
                workflow_name,
                COUNT(*) AS execution_count,
                SUM(CASE WHEN status IN (:errorStatuses) THEN 1 ELSE 0 END) AS error_count,
                MAX(created_at) AS last_execution_at,
                MAX(CASE WHEN status IN (:errorStatuses) THEN COALESCE(finished_at, created_at) ELSE NULL END) AS last_error_at
             FROM '.$this->tables->name('workflow_run').'
             WHERE workflow_name IN (:workflowNames)
             GROUP BY workflow_name',
            [
                'workflowNames' => $workflowNames,
                'errorStatuses' => [
                    WorkflowRunStatus::Failed->value,
                    WorkflowRunStatus::PartiallyFailed->value,
                ],
            ],
            [
                'workflowNames' => ArrayParameterType::STRING,
                'errorStatuses' => ArrayParameterType::STRING,
            ],
        );

        $summary = [];

        foreach ($rows as $row) {
            $workflowName = (string) ($row['workflow_name'] ?? '');

            if ('' === $workflowName) {
                continue;
            }

            $summary[$workflowName] = [
                'executionCount' => (int) ($row['execution_count'] ?? 0),
                'errorCount' => (int) ($row['error_count'] ?? 0),
                'lastExecutionAt' => $this->toDateTimeImmutable($row['last_execution_at'] ?? null),
                'lastErrorAt' => $this->toDateTimeImmutable($row['last_error_at'] ?? null),
            ];
        }

        return $summary;
    }

    /**
     * Each workflow's runs created in a window, in two queries whatever the number of workflows: the counts, then the
     * latest run of each, wherever it falls.
     *
     * @return array<string, array{runs: int, failed: int, warnings: int, active: int, lastFailedAt: ?\DateTimeImmutable, latest: ?array{runId: string, status: string, createdAt: ?\DateTimeImmutable, errorMessage: ?string}}>
     */
    public function summarizeBetween(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $table = $this->tables->name('workflow_run');
        $connection = $this->getEntityManager()->getConnection();
        $utc = new \DateTimeZone('UTC');
        $summary = [];

        foreach ($connection->fetchAllAssociative(
            'SELECT
                workflow_name,
                COUNT(*) AS runs,
                SUM(CASE WHEN status IN (:failed) THEN 1 ELSE 0 END) AS failed,
                SUM(CASE WHEN status = :warnings THEN 1 ELSE 0 END) AS warnings,
                SUM(CASE WHEN status IN (:active) THEN 1 ELSE 0 END) AS active,
                MAX(CASE WHEN status IN (:failed) THEN COALESCE(finished_at, created_at) ELSE NULL END) AS last_failed_at
             FROM '.$table.'
             WHERE created_at >= :from AND created_at <= :to
             GROUP BY workflow_name',
            [
                'failed' => [WorkflowRunStatus::Failed->value, WorkflowRunStatus::PartiallyFailed->value],
                'warnings' => WorkflowRunStatus::CompletedWithWarnings->value,
                'active' => [WorkflowRunStatus::Pending->value, WorkflowRunStatus::Running->value, WorkflowRunStatus::Retrying->value, WorkflowRunStatus::Waiting->value, WorkflowRunStatus::Relaunched->value],
                'from' => $from->setTimezone($utc)->format('Y-m-d H:i:s'),
                'to' => $to->setTimezone($utc)->format('Y-m-d H:i:s'),
            ],
            ['failed' => ArrayParameterType::STRING, 'active' => ArrayParameterType::STRING],
        ) as $row) {
            $summary[self::text($row['workflow_name'] ?? null)] = [
                'runs' => self::number($row['runs'] ?? null),
                'failed' => self::number($row['failed'] ?? null),
                'warnings' => self::number($row['warnings'] ?? null),
                'active' => self::number($row['active'] ?? null),
                'lastFailedAt' => $this->toDateTimeImmutable($row['last_failed_at'] ?? null),
                'latest' => null,
            ];
        }

        foreach ($connection->fetchAllAssociative(
            'SELECT run.workflow_name, run.run_id, run.status, run.created_at, run.error_message
             FROM '.$table.' run
             JOIN (SELECT workflow_name, MAX(id) AS id FROM '.$table.' GROUP BY workflow_name) latest ON latest.id = run.id',
        ) as $row) {
            $name = self::text($row['workflow_name'] ?? null);
            $summary[$name] ??= ['runs' => 0, 'failed' => 0, 'warnings' => 0, 'active' => 0, 'lastFailedAt' => null, 'latest' => null];
            $summary[$name]['latest'] = [
                'runId' => self::text($row['run_id'] ?? null),
                'status' => self::text($row['status'] ?? null),
                'createdAt' => $this->toDateTimeImmutable($row['created_at'] ?? null),
                'errorMessage' => \is_string($row['error_message'] ?? null) ? $row['error_message'] : null,
            ];
        }
        unset($summary['']);

        return $summary;
    }

    private static function text(mixed $value): string
    {
        return \is_scalar($value) ? (string) $value : '';
    }

    private static function number(mixed $value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    public function countByFilters(WorkflowRunFilters $filters): int
    {
        return (int) $this->createFilteredQueryBuilder($filters)
            ->select('COUNT(workflow_run.id)')
            ->getQuery()
            ->getSingleScalarResult();
    }

    /**
     * @return list<WorkflowRun>
     */
    public function findPaginatedByFilters(WorkflowRunFilters $filters, int $limit, int $offset): array
    {
        return $this->createFilteredQueryBuilder($filters)
            ->orderBy('workflow_run.createdAt', \SortDirection::Descending)
            ->addOrderBy('workflow_run.id', \SortDirection::Descending)
            ->setFirstResult(max($offset, 0))
            ->setMaxResults(max($limit, 1))
            ->getQuery()
            ->getResult();
    }

    private function createFilteredQueryBuilder(WorkflowRunFilters $filters): QueryBuilder
    {
        $queryBuilder = $this->createQueryBuilder('workflow_run');
        $errorStatuses = [
            WorkflowRunStatus::Failed,
            WorkflowRunStatus::PartiallyFailed,
        ];

        if ('' !== $filters->searchQuery()) {
            $queryBuilder
                ->andWhere('
                    LOWER(workflow_run.runId) LIKE :search
                    OR LOWER(workflow_run.workflowName) LIKE :search
                    OR LOWER(workflow_run.sourceSystem) LIKE :search
                    OR LOWER(workflow_run.targetSystem) LIKE :search
                    OR LOWER(workflow_run.trigger) LIKE :search
                    OR LOWER(COALESCE(workflow_run.batchId, \'\')) LIKE :search
                    OR LOWER(COALESCE(workflow_run.errorMessage, \'\')) LIKE :search
                    OR LOWER(COALESCE(workflow_run.lockKey, \'\')) LIKE :search
                ')
                ->setParameter('search', '%'.mb_strtolower($filters->searchQuery()).'%');
        }

        if (null !== $filters->workflowCode()) {
            $queryBuilder
                ->andWhere('workflow_run.workflowName = :workflowName')
                ->setParameter('workflowName', $filters->workflowCode());
        }

        if ($filters->status() === WorkflowRunStatus::CompletedWithWarnings->value) {
            $queryBuilder
                ->andWhere('workflow_run.status = :status OR (workflow_run.status = :prunedStatus AND workflow_run.warningCount > 0)')
                ->setParameter('status', $filters->status())
                ->setParameter('prunedStatus', WorkflowRunStatus::PayloadsPruned);
        } elseif (null !== $filters->status()) {
            $queryBuilder
                ->andWhere('workflow_run.status = :status')
                ->setParameter('status', $filters->status());
        }

        if (null !== $filters->sourceSystem()) {
            $queryBuilder
                ->andWhere('workflow_run.sourceSystem = :sourceSystem')
                ->setParameter('sourceSystem', $filters->sourceSystem());
        }

        if (null !== $filters->targetSystem()) {
            $queryBuilder
                ->andWhere('workflow_run.targetSystem = :targetSystem')
                ->setParameter('targetSystem', $filters->targetSystem());
        }

        if ('with' === $filters->errorPresence()) {
            $queryBuilder
                ->andWhere('workflow_run.status IN (:errorStatuses)')
                ->setParameter('errorStatuses', $errorStatuses);
        } elseif ('without' === $filters->errorPresence()) {
            $queryBuilder
                ->andWhere('workflow_run.status NOT IN (:errorStatuses)')
                ->setParameter('errorStatuses', $errorStatuses);
        }

        if (null !== $filters->dateFrom()) {
            $queryBuilder
                ->andWhere('workflow_run.createdAt >= :dateFrom')
                ->setParameter('dateFrom', $filters->dateFrom(), UtcDateTimeImmutableType::NAME);
        }

        if (null !== $filters->dateTo()) {
            $queryBuilder
                ->andWhere('workflow_run.createdAt <= :dateTo')
                ->setParameter('dateTo', $filters->dateTo(), UtcDateTimeImmutableType::NAME);
        }

        return $queryBuilder;
    }

    private function workflowNameCondition(?string $workflowName): string
    {
        return null !== $workflowName ? 'AND workflow_name = :workflowName' : '';
    }

    /**
     * @return array<string, string>
     */
    private function workflowNameParameter(?string $workflowName): array
    {
        return null !== $workflowName ? ['workflowName' => $workflowName] : [];
    }

    private function bucketExpression(string $column, string $bucket): string
    {
        $platform = $this->getEntityManager()->getConnection()->getDatabasePlatform();
        $format = match ($bucket) {
            'month' => '%Y-%m',
            'hour' => '%Y-%m-%d %H',
            default => '%Y-%m-%d',
        };

        if ($platform instanceof PostgreSQLPlatform) {
            return \sprintf(
                "TO_CHAR(%s, '%s')",
                $column,
                match ($bucket) {
                    'month' => 'YYYY-MM',
                    'hour' => 'YYYY-MM-DD HH24',
                    default => 'YYYY-MM-DD',
                },
            );
        }

        if ($platform instanceof SQLitePlatform) {
            return \sprintf("strftime('%s', %s)", $format, $column);
        }

        if ($platform instanceof AbstractMySQLPlatform) {
            return \sprintf("DATE_FORMAT(%s, '%s')", $column, $format);
        }

        throw new \RuntimeException('Unsupported database platform for workflow statistics bucketing.');
    }

    private function durationExpression(string $startedAtColumn, string $finishedAtColumn): string
    {
        $platform = $this->getEntityManager()->getConnection()->getDatabasePlatform();

        if ($platform instanceof PostgreSQLPlatform) {
            return \sprintf('GREATEST(FLOOR(EXTRACT(EPOCH FROM (%s - %s)) * 1000), 0)', $finishedAtColumn, $startedAtColumn);
        }

        if ($platform instanceof SQLitePlatform) {
            return \sprintf('MAX(CAST((julianday(%s) - julianday(%s)) * 86400000 AS INTEGER), 0)', $finishedAtColumn, $startedAtColumn);
        }

        if ($platform instanceof AbstractMySQLPlatform) {
            return \sprintf('GREATEST(TIMESTAMPDIFF(MICROSECOND, %s, %s) DIV 1000, 0)', $startedAtColumn, $finishedAtColumn);
        }

        throw new \RuntimeException('Unsupported database platform for workflow statistics durations.');
    }

    /**
     * The runs another product's object caused (an API call, a scheduled job), most recent first. The cause
     * only exists in the JSON metadata: the query narrows the candidates, whatever the JSON formatting of
     * the database, and the exact match is checked on the decoded metadata.
     *
     * @return list<WorkflowRun>
     */
    public function findCausedBy(string $cause, int $limit): array
    {
        return $this->findCausedByEach([$cause], $limit)[$cause] ?? [];
    }

    /**
     * The same for several objects at once: a limited search per cause, in one query.
     *
     * @param list<string> $causes
     *
     * @return array<string, list<WorkflowRun>> by cause, those that caused no run left out
     */
    public function findCausedByEach(array $causes, int $limit): array
    {
        $limit = max($limit, 1);
        $candidates = [];

        // SQLite takes 500 selects in a union at most.
        foreach (array_chunk(array_values(array_unique($causes)), 100) as $chunk) {
            $selects = [];
            $parameters = [];

            foreach ($chunk as $index => $cause) {
                $selects[] = \sprintf(
                    "SELECT * FROM (
                        SELECT run_id, created_at, id FROM {$this->tables->name('workflow_run')}
                        WHERE %s LIKE :marker%d ESCAPE '!'
                        ORDER BY created_at DESC, id DESC
                        LIMIT %d
                    ) cause_%d",
                    $this->jsonTextExpression('metadata'),
                    $index,
                    $limit + self::SPARE_RELAUNCH_CANDIDATES,
                    $index,
                );
                $parameters['marker'.$index] = '%"'.strtr($cause, ['!' => '!!', '%' => '!%', '_' => '!_']).'"%';
            }

            foreach ($this->getEntityManager()->getConnection()->fetchFirstColumn(
                \sprintf('SELECT run_id FROM (%s) candidates ORDER BY created_at DESC, id DESC', implode(' UNION ALL ', $selects)),
                $parameters,
            ) as $runId) {
                $candidates[] = \is_scalar($runId) ? (string) $runId : '';
            }
        }

        $candidates = array_values(array_unique($candidates));
        $runs = $this->findByRunIdsIndexed($candidates);
        $caused = array_fill_keys($causes, []);

        foreach ($candidates as $runId) {
            $run = $runs[$runId] ?? null;
            $cause = $run?->cause();

            if (null !== $run && null !== $cause && isset($caused[$cause]) && \count($caused[$cause]) < $limit) {
                $caused[$cause][] = $run;
            }
        }

        return array_filter($caused);
    }

    /**
     * The runs started by relaunching the given run, oldest first. The reference only exists
     * in the JSON metadata: the query narrows the candidates, whatever the JSON formatting of
     * the database, and the exact match is checked on the decoded metadata.
     *
     * @return list<WorkflowRun>
     */
    public function findRelaunchesOf(WorkflowRun $workflowRun): array
    {
        $runIds = $this->getEntityManager()->getConnection()->fetchFirstColumn(
            \sprintf(
                'SELECT run_id FROM '.$this->tables->name('workflow_run').'
                 WHERE workflow_name = :workflowName
                   AND created_at >= :createdAt
                   AND %s LIKE :marker
                 ORDER BY created_at ASC, id ASC',
                $this->jsonTextExpression('metadata'),
            ),
            [
                'workflowName' => $workflowRun->workflowName(),
                'createdAt' => $workflowRun->createdAt(),
                'marker' => \sprintf('%%"original_run_id":%%"%s"%%', $workflowRun->runId()),
            ],
            [
                'createdAt' => UtcDateTimeImmutableType::NAME,
            ],
        );

        $runs = $this->findByRunIdsIndexed($runIds);
        $relaunches = [];

        foreach ($runIds as $runId) {
            $run = $runs[$runId] ?? null;

            if (null !== $run && ($run->relaunchMetadata()['original_run_id'] ?? null) === $workflowRun->runId()) {
                $relaunches[] = $run;
            }
        }

        return $relaunches;
    }

    private function jsonTextExpression(string $column): string
    {
        $platform = $this->getEntityManager()->getConnection()->getDatabasePlatform();

        if ($platform instanceof PostgreSQLPlatform) {
            return \sprintf('CAST(%s AS TEXT)', $column);
        }

        if ($platform instanceof SQLitePlatform) {
            return \sprintf('CAST(%s AS TEXT)', $column);
        }

        if ($platform instanceof AbstractMySQLPlatform) {
            return \sprintf('CAST(%s AS CHAR)', $column);
        }

        throw new \RuntimeException('Unsupported database platform for workflow statistics JSON casting.');
    }

    private function toDateTimeImmutable(mixed $value): ?\DateTimeImmutable
    {
        if (!$value instanceof \DateTimeInterface && (!\is_string($value) || '' === $value)) {
            return null;
        }

        return $value instanceof \DateTimeImmutable
            ? $value
            : new \DateTimeImmutable($value instanceof \DateTimeInterface ? $value->format(\DATE_ATOM) : $value);
    }

    /**
     * @param list<string> $statuses
     */
    public function countRunsBeforeDate(\DateTimeImmutable $before, array $statuses = [], ?string $workflowCode = null): int
    {
        $qb = $this->getEntityManager()->getConnection()->createQueryBuilder()
            ->select('COUNT(id)')
            ->from($this->tables->name('workflow_run'))
            ->where('created_at < :before')
            ->setParameter('before', $before, UtcDateTimeImmutableType::NAME);

        if ([] !== $statuses) {
            $qb->andWhere('status IN (:statuses)')
                ->setParameter('statuses', $statuses, ArrayParameterType::STRING);
        }

        if (null !== $workflowCode) {
            $qb->andWhere('workflow_name = :workflowCode')
                ->setParameter('workflowCode', $workflowCode);
        }

        return (int) $qb->fetchOne();
    }

    /**
     * @param list<string> $statuses
     */
    public function deleteRunsBeforeDate(\DateTimeImmutable $before, array $statuses = [], ?string $workflowCode = null): int
    {
        $qb = $this->getEntityManager()->getConnection()->createQueryBuilder()
            ->delete($this->tables->name('workflow_run'))
            ->where('created_at < :before')
            ->setParameter('before', $before, UtcDateTimeImmutableType::NAME);

        if ([] !== $statuses) {
            $qb->andWhere('status IN (:statuses)')
                ->setParameter('statuses', $statuses, ArrayParameterType::STRING);
        }

        if (null !== $workflowCode) {
            $qb->andWhere('workflow_name = :workflowCode')
                ->setParameter('workflowCode', $workflowCode);
        }

        return (int) $qb->executeStatement();
    }

    /**
     * @param list<string> $statuses
     */
    public function markRunsAsPayloadsPruned(\DateTimeImmutable $before, array $statuses, ?string $workflowCode = null): int
    {
        if ([] === $statuses) {
            return 0;
        }

        $qb = $this->getEntityManager()->getConnection()->createQueryBuilder()
            ->update($this->tables->name('workflow_run'))
            ->set('status', ':newStatus')
            ->where('created_at < :before')
            ->andWhere('status IN (:statuses)')
            ->setParameter('newStatus', WorkflowRunStatus::PayloadsPruned->value)
            ->setParameter('before', $before, UtcDateTimeImmutableType::NAME)
            ->setParameter('statuses', $statuses, ArrayParameterType::STRING);

        if (null !== $workflowCode) {
            $qb->andWhere('workflow_name = :workflowCode')
                ->setParameter('workflowCode', $workflowCode);
        }

        return (int) $qb->executeStatement();
    }

    public function countCreatedSince(\DateTimeImmutable $since): array
    {
        /** @var array{runs: int|string|null, failed: int|string|null} $row */
        $row = $this->createQueryBuilder('workflow_run')
            ->select('COUNT(workflow_run.id) AS runs')
            ->addSelect('SUM(CASE WHEN workflow_run.status IN (:failed) THEN 1 ELSE 0 END) AS failed')
            ->andWhere('workflow_run.createdAt >= :since')
            ->setParameter('since', $since, UtcDateTimeImmutableType::NAME)
            ->setParameter('failed', [WorkflowRunStatus::Failed, WorkflowRunStatus::PartiallyFailed])
            ->getQuery()
            ->getSingleResult();

        return ['runs' => (int) $row['runs'], 'failed' => (int) $row['failed']];
    }

    public function countActive(): int
    {
        return (int) $this->createQueryBuilder('workflow_run')
            ->select('COUNT(workflow_run.id)')
            ->andWhere('workflow_run.status IN (:statuses)')
            ->setParameter('statuses', [
                WorkflowRunStatus::Pending,
                WorkflowRunStatus::Relaunched,
                WorkflowRunStatus::Retrying,
                WorkflowRunStatus::Waiting,
                WorkflowRunStatus::Running,
            ])
            ->getQuery()
            ->getSingleScalarResult();
    }

    public function findLatestFailures(\DateTimeImmutable $since, int $limit): array
    {
        return $this->findFinishedSince($since, [WorkflowRunStatus::Failed, WorkflowRunStatus::PartiallyFailed], $limit);
    }

    public function findLatestOutcomes(\DateTimeImmutable $since, int $limit): array
    {
        return $this->findFinishedSince($since, [
            WorkflowRunStatus::Failed,
            WorkflowRunStatus::PartiallyFailed,
            WorkflowRunStatus::CompletedWithWarnings,
            WorkflowRunStatus::Cancelled,
        ], $limit);
    }

    /**
     * The relaunch reference only exists in the JSON metadata: the query narrows the candidates,
     * with a few spare ones, and the decoded metadata confirms them, as findRelaunchesOf() does.
     */
    public function findLatestRelaunches(\DateTimeImmutable $since, int $limit): array
    {
        $runIds = array_map(
            static fn (mixed $runId): string => \is_scalar($runId) ? (string) $runId : '',
            $this->getEntityManager()->getConnection()->fetchFirstColumn(
                \sprintf(
                    'SELECT run_id FROM '.$this->tables->name('workflow_run').'
                     WHERE created_at >= :since
                       AND %s LIKE :marker
                     ORDER BY created_at DESC, id DESC
                     LIMIT %d',
                    $this->jsonTextExpression('metadata'),
                    max($limit, 1) + self::SPARE_RELAUNCH_CANDIDATES,
                ),
                ['since' => $since, 'marker' => '%"relaunch":%"original_run_id":%'],
                ['since' => UtcDateTimeImmutableType::NAME],
            ),
        );

        $runs = $this->findByRunIdsIndexed($runIds);
        $relaunches = [];

        foreach ($runIds as $runId) {
            $run = $runs[$runId] ?? null;

            if (null !== $run && \is_string($run->relaunchMetadata()['original_run_id'] ?? null)) {
                $relaunches[] = $run;
            }
        }

        return \array_slice($relaunches, 0, max($limit, 1));
    }

    public function findMatchingIdOrReference(string $text, int $limit): array
    {
        $text = trim($text);

        if ('' === $text) {
            return [];
        }

        $queryBuilder = $this->createQueryBuilder('workflow_run')
            ->addSelect('CASE WHEN workflow_run.runId = :exact OR workflow_run.batchId = :exact THEN 0 ELSE 1 END AS HIDDEN exactness')
            ->setParameter('exact', $text)
            ->setParameter('referencePrefix', addcslashes($text, '!%_').'%');
        $conditions = ['workflow_run.batchId = :exact', "workflow_run.batchId LIKE :referencePrefix ESCAPE '!'"];

        // Run ids are lowercase hexadecimal: a prefix match on them uses the unique index.
        if (1 === preg_match('/^[0-9a-f]+$/i', $text)) {
            $conditions[] = 'workflow_run.runId LIKE :idPrefix';
            $queryBuilder->setParameter('idPrefix', strtolower($text).'%');
        }

        /** @var list<WorkflowRun> $runs */
        $runs = $queryBuilder
            ->andWhere($queryBuilder->expr()->orX(...$conditions))
            ->orderBy('exactness', \SortDirection::Ascending)
            ->addOrderBy('workflow_run.createdAt', \SortDirection::Descending)
            ->addOrderBy('workflow_run.id', \SortDirection::Descending)
            ->setMaxResults(max($limit, 1))
            ->getQuery()
            ->getResult();

        return $runs;
    }

    public function findCreatedSince(\DateTimeImmutable $since, int $limit): array
    {
        /** @var list<WorkflowRun> $runs */
        $runs = $this->createQueryBuilder('workflow_run')
            ->andWhere('workflow_run.createdAt >= :since')
            ->setParameter('since', $since, UtcDateTimeImmutableType::NAME)
            ->orderBy('workflow_run.createdAt', \SortDirection::Descending)
            ->addOrderBy('workflow_run.id', \SortDirection::Descending)
            ->setMaxResults(max($limit, 1))
            ->getQuery()
            ->getResult();

        return $runs;
    }

    public function findActivity(\DateTimeImmutable $since, ?\DateTimeImmutable $before, int $limit, bool $attention = false): array
    {
        $going = [];
        if (null === $before) {
            /** @var list<WorkflowRun> $going */
            $going = $this->createQueryBuilder('workflow_run')
                ->andWhere('workflow_run.status IN (:going)')
                ->setParameter('going', $attention ? [WorkflowRunStatus::Retrying] : [
                    WorkflowRunStatus::Pending,
                    WorkflowRunStatus::Relaunched,
                    WorkflowRunStatus::Retrying,
                    WorkflowRunStatus::Waiting,
                    WorkflowRunStatus::Running,
                ])
                ->orderBy('workflow_run.createdAt', \SortDirection::Descending)
                ->addOrderBy('workflow_run.id', \SortDirection::Descending)
                ->setMaxResults(max($limit, 1))
                ->getQuery()
                ->getResult();
        }

        $ended = $this->createQueryBuilder('workflow_run')
            ->andWhere('workflow_run.status IN (:ended)')
            ->andWhere('workflow_run.finishedAt >= :since')
            ->setParameter('ended', $attention ? [WorkflowRunStatus::Failed, WorkflowRunStatus::PartiallyFailed] : [
                WorkflowRunStatus::Completed,
                WorkflowRunStatus::CompletedWithWarnings,
                WorkflowRunStatus::Failed,
                WorkflowRunStatus::PartiallyFailed,
                WorkflowRunStatus::Cancelled,
                WorkflowRunStatus::PayloadsPruned,
            ])
            ->setParameter('since', $since, UtcDateTimeImmutableType::NAME)
            ->orderBy('workflow_run.finishedAt', \SortDirection::Descending)
            ->addOrderBy('workflow_run.id', \SortDirection::Descending)
            ->setMaxResults(max($limit, 1));
        if (null !== $before) {
            $ended->andWhere('workflow_run.finishedAt < :before')->setParameter('before', $before, UtcDateTimeImmutableType::NAME);
        }

        /** @var list<WorkflowRun> $runs */
        $runs = $ended->getQuery()->getResult();

        return [...$going, ...$runs];
    }

    /**
     * @param list<WorkflowRunStatus> $statuses
     *
     * @return list<WorkflowRun>
     */
    private function findFinishedSince(\DateTimeImmutable $since, array $statuses, int $limit): array
    {
        /** @var list<WorkflowRun> $runs */
        $runs = $this->createQueryBuilder('workflow_run')
            ->andWhere('workflow_run.status IN (:statuses)')
            ->andWhere('workflow_run.finishedAt >= :since')
            ->setParameter('statuses', $statuses)
            ->setParameter('since', $since, UtcDateTimeImmutableType::NAME)
            ->orderBy('workflow_run.finishedAt', \SortDirection::Descending)
            ->addOrderBy('workflow_run.id', \SortDirection::Descending)
            ->setMaxResults(max($limit, 1))
            ->getQuery()
            ->getResult();

        return $runs;
    }
}
