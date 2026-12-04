<?php

declare(strict_types=1);

namespace Fluxx\Switchyard\Link;

use Fluxx\Switchyard\ReferencedRuns;
use Fluxx\Workflow\Step\LinkedStepInterface;
use Fluxx\Workflow\SynchronizationRegistry;
use Fluxx\Workflow\WorkflowStepDefinition;
use Psr\Log\LoggerInterface;
use Switchyard\Contracts\Link\Link;
use Switchyard\Contracts\Link\LinkEnd;
use Switchyard\Contracts\Link\LinkProviderInterface;
use Switchyard\Contracts\Reference\ObjectReference;
use Switchyard\Kit\Link\LinkCauseResolverInterface;
use Switchyard\Kit\Link\LinkOriginProviderInterface;
use Switchyard\Kit\Reference\ReferencePreloaderInterface;

/**
 * Fluxx's links (links.md, section 3), from the steps of each workflow: a step that reads a Tollbooth source,
 * calls a partner or drops a file (LinkedStepInterface) declares the link from "fluxx:workflow:<code>". A
 * #[Link] on a step class starts from every workflow that uses it, and a run recorded as a cause by another
 * product ("fluxx:step:<run>/<step>", "fluxx:run:<run>") counts for its workflow.
 *
 * @internal
 */
final readonly class FluxxLinks implements LinkProviderInterface, LinkOriginProviderInterface, LinkCauseResolverInterface, ReferencePreloaderInterface
{
    public const string PRODUCT = 'fluxx';

    public function __construct(
        private SynchronizationRegistry $workflows,
        private ?ReferencedRuns $runs = null,
        private ?LoggerInterface $logger = null,
    ) {
    }

    public function links(): iterable
    {
        foreach ($this->steps() as [$workflow, $step]) {
            $handler = $step->handler();
            if ($handler instanceof LinkedStepInterface) {
                foreach ($handler->linkTargets() as [$to, $kind]) {
                    yield new Link(self::workflow($workflow), $to, $kind, self::PRODUCT, $step->code());
                }
            }
        }
    }

    public function origins(string $class): iterable
    {
        $seen = [];
        foreach ($this->steps() as [$workflow, $step]) {
            if ($step->handler()::class === $class && !isset($seen[$workflow])) {
                $seen[$workflow] = true;
                yield self::workflow($workflow);
            }
        }
    }

    public function preload(array $references): void
    {
        $this->runs?->preload($references);
    }

    public function origin(ObjectReference $cause): ?LinkEnd
    {
        if (self::PRODUCT !== $cause->product || null === $this->runs) {
            return null;
        }

        try {
            $run = $this->runs->of($cause);
        } catch (\Throwable $exception) {
            $this->logger?->warning('Fluxx could not read the run {run}: {message}', ['run' => $cause->id, 'message' => $exception->getMessage()]);

            return null;
        }

        return null === $run ? null : self::workflow($run->workflowName());
    }

    public static function workflow(string $code): LinkEnd
    {
        return LinkEnd::fromString('fluxx:workflow:'.$code);
    }

    /**
     * Every step of every workflow, the steps inside loops included.
     *
     * @return iterable<array{string, WorkflowStepDefinition}>
     */
    private function steps(): iterable
    {
        foreach ($this->workflows->all() as $workflow) {
            try {
                $definition = $workflow->definition();
            } catch (\Throwable $exception) {
                $this->logger?->warning('Fluxx could not read the definition of {workflow}: {message}', ['workflow' => $workflow::class, 'message' => $exception->getMessage()]);
                continue;
            }
            $pending = $definition->steps();
            while ([] !== $pending) {
                $step = array_shift($pending);
                yield [$definition->code(), $step];
                foreach ($step->loopConfiguration()?->steps() ?? [] as $inner) {
                    $pending[] = $inner;
                }
            }
        }
    }
}
