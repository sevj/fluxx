<?php

declare(strict_types=1);

namespace Fluxx\Switchyard;

use Fluxx\Entity\WorkflowRun;
use Fluxx\Repository\WorkflowRunLookupInterface;
use Fluxx\Workflow\SynchronizationRegistry;
use Switchyard\Contracts\Reference\ObjectReference;
use Switchyard\Contracts\Reference\ObjectReferenceResolverInterface;
use Switchyard\Contracts\Reference\ReferenceState;
use Switchyard\Contracts\Reference\ResolvedReference;
use Switchyard\Contracts\Reference\Tone;
use Switchyard\Kit\Navigation\Tone as KitTone;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Turns "fluxx:run:{runId}", "fluxx:step:{runId}/{stepCode}" and "fluxx:workflow:{code}" into links, for
 * the other Switchyard products.
 */
final readonly class FluxxReferenceResolver implements ObjectReferenceResolverInterface
{
    public function __construct(
        private WorkflowRunLookupInterface $runs,
        private SynchronizationRegistry $workflows,
        private UrlGeneratorInterface $urls,
        private ?TranslatorInterface $translator = null,
    ) {
    }

    public function resolve(ObjectReference $reference): ?ResolvedReference
    {
        if ('fluxx' !== $reference->product) {
            return null;
        }

        if ('run' === $reference->type) {
            $run = $this->runs->findOneByRunId($reference->id);

            return null === $run ? null : new ResolvedReference(
                $reference,
                $this->urls->generate('fluxx_workflow_run_show', ['workflowCode' => $run->workflowName(), 'runId' => $run->runId()]),
                \sprintf('fluxx run %s · %s', substr($run->runId(), 0, 8), $run->workflowName()),
                $this->state($run),
            );
        }

        if ('step' === $reference->type && str_contains($reference->id, '/')) {
            [$runId, $stepCode] = explode('/', $reference->id, 2);
            $run = $this->runs->findOneByRunId($runId);

            return null === $run ? null : new ResolvedReference(
                $reference,
                $this->urls->generate('fluxx_workflow_step_run_show', ['workflowCode' => $run->workflowName(), 'runId' => $run->runId(), 'stepCode' => $stepCode]),
                \sprintf('%s › %s', $run->workflowName(), $stepCode),
            );
        }

        if ('workflow' === $reference->type && $this->workflows->has($reference->id)) {
            return new ResolvedReference(
                $reference,
                $this->urls->generate('fluxx_workflow_show', ['code' => $reference->id]),
                'fluxx workflow '.$reference->id,
            );
        }

        return null;
    }

    /**
     * The run's status next to its link in another product: "running" on a Signalbox row while the run goes on.
     */
    private function state(WorkflowRun $run): ReferenceState
    {
        $tone = match (RunStatusTone::of($run->status())) {
            KitTone::Ok => Tone::Ok,
            KitTone::Running, KitTone::Waiting => Tone::Running,
            KitTone::Warning => Tone::Warning,
            KitTone::Bad => Tone::Bad,
            default => Tone::Neutral,
        };

        return new ReferenceState($this->translator?->trans('workflow_status.'.$run->status()->value, [], 'fluxx') ?? $run->status()->value, $tone);
    }
}
