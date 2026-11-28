<?php

declare(strict_types=1);

namespace Fluxx\Tests\Workflow;

use Fluxx\Entity\Enum\WorkflowStepType;
use Fluxx\Workflow\Context\WorkflowContext;
use Fluxx\Workflow\Loop\LoopControl;
use Fluxx\Workflow\Poll\PollOutcome;
use Fluxx\Workflow\Result\WorkflowStepResult;
use Fluxx\Workflow\Step\ExecutableWorkflowStepInterface;
use Fluxx\Workflow\Step\WorkflowStepIdempotence;
use Fluxx\Workflow\Step\WorkflowStepInput;
use Fluxx\Workflow\WorkflowDefinition;
use Fluxx\Workflow\WorkflowStepDefinition;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class WorkflowLoopDefinitionTest extends TestCase
{
    #[Test]
    public function a_loop_is_one_step_of_the_workflow_graph(): void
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
    public function graph_lookups_on_an_inner_step_stay_within_its_loop(): void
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
    public function an_inner_step_can_read_an_ancestor_of_its_loop(): void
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
    public function it_refuses_an_outer_step_depending_on_an_inner_step(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('an inner step of loop "batches": depend on the loop instead');

        self::workflow([
            self::loop('batches', [self::step('read_batch')]),
            self::step('check', ['read_batch']),
        ]);
    }

    #[Test]
    public function it_refuses_an_inner_step_depending_on_an_outer_step(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('outside the loop: put that dependency on the loop');

        self::workflow([
            self::step('open'),
            self::loop('batches', [self::step('read_batch', ['open'])]),
        ]);
    }

    #[Test]
    public function it_refuses_a_loop_with_several_drivers(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must start with a single inner step, its driver; found 2');

        self::workflow([
            self::loop('batches', [self::step('a'), self::step('b'), self::step('c', ['a', 'b'])]),
        ]);
    }

    #[Test]
    public function it_refuses_a_loop_with_several_terminal_steps(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must end with a single inner step; found 2');

        self::workflow([
            self::loop('batches', [self::step('a'), self::step('b', ['a']), self::step('c', ['a'])]),
        ]);
    }

    #[Test]
    public function it_refuses_nested_loops(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('loops cannot be nested');

        self::workflow([
            self::loop('outer', [self::loop('inner', [self::step('a')])]),
        ]);
    }

    #[Test]
    public function it_refuses_a_driver_that_cannot_return_a_loop_control(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('driver "wait" cannot be a poll step');

        self::workflow([
            self::loop('batches', [
                WorkflowStepDefinition::poll('wait', 'Wait', new LoopDummyStep(), everySeconds: 30, timeoutSeconds: 60),
                self::step('write', ['wait']),
            ]),
        ]);
    }

    #[Test]
    public function it_refuses_a_driver_running_several_iterations_at_once(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('each needs the cursor of the previous one');

        self::workflow([
            self::loop('batches', [
                new WorkflowStepDefinition('read_batch', 'Read', WorkflowStepType::Read, new LoopDummyStep(), concurrency: 2),
            ]),
        ]);
    }

    #[Test]
    public function it_refuses_a_concurrency_outside_a_loop(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('only applies to the inner steps of a loop');

        self::workflow([
            new WorkflowStepDefinition('write', 'Write', WorkflowStepType::Write, new LoopDummyStep(), concurrency: 2),
        ]);
    }

    #[Test]
    public function it_refuses_to_read_a_loop_or_its_inner_steps_from_outside(): void
    {
        try {
            self::workflow([
                self::loop('batches', [self::step('read_batch')]),
                new WorkflowStepDefinition('check', 'Check', WorkflowStepType::Write, new LoopDummyStep(), ['batches'], reads: ['read_batch']),
            ]);
            self::fail('Reading an inner step from outside its loop must be refused.');
        } catch (InvalidArgumentException $exception) {
            self::assertStringContainsString('reads "read_batch", which is not one of its ancestors', $exception->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('reads loop "batches", which produces no records');

        self::workflow([
            self::loop('batches', [self::step('read_batch')]),
            new WorkflowStepDefinition('check', 'Check', WorkflowStepType::Write, new LoopDummyStep(), ['batches'], reads: ['batches']),
        ]);
    }

    #[Test]
    public function it_refuses_duplicate_codes_across_loops(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('duplicate step code "read_batch"');

        self::workflow([
            self::loop('contacts', [self::step('read_batch')]),
            self::loop('companies', [self::step('read_batch')], ['contacts']),
        ]);
    }

    #[Test]
    public function it_refuses_inconsistent_loop_limits(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('max in flight must be between 1 and its max iterations');

        WorkflowStepDefinition::loop('batches', 'Batches', [self::step('a')], maxIterations: 3, maxInFlight: 4);
    }

    #[Test]
    public function it_refuses_a_loop_type_without_loop_configuration(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('use WorkflowStepDefinition::loop()');

        new WorkflowStepDefinition('batches', 'Batches', WorkflowStepType::Loop, new LoopDummyStep());
    }

    #[Test]
    public function it_defines_a_polling_step(): void
    {
        $step = WorkflowStepDefinition::poll('export_ready', 'Export ready?', new LoopDummyStep(), everySeconds: 30, timeoutSeconds: 7200, dependsOn: ['request']);

        self::assertSame(WorkflowStepType::Poll, $step->typeEnum());
        self::assertSame(30, $step->pollConfiguration()?->everySeconds());
        self::assertSame(7200, $step->pollConfiguration()?->timeoutSeconds());
        self::assertSame(['request'], $step->dependsOn());
    }

    #[Test]
    public function it_refuses_a_polling_timeout_shorter_than_its_interval(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('timeout must be at least its interval');

        WorkflowStepDefinition::poll('wait', 'Wait', new LoopDummyStep(), everySeconds: 60, timeoutSeconds: 30);
    }

    #[Test]
    public function it_refuses_an_idempotent_polling_step(): void
    {
        $this->expectException(InvalidArgumentException::class);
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
    public function an_idle_driver_asks_again_after_a_positive_delay(): void
    {
        $idle = LoopControl::idle(30);

        self::assertTrue($idle->isIdle());
        self::assertFalse($idle->hasNext());
        self::assertSame(30, $idle->idleSeconds());
        self::assertFalse(LoopControl::done()->isIdle());

        $this->expectException(InvalidArgumentException::class);
        LoopControl::idle(0);
    }

    #[Test]
    public function a_join_forwards_the_records_of_its_branches_only_when_asked(): void
    {
        $forwarding = WorkflowStepDefinition::join('done', 'Done', ['a', 'b'], forwardRecords: true);
        $silent = WorkflowStepDefinition::join('done', 'Done', ['a', 'b']);
        $input = new \Fluxx\Workflow\Step\WorkflowStepInput([
            new \Fluxx\Workflow\Step\WorkflowStepInputPayload('a', 'done', [['id' => 1]], [], []),
            new \Fluxx\Workflow\Step\WorkflowStepInputPayload('b', 'done', [['id' => 2]], [], []),
        ]);
        $context = (new \ReflectionClass(\Fluxx\Workflow\Context\WorkflowContext::class))->newInstanceWithoutConstructor();

        self::assertTrue($forwarding->forwardsRecords());
        self::assertFalse($silent->forwardsRecords());
        self::assertSame([['id' => 1], ['id' => 2]], $forwarding->handler()->execute($context, $input)->records());
        self::assertSame([], $silent->handler()->execute($context, $input)->records());
    }

    #[Test]
    public function loop_control_and_poll_outcome_say_what_follows(): void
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
     * @param list<string> $dependsOn
     */
    private static function loop(string $code, array $steps, array $dependsOn = []): WorkflowStepDefinition
    {
        return WorkflowStepDefinition::loop($code, ucfirst($code), $steps, maxIterations: 10, dependsOn: $dependsOn);
    }

    /**
     * @param list<WorkflowStepDefinition> $steps
     * @return list<string>
     */
    private static function codes(array $steps): array
    {
        return array_map(static fn (WorkflowStepDefinition $step): string => $step->code(), $steps);
    }
}
