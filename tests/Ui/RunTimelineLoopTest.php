<?php

declare(strict_types=1);

namespace Fluxx\Tests\Ui;

use DateTimeImmutable;
use Fluxx\Entity\Enum\WorkflowStepType;
use Fluxx\Entity\WorkflowRun;
use Fluxx\Entity\WorkflowStepRun;
use Fluxx\StepType\BuiltinStepTypeProvider;
use Fluxx\StepType\StepTypeRegistry;
use Fluxx\Tests\Fixture\FixtureWorkflow;
use Fluxx\Tests\Workflow\LoopDummyStep;
use Fluxx\Twig\DurationExtension;
use Fluxx\Ui\RunTimeline;
use Fluxx\Ui\RunTimelineView;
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

final class RunTimelineLoopTest extends TestCase
{
    private const START = '2026-11-28 14:00:00';

    #[Test]
    public function inner_steps_are_drawn_within_the_loop_row_lane_by_lane(): void
    {
        $timeline = self::timeline();

        self::assertSame(['open', 'batches'], array_map(static fn ($step): string => $step->code(), $timeline->steps()), 'Inner steps get no row of their own.');

        $loop = $timeline->steps()[1]->loop();
        self::assertNotNull($loop);
        self::assertSame(['read_batch', 'map', 'write'], array_column($loop->lanes(), 'code'));
        self::assertCount(8, $loop->lanes()[0]['segments'], 'One bar per batch read.');
        self::assertSame(6, $loop->failedIteration());
        self::assertSame(6, $loop->completedCount());
        self::assertSame(8, $loop->openedCount());
    }

    #[Test]
    public function completed_batches_fold_into_a_range_and_the_failed_one_stands_out(): void
    {
        $iterations = self::timeline()->steps()[1]->loop()?->iterations() ?? [];

        self::assertSame(
            [[1, 5, 'completed'], [6, 6, 'failed'], [7, 7, 'completed'], [8, 8, 'cancelled']],
            array_map(static fn (array $entry): array => [$entry['from'], $entry['to'], $entry['status']], $iterations),
        );
        self::assertSame('Hubspot refused the batch (HTTP 422).', $iterations[1]['error']);
    }

    #[Test]
    public function an_admin_can_relaunch_the_loop_from_the_failed_batch(): void
    {
        $html = self::render('fr', admin: true);

        self::assertStringContainsString('Relancer depuis le lot 6', $html);
        self::assertStringContainsString('name="iteration" value="6"', $html);
        self::assertStringContainsString('Lots 1 à 5', $html);
        self::assertStringContainsString('6 lots terminés sur 8', $html);
        self::assertStringNotContainsString('Relancer depuis le lot', self::render('fr', admin: false));
    }

    /**
     * Renders the timeline of the sample run into a standalone page, styled with the bundle stylesheet.
     */
    public static function preview(string $locale = 'fr'): string
    {
        $css = (string) file_get_contents(__DIR__ . '/../../src/Resources/public/styles/workflow-index.css');

        return sprintf(
            '<!doctype html><html lang="%s" data-theme="dark"><head><meta charset="utf-8"><style>%s body{padding:24px}</style></head><body><main class="page">%s</main></body></html>',
            $locale,
            $css,
            self::render($locale, admin: true),
        );
    }

    private static function render(string $locale, bool $admin): string
    {
        $loader = new FilesystemLoader();
        $loader->addPath(__DIR__ . '/../../templates', 'Fluxx');
        $translator = new Translator($locale);
        $translator->addLoader('yaml', new YamlFileLoader());
        $translator->addResource('yaml', __DIR__ . '/../../translations/fluxx.' . $locale . '.yaml', $locale, 'fluxx');
        $twig = new Environment($loader, ['autoescape' => 'html']);
        $twig->addExtension(new TranslationExtension($translator));
        $twig->addExtension(new DurationExtension());
        $twig->addFunction(new TwigFunction('path', static fn (string $route, array $parameters = []): string => $route));
        $twig->addFunction(new TwigFunction('csrf_token', static fn (string $id): string => 'token'));
        $twig->addFunction(new TwigFunction('is_granted', static fn (string $role): bool => $admin));

        return $twig->render('@Fluxx/workflow/_run_timeline.html.twig', ['run' => [
            'timeline' => self::timeline(),
            'workflowCode' => 'contacts',
            'runId' => '7af0d8c3',
            'status' => 'partially_failed',
        ]]);
    }

    private static function timeline(): RunTimelineView
    {
        $start = new DateTimeImmutable(self::START);
        $run = new WorkflowRun('7af0d8c3', 'contacts', 'API', 'Hubspot', 'schedule');
        $run->markRunning($start);
        $stepRuns = [self::stepRun($run, 'open', 'read', 1, null, 0, 4)];
        $loop = self::stepRun($run, 'batches', 'loop', 2, null, 4, 40);
        $loop->markFailed('Iteration 6 of loop "batches" failed at step "write"', errorCount: 1, durationMs: 36000, finishedAt: $start->modify('+40 seconds'));
        $stepRuns[] = $loop;

        // Three batches in flight: batch n is read while n-1 is mapped and n-2 written.
        for ($iteration = 1; $iteration <= 8; ++$iteration) {
            $at = 4 + ($iteration - 1) * 4;
            $stepRuns[] = self::stepRun($run, 'read_batch', 'read', 3, $iteration, $at, 3);

            if ($iteration <= 7) {
                $stepRuns[] = self::stepRun($run, 'map', 'transform', 4, $iteration, $at + 3, 2);
                $write = self::stepRun($run, 'write', 'write', 5, $iteration, $at + 5, 3);

                if ($iteration === 6) {
                    $write->markFailed('Hubspot refused the batch (HTTP 422).', errorCount: 1, durationMs: 3000, finishedAt: $start->modify(sprintf('+%d seconds', $at + 8)));
                }

                $stepRuns[] = $write;
            }
        }

        $run->markPartiallyFailed('Iteration 6 of loop "batches" failed', $start->modify('+40 seconds'));

        $timeline = new RunTimeline(
            new SynchronizationRegistry([new FixtureWorkflow(self::definition())]),
            new StepTypeRegistry([new BuiltinStepTypeProvider()]),
        );

        return $timeline->for($run, $stepRuns);
    }

    private static function stepRun(WorkflowRun $run, string $code, string $type, int $position, ?int $iteration, int $startSecond, int $seconds): WorkflowStepRun
    {
        $start = new DateTimeImmutable(self::START);
        $stepRun = new WorkflowStepRun($run, $type, $code, $position, iteration: $iteration);
        $stepRun->markRunning($start->modify(sprintf('+%d seconds', $startSecond)));
        $stepRun->markCompleted(
            processedCount: 2000,
            successCount: 2000,
            errorCount: 0,
            durationMs: $seconds * 1000,
            finishedAt: $start->modify(sprintf('+%d seconds', $startSecond + $seconds)),
        );

        return $stepRun;
    }

    private static function definition(): WorkflowDefinition
    {
        return new WorkflowDefinition('contacts', 'Contacts', 'API', 'Hubspot', [
            new WorkflowStepDefinition('open', 'Ouvrir l\'export', WorkflowStepType::Read, new LoopDummyStep()),
            WorkflowStepDefinition::loop('batches', 'Lots de contacts', maxIterations: 500, dependsOn: ['open'], maxInFlight: 3, steps: [
                new WorkflowStepDefinition('read_batch', 'Lire un lot', WorkflowStepType::Read, new LoopDummyStep()),
                new WorkflowStepDefinition('map', 'Mapper', WorkflowStepType::Transform, new LoopDummyStep(), ['read_batch']),
                new WorkflowStepDefinition('write', 'Écrire', WorkflowStepType::Write, new LoopDummyStep(), ['map'], concurrency: 1),
            ]),
        ]);
    }
}
