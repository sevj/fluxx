<?php

declare(strict_types=1);

namespace Fluxx\Ui;

use Fluxx\Entity\WorkflowPayload;
use Fluxx\Repository\WorkflowPayloadRepository;
use Fluxx\Repository\WorkflowStepRunRepository;
use Fluxx\StepType\StepTypeRegistry;
use Fluxx\Workflow\Check\CheckReport;
use Fluxx\Workflow\Check\CheckResult;
use Fluxx\Workflow\Payload\WorkflowPayloadStore;
use Fluxx\Workflow\SynchronizationRegistry;

final readonly class StepRunDetails
{
    public function __construct(
        private SynchronizationRegistry $registry,
        private StepTypeRegistry $stepTypeRegistry,
        private WorkflowStepRunRepository $workflowStepRunRepository,
        private WorkflowPayloadRepository $workflowPayloadRepository,
        private WorkflowPayloadStore $workflowPayloadStore,
    ) {
    }

    /**
     * @param int|null $iteration for an inner step of a loop, the batch to show; its latest one by default
     */
    public function forWorkflowRunAndStepCode(string $workflowCode, string $runId, string $stepCode, ?int $iteration = null): StepRunDetailView
    {
        $workflow = $this->registry->get($workflowCode);
        $definition = $workflow->definition();
        $stepDefinition = $this->resolveStep($workflowCode, $stepCode);
        $stepRun = $this->workflowStepRunRepository->findOneByWorkflowNameRunIdAndStepName($workflowCode, $runId, $stepCode, $iteration);

        if (null === $stepRun) {
            throw new \InvalidArgumentException(\sprintf('Step run "%s/%s/%s" was not found.', $workflowCode, $runId, $stepCode));
        }

        // A loop receives no input: the payloads aimed at it are its own output, listed once, as output.
        $inputPayloads = $definition->step($stepCode)->isLoop() ? [] : $this->buildPayloadViews(
            $this->workflowPayloadRepository->findByWorkflowRunAndTargetStepNameOrdered(
                $stepRun->workflowRun(),
                $stepCode,
                $stepRun->iteration(),
            ),
        );

        $outputPayloads = $this->buildPayloadViews(
            $this->workflowPayloadRepository->findBySourceStepRunOrdered($stepRun),
        );

        $checks = self::readChecks($stepRun->report());

        return new StepRunDetailView(
            workflowCode: $definition->code(),
            workflowName: $definition->name(),
            workflowSourceSystem: $definition->sourceSystem(),
            workflowTargetSystem: $definition->targetSystem(),
            runId: $stepRun->workflowRun()->runId(),
            workflowStatus: $stepRun->workflowRun()->status()->value,
            workflowLockKey: $stepRun->workflowRun()->lockKey(),
            workflowLockScope: $stepRun->workflowRun()->lockScope()?->value,
            workflowRelaunchMode: \is_string($stepRun->workflowRun()->relaunchMetadata()['mode'] ?? null) ? $stepRun->workflowRun()->relaunchMetadata()['mode'] : null,
            workflowOriginalRunId: \is_string($stepRun->workflowRun()->relaunchMetadata()['original_run_id'] ?? null) ? $stepRun->workflowRun()->relaunchMetadata()['original_run_id'] : null,
            workflowRestartStepCode: \is_string($stepRun->workflowRun()->relaunchMetadata()['restart_step_code'] ?? null) ? $stepRun->workflowRun()->relaunchMetadata()['restart_step_code'] : null,
            trigger: $stepRun->workflowRun()->trigger(),
            stepType: $stepDefinition['type'],
            stepTypeLabel: $stepDefinition['typeLabel'],
            stepTypeTone: $stepDefinition['typeTone'],
            stepTypeToneStyle: $stepDefinition['typeToneStyle'],
            stepCode: $stepDefinition['code'],
            stepName: $stepDefinition['name'],
            stepStatus: $stepRun->status()->value,
            processedCount: $stepRun->processedCount(),
            successCount: $stepRun->successCount(),
            errorCount: $stepRun->errorCount(),
            durationMs: $stepRun->durationMs(),
            memoryPeakBytes: $stepRun->memoryPeakBytes(),
            retryCount: $stepRun->retryCount(),
            lastRetryAt: $stepRun->lastRetryAt(),
            nextRetryAt: $stepRun->nextRetryAt(),
            createdAt: $stepRun->createdAt(),
            startedAt: $stepRun->startedAt(),
            finishedAt: $stepRun->finishedAt(),
            errorMessage: $stepRun->errorMessage(),
            errorCategory: self::readString($stepRun->errorPayload(), 'category'),
            errorCode: self::readString($stepRun->errorPayload(), 'code'),
            errorClass: self::readString($stepRun->errorPayload(), 'class'),
            errorContext: self::readArray($stepRun->errorPayload(), 'context'),
            errorOccurredAt: self::readDate($stepRun->errorPayload(), 'occurred_at'),
            idempotenceKey: $stepRun->idempotenceKey(),
            deduplicationStatus: $stepRun->deduplicationStatus()->value,
            deduplicatedFromRunId: $stepRun->deduplicatedFromStepRun()?->workflowRun()->runId(),
            deduplicatedFromStepCode: $stepRun->deduplicatedFromStepRun()?->stepName(),
            metadata: $stepRun->metadata(),
            inputPayloads: $inputPayloads,
            outputPayloads: $outputPayloads,
            checks: $checks ?? [],
            checkReportUnreadable: null === $checks,
            iteration: $stepRun->iteration(),
            loopCode: self::loopCodeOf($definition, $stepCode),
            loopCursor: $stepRun->loopCursor(),
            pollAttempts: $stepRun->pollAttempts(),
            pollMessage: $stepRun->pollMessage(),
        );
    }

    private static function loopCodeOf(\Fluxx\Workflow\WorkflowDefinition $definition, string $stepCode): ?string
    {
        try {
            return $definition->loopOf($stepCode)?->code();
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /**
     * @return array{type: string, typeLabel: string, typeTone: string, typeToneStyle: ?string, code: string, name: string}
     */
    private function resolveStep(string $workflowCode, string $stepCode): array
    {
        $definition = $this->registry->get($workflowCode)->definition();

        foreach ($definition->allSteps() as $step) {
            if ($step->code() === $stepCode) {
                $type = $this->stepTypeRegistry->get($step->type());

                return [
                    'type' => $step->type(),
                    'typeLabel' => $type->label(),
                    'typeTone' => $type->toneClass(),
                    'typeToneStyle' => $type->toneStyle(),
                    'code' => $step->code(),
                    'name' => $step->name(),
                ];
            }
        }

        throw new \InvalidArgumentException(\sprintf('Step "%s" is not registered for workflow "%s".', $stepCode, $workflowCode));
    }

    /**
     * @param array<string, mixed>|null $report
     *
     * @return list<CheckResult>|null null when a check report is stored but cannot be read
     */
    private static function readChecks(?array $report): ?array
    {
        try {
            return CheckReport::fromStored($report)?->results() ?? [];
        } catch (\InvalidArgumentException) {
            return null;
        }
    }

    /**
     * @param array<string, mixed>|null $payload
     */
    private static function readString(?array $payload, string $key): ?string
    {
        $value = $payload[$key] ?? null;

        return \is_string($value) && '' !== $value ? $value : null;
    }

    /**
     * @return array<string, mixed>|null
     */
    private static function readArray(?array $payload, string $key): ?array
    {
        if (!\is_array($payload)) {
            return null;
        }

        $value = $payload[$key] ?? null;

        if (!\is_array($value) || [] === $value) {
            return null;
        }

        return $value;
    }

    /**
     * @param array<string, mixed>|null $payload
     */
    private static function readDate(?array $payload, string $key): ?\DateTimeImmutable
    {
        $value = $payload[$key] ?? null;

        if (!\is_string($value)) {
            return null;
        }

        try {
            return new \DateTimeImmutable($value);
        } catch (\Exception) {
            return null;
        }
    }

    /**
     * Groups payloads by content hash so that output payloads sharing the same
     * deduplicated content blob are displayed as a single card listing all
     * target steps. Input payloads (one per upstream) are never grouped.
     *
     * @param list<WorkflowPayload> $payloads
     *
     * @return list<WorkflowPayloadView>
     */
    private function buildPayloadViews(array $payloads): array
    {
        $grouped = [];

        foreach ($payloads as $payload) {
            $hash = $payload->contentHash();

            if (!isset($grouped[$hash])) {
                $grouped[$hash] = [
                    'payload' => $payload,
                    'targetSteps' => [],
                ];
            }

            $grouped[$hash]['targetSteps'][] = $payload->targetStepName();
        }

        $views = [];

        foreach ($grouped as $entry) {
            $payload = $entry['payload'];

            $views[] = new WorkflowPayloadView(
                id: $payload->id() ?? 0,
                sequence: $payload->sequence(),
                recordCount: $payload->recordCount(),
                rawSize: $payload->rawSize(),
                storedSize: $payload->storedSize(),
                format: $payload->format(),
                compression: $payload->compression(),
                storageMode: $payload->storageMode(),
                contentHash: $payload->contentHash(),
                createdAt: $payload->createdAt(),
                metadata: $payload->metadata(),
                snapshot: $this->workflowPayloadStore->load($payload),
                targetSteps: $entry['targetSteps'],
            );
        }

        return $views;
    }
}
