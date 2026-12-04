<?php

declare(strict_types=1);

namespace Fluxx\Repository;

use Fluxx\Entity\WorkflowRun;

/**
 * Several runs in one read. Apart from WorkflowRunLookupInterface so a host's own lookup keeps working without it.
 *
 * @internal
 */
interface WorkflowRunBatchLookupInterface
{
    /**
     * @param list<string> $runIds
     *
     * @return array<string, WorkflowRun> by run id, the unknown ones left out
     */
    public function findByRunIdsIndexed(array $runIds): array;
}
