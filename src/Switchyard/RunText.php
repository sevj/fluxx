<?php

declare(strict_types=1);

namespace Fluxx\Switchyard;

use Fluxx\Entity\Enum\WorkflowRunStatus;
use Fluxx\Entity\WorkflowRun;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * How a run reads on the suite pages: "catalog_sync failed", its screen, and who started or
 * stopped it.
 */
final class RunText
{
    public static function outcome(TranslatorInterface $translator, WorkflowRun $run): string
    {
        $key = match ($run->status()) {
            WorkflowRunStatus::Failed => 'switchyard.run.failed',
            WorkflowRunStatus::PartiallyFailed => 'switchyard.run.partially_failed',
            WorkflowRunStatus::CompletedWithWarnings => 'switchyard.run.completed_with_warnings',
            WorkflowRunStatus::Cancelled => 'switchyard.run.cancelled',
            default => 'switchyard.run.status',
        };

        return $translator->trans($key, [
            '%workflow%' => $run->workflowName(),
            '%status%' => $translator->trans('workflow_status.'.$run->status()->value, [], 'fluxx'),
        ], 'fluxx');
    }

    public static function relaunched(TranslatorInterface $translator, WorkflowRun $run): string
    {
        return $translator->trans('switchyard.run.relaunched', ['%workflow%' => $run->workflowName()], 'fluxx');
    }

    public static function url(UrlGeneratorInterface $urls, WorkflowRun $run): string
    {
        return $urls->generate('fluxx_workflow_run_show', ['workflowCode' => $run->workflowName(), 'runId' => $run->runId()]);
    }

    /**
     * Who launched the run: the operator of a relaunch when known, else its trigger ("cron", "api", "ui").
     */
    public static function launcher(WorkflowRun $run): ?string
    {
        $relaunch = $run->relaunchMetadata();

        return self::actor($relaunch['operator_user'] ?? null, $relaunch['trigger'] ?? null) ?? self::actor($run->trigger());
    }

    /**
     * Who cancelled the run: its operator when known, else the trigger of the cancellation.
     */
    public static function canceller(WorkflowRun $run): ?string
    {
        $cancellation = $run->cancellationMetadata();

        return self::actor($cancellation['operator_user'] ?? null, $cancellation['trigger'] ?? null);
    }

    private static function actor(mixed ...$candidates): ?string
    {
        foreach ($candidates as $candidate) {
            if (\is_string($candidate) && '' !== trim($candidate)) {
                return trim($candidate);
            }
        }

        return null;
    }
}
