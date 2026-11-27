<?php

declare(strict_types=1);

namespace Fluxx\Workflow\Loop;

use InvalidArgumentException;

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
    ) {
    }

    /**
     * Another iteration follows; its driver receives $cursor. $total is a hint shown as progress.
     *
     * @param array<string, mixed> $cursor
     */
    public static function next(array $cursor, ?int $total = null): self
    {
        if ($total !== null && $total < 1) {
            throw new InvalidArgumentException('A loop total must be positive.');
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
        return $this->cursor !== null;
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
