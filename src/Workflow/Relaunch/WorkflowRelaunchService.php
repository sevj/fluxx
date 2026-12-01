<?php

declare(strict_types=1);

namespace Fluxx\Workflow\Relaunch;

use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Fluxx\Entity\Enum\WorkflowStepRunStatus;
use Fluxx\Entity\WorkflowLoopRun;
use Fluxx\Entity\WorkflowPayload;
use Fluxx\Entity\WorkflowRun;
use Fluxx\Entity\WorkflowStepRun;
use Fluxx\Repository\WorkflowPayloadLookupInterface;
use Fluxx\Repository\WorkflowRunLookupInterface;
use Fluxx\Repository\WorkflowStepRunLookupInterface;
use Fluxx\Workflow\Check\CheckReport;
use Fluxx\Workflow\Lock\WorkflowExecutionLockManagerInterface;
use Fluxx\Workflow\MessageHandler\StepMessageDispatcher;
use Fluxx\Workflow\Payload\WorkflowPayloadStoreInterface;
use Fluxx\Workflow\Runtime\AncestorPayloadSelector;
use Fluxx\Workflow\SynchronizationRegistry;
use Fluxx\Workflow\WorkflowDefinition;
use Symfony\Component\Messenger\MessageBusInterface;

final readonly class WorkflowRelaunchService
{
    public function __construct(
        private SynchronizationRegistry $registry,
        private EntityManagerInterface $entityManager,
        private MessageBusInterface $messageBus,
        private WorkflowRunLookupInterface $workflowRunRepository,
        private WorkflowStepRunLookupInterface $workflowStepRunRepository,
        private WorkflowPayloadLookupInterface $workflowPayloadRepository,
        private WorkflowPayloadStoreInterface $workflowPayloadStore,
        private WorkflowExecutionLockManagerInterface $workflowExecutionLockManager,
        private WorkflowRelaunchPlanner $workflowRelaunchPlanner,
    ) {
    }

    public function relaunch(
        string $originalRunId,
        WorkflowRelaunchMode $mode = WorkflowRelaunchMode::Full,
        ?string $restartStepCode = null,
        string $trigger = 'manual',
        ?string $reason = null,
        ?string $operatorUser = null,
        bool $force = false,
        ?int $fromIteration = null,
    ): string {
        $originalRun = $this->workflowRunRepository->findOneByRunId($originalRunId);

        if (null === $originalRun) {
            throw new \RuntimeException(\sprintf('Workflow run "%s" was not found.', $originalRunId));
        }

        if (RunPayloadsPrunedException::isPruned($originalRun->status())) {
            throw RunPayloadsPrunedException::forRun($originalRun->runId());
        }

        if (!$force && !$originalRun->status()->isRelaunchable()) {
            throw RunStillActiveException::fromStatus($originalRun->runId(), $originalRun->status());
        }

        $workflow = $this->registry->get($originalRun->workflowName());
        $definition = $workflow->definition();
        $allOriginalStepRuns = $this->workflowStepRunRepository->findByWorkflowRunOrdered($originalRun);
        $originalStepRuns = self::indexLatestStepRuns($allOriginalStepRuns);
        $plan = WorkflowRelaunchMode::Resume === $mode
            ? $this->workflowRelaunchPlanner->planResume(
                $definition,
                self::completedStepCodes($originalStepRuns),
                $this->loopResumeIterations($definition, $originalRun, $originalStepRuns, $allOriginalStepRuns),
            )
            : $this->workflowRelaunchPlanner->plan($definition, $mode, $restartStepCode, $fromIteration);
        $runId = self::generateRunId();
        $workflowRun = new WorkflowRun(
            runId: $runId,
            workflowName: $definition->code(),
            sourceSystem: $definition->sourceSystem(),
            targetSystem: $definition->targetSystem(),
            trigger: 'relaunch',
            batchId: $originalRun->batchId(),
            metadata: $this->buildRunMetadata(
                originalRun: $originalRun,
                plan: $plan,
                trigger: $trigger,
                reason: $reason,
                operatorUser: $operatorUser,
            ),
        );
        $workflowRun->markRelaunched();

        if (!$originalRun->status()->isRelaunchable()) {
            // Forcing means the operator knows the original run is stuck: it gives up its lock.
            $this->workflowExecutionLockManager->releaseForRun($originalRun, 'forced_relaunch');
            $this->entityManager->flush();
        }

        $this->workflowExecutionLockManager->acquire($workflowRun, $definition);

        $this->entityManager->persist($workflowRun);

        $clonedStepRuns = $this->clonePreservedStepRuns($workflowRun, $plan, $originalRun, $originalStepRuns);
        $this->createResetTargetStepRuns($workflowRun, $plan, $originalRun, $originalStepRuns, $clonedStepRuns);
        $this->cloneEntryPayloads($workflowRun, $definition, $plan, $originalRun, $originalStepRuns, $clonedStepRuns);
        $this->cloneReadPayloads($workflowRun, $definition, $plan, $originalRun, $originalStepRuns, $clonedStepRuns);
        $this->prepareLoopRestarts($workflowRun, $definition, $plan, $originalRun, $originalStepRuns, $allOriginalStepRuns, $clonedStepRuns);

        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException $exception) {
            throw $this->workflowExecutionLockManager->flushFailure($workflowRun, $exception);
        }

        try {
            foreach ($plan->entryStepCodes() as $entryStepCode) {
                StepMessageDispatcher::dispatch($this->messageBus, $runId, $entryStepCode);
            }
        } catch (\Throwable $throwable) {
            $workflowRun->markFailed($throwable->getMessage());
            $this->workflowExecutionLockManager->releaseForRun($workflowRun, 'dispatch_failed');
            $this->entityManager->flush();

            throw $throwable;
        }

        return $runId;
    }

    /**
     * @param list<WorkflowStepRun> $stepRuns
     *
     * @return array<string, WorkflowStepRun>
     */
    private static function indexLatestStepRuns(array $stepRuns): array
    {
        $indexed = [];

        foreach ($stepRuns as $stepRun) {
            $indexed[$stepRun->stepName()] = $stepRun;
        }

        return $indexed;
    }

    /**
     * For each loop that did not complete: its first incomplete iteration, where a resume picks it up again.
     *
     * @param array<string, WorkflowStepRun> $originalStepRuns
     * @param list<WorkflowStepRun>          $allOriginalStepRuns
     *
     * @return array<string, int>
     */
    private function loopResumeIterations(WorkflowDefinition $definition, WorkflowRun $originalRun, array $originalStepRuns, array $allOriginalStepRuns): array
    {
        $iterations = [];

        foreach ($definition->steps() as $step) {
            $loopRun = $step->isLoop() ? $this->findLoopRun($originalRun, $step->code()) : null;

            if (null === $loopRun || ($originalStepRuns[$step->code()] ?? null)?->status()->isCompleted() === true) {
                continue;
            }

            $terminals = self::innerStepRunsByIteration($allOriginalStepRuns, $definition->loopTerminal($step->code())->code());
            $iterations[$step->code()] = 1;

            for ($iteration = 1; $iteration <= $loopRun->openedCount(); ++$iteration) {
                $iterations[$step->code()] = $iteration;

                if (($terminals[$iteration] ?? null)?->status()->isCompleted() !== true) {
                    continue 2;
                }
            }

            // Every opened iteration completed: the next one starts from the cursor the last driver returned.
            $iterations[$step->code()] = null !== $loopRun->nextCursor() ? $loopRun->openedCount() + 1 : 1;
        }

        return $iterations;
    }

    /**
     * A loop resumed from iteration N keeps iterations 1 to N-1: their inner step runs are cloned, and its loop run
     * is recorded so that the driver of iteration N gets the cursor it had received, and the output of iterations 1 to
     * N-1, when the loop declares one, is carried onto the new loop step run.
     *
     * @param array<string, WorkflowStepRun> $originalStepRuns
     * @param list<WorkflowStepRun>          $allOriginalStepRuns
     * @param array<string, WorkflowStepRun> $clonedStepRuns
     */
    private function prepareLoopRestarts(
        WorkflowRun $workflowRun,
        WorkflowDefinition $definition,
        WorkflowRelaunchPlan $plan,
        WorkflowRun $originalRun,
        array $originalStepRuns,
        array $allOriginalStepRuns,
        array $clonedStepRuns,
    ): void {
        foreach ($plan->loopRestarts() as $loopCode => $fromIteration) {
            $loop = $definition->step($loopCode);
            $configuration = $loop->loopConfiguration() ?? throw new \RuntimeException(\sprintf('Step "%s" is not a loop.', $loopCode));
            $originalLoopRun = $this->findLoopRun($originalRun, $loopCode)
                ?? throw new \RuntimeException(\sprintf('Loop "%s" never started in run "%s": relaunch it from its first iteration.', $loopCode, $originalRun->runId()));
            $terminals = self::innerStepRunsByIteration($allOriginalStepRuns, $definition->loopTerminal($loopCode)->code());
            $drivers = self::innerStepRunsByIteration($allOriginalStepRuns, $definition->loopDriver($loopCode)->code());

            $cursor = match (true) {
                isset($drivers[$fromIteration]) => $drivers[$fromIteration]->loopCursor(),
                $fromIteration === $originalLoopRun->openedCount() + 1 && null !== $originalLoopRun->nextCursor() => $originalLoopRun->nextCursor(),
                default => throw new \RuntimeException(\sprintf('Iteration %d of loop "%s" was never opened in run "%s".', $fromIteration, $loopCode, $originalRun->runId())),
            };

            for ($iteration = 1; $iteration < $fromIteration; ++$iteration) {
                if (($terminals[$iteration] ?? null)?->status()->isCompleted() !== true) {
                    throw new \RuntimeException(\sprintf('Iteration %d of loop "%s" did not complete in run "%s": resume the loop from iteration %d at the latest.', $iteration, $loopCode, $originalRun->runId(), $iteration));
                }
            }

            $innerCodes = array_flip(array_map(static fn ($step): string => $step->code(), $configuration->steps()));

            foreach ($allOriginalStepRuns as $originalStepRun) {
                $iteration = $originalStepRun->iteration();

                if (null === $iteration || $iteration >= $fromIteration || !isset($innerCodes[$originalStepRun->stepName()])) {
                    continue;
                }

                $this->entityManager->persist($this->cloneCompletedStepRun($workflowRun, $definition, $originalRun, $originalStepRun));
            }

            $originalLoopStepRun = $originalStepRuns[$loopCode] ?? null;
            $loopStepRun = $clonedStepRuns[$loopCode] ?? null;

            if (null !== $configuration->output() && null !== $originalLoopStepRun && null !== $loopStepRun) {
                foreach ($this->workflowPayloadRepository->findBySourceStepRunOrdered($this->producerOf($originalLoopStepRun)) as $payload) {
                    if ($payload->targetStepName() === $loopCode && $payload->sequence() < $fromIteration) {
                        $this->clonePayload($workflowRun, $loopStepRun, $originalRun, $payload, ['status' => 'preserved_loop_output']);
                    }
                }
            }

            $this->entityManager->persist(WorkflowLoopRun::resumed(
                workflowRun: $workflowRun,
                loopCode: $loopCode,
                maxIterations: $configuration->maxIterations(),
                maxInFlight: $configuration->maxInFlight(),
                fromIteration: $fromIteration,
                cursor: $cursor,
                totalHint: $originalLoopRun->totalHint(),
            ));
        }
    }

    /**
     * Latest step run of one inner step, by iteration.
     *
     * @param list<WorkflowStepRun> $stepRuns
     *
     * @return array<int, WorkflowStepRun>
     */
    private static function innerStepRunsByIteration(array $stepRuns, string $stepCode): array
    {
        $byIteration = [];

        foreach ($stepRuns as $stepRun) {
            if ($stepRun->stepName() === $stepCode && null !== $stepRun->iteration()) {
                $byIteration[$stepRun->iteration()] = $stepRun;
            }
        }

        return $byIteration;
    }

    private function findLoopRun(WorkflowRun $workflowRun, string $loopCode): ?WorkflowLoopRun
    {
        /** @var WorkflowLoopRun|null $loopRun */
        $loopRun = $this->entityManager->createQueryBuilder()
            ->select('loop_run')
            ->from(WorkflowLoopRun::class, 'loop_run')
            ->where('loop_run.workflowRun = :workflowRun')
            ->andWhere('loop_run.loopCode = :loopCode')
            ->setParameter('workflowRun', $workflowRun)
            ->setParameter('loopCode', $loopCode)
            ->getQuery()
            ->getOneOrNullResult();

        return $loopRun;
    }

    /**
     * @param array<string, WorkflowStepRun> $stepRuns
     *
     * @return list<string>
     */
    private static function completedStepCodes(array $stepRuns): array
    {
        return array_keys(array_filter(
            $stepRuns,
            static fn (WorkflowStepRun $stepRun): bool => $stepRun->status()->isCompleted(),
        ));
    }

    /**
     * @param array<string, WorkflowStepRun> $originalStepRuns
     *
     * @return array<string, WorkflowStepRun>
     */
    private function clonePreservedStepRuns(
        WorkflowRun $workflowRun,
        WorkflowRelaunchPlan $plan,
        WorkflowRun $originalRun,
        array $originalStepRuns,
    ): array {
        $cloned = [];
        $definition = $this->registry->get($workflowRun->workflowName())->definition();

        foreach ($plan->preservedStepCodes() as $stepCode) {
            $originalStepRun = $originalStepRuns[$stepCode] ?? null;

            if (null === $originalStepRun) {
                throw new \RuntimeException(\sprintf('Unable to relaunch workflow "%s": preserved step "%s" was not found on run "%s".', $workflowRun->workflowName(), $stepCode, $originalRun->runId()));
            }

            $clonedStepRun = $this->cloneCompletedStepRun($workflowRun, $definition, $originalRun, $originalStepRun);
            $this->entityManager->persist($clonedStepRun);
            $cloned[$stepCode] = $clonedStepRun;
        }

        return $cloned;
    }

    /**
     * A completed step run of the original run, carried over as it was: counters, report, iteration and cursor.
     */
    private function cloneCompletedStepRun(
        WorkflowRun $workflowRun,
        WorkflowDefinition $definition,
        WorkflowRun $originalRun,
        WorkflowStepRun $originalStepRun,
    ): WorkflowStepRun {
        $clonedStepRun = new WorkflowStepRun(
            workflowRun: $workflowRun,
            stepType: $originalStepRun->stepType(),
            stepName: $originalStepRun->stepName(),
            position: $definition->positionOf($originalStepRun->stepName()),
            metadata: $this->buildPreservedStepMetadata($originalStepRun, $originalRun),
            iteration: $originalStepRun->iteration(),
            loopCursor: $originalStepRun->loopCursor(),
        );
        $clonedStepRun->markRunning($originalStepRun->startedAt());
        $hasWarnings = WorkflowStepRunStatus::CompletedWithWarnings === $originalStepRun->status();
        $markCompleted = $hasWarnings
            ? $clonedStepRun->markCompletedWithWarnings(...)
            : $clonedStepRun->markCompleted(...);

        $clonedStepRun->replaceReport($originalStepRun->report());

        if ($hasWarnings) {
            $workflowRun->incrementWarningCount($this->warningCountOf($originalStepRun));
        }

        $markCompleted(
            processedCount: $originalStepRun->processedCount(),
            successCount: $originalStepRun->successCount(),
            errorCount: $originalStepRun->errorCount(),
            durationMs: $originalStepRun->durationMs(),
            memoryPeakBytes: $originalStepRun->memoryPeakBytes(),
            finishedAt: $originalStepRun->finishedAt(),
        );

        return $clonedStepRun;
    }

    /**
     * A step completed with warnings counts its warning deviations, or one warning when it has no readable check report.
     */
    private function warningCountOf(WorkflowStepRun $stepRun): int
    {
        try {
            $deviations = \count(CheckReport::fromStored($stepRun->report())?->deviations() ?? []);
        } catch (\InvalidArgumentException) {
            $deviations = 0;
        }

        return max($deviations, 1);
    }

    /**
     * @param array<string, WorkflowStepRun> $originalStepRuns
     * @param array<string, WorkflowStepRun> $clonedStepRuns
     */
    private function createResetTargetStepRuns(
        WorkflowRun $workflowRun,
        WorkflowRelaunchPlan $plan,
        WorkflowRun $originalRun,
        array $originalStepRuns,
        array &$clonedStepRuns,
    ): void {
        $definition = $this->registry->get($workflowRun->workflowName())->definition();

        foreach ($plan->targetStepCodes() as $stepCode) {
            $stepDefinition = $definition->step($stepCode);
            $originalStepRun = $originalStepRuns[$stepCode] ?? null;
            $stepRun = new WorkflowStepRun(
                workflowRun: $workflowRun,
                stepType: $stepDefinition->type(),
                stepName: $stepCode,
                position: $definition->positionOf($stepCode),
                metadata: $this->buildTargetStepMetadata($plan, $originalRun, $originalStepRun),
            );
            $stepRun->markRelaunched();
            $this->entityManager->persist($stepRun);
            $clonedStepRuns[$stepCode] = $stepRun;
        }
    }

    /**
     * @param array<string, WorkflowStepRun> $originalStepRuns
     * @param array<string, WorkflowStepRun> $clonedStepRuns
     */
    private function cloneEntryPayloads(
        WorkflowRun $workflowRun,
        WorkflowDefinition $definition,
        WorkflowRelaunchPlan $plan,
        WorkflowRun $originalRun,
        array $originalStepRuns,
        array $clonedStepRuns,
    ): void {
        if (WorkflowRelaunchMode::Full === $plan->mode()) {
            return;
        }

        foreach ($plan->entryStepCodes() as $entryStepCode) {
            foreach ($definition->step($entryStepCode)->dependsOn() as $sourceStepCode) {
                $originalStepRun = $originalStepRuns[$sourceStepCode] ?? null;
                $sourceStepRun = $clonedStepRuns[$sourceStepCode] ?? null;

                if (null === $originalStepRun || null === $sourceStepRun) {
                    throw new \RuntimeException(\sprintf('Unable to relaunch workflow "%s": payload source step "%s" is missing from relaunch context.', $workflowRun->workflowName(), $sourceStepCode));
                }

                foreach ($this->workflowPayloadRepository->findBySourceStepRunOrdered($this->producerOf($originalStepRun)) as $payload) {
                    if ($payload->targetStepName() !== $entryStepCode) {
                        continue;
                    }

                    $this->clonePayload($workflowRun, $sourceStepRun, $originalRun, $payload, [
                        'status' => 'reused_input',
                        'entry_step_code' => $entryStepCode,
                    ]);
                }
            }
        }
    }

    /**
     * A preserved step run only holds the outputs its own relaunch needed: the step run that actually
     * executed, further back in the chain of relaunches, holds them all.
     */
    private function producerOf(WorkflowStepRun $stepRun): WorkflowStepRun
    {
        for ($depth = 0; $depth < 100; ++$depth) {
            $relaunch = $stepRun->metadata()['relaunch'] ?? null;
            $originalId = \is_array($relaunch) && ($relaunch['status'] ?? null) === 'preserved' ? ($relaunch['original_step_run_id'] ?? null) : null;
            $original = \is_int($originalId) ? $this->entityManager->find(WorkflowStepRun::class, $originalId) : null;

            if (!$original instanceof WorkflowStepRun) {
                return $stepRun;
            }

            if (RunPayloadsPrunedException::isPruned($original->workflowRun()->status())) {
                throw RunPayloadsPrunedException::forRun($original->workflowRun()->runId());
            }

            $stepRun = $original;
        }

        return $stepRun;
    }

    /**
     * A relaunched step must find the outputs it reads from preserved ancestors,
     * which are not regenerated and are not part of its direct input.
     *
     * @param array<string, WorkflowStepRun> $originalStepRuns
     * @param array<string, WorkflowStepRun> $clonedStepRuns
     */
    private function cloneReadPayloads(
        WorkflowRun $workflowRun,
        WorkflowDefinition $definition,
        WorkflowRelaunchPlan $plan,
        WorkflowRun $originalRun,
        array $originalStepRuns,
        array $clonedStepRuns,
    ): void {
        if (WorkflowRelaunchMode::Full === $plan->mode()) {
            return;
        }

        $cloned = [];

        $readers = [];

        // The inner steps of a relaunched loop read the outputs of the loop's ancestors too.
        foreach ($plan->targetStepCodes() as $targetStepCode) {
            $readers[] = $definition->step($targetStepCode);

            foreach ($definition->step($targetStepCode)->loopConfiguration()?->steps() ?? [] as $innerStep) {
                $readers[] = $innerStep;
            }
        }

        foreach ($readers as $reader) {
            $targetStepCode = $reader->code();

            foreach ($reader->reads() as $readCode) {
                $originalStepRun = $originalStepRuns[$readCode] ?? null;
                $sourceStepRun = $clonedStepRuns[$readCode] ?? null;

                if (
                    null === $originalStepRun
                    || null === $sourceStepRun
                    || !\in_array($readCode, $plan->preservedStepCodes(), true)
                ) {
                    continue;
                }

                $payloads = AncestorPayloadSelector::select(
                    $definition,
                    $targetStepCode,
                    $this->workflowPayloadRepository->findBySourceStepRunOrdered($this->producerOf($originalStepRun)),
                );

                foreach ($payloads as $payload) {
                    $target = $payload->targetStepName();

                    // Entry payloads are already cloned, and several steps may read the same output.
                    if (\in_array($target, $plan->entryStepCodes(), true) || isset($cloned[$readCode.'|'.$target.'|'.$payload->sequence()])) {
                        continue;
                    }

                    $cloned[$readCode.'|'.$target.'|'.$payload->sequence()] = true;

                    $this->clonePayload($workflowRun, $sourceStepRun, $originalRun, $payload, [
                        'status' => 'reused_ancestor_output',
                    ]);
                }
            }
        }
    }

    /**
     * @param array<string, mixed> $relaunchMetadata
     */
    private function clonePayload(
        WorkflowRun $workflowRun,
        WorkflowStepRun $sourceStepRun,
        WorkflowRun $originalRun,
        WorkflowPayload $payload,
        array $relaunchMetadata,
    ): void {
        $snapshot = $this->workflowPayloadStore->load($payload);
        $metadata = $snapshot['metadata'] ?? $payload->metadata();

        if (!\is_array($metadata)) {
            $metadata = $payload->metadata();
        }

        $metadata['relaunch'] = $relaunchMetadata + [
            'original_run_id' => $originalRun->runId(),
            'original_payload_id' => $payload->id(),
        ];

        $records = $snapshot['records'] ?? [];

        $this->workflowPayloadStore->storeStepInput(
            workflowRun: $workflowRun,
            sourceStepRun: $sourceStepRun,
            targetStepType: $payload->targetStepType(),
            targetStepName: $payload->targetStepName(),
            records: \is_array($records) ? $records : [],
            recordCount: $payload->recordCount(),
            sequence: $payload->sequence(),
            metadata: $metadata,
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function buildRunMetadata(
        WorkflowRun $originalRun,
        WorkflowRelaunchPlan $plan,
        string $trigger,
        ?string $reason,
        ?string $operatorUser,
    ): array {
        $metadata = $originalRun->metadata();
        unset($metadata['error'], $metadata['relaunch']);
        $metadata['relaunch'] = [
            'original_run_id' => $originalRun->runId(),
            'trigger' => $trigger,
            'reason' => $reason,
            'restart_step_code' => $plan->entryStepCodes()[0] ?? null,
            'entry_step_codes' => $plan->entryStepCodes(),
            'operator_user' => $operatorUser,
            'mode' => $plan->mode()->value,
            'target_step_codes' => $plan->targetStepCodes(),
            'strategy' => [
                'payloads' => WorkflowRelaunchMode::Full === $plan->mode() ? 'fresh' : 'reuse_existing_inputs',
                'downstream_payloads' => 'regenerate',
                'downstream_step_runs' => 'reset',
                'history' => 'preserved',
            ],
        ];

        return $metadata;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPreservedStepMetadata(WorkflowStepRun $originalStepRun, WorkflowRun $originalRun): array
    {
        $metadata = $originalStepRun->metadata();
        unset($metadata['error']);
        $metadata['relaunch'] = [
            'status' => 'preserved',
            'original_run_id' => $originalRun->runId(),
            'original_step_run_id' => $originalStepRun->id(),
        ];

        return $metadata;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildTargetStepMetadata(
        WorkflowRelaunchPlan $plan,
        WorkflowRun $originalRun,
        ?WorkflowStepRun $originalStepRun,
    ): array {
        return [
            'relaunch' => [
                'status' => 'reset',
                'mode' => $plan->mode()->value,
                'original_run_id' => $originalRun->runId(),
                'original_step_run_id' => $originalStepRun?->id(),
            ],
        ];
    }

    private static function generateRunId(): string
    {
        return bin2hex(random_bytes(16));
    }
}
