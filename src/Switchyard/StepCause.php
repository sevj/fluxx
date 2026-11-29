<?php

declare(strict_types=1);

namespace Fluxx\Switchyard;

use Fluxx\Workflow\Runtime\StepInProgress;
use Switchyard\Contracts\Correlation\CurrentCauseProviderInterface;
use Switchyard\Contracts\Reference\ObjectReference;

/**
 * While a step runs, tells the Switchyard products that it is the cause of what they record:
 * "fluxx:step:{runId}/{stepCode}". Signalbox links each outbound call to the step that made it.
 */
final readonly class StepCause implements CurrentCauseProviderInterface
{
    public function __construct(private StepInProgress $step)
    {
    }

    public function currentCause(): ?ObjectReference
    {
        $current = $this->step->current();

        return null === $current ? null : new ObjectReference('fluxx', 'step', $current['run'].'/'.$current['step']);
    }
}
