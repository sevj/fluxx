<?php

declare(strict_types=1);

namespace Fluxx\Workflow\Runtime;

use Symfony\Contracts\Service\ResetInterface;

/**
 * The step this process is running right now, so what the step does (an outbound call through
 * Signalbox, a run it starts) can name it as its cause.
 *
 * @internal
 */
final class StepInProgress implements ResetInterface
{
    private ?string $runId = null;
    private ?string $stepCode = null;

    public function start(string $runId, string $stepCode): void
    {
        $this->runId = $runId;
        $this->stepCode = $stepCode;
    }

    public function end(): void
    {
        $this->runId = null;
        $this->stepCode = null;
    }

    /**
     * @return array{run: string, step: string}|null
     */
    public function current(): ?array
    {
        return null === $this->runId || null === $this->stepCode ? null : ['run' => $this->runId, 'step' => $this->stepCode];
    }

    public function reset(): void
    {
        $this->end();
    }
}
