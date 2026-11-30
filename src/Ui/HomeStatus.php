<?php

declare(strict_types=1);

namespace Fluxx\Ui;

use Fluxx\Repository\WorkflowRunRepository;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Reads what Fluxx's home page says: the workflows whose last run failed and, for an admin, the critical health
 * checks; else the runs going on; else the calm.
 */
final readonly class HomeStatus
{
    private const int DETAIL_WIDTH = 120;

    public function __construct(
        private WorkflowCatalog $catalog,
        private WorkflowRunRepository $runs,
        private ActiveRunBoard $activeRuns,
        private SystemHealth $health,
        private AuthorizationCheckerInterface $authorization,
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urls,
    ) {
    }

    public function current(): HomeStatusView
    {
        $workflows = $this->catalog->all();
        $problems = [...$this->failedWorkflows($workflows), ...$this->criticalChecks()];
        $running = [] === $problems ? $this->activeRuns->page()->rows() : [];

        return HomeStatusView::of($problems, $running, $workflows);
    }

    /**
     * A workflow is failing while its latest run is the one that failed: a later success clears it.
     *
     * @param list<WorkflowOverview> $workflows
     *
     * @return list<HomeProblemView>
     */
    private function failedWorkflows(array $workflows): array
    {
        $problems = [];
        foreach ($workflows as $workflow) {
            $failedAt = $workflow->lastErrorAt();
            if (null === $failedAt || $failedAt < $workflow->lastExecutionAt()) {
                continue;
            }
            $run = $this->runs->findLatestOneByWorkflowName($workflow->code());
            $message = $run?->errorMessage();
            $problems[] = new HomeProblemView(
                $workflow->name(),
                null === $message ? null : mb_strimwidth($message, 0, self::DETAIL_WIDTH, '…'),
                $failedAt,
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
                $this->urls->generate('fluxx_system_health'),
            );
        }

        return $problems;
    }
}
