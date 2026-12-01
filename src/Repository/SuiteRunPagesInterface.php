<?php

declare(strict_types=1);

namespace Fluxx\Repository;

use Fluxx\Entity\WorkflowRun;

/**
 * The runs behind Fluxx's lines of the suite's activity page, page by page: every run that ended, and the runs
 * still going on the first page. One query per call, with a LIMIT.
 */
interface SuiteRunPagesInterface
{
    /**
     * Runs that ended since $since and before $before, latest ended first, at most $limit; without $before, the runs
     * going on before them (pending, relaunched, retrying, waiting or running), latest created first, at most $limit.
     * With $attention, only the runs that failed or partially failed, and the runs retrying.
     *
     * @return list<WorkflowRun>
     */
    public function findActivity(\DateTimeImmutable $since, ?\DateTimeImmutable $before, int $limit, bool $attention = false): array;
}
