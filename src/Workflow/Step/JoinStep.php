<?php

declare(strict_types=1);

namespace Fluxx\Workflow\Step;

use Fluxx\Workflow\Context\WorkflowContext;
use Fluxx\Workflow\Result\WorkflowStepResult;

/**
 * Handler of a virtual step that does no work. It produces no records, unless it forwards
 * the records its branches send it.
 *
 * @see \Fluxx\Workflow\WorkflowStepDefinition::join()
 */
final readonly class JoinStep implements ExecutableWorkflowStepInterface
{
    public function __construct(
        private string $code,
        private string $name,
        private bool $forwardRecords = false,
    ) {
    }

    public static function staticCode(): string
    {
        return 'join';
    }

    public function code(): string
    {
        return $this->code;
    }

    public function name(): string
    {
        return $this->name;
    }

    public function forwardsRecords(): bool
    {
        return $this->forwardRecords;
    }

    public function execute(WorkflowContext $context, WorkflowStepInput $input): WorkflowStepResult
    {
        if (!$this->forwardRecords) {
            return new WorkflowStepResult();
        }

        return new WorkflowStepResult(records: $input->mergedRecords());
    }
}
