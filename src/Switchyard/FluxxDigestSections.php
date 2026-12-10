<?php

declare(strict_types=1);

namespace Fluxx\Switchyard;

use Fluxx\Entity\Enum\WorkflowRunStatus;
use Fluxx\Reporting\DailyWorkflowRecap;
use Fluxx\Reporting\DailyWorkflowRecapBuilder;
use Switchyard\Contracts\Correlation\SectionCell;
use Switchyard\Contracts\Correlation\SectionColumn;
use Switchyard\Contracts\Correlation\SectionFact;
use Switchyard\Contracts\Correlation\SectionRow;
use Switchyard\Contracts\Correlation\SectionTable;
use Switchyard\Contracts\Digest\DigestPeriod;
use Switchyard\Contracts\Digest\DigestSection;
use Switchyard\Contracts\Digest\DigestSectionProviderInterface;
use Switchyard\Contracts\Digest\DigestSectionType;
use Switchyard\Contracts\Reference\Tone;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Fluxx's sections of the suite's digests: what the daily recap shows, for any period.
 */
final class FluxxDigestSections implements DigestSectionProviderInterface
{
    public const string RUNS = 'fluxx.runs';
    public const string WORKFLOWS = 'fluxx.workflows';
    private const int ROWS = 10;

    /** @var array{string, DailyWorkflowRecap}|null the recap of the last period asked, shared by both sections */
    private ?array $last = null;

    public function __construct(
        private readonly DailyWorkflowRecapBuilder $recaps,
        private readonly TranslatorInterface $translator,
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    public function reset(): void
    {
        $this->last = null;
    }

    public function digestSectionTypes(): array
    {
        return [
            new DigestSectionType(self::RUNS, 'switchyard.digest.runs', 'fluxx', 'switchyard.digest.runs_description'),
            new DigestSectionType(self::WORKFLOWS, 'switchyard.digest.workflows', 'fluxx', 'switchyard.digest.workflows_description'),
        ];
    }

    public function digestSection(string $type, DigestPeriod $period, string $locale): ?DigestSection
    {
        if (!\in_array($type, [self::RUNS, self::WORKFLOWS], true)) {
            return null;
        }
        $recap = $this->recap($period);
        if (0 === $recap->totalRuns()) {
            return null;
        }

        return self::RUNS === $type ? $this->runs($recap, $period, $locale) : $this->workflows($recap, $period, $locale);
    }

    private function runs(DailyWorkflowRecap $recap, DigestPeriod $period, string $locale): DigestSection
    {
        $counts = $recap->statusCounts();
        $failed = ($counts[WorkflowRunStatus::Failed->value] ?? 0) + ($counts[WorkflowRunStatus::PartiallyFailed->value] ?? 0);
        $warnings = \count($recap->warningRuns());
        $completed = ($counts[WorkflowRunStatus::Completed->value] ?? 0) + ($counts[WorkflowRunStatus::CompletedWithWarnings->value] ?? 0);
        $zone = new \DateTimeZone($period->timezone);

        $rows = [];
        foreach ($recap->erroredRuns() as $run) {
            $rows[] = $this->row($run['workflow'], $run['runId'], $run['status'], $run['createdAt'], $run['error'] ?? '', Tone::Bad, $zone, $locale);
        }
        foreach ($recap->warningRuns() as $run) {
            $rows[] = $this->row($run['workflow'], $run['runId'], $run['status'], $run['createdAt'], $this->trans('switchyard.digest.warning_count', $locale, ['%count%' => $run['warningCount']]), Tone::Warning, $zone, $locale);
        }
        $more = \count($rows) - self::ROWS;

        $facts = [
            new SectionFact($this->trans('switchyard.digest.completed', $locale), (string) $completed, Tone::Ok),
            new SectionFact($this->trans('switchyard.digest.failed', $locale), (string) $failed, $failed > 0 ? Tone::Bad : Tone::Neutral),
            new SectionFact($this->trans('switchyard.digest.with_warnings', $locale), (string) $warnings, $warnings > 0 ? Tone::Warning : Tone::Neutral),
        ];
        if (null !== $recap->averageDurationMs()) {
            $facts[] = new SectionFact($this->trans('switchyard.digest.average_step', $locale), self::duration($recap->averageDurationMs()));
        }

        return new DigestSection(
            title: $this->trans('switchyard.digest.runs', $locale),
            tone: $failed > 0 ? Tone::Bad : ($warnings > 0 ? Tone::Warning : Tone::Ok),
            count: $recap->totalRuns(),
            facts: $facts,
            table: [] === $rows ? null : new SectionTable([
                new SectionColumn($this->trans('switchyard.digest.col.run', $locale)),
                new SectionColumn($this->trans('switchyard.digest.col.status', $locale)),
                new SectionColumn($this->trans('switchyard.digest.col.at', $locale), true),
                new SectionColumn($this->trans('switchyard.digest.col.why', $locale)),
            ], \array_slice($rows, 0, self::ROWS)),
            url: $this->url('fluxx_run_index', $failed > 0 ? ['errors' => 'with', 'from' => $period->from->setTimezone($zone)->format('Y-m-d')] : ['from' => $period->from->setTimezone($zone)->format('Y-m-d')]),
            urlLabel: $more > 0 ? $this->trans('switchyard.digest.more_runs', $locale, ['%count%' => $more]) : $this->trans('switchyard.digest.all_runs', $locale),
        );
    }

    private function workflows(DailyWorkflowRecap $recap, DigestPeriod $period, string $locale): DigestSection
    {
        $workflows = $recap->workflowCounts();
        uksort($workflows, static fn (string $a, string $b): int => [$workflows[$b]['errors'], $workflows[$b]['total'], $a] <=> [$workflows[$a]['errors'], $workflows[$a]['total'], $b]);
        $errors = array_sum(array_column($workflows, 'errors'));

        $rows = [];
        foreach (\array_slice($workflows, 0, 15, true) as $code => $counts) {
            $rows[] = new SectionRow([
                new SectionCell((string) $code, $this->url('fluxx_run_index', ['workflow' => (string) $code, 'from' => $period->from->setTimezone(new \DateTimeZone($period->timezone))->format('Y-m-d')])),
                new SectionCell((string) $counts['total']),
                new SectionCell((string) $counts['errors'], tone: $counts['errors'] > 0 ? Tone::Bad : Tone::Neutral),
            ], $counts['errors'] > 0 ? Tone::Bad : Tone::Neutral);
        }

        return new DigestSection(
            title: $this->trans('switchyard.digest.workflows', $locale),
            tone: $errors > 0 ? Tone::Bad : Tone::Ok,
            count: \count($workflows),
            table: new SectionTable([
                new SectionColumn($this->trans('switchyard.digest.col.workflow', $locale)),
                new SectionColumn($this->trans('switchyard.digest.col.runs', $locale), true),
                new SectionColumn($this->trans('switchyard.digest.col.failed', $locale), true),
            ], $rows),
        );
    }

    private function row(string $workflow, string $runId, string $status, \DateTimeImmutable $at, string $why, Tone $tone, \DateTimeZone $zone, string $locale): SectionRow
    {
        return new SectionRow([
            new SectionCell($workflow.' · '.substr($runId, 0, 8), $this->url('fluxx_workflow_run_show', ['workflowCode' => $workflow, 'runId' => $runId])),
            new SectionCell($this->trans('workflow_status.'.$status, $locale), tone: $tone),
            new SectionCell($at->setTimezone($zone)->format('m-d H:i')),
            new SectionCell(mb_strimwidth(trim(preg_replace('/\s+/', ' ', $why) ?? ''), 0, 120, '…')),
        ], $tone);
    }

    private function recap(DigestPeriod $period): DailyWorkflowRecap
    {
        $key = $period->from->format('U').'-'.$period->to->format('U');
        if ($key !== ($this->last[0] ?? null)) {
            // The builder's upper bound is included; a run created at the very end belongs to the next period.
            $this->last = [$key, $this->recaps->build($period->from, $period->to->modify('-1 second'))];
        }

        return $this->last[1];
    }

    /**
     * @param array<string, string|int> $parameters
     */
    private function trans(string $key, string $locale, array $parameters = []): string
    {
        return $this->translator->trans($key, $parameters, 'fluxx', $locale);
    }

    /**
     * @param array<string, string> $parameters
     */
    private function url(string $route, array $parameters = []): ?string
    {
        try {
            return $this->urls->generate($route, $parameters, UrlGeneratorInterface::ABSOLUTE_URL);
        } catch (\Throwable) {
            return null;
        }
    }

    private static function duration(int $milliseconds): string
    {
        return match (true) {
            $milliseconds < 1000 => $milliseconds.' ms',
            $milliseconds < 60000 => rtrim(rtrim(number_format($milliseconds / 1000, 1, '.', ''), '0'), '.').' s',
            default => intdiv($milliseconds, 60000).' min '.intdiv($milliseconds % 60000, 1000).' s',
        };
    }
}
