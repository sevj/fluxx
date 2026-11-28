<?php

declare(strict_types=1);

namespace Fluxx\Switchyard;

use Fluxx\Entity\WorkflowRun;
use Fluxx\Repository\SuiteRunLookupInterface;
use Switchyard\Kit\Navigation\Tone;
use Switchyard\Kit\Summary\ProductSummary;
use Switchyard\Kit\Summary\ProductSummaryProviderInterface;
use Switchyard\Kit\Summary\SummaryFigure;
use Switchyard\Kit\Summary\SummaryLine;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Fluxx's card on the suite's home page (switchyard-kit): runs today, failed runs today, active
 * runs, and the latest failures of the past week. Three queries.
 */
final readonly class FluxxSummaryProvider implements ProductSummaryProviderInterface
{
    public const int MAX_LINES = 3;
    public const string FAILURE_WINDOW = '-7 days';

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

    public function summary(): ProductSummary
    {
        if (!$this->authorization->isGranted('FLUXX_VIEW')) {
            return new ProductSummary();
        }

        $today = new \DateTimeImmutable('today');
        $counts = $this->runs->countCreatedSince($today);
        $active = $this->runs->countActive();

        $figures = [
            new SummaryFigure(
                $this->trans('switchyard.summary.runs_today'),
                (string) $counts['runs'],
                url: $this->urls->generate('fluxx_run_index', ['from' => $today->format('Y-m-d')]),
            ),
            new SummaryFigure(
                $this->trans('switchyard.summary.failed_today'),
                (string) $counts['failed'],
                $counts['failed'] > 0 ? Tone::Bad : null,
                $this->urls->generate('fluxx_run_index', ['errors' => 'with', 'from' => $today->format('Y-m-d')]),
            ),
            new SummaryFigure(
                $this->trans('switchyard.summary.active_runs'),
                (string) $active,
                $active > 0 ? Tone::Running : null,
                $this->urls->generate('fluxx_run_active'),
            ),
        ];

        $lines = array_map(
            fn (WorkflowRun $run): SummaryLine => new SummaryLine(
                RunText::outcome($this->translator, $run),
                RunStatusTone::of($run->status()),
                RunText::url($this->urls, $run),
                $run->finishedAt() ?? $run->createdAt(),
            ),
            $this->runs->findLatestFailures(new \DateTimeImmutable(self::FAILURE_WINDOW), self::MAX_LINES),
        );

        return new ProductSummary($figures, $lines);
    }

    private function trans(string $key): string
    {
        return $this->translator->trans($key, [], 'fluxx');
    }
}
