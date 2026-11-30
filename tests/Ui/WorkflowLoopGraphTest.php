<?php

declare(strict_types=1);

namespace Fluxx\Tests\Ui;

use Fluxx\Entity\Enum\WorkflowStepType;
use Fluxx\StepType\BuiltinStepTypeProvider;
use Fluxx\StepType\StepTypeRegistry;
use Fluxx\Tests\Workflow\LoopDummyStep;
use Fluxx\Twig\DurationExtension;
use Fluxx\Ui\WorkflowDetails;
use Fluxx\Ui\WorkflowDetailView;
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

final class WorkflowLoopGraphTest extends TestCase
{
    #[Test]
    public function aLoopIsOneCardOfTheWorkflowGraphAndItsInnerStepsGetTheirOwnGraph(): void
    {
        $view = self::stepsTab(self::definition());

        $outerCodes = [];
        foreach ($view->stepRows() as $row) {
            foreach ($row->nodes() as $node) {
                $outerCodes[] = $node->step()->code();
            }
        }

        self::assertSame(['open', 'export_ready', 'batches', 'summary'], $outerCodes);
        self::assertCount(1, $view->loops());

        $loop = $view->loops()[0];
        self::assertSame('batches', $loop->code());
        self::assertSame(4, $loop->maxInFlight());
        self::assertSame(3, $loop->graphColumnCount(), 'The inner graph lays out read, map and write one after another.');
        self::assertCount(2, $loop->graphEdges());
    }

    #[Test]
    public function theStepsTabShowsTheLoopFrameItsLimitsAndThePollingStep(): void
    {
        $html = self::render(self::definition(), 'fr');

        self::assertStringContainsString('class="fx-loop-frame"', $html);
        self::assertStringContainsString('Étapes internes de Lots de contacts', $html);
        self::assertStringContainsString('max 500 itérations', $html);
        self::assertStringContainsString('4 lots en vol', $html);
        self::assertStringContainsString('max 500 · 4 en vol', $html);
        self::assertStringContainsString('30.0 s · max 2 h 00 min', $html);
        self::assertStringContainsString('title="Interrogé toutes les 30.0 s, pendant 2 h 00 min au plus"', $html);
        self::assertStringContainsString('ordonné, 1 à la fois', $html);
        self::assertStringContainsString('workflow-loop-arrow-batches', $html);
        self::assertSame(1, substr_count($html, 'fx-loop-head'));
    }

    /**
     * Renders the steps tab of a sample workflow with loops into a standalone page, styled with the bundle stylesheet.
     */
    public static function preview(string $locale = 'fr'): string
    {
        $css = (string) file_get_contents(__DIR__.'/../../src/Resources/public/styles/workflow-index.css');

        return \sprintf(
            '<!doctype html><html lang="%s" data-theme="dark"><head><meta charset="utf-8"><style>%s body{padding:24px}</style></head><body><main class="page">%s</main></body></html>',
            $locale,
            $css,
            self::render(self::definition(), $locale),
        );
    }

    private static function render(WorkflowDefinition $definition, string $locale): string
    {
        $loader = new FilesystemLoader();
        $loader->addPath(__DIR__.'/../../templates', 'Fluxx');
        $translator = new Translator($locale);
        $translator->addLoader('yaml', new YamlFileLoader());
        $translator->addResource('yaml', __DIR__.'/../../translations/fluxx.'.$locale.'.yaml', $locale, 'fluxx');
        $twig = new Environment($loader, ['strict_variables' => true, 'autoescape' => 'html']);
        $twig->addExtension(new TranslationExtension($translator));
        $twig->addExtension(new DurationExtension());
        // switchyard-kit's chips of a step's links.
        $twig->addFunction(new TwigFunction('sy_link_to', static fn (string $end): string => '<a class="sy-chip">'.$end.'</a>', ['is_safe' => ['html']]));
        $twig->addFunction(new TwigFunction('sy_class_links', static fn (string $class): array => []));

        return $twig->render('@Fluxx/workflow/_tab_steps.html.twig', ['workflow' => self::stepsTab($definition)]);
    }

    private static function stepsTab(WorkflowDefinition $definition): WorkflowDetailView
    {
        $reflection = new \ReflectionClass(WorkflowDetails::class);
        $details = $reflection->newInstanceWithoutConstructor();
        $reflection->getProperty('stepTypeRegistry')->setValue($details, new StepTypeRegistry([new BuiltinStepTypeProvider()]));

        $steps = $reflection->getMethod('buildStepDefinitionViews')->invoke($details, $definition);
        $graph = $reflection->getMethod('buildGraphRows')->invoke($details, $steps);

        return new WorkflowDetailView(
            code: $definition->code(),
            name: $definition->name(),
            sourceSystem: $definition->sourceSystem(),
            targetSystem: $definition->targetSystem(),
            graphColumnCount: $graph['columnCount'],
            graphRowCount: $graph['rowCount'],
            executionCount: 0,
            errorCount: 0,
            lastExecutionAt: null,
            lastErrorAt: null,
            steps: $steps,
            stepRows: $graph['rows'],
            graphEdges: $graph['edges'],
            executionPage: new \Fluxx\Ui\WorkflowExecutionPage([], 1, 20, 0, 1),
            statistics: (new \ReflectionClass(\Fluxx\Ui\WorkflowStatisticsView::class))->newInstanceWithoutConstructor(),
        );
    }

    private static function definition(): WorkflowDefinition
    {
        return new WorkflowDefinition('contacts', 'Contacts', 'API', 'Hubspot', [
            new WorkflowStepDefinition('open', 'Ouvrir l\'export', WorkflowStepType::Read, new LoopDummyStep()),
            WorkflowStepDefinition::poll('export_ready', 'Export prêt ?', new LoopDummyStep(), everySeconds: 30, timeoutSeconds: 7200, dependsOn: ['open']),
            WorkflowStepDefinition::loop('batches', 'Lots de contacts', maxIterations: 500, dependsOn: ['export_ready'], maxInFlight: 4, steps: [
                new WorkflowStepDefinition('read_batch', 'Lire un lot', WorkflowStepType::Read, new LoopDummyStep()),
                new WorkflowStepDefinition('map', 'Mapper', WorkflowStepType::Transform, new LoopDummyStep(), ['read_batch']),
                new WorkflowStepDefinition('write', 'Écrire', WorkflowStepType::Write, new LoopDummyStep(), ['map'], concurrency: 1),
            ]),
            new WorkflowStepDefinition('summary', 'Résumer', WorkflowStepType::Transform, new LoopDummyStep(), ['batches']),
        ]);
    }
}
