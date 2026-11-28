<?php

declare(strict_types=1);

namespace Fluxx\Switchyard;

use Fluxx\Entity\Enum\WorkflowRunStatus;
use Fluxx\Entity\WorkflowRun;
use Fluxx\Repository\SuiteRunLookupInterface;
use Switchyard\Kit\Activity\ActivityEntry;
use Switchyard\Kit\Activity\ActivityProviderInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Fluxx's part of the suite's recent activity (switchyard-kit): runs of the past week that failed,
 * partially failed, completed with warnings or were cancelled, and relaunches, each with who did it
 * when Fluxx knows. Two queries. Workflows are declared in code: Fluxx records no change to them.
 */
final readonly class FluxxActivityProvider implements ActivityProviderInterface
{
    public const string WINDOW = '-7 days';

    public function __construct(
        private SuiteRunLookupInterface $runs,
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urls,
        private AuthorizationCheckerInterface $authorization,
    ) {
    }

    public function product(): string
    {
        return 'fluxx';
    }

    public function recent(int $limit): iterable
    {
        if ($limit < 1 || !$this->authorization->isGranted('FLUXX_VIEW')) {
            return [];
        }

        $since = new \DateTimeImmutable(self::WINDOW);
        $entries = [];

        foreach ($this->runs->findLatestOutcomes($since, $limit) as $run) {
            $entries[] = new ActivityEntry(
                $run->finishedAt() ?? $run->createdAt(),
                RunText::outcome($this->translator, $run),
                RunStatusTone::of($run->status()),
                RunText::url($this->urls, $run),
                WorkflowRunStatus::Cancelled === $run->status() ? RunText::canceller($run) : RunText::launcher($run),
            );
        }

        foreach ($this->runs->findLatestRelaunches($since, $limit) as $run) {
            $entries[] = $this->relaunch($run);
        }

        usort($entries, static fn (ActivityEntry $a, ActivityEntry $b): int => $b->at <=> $a->at);

        return \array_slice($entries, 0, $limit);
    }

    private function relaunch(WorkflowRun $run): ActivityEntry
    {
        return new ActivityEntry(
            $run->createdAt(),
            RunText::relaunched($this->translator, $run),
            RunStatusTone::of(WorkflowRunStatus::Relaunched),
            RunText::url($this->urls, $run),
            RunText::launcher($run),
        );
    }
}
