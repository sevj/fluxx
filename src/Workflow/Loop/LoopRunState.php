<?php

declare(strict_types=1);

namespace Fluxx\Workflow\Loop;

/**
 * What the loop run records between two scheduling decisions.
 */
final readonly class LoopRunState
{
    /**
     * @param int                       $openedCount   iterations opened so far, the highest iteration number
     * @param array<string, mixed>|null $nextCursor    cursor returned by the driver of the latest iteration, not consumed yet
     * @param int|null                  $lastIteration the iteration whose driver returned LoopControl::done()
     */
    public function __construct(
        public int $openedCount = 0,
        public ?array $nextCursor = null,
        public ?int $lastIteration = null,
    ) {
    }
}
