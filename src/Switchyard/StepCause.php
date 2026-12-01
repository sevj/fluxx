<?php

declare(strict_types=1);

namespace Fluxx\Switchyard;

use Fluxx\Workflow\Runtime\StepInProgress;
use Switchyard\Contracts\Correlation\CurrentCauseProviderInterface;
use Switchyard\Contracts\Correlation\CurrentWorkProviderInterface;
use Switchyard\Contracts\Reference\ObjectReference;

/**
 * While a step runs, tells the Switchyard products that it is the cause of what they record:
 * "fluxx:step:{runId}/{stepCode}", part of its run. Signalbox links each outbound call to the step that made it and
 * groups the calls by run.
 */
final readonly class StepCause implements CurrentCauseProviderInterface, CurrentWorkProviderInterface
{
    public function __construct(private StepInProgress $step)
    {
    }

    public function currentCause(): ?ObjectReference
    {
        $current = $this->step->current();

        return null === $current ? null : new ObjectReference('fluxx', 'step', $current['run'].'/'.$current['step']);
    }

    /**
     * The run of the current step: the unit of work a product groups what the step caused by ("fluxx:run:{runId}").
     */
    public function currentWork(): ?ObjectReference
    {
        $current = $this->step->current();

        return null === $current ? null : new ObjectReference('fluxx', 'run', $current['run']);
    }
}
