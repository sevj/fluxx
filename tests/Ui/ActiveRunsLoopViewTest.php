<?php

declare(strict_types=1);

namespace Fluxx\Tests\Ui;

use Fluxx\Entity\Enum\WorkflowStepType;
use Fluxx\Entity\WorkflowLoopRun;
use Fluxx\Entity\WorkflowRun;
use Fluxx\Entity\WorkflowStepRun;
use Fluxx\StepType\BuiltinStepTypeProvider;
use Fluxx\StepType\StepTypeRegistry;
use Fluxx\Tests\Fixture\FixtureWorkflow;
use Fluxx\Tests\Workflow\LoopDummyStep;
use Fluxx\Twig\DurationExtension;
use Fluxx\Ui\ActiveRunBoardPage;
use Fluxx\Ui\ActiveRunRowView;
use Fluxx\Ui\ActiveRunsViewFactory;
use Fluxx\Workflow\SynchronizationRegistry;
use Fluxx\Workflow\WorkflowDefinition;
use Fluxx\Workflow\WorkflowStepDefinition;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\Extension\TranslationExtension;
use Symfony\Component\Translation\Loader\YamlFileLoader;
use Symfony\Component\Translation\Translator;
use Twig\Environment;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFunction;

final class ActiveRunsLoopViewTest extends TestCase
{
    private const NOW = '2026-11-28 14:31:42';

    #[Test]
    public function aPipelinedLoopShowsItsPositionAndTheBatchesEachInnerStepWorksOn(): void
    {
        $row = self::contactsRow();
        $step = $row->currentSteps()[0];
        $loop = $step->loop();

        self::assertCount(1, $row->currentSteps(), 'Inner steps are shown within their loop, not as steps of the run.');
        self::assertSame('Lots de contacts', $step->name());
        self::assertNotNull($loop);
        self::assertSame(2, $loop->currentIteration());
        self::assertSame(10, $loop->totalIterations());
        self::assertSame(10, $loop->percent());
        self::assertSame([
            ['code' => 'read_batch', 'name' => 'Lire un lot', 'iterations' => '4'],
            ['code' => 'map', 'name' => 'Mapper', 'iterations' => '3'],
            ['code' => 'write', 'name' => 'Écrire', 'iterations' => '2'],
        ], $loop->inFlight());
        self::assertSame(1, $row->completedSteps());
        self::assertEqualsWithDelta(27.5, $row->progressPercent(), 0.1, 'The running loop counts for the share of its batches done.');
    }

    #[Test]
    public function aWaitingPollingStepShowsItsAttemptsAndNextAttempt(): void
    {
        $step = self::invoicesRow()->currentSteps()[0];

        self::assertTrue($step->isWaiting());
        self::assertSame(6, $step->pollAttempts());
        self::assertSame('14:32:00', $step->nextAttemptAt()?->format('H:i:s'));
        self::assertSame('Export à 64 %', $step->pollMessage());
    }

    #[Test]
    public function theBoardShowsLoopsAndWaitsInPlainWords(): void
    {
        $html = self::render('fr');

        self::assertStringContainsString('lot 2/10', $html);
        self::assertStringContainsString('read_batch <b>4</b>', $html);
        self::assertStringContainsString('6 essais', $html);
        self::assertStringContainsString('prochain à 14:32:00', $html);
        self::assertStringContainsString('<span class="sy-badge waiting">', $html);
        self::assertStringContainsString('Attente prévue', $html);
    }

    /**
     * Renders the active runs board with a pipelined loop and a waiting polling step into a standalone page.
     */
    public static function preview(string $locale = 'fr'): string
    {
        $css = (string) file_get_contents(__DIR__.'/../../src/Resources/public/styles/workflow-index.css');

        return \sprintf(
            '<!doctype html><html lang="%s" data-theme="dark"><head><meta charset="utf-8"><style>%s body{padding:24px}</style></head><body><main class="page">%s</main></body></html>',
            $locale,
            $css,
            self::render($locale),
        );
    }

    private static function render(string $locale): string
    {
        $loader = new FilesystemLoader();
        $loader->addPath(__DIR__.'/../../templates', 'Fluxx');
        $translator = new Translator($locale);
        $translator->addLoader('yaml', new YamlFileLoader());
        $translator->addResource('yaml', __DIR__.'/../../translations/fluxx.'.$locale.'.yaml', $locale, 'fluxx');
        $twig = new Environment($loader, ['autoescape' => 'html']);
        $twig->addExtension(new TranslationExtension($translator));
        $twig->addExtension(new DurationExtension());
        $twig->addFunction(new TwigFunction('path', static fn (string $route, array $parameters = []): string => $route));
        // switchyard-kit's: a product's mark before its name.
        $twig->addFunction(new TwigFunction('sy_product', static fn (string $id): string => htmlspecialchars($id), ['is_safe' => ['html']]));

        $rows = [self::contactsRow(), self::invoicesRow()];

        return $twig->render('@Fluxx/runs/_active_runs_content.html.twig', ['activeBoard' => new ActiveRunBoardPage(
            refreshedAt: new \DateTimeImmutable(self::NOW),
            rows: $rows,
            activities: [],
            activeRunCount: 2,
            runningStepCount: 2,
            busyWorkerCount: 3,
        )]);
    }

    private static function contactsRow(): ActiveRunRowView
    {
        $now = new \DateTimeImmutable(self::NOW);
        $run = new WorkflowRun('7af0d8c3', 'contacts', 'API', 'Hubspot', 'schedule');
        $run->markRunning($now->modify('-6 minutes'));
        $stepRuns = [self::done($run, 'open', WorkflowStepType::Read, 1)];
        $loop = new WorkflowStepRun($run, 'loop', 'batches', 2);
        $loop->markRunning($now->modify('-5 minutes'));
        $stepRuns[] = $loop;

        foreach ([1 => ['read_batch', 'map', 'write'], 2 => ['read_batch', 'map'], 3 => ['read_batch']] as $iteration => $completed) {
            foreach ($completed as $code) {
                $stepRuns[] = self::done($run, $code, WorkflowStepType::Transform, 3, $iteration);
            }
        }

        foreach ([[2, 'write'], [3, 'map'], [4, 'read_batch']] as [$iteration, $code]) {
            $stepRun = new WorkflowStepRun($run, 'transform', $code, 3, iteration: $iteration);
            $stepRun->markRunning($now->modify('-10 seconds'));
            $stepRuns[] = $stepRun;
        }

        $loopRun = WorkflowLoopRun::resumed($run, 'batches', 500, 4, 1, null, null);
        $loopRun->open(4);
        $loopRun->recordNext(['page' => 5], 10);
        $loopRun->recordProgress(1, null);

        return self::factory()->row(
            run: $run,
            stepRuns: $stepRuns,
            workerNames: ['worker-1', 'worker-2', 'worker-3'],
            hasLiveWorker: true,
            staleSeconds: 1800,
            now: $now,
            loopRuns: ['batches' => $loopRun],
        );
    }

    private static function invoicesRow(): ActiveRunRowView
    {
        $now = new \DateTimeImmutable(self::NOW);
        $run = new WorkflowRun('19be44a0', 'contacts', 'ERP', 'Accounting', 'manual');
        $run->markWaiting($now->modify('-3 minutes'));
        $wait = new WorkflowStepRun($run, 'poll', 'export_ready', 1);
        $wait->markRunning($now->modify('-3 minutes'));

        for ($attempt = 1; $attempt <= 6; ++$attempt) {
            $wait->markWaiting(new \DateTimeImmutable('2026-11-28 14:32:00'), 'Export à 64 %');
        }

        return self::factory()->row(run: $run, stepRuns: [$wait], workerNames: [], hasLiveWorker: false, staleSeconds: 1800, now: $now);
    }

    private static function done(WorkflowRun $run, string $code, WorkflowStepType $type, int $position, ?int $iteration = null): WorkflowStepRun
    {
        $stepRun = new WorkflowStepRun($run, $type->value, $code, $position, iteration: $iteration);
        $stepRun->markRunning(new \DateTimeImmutable(self::NOW.' - 4 minutes'));
        $stepRun->markCompleted(processedCount: 2000, successCount: 2000, errorCount: 0, durationMs: 2300);

        return $stepRun;
    }

    private static function factory(): ActiveRunsViewFactory
    {
        return new ActiveRunsViewFactory(
            new SynchronizationRegistry([new FixtureWorkflow(self::definition())]),
            new StepTypeRegistry([new BuiltinStepTypeProvider()]),
        );
    }

    private static function definition(): WorkflowDefinition
    {
        return new WorkflowDefinition('contacts', 'Contacts', 'API', 'Hubspot', [
            new WorkflowStepDefinition('open', 'Ouvrir l\'export', WorkflowStepType::Read, new LoopDummyStep()),
            WorkflowStepDefinition::poll('export_ready', 'Export prêt ?', new LoopDummyStep(), everySeconds: 30, timeoutSeconds: 7200),
            WorkflowStepDefinition::loop('batches', 'Lots de contacts', maxIterations: 500, dependsOn: ['open'], maxInFlight: 4, steps: [
                new WorkflowStepDefinition('read_batch', 'Lire un lot', WorkflowStepType::Read, new LoopDummyStep()),
                new WorkflowStepDefinition('map', 'Mapper', WorkflowStepType::Transform, new LoopDummyStep(), ['read_batch']),
                new WorkflowStepDefinition('write', 'Écrire', WorkflowStepType::Write, new LoopDummyStep(), ['map'], concurrency: 1),
            ]),
            new WorkflowStepDefinition('summary', 'Résumer', WorkflowStepType::Transform, new LoopDummyStep(), ['batches']),
        ]);
    }
}
