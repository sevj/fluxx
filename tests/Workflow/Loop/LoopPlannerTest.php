<?php

declare(strict_types=1);

namespace Fluxx\Tests\Workflow\Loop;

use Fluxx\Entity\Enum\WorkflowStepType;
use Fluxx\Tests\Workflow\LoopDummyStep;
use Fluxx\Workflow\Loop\LoopOutcome;
use Fluxx\Workflow\Loop\LoopPlan;
use Fluxx\Workflow\Loop\LoopPlanner;
use Fluxx\Workflow\Loop\LoopProgress;
use Fluxx\Workflow\Loop\LoopRunState;
use Fluxx\Workflow\Loop\LoopStepStart;
use Fluxx\Workflow\Loop\LoopStepState;
use Fluxx\Workflow\WorkflowDefinition;
use Fluxx\Workflow\WorkflowStepDefinition;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class LoopPlannerTest extends TestCase
{
    private const Active = LoopStepState::Active;
    private const Completed = LoopStepState::Completed;
    private const Failed = LoopStepState::Failed;

    #[Test]
    public function itOpensTheFirstIterationWithoutCursor(): void
    {
        $plan = $this->plan(self::workflow(), new LoopRunState(), new LoopProgress());

        self::assertSame(['read@1'], self::starts($plan));
        self::assertTrue($plan->starts[0]->opensIteration);
        self::assertNull($plan->starts[0]->cursor);
        self::assertSame(LoopOutcome::Running, $plan->outcome);
    }

    #[Test]
    public function aSequentialLoopOpensTheNextIterationOnceThePreviousOneCompleted(): void
    {
        $definition = self::workflow(maxInFlight: 1);
        $state = new LoopRunState(openedCount: 1, nextCursor: ['offset' => 2000]);

        $readDone = self::progress([1 => ['read' => self::Completed]]);
        self::assertSame(['map@1'], self::starts($this->plan($definition, $state, $readDone)));

        $iterationDone = self::progress([1 => ['read' => self::Completed, 'map' => self::Completed, 'write' => self::Completed]]);
        $plan = $this->plan($definition, $state, $iterationDone);

        self::assertSame(['read@2'], self::starts($plan));
        self::assertSame(['offset' => 2000], $plan->opened()?->cursor);
    }

    #[Test]
    public function aPipelinedLoopReadsAheadWhileEarlierBatchesAreTransformedAndWritten(): void
    {
        $definition = self::workflow(maxInFlight: 3);
        $state = new LoopRunState(openedCount: 2, nextCursor: ['page' => 3]);
        $progress = self::progress([
            1 => ['read' => self::Completed, 'map' => self::Completed, 'write' => self::Active],
            2 => ['read' => self::Completed],
        ]);

        self::assertSame(['map@2', 'read@3'], self::starts($this->plan($definition, $state, $progress)));
    }

    #[Test]
    public function maxInFlightStopsReadingAhead(): void
    {
        $definition = self::workflow(maxInFlight: 2);
        $state = new LoopRunState(openedCount: 2, nextCursor: ['page' => 3]);
        $progress = self::progress([
            1 => ['read' => self::Completed, 'map' => self::Completed, 'write' => self::Active],
            2 => ['read' => self::Completed, 'map' => self::Active],
        ]);

        self::assertSame([], self::starts($this->plan($definition, $state, $progress)));
    }

    #[Test]
    public function theDriverWaitsForTheCursorOfThePreviousIteration(): void
    {
        $definition = self::workflow(maxInFlight: 4);
        $state = new LoopRunState(openedCount: 1, nextCursor: null);
        $progress = self::progress([1 => ['read' => self::Active]]);

        self::assertSame([], self::starts($this->plan($definition, $state, $progress)));
    }

    #[Test]
    public function anOrderedStepRunsItsIterationsOneAfterAnother(): void
    {
        $definition = self::workflow(maxInFlight: 4, writeConcurrency: 1);
        $state = new LoopRunState(openedCount: 3);
        $mapped = ['read' => self::Completed, 'map' => self::Completed];

        $writing = self::progress([1 => $mapped + ['write' => self::Active], 2 => $mapped, 3 => $mapped]);
        self::assertSame([], self::starts($this->plan($definition, $state, $writing)));

        $firstWritten = self::progress([1 => $mapped + ['write' => self::Completed], 2 => $mapped, 3 => $mapped]);
        self::assertSame(['write@2'], self::starts($this->plan($definition, $state, $firstWritten)));
    }

    #[Test]
    public function anOrderedStepDoesNotSkipAnIterationThatIsNotReady(): void
    {
        $definition = self::workflow(maxInFlight: 4, writeConcurrency: 1);
        $state = new LoopRunState(openedCount: 3);
        $progress = self::progress([
            1 => ['read' => self::Completed, 'map' => self::Completed, 'write' => self::Completed],
            2 => ['read' => self::Completed, 'map' => self::Active],
            3 => ['read' => self::Completed, 'map' => self::Completed],
        ]);

        self::assertSame([], self::starts($this->plan($definition, $state, $progress)));
    }

    #[Test]
    public function aBoundedStepFillsItsFreeSlotsLowestIterationsFirst(): void
    {
        $definition = self::workflow(maxInFlight: 5, mapConcurrency: 2);
        $state = new LoopRunState(openedCount: 4);
        $read = ['read' => self::Completed];
        $progress = self::progress([1 => $read + ['map' => self::Active], 2 => $read, 3 => $read, 4 => $read]);

        self::assertSame(['map@2'], self::starts($this->plan($definition, $state, $progress)));
    }

    #[Test]
    public function itCompletesOnceEveryIterationUpToTheLastOneCompleted(): void
    {
        $definition = self::workflow(maxInFlight: 2);
        $done = ['read' => self::Completed, 'map' => self::Completed, 'write' => self::Completed];

        $lastStillWriting = self::progress([1 => $done, 2 => ['read' => self::Completed, 'map' => self::Completed, 'write' => self::Active]]);
        self::assertSame(LoopOutcome::Running, $this->plan($definition, new LoopRunState(openedCount: 2, lastIteration: 2), $lastStillWriting)->outcome);

        $plan = $this->plan($definition, new LoopRunState(openedCount: 2, lastIteration: 2), self::progress([1 => $done, 2 => $done]));
        self::assertSame(LoopOutcome::Completed, $plan->outcome);
        self::assertSame([], $plan->starts);
    }

    #[Test]
    public function aDriverThatReturnedDoneOpensNoFurtherIteration(): void
    {
        $definition = self::workflow(maxInFlight: 4);
        $progress = self::progress([1 => ['read' => self::Completed]]);

        self::assertSame(['map@1'], self::starts($this->plan($definition, new LoopRunState(openedCount: 1, lastIteration: 1), $progress)));
    }

    #[Test]
    public function afterAFailureIterationsInFlightFinishAndNoneOpens(): void
    {
        $definition = self::workflow(maxInFlight: 3);
        $state = new LoopRunState(openedCount: 2, nextCursor: ['page' => 3]);
        $progress = self::progress([
            1 => ['read' => self::Completed, 'map' => self::Completed, 'write' => self::Failed],
            2 => ['read' => self::Completed],
        ]);

        $plan = $this->plan($definition, $state, $progress);

        self::assertSame(['map@2'], self::starts($plan));
        self::assertSame(LoopOutcome::Running, $plan->outcome);
    }

    #[Test]
    public function itFailsOnceNothingIsActiveAfterAFailure(): void
    {
        $definition = self::workflow(maxInFlight: 3);
        $state = new LoopRunState(openedCount: 2, nextCursor: ['page' => 3]);
        $progress = self::progress([
            1 => ['read' => self::Completed, 'map' => self::Completed, 'write' => self::Failed],
            2 => ['read' => self::Completed, 'map' => self::Completed, 'write' => self::Completed],
        ]);

        $plan = $this->plan($definition, $state, $progress);

        self::assertSame([], $plan->starts);
        self::assertSame(LoopOutcome::Failed, $plan->outcome);
    }

    #[Test]
    public function anOrderedStepBlockedBehindAFailedIterationLetsTheLoopFail(): void
    {
        $definition = self::workflow(maxInFlight: 3, writeConcurrency: 1);
        $state = new LoopRunState(openedCount: 2, nextCursor: ['page' => 3]);
        $progress = self::progress([
            1 => ['read' => self::Completed, 'map' => self::Completed, 'write' => self::Failed],
            2 => ['read' => self::Completed, 'map' => self::Completed],
        ]);

        self::assertSame(LoopOutcome::Failed, $this->plan($definition, $state, $progress)->outcome);
    }

    #[Test]
    public function itRefusesAnIterationPastMaxIterations(): void
    {
        $definition = self::workflow(maxInFlight: 1, maxIterations: 2);
        $done = ['read' => self::Completed, 'map' => self::Completed, 'write' => self::Completed];
        $plan = $this->plan($definition, new LoopRunState(openedCount: 2, nextCursor: ['page' => 3]), self::progress([1 => $done, 2 => $done]));

        self::assertSame(LoopOutcome::MaxIterationsExceeded, $plan->outcome);
        self::assertSame([], $plan->starts);
    }

    #[Test]
    public function pastMaxIterationsItLetsTheIterationsInFlightFinishFirst(): void
    {
        $definition = self::workflow(maxInFlight: 2, maxIterations: 2);
        $progress = self::progress([
            1 => ['read' => self::Completed, 'map' => self::Completed, 'write' => self::Active],
            2 => ['read' => self::Completed, 'map' => self::Completed, 'write' => self::Completed],
        ]);

        $plan = $this->plan($definition, new LoopRunState(openedCount: 2, nextCursor: ['page' => 3]), $progress);

        self::assertSame(LoopOutcome::Running, $plan->outcome);
    }

    #[Test]
    public function aSimulatedPipelinedRunProcessesEveryBatchOnceAndRespectsItsLimits(): void
    {
        $batches = 9;
        $definition = self::workflow(maxInFlight: 3, writeConcurrency: 1);
        $planner = new LoopPlanner();
        $progress = new LoopProgress();
        $openedCount = 0;
        $nextCursor = null;
        $lastIteration = null;
        $active = [];
        $writes = [];

        for ($tick = 0; $tick < 200; ++$tick) {
            $plan = $planner->plan($definition, 'batches', new LoopRunState($openedCount, $nextCursor, $lastIteration), $progress);

            foreach ($plan->starts as $start) {
                $progress->set($start->iteration, $start->stepCode, self::Active);
                $active[] = $start;

                if ($start->opensIteration) {
                    $openedCount = $start->iteration;
                    $nextCursor = null;
                }
            }

            self::assertLessThanOrEqual(3, $openedCount - \count($writes), 'More iterations in flight than allowed.');

            if (LoopOutcome::Completed === $plan->outcome) {
                break;
            }

            self::assertNotSame([], $active, 'The loop stalled.');

            // Workers finish the oldest active step first.
            /** @var LoopStepStart $finished */
            $finished = array_shift($active);
            $progress->set($finished->iteration, $finished->stepCode, self::Completed);

            if ('read' === $finished->stepCode) {
                if ($finished->iteration === $batches) {
                    $lastIteration = $finished->iteration;
                } else {
                    $nextCursor = ['page' => $finished->iteration + 1];
                }
            }

            if ('write' === $finished->stepCode) {
                $writes[] = $finished->iteration;
            }
        }

        self::assertSame(range(1, $batches), $writes);
        self::assertSame($batches, $openedCount);
    }

    private function plan(WorkflowDefinition $definition, LoopRunState $state, LoopProgress $progress): LoopPlan
    {
        return (new LoopPlanner())->plan($definition, 'batches', $state, $progress);
    }

    private static function workflow(int $maxInFlight = 1, int $maxIterations = 100, ?int $mapConcurrency = null, ?int $writeConcurrency = null): WorkflowDefinition
    {
        return new WorkflowDefinition('contacts', 'Contacts', 'API', 'Hubspot', [
            WorkflowStepDefinition::loop('batches', 'Batches', maxIterations: $maxIterations, maxInFlight: $maxInFlight, steps: [
                new WorkflowStepDefinition('read', 'Read', WorkflowStepType::Read, new LoopDummyStep()),
                new WorkflowStepDefinition('map', 'Map', WorkflowStepType::Transform, new LoopDummyStep(), ['read'], concurrency: $mapConcurrency),
                new WorkflowStepDefinition('write', 'Write', WorkflowStepType::Write, new LoopDummyStep(), ['map'], concurrency: $writeConcurrency),
            ]),
        ]);
    }

    /**
     * @param array<int, array<string, LoopStepState>> $states
     */
    private static function progress(array $states): LoopProgress
    {
        $progress = new LoopProgress();

        foreach ($states as $iteration => $steps) {
            foreach ($steps as $stepCode => $state) {
                $progress->set($iteration, $stepCode, $state);
            }
        }

        return $progress;
    }

    /**
     * @return list<string>
     */
    private static function starts(LoopPlan $plan): array
    {
        return array_map(static fn (LoopStepStart $start): string => $start->stepCode.'@'.$start->iteration, $plan->starts);
    }
}
