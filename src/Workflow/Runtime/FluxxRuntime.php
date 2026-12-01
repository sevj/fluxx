<?php

declare(strict_types=1);

namespace Fluxx\Workflow\Runtime;

use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Fluxx\Entity\Enum\WorkflowLoopRunStatus;
use Fluxx\Entity\Enum\WorkflowRunStatus;
use Fluxx\Entity\Enum\WorkflowStepRunStatus;
use Fluxx\Entity\Enum\WorkflowStepType;
use Fluxx\Entity\WorkflowLoopRun;
use Fluxx\Entity\WorkflowPayload;
use Fluxx\Entity\WorkflowRun;
use Fluxx\Entity\WorkflowStepRun;
use Fluxx\Persistence\FluxxTables;
use Fluxx\Repository\WorkflowPayloadLookupInterface;
use Fluxx\Repository\WorkflowRunLookupInterface;
use Fluxx\Repository\WorkflowStepRunLookupInterface;
use Fluxx\Runtime\FluxxTransports;
use Fluxx\Workflow\Context\WorkflowContext;
use Fluxx\Workflow\Context\WorkflowContextFactory;
use Fluxx\Workflow\Error\BusinessWorkflowException;
use Fluxx\Workflow\Error\StepHeldException;
use Fluxx\Workflow\Error\WorkflowDeferralInterface;
use Fluxx\Workflow\Error\WorkflowErrorPayloadFactory;
use Fluxx\Workflow\Lock\WorkflowExecutionLockConflict;
use Fluxx\Workflow\Lock\WorkflowExecutionLockManagerInterface;
use Fluxx\Workflow\Loop\LoopAdvance;
use Fluxx\Workflow\Loop\LoopControl;
use Fluxx\Workflow\Loop\LoopScheduler;
use Fluxx\Workflow\Message\BuildRunReportMessage;
use Fluxx\Workflow\Payload\WorkflowPayloadStoreInterface;
use Fluxx\Workflow\Poll\PollOutcome;
use Fluxx\Workflow\Progress\StepProgressReporter;
use Fluxx\Workflow\Report\ReportCarryingExceptionInterface;
use Fluxx\Workflow\Report\Utf8;
use Fluxx\Workflow\Result\WorkflowStepResult;
use Fluxx\Workflow\Step\WorkflowStepInput;
use Fluxx\Workflow\Step\WorkflowStepInputPayload;
use Fluxx\Workflow\SynchronizationRegistry;
use Fluxx\Workflow\WorkflowDefinition;
use Fluxx\Workflow\WorkflowStepDefinition;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Switchyard\Contracts\Failure\RetryLaterFailure;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

final class FluxxRuntime
{
    private ?WorkflowStepResult $lastResult = null;

    private LoopScheduler $loopScheduler;

    public function __construct(
        private SynchronizationRegistry $registry,
        private EntityManagerInterface $entityManager,
        private WorkflowRunLookupInterface $workflowRunRepository,
        private WorkflowStepRunLookupInterface $workflowStepRunRepository,
        private WorkflowPayloadLookupInterface $workflowPayloadRepository,
        private WorkflowPayloadStoreInterface $workflowPayloadStore,
        private WorkflowContextFactory $workflowContextFactory,
        private WorkflowExecutionLockManagerInterface $workflowExecutionLockManager,
        private WorkflowErrorPayloadFactory $workflowErrorPayloadFactory,
        private WorkflowRunCompletionDecider $workflowRunCompletionDecider,
        private WorkflowCancellationSynchronizer $cancellationSynchronizer,
        private WorkflowRetryScheduler $retryScheduler,
        private WorkflowIdempotenceResolver $idempotenceResolver,
        private int $maxPayloadRecords = 1000,
        private ?StepProgressReporter $stepProgressReporter = null,
        private ?MessageBusInterface $messageBus = null,
        private LoggerInterface $logger = new NullLogger(),
        private FluxxTransports $transports = new FluxxTransports(),
        ?LoopScheduler $loopScheduler = null,
        private ?StepRateLimiter $rateLimiter = null,
        private FluxxTables $tables = new FluxxTables(),
        private int $lockConflictMaxWaitSeconds = 1800,
    ) {
        $this->loopScheduler = $loopScheduler ?? new LoopScheduler($entityManager, $workflowErrorPayloadFactory);
    }

    public function lastResult(): ?WorkflowStepResult
    {
        return $this->lastResult;
    }

    /**
     * @param int|null $iteration for an inner step of a loop, the iteration it runs for
     *
     * @return list<array{code: string, type: string, iteration?: int|null, delay_ms?: int}> steps to dispatch next,
     *                                                                                       after the given delay when there is one
     */
    public function runStep(string $runId, string $stepCode, ?int $iteration = null): array
    {
        $workflowRun = $this->getWorkflowRun($runId);

        if (\in_array($workflowRun->status(), [
            WorkflowRunStatus::Completed,
            WorkflowRunStatus::CompletedWithWarnings,
            WorkflowRunStatus::Failed,
            WorkflowRunStatus::PartiallyFailed,
            WorkflowRunStatus::Cancelled,
        ], true)) {
            return [];
        }

        $workflow = $this->registry->get($workflowRun->workflowName());
        $definition = $workflow->definition();
        $stepDefinition = $definition->step($stepCode);
        $loop = $definition->loopOf($stepCode);

        if ($stepDefinition->isLoop()) {
            return $this->startLoop($workflowRun, $definition, $stepDefinition);
        }

        $iteration = null === $loop ? null : $iteration;
        $existingStepRun = $this->workflowStepRunRepository->findLatestByWorkflowRunAndStepName($workflowRun, $stepCode, $iteration);

        // An inner step runs only once the loop has claimed it for this iteration.
        if (null !== $loop && (null === $iteration || null === $existingStepRun)) {
            return [];
        }

        if (true === $existingStepRun?->status()->isCompleted()) {
            return null === $loop ? $this->collectRunnableDownstreamSteps($workflowRun, $definition, $stepCode) : [];
        }

        // A failed step is final for this run: only a relaunch can execute it again.
        if (\in_array($existingStepRun?->status(), [WorkflowStepRunStatus::Running, WorkflowStepRunStatus::Failed], true)) {
            return [];
        }

        if (!$this->dependenciesAreSatisfied($workflowRun, $stepDefinition, $iteration)) {
            return [];
        }

        $context = $this->workflowContextFactory->createFromRun($workflowRun, $definition);
        $workflowRun->markRunning();
        $input = $this->buildStepInput($workflowRun, $definition, $stepDefinition, $existingStepRun);

        $stepRun = $this->prepareStepRun(
            workflowRun: $workflowRun,
            stepDefinition: $stepDefinition,
            position: $definition->positionOf($stepCode),
            existingStepRun: $existingStepRun,
        );

        // Another worker handling the same step message got there first: it runs the step and sends what follows.
        if (null === $stepRun) {
            $this->logger->info('Fluxx step {step} of run {run} is already handled by another worker.', ['step' => $stepCode, 'run' => $runId]);

            return [];
        }

        $stepStartedAt = hrtime(true);
        if (\function_exists('memory_reset_peak_usage')) {
            memory_reset_peak_usage();
        }

        try {
            if ($this->completeFromIdempotenceHit($workflowRun, $definition, $stepDefinition, $stepRun, $context, $input, $stepStartedAt)) {
                return $this->collectRunnableDownstreamSteps($workflowRun, $definition, $stepCode);
            }

            // A rate limit reached: the step waits, nothing is called.
            $this->rateLimiter?->acquire($stepDefinition);

            if ($stepDefinition->transactional()) {
                $this->entityManager->beginTransaction();
            }

            $this->stepProgressReporter?->start($workflowRun->runId(), $stepCode);

            try {
                $result = $stepDefinition->handler()->execute(
                    $context,
                    $input,
                );
            } finally {
                $this->stepProgressReporter?->finish();
            }

            $this->lastResult = $result;
            $checkReport = $result->checkReport();

            if (WorkflowStepType::Check === $stepDefinition->typeEnum() && ($checkReport?->results() ?? []) === []) {
                throw new BusinessWorkflowException(\sprintf('Check step "%s" returned no checks.', $stepCode), 'check_without_checks');
            }

            if (null !== $loop && null === $result->loop() && $definition->loopDriver($loop->code())->code() === $stepCode) {
                throw new BusinessWorkflowException(\sprintf('Step "%s" drives loop "%s" and returned no LoopControl.', $stepCode, $loop->code()), 'loop_without_control');
            }

            if (null !== $stepDefinition->pollConfiguration()) {
                $pollOutcome = $result->poll()
                    ?? throw new BusinessWorkflowException(\sprintf('Polling step "%s" returned no PollOutcome.', $stepCode), 'poll_without_outcome');

                if (!$pollOutcome->isReady()) {
                    return $this->waitForNextPoll($workflowRun, $definition, $stepDefinition, $stepRun, $pollOutcome, $result, $stepStartedAt);
                }
            }

            $loopControl = $result->loop();
            $loopHasNothingLeft = false;

            if (null !== $loop && true === $loopControl?->isIdle()) {
                $othersInFlight = $this->loopHasOtherStepsInFlight($workflowRun, $definition, $loop->code(), $stepRun);
                $quietBefore = ($stepRun->metadata()['loop_idle']['quiet'] ?? false) === true;

                // Nothing to read, and no batch in flight that could add work, at two checks in a row: the loop is over.
                if ($othersInFlight || !$quietBefore) {
                    return $this->waitBeforeAskingAgain(
                        $workflowRun,
                        $definition,
                        $stepDefinition,
                        $stepRun,
                        (new \DateTimeImmutable())->modify(\sprintf('+%d seconds', (int) $loopControl->idleSeconds())),
                        null,
                        $result,
                        $stepStartedAt,
                        ['loop_idle' => ['quiet' => !$othersInFlight, 'seconds' => $loopControl->idleSeconds()]],
                    );
                }

                // This request found no batch: the loop ends with the previous one, and nothing runs for this one.
                $loopControl = LoopControl::done();
                $loopHasNothingLeft = true;
            }

            $stepRun->replaceMetadata(($loopHasNothingLeft ? ['loop_end' => 'nothing_left'] : []) + $result->metadata());
            $stepRun->replaceReport($checkReport?->toArray() ?? $result->report()?->toArray());
            $this->idempotenceResolver->applyKey($stepDefinition, $stepRun, $context, $input);

            $chunkSize = $this->resolveChunkSize($stepDefinition);

            if (!$stepDefinition->transactional()) {
                $this->reconnectIfConnectionWasLost();
                $this->entityManager->beginTransaction();
            }

            foreach ($definition->downstreamSteps($stepCode) as $downstreamStep) {
                $output = $result->outputFor($downstreamStep->code());
                $metadataBase = [
                    'workflow_code' => $context->workflowCode(),
                    'source_step_code' => $stepRun->stepName(),
                    'step_metadata' => $output->metadata(),
                ];

                if (null === $chunkSize || \count($output->records()) <= $chunkSize) {
                    $this->workflowPayloadStore->storeStepInput(
                        workflowRun: $workflowRun,
                        sourceStepRun: $stepRun,
                        targetStepType: $downstreamStep->type(),
                        targetStepName: $downstreamStep->code(),
                        records: $output->records(),
                        recordCount: $output->recordCount(),
                        metadata: $metadataBase,
                    );

                    continue;
                }

                $chunkedMetadata = $metadataBase + [
                    'chunked' => true,
                    'chunk_size' => $chunkSize,
                ];

                foreach (array_chunk($output->records(), $chunkSize) as $chunkIndex => $chunk) {
                    $this->workflowPayloadStore->storeStepInput(
                        workflowRun: $workflowRun,
                        sourceStepRun: $stepRun,
                        targetStepType: $downstreamStep->type(),
                        targetStepName: $downstreamStep->code(),
                        records: $chunk,
                        recordCount: \count($chunk),
                        sequence: $chunkIndex + 1,
                        metadata: $chunkedMetadata,
                    );
                }
            }

            if (null !== $loop && $loop->loopConfiguration()?->output() === $stepCode) {
                $this->storeLoopOutput($workflowRun, $context, $loop, $stepRun, $result->records());
            }

            $warningCount = \count($checkReport?->deviations() ?? []);
            $markOutcome = $warningCount > 0 ? $stepRun->markCompletedWithWarnings(...) : $stepRun->markCompleted(...);
            $markOutcome(
                processedCount: $result->processedCount(),
                successCount: $result->successCount(),
                errorCount: $result->errorCount(),
                durationMs: $this->computeDurationMs($stepStartedAt),
                memoryPeakBytes: $this->measurePeakMemoryBytes(),
            );

            if ($warningCount > 0) {
                $this->addWarnings($workflowRun, $warningCount);
            }

            if ($this->cancellationSynchronizer->synchronizeIfNeeded($workflowRun)) {
                $this->entityManager->flush();
                $this->entityManager->commit();

                return [];
            }

            $loopAdvance = null === $loop ? null : $this->advanceLoop($workflowRun, $definition, $stepRun, $loopControl, $loopHasNothingLeft);
            $completed = $this->finalizeWorkflowRunState($workflowRun, $definition);
            $this->entityManager->flush();
            $this->entityManager->commit();

            if ($completed) {
                $this->requestReport($workflowRun, $definition);
            }

            if (null !== $loop && null !== $loopAdvance) {
                return $this->stepsAfterLoopAdvance($workflowRun, $definition, $loop->code(), $loopAdvance);
            }

            return $this->collectRunnableDownstreamSteps($workflowRun, $definition, $stepCode);
        } catch (\Throwable $throwable) {
            $this->rollbackIfActive();
            [$workflowRun, $stepRun] = $this->discardPendingChanges($workflowRun, $stepRun);

            return $this->handleStepError(
                workflowRun: $workflowRun,
                definition: $definition,
                stepDefinition: $stepDefinition,
                stepRun: $stepRun,
                throwable: $throwable,
                stepStartedAt: $stepStartedAt,
            );
        }
    }

    /**
     * What a step waits for, unless it is another run's lock it has waited for longer than
     * lock_conflict_max_wait_seconds: that conflict is then an error, as before Fluxx 2.2.
     *
     * @return array{\DateTimeImmutable, string}|null
     */
    private function heldFor(\Throwable $throwable, WorkflowStepRun $stepRun): ?array
    {
        $held = self::heldBy($throwable);
        if (null === $held) {
            return null;
        }

        if (null !== self::lockConflict($throwable)) {
            $previous = $stepRun->metadata()['held'] ?? null;
            $since = \is_array($previous) ? ($previous['lock_since'] ?? null) : null;
            if (\is_string($since) && new \DateTimeImmutable($since) < new \DateTimeImmutable(\sprintf('-%d seconds', $this->lockConflictMaxWaitSeconds))) {
                return null;
            }
        }

        return $held;
    }

    private static function lockConflict(\Throwable $throwable): ?WorkflowExecutionLockConflict
    {
        for ($cause = $throwable; null !== $cause; $cause = $cause->getPrevious()) {
            if ($cause instanceof WorkflowExecutionLockConflict) {
                return $cause;
            }
        }

        return null;
    }

    /**
     * When the step must wait rather than fail: one of its rate limits is reached, or what it called (Signalbox)
     * said when to try again (switchyard-contracts' RetryLaterFailure), even wrapped by the step.
     *
     * @return array{\DateTimeImmutable, string}|null
     */
    private static function heldBy(\Throwable $throwable): ?array
    {
        for ($cause = $throwable; null !== $cause; $cause = $cause->getPrevious()) {
            if ($cause instanceof StepHeldException || $cause instanceof RetryLaterFailure) {
                return [$cause->retryAt(), $cause->reason()];
            }
        }

        return null;
    }

    /**
     * @return list<array{code: string, type: string, iteration?: int|null, delay_ms?: int}>
     */
    private function handleStepError(
        WorkflowRun $workflowRun,
        WorkflowDefinition $definition,
        WorkflowStepDefinition $stepDefinition,
        WorkflowStepRun $stepRun,
        \Throwable $throwable,
        int $stepStartedAt,
    ): array {
        $errorPayload = $this->workflowErrorPayloadFactory->fromThrowable($throwable);
        $retryPolicy = $this->retryScheduler->resolvePolicy($definition, $stepDefinition);
        $durationMs = $this->computeDurationMs($stepStartedAt);
        $memoryPeakBytes = $this->measurePeakMemoryBytes();
        $report = $throwable instanceof ReportCarryingExceptionInterface ? $throwable->report() : null;
        $nextSteps = [];

        try {
            $this->reconnectIfConnectionWasLost();
            $this->entityManager->beginTransaction();

            $stepRun->replaceReport($report);

            $held = $this->heldFor($throwable, $stepRun);
            if (null !== $held) {
                [$until, $reason] = $held;
                $now = new \DateTimeImmutable();
                $until = max($until, $now->modify('+1 second'));
                $metadata = $stepRun->metadata();
                $previous = \is_array($metadata['held'] ?? null) ? $metadata['held'] : [];
                $metadata['held'] = [
                    // When it started waiting for another run's lock, for lock_conflict_max_wait_seconds; null otherwise.
                    'lock_since' => null === self::lockConflict($throwable) ? null : (\is_string($previous['lock_since'] ?? null) ? $previous['lock_since'] : $now->format(\DATE_ATOM)),
                    'count' => (\is_int($previous['count'] ?? null) ? $previous['count'] : 0) + 1,
                    'until' => $until->format(\DATE_ATOM),
                    'reason' => $reason,
                ];
                $stepRun->replaceMetadata($metadata);
                $stepRun->markHeld($until, $reason, $durationMs, $memoryPeakBytes);

                if (!$this->cancellationSynchronizer->synchronizeIfNeeded($workflowRun)) {
                    $this->finalizeWorkflowRunState($workflowRun, $definition);
                    $nextSteps = [[
                        'code' => $stepDefinition->code(),
                        'type' => $stepDefinition->type(),
                        'iteration' => $stepRun->iteration(),
                        'delay_ms' => max(1000, ($until->getTimestamp() - $now->getTimestamp()) * 1000),
                    ]];
                }
                $this->entityManager->flush();
                $this->entityManager->commit();

                return $nextSteps;
            }

            if ($throwable instanceof WorkflowDeferralInterface) {
                $this->retryScheduler->scheduleDeferral($workflowRun, $stepRun, $throwable, $throwable->getMessage(), $errorPayload, $durationMs, $memoryPeakBytes);
                $this->entityManager->flush();
                $this->entityManager->commit();

                return [];
            }

            if ($this->retryScheduler->scheduleIfNeeded($workflowRun, $stepRun, $retryPolicy, $throwable->getMessage(), $errorPayload, $durationMs, $memoryPeakBytes)) {
                $this->entityManager->flush();
                $this->entityManager->commit();

                return [];
            }

            $stepRun->markFailed(
                errorMessage: $throwable->getMessage(),
                errorCount: 1,
                durationMs: $durationMs,
                memoryPeakBytes: $memoryPeakBytes,
                errorPayload: $errorPayload,
            );

            // The other iterations in flight go on; the loop fails once they have finished.
            if (null !== $definition->loopOf($stepRun->stepName())) {
                $nextSteps = $this->advanceLoop($workflowRun, $definition, $stepRun, null)->nextSteps;
            }

            $this->finalizeWorkflowRunState($workflowRun, $definition, $throwable->getMessage(), $errorPayload);
            $this->entityManager->flush();
            $this->entityManager->commit();
        } catch (\Throwable $errorHandlingThrowable) {
            $this->rollbackIfActive();
            $this->recordFailureAgainstConnection(
                workflowRun: $workflowRun,
                stepRunId: $stepRun->id(),
                message: $throwable->getMessage(),
                durationMs: $durationMs,
                memoryPeakBytes: $memoryPeakBytes,
                report: $report,
                loopCode: $definition->loopOf($stepRun->stepName())?->code(),
                iteration: $stepRun->iteration(),
            );

            throw $errorHandlingThrowable;
        }

        throw new WorkflowStepFailedException($throwable, $nextSteps);
    }

    /**
     * The loop node became runnable: record its loop run and claim the driver of its first iteration.
     *
     * @return list<array{code: string, type: string, iteration: int}>
     */
    private function startLoop(WorkflowRun $workflowRun, WorkflowDefinition $definition, WorkflowStepDefinition $loop): array
    {
        if (!$this->dependenciesAreSatisfied($workflowRun, $loop)) {
            return [];
        }

        $this->entityManager->beginTransaction();

        try {
            $workflowRun->markRunning();
            $this->entityManager->flush();
            $advance = $this->loopScheduler->start(
                $workflowRun,
                $definition,
                $loop,
                $this->workflowStepRunRepository->lockRunAndFindStepRunsOrdered($workflowRun),
            );
            $this->entityManager->flush();
            $this->finalizeWorkflowRunState($workflowRun, $definition);
            $this->entityManager->flush();
            $this->entityManager->commit();
        } catch (\Throwable $throwable) {
            $this->rollbackIfActive();

            throw $throwable;
        }

        return $advance->nextSteps;
    }

    /**
     * Called in the transaction that saves the outcome of an inner step, once that outcome is flushed.
     */
    private function advanceLoop(WorkflowRun $workflowRun, WorkflowDefinition $definition, WorkflowStepRun $stepRun, ?LoopControl $control, bool $nothingLeft = false): LoopAdvance
    {
        $this->entityManager->flush();
        $advance = $this->loopScheduler->advance(
            $workflowRun,
            $definition,
            $stepRun,
            $control,
            $this->workflowStepRunRepository->lockRunAndFindStepRunsOrdered($workflowRun),
            $nothingLeft,
        );
        $this->entityManager->flush();

        return $advance;
    }

    /**
     * Whether another batch of the loop is still in flight: claimed, running, retrying or waiting. Read fresh, so that
     * a batch another worker finished in the meantime counts as done.
     */
    private function loopHasOtherStepsInFlight(WorkflowRun $workflowRun, WorkflowDefinition $definition, string $loopCode, WorkflowStepRun $stepRun): bool
    {
        $innerCodes = [];

        foreach ($definition->step($loopCode)->loopConfiguration()?->steps() ?? [] as $innerStep) {
            $innerCodes[$innerStep->code()] = true;
        }

        foreach ($this->workflowStepRunRepository->lockRunAndFindStepRunsOrdered($workflowRun) as $other) {
            if ($other->id() === $stepRun->id() || null === $other->iteration() || !isset($innerCodes[$other->stepName()])) {
                continue;
            }

            if (\in_array($other->status(), [WorkflowStepRunStatus::Pending, WorkflowStepRunStatus::Running, WorkflowStepRunStatus::Retrying, WorkflowStepRunStatus::Waiting], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return list<array{code: string, type: string, iteration?: int|null}>
     */
    private function stepsAfterLoopAdvance(WorkflowRun $workflowRun, WorkflowDefinition $definition, string $loopCode, LoopAdvance $advance): array
    {
        if (!$advance->completed()) {
            return $advance->nextSteps;
        }

        return [...$advance->nextSteps, ...$this->collectRunnableDownstreamSteps($workflowRun, $definition, $loopCode)];
    }

    /**
     * A polling step got "not yet": it waits, and is dispatched again after its interval.
     *
     * @return list<array{code: string, type: string, iteration: int|null, delay_ms: int}>
     */
    private function waitForNextPoll(
        WorkflowRun $workflowRun,
        WorkflowDefinition $definition,
        WorkflowStepDefinition $stepDefinition,
        WorkflowStepRun $stepRun,
        PollOutcome $outcome,
        WorkflowStepResult $result,
        int $stepStartedAt,
    ): array {
        $configuration = $stepDefinition->pollConfiguration() ?? throw new \LogicException(\sprintf('Step "%s" does not poll.', $stepDefinition->code()));
        $now = new \DateTimeImmutable();
        $firstAttemptAt = $stepRun->pollStartedAt() ?? $stepRun->startedAt() ?? $now;

        if ($now->getTimestamp() - $firstAttemptAt->getTimestamp() >= $configuration->timeoutSeconds()) {
            throw new BusinessWorkflowException(\sprintf('Polling step "%s" was still not ready after %d attempts in %d seconds%s', $stepDefinition->code(), $stepRun->pollAttempts() + 1, $configuration->timeoutSeconds(), null === $outcome->message() ? '.' : \sprintf(': %s', $outcome->message())), 'poll_timeout');
        }

        return $this->waitBeforeAskingAgain(
            $workflowRun,
            $definition,
            $stepDefinition,
            $stepRun,
            $outcome->retryAt() ?? $now->modify(\sprintf('+%d seconds', $configuration->everySeconds())),
            $outcome->message(),
            $result,
            $stepStartedAt,
        );
    }

    /**
     * The step waits, as `waiting`, and is dispatched again at $nextAttemptAt: a polling step got "not yet",
     * or the driver of a loop found no work while batches in flight may add some.
     *
     * @param array<string, mixed> $extraMetadata kept on the step run next to the metadata of the result
     *
     * @return list<array{code: string, type: string, iteration: int|null, delay_ms: int}>
     */
    private function waitBeforeAskingAgain(
        WorkflowRun $workflowRun,
        WorkflowDefinition $definition,
        WorkflowStepDefinition $stepDefinition,
        WorkflowStepRun $stepRun,
        \DateTimeImmutable $nextAttemptAt,
        ?string $message,
        WorkflowStepResult $result,
        int $stepStartedAt,
        array $extraMetadata = [],
    ): array {
        $now = new \DateTimeImmutable();
        $nextAttemptAt = max($nextAttemptAt, $now->modify('+1 second'));

        if (!$stepDefinition->transactional()) {
            $this->reconnectIfConnectionWasLost();
            $this->entityManager->beginTransaction();
        }

        $stepRun->replaceMetadata($extraMetadata + $result->metadata());
        $stepRun->markWaiting(
            nextAttemptAt: $nextAttemptAt,
            message: $message,
            durationMs: $this->computeDurationMs($stepStartedAt),
            memoryPeakBytes: $this->measurePeakMemoryBytes(),
        );

        if ($this->cancellationSynchronizer->synchronizeIfNeeded($workflowRun)) {
            $this->entityManager->flush();
            $this->entityManager->commit();

            return [];
        }

        $this->finalizeWorkflowRunState($workflowRun, $definition);
        $this->entityManager->flush();
        $this->entityManager->commit();

        return [[
            'code' => $stepDefinition->code(),
            'type' => $stepDefinition->type(),
            'iteration' => $stepRun->iteration(),
            'delay_ms' => max(1000, ($nextAttemptAt->getTimestamp() - $now->getTimestamp()) * 1000),
        ]];
    }

    private function completeFromIdempotenceHit(
        WorkflowRun $workflowRun,
        WorkflowDefinition $definition,
        WorkflowStepDefinition $stepDefinition,
        WorkflowStepRun $stepRun,
        WorkflowContext $context,
        WorkflowStepInput $input,
        int $stepStartedAt,
    ): bool {
        if (null === $stepDefinition->idempotence()) {
            return false;
        }

        $this->entityManager->beginTransaction();

        $completed = $this->idempotenceResolver->tryCompleteFromHit($workflowRun, $stepDefinition, $stepRun, $context, $input, $stepStartedAt);
        $runCompleted = false;

        if ($completed) {
            $runCompleted = $this->finalizeWorkflowRunState($workflowRun, $definition);
            $this->entityManager->flush();
        }

        $this->entityManager->commit();

        if ($runCompleted) {
            $this->requestReport($workflowRun, $definition);
        }

        return $completed;
    }

    /**
     * What the failed handler left in the unit of work must not be written with the failure.
     *
     * @return array{WorkflowRun, WorkflowStepRun}
     */
    private function discardPendingChanges(WorkflowRun $workflowRun, WorkflowStepRun $stepRun): array
    {
        try {
            $this->reconnectIfConnectionWasLost();
            $this->entityManager->clear();

            $reloadedRun = $this->workflowRunRepository->findOneByRunId($workflowRun->runId());
            $reloadedStepRun = null === $reloadedRun
                ? null
                : $this->workflowStepRunRepository->findLatestByWorkflowRunAndStepName($reloadedRun, $stepRun->stepName(), $stepRun->iteration());

            if (null !== $reloadedRun && null !== $reloadedStepRun) {
                return [$reloadedRun, $reloadedStepRun];
            }
        } catch (\Throwable) {
        }

        return [$workflowRun, $stepRun];
    }

    /**
     * The database may have dropped the connection while the handler was busy elsewhere.
     * Closing it makes the next statement open a new one, so the outcome of the step can be saved.
     */
    private function reconnectIfConnectionWasLost(): void
    {
        $connection = $this->entityManager->getConnection();

        if ($connection->isTransactionActive()) {
            return;
        }

        try {
            $connection->executeQuery($connection->getDatabasePlatform()->getDummySelectSQL());
        } catch (DbalException) {
            $connection->close();
        }
    }

    private function rollbackIfActive(): void
    {
        try {
            $connection = $this->entityManager->getConnection();

            if (!$connection->isTransactionActive()) {
                return;
            }

            try {
                $this->entityManager->rollback();
            } catch (\Throwable) {
                $connection->rollBack();
            }
        } catch (\Throwable) {
        }
    }

    private function recordFailureAgainstConnection(
        WorkflowRun $workflowRun,
        ?int $stepRunId,
        string $message,
        ?int $durationMs,
        ?int $memoryPeakBytes,
        ?array $report = null,
        ?string $loopCode = null,
        ?int $iteration = null,
    ): void {
        $workflowRunId = $workflowRun->id();

        if (null === $workflowRunId) {
            return;
        }

        $encodedReport = null === $report ? null : (json_encode(Utf8::scrub($report), \JSON_INVALID_UTF8_SUBSTITUTE | \JSON_PARTIAL_OUTPUT_ON_ERROR) ?: null);

        try {
            $connection = $this->entityManager->getConnection();

            if (null !== $stepRunId) {
                $connection->executeStatement(
                    'UPDATE '.$this->tables->name('workflow_step_run').' SET status = :step_status, error_message = :error_message, error_count = error_count + 1, duration_ms = COALESCE(duration_ms, :duration_ms), memory_peak_bytes = COALESCE(memory_peak_bytes, :memory_peak_bytes), report = :report WHERE id = :step_run_id AND status IN (:running_status, :retrying_status)',
                    [
                        'step_status' => WorkflowStepRunStatus::Failed->value,
                        'running_status' => WorkflowStepRunStatus::Running->value,
                        'retrying_status' => WorkflowStepRunStatus::Retrying->value,
                        'error_message' => $message,
                        'duration_ms' => $durationMs,
                        'memory_peak_bytes' => $memoryPeakBytes,
                        'report' => $encodedReport,
                        'step_run_id' => $stepRunId,
                    ],
                );
            }

            $hasCompletedStepRun = (bool) $connection->fetchOne(
                'SELECT 1 FROM '.$this->tables->name('workflow_step_run').' WHERE workflow_run_id = :workflow_run_id AND status IN (:completed_status, :completed_with_warnings_status) LIMIT 1',
                [
                    'workflow_run_id' => $workflowRunId,
                    'completed_status' => WorkflowStepRunStatus::Completed->value,
                    'completed_with_warnings_status' => WorkflowStepRunStatus::CompletedWithWarnings->value,
                ],
            );

            $connection->executeStatement(
                'UPDATE '.$this->tables->name('workflow_run').' SET status = :run_status, error_message = :error_message, finished_at = :finished_at WHERE id = :workflow_run_id',
                [
                    'run_status' => $hasCompletedStepRun ? WorkflowRunStatus::PartiallyFailed->value : WorkflowRunStatus::Failed->value,
                    'error_message' => $message,
                    'finished_at' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'),
                    'workflow_run_id' => $workflowRunId,
                ],
            );

            // The run ended: its loop, which the step belonged to, ends with it instead of staying open.
            if (null !== $loopCode) {
                $finishedAt = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
                $connection->executeStatement(
                    'UPDATE '.$this->tables->name('workflow_loop_run').' SET status = :failed, failed_iteration = COALESCE(failed_iteration, :iteration), finished_at = :finished_at WHERE workflow_run_id = :workflow_run_id AND loop_code = :loop_code AND status = :running',
                    [
                        'failed' => WorkflowLoopRunStatus::Failed->value,
                        'iteration' => $iteration,
                        'finished_at' => $finishedAt,
                        'workflow_run_id' => $workflowRunId,
                        'loop_code' => $loopCode,
                        'running' => WorkflowLoopRunStatus::Running->value,
                    ],
                );
                $connection->executeStatement(
                    'UPDATE '.$this->tables->name('workflow_step_run').' SET status = :failed, error_message = :error_message, finished_at = :finished_at WHERE workflow_run_id = :workflow_run_id AND step_name = :loop_code AND iteration IS NULL AND status IN (:running, :pending)',
                    [
                        'failed' => WorkflowStepRunStatus::Failed->value,
                        'error_message' => $message,
                        'finished_at' => $finishedAt,
                        'workflow_run_id' => $workflowRunId,
                        'loop_code' => $loopCode,
                        'running' => WorkflowStepRunStatus::Running->value,
                        'pending' => WorkflowStepRunStatus::Pending->value,
                    ],
                );
            }

            $this->workflowExecutionLockManager->releaseForRun($workflowRun, $hasCompletedStepRun ? 'partially_failed' : 'failed');
        } catch (\Throwable) {
        }
    }

    private function resolveChunkSize(WorkflowStepDefinition $stepDefinition): ?int
    {
        $stepOverride = $stepDefinition->chunkSize();

        if (null !== $stepOverride) {
            return $stepOverride > 0 ? $stepOverride : null;
        }

        return $this->maxPayloadRecords > 0 ? $this->maxPayloadRecords : null;
    }

    private function getWorkflowRun(string $runId): WorkflowRun
    {
        $workflowRun = $this->workflowRunRepository->findOneByRunId($runId);

        if (null === $workflowRun) {
            throw new \RuntimeException(\sprintf('Workflow run "%s" was not found.', $runId));
        }

        return $workflowRun;
    }

    private function prepareStepRun(
        WorkflowRun $workflowRun,
        WorkflowStepDefinition $stepDefinition,
        int $position,
        ?WorkflowStepRun $existingStepRun,
    ): ?WorkflowStepRun {
        // Relaunched, claimed by its loop, or asked again after "not yet".
        if (\in_array($existingStepRun?->status(), [WorkflowStepRunStatus::Relaunched, WorkflowStepRunStatus::Retrying, WorkflowStepRunStatus::Pending, WorkflowStepRunStatus::Waiting], true)) {
            if (!$this->claim($existingStepRun)) {
                return null;
            }

            $existingStepRun->markRunning();
            $this->entityManager->flush();

            return $existingStepRun;
        }

        $stepRun = new WorkflowStepRun(
            workflowRun: $workflowRun,
            stepType: $stepDefinition->type(),
            stepName: $stepDefinition->code(),
            position: $position,
        );
        $stepRun->markRunning();

        $this->entityManager->persist($stepRun);

        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException $exception) {
            // SQLite names the columns, PostgreSQL and MySQL the constraint, whose name follows the table prefix.
            if (!str_contains($exception->getMessage(), 'workflow_step_run_slot') && !str_contains($exception->getMessage(), 'iteration_key')) {
                throw $exception;
            }

            return null;
        }

        return $stepRun;
    }

    /**
     * Moves a step run that waits to running only if it still waits as this worker read it: of two workers
     * reading the same waiting step run, one updates it, the other finds it taken.
     */
    private function claim(WorkflowStepRun $stepRun): bool
    {
        return 1 === $this->entityManager->getConnection()->executeStatement(
            \sprintf('UPDATE %s SET status = ? WHERE id = ? AND status = ?', $this->tables->name('workflow_step_run')),
            [WorkflowStepRunStatus::Running->value, $stepRun->id(), $stepRun->status()->value],
        );
    }

    private function dependenciesAreSatisfied(WorkflowRun $workflowRun, WorkflowStepDefinition $stepDefinition, ?int $iteration = null): bool
    {
        if ([] === $stepDefinition->dependsOn()) {
            return true;
        }

        $completedDependencies = null === $iteration
            ? $this->workflowStepRunRepository->findCompletedByWorkflowRunAndStepNames($workflowRun, $stepDefinition->dependsOn())
            : $this->workflowStepRunRepository->findCompletedByWorkflowRunAndStepNames($workflowRun, $stepDefinition->dependsOn(), $iteration);

        foreach ($stepDefinition->dependsOn() as $dependencyCode) {
            if (!isset($completedDependencies[$dependencyCode])) {
                return false;
            }
        }

        return true;
    }

    private function buildStepInput(
        WorkflowRun $workflowRun,
        WorkflowDefinition $definition,
        WorkflowStepDefinition $stepDefinition,
        ?WorkflowStepRun $existingStepRun = null,
    ): WorkflowStepInput {
        $iteration = $existingStepRun?->iteration();

        // A join loads its input only when it forwards the records of its branches.
        if (WorkflowStepType::Join === $stepDefinition->typeEnum() && !$stepDefinition->forwardsRecords()) {
            return new WorkflowStepInput(iteration: $iteration);
        }

        $stepCode = $stepDefinition->code();
        $payloads = null === $iteration
            ? $this->workflowPayloadRepository->findByWorkflowRunAndTargetStepNameOrdered($workflowRun, $stepCode)
            : $this->workflowPayloadRepository->findByWorkflowRunAndTargetStepNameOrdered($workflowRun, $stepCode, $iteration);

        $inputs = [];

        foreach ($payloads as $payload) {
            $snapshot = $this->workflowPayloadStore->load($payload);

            $inputs[] = new WorkflowStepInputPayload(
                sourceStepCode: $payload->sourceStepRun()->stepName(),
                targetStepCode: $payload->targetStepName(),
                records: $this->extractRecordsFromSnapshot($snapshot),
                metadata: $this->extractStepMetadataFromSnapshot($snapshot),
                snapshot: $snapshot,
            );
        }

        return new WorkflowStepInput(
            payloads: $inputs,
            declaredReads: $stepDefinition->reads(),
            ancestorRecordsLoader: fn (string $ancestorCode): array => $this->loadAncestorRecords($workflowRun, $definition, $stepCode, $ancestorCode, $iteration),
            iteration: $iteration,
            loopCursor: $existingStepRun?->loopCursor(),
        );
    }

    /**
     * The output of one iteration, kept on the loop's own step run, aimed at the loop and numbered by iteration: what
     * pruning deletes (payloads aimed at inner steps) never touches it, and an iteration run again replaces its own.
     *
     * @param list<array<string, mixed>> $records
     */
    private function storeLoopOutput(WorkflowRun $workflowRun, WorkflowContext $context, WorkflowStepDefinition $loop, WorkflowStepRun $stepRun, array $records): void
    {
        $iteration = $stepRun->iteration() ?? throw new \LogicException(\sprintf('Output step "%s" of loop "%s" ran without an iteration.', $stepRun->stepName(), $loop->code()));
        $loopStepRun = $this->workflowStepRunRepository->findLatestByWorkflowRunAndStepName($workflowRun, $loop->code())
            ?? throw new \LogicException(\sprintf('Loop "%s" has no step run in run "%s".', $loop->code(), $workflowRun->runId()));

        $this->entityManager->createQueryBuilder()
            ->delete(WorkflowPayload::class, 'workflow_payload')
            ->where('workflow_payload.sourceStepRun = :loopStepRun')
            ->andWhere('workflow_payload.targetStepName = :loopCode')
            ->andWhere('workflow_payload.sequence = :iteration')
            ->setParameter('loopStepRun', $loopStepRun)
            ->setParameter('loopCode', $loop->code())
            ->setParameter('iteration', $iteration)
            ->getQuery()
            ->execute();

        $this->workflowPayloadStore->storeStepInput(
            workflowRun: $workflowRun,
            sourceStepRun: $loopStepRun,
            targetStepType: $loop->type(),
            targetStepName: $loop->code(),
            records: $records,
            recordCount: \count($records),
            sequence: $iteration,
            metadata: [
                'workflow_code' => $context->workflowCode(),
                'source_step_code' => $stepRun->stepName(),
                'loop_output' => ['loop' => $loop->code(), 'iteration' => $iteration],
            ],
        );
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadAncestorRecords(
        WorkflowRun $workflowRun,
        WorkflowDefinition $definition,
        string $stepCode,
        string $ancestorCode,
        ?int $iteration = null,
    ): array {
        if ($definition->step($ancestorCode)->isLoop()) {
            return $this->loadLoopOutput($workflowRun, $ancestorCode, $stepCode);
        }

        // An ancestor inside the same loop is read from the reader's own batch, never from another one in flight.
        $ancestorIteration = null !== $iteration && null !== $definition->loopOf($ancestorCode) ? $iteration : null;
        $ancestorStepRun = null === $ancestorIteration
            ? $this->workflowStepRunRepository->findLatestByWorkflowRunAndStepName($workflowRun, $ancestorCode)
            : $this->workflowStepRunRepository->findLatestByWorkflowRunAndStepName($workflowRun, $ancestorCode, $ancestorIteration);
        $payloads = null === $ancestorStepRun
            ? []
            : AncestorPayloadSelector::select($definition, $stepCode, $this->workflowPayloadRepository->findBySourceStepRunOrdered($ancestorStepRun));

        if ([] === $payloads) {
            throw new \RuntimeException(\sprintf('Step "%s" could not find the output of its ancestor "%s" in run "%s".', $stepCode, $ancestorCode, $workflowRun->runId()));
        }

        $records = [];

        foreach ($payloads as $payload) {
            foreach ($this->extractRecordsFromSnapshot($this->workflowPayloadStore->load($payload)) as $record) {
                $records[] = $record;
            }
        }

        return $records;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function loadLoopOutput(WorkflowRun $workflowRun, string $loopCode, string $readerCode): array
    {
        $loopStepRun = $this->workflowStepRunRepository->findLatestByWorkflowRunAndStepName($workflowRun, $loopCode);

        if (null === $loopStepRun) {
            throw new \RuntimeException(\sprintf('Step "%s" could not find the output of loop "%s" in run "%s".', $readerCode, $loopCode, $workflowRun->runId()));
        }

        $payloads = array_values(array_filter(
            $this->workflowPayloadRepository->findBySourceStepRunOrdered($loopStepRun),
            static fn (WorkflowPayload $payload): bool => $payload->targetStepName() === $loopCode,
        ));

        // A batch without its output (payloads pruned while the run went on) must not read as a batch with nothing.
        $loopRun = $this->entityManager->getRepository(WorkflowLoopRun::class)->findOneBy(['workflowRun' => self::loopProducer($this->entityManager, $loopStepRun)->workflowRun(), 'loopCode' => $loopCode]);
        $lastIteration = $loopRun?->lastIteration();
        $iterations = array_map(static fn (WorkflowPayload $payload): int => $payload->sequence(), $payloads);

        $expected = null !== $lastIteration && $lastIteration > 0 ? range(1, $lastIteration) : [];

        if (null !== $lastIteration && $iterations !== $expected) {
            throw new \RuntimeException(\sprintf('Step "%s" could not read the output of loop "%s" in run "%s": batches %s have none.', $readerCode, $loopCode, $workflowRun->runId(), implode(', ', array_diff($expected, $iterations)) ?: '?'));
        }

        $records = [];

        // Ordered by sequence, the iteration: batch 1 first, whatever order the batches finished in.
        foreach ($payloads as $payload) {
            foreach ($this->extractRecordsFromSnapshot($this->workflowPayloadStore->load($payload)) as $record) {
                $records[] = $record;
            }
        }

        return $records;
    }

    /**
     * The loop step run that ran the batches: for a loop a relaunch preserved, the one of the run it was preserved from.
     */
    private static function loopProducer(EntityManagerInterface $entityManager, WorkflowStepRun $stepRun): WorkflowStepRun
    {
        for ($depth = 0; $depth < 100; ++$depth) {
            $relaunch = $stepRun->metadata()['relaunch'] ?? null;
            $originalId = \is_array($relaunch) && ($relaunch['status'] ?? null) === 'preserved' ? ($relaunch['original_step_run_id'] ?? null) : null;
            $original = \is_int($originalId) ? $entityManager->find(WorkflowStepRun::class, $originalId) : null;

            if (!$original instanceof WorkflowStepRun) {
                return $stepRun;
            }

            $stepRun = $original;
        }

        return $stepRun;
    }

    /**
     * @param array<string, mixed> $snapshot
     *
     * @return list<array<string, mixed>>
     */
    private function extractRecordsFromSnapshot(array $snapshot): array
    {
        $records = $snapshot['records'] ?? [];

        return \is_array($records) ? $records : [];
    }

    /**
     * @param array<string, mixed> $snapshot
     *
     * @return array<string, mixed>
     */
    private function extractStepMetadataFromSnapshot(array $snapshot): array
    {
        $metadata = $snapshot['metadata'] ?? [];

        if (!\is_array($metadata)) {
            return [];
        }

        $stepMetadata = $metadata['step_metadata'] ?? $metadata;

        return \is_array($stepMetadata) ? $stepMetadata : [];
    }

    private function computeDurationMs(int $stepStartedAt): int
    {
        return max(0, (int) floor((hrtime(true) - $stepStartedAt) / 1_000_000));
    }

    private function measurePeakMemoryBytes(): int
    {
        return max(memory_get_peak_usage(true), memory_get_usage(true));
    }

    /**
     * @return list<array{code: string, type: string}>
     */
    private function collectRunnableDownstreamSteps(
        WorkflowRun $workflowRun,
        WorkflowDefinition $definition,
        string $stepCode,
    ): array {
        if ($this->cancellationSynchronizer->synchronizeIfNeeded($workflowRun)) {
            return [];
        }

        $runnable = [];
        $allowedStepCodes = array_flip($this->completionStepCodes($workflowRun, $definition));

        foreach ($definition->downstreamSteps($stepCode) as $downstreamStep) {
            if (!isset($allowedStepCodes[$downstreamStep->code()])) {
                continue;
            }

            if ($this->dependenciesAreSatisfied($workflowRun, $downstreamStep)) {
                $runnable[] = [
                    'code' => $downstreamStep->code(),
                    'type' => $downstreamStep->type(),
                ];
            }
        }

        return $runnable;
    }

    /**
     * Requested once the final status is committed, so the report reads it. Called within the step's
     * error handling, so a failed dispatch is only logged: it must never touch the completed run or step.
     */
    private function requestReport(WorkflowRun $workflowRun, WorkflowDefinition $definition): void
    {
        if (null === $definition->report() || null === $this->messageBus) {
            return;
        }

        try {
            // Part of finishing the run: it goes with the steps of started runs.
            $message = new BuildRunReportMessage($workflowRun->runId());
            $stamps = $this->transports->continuationStamps();
            $this->messageBus->dispatch([] === $stamps ? $message : new Envelope($message, $stamps));
        } catch (\Throwable $throwable) {
            $this->logger->error('The report of run "{run_id}" could not be requested: {message}. Build it with "fluxx:run:report {run_id}".', [
                'run_id' => $workflowRun->runId(),
                'message' => $throwable->getMessage(),
                'exception' => $throwable,
            ]);
        }
    }

    /**
     * @param array<string, mixed>|null $errorPayload
     *
     * @return bool whether the run has just completed, with or without warnings
     */
    private function finalizeWorkflowRunState(
        WorkflowRun $workflowRun,
        WorkflowDefinition $definition,
        ?string $errorMessage = null,
        ?array $errorPayload = null,
    ): bool {
        if ($this->cancellationSynchronizer->synchronizeIfNeeded($workflowRun)) {
            return false;
        }

        if (\in_array($workflowRun->status(), [
            WorkflowRunStatus::Completed,
            WorkflowRunStatus::CompletedWithWarnings,
            WorkflowRunStatus::Failed,
            WorkflowRunStatus::PartiallyFailed,
            WorkflowRunStatus::Cancelled,
        ], true)) {
            return false;
        }

        $this->entityManager->flush();

        $latestStepRunsByCode = [];
        $hasRetryingStep = false;
        $hasWaitingStep = false;
        $hasRunningStep = false;

        // Inner steps of loops have one step run per iteration: every one of them counts here.
        foreach ($this->workflowStepRunRepository->lockRunAndFindStepRunsOrdered($workflowRun) as $stepRun) {
            $latestStepRunsByCode[$stepRun->stepName()] = $stepRun;
            $hasRetryingStep = $hasRetryingStep || WorkflowStepRunStatus::Retrying === $stepRun->status();
            $hasWaitingStep = $hasWaitingStep || WorkflowStepRunStatus::Waiting === $stepRun->status();
            $hasRunningStep = $hasRunningStep || (WorkflowStepRunStatus::Running === $stepRun->status() && $stepRun->stepType() !== WorkflowStepType::Loop->value)
                || (WorkflowStepRunStatus::Pending === $stepRun->status() && null !== $stepRun->iteration());
        }

        if (null !== $workflowRun->id()) {
            $this->entityManager->refresh($workflowRun);
        }

        if (\in_array($workflowRun->status(), [
            WorkflowRunStatus::Completed,
            WorkflowRunStatus::CompletedWithWarnings,
            WorkflowRunStatus::Failed,
            WorkflowRunStatus::PartiallyFailed,
            WorkflowRunStatus::Cancelled,
        ], true)) {
            return false;
        }

        $decision = $this->workflowRunCompletionDecider->decide(
            $definition,
            $latestStepRunsByCode,
            $this->completionStepCodes($workflowRun, $definition),
        );

        if ($hasRetryingStep) {
            $workflowRun->markRetrying();

            return false;
        }

        if (null === $decision) {
            if ($hasWaitingStep && !$hasRunningStep) {
                $workflowRun->markWaiting();
            } else {
                $workflowRun->markRunning();
            }

            return false;
        }

        if (WorkflowRunStatus::Completed === $decision) {
            $workflowRun->markCompleted();
            $this->workflowExecutionLockManager->releaseForRun($workflowRun, 'completed');

            return true;
        }

        if (WorkflowRunStatus::CompletedWithWarnings === $decision) {
            $workflowRun->markCompletedWithWarnings();
            $this->workflowExecutionLockManager->releaseForRun($workflowRun, 'completed_with_warnings');

            return true;
        }

        $resolvedFailure = $this->resolveFailureDetails($latestStepRunsByCode);
        $message = $errorMessage ?? $resolvedFailure['message'];
        $payload = $errorPayload ?? $resolvedFailure['payload'];

        if (WorkflowRunStatus::PartiallyFailed === $decision) {
            $workflowRun->markPartiallyFailed($message, errorPayload: $payload);
            $this->workflowExecutionLockManager->releaseForRun($workflowRun, 'partially_failed');

            return false;
        }

        $workflowRun->markFailed($message, errorPayload: $payload);
        $this->workflowExecutionLockManager->releaseForRun($workflowRun, 'failed');

        return false;
    }

    /**
     * Incremented in SQL: parallel check steps each hold a stale copy of the run.
     */
    private function addWarnings(WorkflowRun $workflowRun, int $count): void
    {
        if (null === $workflowRun->id()) {
            $workflowRun->incrementWarningCount($count);

            return;
        }

        $this->entityManager->getConnection()->executeStatement(
            'UPDATE '.$this->tables->name('workflow_run').' SET warning_count = warning_count + :count WHERE id = :id',
            ['count' => $count, 'id' => $workflowRun->id()],
        );
    }

    /**
     * @param array<string, WorkflowStepRun> $latestStepRunsByCode
     *
     * @return array{message: ?string, payload: ?array}
     */
    private function resolveFailureDetails(array $latestStepRunsByCode): array
    {
        foreach ($latestStepRunsByCode as $stepRun) {
            if (WorkflowStepRunStatus::Failed !== $stepRun->status()) {
                continue;
            }

            return [
                'message' => $stepRun->errorMessage(),
                'payload' => $stepRun->errorPayload(),
            ];
        }

        return [
            'message' => null,
            'payload' => null,
        ];
    }

    /**
     * @return list<string>
     */
    private function completionStepCodes(WorkflowRun $workflowRun, WorkflowDefinition $definition): array
    {
        $targetStepCodes = $workflowRun->relaunchMetadata()['target_step_codes'] ?? null;

        if (!\is_array($targetStepCodes) || [] === $targetStepCodes) {
            return array_map(
                static fn (WorkflowStepDefinition $stepDefinition): string => $stepDefinition->code(),
                $definition->steps(),
            );
        }

        return array_values(array_filter(
            $targetStepCodes,
            static fn (mixed $stepCode): bool => \is_string($stepCode) && '' !== $stepCode,
        ));
    }
}
