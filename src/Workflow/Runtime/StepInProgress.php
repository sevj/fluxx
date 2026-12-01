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
    /**
     * The steps running in this process, innermost last: a synchronous run started inside a step runs its own steps,
     * then gives the outer step back.
     *
     * @var list<array{run: string, step: string}>
     */
    private array $steps = [];

    public function start(string $runId, string $stepCode): void
    {
        $this->steps[] = ['run' => $runId, 'step' => $stepCode];
    }

    public function end(): void
    {
        array_pop($this->steps);
    }

    /**
     * @return array{run: string, step: string}|null
     */
    public function current(): ?array
    {
        return [] === $this->steps ? null : $this->steps[array_key_last($this->steps)];
    }

    public function reset(): void
    {
        $this->steps = [];
    }
}
