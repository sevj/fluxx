<?php

declare(strict_types=1);

namespace Fluxx\Tests\Switchyard\Inbound;

use Switchyard\Contracts\Inbound\FeedItem;
use Switchyard\Contracts\Inbound\FeedSource;
use Switchyard\Contracts\Inbound\ReceptionFeedInterface;
use Switchyard\Contracts\Reference\ObjectReference;

/**
 * An inbound product in memory: receptions waiting per source, who holds what, and what was settled.
 */
final class FakeReceptionFeed implements ReceptionFeedInterface
{
    /** @var array<string, string> reception id => holder ("" while waiting) */
    public array $held = [];

    /** @var array<string, string> reception id => "handled" or "failed: reason" */
    public array $settled = [];

    /** @var array<string, string> reception id => content */
    private array $contents = [];

    /** @var array<string, string> reception id => source */
    private array $sourceOf = [];

    /** @var list<string> */
    public array $calls = [];

    /**
     * @param list<string> $sources
     */
    public function __construct(private readonly array $sources = ['price_lists'])
    {
    }

    public function receive(string $source, string $id, string $content): void
    {
        $this->held[$id] = '';
        $this->sourceOf[$id] = $source;
        $this->contents[$id] = $content;
    }

    public function sources(): array
    {
        return array_map(static fn (string $name): FeedSource => new FeedSource($name, 'supplier', 'mailbox', ucfirst($name)), $this->sources);
    }

    public function claim(string $source, ObjectReference $consumer, int $limit, \DateTimeImmutable $leaseUntil): array
    {
        $this->calls[] = 'claim '.$source.' '.$consumer;
        if (!\in_array($source, $this->sources, true)) {
            throw new \InvalidArgumentException('unknown source '.$source);
        }
        $items = [];
        foreach ($this->held as $id => $holder) {
            if ('' !== $holder || $this->sourceOf[$id] !== $source || isset($this->settled[$id]) || \count($items) >= $limit) {
                continue;
            }
            $this->held[$id] = (string) $consumer;
            $items[] = new FeedItem($id, $source, new \DateTimeImmutable('2026-11-29 10:00'), new ObjectReference('tollbooth', 'reception', $id), metadata: ['name' => $id.'.csv']);
        }

        return $items;
    }

    public function renew(ObjectReference $consumer, \DateTimeImmutable $leaseUntil): int
    {
        return \count($this->heldBy($consumer));
    }

    public function open(ObjectReference $consumer, string $receptionId)
    {
        if (($this->held[$receptionId] ?? null) !== (string) $consumer) {
            throw new \InvalidArgumentException('not held');
        }
        $stream = fopen('php://memory', 'r+');
        \assert(false !== $stream);
        fwrite($stream, $this->contents[$receptionId]);
        rewind($stream);

        return $stream;
    }

    public function fail(ObjectReference $consumer, string $receptionId, string $reason): void
    {
        if (($this->held[$receptionId] ?? null) === (string) $consumer) {
            $this->settled[$receptionId] = 'failed: '.$reason;
            $this->held[$receptionId] = '';
        }
    }

    public function finish(ObjectReference $consumer, bool $succeeded, ?string $reason = null): void
    {
        $this->calls[] = 'finish '.$consumer;
        foreach ($this->heldBy($consumer) as $id) {
            $this->settled[$id] = $succeeded ? 'handled' : 'failed: '.$reason;
            $this->held[$id] = '';
        }
    }

    public function release(ObjectReference $consumer): void
    {
        $this->calls[] = 'release '.$consumer;
        foreach ($this->heldBy($consumer) as $id) {
            $this->held[$id] = '';
        }
    }

    /**
     * @return list<string>
     */
    private function heldBy(ObjectReference $consumer): array
    {
        return array_keys(array_filter($this->held, static fn (string $holder): bool => $holder === (string) $consumer));
    }
}
