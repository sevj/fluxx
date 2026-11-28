<?php

declare(strict_types=1);

namespace Fluxx\Tests\Workflow\Relaunch;

use Fluxx\Workflow\Context\WorkflowContext;
use Fluxx\Workflow\Relaunch\WorkflowRelaunchMode;
use Fluxx\Workflow\Relaunch\WorkflowRelaunchPlanner;
use Fluxx\Workflow\Result\WorkflowStepResult;
use Fluxx\Workflow\Step\ExecutableWorkflowStepInterface;
use Fluxx\Workflow\Step\WorkflowStepInput;
use Fluxx\Workflow\WorkflowDefinition;
use Fluxx\Workflow\WorkflowStepDefinition;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class WorkflowRelaunchPlannerTest extends TestCase
{
    #[Test]
    public function itPlansAFullRelaunchFromRoots(): void
    {
        $plan = (new WorkflowRelaunchPlanner())->plan($this->definition(), WorkflowRelaunchMode::Full);

        self::assertSame(['read_contacts'], $plan->entryStepCodes());
        self::assertSame(
            ['read_contacts', 'split_contacts', 'transform_company', 'transform_person', 'link_contacts'],
            $plan->targetStepCodes(),
        );
        self::assertSame([], $plan->preservedStepCodes());
    }

    #[Test]
    public function itPlansAStepRelaunchWithPreservedAncestors(): void
    {
        $plan = (new WorkflowRelaunchPlanner())->plan($this->definition(), WorkflowRelaunchMode::Step, 'transform_person');

        self::assertSame(['transform_person'], $plan->entryStepCodes());
        self::assertSame(['transform_person', 'link_contacts'], $plan->targetStepCodes());
        self::assertSame(['read_contacts', 'split_contacts'], $plan->preservedStepCodes());
    }

    #[Test]
    public function aResumeKeepsACompletedSiblingBranchThatAStepRelaunchLeavesOut(): void
    {
        $plan = (new WorkflowRelaunchPlanner())->planResume(
            $this->definition(),
            ['read_contacts', 'split_contacts', 'transform_company'],
        );

        self::assertSame(WorkflowRelaunchMode::Resume, $plan->mode());
        self::assertSame(['transform_person'], $plan->entryStepCodes());
        self::assertSame(['transform_person', 'link_contacts'], $plan->targetStepCodes());
        self::assertSame(['read_contacts', 'split_contacts', 'transform_company'], $plan->preservedStepCodes());
    }

    #[Test]
    public function aResumeRestartsEveryFailedBranchAtOnce(): void
    {
        $plan = (new WorkflowRelaunchPlanner())->planResume($this->definition(), ['read_contacts', 'split_contacts']);

        self::assertSame(['transform_company', 'transform_person'], $plan->entryStepCodes());
        self::assertSame(['transform_company', 'transform_person', 'link_contacts'], $plan->targetStepCodes());
        self::assertSame(['read_contacts', 'split_contacts'], $plan->preservedStepCodes());
    }

    #[Test]
    public function aResumeRestartsFromTheRootsWhenNothingCompleted(): void
    {
        $plan = (new WorkflowRelaunchPlanner())->planResume($this->definition(), []);

        self::assertSame(['read_contacts'], $plan->entryStepCodes());
        self::assertSame([], $plan->preservedStepCodes());
    }

    #[Test]
    public function aResumeRefusesARunWhereEveryStepCompleted(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        (new WorkflowRelaunchPlanner())->planResume(
            $this->definition(),
            ['read_contacts', 'split_contacts', 'transform_company', 'transform_person', 'link_contacts'],
        );
    }

    private function definition(): WorkflowDefinition
    {
        $handler = new class implements ExecutableWorkflowStepInterface {
            public function code(): string
            {
                return 'stub';
            }

            public function name(): string
            {
                return 'Stub';
            }

            public static function staticCode(): string
            {
                return 'stub';
            }

            public function execute(WorkflowContext $context, WorkflowStepInput $input): WorkflowStepResult
            {
                return new WorkflowStepResult();
            }
        };

        return new WorkflowDefinition(
            code: 'contacts',
            name: 'Contacts',
            sourceSystem: 'CSV',
            targetSystem: 'Hubspot',
            steps: [
                new WorkflowStepDefinition('read_contacts', 'Read Contacts', 'read', $handler),
                new WorkflowStepDefinition('split_contacts', 'Split Contacts', 'splitter', $handler, ['read_contacts']),
                new WorkflowStepDefinition('transform_company', 'Transform Company', 'transform', $handler, ['split_contacts']),
                new WorkflowStepDefinition('transform_person', 'Transform Person', 'transform', $handler, ['split_contacts']),
                new WorkflowStepDefinition('link_contacts', 'Link Contacts', 'linker', $handler, ['transform_company', 'transform_person']),
            ],
        );
    }
}
