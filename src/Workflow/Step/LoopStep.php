<?php

declare(strict_types=1);

namespace Fluxx\Workflow\Step;

use Fluxx\Workflow\Context\WorkflowContext;
use Fluxx\Workflow\Result\WorkflowStepResult;
use LogicException;

/**
 * Handler of a loop node. The loop never runs it: its inner steps do the work.
 *
 * @see \Fluxx\Workflow\WorkflowStepDefinition::loop()
 */
final readonly class LoopStep implements ExecutableWorkflowStepInterface
{
    public function __construct(
        private string $code,
        private string $name,
    ) {
    }

    public static function staticCode(): string
    {
        return 'loop';
    }

    public function code(): string
    {
        return $this->code;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function execute(WorkflowContext $context, WorkflowStepInput $input): WorkflowStepResult
    {
        throw new LogicException(sprintf('Loop "%s" runs its inner steps, never itself.', $this->code));
    }
}
