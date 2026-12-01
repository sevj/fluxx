<?php

declare(strict_types=1);

namespace Fluxx\Repository;

use Fluxx\Entity\WorkflowRun;

/**
 * The runs behind the activity of the links that start a workflow: what started each run is its cause.
 */
interface RunStartsInterface
{
    /**
     * Runs created since $since, latest first, at most $limit.
     *
     * @return list<WorkflowRun>
     */
    public function findCreatedSince(\DateTimeImmutable $since, int $limit): array;
}
