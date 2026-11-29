<?php

declare(strict_types=1);

namespace Fluxx\Switchyard\Inbound;

use Fluxx\Workflow\Context\WorkflowContext;
use Switchyard\Contracts\Inbound\FeedItem;
use Switchyard\Contracts\Inbound\ReceptionFeedInterface;
use Switchyard\Contracts\Reference\ObjectReference;

/**
 * Reads what an inbound product (Tollbooth) received, in batches, from a workflow: a source marked for pull
 * keeps its receptions until a run takes them. Inject it in the workflow, build the reading step with read(),
 * open each reception's content with open(), and reject() the ones the workflow cannot use. The run's end
 * settles the rest: handled when it completed, failed when it failed, given back when it was cancelled.
 *
 * One reading step per workflow: a retried step first gives back what the run held, then claims again.
 *
 * @experimental
 */
final class InboundReceptions
{
    /** @var array<string, ReceptionFeedInterface>|null */
    private ?array $bySource = null;

    /**
     * @param iterable<ReceptionFeedInterface> $feeds
     */
    public function __construct(
        private readonly iterable $feeds = [],
    ) {
    }

    /**
     * The step that takes up to $limit receptions waiting on $source, oldest first, for the run, and holds
     * them for $lease ("1 hour", "30 minutes"): one record per reception.
     */
    public function read(string $source, int $limit = 100, string $lease = '1 hour'): InboundReceptionsStep
    {
        return new InboundReceptionsStep($this, $source, $limit, $lease);
    }

    /**
     * The content of the reception a record stands for, as a stream the caller closes.
     *
     * @param array<string, mixed> $record a record of the reading step
     *
     * @return resource
     */
    public function open(WorkflowContext $context, array $record)
    {
        return $this->feed(self::text($record, 'source'))->open(self::consumer($context->runId()), self::text($record, 'reception'));
    }

    /**
     * The workflow cannot use this reception (unreadable, refused): it is failed now, with $reason, and can be
     * replayed from the inbound product. The rest of the batch goes on.
     *
     * @param array<string, mixed> $record a record of the reading step
     */
    public function reject(WorkflowContext $context, array $record, string $reason): void
    {
        $this->feed(self::text($record, 'source'))->fail(self::consumer($context->runId()), self::text($record, 'reception'), $reason);
    }

    /**
     * Holds what the run took for $lease more, for a run that takes longer than planned. Returns how many
     * receptions it holds.
     */
    public function renew(WorkflowContext $context, string $lease = '1 hour'): int
    {
        $held = 0;
        foreach ($this->all() as $feed) {
            $held += $feed->renew(self::consumer($context->runId()), self::until($lease));
        }

        return $held;
    }

    /**
     * @internal the reading step
     *
     * @return list<FeedItem>
     */
    public function claim(string $source, string $runId, int $limit, string $lease): array
    {
        $feed = $this->feed($source);
        // A retried step: what the earlier attempt took goes back first, so nothing is settled unread.
        $feed->release(self::consumer($runId));

        return $feed->claim($source, self::consumer($runId), $limit, self::until($lease));
    }

    /**
     * @internal the end of a run
     */
    public function finish(string $runId, bool $succeeded, ?string $reason = null): void
    {
        foreach ($this->all() as $feed) {
            $feed->finish(self::consumer($runId), $succeeded, $reason);
        }
    }

    /**
     * @internal the end of a cancelled run
     */
    public function release(string $runId): void
    {
        foreach ($this->all() as $feed) {
            $feed->release(self::consumer($runId));
        }
    }

    /**
     * The consumer a run is to the inbound product: the run itself.
     */
    public static function consumer(string $runId): ObjectReference
    {
        return new ObjectReference('fluxx', 'run', $runId);
    }

    private function feed(string $source): ReceptionFeedInterface
    {
        if (null === $this->bySource) {
            $this->bySource = [];
            foreach ($this->feeds as $feed) {
                foreach ($feed->sources() as $offered) {
                    $this->bySource[$offered->name] ??= $feed;
                }
            }
        }

        if (isset($this->bySource[$source])) {
            return $this->bySource[$source];
        }
        if ([] === $this->bySource) {
            throw new \InvalidArgumentException(\sprintf('No installed product offers receptions to read in batches, so "%s" cannot be read: install Tollbooth and mark the source "pull: true".', $source));
        }

        throw new \InvalidArgumentException(\sprintf('No installed product offers the source "%s" to read in batches (known: %s). Is it marked "pull: true"?', $source, implode(', ', array_keys($this->bySource))));
    }

    /**
     * @return list<ReceptionFeedInterface>
     */
    private function all(): array
    {
        $feeds = [];
        foreach ($this->feeds as $feed) {
            $feeds[] = $feed;
        }

        return $feeds;
    }

    private static function until(string $lease): \DateTimeImmutable
    {
        $now = new \DateTimeImmutable();
        try {
            $until = $now->modify('+'.$lease);
        } catch (\DateMalformedStringException) {
            $until = $now;
        }
        if ($until <= $now) {
            throw new \InvalidArgumentException(\sprintf('"%s" is not a lease: write a duration such as "1 hour" or "30 minutes".', $lease));
        }

        return $until;
    }

    /**
     * @param array<string, mixed> $record
     */
    private static function text(array $record, string $key): string
    {
        $value = $record[$key] ?? null;
        if (!\is_string($value) || '' === $value) {
            throw new \InvalidArgumentException(\sprintf('This record has no "%s": pass a record of the reading step (InboundReceptions::read()).', $key));
        }

        return $value;
    }
}
