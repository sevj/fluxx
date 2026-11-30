<?php

declare(strict_types=1);

namespace Fluxx\Repository;

interface RuntimeWorkerStateLookupInterface
{
    /**
     * Whether a worker is processing a message of this run: a heartbeat since the threshold, or a step it
     * started since then (no heartbeat is sent while a step runs).
     */
    public function hasActiveWorkerForRun(string $runId, \DateTimeImmutable $heartbeatThreshold): bool;
}
