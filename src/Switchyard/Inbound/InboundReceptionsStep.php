<?php

declare(strict_types=1);

namespace Fluxx\Switchyard\Inbound;

use Fluxx\Switchyard\Link\LinkedStepInterface;
use Fluxx\Workflow\Context\WorkflowContext;
use Fluxx\Workflow\Result\WorkflowStepResult;
use Fluxx\Workflow\Step\ExecutableWorkflowStepInterface;
use Fluxx\Workflow\Step\WorkflowStepInput;
use Switchyard\Contracts\Inbound\FeedItem;
use Switchyard\Contracts\Link\LinkEnd;
use Switchyard\Contracts\Link\LinkKind;

/**
 * Takes the receptions waiting on a source marked for pull, for the run: one record per reception, without
 * its content (InboundReceptions::open() streams it). Built by InboundReceptions::read().
 *
 * @experimental
 */
final readonly class InboundReceptionsStep implements ExecutableWorkflowStepInterface, LinkedStepInterface
{
    public function linkTargets(): iterable
    {
        yield [LinkEnd::fromString('tollbooth:source:'.$this->source), LinkKind::Reads];
    }

    public function __construct(
        private InboundReceptions $receptions,
        private string $source,
        private int $limit = 100,
        private string $lease = '1 hour',
    ) {
        if ('' === trim($source)) {
            throw new \InvalidArgumentException('A reading step needs the name of the source to read.');
        }
        if ($limit < 1) {
            throw new \InvalidArgumentException(\sprintf('A reading step takes at least one reception, %d given.', $limit));
        }
    }

    public static function staticCode(): string
    {
        return 'inbound_receptions';
    }

    public function code(): string
    {
        return 'inbound_receptions.'.$this->source;
    }

    public function name(): string
    {
        return \sprintf('Receptions of %s', $this->source);
    }

    public function source(): string
    {
        return $this->source;
    }

    public function execute(WorkflowContext $context, WorkflowStepInput $input): WorkflowStepResult
    {
        $records = array_map(self::record(...), $this->receptions->claim($this->source, $context->runId(), $this->limit, $this->lease));

        return new WorkflowStepResult(
            records: $records,
            metadata: ['source' => $this->source, 'receptions' => \count($records)],
            processedCount: \count($records),
            successCount: \count($records),
        );
    }

    /**
     * @return array{reception: string, source: string, received_at: string, reference: string, external_id: ?string, content_type: ?string, size: ?int, metadata: array<string, string>}
     */
    private static function record(FeedItem $item): array
    {
        return [
            'reception' => $item->id,
            'source' => $item->source,
            'received_at' => $item->receivedAt->format(\DATE_ATOM),
            'reference' => (string) $item->reference,
            'external_id' => $item->externalId,
            'content_type' => $item->contentType,
            'size' => $item->size,
            'metadata' => $item->metadata,
        ];
    }
}
