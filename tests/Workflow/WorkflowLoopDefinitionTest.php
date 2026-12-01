<?php

declare(strict_types=1);

namespace Fluxx\Tests\Workflow;

use Fluxx\Entity\Enum\WorkflowStepType;
use Fluxx\Workflow\Context\WorkflowContext;
use Fluxx\Workflow\Loop\LoopControl;
use Fluxx\Workflow\Poll\PollOutcome;
use Fluxx\Workflow\Step\WorkflowStepIdempotence;
use Fluxx\Workflow\Step\WorkflowStepInput;
use Fluxx\Workflow\WorkflowDefinition;
use Fluxx\Workflow\WorkflowStepDefinition;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class WorkflowLoopDefinitionTest extends TestCase
{
    #[Test]
    public function aLoopIsOneStepOfTheWorkflowGraph(): void
    {
        $definition = self::contactsWorkflow();

        self::assertSame(['open', 'batches', 'check'], self::codes($definition->steps()));
        self::assertSame(['open', 'batches', 'read_batch', 'map', 'write', 'check'], self::codes($definition->allSteps()));
        self::assertSame(['check'], self::codes($definition->downstreamSteps('batches')));
        self::assertSame(['batches', 'check'], self::codes($definition->descendantsOf('batches')));
        self::assertSame(WorkflowStepType::Loop, $definition->step('batches')->typeEnum());
        self::assertSame(4, $definition->step('batches')->loopConfiguration()?->maxInFlight());
    }

    #[Test]
    public function graphLookupsOnAnInnerStepStayWithinItsLoop(): void
    {
        $definition = self::contactsWorkflow();

        self::assertSame('batches', $definition->loopOf('map')?->code());
        self::assertNull($definition->loopOf('check'));
        self::assertSame('read_batch', $definition->loopDriver('batches')->code());
        self::assertSame('write', $definition->loopTerminal('batches')->code());
        self::assertSame(['map'], self::codes($definition->downstreamSteps('read_batch')));
        self::assertSame([], self::codes($definition->downstreamSteps('write')));
        self::assertSame(['map', 'write'], self::codes($definition->descendantsOf('map')));
        self::assertSame(['open', 'batches', 'read_batch'], self::codes($definition->ancestorsOf('map')));
        self::assertSame(4, $definition->positionOf('map'));
        self::assertSame(6, $definition->positionOf('check'));
    }

    #[Test]
    public function anInnerStepCanReadAnAncestorOfItsLoop(): void
    {
        $definition = self::workflow([
            self::step('open'),
            WorkflowStepDefinition::loop('batches', 'Batches', maxIterations: 10, dependsOn: ['open'], steps: [
                self::step('read_batch'),
                new WorkflowStepDefinition('write', 'Write', WorkflowStepType::Write, new LoopDummyStep(), ['read_batch'], reads: ['open']),
            ]),
        ]);

        self::assertSame(['open'], $definition->step('write')->reads());
    }

    #[Test]
    public function itRefusesAnOuterStepDependingOnAnInnerStep(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('an inner step of loop "batches": depend on the loop instead');

        self::workflow([
            self::loop('batches', [self::step('read_batch')]),
            self::step('check', ['read_batch']),
        ]);
    }

    #[Test]
    public function itRefusesAnInnerStepDependingOnAnOuterStep(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('outside the loop: put that dependency on the loop');

        self::workflow([
            self::step('open'),
            self::loop('batches', [self::step('read_batch', ['open'])]),
        ]);
    }

    #[Test]
    public function itRefusesALoopWithSeveralDrivers(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must start with a single inner step, its driver; found 2');

        self::workflow([
            self::loop('batches', [self::step('a'), self::step('b'), self::step('c', ['a', 'b'])]),
        ]);
    }

    #[Test]
    public function itRefusesALoopWithSeveralTerminalSteps(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('must end with a single inner step; found 2');

        self::workflow([
            self::loop('batches', [self::step('a'), self::step('b', ['a']), self::step('c', ['a'])]),
        ]);
    }

    #[Test]
    public function itRefusesNestedLoops(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('loops cannot be nested');

        self::workflow([
            self::loop('outer', [self::loop('inner', [self::step('a')])]),
        ]);
    }

    #[Test]
    public function itRefusesADriverThatCannotReturnALoopControl(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('driver "wait" cannot be a poll step');

        self::workflow([
            self::loop('batches', [
                WorkflowStepDefinition::poll('wait', 'Wait', new LoopDummyStep(), everySeconds: 30, timeoutSeconds: 60),
                self::step('write', ['wait']),
            ]),
        ]);
    }

    #[Test]
    public function itRefusesADriverRunningSeveralIterationsAtOnce(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('each needs the cursor of the previous one');

        self::workflow([
            self::loop('batches', [
                new WorkflowStepDefinition('read_batch', 'Read', WorkflowStepType::Read, new LoopDummyStep(), concurrency: 2),
            ]),
        ]);
    }

    #[Test]
    public function itRefusesAConcurrencyOutsideALoop(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('only applies to the inner steps of a loop');

        self::workflow([
            new WorkflowStepDefinition('write', 'Write', WorkflowStepType::Write, new LoopDummyStep(), concurrency: 2),
        ]);
    }

    #[Test]
    public function itRefusesToReadALoopOrItsInnerStepsFromOutside(): void
    {
        try {
            self::workflow([
                self::loop('batches', [self::step('read_batch')]),
                new WorkflowStepDefinition('check', 'Check', WorkflowStepType::Write, new LoopDummyStep(), ['batches'], reads: ['read_batch']),
            ]);
            self::fail('Reading an inner step from outside its loop must be refused.');
        } catch (\InvalidArgumentException $exception) {
            self::assertStringContainsString('reads "read_batch", which is not one of its ancestors', $exception->getMessage());
        }

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('reads loop "batches", which declares no output: name the inner step whose records it needs with "output"');

        self::workflow([
            self::loop('batches', [self::step('read_batch')]),
            new WorkflowStepDefinition('check', 'Check', WorkflowStepType::Write, new LoopDummyStep(), ['batches'], reads: ['batches']),
        ]);
    }

    #[Test]
    public function aStepAfterALoopReadsTheLoopWhenItDeclaresAnOutput(): void
    {
        $definition = self::workflow([
            WorkflowStepDefinition::loop('batches', 'Batches', [self::step('read_batch'), self::step('summary', ['read_batch'])], maxIterations: 10, output: 'summary'),
            new WorkflowStepDefinition('check', 'Check', WorkflowStepType::Write, new LoopDummyStep(), ['batches'], reads: ['batches']),
        ]);

        self::assertSame('summary', $definition->step('batches')->loopConfiguration()?->output());
        self::assertSame(['batches'], $definition->step('check')->reads());
    }

    #[Test]
    public function itRefusesALoopOutputThatIsNotOneOfItsInnerSteps(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('loop "batches" output "open" is not one of its inner steps');

        self::workflow([
            self::step('open'),
            WorkflowStepDefinition::loop('batches', 'Batches', [self::step('read_batch')], maxIterations: 10, dependsOn: ['open'], output: 'open'),
        ]);
    }

    #[Test]
    public function itRefusesAJoinAsALoopOutput(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('output "done" is a join that does not forward its records');

        self::workflow([
            WorkflowStepDefinition::loop('batches', 'Batches', [
                self::step('read_batch'),
                self::step('write_a', ['read_batch']),
                self::step('write_b', ['read_batch']),
                WorkflowStepDefinition::join('done', 'Done', ['write_a', 'write_b']),
            ], maxIterations: 10, output: 'done'),
        ]);
    }

    #[Test]
    public function aJoinThatForwardsItsRecordsCanBeALoopOutput(): void
    {
        $definition = self::workflow([
            WorkflowStepDefinition::loop('batches', 'Batches', [
                self::step('read_batch'),
                self::step('write_a', ['read_batch']),
                self::step('write_b', ['read_batch']),
                WorkflowStepDefinition::join('done', 'Done', ['write_a', 'write_b'], forwardRecords: true),
            ], maxIterations: 10, output: 'done'),
        ]);

        self::assertSame('done', $definition->step('batches')->loopConfiguration()?->output());
    }

    #[Test]
    public function anInnerStepCannotReadTheOutputOfItsOwnLoop(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('inner step "summary" reads its own loop "batches"');

        self::workflow([
            WorkflowStepDefinition::loop('batches', 'Batches', [
                self::step('read_batch'),
                new WorkflowStepDefinition('summary', 'Summary', WorkflowStepType::Transform, new LoopDummyStep(), ['read_batch'], reads: ['batches']),
            ], maxIterations: 10, output: 'summary'),
        ]);
    }

    #[Test]
    public function itRefusesDuplicateCodesAcrossLoops(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('duplicate step code "read_batch"');

        self::workflow([
            self::loop('contacts', [self::step('read_batch')]),
            self::loop('companies', [self::step('read_batch')], ['contacts']),
        ]);
    }

    #[Test]
    public function itRefusesInconsistentLoopLimits(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('max in flight must be between 1 and its max iterations');

        WorkflowStepDefinition::loop('batches', 'Batches', [self::step('a')], maxIterations: 3, maxInFlight: 4);
    }

    #[Test]
    public function itRefusesALoopTypeWithoutLoopConfiguration(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('use WorkflowStepDefinition::loop()');

        new WorkflowStepDefinition('batches', 'Batches', WorkflowStepType::Loop, new LoopDummyStep());
    }

    #[Test]
    public function itDefinesAPollingStep(): void
    {
        $step = WorkflowStepDefinition::poll('export_ready', 'Export ready?', new LoopDummyStep(), everySeconds: 30, timeoutSeconds: 7200, dependsOn: ['request']);

        self::assertSame(WorkflowStepType::Poll, $step->typeEnum());
        self::assertSame(30, $step->pollConfiguration()?->everySeconds());
        self::assertSame(7200, $step->pollConfiguration()?->timeoutSeconds());
        self::assertSame(['request'], $step->dependsOn());
    }

    #[Test]
    public function itRefusesAPollingTimeoutShorterThanItsInterval(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('timeout must be at least its interval');

        WorkflowStepDefinition::poll('wait', 'Wait', new LoopDummyStep(), everySeconds: 60, timeoutSeconds: 30);
    }

    #[Test]
    public function itRefusesAnIdempotentPollingStep(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Polling step "wait" cannot be idempotent');

        new WorkflowStepDefinition(
            'wait',
            'Wait',
            WorkflowStepType::Poll,
            new LoopDummyStep(),
            idempotence: new WorkflowStepIdempotence('step_input_key'),
            poll: new \Fluxx\Workflow\Poll\WorkflowPollConfiguration(30, 60),
        );
    }

    #[Test]
    public function anIdleDriverAsksAgainAfterAPositiveDelay(): void
    {
        $idle = LoopControl::idle(30);

        self::assertTrue($idle->isIdle());
        self::assertFalse($idle->hasNext());
        self::assertSame(30, $idle->idleSeconds());
        self::assertFalse(LoopControl::done()->isIdle());

        $this->expectException(\InvalidArgumentException::class);
        LoopControl::idle(0);
    }

    #[Test]
    public function aJoinForwardsTheRecordsOfItsBranchesOnlyWhenAsked(): void
    {
        $forwarding = WorkflowStepDefinition::join('done', 'Done', ['a', 'b'], forwardRecords: true);
        $silent = WorkflowStepDefinition::join('done', 'Done', ['a', 'b']);
        $input = new WorkflowStepInput([
            new \Fluxx\Workflow\Step\WorkflowStepInputPayload('a', 'done', [['id' => 1]], [], []),
            new \Fluxx\Workflow\Step\WorkflowStepInputPayload('b', 'done', [['id' => 2]], [], []),
        ]);
        $context = (new \ReflectionClass(WorkflowContext::class))->newInstanceWithoutConstructor();

        self::assertTrue($forwarding->forwardsRecords());
        self::assertFalse($silent->forwardsRecords());
        self::assertSame([['id' => 1], ['id' => 2]], $forwarding->handler()->execute($context, $input)->records());
        self::assertSame([], $silent->handler()->execute($context, $input)->records());
    }

    #[Test]
    public function loopControlAndPollOutcomeSayWhatFollows(): void
    {
        $next = LoopControl::next(['offset' => 2000], total: 120);
        $done = LoopControl::done();

        self::assertTrue($next->hasNext());
        self::assertSame(['offset' => 2000], $next->cursor());
        self::assertSame(120, $next->total());
        self::assertFalse($done->hasNext());
        self::assertNull($done->cursor());

        self::assertTrue(PollOutcome::ready()->isReady());
        self::assertFalse(PollOutcome::notYet('Export at 64%')->isReady());
        self::assertSame('Export at 64%', PollOutcome::notYet('Export at 64%')->message());
    }

    private static function contactsWorkflow(): WorkflowDefinition
    {
        return self::workflow([
            self::step('open'),
            WorkflowStepDefinition::loop('batches', 'Contact batches', maxIterations: 500, dependsOn: ['open'], maxInFlight: 4, steps: [
                self::step('read_batch'),
                self::step('map', ['read_batch']),
                new WorkflowStepDefinition('write', 'Write', WorkflowStepType::Write, new LoopDummyStep(), ['map'], concurrency: 1),
            ]),
            self::step('check', ['batches']),
        ]);
    }

    /**
     * @param list<WorkflowStepDefinition> $steps
     */
    private static function workflow(array $steps): WorkflowDefinition
    {
        return new WorkflowDefinition('contacts', 'Contacts', 'CSV', 'Hubspot', $steps);
    }

    /**
     * @param list<string> $dependsOn
     */
    private static function step(string $code, array $dependsOn = []): WorkflowStepDefinition
    {
        return new WorkflowStepDefinition($code, ucfirst($code), WorkflowStepType::Transform, new LoopDummyStep(), $dependsOn);
    }

    /**
     * @param list<WorkflowStepDefinition> $steps
     * @param list<string>                 $dependsOn
     */
    private static function loop(string $code, array $steps, array $dependsOn = []): WorkflowStepDefinition
    {
        return WorkflowStepDefinition::loop($code, ucfirst($code), $steps, maxIterations: 10, dependsOn: $dependsOn);
    }

    /**
     * @param list<WorkflowStepDefinition> $steps
     *
     * @return list<string>
     */
    private static function codes(array $steps): array
    {
        return array_map(static fn (WorkflowStepDefinition $step): string => $step->code(), $steps);
    }
}
