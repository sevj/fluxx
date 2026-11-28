<?php

declare(strict_types=1);

namespace Fluxx\Switchyard;

use Switchyard\Contracts\Schedule\RecurringTask;
use Switchyard\Contracts\Schedule\RecurringTaskProviderInterface;

/**
 * The maintenance Fluxx asks its host to cron. With a Switchyard scheduler installed (Headway), they run
 * without any crontab. Registered only when switchyard-contracts is installed.
 */
final readonly class FluxxRecurringTasks implements RecurringTaskProviderInterface
{
    public function __construct(
        private bool $observerConfigured = false,
    ) {
    }

    public function recurringTasks(): array
    {
        return [
            new RecurringTask('fluxx.self_heal', 'Self-heal the runtime', 'fluxx:runtime:self-heal', '*/5 * * * *', description: 'Prunes dead workers, releases stale locks, reclaims pending messages and finishes orphaned runs.'),
            new RecurringTask('fluxx.prune_runs', 'Prune old runs', 'fluxx:prune:runs', '0 3 * * *', description: 'Deletes terminal runs older than 30 days.'),
            new RecurringTask('fluxx.prune_payloads', 'Prune old payloads', 'fluxx:prune:payloads', '15 3 * * *', description: 'Deletes payload snapshots of terminal runs older than 30 days.'),
            new RecurringTask('fluxx.daily_recap', 'Send the daily recap', 'fluxx:workflow:daily-recap', '0 7 * * *', description: 'Sends the recap of yesterday\'s runs when it is enabled in the configuration.'),
            new RecurringTask('fluxx.observer_push', 'Push to the Observer', 'fluxx:observer:push', '*/5 * * * *', $this->observerConfigured, 'Pushes the health and the recent run reports to the Fluxx Observer.'),
        ];
    }
}
