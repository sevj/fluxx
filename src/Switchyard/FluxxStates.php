<?php

declare(strict_types=1);

namespace Fluxx\Switchyard;

use Fluxx\Repository\WorkflowRunRepository;
use Fluxx\Ui\SystemHealth;
use Psr\Clock\ClockInterface;
use Switchyard\Contracts\Reference\ObjectReference;
use Switchyard\Contracts\Signal\SignalState;
use Switchyard\Contracts\Signal\SignalStateProviderInterface;
use Symfony\Contracts\Translation\TranslatableInterface;

/**
 * Fluxx's states an alerting product (Flagman) watches: no worker reading the queue, and runs that have not moved
 * for a while (their idle minutes, compared with the rule's threshold).
 */
final readonly class FluxxStates implements SignalStateProviderInterface
{
    private const int WATCHED_RUNS = 100;

    public function __construct(
        private SystemHealth $health,
        private WorkflowRunRepository $runs,
        private ?ClockInterface $clock = null,
    ) {
    }

    public function states(): iterable
    {
        foreach ($this->health->current()->checks() as $check) {
            if ('system_health.check_workers' === $check->labelKey() && 'critical' === $check->state()) {
                $detail = $check->detail();
                yield new SignalState(
                    FluxxAlertTypes::WORKER_NONE,
                    new ObjectReference('fluxx', 'runtime', 'workers'),
                    'No Fluxx worker reads the queue: '.($detail instanceof TranslatableInterface ? 'see the runtime health.' : $detail),
                );
            }
        }

        $now = $this->clock?->now() ?? new \DateTimeImmutable();
        foreach ($this->runs->findActiveRuns(self::WATCHED_RUNS) as $run) {
            $idle = max(0, intdiv($now->getTimestamp() - $run->lastActivityAt($run->stepRuns())->getTimestamp(), 60));
            yield new SignalState(
                FluxxAlertTypes::RUN_STUCK,
                new ObjectReference('fluxx', 'run', $run->runId()),
                \sprintf('Run %s of %s has not moved for %d min (%s).', $run->runId(), $run->workflowName(), $idle, $run->status()->value),
                ['workflow' => $run->workflowName(), 'trigger' => $run->trigger()],
                (float) $idle,
            );
        }
    }
}
