<?php

declare(strict_types=1);

namespace Fluxx\Controller;

use Fluxx\Repository\WorkflowRunRepository;
use Fluxx\Ui\SystemHealth;
use Fluxx\Ui\WorkflowCatalog;
use Fluxx\Ui\WorkflowOverview;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Contracts\Translation\TranslatableInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Fluxx's home page, its entry point: what needs someone, the figures of the last 24 hours, the runs going on
 * and the workflows. It only links to them: nothing is done from here.
 */
#[Route('', name: 'fluxx_home', methods: ['GET'])]
#[IsGranted('FLUXX_VIEW')]
final class HomeController extends AbstractController
{
    private const int FAILURES = 8;
    private const int FAILURES_READ = 200;
    private const int ACTIVE = 6;

    public function __construct(
        private readonly WorkflowRunRepository $runs,
        private readonly WorkflowCatalog $catalog,
        private readonly SystemHealth $health,
        private readonly TranslatorInterface $translator,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    public function __invoke(): Response
    {
        $since = new \DateTimeImmutable('-24 hours');
        $counts = $this->runs->countCreatedSince($since);
        $workflows = $this->catalog->all();
        usort($workflows, static fn (WorkflowOverview $a, WorkflowOverview $b): int => [$b->lastExecutionAt(), $a->name()] <=> [$a->lastExecutionAt(), $b->name()]);

        return $this->render('@Fluxx/home/index.html.twig', [
            'attention' => $this->attention($since),
            'runs' => $counts['runs'],
            'failed' => $counts['failed'],
            'active' => $this->runs->countActive(),
            'running' => $this->runs->findActiveRuns(self::ACTIVE),
            'workflows' => $workflows,
        ]);
    }

    /**
     * The health checks that are not fine, then the runs that failed over the last 24 hours, worst first.
     *
     * @return list<array{tone: string, text: string, url: string}>
     */
    private function attention(\DateTimeImmutable $since): array
    {
        $lines = [];
        if ($this->isGranted('FLUXX_ADMIN')) {
            foreach ($this->health->current()->checks() as $check) {
                if (!\in_array($check->state(), ['critical', 'warning'], true)) {
                    continue;
                }
                $detail = $check->detail();
                $lines[] = [
                    'tone' => 'critical' === $check->state() ? 'bad' : 'warning',
                    'text' => $this->translator->trans($check->labelKey(), [], 'fluxx').' · '.($detail instanceof TranslatableInterface ? $detail->trans($this->translator) : $detail),
                    'url' => $this->generateUrl('fluxx_system_health'),
                ];
            }
        }
        // One line per workflow: how many runs failed, then the last one, its time and its reason.
        $failures = [];
        foreach ($this->runs->findLatestFailures($since, self::FAILURES_READ) as $run) {
            $failures[$run->workflowName()][] = $run;
        }
        foreach (\array_slice($failures, 0, self::FAILURES, true) as $workflow => $runs) {
            $last = $runs[0];
            $at = $last->finishedAt() ?? $last->createdAt();
            $lines[] = [
                'tone' => 'failed' === $last->status()->value ? 'bad' : 'warning',
                'text' => implode(' · ', array_filter([
                    (string) $workflow,
                    $this->translator->trans('home.failures', ['%count%' => \count($runs), '%status%' => $this->translator->trans('workflow_status.'.$last->status()->value, [], 'fluxx'), '%time%' => $at->format('H:i')], 'fluxx'),
                    null === $last->errorMessage() ? null : mb_strimwidth($last->errorMessage(), 0, 140, '…'),
                ])),
                'url' => $this->urls->generate('fluxx_workflow_run_show', ['workflowCode' => $last->workflowName(), 'runId' => $last->runId()]),
            ];
        }
        usort($lines, static fn (array $a, array $b): int => ('bad' === $b['tone']) <=> ('bad' === $a['tone']));

        return $lines;
    }
}
