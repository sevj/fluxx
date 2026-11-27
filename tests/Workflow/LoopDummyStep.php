<?php

declare(strict_types=1);

namespace Fluxx\Tests\Workflow;

use Fluxx\Workflow\Context\WorkflowContext;
use Fluxx\Workflow\Loop\LoopControl;
use Fluxx\Workflow\Result\WorkflowStepResult;
use Fluxx\Workflow\Step\ExecutableWorkflowStepInterface;
use Fluxx\Workflow\Step\WorkflowStepInput;

final class LoopDummyStep implements ExecutableWorkflowStepInterface
{
    public static function staticCode(): string
    {
        return 'loop_dummy';
    }

    public function code(): string
    {
        return 'loop_dummy';
    }

    public function name(): string
    {
        return 'Loop dummy';
    }

    public function execute(WorkflowContext $context, WorkflowStepInput $input): WorkflowStepResult
    {
        return new WorkflowStepResult(loop: LoopControl::done());
    }
}
