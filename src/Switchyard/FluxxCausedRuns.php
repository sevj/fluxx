<?php

declare(strict_types=1);

namespace Fluxx\Switchyard;

use Fluxx\Entity\WorkflowRun;
use Fluxx\Repository\WorkflowRunRepository;
use Switchyard\Contracts\Correlation\CausedObjectsProviderInterface;
use Switchyard\Contracts\Reference\ObjectReference;
use Switchyard\Kit\Correlation\CausedObjectsBatchInterface;

/**
 * The runs another product's object started (an API call, a scheduled job), for that object's page.
 */
final readonly class FluxxCausedRuns implements CausedObjectsProviderInterface, CausedObjectsBatchInterface
{
    public function __construct(private WorkflowRunRepository $runs)
    {
    }

    public function causedBy(ObjectReference $cause, int $limit = 20): array
    {
        return $this->causedByEach([$cause], $limit)[(string) $cause] ?? [];
    }

    public function causedByEach(array $causes, int $limit = 20): array
    {
        return array_map(
            static fn (array $runs): array => array_map(static fn (WorkflowRun $run): ObjectReference => new ObjectReference('fluxx', 'run', $run->runId()), $runs),
            $this->runs->findCausedByEach(array_map(strval(...), $causes), $limit),
        );
    }
}
