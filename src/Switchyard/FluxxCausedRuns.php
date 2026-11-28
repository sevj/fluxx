<?php

declare(strict_types=1);

namespace Fluxx\Switchyard;

use Fluxx\Repository\WorkflowRunRepository;
use Switchyard\Contracts\Correlation\CausedObjectsProviderInterface;
use Switchyard\Contracts\Reference\ObjectReference;

/**
 * The runs another product's object started (an API call, a scheduled job), for that object's page.
 */
final readonly class FluxxCausedRuns implements CausedObjectsProviderInterface
{
    public function __construct(private WorkflowRunRepository $runs)
    {
    }

    public function causedBy(ObjectReference $cause, int $limit = 20): array
    {
        $references = [];

        foreach ($this->runs->findCausedBy((string) $cause, $limit) as $run) {
            $references[] = new ObjectReference('fluxx', 'run', $run->runId());
        }

        return $references;
    }
}
