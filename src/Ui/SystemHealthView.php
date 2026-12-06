<?php

declare(strict_types=1);

namespace Fluxx\Ui;

final class SystemHealthView
{
    /** @var array<array-key, SystemHealthFactView> */
    private array $readFacts = [];

    /**
     * @param array<SystemHealthFactView|\Closure(): SystemHealthFactView> $facts       by label key (or listed), each one worked out when shown: the database and directory sizes cost
     * @param list<SystemHealthMetricView>                                 $metrics
     * @param list<SystemHealthCheckView>                                  $checks
     * @param list<SystemHealthFindingView>                                $findings
     * @param list<array<string, mixed>>                                   $workers
     * @param list<array<string, mixed>>                                   $activeLocks
     */
    public function __construct(
        private readonly bool $ok,
        private readonly string $overallState,
        private readonly \DateTimeImmutable $refreshedAt,
        private readonly array $summary,
        private readonly array $facts,
        private readonly array $metrics,
        private readonly array $checks,
        private readonly array $findings,
        private readonly array $workers,
        private readonly array $activeLocks,
    ) {
    }

    public function ok(): bool
    {
        return $this->ok;
    }

    public function overallState(): string
    {
        return $this->overallState;
    }

    public function refreshedAt(): \DateTimeImmutable
    {
        return $this->refreshedAt;
    }

    /**
     * @return array<string, mixed>
     */
    public function summary(): array
    {
        return $this->summary;
    }

    /**
     * @return list<SystemHealthFactView>
     */
    public function facts(): array
    {
        return $this->factsWithout([]);
    }

    /**
     * The facts but these, the ones left out never worked out.
     *
     * @param list<string> $labelKeys
     *
     * @return list<SystemHealthFactView>
     */
    public function factsWithout(array $labelKeys): array
    {
        $facts = [];
        foreach ($this->facts as $key => $fact) {
            if (\in_array($key, $labelKeys, true)) {
                continue;
            }
            $facts[] = $this->readFacts[$key] ??= $fact instanceof \Closure ? $fact() : $fact;
        }

        return $facts;
    }

    /**
     * @return list<SystemHealthMetricView>
     */
    public function metrics(): array
    {
        return $this->metrics;
    }

    /**
     * @return list<SystemHealthCheckView>
     */
    public function checks(): array
    {
        return $this->checks;
    }

    /**
     * @return list<SystemHealthFindingView>
     */
    public function findings(): array
    {
        return $this->findings;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function workers(): array
    {
        return $this->workers;
    }

    /**
     * @return list<array<string, mixed>>
     */
    public function activeLocks(): array
    {
        return $this->activeLocks;
    }
}
