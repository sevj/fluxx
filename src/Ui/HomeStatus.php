<?php

declare(strict_types=1);

namespace Fluxx\Ui;

use Fluxx\Entity\Enum\WorkflowRunStatus;
use Fluxx\Entity\WorkflowRun;
use Fluxx\Repository\WorkflowRunRepository;
use Switchyard\Ui\Chart\DayPulse;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Reads Fluxx's day for its home page: the workflows whose last run failed and, for an admin, the critical health
 * checks; the runs of the day grouped by hour in one query; the runs going on and the latest that ended.
 */
final readonly class HomeStatus
{
    private const int DETAIL_WIDTH = 120;

    /** How far back "Right now" looks for runs that ended, so a quiet morning still shows yesterday's. */
    private const string RECENT_WINDOW = '-7 days';

    public function __construct(
        private WorkflowCatalog $catalog,
        private WorkflowRunRepository $runs,
        private SystemHealth $health,
        private AuthorizationCheckerInterface $authorization,
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urls,
    ) {
    }

    public function current(?\DateTimeImmutable $now = null): HomeStatusView
    {
        $now ??= new \DateTimeImmutable();
        $workflows = $this->catalog->all();
        $names = [];
        foreach ($workflows as $workflow) {
            $names[$workflow->code()] = $workflow->name();
        }

        $pulse = DayPulse::fromUtcHours($now, array_map(
            static fn (array $bucket): array => [$bucket['executionCount'], $bucket['errorCount']],
            $this->runs->aggregateCreatedSince(DayPulse::startOfDay($now), 'hour'),
        ));

        return HomeStatusView::of(
            [...$this->failedWorkflows($workflows), ...$this->criticalChecks()],
            $pulse,
            \count($workflows),
            $this->runs->countActive(),
            array_map(fn (WorkflowRun $run): HomeRowView => $this->row($run, $names, $now), $this->runs->findActivity(new \DateTimeImmutable(self::RECENT_WINDOW), null, HomeStatusView::LINES)),
        );
    }

    /**
     * A workflow is failing while its latest run is the one that failed: a later success clears it. Only the
     * problems the page shows read their run, to link to it and say what went wrong.
     *
     * @param list<WorkflowOverview> $workflows
     *
     * @return list<HomeProblemView>
     */
    private function failedWorkflows(array $workflows): array
    {
        $failing = array_values(array_filter($workflows, static function (WorkflowOverview $workflow): bool {
            $failedAt = $workflow->lastErrorAt();

            return null !== $failedAt && $failedAt >= $workflow->lastExecutionAt();
        }));
        usort($failing, static fn (WorkflowOverview $a, WorkflowOverview $b): int => $a->lastErrorAt() <=> $b->lastErrorAt());

        $problems = [];
        foreach ($failing as $index => $workflow) {
            $run = $index < HomeStatusView::LINES ? $this->runs->findLatestOneByWorkflowName($workflow->code()) : null;
            $message = $run?->errorMessage();
            $problems[] = new HomeProblemView(
                $workflow->name(),
                null === $message ? null : mb_strimwidth($message, 0, self::DETAIL_WIDTH, '…'),
                $workflow->lastErrorAt() ?? new \DateTimeImmutable(),
                null === $run
                    ? $this->urls->generate('fluxx_workflow_show', ['code' => $workflow->code()])
                    : $this->urls->generate('fluxx_workflow_run_show', ['workflowCode' => $run->workflowName(), 'runId' => $run->runId()]),
            );
        }

        return $problems;
    }

    /**
     * @return list<HomeProblemView>
     */
    private function criticalChecks(): array
    {
        if (!$this->authorization->isGranted('FLUXX_ADMIN')) {
            return [];
        }

        $health = $this->health->current();
        $problems = [];
        foreach ($health->checks() as $check) {
            if ('critical' !== $check->state()) {
                continue;
            }
            $detail = $check->detail();
            $problems[] = new HomeProblemView(
                $this->translator->trans($check->labelKey(), [], 'fluxx'),
                $detail instanceof TranslatableInterface ? $detail->trans($this->translator) : $detail,
                $health->refreshedAt(),
                SuiteHealth::url($this->urls),
            );
        }

        return $problems;
    }

    /**
     * @param array<string, string> $names the workflows' names by code
     */
    private function row(WorkflowRun $run, array $names, \DateTimeImmutable $now): HomeRowView
    {
        $status = $this->translator->trans('workflow_status.'.$run->status()->value, [], 'fluxx');
        $going = $run->status()->isActive();
        $since = $run->startedAt() ?? $run->createdAt();

        return new HomeRowView(
            $names[$run->workflowName()] ?? $run->workflowName(),
            $going ? $status.' · '.DurationFormatter::format(max(0, ($now->getTimestamp() - $since->getTimestamp()) * 1000)) : $status,
            $going ? $since : $run->finishedAt(),
            $this->urls->generate('fluxx_workflow_run_show', ['workflowCode' => $run->workflowName(), 'runId' => $run->runId()]),
            self::tone($run->status()),
        );
    }

    private static function tone(WorkflowRunStatus $status): string
    {
        return match ($status) {
            WorkflowRunStatus::Pending, WorkflowRunStatus::Relaunched => 'neutral',
            WorkflowRunStatus::Retrying => 'warning',
            WorkflowRunStatus::Waiting => 'waiting',
            WorkflowRunStatus::Running => 'running',
            WorkflowRunStatus::Completed, WorkflowRunStatus::CompletedWithWarnings => 'ok',
            WorkflowRunStatus::Failed, WorkflowRunStatus::PartiallyFailed => 'bad',
            WorkflowRunStatus::Cancelled, WorkflowRunStatus::PayloadsPruned => 'off',
        };
    }
}
