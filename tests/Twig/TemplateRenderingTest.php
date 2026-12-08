<?php

declare(strict_types=1);

namespace Fluxx\Tests\Twig;

use Fluxx\Entity\WorkflowRun;
use Fluxx\Entity\WorkflowRunReport;
use Fluxx\Reporting\DailyWorkflowRecap;
use Fluxx\Tests\Fixture\RunReportContent;
use Fluxx\Twig\AssetExtension;
use Fluxx\Twig\DurationExtension;
use Fluxx\Twig\ReferenceExtension;
use Fluxx\Ui\AssetVersion;
use Fluxx\Ui\HomeProblemView;
use Fluxx\Ui\HomeRowView;
use Fluxx\Ui\HomeStatusView;
use Fluxx\Ui\RunReportView;
use Fluxx\Ui\RunTimelineStepView;
use Fluxx\Ui\RunTimelineView;
use Fluxx\Ui\WorkflowCatalogPage;
use Fluxx\Ui\WorkflowChoiceView;
use Fluxx\Ui\WorkflowExecutionStepOverview;
use Fluxx\Ui\WorkflowOverview;
use Fluxx\Ui\WorkflowStatisticsPointView;
use Fluxx\Ui\WorkflowStatisticsRangeView;
use Fluxx\Ui\WorkflowStatisticsView;
use Fluxx\Workflow\Check\CheckOutcome;
use Fluxx\Workflow\Check\CheckResult;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Switchyard\Contracts\Correlation\ObjectSection;
use Switchyard\Contracts\Correlation\SectionCard;
use Switchyard\Contracts\Correlation\SectionFact;
use Switchyard\Contracts\Reference\Tone;
use Switchyard\Ui\Asset\AssetPackages;
use Switchyard\Ui\Asset\AssetRoutes;
use Switchyard\Ui\Chart\DayPulse;
use Switchyard\Ui\Twig\UiExtension;
use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Symfony\Component\Routing\Generator\UrlGenerator;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\RouteCollection;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Translation\Translator;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;
use Twig\Source;
use Twig\TwigFilter;
use Twig\TwigFunction;

final class TemplateRenderingTest extends TestCase
{
    private const TEMPLATES = __DIR__.'/../../templates';
    private const RELAUNCH_FORM = 'id="manual-operations"';
    private const RELAUNCH_LINK = 'href="#manual-operations"';

    #[Test]
    public function everyTemplateCompiles(): void
    {
        $twig = $this->twig(admin: true);
        $templates = 0;

        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(self::TEMPLATES, \RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            $name = '@Fluxx/'.substr($file->getPathname(), \strlen(self::TEMPLATES) + 1);
            $twig->compileSource(new Source((string) file_get_contents($file->getPathname()), $name, $file->getPathname()));
            ++$templates;
        }

        self::assertGreaterThan(20, $templates);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function workflowStatuses(): iterable
    {
        yield 'pending' => ['pending', false];
        yield 'relaunched' => ['relaunched', false];
        yield 'retrying' => ['retrying', false];
        yield 'running' => ['running', false];
        yield 'payloads pruned' => ['payloads_pruned', false];
        yield 'completed' => ['completed', true];
        yield 'failed' => ['failed', true];
        yield 'partially failed' => ['partially_failed', true];
        yield 'cancelled' => ['cancelled', true];
    }

    #[Test]
    #[DataProvider('workflowStatuses')]
    public function anAdminGetsTheStepRelaunchFormOnlyWhenItWouldBeAccepted(string $status, bool $expected): void
    {
        $html = $this->twig(admin: true)->render('@Fluxx/workflow/step_run_show.html.twig', [
            'stepRun' => $this->stepRun($status, $expected),
        ]);

        self::assertSame($expected, str_contains($html, self::RELAUNCH_FORM));
        self::assertSame($expected, str_contains($html, self::RELAUNCH_LINK));
    }

    #[Test]
    public function anInnerStepOfALoopRelaunchesItsLoopFromItsBatch(): void
    {
        $html = $this->twig(admin: true, locale: 'fr')->render('@Fluxx/workflow/step_run_show.html.twig', [
            'stepRun' => ['iteration' => 6, 'loopCode' => 'batches', 'loopCursorJson' => '{"offset":10000}'] + $this->stepRun('partially_failed', true),
        ]);

        self::assertStringContainsString('Lot 6 de batches', $html);
        self::assertStringContainsString('{&quot;offset&quot;:10000}', $html);
        self::assertStringContainsString('action="fluxx_workflow_step_run_relaunch?workflowCode=contacts&amp;runId=run-1&amp;stepCode=batches"', $html);
        self::assertStringContainsString('name="iteration" value="6"', $html);
        self::assertStringContainsString('la boucle est relancée depuis le lot 6', $html);
    }

    #[Test]
    public function aRegularUserGetsNoActionOnAStep(): void
    {
        $twig = $this->twig(admin: false);

        $finished = $twig->render('@Fluxx/workflow/step_run_show.html.twig', ['stepRun' => $this->stepRun('failed', true)]);
        $active = $twig->render('@Fluxx/workflow/step_run_show.html.twig', ['stepRun' => $this->stepRun('running', false)]);

        self::assertStringNotContainsString('manual-operations', $finished);
        self::assertStringNotContainsString('method="post"', $finished);
        self::assertStringNotContainsString('method="post"', $active);
        self::assertStringContainsString('data-caused="fluxx:step:run-1/write"', $finished, 'A step shows what it started, under the reference StepCause gives it.');
    }

    #[Test]
    public function aCheckStepShowsItsControls(): void
    {
        $stepRun = $this->stepRun('failed', true) + ['checks' => [
            new CheckResult('Companies present', CheckOutcome::Deviation, '12', '10', ['k-1', 'k-2']),
            new CheckResult('Main role set', CheckOutcome::Ok, '4', '4'),
        ]];

        $html = $this->twig(admin: false)->render('@Fluxx/workflow/step_run_show.html.twig', ['stepRun' => $stepRun]);
        $plain = $this->twig(admin: false)->render('@Fluxx/workflow/step_run_show.html.twig', ['stepRun' => $this->stepRun('completed', true)]);

        self::assertStringContainsString('id="checks"', $html);
        self::assertStringContainsString('Companies present', $html);
        self::assertStringContainsString('sy-badge bad', $html);
        self::assertStringContainsString('k-2', $html);
        self::assertStringNotContainsString('id="checks"', $plain);
    }

    #[Test]
    public function anUnreadableCheckReportIsReportedOnTheStep(): void
    {
        $html = $this->twig(admin: false)->render('@Fluxx/workflow/step_run_show.html.twig', [
            'stepRun' => $this->stepRun('failed', true) + ['checkReportUnreadable' => true],
        ]);

        self::assertStringContainsString('The stored check report could not be read.', $html);
    }

    #[Test]
    public function theRelaunchFormOfAStepIsOpenOnlyWhenTheStepWentWrong(): void
    {
        $twig = $this->twig(admin: true);

        $failed = $twig->render('@Fluxx/workflow/step_run_show.html.twig', ['stepRun' => ['stepStatus' => 'failed'] + $this->stepRun('failed', true)]);
        $completed = $twig->render('@Fluxx/workflow/step_run_show.html.twig', ['stepRun' => $this->stepRun('failed', true)]);

        self::assertStringContainsString('<details class="sy-collapse fx-flush fx-relaunch" open>', $failed);
        self::assertStringContainsString('<details class="sy-collapse fx-flush fx-relaunch">', $completed);
        self::assertStringContainsString(self::RELAUNCH_FORM, $completed, 'Still there, behind its summary.');
        self::assertStringContainsString('Run run-1</a>', $completed, 'The run button says what it opens.');
    }

    #[Test]
    public function aStepPageHidesWhatItDoesNotKnow(): void
    {
        $html = $this->twig(admin: false)->render('@Fluxx/workflow/step_run_show.html.twig', ['stepRun' => $this->stepRun('completed', true)]);

        self::assertStringNotContainsString('Not available', $html);
        self::assertStringNotContainsString('Lock key', $html);
        self::assertStringNotContainsString('Idempotence key', $html);
        self::assertStringContainsString('Not started', $html);
    }

    #[Test]
    public function theStepsOfARunAreRowsThatOpenTheirStep(): void
    {
        $step = [
            'code' => 'write', 'name' => 'Write', 'status' => 'failed', 'typeTone' => 'write', 'typeLabel' => 'step_type.write',
            'isBatchSummary' => false, 'startedAt' => new \DateTimeImmutable('2026-11-29 13:55:01'), 'processedCount' => 3, 'errorCount' => 1,
            'durationMs' => 1200, 'memoryPeakBytes' => 8 * 1048576,
        ];
        $html = $this->twig(admin: false)->render('@Fluxx/workflow/run_show.html.twig', ['run' => ['steps' => [$step, ['memoryPeakBytes' => null] + $step]] + $this->runView('failed')]);

        self::assertStringContainsString('<div class="sy-tr link bad" role="row" data-href="fluxx_workflow_step_run_show?workflowCode=contacts&amp;runId=run-1&amp;stepCode=write">', $html);
        self::assertStringContainsString('<span class="sy-step write"><i></i>Write</span>', $html);
        self::assertStringContainsString('8.0 MB', $html);
        self::assertStringNotContainsString('N/A', $html);
        self::assertStringNotContainsString('<table', $html);
    }

    #[Test]
    public function theDailyRecapListsCheckDeviationsOfFailedAndWarningRuns(): void
    {
        $step = static fn (string $status, array $deviations, bool $unreadable = false): array => [
            'code' => 'verify', 'type' => 'check', 'status' => $status, 'processed' => 1, 'success' => 1, 'errors' => 0,
            'durationMs' => 10, 'memoryPeakBytes' => null, 'retries' => 0, 'startedAt' => null, 'finishedAt' => null,
            'error' => null, 'errorDetails' => [], 'checkDeviations' => $deviations, 'checkReportUnreadable' => $unreadable,
        ];
        $recap = new DailyWorkflowRecap(
            from: new \DateTimeImmutable('-1 day'),
            to: new \DateTimeImmutable(),
            statusCounts: ['failed' => 1, 'completed_with_warnings' => 1],
            workflowCounts: [],
            erroredRuns: [['runId' => 'run-f', 'workflow' => 'contacts', 'status' => 'failed', 'createdAt' => new \DateTimeImmutable(), 'error' => 'x', 'steps' => [
                $step('failed', [['name' => 'Companies present', 'subject' => 'Companies', 'expected' => '12', 'actual' => '10']]),
                $step('failed', [], true),
            ]]],
            warningRuns: [['runId' => 'run-w', 'workflow' => 'contacts', 'status' => 'completed_with_warnings', 'createdAt' => new \DateTimeImmutable(), 'warningCount' => 1, 'steps' => [
                $step('completed_with_warnings', [['name' => 'Main role set', 'subject' => null, 'expected' => '4', 'actual' => '3']]),
            ]]],
            processedCount: 2,
            successCount: 2,
            errorCount: 0,
            averageDurationMs: 10,
            maxDurationMs: 10,
        );

        foreach (['html', 'txt'] as $format) {
            $output = $this->twig(admin: false)->render('@Fluxx/email/daily_workflow_recap.'.$format.'.twig', ['recap' => $recap]);

            self::assertStringContainsString('Companies present', $output, $format);
            self::assertStringContainsString('Main role set', $output, $format);
            self::assertStringContainsString('The check report stored on this step could not be read.', $output, $format);
        }
    }

    #[Test]
    public function runActionsOnTheRunPageAreReservedToAdmins(): void
    {
        foreach (['failed', 'running'] as $status) {
            $context = ['run' => $this->runView($status)];

            self::assertStringContainsString('method="post"', $this->twig(admin: true)->render('@Fluxx/workflow/run_show.html.twig', $context));
            self::assertStringNotContainsString('method="post"', $this->twig(admin: false)->render('@Fluxx/workflow/run_show.html.twig', $context));
        }
    }

    #[Test]
    public function anotherProductsSectionOfTheRunIsATabDrawnWithTheSuitesComponents(): void
    {
        $section = new ObjectSection('Partner calls', Tone::Warning, 1166, [new SectionCard('hubspot', null, [new SectionFact('Held', '12', Tone::Warning)])], null, '/signalbox/sends?work=fluxx:run:run-1', 'All 1 166 sends in Signalbox');
        $context = ['run' => $this->runView('running') + ['cause' => 'tollbooth:call:01JD'], 'sections' => ['signalbox' => $section]];

        $execution = $this->twig(admin: false)->render('@Fluxx/workflow/run_show.html.twig', $context);
        self::assertStringContainsString('tab=section-signalbox"><span class="sy-product-mark" data-mark="signalbox"', $execution, 'the tab, with the product\'s mark');
        self::assertStringContainsString("Partner calls <span class=\"sy-count warning\">1\u{202F}166</span>", $execution);
        self::assertStringNotContainsString('All 1 166 sends in Signalbox', $execution, 'the section waits for its tab');
        self::assertStringContainsString('<span class="sy-product" data-object="tollbooth:call:01JD">', $execution, 'what started the run, with its product\'s mark');

        $tab = $this->twig(admin: false)->render('@Fluxx/workflow/run_show.html.twig', $context + ['active_section' => 'signalbox']);
        self::assertStringContainsString('tab=section-signalbox" aria-current="page"', $tab);
        self::assertStringContainsString('<div class="v warning">12</div>', $tab);
        self::assertStringContainsString('<a href="/signalbox/sends?work=fluxx:run:run-1">All 1 166 sends in Signalbox →</a>', $tab);

        $gone = $this->twig(admin: false)->render('@Fluxx/workflow/run_show.html.twig', ['run' => $this->runView('running') + ['isActive' => true], 'sections' => [], 'active_section' => 'signalbox']);
        self::assertStringContainsString('This product has nothing to show for this run right now.', $gone, 'a product that failed this time leaves its tab, not the run\'s steps');
        self::assertStringContainsString('data-refresh="standard"', $gone, 'another product\'s tab refreshes every 5 seconds');
    }

    #[Test]
    public function onlyAnActiveRunRefreshesOnItsOwn(): void
    {
        $twig = $this->twig(admin: false);
        $active = $twig->render('@Fluxx/workflow/run_show.html.twig', ['run' => $this->runView('running') + ['isActive' => true]]);
        $finished = $twig->render('@Fluxx/workflow/run_show.html.twig', ['run' => $this->runView('completed') + ['isActive' => false]]);

        self::assertStringContainsString('data-refresh="follow"', $active);
        self::assertStringContainsString('run-detail', $active);
        self::assertStringNotContainsString('data-refresh=', $finished);
        self::assertStringNotContainsString('run-detail.js', $finished);
    }

    #[Test]
    public function theRunPageShowsItsParametersAndTheRunsThatRelaunchedIt(): void
    {
        $html = $this->twig(admin: false)->render('@Fluxx/workflow/run_show.html.twig', ['run' => $this->runView('failed') + [
            'parametersJson' => '{"siret": "<123>"}',
            'relaunches' => [['runId' => 'run-2', 'status' => 'running', 'createdAt' => new \DateTimeImmutable()]],
        ]]);

        self::assertStringContainsString('&lt;123&gt;', $html);
        self::assertStringContainsString('Relaunched as', $html);
        self::assertStringContainsString('run-2', $html);
        self::assertStringContainsString('sy-badge running', $html);
    }

    #[Test]
    public function aFinishedRunWithoutParametersOrRelaunchShowsNeither(): void
    {
        $html = $this->twig(admin: false)->render('@Fluxx/workflow/run_show.html.twig', ['run' => $this->runView('completed')]);

        self::assertStringNotContainsString('Launch parameters', $html);
        self::assertStringNotContainsString('Relaunched as', $html);
    }

    #[Test]
    public function reportTabHiddenWithoutReport(): void
    {
        $html = $this->twig(admin: true)->render('@Fluxx/workflow/run_show.html.twig', [
            'run' => $this->runView('completed') + ['activeTab' => 'report'],
        ]);

        self::assertStringNotContainsString('fx-run-tabs', $html);
        self::assertStringNotContainsString('data-report-tabs', $html);
        self::assertStringContainsString('data-run-detail-content', $html);
    }

    #[Test]
    public function theReportTabShowsTheStoredReportEscaped(): void
    {
        $run = $this->runView('completed') + ['hasReport' => true, 'report' => $this->reportView()];
        $twig = $this->twig(admin: false);

        $report = $twig->render('@Fluxx/workflow/run_show.html.twig', ['run' => $run + ['activeTab' => 'report']]);
        $execution = $twig->render('@Fluxx/workflow/run_show.html.twig', ['run' => $run + ['activeTab' => 'execution']]);

        self::assertStringContainsString('fx-run-tabs', $report);
        self::assertStringContainsString('Run report', $report);
        self::assertSame(5 + 3, substr_count($report, '<div class="sy-stat">'), 'five indicators and three performance cards');
        self::assertStringContainsString('Unresolved owners', $report);
        self::assertStringContainsString('Contacts ↔ Companies', $report);
        self::assertStringContainsString('6 900', $report);
        self::assertStringContainsString('&lt;b&gt;x&lt;/b&gt;', $report);
        self::assertStringNotContainsString('<b>x</b>', $report);
        self::assertStringContainsString('Companies present', $report);
        self::assertStringContainsString('Source unreachable', $report);
        self::assertStringContainsString('is-critical', $report);
        self::assertStringContainsString('2 other step(s) under one minute.', $report);
        self::assertStringNotContainsString('data-run-detail-content', $report);
        self::assertStringContainsString('data-report-tabs', $report);
        foreach (['overview', 'objects', 'links', 'checks', 'anomalies', 'performance', 'section-1', 'section-2'] as $panel) {
            self::assertStringContainsString('id="report-'.$panel.'" data-report-panel', $report);
        }
        self::assertStringContainsString('href="#report-check-0"', $report);
        self::assertStringContainsString('id="report-check-0"', $report);
        self::assertStringContainsString('Fewer companies than in Efficy.', $report);

        self::assertStringContainsString('fx-run-tabs', $execution);
        self::assertStringContainsString('data-run-detail-content', $execution);
        self::assertStringNotContainsString('Unresolved owners', $execution);
    }

    #[Test]
    public function anUnreadableReportOffersTheRebuildOnlyToAdmins(): void
    {
        $context = ['run' => $this->runView('completed') + ['hasReport' => true, 'report' => null, 'activeTab' => 'report', 'reportRebuildable' => true]];

        $admin = $this->twig(admin: true, locale: 'fr')->render('@Fluxx/workflow/run_show.html.twig', $context);
        $user = $this->twig(admin: false, locale: 'fr')->render('@Fluxx/workflow/run_show.html.twig', $context);
        $unavailable = static fn (string $html): string => substr($html, (int) strpos($html, 'fx-report-unavailable'));

        self::assertStringContainsString('Reconstruisez-le', $admin);
        self::assertStringContainsString('fluxx_workflow_run_report_rebuild', $unavailable($admin));
        self::assertStringContainsString('fx-report-unavailable', $user);
        self::assertStringNotContainsString('Reconstruisez-le', $user);
        self::assertStringContainsString('fluxx:run:report run-1', $user);
        self::assertStringNotContainsString('fluxx_workflow_run_report_rebuild', $user);

        $notRebuildable = $this->twig(admin: true, locale: 'fr')->render('@Fluxx/workflow/run_show.html.twig', [
            'run' => ['reportRebuildable' => false] + $context['run'],
        ]);
        self::assertStringContainsString('Le rapport enregistré est illisible', $notRebuildable);
        self::assertStringNotContainsString('Un administrateur peut', $notRebuildable);
        self::assertStringNotContainsString('fluxx_workflow_run_report_rebuild', $notRebuildable);
    }

    #[Test]
    public function theReportRebuildButtonIsReservedToAdminsOnCompletedRuns(): void
    {
        foreach (['completed' => true, 'completed_with_warnings' => true, 'payloads_pruned' => true, 'failed' => false, 'running' => false] as $status => $rebuildable) {
            $context = ['run' => $this->runView($status) + ['reportRebuildable' => $rebuildable]];

            self::assertSame($rebuildable, str_contains($this->twig(admin: true)->render('@Fluxx/workflow/run_show.html.twig', $context), 'fluxx_workflow_run_report_rebuild'), $status);
            self::assertStringNotContainsString('fluxx_workflow_run_report_rebuild', $this->twig(admin: false)->render('@Fluxx/workflow/run_show.html.twig', $context));
        }
    }

    #[Test]
    public function theActionsColumnOfTheRunCatalogIsReservedToAdmins(): void
    {
        $context = [
            'runPage' => ['items' => [$this->runView('failed')], 'totalPages' => 1],
            'executionFilters' => ['searchQuery' => '', 'workflowCode' => '', 'status' => '', 'errorPresence' => '', 'dateFrom' => null, 'dateTo' => null, 'hasActiveFilters' => false],
        ];

        $admin = $this->twig(admin: true)->render('@Fluxx/runs/_run_catalog_content.html.twig', $context);
        $user = $this->twig(admin: false)->render('@Fluxx/runs/_run_catalog_content.html.twig', $context);

        self::assertStringContainsString('class="r fx-actions"', $admin);
        self::assertStringContainsString('method="post"', $admin);
        self::assertStringNotContainsString('fx-actions', $user);
        self::assertStringNotContainsString('method="post"', $user);
        self::assertSame(7, substr_count($admin, 'role="columnheader"'));
        self::assertSame(6, substr_count($user, 'role="columnheader"'));
        self::assertStringContainsString(' 140px; --min: 990px', $admin);
        self::assertStringContainsString('1.2fr); --min: 850px', $user);
    }

    #[Test]
    public function theActionsColumnOfTheExecutionsTabIsReservedToAdmins(): void
    {
        $context = [
            'workflow' => [
                'code' => 'contacts',
                'executionPage' => ['items' => [$this->runView('failed')], 'totalPages' => 1],
                'statistics' => ['selectedRange' => 'week'],
            ],
            'executionFilters' => ['searchQuery' => '', 'status' => '', 'errorPresence' => '', 'dateFrom' => null, 'dateTo' => null, 'hasActiveFilters' => false],
        ];

        $admin = $this->twig(admin: true)->render('@Fluxx/workflow/_tab_executions.html.twig', $context);
        $user = $this->twig(admin: false)->render('@Fluxx/workflow/_tab_executions.html.twig', $context);

        self::assertStringContainsString('fx-actions', $admin);
        self::assertStringContainsString('fluxx_workflow_run_relaunch', $admin);
        self::assertStringNotContainsString('fx-actions', $user);
        self::assertStringNotContainsString('fluxx_workflow_run_relaunch', $user);
        self::assertStringContainsString('data-confirm="Relaunch this whole run from the start?"', $admin);
    }

    #[Test]
    public function aStepTheRunNeverReachedIsNotLinkedInTheExecutionsTab(): void
    {
        $step = static fn (string $code, string $status, bool $hasRun): WorkflowExecutionStepOverview => new WorkflowExecutionStepOverview(
            type: 'write',
            typeLabel: 'Write',
            typeTone: 'write',
            typeToneStyle: null,
            code: $code,
            name: ucfirst($code),
            status: $status,
            processedCount: 0,
            successCount: 0,
            errorCount: 0,
            durationMs: null,
            memoryPeakBytes: null,
            idempotenceKey: null,
            deduplicationStatus: 'none',
            deduplicatedFromRunId: null,
            hasRun: $hasRun,
        );
        $node = static fn (string $code, int $column): array => ['step' => ['code' => $code], 'columnStart' => $column, 'columnSpan' => 1, 'rowStart' => 1, 'rowSpan' => 1];
        $context = [
            'workflow' => [
                'code' => 'contacts',
                'graphColumnCount' => 2,
                'graphRowCount' => 1,
                'graphViewBox' => '0 0 2 1',
                'graphEdges' => [],
                'stepRows' => [
                    ['layout' => 'single', 'isBranchSplit' => false, 'isMerge' => false, 'connectsToMergeNext' => false, 'nodes' => [$node('read', 1)]],
                    ['layout' => 'single', 'isBranchSplit' => false, 'isMerge' => false, 'connectsToMergeNext' => false, 'nodes' => [$node('write', 2)]],
                ],
                'executionPage' => ['items' => [['synchronous' => false, 'stepMap' => [
                    'read' => $step('read', 'failed', true),
                    'write' => $step('write', 'pending', false),
                ]] + $this->runView('failed')], 'totalPages' => 1],
                'statistics' => ['selectedRange' => 'week'],
            ],
            'executionFilters' => ['searchQuery' => '', 'status' => '', 'errorPresence' => '', 'dateFrom' => null, 'dateTo' => null, 'hasActiveFilters' => false],
        ];

        $html = $this->twig(admin: false)->render('@Fluxx/workflow/_tab_executions.html.twig', $context);

        self::assertSame(1, substr_count($html, 'fluxx_workflow_step_run_show'));
        self::assertMatchesRegularExpression('/<a href="[^"]*fluxx_workflow_step_run_show[^"]*read[^"]*" class="fx-node fx-tone-write"/', $html);
        self::assertMatchesRegularExpression('/<div class="fx-node fx-tone-write is-not-run"/', $html);
        self::assertStringContainsString('Write', $html);
    }

    #[Test]
    public function anEmptyStatisticsPageKeepsItsFilterAndItsPeriodLinks(): void
    {
        $html = $this->twig(admin: true)->render('@Fluxx/statistics/index.html.twig', [
            'globalStatistics' => new WorkflowStatisticsView(
                selectedRange: 'week',
                ranges: [new WorkflowStatisticsRangeView('week', 'statistics_index.range_week', true), new WorkflowStatisticsRangeView('year', 'statistics_index.range_year', false)],
                points: [],
                metrics: [],
                stepMetrics: [],
                executionTotal: 0,
                errorTotal: 0,
                maxValue: 1,
                yAxisTicks: [1, 0],
                workflowCode: 'contacts',
            ),
            'workflowChoices' => [new WorkflowChoiceView('contacts', 'Contacts'), new WorkflowChoiceView('orders', 'Orders')],
        ]);

        self::assertStringContainsString('fluxx_statistics_index?workflow=contacts&amp;range=year', $html);
        self::assertStringContainsString('name="range" value="week"', $html);
        self::assertMatchesRegularExpression('/value="contacts" selected/', $html);
        self::assertDoesNotMatchRegularExpression('/value="orders" selected/', $html);
        self::assertStringContainsString('class="sy-empty"', $html);
    }

    #[Test]
    public function theChartPlacesItsTicksOnTheScaleOfTheBarsAndDrawsNothingForAnEmptyDay(): void
    {
        $html = $this->twig(admin: true)->render('@Fluxx/_statistics_chart.html.twig', [
            'statistics' => new WorkflowStatisticsView(
                selectedRange: 'week',
                ranges: [],
                points: [
                    new WorkflowStatisticsPointView(new TranslatableMessage('statistics_chart.month_nov', [], 'fluxx'), new TranslatableMessage('statistics_chart.weekday_mon', [], 'fluxx'), 8, 2, 100.0, 25.0),
                    new WorkflowStatisticsPointView(new TranslatableMessage('statistics_chart.month_nov', [], 'fluxx'), null, 0, 0, 0.0, 0.0),
                ],
                metrics: [],
                stepMetrics: [],
                executionTotal: 8,
                errorTotal: 2,
                maxValue: 8,
                yAxisTicks: [8, 4, 0],
            ),
            'range_route' => 'fluxx_statistics_index',
            'range_params' => [],
        ]);

        // 8 executions on a scale of 8 fill the 144 px plot (6 to 150): 6 without errors on top of 2 errors.
        self::assertSame(1, substr_count($html, 'class="b-ok"'));
        self::assertSame(1, substr_count($html, 'class="b-bad"'));
        self::assertStringContainsString('class="b-ok" x="3.75%" y="6" width="42.5%" height="108"', $html);
        self::assertStringContainsString('class="b-bad" x="3.75%" y="114" width="42.5%" height="36"', $html);
        self::assertSame(1, substr_count($html, 'text-anchor="middle"'));
        self::assertStringContainsString('y="9" text-anchor="end">8</text>', $html);
        self::assertStringContainsString('y="81" text-anchor="end">4</text>', $html);
        self::assertStringContainsString('y="153" text-anchor="end">0</text>', $html);
        self::assertSame(3, substr_count($html, '<line '));
    }

    #[Test]
    public function theHomePageNamesTheFailuresAndOnlyLinks(): void
    {
        $html = $this->twig(admin: false)->render('@Fluxx/home/index.html.twig', [
            'status' => HomeStatusView::of([
                new HomeProblemView('Stock feed', 'read_feed: the file is empty', new \DateTimeImmutable('today 14:17'), '/fluxx/workflows/stock_feed/runs/r2'),
                new HomeProblemView('Catalog sync', null, new \DateTimeImmutable('today 14:02'), '/fluxx/workflows/catalog_sync/runs/r1'),
            ], new DayPulse(new \DateTimeImmutable('today 14:30'), [9 => 1200, 14 => 40], [14 => 2]), 2, 2, []),
        ]);

        self::assertStringContainsString('<h1 class="bad">Two failures.</h1>', $html);
        self::assertStringContainsString("Since 14:02. 1\u{202F}240 runs today, 2 going on.", $html, 'The oldest failure tells since when.');
        self::assertStringContainsString('<a class="sy-feed-row" href="/fluxx/workflows/catalog_sync/runs/r1"><span class="sy-dot bad" aria-hidden="true"></span><span><b>Catalog sync</b></span><time', $html);
        self::assertStringContainsString('<span class="what" title="read_feed: the file is empty">read_feed: the file is empty</span>', $html);
        self::assertStringContainsString('See the 2 failures →', $html);
        self::assertStringContainsString("peak 1\u{202F}200 at 09:00", $html);
        self::assertStringContainsString('aria-label="1240 runs since midnight, 2 failed."', $html);
        self::assertStringContainsString('No run in the past week.', $html);
        self::assertSame(3, substr_count($html, 'data-refresh-region="home-'), 'The live indicator stays out of what it refreshes.');
        self::assertStringNotContainsString('sy-kpi', $html, 'No figures grid on the home page.');
        self::assertStringNotContainsString('<form', $html, 'Nothing is done from the home page.');
        self::assertSame(1, substr_count($html, '<button'), 'The only button pauses the live indicator.');
    }

    #[Test]
    public function aLongSystemNameInTheWorkflowsListKeepsItsFullNameInItsTitle(): void
    {
        $producer = 'BRGM, ministère de la Transition écologique (Géorisques)';
        $html = $this->twig(admin: false)->render('@Fluxx/workflow/index.html.twig', [
            'workflowPage' => new WorkflowCatalogPage([new WorkflowOverview('import_clay', 'Clay zones', $producer, 'Datacenter', null, 0, 0, null, category: 'Imports')], 1, 25, 1, 1),
            'searchQuery' => '',
        ]);

        // The stylesheet cuts the chip short (.fx-workflows .sy-chip); the title keeps what it hides.
        self::assertStringContainsString('<span class="sy-chip" title="BRGM, ministère de la Transition écologique (Géorisques)">BRGM, ministère de la Transition écologique (Géorisques)</span>', $html);
        self::assertStringContainsString('<span class="sy-chip" title="Datacenter">Datacenter</span>', $html);
    }

    #[Test]
    public function theHomePageIsCalmAndTellsWhatGoesOn(): void
    {
        $html = $this->twig(admin: false)->render('@Fluxx/home/index.html.twig', [
            'status' => HomeStatusView::of([], new DayPulse(new \DateTimeImmutable('today 14:30'), [10 => 1], [10 => 1]), 3, 1, [
                new HomeRowView('Price lists import', 'Running · 2m 05s', new \DateTimeImmutable('today 14:28'), '/fluxx/workflows/price_lists_import/runs/r9', 'running'),
                new HomeRowView('Stock feed', 'Completed', new \DateTimeImmutable('today 14:20'), '/fluxx/workflows/stock_feed/runs/r8', 'ok'),
            ]),
        ]);

        self::assertStringContainsString('<h1>All good.</h1>', $html);
        self::assertStringContainsString('No workflow is failing. One run today, one going on.', $html);
        self::assertStringContainsString('Nothing to handle. Today&#039;s failure was followed by a success.', $html);
        self::assertStringContainsString('<a class="sy-feed-row" href="/fluxx/workflows/price_lists_import/runs/r9"><span class="sy-dot running" aria-hidden="true"></span><span><b>Price lists import</b><span class="what">Running · 2m 05s</span></span><time', $html);
        self::assertStringContainsString('>14:20</time>', $html);
    }

    #[Test]
    public function theConfigurationPageKeepsBothFormsAndHidesTheInactiveTab(): void
    {
        $html = $this->twig(admin: true)->render('@Fluxx/configuration/index.html.twig', [
            'activeTab' => 'daily_recap',
            'runtimeSettings' => ['staleLockTimeoutSeconds' => 1800, 'workerHeartbeatTimeoutSeconds' => 120, 'healthWarningThresholdSeconds' => 60, 'healthCriticalThresholdSeconds' => 300, 'maxGlobalRetries' => 10],
            'dailyRecapSettings' => ['enabled' => false, 'sendEmptyReport' => true, 'recipients' => ['ops@example.com', 'dev@example.com'], 'sender' => 'fluxx@example.com', 'subjectPrefix' => '[Fluxx]', 'timezone' => 'Europe/Paris'],
        ]);

        self::assertSame(2, substr_count($html, '<form method="post"'));
        self::assertStringContainsString('id="configuration-runtime" class="sy-panel" role="tabpanel" aria-labelledby="configuration-runtime-title" hidden>', $html);
        self::assertStringContainsString('id="configuration-daily-recap" class="sy-panel" role="tabpanel" aria-labelledby="configuration-daily-recap-title">', $html);
        self::assertStringContainsString('fluxx_configuration_index?tab=daily_recap" aria-controls="configuration-daily-recap" aria-selected="true"', $html);
        self::assertStringContainsString('name="stale_lock_timeout_seconds" value="1800" min="1" max="86400"', $html);
        self::assertStringContainsString('name="max_global_retries" value="10" min="0" max="100"', $html);
        self::assertStringContainsString('name="enabled" value="1"><span class="knob">', $html);
        self::assertStringContainsString('name="send_empty_report" value="1" checked>', $html);
        self::assertStringContainsString(">ops@example.com\ndev@example.com</textarea>", $html);
        self::assertSame(2, substr_count($html, 'name="_token" value="token"'));
    }

    #[Test]
    public function theRuntimeSkeletonGivesTheMonitorItsTargetsLabelsAndMaintenanceForms(): void
    {
        $html = $this->twig(admin: true)->render('@Fluxx/runtime/index.html.twig');

        foreach (['prune_workers', 'purge_dead_consumers', 'reclaim_pending', 'release_stale_locks', 'finish_orphan_runs'] as $action) {
            self::assertStringContainsString('<input type="hidden" name="action" value="'.$action.'">', $html);
        }
        self::assertSame(5, substr_count($html, '<input type="hidden" name="_redirect" value="fluxx_runtime_index">'));
        self::assertSame(5, substr_count($html, '<form method="post" action="fluxx_runtime_self_heal" data-confirm="'));
        self::assertStringContainsString('data-confirm="Release the workflow locks whose heartbeat is older than 2 minutes? Runs waiting on them will start."', $html);

        foreach (['data-runtime-summary', 'data-runtime-queue', 'data-runtime-ratelimit-section', 'data-runtime-ratelimit', 'data-runtime-locks', 'data-runtime-workers', 'data-runtime-messages', 'data-runtime-error', 'data-refresh="standard"', ' data-refresh-now', 'data-refresh-toggle'] as $target) {
            self::assertStringContainsString($target, $html);
        }
        self::assertStringContainsString('data-runtime-lock-release-url="fluxx_runtime_lock_release?runId=__RUN_ID__"', $html);
        self::assertStringContainsString('data-runtime-label-release-lock-confirm="Release the active lock for this run? Downstream runs blocked by it will be able to proceed."', $html);
        self::assertStringContainsString('data-runtime-label-message-delivery="Delivery"', $html);
    }

    #[Test]
    public function theRunCatalogSearchesAndFiltersThroughASingleForm(): void
    {
        $html = $this->twig(admin: true)->render('@Fluxx/runs/index.html.twig', [
            'runPage' => ['items' => [], 'totalPages' => 1],
            'executionFilters' => ['searchQuery' => 'contacts', 'status' => 'failed', 'errorPresence' => 'all', 'hasActiveFilters' => true],
            'workflowChoices' => [],
        ]);

        self::assertSame(1, substr_count($html, '<form'));
        self::assertSame(1, substr_count($html, 'type="submit"'));

        foreach (['q', 'workflow', 'status', 'errors', 'from', 'to'] as $field) {
            self::assertStringContainsString('name="'.$field.'"', $html);
        }

        self::assertStringContainsString('value="contacts"', $html);
        self::assertMatchesRegularExpression('/value="failed"\s+selected/', $html);
    }

    #[Test]
    public function theRunCountIsPartOfTheRefreshedContent(): void
    {
        $html = $this->twig(admin: true)->render('@Fluxx/runs/_run_catalog_content.html.twig', [
            'runPage' => ['items' => [$this->runView('failed')], 'totalPages' => 1, 'firstItemNumber' => 1, 'lastItemNumber' => 1, 'totalItems' => 1],
            'executionFilters' => ['hasActiveFilters' => false],
        ]);

        self::assertMatchesRegularExpression('#<div class="sy-foot">\s*<span>Showing 1-1 of 1 runs</span>#', $html);
    }

    #[Test]
    public function flashesAreTranslated(): void
    {
        $html = $this->twig(admin: true, locale: 'fr_FR', flashes: [
            'success' => [new TranslatableMessage('flash.run_cancelled', ['%runId%' => 'abc'], 'fluxx')],
            'error' => ['An untranslated service error'],
        ])->render('@Fluxx/base.html.twig');

        self::assertStringContainsString('Exécution abc annulée.', $html);
        self::assertStringContainsString('An untranslated service error', $html);
    }

    #[Test]
    public function assetUrlsCarryTheComputedVersion(): void
    {
        $version = (new AssetVersion())->current();
        $html = $this->twig(admin: true)->render('@Fluxx/base.html.twig');

        self::assertStringContainsString('fluxx_workflow_stylesheet?v='.$version, $html);
        self::assertStringContainsString('fluxx_favicon_asset?v='.$version, $html);
    }

    /**
     * @return iterable<string, array{string, string, array<string, mixed>}>
     */
    public static function livePages(): iterable
    {
        yield 'active runs' => ['@Fluxx/runs/active.html.twig', 'data-refresh-toggle', []];
        yield 'run catalog' => ['@Fluxx/runs/index.html.twig', 'data-refresh-toggle', [
            'runPage' => ['items' => [], 'totalPages' => 1],
            'executionFilters' => ['hasActiveFilters' => false],
            'workflowChoices' => [],
        ]];
        yield 'runtime' => ['@Fluxx/runtime/index.html.twig', 'data-refresh-toggle', []];
        yield 'workflow' => ['@Fluxx/workflow/show.html.twig', 'data-refresh-toggle', [
            'workflow' => ['code' => 'contacts', 'name' => 'Contacts', 'executionCount' => 0, 'errorCount' => 0],
        ]];
    }

    /**
     * @param array<string, mixed> $context
     */
    #[Test]
    #[DataProvider('livePages')]
    public function livePollingControlsSitInThePageHeader(string $template, string $toggle, array $context): void
    {
        $html = $this->twig(admin: true)->render($template, $context);
        $header = substr($html, (int) strpos($html, '<header'), (int) strpos($html, '</header>') - (int) strpos($html, '<header'));

        self::assertSame(1, substr_count($html, $toggle));
        self::assertStringContainsString($toggle, $header);
    }

    /**
     * The asset route, so that sy_icon() and sy_asset() can build their URLs.
     */
    private static function uiRoutes(): RouteCollection
    {
        $routes = new RouteCollection();
        AssetRoutes::add($routes, '/switchyard');

        return $routes;
    }

    /**
     * @param array<string, list<mixed>> $flashes
     */
    private function twig(bool $admin, string $locale = 'en', array $flashes = []): Environment
    {
        $fluxx = new FilesystemLoader();
        $fluxx->addPath(self::TEMPLATES, 'Fluxx');
        $fluxx->addPath(__DIR__.'/../../vendor/sevj/switchyard-ui/templates', 'SwitchyardUi');
        $loader = new ChainLoader([$fluxx, new ArrayLoader([
            '@SwitchyardKit/shell.html.twig' => '<!doctype html><title>{% block title %}{% endblock %}</title>{% block head %}{% endblock %}{% block stylesheets %}{% endblock %}<main class="sy-main">{% block body %}{% endblock %}</main>',
        ])]);

        $translator = new Translator(str_starts_with($locale, 'fr') ? 'fr' : 'en');
        $translator->addLoader('yaml', new YamlFileLoader());
        $translator->addResource('yaml', __DIR__.'/../../translations/fluxx.en.yaml', 'en', 'fluxx');
        $translator->addResource('yaml', __DIR__.'/../../translations/fluxx.fr.yaml', 'fr', 'fluxx');

        $twig = new Environment($loader, ['strict_variables' => false, 'autoescape' => 'html']);
        $twig->addExtension(new TranslationExtension($translator));
        $twig->addExtension(new DurationExtension());
        $twig->addExtension(new AssetExtension(new AssetVersion()));
        $twig->addExtension(new UiExtension(new AssetPackages(['ui' => __DIR__.'/../../vendor/sevj/switchyard-ui/public']), new UrlGenerator(self::uiRoutes(), new RequestContext())));
        $twig->addExtension(new ReferenceExtension());
        $twig->addFunction(new TwigFunction('path', static function (string $route, array $parameters = []): string {
            $query = isset($parameters['v']) ? ['v' => $parameters['v']] : $parameters;

            return $route.([] !== $query ? '?'.http_build_query($query) : '');
        }));
        $twig->addFunction(new TwigFunction('csrf_token', static fn (string $id): string => 'token'));
        $twig->addFunction(new TwigFunction('is_granted', static fn (string $role): bool => $admin));
        // switchyard-kit's: the alerting product's address of a new rule, here only for an admin.
        // switchyard-kit's links: the tracks of an object and the chips of a step.
        $twig->addFunction(new TwigFunction('sy_links', static fn (string $reference, array $others = []): string => '<section data-links="'.$reference.'"></section>', ['is_safe' => ['html']]));
        $twig->addFunction(new TwigFunction('sy_link_to', static fn (string $end): string => '<a class="sy-chip" data-end="'.$end.'"></a>', ['is_safe' => ['html']]));
        $twig->addFunction(new TwigFunction('sy_class_links', static fn (string $class): array => []));
        $twig->addFunction(new TwigFunction('sy_caused', static fn (string|array $causes): string => '<section data-caused="'.(\is_string($causes) ? $causes : 'several').'"></section>', ['is_safe' => ['html']]));
        $twig->addFunction(new TwigFunction('sy_alert_rule_url', static fn (string $type, array $attributes = []): ?string => $admin ? '/flagman/rules/new?'.http_build_query(['type' => $type, 'filters' => $attributes]) : null));
        // switchyard-kit's: a product's mark alone, in the theme's colors.
        $twig->addFunction(new TwigFunction('sy_mark', static fn (string $id, int $size = 16): string => \sprintf('<span class="sy-product-mark" data-mark="%s" style="--mark: %dpx"></span>', $id, $size), ['is_safe' => ['html']]));
        // switchyard-kit's: a product's mark before its name, another product's object, the products a sentence names.
        $twig->addFunction(new TwigFunction('sy_product', static fn (string $id, int $size = 16, bool $named = false): string => \sprintf('<span class="sy-product" data-product="%1$s">%1$s</span>', htmlspecialchars($id)), ['is_safe' => ['html']]));
        $twig->addFunction(new TwigFunction('sy_object', static fn (?string $reference): string => \sprintf('<span class="sy-product" data-object="%s"></span>', htmlspecialchars((string) $reference)), ['is_safe' => ['html']]));
        $twig->addFilter(new TwigFilter('sy_products', static fn (string $text): string => $text, ['pre_escape' => 'html', 'is_safe' => ['html']]));
        $twig->addGlobal('app', [
            'request' => [
                'locale' => $locale,
                'attributes' => new class {
                    public function get(string $key): string
                    {
                        return 'fluxx_run_index';
                    }
                },
                'query' => new class {
                    public function get(string $key, ?string $default = null): ?string
                    {
                        return $default;
                    }

                    /**
                     * @return array<string, string>
                     */
                    public function all(): array
                    {
                        return [];
                    }
                },
            ],
            'flashes' => $flashes,
            'user' => null,
        ]);

        return $twig;
    }

    /**
     * @return array<string, mixed>
     */
    private function stepRun(string $workflowStatus, bool $canRelaunch): array
    {
        return [
            'workflowCode' => 'contacts',
            'workflowName' => 'Contacts',
            'runId' => 'run-1',
            'workflowStatus' => $workflowStatus,
            'canRelaunch' => $canRelaunch,
            'stepCode' => 'write',
            'stepName' => 'Write',
            'stepStatus' => 'completed',
            'deduplicationStatus' => 'none',
            'createdAt' => new \DateTimeImmutable(),
            'metadata' => [],
            'inputPayloads' => [],
            'outputPayloads' => [],
        ];
    }

    private function reportView(): RunReportView
    {
        $step = static fn (string $code, int $durationMs, float $left): RunTimelineStepView => new RunTimelineStepView(
            $code, ucfirst($code), 'completed', 'neutral', null, 1, new \DateTimeImmutable('2026-11-17 08:00:00'), null, $durationMs, $left, 40.0, false,
        );

        return RunReportView::fromStored(
            new WorkflowRunReport(new WorkflowRun('run-1', 'efficy_sync', 'src', 'tgt', 'manual'), 1, RunReportContent::sample()),
            new RunTimelineView(new \DateTimeImmutable('2026-11-17 08:00:00'), new \DateTimeImmutable('2026-11-17 08:01:41'), 101000, false, true, [
                $step('read', 10000, 0.0),
                $step('write', 90000, 10.0),
                $step('verify', 5000, 10.0),
            ]),
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function runView(string $status): array
    {
        return [
            'runId' => 'run-1',
            'workflowCode' => 'contacts',
            'workflowName' => 'Contacts',
            'status' => $status,
            'trigger' => 'manual',
            'sourceSystem' => 'CSV',
            'targetSystem' => 'Hubspot',
            'createdAt' => new \DateTimeImmutable(),
            'steps' => [],
            'timeline' => null,
        ];
    }
}
