<?php

declare(strict_types=1);

namespace Fluxx\Tests\Workflow\Runtime;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Exception\EntityManagerClosed;
use Fluxx\Entity\Enum\WorkflowRunStatus;
use Fluxx\Entity\Enum\WorkflowStepRunStatus;
use Fluxx\Entity\Enum\WorkflowStepType;
use Fluxx\Entity\WorkflowPayload;
use Fluxx\Entity\WorkflowPayloadContent;
use Fluxx\Entity\WorkflowRun;
use Fluxx\Entity\WorkflowStepRun;
use Fluxx\Repository\FluxxSettingLookupInterface;
use Fluxx\Repository\WorkflowPayloadLookupInterface;
use Fluxx\Repository\WorkflowRunLookupInterface;
use Fluxx\Settings\RuntimeSettingsManager;
use Fluxx\Tests\Fixture\InMemoryStepRunLookup;
use Fluxx\Tests\Fixture\RunInterruptingStep;
use Fluxx\Tests\Fixture\StubIdempotentStep;
use Fluxx\Workflow\Check\CheckOutcome;
use Fluxx\Workflow\Check\CheckReport;
use Fluxx\Workflow\Check\CheckResult;
use Fluxx\Workflow\Check\CheckStepInterface;
use Fluxx\Workflow\Context\WorkflowContext;
use Fluxx\Workflow\Context\WorkflowContextFactory;
use Fluxx\Workflow\Error\WorkflowErrorCategory;
use Fluxx\Workflow\Error\WorkflowErrorInterface;
use Fluxx\Workflow\Error\WorkflowErrorPayloadFactory;
use Fluxx\Workflow\Lock\WorkflowExecutionLockManagerInterface;
use Fluxx\Workflow\Message\BuildRunReportMessage;
use Fluxx\Workflow\Payload\WorkflowPayloadStoreInterface;
use Fluxx\Workflow\Progress\StepProgress;
use Fluxx\Workflow\Progress\StepProgressReporter;
use Fluxx\Workflow\Progress\StepProgressStoreInterface;
use Fluxx\Workflow\Report\ReportCarryingExceptionInterface;
use Fluxx\Workflow\Report\StepReport;
use Fluxx\Workflow\Report\WorkflowReportConfiguration;
use Fluxx\Workflow\Result\WorkflowStepResult;
use Fluxx\Workflow\Retry\WorkflowRetryBackoffStrategy;
use Fluxx\Workflow\Retry\WorkflowRetryPolicy;
use Fluxx\Workflow\Runtime\FluxxRuntime;
use Fluxx\Workflow\Runtime\WorkflowCancellationSynchronizer;
use Fluxx\Workflow\Runtime\WorkflowIdempotenceResolver;
use Fluxx\Workflow\Runtime\WorkflowRetryScheduler;
use Fluxx\Workflow\Runtime\WorkflowRunCompletionDecider;
use Fluxx\Workflow\Runtime\WorkflowStepFailedException;
use Fluxx\Workflow\Step\ExecutableWorkflowStepInterface;
use Fluxx\Workflow\Step\WorkflowStepInput;
use Fluxx\Workflow\SynchronizationRegistry;
use Fluxx\Workflow\WorkflowDefinition;
use Fluxx\Workflow\WorkflowInterface;
use Fluxx\Workflow\WorkflowStepDefinition;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\DelayStamp;

#[AllowMockObjectsWithoutExpectations]
final class FluxxRuntimeTest extends TestCase
{
    private WorkflowRunLookupInterface&MockObject $workflowRunRepository;
    private ?StepProgressReporter $stepProgressReporter = null;
    private ?\Psr\Log\LoggerInterface $logger = null;

    /** @var list<WorkflowPayload> */
    private array $sourcePayloads = [];
    private InMemoryStepRunLookup $stepRunLookup;

    /** @var list<string> */
    private array $transactionSequence = [];
    private WorkflowPayloadLookupInterface&MockObject $workflowPayloadRepository;
    private WorkflowPayloadStoreInterface&MockObject $workflowPayloadStore;
    private WorkflowExecutionLockManagerInterface&MockObject $workflowExecutionLockManager;
    private MessageBusInterface&MockObject $messageBus;
    private EntityManagerInterface&MockObject $entityManager;

    /** @var list<array{records: array, recordCount: int, sequence: int, metadata: array}> */
    private array $payloadCalls = [];

    private int $maxGlobalRetries = 10;
    private int $maxPayloadRecords = 1000;
    private ?\Closure $flushOverride = null;
    private ?\Closure $rollbackOverride = null;
    private FluxxRuntime $runtime;

    protected function setUp(): void
    {
        $this->workflowRunRepository = $this->createMock(WorkflowRunLookupInterface::class);
        $this->stepRunLookup = new InMemoryStepRunLookup();
        $this->workflowPayloadRepository = $this->createMock(WorkflowPayloadLookupInterface::class);
        $this->workflowPayloadStore = $this->createMock(WorkflowPayloadStoreInterface::class);
        $this->workflowExecutionLockManager = $this->createMock(WorkflowExecutionLockManagerInterface::class);
        $this->messageBus = $this->createMock(MessageBusInterface::class);
        $this->entityManager = $this->createMock(EntityManagerInterface::class);

        $persistedStepRuns = [];
        $this->entityManager->method('persist')->willReturnCallback(function (object $entity) use (&$persistedStepRuns): void {
            if ($entity instanceof WorkflowStepRun) {
                $this->stepRunLookup->add($entity);
                $persistedStepRuns[] = $entity;
            }
        });
        $this->entityManager->method('flush')->willReturnCallback(function (?object $entity = null) use (&$txActive): void {
            if (null !== $this->flushOverride) {
                ($this->flushOverride)();

                return;
            }
        });

        $txActive = false;
        $this->entityManager->method('beginTransaction')->willReturnCallback(function () use (&$txActive): void {
            $txActive = true;
            $this->transactionSequence[] = 'begin';
        });
        $this->entityManager->method('commit')->willReturnCallback(function () use (&$txActive): void {
            $txActive = false;
            $this->transactionSequence[] = 'commit';
        });
        $this->entityManager->method('rollback')->willReturnCallback(function () use (&$txActive): void {
            if (null !== $this->rollbackOverride) {
                ($this->rollbackOverride)();

                return;
            }

            $txActive = false;
            $this->transactionSequence[] = 'rollback';
        });

        $connection = $this->createMock(Connection::class);
        $connection->method('isTransactionActive')->willReturnCallback(static function () use (&$txActive): bool {
            return $txActive;
        });
        $this->entityManager->method('getConnection')->willReturn($connection);

        $this->workflowPayloadRepository->method('findByWorkflowRunAndTargetStepNameOrdered')->willReturn([]);
        $this->workflowPayloadRepository->method('findBySourceStepRunOrdered')->willReturnCallback(fn (): array => $this->sourcePayloads);

        $this->runtime = $this->buildRuntime($this->createRegistry());
    }

    private function buildRuntime(SynchronizationRegistry $registry): FluxxRuntime
    {
        $cancellationSynchronizer = new WorkflowCancellationSynchronizer($this->workflowRunRepository);
        $settingsLookup = $this->createMock(FluxxSettingLookupInterface::class);
        $settingsLookup->method('findValue')->willReturn(null);
        $runtimeSettingsManager = new RuntimeSettingsManager(
            $settingsLookup,
            1800,
            120,
            60,
            300,
            $this->maxGlobalRetries,
        );
        $retryScheduler = new WorkflowRetryScheduler($this->messageBus, $runtimeSettingsManager);
        $idempotenceResolver = new WorkflowIdempotenceResolver(
            $this->stepRunLookup,
            $this->workflowPayloadRepository,
            $this->workflowPayloadStore,
        );
        $errorPayloadFactory = new WorkflowErrorPayloadFactory();
        $completionDecider = new WorkflowRunCompletionDecider();
        $contextFactory = new WorkflowContextFactory();

        return new FluxxRuntime(
            registry: $registry,
            entityManager: $this->entityManager,
            workflowRunRepository: $this->workflowRunRepository,
            workflowStepRunRepository: $this->stepRunLookup,
            workflowPayloadRepository: $this->workflowPayloadRepository,
            workflowPayloadStore: $this->workflowPayloadStore,
            workflowContextFactory: $contextFactory,
            workflowExecutionLockManager: $this->workflowExecutionLockManager,
            workflowErrorPayloadFactory: $errorPayloadFactory,
            workflowRunCompletionDecider: $completionDecider,
            cancellationSynchronizer: $cancellationSynchronizer,
            retryScheduler: $retryScheduler,
            idempotenceResolver: $idempotenceResolver,
            maxPayloadRecords: $this->maxPayloadRecords,
            stepProgressReporter: $this->stepProgressReporter,
            messageBus: $this->messageBus,
            logger: $this->logger ?? new \Psr\Log\NullLogger(),
        );
    }

    #[Test]
    public function itBindsProgressReportingToTheRunningStepAndClearsItAfterwards(): void
    {
        $saved = [];
        $cleared = [];
        $store = new class($saved, $cleared) implements StepProgressStoreInterface {
            public function __construct(private array &$saved, private array &$cleared)
            {
            }

            public function save(string $runId, string $stepCode, StepProgress $progress): void
            {
                $this->saved[] = $stepCode.':'.$progress->done();
            }

            public function clear(string $runId, string $stepCode): void
            {
                $this->cleared[] = $stepCode;
            }

            public function forRun(string $runId): array
            {
                return [];
            }
        };
        $this->stepProgressReporter = new StepProgressReporter($store);
        $reporter = $this->stepProgressReporter;

        $handler = $this->createMock(ExecutableWorkflowStepInterface::class);
        $handler->method('execute')->willReturnCallback(static function () use ($reporter): WorkflowStepResult {
            $reporter->report(3, 9);

            return new WorkflowStepResult();
        });

        $this->registryWithHandler($handler);
        $workflowRun = $this->createWorkflowRun(WorkflowRunStatus::Running);
        $this->workflowRunRepository->method('findOneByRunId')->willReturn($workflowRun);

        $this->runtime->runStep('run-1', 'fetch');

        self::assertSame(['fetch:3'], $saved);
        self::assertSame(['fetch'], $cleared);
    }

    #[Test]
    public function itLetsAStepReadTheOutputOfADeclaredAncestor(): void
    {
        $workflowRun = $this->createWorkflowRun(WorkflowRunStatus::Running);
        $this->workflowRunRepository->method('findOneByRunId')->willReturn($workflowRun);
        $this->stepRunLookup->add($this->completedStep($workflowRun, 'first'));
        $this->stepRunLookup->add($this->completedStep($workflowRun, 'second'));

        $payload = $this->createStub(WorkflowPayload::class);
        $payload->method('targetStepName')->willReturn('second');
        $this->sourcePayloads = [$payload];
        $this->workflowPayloadStore->method('load')->willReturnCallback(static fn (WorkflowPayload $loaded): array => $loaded === $payload ? ['records' => [['id' => 7]]] : []);

        $read = null;
        $handler = $this->createMock(ExecutableWorkflowStepInterface::class);
        $handler->method('execute')->willReturnCallback(static function (WorkflowContext $context, WorkflowStepInput $input) use (&$read): WorkflowStepResult {
            $read = $input->recordsFromAncestor('first');

            return new WorkflowStepResult();
        });

        $this->runtime = $this->buildRuntime(new SynchronizationRegistry([$this->lineageWorkflow(new WorkflowStepDefinition('third', 'Third', WorkflowStepType::Read, $handler, ['second'], reads: ['first']))]));
        $this->runtime->runStep('run-1', 'third');

        self::assertSame([['id' => 7]], $read);
    }

    #[Test]
    public function itFailsTheStepWhenAnAncestorOutputCannotBeFound(): void
    {
        $workflowRun = $this->createWorkflowRun(WorkflowRunStatus::Running);
        $this->workflowRunRepository->method('findOneByRunId')->willReturn($workflowRun);
        $this->stepRunLookup->add($this->completedStep($workflowRun, 'first'));
        $this->stepRunLookup->add($this->completedStep($workflowRun, 'second'));

        $handler = $this->createMock(ExecutableWorkflowStepInterface::class);
        $handler->method('execute')->willReturnCallback(static function (WorkflowContext $context, WorkflowStepInput $input): WorkflowStepResult {
            $input->recordsFromAncestor('first');

            return new WorkflowStepResult();
        });

        $this->runtime = $this->buildRuntime(new SynchronizationRegistry([$this->lineageWorkflow(new WorkflowStepDefinition('third', 'Third', WorkflowStepType::Read, $handler, ['second'], reads: ['first']))]));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('could not find the output of its ancestor "first"');

        $this->runtime->runStep('run-1', 'third');
    }

    #[Test]
    public function itDoesNotLoadAnyInputForAJoinStep(): void
    {
        $workflowRun = $this->createWorkflowRun(WorkflowRunStatus::Running);
        $this->workflowRunRepository->method('findOneByRunId')->willReturn($workflowRun);
        $this->stepRunLookup->add($this->completedStep($workflowRun, 'first'));
        $this->stepRunLookup->add($this->completedStep($workflowRun, 'second'));
        $this->workflowPayloadStore->expects(self::never())->method('load');

        $this->runtime = $this->buildRuntime(new SynchronizationRegistry([$this->lineageWorkflow(WorkflowStepDefinition::join('third', 'Third', ['second']))]));
        $this->runtime->runStep('run-1', 'third');

        self::assertSame(WorkflowStepRunStatus::Completed, $this->stepRunLookup->findLatestByWorkflowRunAndStepName($workflowRun, 'third')?->status());
    }

    private function completedStep(WorkflowRun $workflowRun, string $code): WorkflowStepRun
    {
        $stepRun = new WorkflowStepRun($workflowRun, 'read', $code, 1);
        $stepRun->markRunning();
        $stepRun->markCompleted(processedCount: 1, successCount: 1, errorCount: 0);

        return $stepRun;
    }

    private function lineageWorkflow(WorkflowStepDefinition $third): WorkflowInterface
    {
        $noop = $this->createMock(ExecutableWorkflowStepInterface::class);
        $workflow = $this->createMock(WorkflowInterface::class);
        $workflow->method('definition')->willReturn(new WorkflowDefinition('fixture', 'Fixture', 'a', 'b', [
            new WorkflowStepDefinition('first', 'First', WorkflowStepType::Read, $noop),
            new WorkflowStepDefinition('second', 'Second', WorkflowStepType::Read, $noop, ['first']),
            $third,
        ]));

        return $workflow;
    }

    #[Test]
    public function downstreamRunsAfterWarningStep(): void
    {
        $workflowRun = $this->createWorkflowRun(WorkflowRunStatus::Running);
        $this->workflowRunRepository->method('findOneByRunId')->willReturn($workflowRun);
        $this->registryWithHandlerAndDownstream(new StubStepHandler(new WorkflowStepResult(records: [['id' => 1]], processedCount: 1, successCount: 1)));

        $warningStep = new WorkflowStepRun($workflowRun, 'read', 'fetch', 1);
        $warningStep->markRunning();
        $warningStep->markCompletedWithWarnings(processedCount: 1, successCount: 1);
        $this->stepRunLookup->add($warningStep);

        self::assertSame([['code' => 'write', 'type' => 'write']], $this->runtime->runStep('run-1', 'fetch'));

        $this->workflowExecutionLockManager->expects(self::once())->method('releaseForRun')->with($workflowRun, 'completed_with_warnings');

        $this->runtime->runStep('run-1', 'write');

        self::assertSame(WorkflowStepRunStatus::Completed, $this->stepRunLookup->findLatestByWorkflowRunAndStepName($workflowRun, 'write')?->status());
        self::assertSame(WorkflowRunStatus::CompletedWithWarnings, $workflowRun->status());
        self::assertGreaterThanOrEqual(1, $workflowRun->warningCount());
        self::assertTrue($workflowRun->status()->isRelaunchable());
        self::assertSame([], $this->runtime->runStep('run-1', 'write'));
    }

    #[Test]
    public function itReturnsNoStepsWhenRunIsAlreadyTerminal(): void
    {
        $workflowRun = $this->createWorkflowRun(WorkflowRunStatus::Completed);
        $this->workflowRunRepository->method('findOneByRunId')->willReturn($workflowRun);

        $result = $this->runtime->runStep('run-1', 'fetch');

        self::assertSame([], $result);
    }

    #[Test]
    public function itDoesNotResurrectARunMarkedTerminalDuringStepExecution(): void
    {
        $workflowRun = $this->createWorkflowRun(WorkflowRunStatus::Running);
        $this->workflowRunRepository->method('findOneByRunId')->willReturn($workflowRun);
        $this->workflowExecutionLockManager->expects(self::never())->method('releaseForRun');

        $this->registryWithHandler(new RunInterruptingStep($workflowRun));

        $this->runtime->runStep('run-1', 'fetch');

        self::assertSame(WorkflowRunStatus::Failed, $workflowRun->status());
    }

    #[Test]
    public function itExecutesARootStepAndMarksItCompleted(): void
    {
        $workflowRun = $this->createWorkflowRun(WorkflowRunStatus::Pending);
        $this->workflowRunRepository->method('findOneByRunId')->willReturn($workflowRun);

        $this->workflowExecutionLockManager->expects(self::once())->method('releaseForRun')->with($workflowRun, 'completed');

        $result = $this->runtime->runStep('run-1', 'fetch');

        self::assertSame(WorkflowRunStatus::Completed, $workflowRun->status());
        self::assertSame([], $result);
    }

    #[Test]
    public function noReportWithoutConfiguration(): void
    {
        $workflowRun = $this->createWorkflowRun(WorkflowRunStatus::Pending);
        $this->workflowRunRepository->method('findOneByRunId')->willReturn($workflowRun);
        $this->messageBus->expects(self::never())->method('dispatch');

        $this->runtime->runStep('run-1', 'fetch');

        self::assertSame(WorkflowRunStatus::Completed, $workflowRun->status());
    }

    #[Test]
    public function aCompletedRunRequestsItsReportOnceItsStatusIsCommitted(): void
    {
        $workflowRun = $this->createWorkflowRun(WorkflowRunStatus::Pending);
        $this->workflowRunRepository->method('findOneByRunId')->willReturn($workflowRun);
        $this->registryWithHandler(new StubResultStep(new WorkflowStepResult()), report: new WorkflowReportConfiguration());
        $sequenceAtDispatch = null;
        $this->messageBus->expects(self::once())
            ->method('dispatch')
            ->with(self::callback(static fn (object $message): bool => $message instanceof BuildRunReportMessage && 'run-1' === $message->runId()))
            ->willReturnCallback(function (object $message) use (&$sequenceAtDispatch): Envelope {
                $sequenceAtDispatch = $this->transactionSequence;

                return new Envelope($message);
            });

        $this->runtime->runStep('run-1', 'fetch');

        self::assertSame(WorkflowRunStatus::Completed, $workflowRun->status());
        self::assertSame('commit', end($sequenceAtDispatch));
    }

    #[Test]
    public function aFailedReportRequestLeavesTheCompletedRunAndStepUntouched(): void
    {
        $workflowRun = $this->createWorkflowRun(WorkflowRunStatus::Pending);
        $this->workflowRunRepository->method('findOneByRunId')->willReturn($workflowRun);
        $logged = [];
        $this->logger = new class($logged) extends \Psr\Log\AbstractLogger {
            public function __construct(private array &$logged)
            {
            }

            public function log($level, \Stringable|string $message, array $context = []): void
            {
                $this->logged[] = [$level, $message, $context['run_id'] ?? null];
            }
        };
        $report = StepReport::objects('Contacts')->created(2);
        $this->registryWithHandler(new StubResultStep(new WorkflowStepResult(report: $report)), report: new WorkflowReportConfiguration());
        $this->messageBus->expects(self::once())
            ->method('dispatch')
            ->with(self::isInstanceOf(BuildRunReportMessage::class))
            ->willThrowException(new \RuntimeException('Redis is down'));
        $this->workflowExecutionLockManager->expects(self::once())->method('releaseForRun')->with($workflowRun, 'completed');

        $next = $this->runtime->runStep('run-1', 'fetch');

        $stepRun = $workflowRun->stepRuns()->first();
        self::assertSame([], $next);
        self::assertSame(WorkflowRunStatus::Completed, $workflowRun->status());
        self::assertSame(WorkflowStepRunStatus::Completed, $stepRun->status());
        self::assertSame(0, $stepRun->retryCount());
        self::assertSame($report->toArray(), $stepRun->report());
        self::assertNotContains('rollback', $this->transactionSequence);
        self::assertSame([['error', 'The report of run "{run_id}" could not be requested: {message}. Build it with "fluxx:run:report {run_id}".', 'run-1']], $logged);
    }

    #[Test]
    public function aRunCompletedWithWarningsRequestsItsReport(): void
    {
        $workflowRun = $this->createWorkflowRun(WorkflowRunStatus::Pending);
        $this->workflowRunRepository->method('findOneByRunId')->willReturn($workflowRun);
        $report = (new CheckReport())->add(new CheckResult('Main role set', CheckOutcome::Deviation, '4', '3'));
        $this->registryWithCheck(new StubCheckStep(new WorkflowStepResult(checkReport: $report)), report: new WorkflowReportConfiguration());
        $this->messageBus->expects(self::once())
            ->method('dispatch')
            ->with(self::isInstanceOf(BuildRunReportMessage::class))
            ->willReturnCallback(static fn (object $message): Envelope => new Envelope($message));

        $this->runtime->runStep('run-1', 'verify');

        self::assertSame(WorkflowRunStatus::CompletedWithWarnings, $workflowRun->status());
    }

    #[Test]
    public function aFailedRunRequestsNoReport(): void
    {
        $workflowRun = $this->createWorkflowRun(WorkflowRunStatus::Pending);
        $this->workflowRunRepository->method('findOneByRunId')->willReturn($workflowRun);
        $this->registryWithCheck(new StubCheckStep(new WorkflowStepResult(checkReport: new CheckReport())), report: new WorkflowReportConfiguration());
        $this->messageBus->expects(self::never())->method('dispatch');

        try {
            $this->runtime->runStep('run-1', 'verify');
        } catch (WorkflowStepFailedException) {
        }

        self::assertSame(WorkflowRunStatus::Failed, $workflowRun->status());
    }

    #[Test]
    public function reportIsStoredOnStepRun(): void
    {
        $workflowRun = $this->createWorkflowRun(WorkflowRunStatus::Pending);
        $this->workflowRunRepository->method('findOneByRunId')->willReturn($workflowRun);
        $report = StepReport::objects('Contacts')->read(5)->created(2);
        $this->registryWithHandler(new StubResultStep(new WorkflowStepResult(report: $report)));

        $this->runtime->runStep('run-1', 'fetch');

        self::assertSame($report->toArray(), $workflowRun->stepRuns()->first()->report());
    }

    #[Test]
    public function aStepWithoutReportStoresNone(): void
    {
        $workflowRun = $this->createWorkflowRun(WorkflowRunStatus::Pending);
        $this->workflowRunRepository->method('findOneByRunId')->willReturn($workflowRun);

        $this->runtime->runStep('run-1', 'fetch');

        self::assertNull($workflowRun->stepRuns()->first()->report());
    }

    #[Test]
    public function idempotenceHitKeepsReport(): void
    {
        $workflowRun = $this->createWorkflowRun(WorkflowRunStatus::Pending);
        $this->workflowRunRepository->method('findOneByRunId')->willReturn($workflowRun);
        $this->registryWithHandler(new StubIdempotentStep('contact-1'), withIdempotence: true);

        $sourceRun = new WorkflowRun(runId: 'run-source', workflowName: 'fixture', sourceSystem: 'src', targetSystem: 'tgt', trigger: 'manual');
        $sourceRun->markCompleted();
        $sourceStepRun = $this->createCompletedStepRun($sourceRun);
        $reportArray = StepReport::objects('Contacts')->read(7)->toArray();
        $sourceStepRun->replaceReport($reportArray);
        $this->stepRunLookup->addCompleted($sourceStepRun, 'fixture', 'fetch', 'contact-1');

        $this->runtime->runStep('run-1', 'fetch');

        self::assertSame($reportArray, $workflowRun->stepRuns()->first()->report());
    }

    #[Test]
    public function deviationsNeverFailTheStep(): void
    {
        $workflowRun = $this->createWorkflowRun(WorkflowRunStatus::Pending);
        $this->workflowRunRepository->method('findOneByRunId')->willReturn($workflowRun);
        $report = (new CheckReport())
            ->add(new CheckResult('Companies present', CheckOutcome::Deviation, '12', '10', ['k-1', 'k-2']))
            ->add(new CheckResult('Main role set', CheckOutcome::Deviation, '4', '3'))
            ->add(new CheckResult('Contacts present', CheckOutcome::Ok, '5', '5'));
        $this->registryWithCheck(new StubCheckStep(new WorkflowStepResult(checkReport: $report)), new WorkflowRetryPolicy(maxRetries: 3, delaySeconds: 60));

        $this->runtime->runStep('run-1', 'verify');

        $stepRun = $workflowRun->stepRuns()->first();
        self::assertSame(WorkflowStepRunStatus::CompletedWithWarnings, $stepRun->status());
        self::assertSame(0, $stepRun->retryCount());
        self::assertSame($report->toArray(), $stepRun->report());
        self::assertSame(WorkflowRunStatus::CompletedWithWarnings, $workflowRun->status());
        self::assertSame(2, $workflowRun->warningCount());
    }

    #[Test]
    public function warningDeviationCompletesWithWarnings(): void
    {
        $workflowRun = $this->createWorkflowRun(WorkflowRunStatus::Pending);
        $this->workflowRunRepository->method('findOneByRunId')->willReturn($workflowRun);
        $report = (new CheckReport())
            ->add(new CheckResult('Companies present', CheckOutcome::Ok, '12', '12'))
            ->add(new CheckResult('Main role set', CheckOutcome::Deviation, '4', '3', ['c-9']))
            ->add(new CheckResult('Properties copied', CheckOutcome::Deviation, '50', '48'));
        $this->registryWithCheck(new StubCheckStep(new WorkflowStepResult(checkReport: $report)));

        $this->runtime->runStep('run-1', 'verify');

        $stepRun = $workflowRun->stepRuns()->first();
        self::assertSame(WorkflowStepRunStatus::CompletedWithWarnings, $stepRun->status());
        self::assertSame($report->toArray(), $stepRun->report());
        self::assertSame(WorkflowRunStatus::CompletedWithWarnings, $workflowRun->status());
        self::assertSame(2, $workflowRun->warningCount());
    }

    #[Test]
    public function allOkCompletes(): void
    {
        $workflowRun = $this->createWorkflowRun(WorkflowRunStatus::Pending);
        $this->workflowRunRepository->method('findOneByRunId')->willReturn($workflowRun);
        $report = (new CheckReport())
            ->add(new CheckResult('Companies present', CheckOutcome::Ok, '12', '12'))
            ->add(new CheckResult('Main role set', CheckOutcome::Ok, '4', '4'));
        $this->registryWithCheck(new StubCheckStep(new WorkflowStepResult(checkReport: $report)));

        $this->runtime->runStep('run-1', 'verify');

        $stepRun = $workflowRun->stepRuns()->first();
        self::assertSame(WorkflowStepRunStatus::Completed, $stepRun->status());
        self::assertSame($report->toArray(), $stepRun->report());
        self::assertSame(WorkflowRunStatus::Completed, $workflowRun->status());
        self::assertSame(0, $workflowRun->warningCount());
    }

    #[Test]
    #[DataProvider('resultsWithoutChecks')]
    public function aCheckStepWithoutChecksFailsWithoutRetry(WorkflowStepResult $result): void
    {
        $workflowRun = $this->createWorkflowRun(WorkflowRunStatus::Pending);
        $this->workflowRunRepository->method('findOneByRunId')->willReturn($workflowRun);
        $this->registryWithCheck(new StubCheckStep($result), new WorkflowRetryPolicy(maxRetries: 3, delaySeconds: 60));

        $this->messageBus->expects(self::never())->method('dispatch');

        try {
            $this->runtime->runStep('run-1', 'verify');
            self::fail('Expected a check step without checks to fail.');
        } catch (WorkflowStepFailedException) {
        }

        $stepRun = $workflowRun->stepRuns()->first();
        self::assertSame(WorkflowStepRunStatus::Failed, $stepRun->status());
        self::assertSame('Check step "verify" returned no checks.', $stepRun->errorMessage());
        self::assertSame(WorkflowRunStatus::Failed, $workflowRun->status());
    }

    /**
     * @return iterable<string, array{WorkflowStepResult}>
     */
    public static function resultsWithoutChecks(): iterable
    {
        yield 'no check report' => [new WorkflowStepResult()];
        yield 'empty check report' => [new WorkflowStepResult(checkReport: new CheckReport())];
    }

    #[Test]
    public function handlerExceptionIsTechnicalAndRetried(): void
    {
        $workflowRun = $this->createWorkflowRun(WorkflowRunStatus::Pending);
        $this->workflowRunRepository->method('findOneByRunId')->willReturn($workflowRun);
        $this->registryWithCheck(new StubCheckStep(new \RuntimeException('HubSpot unreachable')), new WorkflowRetryPolicy(maxRetries: 3, delaySeconds: 60));

        $this->messageBus->expects(self::once())->method('dispatch')->willReturnCallback(static fn (object $message): Envelope => new Envelope($message));

        $this->runtime->runStep('run-1', 'verify');

        $stepRun = $workflowRun->stepRuns()->first();
        self::assertSame(WorkflowStepRunStatus::Retrying, $stepRun->status());
        self::assertSame(WorkflowRunStatus::Retrying, $workflowRun->status());
        self::assertNull($stepRun->report());
    }

    #[Test]
    public function itDeduplicatesAStepViaIdempotenceHit(): void
    {
        $workflowRun = $this->createWorkflowRun(WorkflowRunStatus::Pending);
        $this->workflowRunRepository->method('findOneByRunId')->willReturn($workflowRun);

        $this->registryWithHandler(new StubIdempotentStep('contact-1'), withIdempotence: true);

        $sourceRun = new WorkflowRun(
            runId: 'run-source',
            workflowName: 'fixture',
            sourceSystem: 'src',
            targetSystem: 'tgt',
            trigger: 'manual',
        );
        $sourceRun->markCompleted();
        $sourceStepRun = $this->createCompletedStepRun($sourceRun);
        $this->stepRunLookup->addCompleted($sourceStepRun, 'fixture', 'fetch', 'contact-1');

        $this->runtime->runStep('run-1', 'fetch');

        self::assertSame(WorkflowRunStatus::Completed, $workflowRun->status());
    }

    #[Test]
    public function itSchedulesARetryForATechnicalErrorAndDispatchesADelayedMessage(): void
    {
        $workflowRun = $this->createWorkflowRun(WorkflowRunStatus::Pending);
        $this->workflowRunRepository->method('findOneByRunId')->willReturn($workflowRun);

        $this->registryWithHandler(new FailingStepHandler(new TechnicalStepFailure('boom')), retryPolicy: new WorkflowRetryPolicy(
            maxRetries: 3,
            delaySeconds: 60,
            backoffStrategy: WorkflowRetryBackoffStrategy::Exponential,
        ));

        $dispatchedDelay = null;
        $this->messageBus
            ->expects(self::once())
            ->method('dispatch')
            ->willReturnCallback(static function (object $message) use (&$dispatchedDelay): Envelope {
                if ($message instanceof Envelope) {
                    foreach ($message->all() as $stamps) {
                        foreach ($stamps as $stamp) {
                            if ($stamp instanceof DelayStamp) {
                                $dispatchedDelay = $stamp->getDelay();
                            }
                        }
                    }
                }

                return $message instanceof Envelope ? $message : new Envelope($message);
            });

        $result = $this->runtime->runStep('run-1', 'fetch');

        self::assertSame([], $result);
        self::assertSame(WorkflowRunStatus::Retrying, $workflowRun->status());
        self::assertSame(60_000, $dispatchedDelay);
    }

    #[Test]
    public function itMarksABusinessErrorAsFailedWithoutRetry(): void
    {
        $workflowRun = $this->createWorkflowRun(WorkflowRunStatus::Pending);
        $this->workflowRunRepository->method('findOneByRunId')->willReturn($workflowRun);

        $this->registryWithHandler(new FailingStepHandler(new BusinessStepFailure('bad record')), retryPolicy: new WorkflowRetryPolicy(maxRetries: 3, delaySeconds: 60));

        $this->messageBus->expects(self::never())->method('dispatch');
        $this->workflowExecutionLockManager->expects(self::once())->method('releaseForRun')->with($workflowRun, 'failed');

        try {
            $this->runtime->runStep('run-1', 'fetch');
            self::fail('Expected the runtime to report the business error.');
        } catch (WorkflowStepFailedException $exception) {
            self::assertInstanceOf(BusinessStepFailure::class, $exception->failure());
            self::assertSame('bad record', $exception->getMessage());
        }

        self::assertSame(WorkflowRunStatus::Failed, $workflowRun->status());
    }

    #[Test]
    public function aFailedStepKeepsTheReportCarriedByItsException(): void
    {
        $workflowRun = $this->createWorkflowRun(WorkflowRunStatus::Pending);
        $this->workflowRunRepository->method('findOneByRunId')->willReturn($workflowRun);
        $report = StepReport::objects('Contacts')->read(3)->toArray();
        $this->registryWithHandler(new FailingStepHandler(new ReportCarryingFailure($report)));

        try {
            $this->runtime->runStep('run-1', 'fetch');
            self::fail('Expected the step to fail.');
        } catch (WorkflowStepFailedException) {
        }

        $stepRun = $workflowRun->stepRuns()->first();
        self::assertSame(WorkflowStepRunStatus::Failed, $stepRun->status());
        self::assertSame($report, $stepRun->report());
    }

    #[Test]
    public function aFailureWithoutReportClearsTheReportOfAPreviousAttempt(): void
    {
        $workflowRun = $this->createWorkflowRun(WorkflowRunStatus::Pending);
        $this->workflowRunRepository->method('findOneByRunId')->willReturn($workflowRun);
        $report = StepReport::objects('Contacts')->read(3)->toArray();
        $attempt = 0;
        $handler = $this->createMock(ExecutableWorkflowStepInterface::class);
        $handler->method('execute')->willReturnCallback(static function () use (&$attempt, $report): never {
            throw 1 === ++$attempt ? new ReportCarryingFailure($report, WorkflowErrorCategory::Technical) : new BusinessStepFailure('plain');
        });
        $this->registryWithHandler($handler, retryPolicy: new WorkflowRetryPolicy(maxRetries: 3, delaySeconds: 60));
        $this->messageBus->method('dispatch')->willReturnCallback(static fn (object $message): Envelope => new Envelope($message));
        // No other worker took the retrying step run: this one claims it.
        $this->claimedRows(1);

        $this->runtime->runStep('run-1', 'fetch');
        $stepRun = $workflowRun->stepRuns()->first();
        self::assertSame($report, $stepRun->report());

        try {
            $this->runtime->runStep('run-1', 'fetch');
            self::fail('Expected the step to fail.');
        } catch (WorkflowStepFailedException) {
        }

        self::assertSame(WorkflowStepRunStatus::Failed, $workflowRun->stepRuns()->last()->status());
        self::assertNull($workflowRun->stepRuns()->last()->report());
    }

    #[Test]
    public function theConnectionFallbackStoresTheReportOfAFailedStep(): void
    {
        $workflowRun = $this->createWorkflowRun(WorkflowRunStatus::Pending);
        (new \ReflectionProperty(WorkflowRun::class, 'id'))->setValue($workflowRun, 42);
        $this->workflowRunRepository->method('findOneByRunId')->willReturn($workflowRun);
        $report = StepReport::objects('Contacts')->read(3)->toArray();

        $this->flushOverride = static function (): void {
            static $flushCount = 0;

            if (++$flushCount >= 2) {
                throw new EntityManagerClosed('The EntityManager is closed.');
            }
        };
        $this->rollbackOverride = static function (): void {
            throw new EntityManagerClosed('The EntityManager is closed.');
        };

        $statements = [];
        $connection = $this->entityManager->getConnection();
        $connection->method('executeStatement')->willReturnCallback(static function (string $sql, array $parameters) use (&$statements): int {
            $statements[] = [$sql, $parameters];

            return 1;
        });
        $connection->method('fetchOne')->willReturn(null);
        $connection->method('rollBack')->willReturnCallback(static function (): void {});

        $handler = $this->createMock(ExecutableWorkflowStepInterface::class);
        $handler->method('execute')->willReturnCallback(static function () use ($workflowRun, $report): never {
            (new \ReflectionProperty(WorkflowStepRun::class, 'id'))->setValue($workflowRun->stepRuns()->first(), 7);

            throw new ReportCarryingFailure($report);
        });
        $this->registryWithHandler($handler);

        try {
            $this->runtime->runStep('run-1', 'fetch');
            self::fail('Expected the runtime to rethrow the bookkeeping error.');
        } catch (EntityManagerClosed) {
        }

        self::assertStringStartsWith('UPDATE fluxx_workflow_step_run', $statements[0][0]);
        self::assertSame(json_encode($report), $statements[0][1]['report']);
    }

    #[Test]
    public function itDoesNotExecuteAFailedStepAgainWhileASiblingBranchIsRunning(): void
    {
        $workflowRun = $this->createWorkflowRun(WorkflowRunStatus::Running);
        $this->workflowRunRepository->method('findOneByRunId')->willReturn($workflowRun);

        $sibling = new WorkflowStepRun(workflowRun: $workflowRun, stepType: 'write', stepName: 'sibling', position: 2);
        $sibling->markRunning();
        $this->stepRunLookup->add($sibling);

        $handler = $this->createMock(ExecutableWorkflowStepInterface::class);
        $handler->expects(self::once())->method('execute')->willThrowException(new BusinessStepFailure('bad record'));
        $this->registryWithParallelBranches($handler);

        try {
            $this->runtime->runStep('run-1', 'fetch');
            self::fail('Expected the runtime to report the business error.');
        } catch (WorkflowStepFailedException) {
        }

        self::assertSame([], $this->runtime->runStep('run-1', 'fetch'));
        self::assertSame(WorkflowRunStatus::Running, $workflowRun->status());
        self::assertSame(WorkflowStepRunStatus::Failed, $this->stepRunLookup->findLatestByWorkflowRunAndStepName($workflowRun, 'fetch')?->status());
        self::assertCount(2, $this->stepRunLookup->findByWorkflowRunOrdered($workflowRun));
    }

    #[Test]
    public function itStillExecutesAStepResetByARelaunch(): void
    {
        $workflowRun = $this->createWorkflowRun(WorkflowRunStatus::Relaunched);
        $this->workflowRunRepository->method('findOneByRunId')->willReturn($workflowRun);

        $stepRun = new WorkflowStepRun(workflowRun: $workflowRun, stepType: 'read', stepName: 'fetch', position: 1);
        $stepRun->markRelaunched();
        $this->stepRunLookup->add($stepRun);

        $handler = $this->createMock(ExecutableWorkflowStepInterface::class);
        $handler->expects(self::once())->method('execute')->willReturn(new WorkflowStepResult());
        $this->registryWithHandler($handler);
        // No other worker took the relaunched step run: this one claims it.
        $this->claimedRows(1);

        $this->runtime->runStep('run-1', 'fetch');

        self::assertSame(WorkflowStepRunStatus::Completed, $stepRun->status());
    }

    #[Test]
    public function aStepRunAnotherWorkerClaimedIsNotExecutedAgain(): void
    {
        $workflowRun = $this->createWorkflowRun(WorkflowRunStatus::Running);
        $this->workflowRunRepository->method('findOneByRunId')->willReturn($workflowRun);

        $stepRun = new WorkflowStepRun(workflowRun: $workflowRun, stepType: 'read', stepName: 'fetch', position: 1);
        $stepRun->scheduleRetry(new \DateTimeImmutable(), new \DateTimeImmutable());
        $this->stepRunLookup->add($stepRun);

        $handler = $this->createMock(ExecutableWorkflowStepInterface::class);
        $handler->expects(self::never())->method('execute');
        $this->registryWithHandler($handler);
        // The retrying step run is no longer retrying in the database: another worker moved it to running.
        $this->claimedRows(0);

        self::assertSame([], $this->runtime->runStep('run-1', 'fetch'));
        self::assertSame(WorkflowStepRunStatus::Retrying, $stepRun->status());
    }

    #[Test]
    public function itSynchronizesARunCancelledInAnotherProcessAndStops(): void
    {
        $workflowRun = $this->createWorkflowRun(WorkflowRunStatus::Running);
        $this->workflowRunRepository->method('findOneByRunId')->willReturn($workflowRun);
        $this->workflowRunRepository->method('findPersistedRunStateByRunId')->willReturn([
            'status' => WorkflowRunStatus::Cancelled->value,
            'metadata' => [],
            'finishedAt' => null,
        ]);

        $result = $this->runtime->runStep('run-1', 'fetch');

        self::assertSame([], $result);
        self::assertSame(WorkflowRunStatus::Cancelled, $workflowRun->status());
    }

    #[Test]
    public function itWrapsSuccessfulExecutionInASingleTransaction(): void
    {
        $workflowRun = $this->createWorkflowRun(WorkflowRunStatus::Pending);
        $this->workflowRunRepository->method('findOneByRunId')->willReturn($workflowRun);

        $this->runtime->runStep('run-1', 'fetch');

        self::assertSame(['begin', 'commit'], $this->transactionSequence);
    }

    #[Test]
    public function itStoresASinglePayloadRowWhenRecordsFitTheChunkSize(): void
    {
        $workflowRun = $this->createWorkflowRun(WorkflowRunStatus::Pending);
        $this->workflowRunRepository->method('findOneByRunId')->willReturn($workflowRun);

        $this->maxPayloadRecords = 1000;

        $handler = new StubStepHandler(new WorkflowStepResult(
            records: [['id' => 1], ['id' => 2]],
            processedCount: 2,
            successCount: 2,
        ));
        $this->registryWithHandlerAndDownstream($handler, chunkSize: null);

        $this->workflowPayloadStore
            ->expects(self::once())
            ->method('storeStepInput')
            ->willReturnCallback($this->recordPayloadCall());

        $this->runtime->runStep('run-1', 'fetch');

        self::assertCount(1, $this->payloadCalls);
        self::assertSame(2, $this->payloadCalls[0]['recordCount']);
        self::assertSame(1, $this->payloadCalls[0]['sequence']);
        self::assertArrayNotHasKey('chunked', $this->payloadCalls[0]['metadata']);
    }

    #[Test]
    public function itSplitsALargeOutputIntoMultiplePayloadRowsUsingTheBundleDefault(): void
    {
        $workflowRun = $this->createWorkflowRun(WorkflowRunStatus::Pending);
        $this->workflowRunRepository->method('findOneByRunId')->willReturn($workflowRun);

        $this->maxPayloadRecords = 3;

        $records = [];
        for ($i = 1; $i <= 7; ++$i) {
            $records[] = ['id' => $i];
        }

        $handler = new StubStepHandler(new WorkflowStepResult(
            records: $records,
            processedCount: 7,
            successCount: 7,
        ));
        $this->registryWithHandlerAndDownstream($handler, chunkSize: null);

        $this->workflowPayloadStore
            ->expects(self::exactly(3))
            ->method('storeStepInput')
            ->willReturnCallback($this->recordPayloadCall());

        $this->runtime->runStep('run-1', 'fetch');

        self::assertCount(3, $this->payloadCalls);
        self::assertSame([1, 2, 3], array_column($this->payloadCalls, 'sequence'));
        self::assertSame([3, 3, 1], array_column($this->payloadCalls, 'recordCount'));
        self::assertSame(3, $this->payloadCalls[0]['metadata']['chunk_size']);
        self::assertTrue($this->payloadCalls[0]['metadata']['chunked']);
    }

    #[Test]
    public function itHonoursAPerStepChunkSizeOverride(): void
    {
        $workflowRun = $this->createWorkflowRun(WorkflowRunStatus::Pending);
        $this->workflowRunRepository->method('findOneByRunId')->willReturn($workflowRun);

        $this->maxPayloadRecords = 1000;

        $records = [];
        for ($i = 1; $i <= 5; ++$i) {
            $records[] = ['id' => $i];
        }

        $handler = new StubStepHandler(new WorkflowStepResult(
            records: $records,
            processedCount: 5,
            successCount: 5,
        ));
        $this->registryWithHandlerAndDownstream($handler, chunkSize: 2);

        $this->workflowPayloadStore
            ->expects(self::exactly(3))
            ->method('storeStepInput')
            ->willReturnCallback($this->recordPayloadCall());

        $this->runtime->runStep('run-1', 'fetch');

        self::assertCount(3, $this->payloadCalls);
        self::assertSame([1, 2, 3], array_column($this->payloadCalls, 'sequence'));
        self::assertSame([2, 2, 1], array_column($this->payloadCalls, 'recordCount'));
        self::assertSame(2, $this->payloadCalls[0]['metadata']['chunk_size']);
    }

    #[Test]
    public function itDisablesChunkingWhenBundleDefaultIsZero(): void
    {
        $workflowRun = $this->createWorkflowRun(WorkflowRunStatus::Pending);
        $this->workflowRunRepository->method('findOneByRunId')->willReturn($workflowRun);

        $this->maxPayloadRecords = 0;

        $records = [];
        for ($i = 1; $i <= 5; ++$i) {
            $records[] = ['id' => $i];
        }

        $handler = new StubStepHandler(new WorkflowStepResult(
            records: $records,
            processedCount: 5,
            successCount: 5,
        ));
        $this->registryWithHandlerAndDownstream($handler, chunkSize: null);

        $this->workflowPayloadStore
            ->expects(self::once())
            ->method('storeStepInput')
            ->willReturnCallback($this->recordPayloadCall());

        $this->runtime->runStep('run-1', 'fetch');

        self::assertCount(1, $this->payloadCalls);
        self::assertSame(5, $this->payloadCalls[0]['recordCount']);
        self::assertSame(1, $this->payloadCalls[0]['sequence']);
        self::assertArrayNotHasKey('chunked', $this->payloadCalls[0]['metadata']);
    }

    #[Test]
    public function itDisablesChunkingWhenPerStepOverrideIsZero(): void
    {
        $workflowRun = $this->createWorkflowRun(WorkflowRunStatus::Pending);
        $this->workflowRunRepository->method('findOneByRunId')->willReturn($workflowRun);

        $this->maxPayloadRecords = 2;

        $records = [];
        for ($i = 1; $i <= 5; ++$i) {
            $records[] = ['id' => $i];
        }

        $handler = new StubStepHandler(new WorkflowStepResult(
            records: $records,
            processedCount: 5,
            successCount: 5,
        ));
        $this->registryWithHandlerAndDownstream($handler, chunkSize: 0);

        $this->workflowPayloadStore
            ->expects(self::once())
            ->method('storeStepInput')
            ->willReturnCallback($this->recordPayloadCall());

        $this->runtime->runStep('run-1', 'fetch');

        self::assertCount(1, $this->payloadCalls);
        self::assertSame(5, $this->payloadCalls[0]['recordCount']);
        self::assertSame(1, $this->payloadCalls[0]['sequence']);
        self::assertArrayNotHasKey('chunked', $this->payloadCalls[0]['metadata']);
    }

    #[Test]
    public function itRollsBackTheHandlerBeforeRecordingATechnicalError(): void
    {
        $workflowRun = $this->createWorkflowRun(WorkflowRunStatus::Pending);
        $this->workflowRunRepository->method('findOneByRunId')->willReturn($workflowRun);

        $this->registryWithHandler(
            new FailingStepHandler(new TechnicalStepFailure('boom')),
            retryPolicy: new WorkflowRetryPolicy(maxRetries: 3, delaySeconds: 60),
        );

        $this->messageBus
            ->method('dispatch')
            ->willReturnCallback(static function (object $message): Envelope {
                return $message instanceof Envelope ? $message : new Envelope($message);
            });

        $this->runtime->runStep('run-1', 'fetch');

        self::assertSame(['begin', 'rollback', 'begin', 'commit'], $this->transactionSequence);
        self::assertSame(WorkflowRunStatus::Retrying, $workflowRun->status());
    }

    #[Test]
    public function itRunsTheHandlerInTheTransactionOfTheStepOutcome(): void
    {
        $workflowRun = $this->createWorkflowRun(WorkflowRunStatus::Pending);
        $this->workflowRunRepository->method('findOneByRunId')->willReturn($workflowRun);

        $transactionActive = null;
        $handler = $this->createStub(ExecutableWorkflowStepInterface::class);
        $handler->method('execute')->willReturnCallback(function () use (&$transactionActive): WorkflowStepResult {
            $transactionActive = $this->entityManager->getConnection()->isTransactionActive();

            return new WorkflowStepResult(records: []);
        });
        $this->registryWithHandler($handler);

        $this->runtime->runStep('run-1', 'fetch');

        self::assertTrue($transactionActive);
        self::assertSame(['begin', 'commit'], $this->transactionSequence);
    }

    #[Test]
    public function itRunsANonTransactionalHandlerOutsideAnyTransaction(): void
    {
        $workflowRun = $this->createWorkflowRun(WorkflowRunStatus::Pending);
        $this->workflowRunRepository->method('findOneByRunId')->willReturn($workflowRun);

        $transactionActive = null;
        $handler = $this->createStub(ExecutableWorkflowStepInterface::class);
        $handler->method('execute')->willReturnCallback(function () use (&$transactionActive): WorkflowStepResult {
            $transactionActive = $this->entityManager->getConnection()->isTransactionActive();

            return new WorkflowStepResult(records: []);
        });
        $this->registryWithHandler($handler, transactional: false);

        $this->runtime->runStep('run-1', 'fetch');

        self::assertFalse($transactionActive);
        self::assertSame(['begin', 'commit'], $this->transactionSequence);
    }

    #[Test]
    public function itClosesALostConnectionBeforeSavingTheOutcomeOfANonTransactionalStep(): void
    {
        $workflowRun = $this->createWorkflowRun(WorkflowRunStatus::Pending);
        $this->workflowRunRepository->method('findOneByRunId')->willReturn($workflowRun);

        $connection = $this->entityManager->getConnection();
        $connection->method('executeQuery')->willThrowException(
            new class('server closed the connection') extends \RuntimeException implements DbalException {},
        );
        $connection->expects(self::once())->method('close');
        $this->registryWithHandler(new StubResultStep(new WorkflowStepResult()), transactional: false);

        $this->runtime->runStep('run-1', 'fetch');

        self::assertSame(WorkflowRunStatus::Completed, $workflowRun->status());
    }

    #[Test]
    public function itRecordsTheStepAndRunFailuresAgainstTheConnectionWhenTheEntityManagerIsClosed(): void
    {
        $workflowRun = $this->createWorkflowRun(WorkflowRunStatus::Pending);
        (new \ReflectionProperty(WorkflowRun::class, 'id'))->setValue($workflowRun, 42);
        $this->workflowRunRepository->method('findOneByRunId')->willReturn($workflowRun);

        $this->flushOverride = static function (): void {
            static $flushCount = 0;

            if (++$flushCount >= 2) {
                throw new EntityManagerClosed('The EntityManager is closed.');
            }
        };
        $this->rollbackOverride = static function (): void {
            throw new EntityManagerClosed('The EntityManager is closed.');
        };

        $statements = [];
        $connection = $this->entityManager->getConnection();
        $connection->method('executeStatement')->willReturnCallback(static function (string $sql, array $parameters) use (&$statements): int {
            $statements[] = [$sql, $parameters];

            return 1;
        });
        $connection->method('fetchOne')->willReturn(null);
        $connection->method('rollBack')->willReturnCallback(static function (): void {});

        $releaseCalls = [];
        $this->workflowExecutionLockManager
            ->method('releaseForRun')
            ->willReturnCallback(static function (WorkflowRun $run, string $reason) use (&$releaseCalls): void {
                $releaseCalls[] = [$run->status(), $reason];
            });

        $this->registryWithHandler(new FailingStepHandler(new TechnicalStepFailure('boom')));

        try {
            $this->runtime->runStep('run-1', 'fetch');
            self::fail('Expected the runtime to rethrow the bookkeeping error.');
        } catch (EntityManagerClosed $exception) {
            self::assertSame('The EntityManager is closed.', $exception->getMessage());
        }

        self::assertCount(1, $statements);
        self::assertStringStartsWith('UPDATE fluxx_workflow_run', $statements[0][0]);
        self::assertSame(WorkflowRunStatus::Failed->value, $statements[0][1]['run_status']);
        self::assertSame('boom', $statements[0][1]['error_message']);
        self::assertContains('failed', array_column($releaseCalls, 1));
    }

    private function createRegistry(): SynchronizationRegistry
    {
        $handler = new StubStepHandler(new WorkflowStepResult(
            records: [['id' => 1]],
            processedCount: 1,
            successCount: 1,
        ));
        $workflow = $this->createMock(WorkflowInterface::class);
        $workflow->method('definition')->willReturn($this->fixtureDefinition($handler));

        return new SynchronizationRegistry([$workflow]);
    }

    /**
     * How many rows the database updates when this worker claims a waiting step run: 1 when it gets it, 0 when
     * another worker got it first.
     */
    private function claimedRows(int $rows): void
    {
        $connection = $this->entityManager->getConnection();
        \assert($connection instanceof MockObject);
        $connection->method('executeStatement')->willReturn($rows);
    }

    private function registryWithHandler(ExecutableWorkflowStepInterface $handler, ?WorkflowRetryPolicy $retryPolicy = null, bool $withIdempotence = false, bool $transactional = true, ?WorkflowReportConfiguration $report = null): void
    {
        $workflow = $this->createMock(WorkflowInterface::class);
        $workflow->method('definition')->willReturn($this->fixtureDefinition($handler, withIdempotence: $withIdempotence, retryPolicy: $retryPolicy, transactional: $transactional, report: $report));

        $this->runtime = $this->buildRuntime(new SynchronizationRegistry([$workflow]));
    }

    private function registryWithCheck(CheckStepInterface $handler, ?WorkflowRetryPolicy $retryPolicy = null, ?WorkflowReportConfiguration $report = null): void
    {
        $workflow = $this->createMock(WorkflowInterface::class);
        $workflow->method('definition')->willReturn(new WorkflowDefinition(
            code: 'fixture',
            name: 'Fixture',
            sourceSystem: 'src',
            targetSystem: 'tgt',
            steps: [new WorkflowStepDefinition('verify', 'Verify', WorkflowStepType::Check, $handler, retryPolicy: $retryPolicy)],
            report: $report,
        ));

        $this->runtime = $this->buildRuntime(new SynchronizationRegistry([$workflow]));
    }

    private function registryWithParallelBranches(ExecutableWorkflowStepInterface $handler): void
    {
        $workflow = $this->createMock(WorkflowInterface::class);
        $workflow->method('definition')->willReturn(new WorkflowDefinition(
            code: 'fixture',
            name: 'Fixture',
            sourceSystem: 'src',
            targetSystem: 'tgt',
            steps: [
                new WorkflowStepDefinition('fetch', 'Fetch', 'read', $handler),
                new WorkflowStepDefinition('sibling', 'Sibling', 'write', new StubResultStep(new WorkflowStepResult())),
            ],
        ));

        $this->runtime = $this->buildRuntime(new SynchronizationRegistry([$workflow]));
    }

    private function fixtureDefinition(
        ExecutableWorkflowStepInterface $handler,
        bool $withIdempotence = false,
        ?WorkflowRetryPolicy $retryPolicy = null,
        bool $transactional = true,
        ?WorkflowReportConfiguration $report = null,
    ): WorkflowDefinition {
        $step = new WorkflowStepDefinition(
            code: 'fetch',
            name: 'Fetch',
            type: 'read',
            handler: $handler,
            dependsOn: [],
            idempotence: $withIdempotence ? new \Fluxx\Workflow\Step\WorkflowStepIdempotence() : null,
            retryPolicy: $retryPolicy,
            transactional: $transactional,
        );

        return new WorkflowDefinition(
            code: 'fixture',
            name: 'Fixture',
            sourceSystem: 'src',
            targetSystem: 'tgt',
            steps: [$step],
            report: $report,
        );
    }

    private function createWorkflowRun(WorkflowRunStatus $status): WorkflowRun
    {
        $workflowRun = new WorkflowRun(
            runId: 'run-1',
            workflowName: 'fixture',
            sourceSystem: 'src',
            targetSystem: 'tgt',
            trigger: 'manual',
        );

        match ($status) {
            WorkflowRunStatus::Pending => null,
            WorkflowRunStatus::Running => $workflowRun->markRunning(),
            WorkflowRunStatus::Completed => $workflowRun->markCompleted(),
            WorkflowRunStatus::CompletedWithWarnings => $workflowRun->markCompletedWithWarnings(),
            WorkflowRunStatus::Failed => $workflowRun->markFailed('error'),
            WorkflowRunStatus::PartiallyFailed => $workflowRun->markPartiallyFailed('error'),
            WorkflowRunStatus::Cancelled => $workflowRun->markCancelled(),
            WorkflowRunStatus::Relaunched => $workflowRun->markRelaunched(),
            WorkflowRunStatus::Retrying => $workflowRun->markRetrying(),
        };

        return $workflowRun;
    }

    private function createCompletedStepRun(WorkflowRun $workflowRun): WorkflowStepRun
    {
        $stepRun = new WorkflowStepRun(
            workflowRun: $workflowRun,
            stepType: 'read',
            stepName: 'fetch',
            position: 1,
        );
        $stepRun->markCompleted(processedCount: 1, successCount: 1);

        return $stepRun;
    }

    private function registryWithHandlerAndDownstream(
        ExecutableWorkflowStepInterface $handler,
        ?int $chunkSize = null,
    ): void {
        $readStep = new WorkflowStepDefinition(
            code: 'fetch',
            name: 'Fetch',
            type: 'read',
            handler: $handler,
            chunkSize: $chunkSize,
        );
        $writeStep = new WorkflowStepDefinition(
            code: 'write',
            name: 'Write',
            type: 'write',
            handler: new StubResultStep(new WorkflowStepResult()),
            dependsOn: ['fetch'],
        );

        $workflow = $this->createMock(WorkflowInterface::class);
        $workflow->method('definition')->willReturn(new WorkflowDefinition(
            code: 'fixture',
            name: 'Fixture',
            sourceSystem: 'src',
            targetSystem: 'tgt',
            steps: [$readStep, $writeStep],
        ));

        $this->stepRunLookup = new InMemoryStepRunLookup();
        $this->runtime = $this->buildRuntime(new SynchronizationRegistry([$workflow]));
    }

    private function recordPayloadCall(): \Closure
    {
        $this->payloadCalls = [];

        return function (WorkflowRun $workflowRun, WorkflowStepRun $sourceStepRun, string $targetStepType, string $targetStepName, array $records, int $recordCount, int $sequence = 1, array $metadata = []): WorkflowPayload {
            $this->payloadCalls[] = [
                'records' => $records,
                'recordCount' => $recordCount,
                'sequence' => $sequence,
                'metadata' => $metadata,
                'targetStepName' => $targetStepName,
            ];

            $content = new WorkflowPayloadContent(
                workflowRun: $workflowRun,
                sourceStepRun: $sourceStepRun,
                contentHash: bin2hex(random_bytes(8)),
                format: 'json',
                compression: 'gzip',
                storageMode: 'database',
                content: '',
                recordCount: $recordCount,
                rawSize: 0,
                storedSize: 0,
            );

            return new WorkflowPayload(
                workflowRun: $workflowRun,
                sourceStepRun: $sourceStepRun,
                payloadContent: $content,
                targetStepType: $targetStepType,
                targetStepName: $targetStepName,
                sequence: $sequence,
                metadata: $metadata,
            );
        };
    }
}

final class StubResultStep implements ExecutableWorkflowStepInterface
{
    public function __construct(
        private readonly WorkflowStepResult $result,
    ) {
    }

    public function code(): string
    {
        return 'write';
    }

    public function name(): string
    {
        return 'Write';
    }

    public static function staticCode(): string
    {
        return 'write';
    }

    public function execute(WorkflowContext $context, WorkflowStepInput $input): WorkflowStepResult
    {
        return $this->result;
    }
}

final class StubStepHandler implements ExecutableWorkflowStepInterface
{
    public function __construct(
        private readonly WorkflowStepResult $result,
    ) {
    }

    public function code(): string
    {
        return 'fetch';
    }

    public function name(): string
    {
        return 'Fetch';
    }

    public static function staticCode(): string
    {
        return 'fetch';
    }

    public function execute(WorkflowContext $context, WorkflowStepInput $input): WorkflowStepResult
    {
        return $this->result;
    }
}

final class FailingStepHandler implements ExecutableWorkflowStepInterface
{
    public function __construct(
        private readonly \Throwable $error,
    ) {
    }

    public function code(): string
    {
        return 'fetch';
    }

    public function name(): string
    {
        return 'Fetch';
    }

    public static function staticCode(): string
    {
        return 'fetch';
    }

    public function execute(WorkflowContext $context, WorkflowStepInput $input): WorkflowStepResult
    {
        throw $this->error;
    }
}

final class TechnicalStepFailure extends \RuntimeException implements WorkflowErrorInterface
{
    public function workflowErrorCategory(): WorkflowErrorCategory
    {
        return WorkflowErrorCategory::Technical;
    }

    public function workflowErrorCode(): ?string
    {
        return 'TECHNICAL';
    }

    public function workflowErrorContext(): array
    {
        return [];
    }
}

final class ReportCarryingFailure extends \RuntimeException implements ReportCarryingExceptionInterface, WorkflowErrorInterface
{
    /**
     * @param array<string, mixed> $report
     */
    public function __construct(private readonly array $report, private readonly WorkflowErrorCategory $category = WorkflowErrorCategory::Business)
    {
        parent::__construct('failure carrying a report');
    }

    public function report(): array
    {
        return $this->report;
    }

    public function workflowErrorCategory(): WorkflowErrorCategory
    {
        return $this->category;
    }

    public function workflowErrorCode(): ?string
    {
        return 'CHECK';
    }

    public function workflowErrorContext(): array
    {
        return [];
    }
}

final class BusinessStepFailure extends \RuntimeException implements WorkflowErrorInterface
{
    public function workflowErrorCategory(): WorkflowErrorCategory
    {
        return WorkflowErrorCategory::Business;
    }

    public function workflowErrorCode(): ?string
    {
        return 'BUSINESS';
    }

    public function workflowErrorContext(): array
    {
        return [];
    }
}

final class StubCheckStep implements CheckStepInterface
{
    public function __construct(
        private readonly WorkflowStepResult|\Throwable $outcome,
    ) {
    }

    public function code(): string
    {
        return 'verify';
    }

    public function name(): string
    {
        return 'Verify';
    }

    public static function staticCode(): string
    {
        return 'verify';
    }

    public function execute(WorkflowContext $context, WorkflowStepInput $input): WorkflowStepResult
    {
        if ($this->outcome instanceof \Throwable) {
            throw $this->outcome;
        }

        return $this->outcome;
    }
}
