<?php

declare(strict_types=1);

namespace Fluxx\Switchyard;

use Fluxx\Repository\WorkflowRunLookupInterface;
use Fluxx\Workflow\Runtime\StepInProgress;
use Switchyard\Contracts\Correlation\CurrentCauseProviderInterface;
use Switchyard\Contracts\Correlation\CurrentWorkProviderInterface;
use Switchyard\Contracts\Link\CurrentOriginProviderInterface;
use Switchyard\Contracts\Link\LinkEnd;
use Switchyard\Contracts\Reference\ObjectReference;
use Symfony\Contracts\Service\ResetInterface;

/**
 * StepCause, with the workflow the current step belongs to ("fluxx:workflow:{code}"), registered instead of it when
 * switchyard-contracts has CurrentOriginProviderInterface: Signalbox then counts a step's calls on the workflow's
 * link, one row per workflow rather than one per run.
 *
 * @internal
 */
final class StepOriginCause implements CurrentCauseProviderInterface, CurrentWorkProviderInterface, CurrentOriginProviderInterface, ResetInterface
{
    private StepCause $cause;

    /** The workflow of the last run asked about: a step's sends ask again and again. */
    private ?string $run = null;

    private ?string $workflow = null;

    public function __construct(private readonly StepInProgress $step, private readonly WorkflowRunLookupInterface $runs)
    {
        $this->cause = new StepCause($step);
    }

    public function currentCause(): ?ObjectReference
    {
        return $this->cause->currentCause();
    }

    public function currentWork(): ?ObjectReference
    {
        return $this->cause->currentWork();
    }

    public function currentOrigin(): ?LinkEnd
    {
        $current = $this->step->current();
        if (null === $current) {
            return null;
        }
        if ($current['run'] !== $this->run) {
            $this->run = $current['run'];
            $this->workflow = $this->runs->findOneByRunId($current['run'])?->workflowName();
        }

        return null === $this->workflow ? null : LinkEnd::fromString('fluxx:workflow:'.$this->workflow);
    }

    public function reset(): void
    {
        $this->run = null;
        $this->workflow = null;
    }
}
