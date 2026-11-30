<?php

declare(strict_types=1);

namespace Fluxx\Switchyard;

use Fluxx\Workflow\SynchronizationRegistry;
use Switchyard\Contracts\Signal\AlertAttribute;
use Switchyard\Contracts\Signal\AlertType;
use Switchyard\Contracts\Signal\AlertTypeProviderInterface;
use Switchyard\Contracts\Signal\Measure;
use Switchyard\Contracts\Signal\Severity;
use Switchyard\Contracts\Signal\SignalKind;

/**
 * What Fluxx can raise for an alerting product (Flagman): a run that failed or partially failed, one
 * subject per workflow so a workflow that keeps failing is one alert.
 */
final readonly class FluxxAlertTypes implements AlertTypeProviderInterface
{
    public const string RUN_FAILED = 'fluxx.run.failed';
    public const string RUN_PARTIALLY_FAILED = 'fluxx.run.partially_failed';
    public const string RUN_STUCK = 'fluxx.run.stuck';
    public const string WORKER_NONE = 'fluxx.worker.none';

    public function __construct(private SynchronizationRegistry $workflows)
    {
    }

    public function alertTypes(): array
    {
        $attributes = [
            new AlertAttribute('workflow', 'switchyard.alert.attribute.workflow', array_map(
                static fn ($workflow): string => $workflow->definition()->code(),
                $this->workflows->all(),
            )),
            new AlertAttribute('trigger', 'switchyard.alert.attribute.trigger'),
        ];

        return [
            new AlertType(self::RUN_FAILED, SignalKind::Event, 'switchyard.alert.run_failed', 'fluxx', $attributes, suggestedSeverity: Severity::Warning),
            new AlertType(self::RUN_PARTIALLY_FAILED, SignalKind::Event, 'switchyard.alert.run_partially_failed', 'fluxx', $attributes, suggestedSeverity: Severity::Warning),
            new AlertType(self::RUN_STUCK, SignalKind::State, 'switchyard.alert.run_stuck', 'fluxx', $attributes, new Measure('min', true, 30.0), Severity::Warning),
            new AlertType(self::WORKER_NONE, SignalKind::State, 'switchyard.alert.worker_none', 'fluxx', suggestedSeverity: Severity::Critical),
        ];
    }
}
