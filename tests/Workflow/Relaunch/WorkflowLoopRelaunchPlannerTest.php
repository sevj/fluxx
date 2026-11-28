<?php

declare(strict_types=1);

namespace Fluxx\Tests\Workflow\Relaunch;

use Fluxx\Entity\Enum\WorkflowStepType;
use Fluxx\Tests\Workflow\LoopDummyStep;
use Fluxx\Workflow\Relaunch\WorkflowRelaunchMode;
use Fluxx\Workflow\Relaunch\WorkflowRelaunchPlanner;
use Fluxx\Workflow\WorkflowDefinition;
use Fluxx\Workflow\WorkflowStepDefinition;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class WorkflowLoopRelaunchPlannerTest extends TestCase
{
    #[Test]
    public function aLoopRelaunchedFromAnIterationKeepsItsAncestorsAndTheIterationsBefore(): void
    {
        $plan = (new WorkflowRelaunchPlanner())->plan(self::definition(), WorkflowRelaunchMode::Step, 'batches', fromIteration: 4);

        self::assertSame(['batches'], $plan->entryStepCodes());
        self::assertSame(['batches', 'summary'], $plan->targetStepCodes());
        self::assertSame(['open'], $plan->preservedStepCodes());
        self::assertSame(['batches' => 4], $plan->loopRestarts());
    }

    #[Test]
    public function aLoopRelaunchedFromItsFirstIterationStartsOver(): void
    {
        $plan = (new WorkflowRelaunchPlanner())->plan(self::definition(), WorkflowRelaunchMode::Step, 'batches', fromIteration: 1);

        self::assertSame([], $plan->loopRestarts());
    }

    #[Test]
    public function itRefusesToRelaunchFromAnInnerStep(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Step "write" belongs to loop "batches": relaunch the loop');

        (new WorkflowRelaunchPlanner())->plan(self::definition(), WorkflowRelaunchMode::Step, 'write');
    }

    #[Test]
    public function itRefusesAnIterationForAStepThatIsNotALoop(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Step "summary" is not a loop');

        (new WorkflowRelaunchPlanner())->plan(self::definition(), WorkflowRelaunchMode::Step, 'summary', fromIteration: 2);
    }

    #[Test]
    public function aResumePicksUpALoopItRestartsFromItsFirstIncompleteIteration(): void
    {
        $plan = (new WorkflowRelaunchPlanner())->planResume(self::definition(), ['open'], ['batches' => 3]);

        self::assertSame(['batches'], $plan->entryStepCodes());
        self::assertSame(['batches' => 3], $plan->loopRestarts());
    }

    #[Test]
    public function aResumeIgnoresLoopsItDoesNotRestart(): void
    {
        $plan = (new WorkflowRelaunchPlanner())->planResume(self::definition(), ['open', 'batches'], ['batches' => 3]);

        self::assertSame(['summary'], $plan->entryStepCodes());
        self::assertSame([], $plan->loopRestarts());
    }

    private static function definition(): WorkflowDefinition
    {
        return new WorkflowDefinition('contacts', 'Contacts', 'API', 'Hubspot', [
            new WorkflowStepDefinition('open', 'Open', WorkflowStepType::Read, new LoopDummyStep()),
            WorkflowStepDefinition::loop('batches', 'Batches', maxIterations: 50, dependsOn: ['open'], steps: [
                new WorkflowStepDefinition('read_batch', 'Read', WorkflowStepType::Read, new LoopDummyStep()),
                new WorkflowStepDefinition('write', 'Write', WorkflowStepType::Write, new LoopDummyStep(), ['read_batch']),
            ]),
            new WorkflowStepDefinition('summary', 'Summary', WorkflowStepType::Transform, new LoopDummyStep(), ['batches']),
        ]);
    }
}
