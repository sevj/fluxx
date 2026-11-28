<?php

declare(strict_types=1);

namespace Fluxx\Workflow\Loop;

/**
 * Returned by the driver of a loop: whether another iteration follows, and from which cursor.
 */
final readonly class LoopControl
{
    /**
     * @param array<string, mixed>|null $cursor
     */
    private function __construct(
        private ?array $cursor,
        private ?int $total,
        private ?int $idleSeconds = null,
    ) {
    }

    /**
     * Nothing to read right now, but batches in flight may add work: the driver is asked again for the same
     * batch in $seconds, with the same cursor. The loop ends once the driver still finds nothing while no other
     * batch is in flight, twice in a row.
     */
    public static function idle(int $seconds): self
    {
        if ($seconds < 1) {
            throw new \InvalidArgumentException('A loop idle delay must be positive.');
        }

        return new self(null, null, $seconds);
    }

    public function isIdle(): bool
    {
        return null !== $this->idleSeconds;
    }

    public function idleSeconds(): ?int
    {
        return $this->idleSeconds;
    }

    /**
     * Another iteration follows; its driver receives $cursor. $total is a hint shown as progress.
     *
     * @param array<string, mixed> $cursor
     */
    public static function next(array $cursor, ?int $total = null): self
    {
        if (null !== $total && $total < 1) {
            throw new \InvalidArgumentException('A loop total must be positive.');
        }

        return new self($cursor, $total);
    }

    /**
     * This iteration is the last one. Its records still flow to the next inner steps.
     */
    public static function done(): self
    {
        return new self(null, null);
    }

    public function hasNext(): bool
    {
        return null !== $this->cursor;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function cursor(): ?array
    {
        return $this->cursor;
    }

    public function total(): ?int
    {
        return $this->total;
    }
}
