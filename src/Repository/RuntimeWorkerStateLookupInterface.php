<?php

declare(strict_types=1);

namespace Fluxx\Repository;

interface RuntimeWorkerStateLookupInterface
{
    public function hasActiveWorkerForRun(string $runId, \DateTimeImmutable $heartbeatThreshold): bool;
}
