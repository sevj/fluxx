<?php

declare(strict_types=1);

namespace Fluxx\Switchyard;

use Fluxx\Entity\Enum\WorkflowRunStatus;
use Fluxx\Entity\WorkflowRun;
use Fluxx\Repository\SuiteRunLookupInterface;
use Fluxx\Repository\SuiteRunPagesInterface;
use Switchyard\Contracts\Reference\ObjectReference;
use Switchyard\Kit\Activity\ActivityEntry;
use Switchyard\Kit\Activity\PagedActivityProviderInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Fluxx's part of the suite's activity (switchyard-kit): runs of the past week that failed, partially failed,
 * completed with warnings or were cancelled, and relaunches, each with who did it when Fluxx knows. On the
 * activity page, page by page, every run that ended and the runs going on, each as the subject of its line, so
 * the other products write under it what it caused. Workflows are declared in code: Fluxx records no change to
 * them.
 */
final readonly class FluxxActivityProvider implements PagedActivityProviderInterface
{
    public const string WINDOW = '-7 days';

    public function __construct(
        private SuiteRunLookupInterface $runs,
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urls,
        private AuthorizationCheckerInterface $authorization,
        private ?SuiteRunPagesInterface $pages = null,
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
            $entries[] = $this->entry($run);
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

    public function page(?\DateTimeImmutable $before, int $limit): iterable
    {
        if (null === $this->pages) {
            return null === $before ? $this->recent($limit) : [];
        }
        if ($limit < 1 || !$this->authorization->isGranted('FLUXX_VIEW')) {
            return [];
        }

        $entries = array_map($this->entry(...), $this->pages->findActivity(new \DateTimeImmutable(self::WINDOW), $before, $limit));
        if (null === $before) {
            foreach ($this->runs->findLatestRelaunches(new \DateTimeImmutable(self::WINDOW), $limit) as $run) {
                $entries[] = $this->relaunch($run);
            }
            usort($entries, static fn (ActivityEntry $a, ActivityEntry $b): int => $b->at <=> $a->at);
        }

        return \array_slice($entries, 0, $limit);
    }

    private function entry(WorkflowRun $run): ActivityEntry
    {
        return new ActivityEntry(
            $run->finishedAt() ?? $run->createdAt(),
            RunText::outcome($this->translator, $run),
            RunStatusTone::of($run->status()),
            RunText::url($this->urls, $run),
            WorkflowRunStatus::Cancelled === $run->status() ? RunText::canceller($run) : RunText::launcher($run),
            self::reference('fluxx:run:'.$run->runId()),
            self::reference($run->cause()),
        );
    }

    /**
     * The run, or what started it, as switchyard-contracts names it; nothing without the contracts or for a cause
     * recorded in another form.
     */
    private static function reference(?string $reference): ?ObjectReference
    {
        if (null === $reference || !class_exists(ObjectReference::class)) {
            return null;
        }
        try {
            return ObjectReference::fromString($reference);
        } catch (\InvalidArgumentException) {
            return null;
        }
    }
}
