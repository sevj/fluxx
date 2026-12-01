<?php

declare(strict_types=1);

namespace Fluxx\Ui;

/**
 * What the other Switchyard products show on a run's page, each as a tab. Implemented with switchyard-contracts
 * when it is installed; the run page has no such tab otherwise.
 */
interface RunSectionsInterface
{
    /**
     * @return array<string, \Switchyard\Contracts\Correlation\ObjectSection> by product
     */
    public function forRun(string $runId): array;
}
