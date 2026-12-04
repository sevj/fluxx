<?php

declare(strict_types=1);

namespace Fluxx\Switchyard;

use Fluxx\Entity\WorkflowRun;
use Fluxx\Repository\WorkflowRunBatchLookupInterface;
use Fluxx\Repository\WorkflowRunLookupInterface;
use Switchyard\Contracts\Reference\ObjectReference;
use Symfony\Contracts\Service\ResetInterface;

/**
 * The runs other products name ("fluxx:run:<run>", "fluxx:step:<run>/<step>"). A page that shows many of them has
 * them read together first; only those are kept, until the end of the request.
 *
 * @internal
 */
final class ReferencedRuns implements ResetInterface
{
    private const int CHUNK = 500;

    /** @var array<string, WorkflowRun|false> false for a run that is gone */
    private array $runs = [];

    public function __construct(private readonly WorkflowRunLookupInterface $lookup)
    {
    }

    /**
     * @param list<ObjectReference> $references of any product, the others are left to theirs
     */
    public function preload(array $references): void
    {
        if (!$this->lookup instanceof WorkflowRunBatchLookupInterface) {
            return;
        }
        $runIds = [];
        foreach ($references as $reference) {
            $runId = self::runId($reference);
            if (null !== $runId && !isset($this->runs[$runId])) {
                $runIds[$runId] = $runId;
            }
        }
        foreach (array_chunk(array_values($runIds), self::CHUNK) as $chunk) {
            $this->runs += $this->lookup->findByRunIdsIndexed($chunk) + array_fill_keys($chunk, false);
        }
    }

    public function of(ObjectReference $reference): ?WorkflowRun
    {
        $runId = self::runId($reference);
        if (null === $runId) {
            return null;
        }

        return ($this->runs[$runId] ?? $this->lookup->findOneByRunId($runId)) ?: null;
    }

    public function reset(): void
    {
        $this->runs = [];
    }

    private static function runId(ObjectReference $reference): ?string
    {
        if ('fluxx' !== $reference->product) {
            return null;
        }
        $runId = match ($reference->type) {
            'run' => $reference->id,
            'step' => explode('/', $reference->id, 2)[0],
            default => '',
        };

        return '' === $runId ? null : $runId;
    }
}
