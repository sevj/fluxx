<?php

declare(strict_types=1);

namespace Fluxx\Switchyard\Link;

use Fluxx\Workflow\Context\WorkflowContext;
use Fluxx\Workflow\Result\WorkflowStepResult;
use Fluxx\Workflow\Step\ExecutableWorkflowStepInterface;
use Fluxx\Workflow\Step\LinkedStepInterface;
use Fluxx\Workflow\Step\WorkflowStepInput;
use Switchyard\Contracts\Link\LinkEnd;
use Switchyard\Contracts\Link\LinkKind;

/**
 * The step "drop a file": its work gets the partner's Signalbox file channel (a Flysystem storage that
 * Signalbox wraps and records), and the workflow that uses it declares that it calls
 * "signalbox:channel:<channel>".
 *
 *     new FileDropStep('drop_shipments', 'parcelway', $parcelwayFiles, static function (FilesystemOperator $files, WorkflowContext $context, WorkflowStepInput $input): WorkflowStepResult { … })
 *
 * @experimental like switchyard-contracts' Link
 *
 * @template T of object
 */
final readonly class FileDropStep implements ExecutableWorkflowStepInterface, LinkedStepInterface
{
    /**
     * @param T                                                                   $files the channel's storage, a League\Flysystem\FilesystemOperator
     * @param \Closure(T, WorkflowContext, WorkflowStepInput): WorkflowStepResult $work
     */
    public function __construct(
        private string $code,
        private string $channel,
        private object $files,
        private \Closure $work,
        private ?string $name = null,
    ) {
        if (1 !== preg_match('/^[a-z][a-z0-9_]*$/', $channel)) {
            throw new \InvalidArgumentException(\sprintf('"%s" is not the name of a Signalbox file channel.', $channel));
        }
    }

    public static function staticCode(): string
    {
        return 'file_drop';
    }

    public function code(): string
    {
        return $this->code;
    }

    public function name(): string
    {
        return $this->name ?? \sprintf('Drop a file at %s', $this->channel);
    }

    public function channel(): string
    {
        return $this->channel;
    }

    public function execute(WorkflowContext $context, WorkflowStepInput $input): WorkflowStepResult
    {
        return ($this->work)($this->files, $context, $input);
    }

    public function linkTargets(): iterable
    {
        yield [LinkEnd::fromString('signalbox:channel:'.$this->channel), LinkKind::Calls];
    }
}
