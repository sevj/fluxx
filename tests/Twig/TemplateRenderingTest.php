<?php

declare(strict_types=1);

namespace Fluxx\Tests\Twig;

use DateTimeImmutable;
use Fluxx\Reporting\DailyWorkflowRecap;
use Fluxx\Twig\AssetExtension;
use Fluxx\Workflow\Check\CheckOutcome;
use Fluxx\Workflow\Check\CheckResult;
use Fluxx\Workflow\Report\Severity;
use Fluxx\Twig\DurationExtension;
use Fluxx\Entity\WorkflowRun;
use Fluxx\Entity\WorkflowRunReport;
use Fluxx\Tests\Fixture\RunReportContent;
use Fluxx\Ui\AssetVersion;
use Fluxx\Ui\RunReportView;
use Fluxx\Ui\RunTimelineStepView;
use Fluxx\Ui\RunTimelineView;
use Fluxx\Ui\WorkflowChoiceView;
use Fluxx\Ui\WorkflowStatisticsPointView;
use Fluxx\Ui\WorkflowStatisticsRangeView;
use Fluxx\Ui\WorkflowStatisticsView;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\TranslatableMessage;
use Symfony\Component\Translation\Translator;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\Source;
use Twig\TwigFunction;

final class TemplateRenderingTest extends TestCase
{
    private const TEMPLATES = __DIR__ . '/../../templates';
    private const RELAUNCH_FORM = 'id="manual-operations"';
    private const RELAUNCH_LINK = 'href="#manual-operations"';

    #[Test]
    public function every_template_compiles(): void
    {
        $twig = $this->twig(admin: true);
        $templates = 0;

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(self::TEMPLATES, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            $name = '@Fluxx/' . substr($file->getPathname(), strlen(self::TEMPLATES) + 1);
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
    public function an_admin_gets_the_step_relaunch_form_only_when_it_would_be_accepted(string $status, bool $expected): void
    {
        $html = $this->twig(admin: true)->render('@Fluxx/workflow/step_run_show.html.twig', [
            'stepRun' => $this->stepRun($status, $expected),
        ]);

        self::assertSame($expected, str_contains($html, self::RELAUNCH_FORM));
        self::assertSame($expected, str_contains($html, self::RELAUNCH_LINK));
    }

    #[Test]
    public function an_inner_step_of_a_loop_relaunches_its_loop_from_its_batch(): void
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
    public function a_regular_user_gets_no_action_on_a_step(): void
    {
        $twig = $this->twig(admin: false);

        $finished = $twig->render('@Fluxx/workflow/step_run_show.html.twig', ['stepRun' => $this->stepRun('failed', true)]);
        $active = $twig->render('@Fluxx/workflow/step_run_show.html.twig', ['stepRun' => $this->stepRun('running', false)]);

        self::assertStringNotContainsString('manual-operations', $finished);
        self::assertStringNotContainsString('method="post"', $finished);
        self::assertStringNotContainsString('method="post"', $active);
    }

    #[Test]
    public function a_check_step_shows_its_controls(): void
    {
        $stepRun = $this->stepRun('failed', true) + ['checks' => [
            new CheckResult('Companies present', CheckOutcome::Deviation, '12', '10', ['k-1', 'k-2']),
            new CheckResult('Main role set', CheckOutcome::Ok, '4', '4'),
        ]];

        $html = $this->twig(admin: false)->render('@Fluxx/workflow/step_run_show.html.twig', ['stepRun' => $stepRun]);
        $plain = $this->twig(admin: false)->render('@Fluxx/workflow/step_run_show.html.twig', ['stepRun' => $this->stepRun('completed', true)]);

        self::assertStringContainsString('id="checks"', $html);
        self::assertStringContainsString('Companies present', $html);
        self::assertStringContainsString('status-badge-failed', $html);
        self::assertStringContainsString('k-2', $html);
        self::assertStringNotContainsString('id="checks"', $plain);
    }

    #[Test]
    public function an_unreadable_check_report_is_reported_on_the_step(): void
    {
        $html = $this->twig(admin: false)->render('@Fluxx/workflow/step_run_show.html.twig', [
            'stepRun' => $this->stepRun('failed', true) + ['checkReportUnreadable' => true],
        ]);

        self::assertStringContainsString('The stored check report could not be read.', $html);
    }

    #[Test]
    public function the_daily_recap_lists_check_deviations_of_failed_and_warning_runs(): void
    {
        $step = static fn (string $status, array $deviations, bool $unreadable = false): array => [
            'code' => 'verify', 'type' => 'check', 'status' => $status, 'processed' => 1, 'success' => 1, 'errors' => 0,
            'durationMs' => 10, 'memoryPeakBytes' => null, 'retries' => 0, 'startedAt' => null, 'finishedAt' => null,
            'error' => null, 'errorDetails' => [], 'checkDeviations' => $deviations, 'checkReportUnreadable' => $unreadable,
        ];
        $recap = new DailyWorkflowRecap(
            from: new DateTimeImmutable('-1 day'),
            to: new DateTimeImmutable(),
            statusCounts: ['failed' => 1, 'completed_with_warnings' => 1],
            workflowCounts: [],
            erroredRuns: [['runId' => 'run-f', 'workflow' => 'contacts', 'status' => 'failed', 'createdAt' => new DateTimeImmutable(), 'error' => 'x', 'steps' => [
                $step('failed', [['name' => 'Companies present', 'subject' => 'Companies', 'expected' => '12', 'actual' => '10']]),
                $step('failed', [], true),
            ]]],
            warningRuns: [['runId' => 'run-w', 'workflow' => 'contacts', 'status' => 'completed_with_warnings', 'createdAt' => new DateTimeImmutable(), 'warningCount' => 1, 'steps' => [
                $step('completed_with_warnings', [['name' => 'Main role set', 'subject' => null, 'expected' => '4', 'actual' => '3']]),
            ]]],
            processedCount: 2,
            successCount: 2,
            errorCount: 0,
            averageDurationMs: 10,
            maxDurationMs: 10,
        );

        foreach (['html', 'txt'] as $format) {
            $output = $this->twig(admin: false)->render('@Fluxx/email/daily_workflow_recap.' . $format . '.twig', ['recap' => $recap]);

            self::assertStringContainsString('Companies present', $output, $format);
            self::assertStringContainsString('Main role set', $output, $format);
            self::assertStringContainsString('The check report stored on this step could not be read.', $output, $format);
        }
    }

    #[Test]
    public function run_actions_on_the_run_page_are_reserved_to_admins(): void
    {
        foreach (['failed', 'running'] as $status) {
            $context = ['run' => $this->runView($status)];

            self::assertStringContainsString('method="post"', $this->twig(admin: true)->render('@Fluxx/workflow/run_show.html.twig', $context));
            self::assertStringNotContainsString('method="post"', $this->twig(admin: false)->render('@Fluxx/workflow/run_show.html.twig', $context));
        }
    }

    #[Test]
    public function only_an_active_run_refreshes_on_its_own(): void
    {
        $twig = $this->twig(admin: false);
        $active = $twig->render('@Fluxx/workflow/run_show.html.twig', ['run' => $this->runView('running') + ['isActive' => true]]);
        $finished = $twig->render('@Fluxx/workflow/run_show.html.twig', ['run' => $this->runView('completed') + ['isActive' => false]]);

        self::assertStringContainsString('data-run-detail-poll-toggle', $active);
        self::assertStringContainsString('run-detail', $active);
        self::assertStringNotContainsString('data-run-detail-poll-toggle', $finished);
        self::assertStringNotContainsString("run-detail.js", $finished);
    }

    #[Test]
    public function the_run_page_shows_its_parameters_and_the_runs_that_relaunched_it(): void
    {
        $html = $this->twig(admin: false)->render('@Fluxx/workflow/run_show.html.twig', ['run' => $this->runView('failed') + [
            'parametersJson' => '{"siret": "<123>"}',
            'relaunches' => [['runId' => 'run-2', 'status' => 'running', 'createdAt' => new DateTimeImmutable()]],
        ]]);

        self::assertStringContainsString('&lt;123&gt;', $html);
        self::assertStringContainsString('Relaunched as', $html);
        self::assertStringContainsString('run-2', $html);
        self::assertStringContainsString('status-badge-running', $html);
    }

    #[Test]
    public function a_finished_run_without_parameters_or_relaunch_shows_neither(): void
    {
        $html = $this->twig(admin: false)->render('@Fluxx/workflow/run_show.html.twig', ['run' => $this->runView('completed')]);

        self::assertStringNotContainsString('Launch parameters', $html);
        self::assertStringNotContainsString('Relaunched as', $html);
    }

    #[Test]
    public function report_tab_hidden_without_report(): void
    {
        $html = $this->twig(admin: true)->render('@Fluxx/workflow/run_show.html.twig', [
            'run' => $this->runView('completed') + ['activeTab' => 'report'],
        ]);

        self::assertStringNotContainsString('section-tabs', $html);
        self::assertStringNotContainsString('run-report', $html);
        self::assertStringContainsString('data-run-detail-content', $html);
    }

    #[Test]
    public function the_report_tab_shows_the_stored_report_escaped(): void
    {
        $run = $this->runView('completed') + ['hasReport' => true, 'report' => $this->reportView()];
        $twig = $this->twig(admin: false);

        $report = $twig->render('@Fluxx/workflow/run_show.html.twig', ['run' => $run + ['activeTab' => 'report']]);
        $execution = $twig->render('@Fluxx/workflow/run_show.html.twig', ['run' => $run + ['activeTab' => 'execution']]);

        self::assertStringContainsString('section-tabs', $report);
        self::assertStringContainsString('Run report', $report);
        self::assertSame(5 + 3, substr_count($report, 'statistics-summary-label'), 'five indicators and three performance cards');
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
            self::assertStringContainsString('id="report-' . $panel . '" data-report-panel', $report);
        }
        self::assertStringContainsString('href="#report-check-0"', $report);
        self::assertStringContainsString('id="report-check-0"', $report);
        self::assertStringContainsString('Fewer companies than in Efficy.', $report);

        self::assertStringContainsString('section-tabs', $execution);
        self::assertStringContainsString('data-run-detail-content', $execution);
        self::assertStringNotContainsString('Unresolved owners', $execution);
    }

    #[Test]
    public function an_unreadable_report_offers_the_rebuild_only_to_admins(): void
    {
        $context = ['run' => $this->runView('completed') + ['hasReport' => true, 'report' => null, 'activeTab' => 'report', 'reportRebuildable' => true]];

        $admin = $this->twig(admin: true, locale: 'fr')->render('@Fluxx/workflow/run_show.html.twig', $context);
        $user = $this->twig(admin: false, locale: 'fr')->render('@Fluxx/workflow/run_show.html.twig', $context);
        $unavailable = static fn (string $html): string => substr($html, (int) strpos($html, 'run-report-unavailable'));

        self::assertStringContainsString('Reconstruisez-le', $admin);
        self::assertStringContainsString('fluxx_workflow_run_report_rebuild', $unavailable($admin));
        self::assertStringContainsString('run-report-unavailable', $user);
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
    public function the_report_rebuild_button_is_reserved_to_admins_on_completed_runs(): void
    {
        foreach (['completed' => true, 'completed_with_warnings' => true, 'payloads_pruned' => true, 'failed' => false, 'running' => false] as $status => $rebuildable) {
            $context = ['run' => $this->runView($status) + ['reportRebuildable' => $rebuildable]];

            self::assertSame($rebuildable, str_contains($this->twig(admin: true)->render('@Fluxx/workflow/run_show.html.twig', $context), 'fluxx_workflow_run_report_rebuild'), $status);
            self::assertStringNotContainsString('fluxx_workflow_run_report_rebuild', $this->twig(admin: false)->render('@Fluxx/workflow/run_show.html.twig', $context));
        }
    }

    #[Test]
    public function the_actions_column_of_the_run_catalog_is_reserved_to_admins(): void
    {
        $context = [
            'runPage' => ['items' => [$this->runView('failed')], 'totalPages' => 1],
            'executionFilters' => ['searchQuery' => '', 'workflowCode' => '', 'status' => '', 'errorPresence' => '', 'dateFrom' => null, 'dateTo' => null, 'hasActiveFilters' => false],
        ];

        $admin = $this->twig(admin: true)->render('@Fluxx/runs/_run_catalog_content.html.twig', $context);
        $user = $this->twig(admin: false)->render('@Fluxx/runs/_run_catalog_content.html.twig', $context);

        self::assertStringContainsString('execution-cell-actions', $admin);
        self::assertStringContainsString('method="post"', $admin);
        self::assertStringNotContainsString('execution-cell-actions', $user);
        self::assertStringNotContainsString('method="post"', $user);
        self::assertSame(7, substr_count($admin, '<th>'));
        self::assertSame(6, substr_count($user, '<th>'));
        self::assertSame(7, substr_count($admin, '<col '));
        self::assertSame(6, substr_count($user, '<col '));
    }

    #[Test]
    public function the_actions_column_of_the_executions_tab_is_reserved_to_admins(): void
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

        self::assertStringContainsString('execution-cell-actions', $admin);
        self::assertStringContainsString('fluxx_workflow_run_relaunch', $admin);
        self::assertStringNotContainsString('execution-cell-actions', $user);
        self::assertStringNotContainsString('fluxx_workflow_run_relaunch', $user);
    }

    #[Test]
    public function an_empty_statistics_page_keeps_its_filter_and_its_period_links(): void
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
        self::assertStringContainsString('class="empty"', $html);
    }

    #[Test]
    public function the_chart_places_its_ticks_on_the_scale_of_the_bars_and_draws_nothing_for_an_empty_day(): void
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

        self::assertSame(1, substr_count($html, 'statistics-bar-executions'));
        self::assertSame(1, substr_count($html, 'statistics-bar-errors'));
        self::assertSame(1, substr_count($html, 'statistics-axis-label'));
        self::assertStringContainsString('<span style="bottom: 100%;">8</span>', $html);
        self::assertStringContainsString('<span style="bottom: 50%;">4</span>', $html);
        self::assertStringContainsString('<span style="bottom: 0%;">0</span>', $html);
        self::assertSame(2, substr_count($html, 'statistics-gridline'));
    }

    #[Test]
    public function the_run_catalog_searches_and_filters_through_a_single_form(): void
    {
        $html = $this->twig(admin: true)->render('@Fluxx/runs/index.html.twig', [
            'runPage' => ['items' => [], 'totalPages' => 1],
            'executionFilters' => ['searchQuery' => 'contacts', 'status' => 'failed', 'errorPresence' => 'all', 'hasActiveFilters' => true],
            'workflowChoices' => [],
        ]);

        self::assertSame(1, substr_count($html, '<form'));
        self::assertSame(1, substr_count($html, 'type="submit"'));

        foreach (['q', 'workflow', 'status', 'errors', 'from', 'to'] as $field) {
            self::assertStringContainsString('name="' . $field . '"', $html);
        }

        self::assertStringContainsString('value="contacts"', $html);
        self::assertMatchesRegularExpression('/value="failed"\s+selected/', $html);
    }

    #[Test]
    public function the_run_count_is_part_of_the_refreshed_content(): void
    {
        $html = $this->twig(admin: true)->render('@Fluxx/runs/_run_catalog_content.html.twig', [
            'runPage' => ['items' => [$this->runView('failed')], 'totalPages' => 1, 'firstItemNumber' => 1, 'lastItemNumber' => 1, 'totalItems' => 1],
            'executionFilters' => ['hasActiveFilters' => false],
        ]);

        self::assertStringContainsString('list-count', $html);
    }

    #[Test]
    public function flashes_are_translated_and_the_page_declares_the_request_locale(): void
    {
        $html = $this->twig(admin: true, locale: 'fr_FR', flashes: [
            'success' => [new TranslatableMessage('flash.run_cancelled', ['%runId%' => 'abc'], 'fluxx')],
            'error' => ['An untranslated service error'],
        ])->render('@Fluxx/base.html.twig');

        self::assertStringContainsString('<html lang="fr-FR"', $html);
        self::assertStringContainsString('Exécution abc annulée.', $html);
        self::assertStringContainsString('An untranslated service error', $html);
    }

    #[Test]
    public function asset_urls_carry_the_computed_version(): void
    {
        $version = (new AssetVersion())->current();
        $html = $this->twig(admin: true)->render('@Fluxx/base.html.twig');

        self::assertStringContainsString('fluxx_workflow_stylesheet?v=' . $version, $html);
        self::assertStringContainsString('fluxx_script_asset?v=' . $version, $html);
        self::assertStringContainsString('fluxx_favicon_asset?v=' . $version, $html);
        self::assertStringContainsString('fluxx_logo_asset?v=' . $version, $html);
    }

    /**
     * @return iterable<string, array{string, string, array<string, mixed>}>
     */
    public static function livePages(): iterable
    {
        yield 'active runs' => ['@Fluxx/runs/active.html.twig', 'data-run-active-poll-toggle', []];
        yield 'run catalog' => ['@Fluxx/runs/index.html.twig', 'data-run-catalog-poll-toggle', [
            'runPage' => ['items' => [], 'totalPages' => 1],
            'executionFilters' => ['hasActiveFilters' => false],
            'workflowChoices' => [],
        ]];
        yield 'runtime' => ['@Fluxx/runtime/index.html.twig', 'data-runtime-poll-toggle', []];
        yield 'workflow' => ['@Fluxx/workflow/show.html.twig', 'data-executions-poll-toggle', [
            'workflow' => ['code' => 'contacts', 'name' => 'Contacts'],
        ]];
    }

    /**
     * @param array<string, mixed> $context
     */
    #[Test]
    #[DataProvider('livePages')]
    public function live_polling_controls_sit_in_the_page_header(string $template, string $toggle, array $context): void
    {
        $html = $this->twig(admin: true)->render($template, $context);
        $header = substr($html, (int) strpos($html, '<header'), (int) strpos($html, '</header>') - (int) strpos($html, '<header'));

        self::assertSame(1, substr_count($html, $toggle));
        self::assertStringContainsString($toggle, $header);
    }

    /**
     * @param array<string, list<mixed>> $flashes
     */
    private function twig(bool $admin, string $locale = 'en', array $flashes = []): Environment
    {
        $loader = new FilesystemLoader();
        $loader->addPath(self::TEMPLATES, 'Fluxx');

        $translator = new Translator(str_starts_with($locale, 'fr') ? 'fr' : 'en');
        $translator->addLoader('yaml', new YamlFileLoader());
        $translator->addResource('yaml', __DIR__ . '/../../translations/fluxx.en.yaml', 'en', 'fluxx');
        $translator->addResource('yaml', __DIR__ . '/../../translations/fluxx.fr.yaml', 'fr', 'fluxx');

        $twig = new Environment($loader, ['strict_variables' => false, 'autoescape' => 'html']);
        $twig->addExtension(new TranslationExtension($translator));
        $twig->addExtension(new DurationExtension());
        $twig->addExtension(new AssetExtension(new AssetVersion()));
        $twig->addFunction(new TwigFunction('path', static function (string $route, array $parameters = []): string {
            $query = isset($parameters['v']) ? ['v' => $parameters['v']] : $parameters;

            return $route . ($query !== [] ? '?' . http_build_query($query) : '');
        }));
        $twig->addFunction(new TwigFunction('csrf_token', static fn (string $id): string => 'token'));
        $twig->addFunction(new TwigFunction('is_granted', static fn (string $role): bool => $admin));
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
            'createdAt' => new DateTimeImmutable(),
            'metadata' => [],
            'inputPayloads' => [],
            'outputPayloads' => [],
        ];
    }

    private function reportView(): RunReportView
    {
        $step = static fn (string $code, int $durationMs, float $left): RunTimelineStepView => new RunTimelineStepView(
            $code, ucfirst($code), 'completed', 'neutral', null, 1, new DateTimeImmutable('2026-11-17 08:00:00'), null, $durationMs, $left, 40.0, false,
        );

        return RunReportView::fromStored(
            new WorkflowRunReport(new WorkflowRun('run-1', 'efficy_sync', 'src', 'tgt', 'manual'), 1, RunReportContent::sample()),
            new RunTimelineView(new DateTimeImmutable('2026-11-17 08:00:00'), new DateTimeImmutable('2026-11-17 08:01:41'), 101000, false, true, [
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
            'createdAt' => new DateTimeImmutable(),
            'steps' => [],
            'timeline' => null,
        ];
    }
}
