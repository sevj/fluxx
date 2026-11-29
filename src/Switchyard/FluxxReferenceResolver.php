<?php

declare(strict_types=1);

namespace Fluxx\Switchyard;

use Fluxx\Repository\WorkflowRunLookupInterface;
use Fluxx\Workflow\SynchronizationRegistry;
use Switchyard\Contracts\Reference\ObjectReference;
use Switchyard\Contracts\Reference\ObjectReferenceResolverInterface;
use Switchyard\Contracts\Reference\ResolvedReference;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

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
}
