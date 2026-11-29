<?php

declare(strict_types=1);

namespace Fluxx\Workflow\MessageHandler;

use Fluxx\Runtime\FluxxTransports;
use Fluxx\Workflow\Message\RunWorkflowStepMessage;
use Fluxx\Workflow\Runtime\FluxxRuntime;
use Fluxx\Workflow\Runtime\StepInProgress;
use Fluxx\Workflow\Runtime\WorkflowStepFailedException;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;
use Symfony\Component\Messenger\MessageBusInterface;

#[AsMessageHandler]
final readonly class RunWorkflowStepHandler
{
    public function __construct(
        private FluxxRuntime $fluxxRuntime,
        private MessageBusInterface $messageBus,
        private FluxxTransports $transports = new FluxxTransports(),
        private ?StepInProgress $stepInProgress = null,
    ) {
    }

    public function __invoke(RunWorkflowStepMessage $message): void
    {
        $this->stepInProgress?->start($message->runId(), $message->stepCode());

        try {
            $nextSteps = $this->fluxxRuntime->runStep($message->runId(), $message->stepCode(), $message->iteration());
        } catch (WorkflowStepFailedException $exception) {
            // Other iterations of a loop may go on after one of them failed.
            $this->dispatch($message->runId(), $exception->nextSteps());

            throw $exception;
        } finally {
            $this->stepInProgress?->end();
        }

        $this->dispatch($message->runId(), $nextSteps);
    }

    /**
     * @param list<array{code: string, type: string, iteration?: int|null, delay_ms?: int}> $nextSteps
     */
    private function dispatch(string $runId, array $nextSteps): void
    {
        // The run has started: its next steps go before the runs still waiting to start.
        foreach ($nextSteps as $nextStep) {
            StepMessageDispatcher::dispatch(
                $this->messageBus,
                $runId,
                $nextStep['code'],
                delayMilliseconds: $nextStep['delay_ms'] ?? 0,
                stamps: $this->transports->continuationStamps(),
                iteration: $nextStep['iteration'] ?? null,
            );
        }
    }
}
