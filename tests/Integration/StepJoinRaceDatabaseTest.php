<?php

declare(strict_types=1);

namespace Fluxx\Tests\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Repository\RepositoryFactory;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Fluxx\Entity\Enum\WorkflowRunStatus;
use Fluxx\Entity\Enum\WorkflowStepType;
use Fluxx\Entity\WorkflowRun;
use Fluxx\Entity\WorkflowStepRun;
use Fluxx\Repository\FluxxSettingLookupInterface;
use Fluxx\Repository\WorkflowPayloadRepository;
use Fluxx\Repository\WorkflowRunRepository;
use Fluxx\Repository\WorkflowStepRunLookupInterface;
use Fluxx\Repository\WorkflowStepRunRepository;
use Fluxx\Settings\RuntimeSettingsManager;
use Fluxx\Workflow\Context\WorkflowContextFactory;
use Fluxx\Workflow\Error\WorkflowErrorPayloadFactory;
use Fluxx\Workflow\Lock\WorkflowExecutionLockManagerInterface;
use Fluxx\Workflow\Payload\WorkflowPayloadStore;
use Fluxx\Workflow\Result\WorkflowStepResult;
use Fluxx\Workflow\Runtime\FluxxRuntime;
use Fluxx\Workflow\Runtime\WorkflowCancellationSynchronizer;
use Fluxx\Workflow\Runtime\WorkflowIdempotenceResolver;
use Fluxx\Workflow\Runtime\WorkflowRetryScheduler;
use Fluxx\Workflow\Runtime\WorkflowRunCompletionDecider;
use Fluxx\Workflow\SynchronizationRegistry;
use Fluxx\Workflow\WorkflowDefinition;
use Fluxx\Workflow\WorkflowInterface;
use Fluxx\Workflow\WorkflowStepDefinition;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * Two parallel branches joining on one step: open → (left, right) → join.
 *
 * A second worker is run inside the first one, at the moment the first one checks the join's
 * dependencies: after it read whether the join has a step run, before it records or claims one,
 * which is where two real workers can interleave. Both workers share one database.
 */
final class StepJoinRaceDatabaseTest extends TestCase
{
    private Connection $connection;
    private EntityManager $entityManager;
    private SchemaTool $schemaTool;

    /** @var list<\Doctrine\ORM\Mapping\ClassMetadata<object>> */
    private array $metadata;

    private int $joinExecutions = 0;

    protected function setUp(): void
    {
        $url = getenv('FLUXX_TEST_DATABASE_URL') ?: null;

        if (null === $url && !\extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('Requires pdo_sqlite or FLUXX_TEST_DATABASE_URL.');
        }

        $this->connection = DriverManager::getConnection(
            null !== $url
                ? (new DsnParser(['postgresql' => 'pdo_pgsql']))->parse($url)
                : ['driver' => 'pdo_sqlite', 'memory' => true],
        );

        $this->entityManager = $this->newEntityManager();

        $this->metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $this->schemaTool = new SchemaTool($this->entityManager);
        $this->schemaTool->dropSchema($this->metadata);
        $this->schemaTool->createSchema($this->metadata);
    }

    protected function tearDown(): void
    {
        if (isset($this->schemaTool)) {
            $this->schemaTool->dropSchema($this->metadata);
            $this->connection->close();
        }
    }

    #[Test]
    public function oneWorkerAtATimeRunsTheJoinOnce(): void
    {
        $definition = $this->joinWorkflow();
        $this->startRun($definition);
        $runtime = $this->runtime($definition);

        $runtime->runStep('run-1', 'open');
        $afterLeft = $runtime->runStep('run-1', 'left');
        $afterRight = $runtime->runStep('run-1', 'right');

        self::assertSame([], $afterLeft);
        self::assertSame(['join'], array_column($afterRight, 'code'));

        $runtime->runStep('run-1', 'join');

        self::assertSame(1, $this->joinExecutions);
        self::assertSame(WorkflowRunStatus::Completed, $this->workflowRun()->status());
    }

    #[Test]
    public function branchesEndingTogetherBothDispatchTheJoinWhichRunsOnce(): void
    {
        $definition = $this->joinWorkflow();
        $this->startRun($definition);
        $this->runtime($definition)->runStep('run-1', 'open');

        // While the worker that ran "left" checks the join's dependencies, another worker finishes "right".
        $afterRight = null;
        $firstWorker = $this->runtime($definition, onJoinCheck: function () use ($definition, &$afterRight): void {
            $afterRight = $this->otherWorker($definition)->runStep('run-1', 'right');
        });
        $afterLeft = $firstWorker->runStep('run-1', 'left');

        // Both see the other branch done, so both send the join: the second message finds it done.
        self::assertSame(['join'], array_column($afterRight ?? [], 'code'));
        self::assertSame(['join'], array_column($afterLeft, 'code'));

        $this->entityManager->clear();
        $this->runtime($definition)->runStep('run-1', 'join');
        $this->entityManager->clear();
        $this->runtime($definition)->runStep('run-1', 'join');

        self::assertSame(1, $this->joinExecutions);
        self::assertSame(1, $this->joinStepRuns());
    }

    #[Test]
    public function twoWorkersHandlingTheSameStepMessageRunItOnce(): void
    {
        $definition = $this->joinWorkflow();
        $this->startRun($definition);
        $runtime = $this->runtime($definition);
        $runtime->runStep('run-1', 'open');
        $runtime->runStep('run-1', 'left');
        $runtime->runStep('run-1', 'right');

        // The join's message is handled twice (sent by both branches, or delivered again): the second worker
        // runs the join from start to end while the first one is between "is there a join step run already?"
        // and recording its own, which the database refuses.
        $firstWorker = $this->runtime($definition, onJoinCheck: function () use ($definition): void {
            $this->otherWorker($definition)->runStep('run-1', 'join');
        });

        self::assertSame([], $firstWorker->runStep('run-1', 'join'));
        self::assertSame(1, $this->joinExecutions);
        self::assertSame(1, $this->joinStepRuns());
        self::assertSame(WorkflowRunStatus::Completed->value, $this->connection->fetchOne("SELECT status FROM fluxx_workflow_run WHERE run_id = 'run-1'"));
    }

    #[Test]
    public function twoWorkersResumingTheSameWaitingStepRunItOnce(): void
    {
        $definition = $this->joinWorkflow();
        $this->startRun($definition);
        $runtime = $this->runtime($definition);
        $runtime->runStep('run-1', 'open');
        $runtime->runStep('run-1', 'left');
        $runtime->runStep('run-1', 'right');

        // The join failed on a technical error and waits for its retry, whose message is handled twice.
        $join = new WorkflowStepRun($this->workflowRun(), WorkflowStepType::Write->value, 'join', 3);
        $join->scheduleRetry(new \DateTimeImmutable(), new \DateTimeImmutable());
        $this->entityManager->persist($join);
        $this->entityManager->flush();
        $this->entityManager->clear();

        $firstWorker = $this->runtime($definition, onJoinCheck: function () use ($definition): void {
            $this->otherWorker($definition)->runStep('run-1', 'join');
        });

        self::assertSame([], $firstWorker->runStep('run-1', 'join'));
        self::assertSame(1, $this->joinExecutions);
        self::assertSame(1, $this->joinStepRuns());
    }

    private function joinStepRuns(): int
    {
        $count = $this->connection->fetchOne("SELECT COUNT(*) FROM fluxx_workflow_step_run WHERE step_name = 'join'");
        self::assertIsNumeric($count);

        return (int) $count;
    }

    private function joinWorkflow(): WorkflowDefinition
    {
        $records = static fn (string $name): CallbackStep => new CallbackStep(static fn (): WorkflowStepResult => new WorkflowStepResult(records: [['name' => $name]]));

        return new WorkflowDefinition('join', 'Join', 'API', 'CRM', [
            new WorkflowStepDefinition('open', 'Open', WorkflowStepType::Read, $records('open')),
            new WorkflowStepDefinition('left', 'Left', WorkflowStepType::Transform, $records('left'), ['open']),
            new WorkflowStepDefinition('right', 'Right', WorkflowStepType::Transform, $records('right'), ['open']),
            new WorkflowStepDefinition('join', 'Join', WorkflowStepType::Write, new CallbackStep(function (): WorkflowStepResult {
                ++$this->joinExecutions;

                return new WorkflowStepResult(processedCount: 1);
            }), ['left', 'right']),
        ]);
    }

    /**
     * A worker's own unit of work, on the database every worker shares.
     */
    private function newEntityManager(): EntityManager
    {
        $configuration = ORMSetup::createAttributeMetadataConfig([__DIR__.'/../../src/Entity'], true);
        $configuration->setNamingStrategy(new UnderscoreNamingStrategy(\CASE_LOWER));
        $configuration->enableNativeLazyObjects(true);
        $repositories = new class implements RepositoryFactory {
            public ?ManagerRegistry $registry = null;

            /** @var array<string, EntityRepository<object>> */
            private array $repositories = [];

            public function getRepository(EntityManagerInterface $entityManager, string $entityName): EntityRepository
            {
                $class = $entityManager->getClassMetadata($entityName)->customRepositoryClassName ?? EntityRepository::class;

                return $this->repositories[$entityName] ??= EntityRepository::class === $class
                    ? new EntityRepository($entityManager, $entityManager->getClassMetadata($entityName))
                    // Fluxx's repositories are ServiceEntityRepository subclasses, built from the registry.
                    : (new \ReflectionClass($class))->newInstance($this->registry);
            }
        };
        $configuration->setRepositoryFactory($repositories);
        $entityManager = new EntityManager($this->connection, $configuration);
        $repositories->registry = $this->registry($entityManager);

        return $entityManager;
    }

    /**
     * A runtime on another worker's unit of work.
     */
    private function otherWorker(WorkflowDefinition $definition): FluxxRuntime
    {
        return $this->runtime($definition, entityManager: $this->newEntityManager());
    }

    private function registry(EntityManager $entityManager): ManagerRegistry
    {
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($entityManager);
        $registry->method('getManager')->willReturn($entityManager);

        return $registry;
    }

    private function runtime(WorkflowDefinition $definition, ?\Closure $onJoinCheck = null, ?EntityManager $entityManager = null): FluxxRuntime
    {
        $entityManager ??= $this->entityManager;
        $registry = $this->registry($entityManager);
        $workflowRunRepository = new WorkflowRunRepository($registry);
        $stepRuns = new WorkflowStepRunRepository($registry);
        $workflowStepRunRepository = null === $onJoinCheck ? $stepRuns : new InterleavingStepRunLookup($stepRuns, ['left', 'right'], $onJoinCheck);
        $payloadRepository = new WorkflowPayloadRepository($registry);
        $payloadStore = new WorkflowPayloadStore($entityManager);
        $settings = $this->createStub(FluxxSettingLookupInterface::class);
        $settings->method('findValue')->willReturn(null);
        $workflow = $this->createStub(WorkflowInterface::class);
        $workflow->method('definition')->willReturn($definition);

        return new FluxxRuntime(
            registry: new SynchronizationRegistry([$workflow]),
            entityManager: $entityManager,
            workflowRunRepository: $workflowRunRepository,
            workflowStepRunRepository: $workflowStepRunRepository,
            workflowPayloadRepository: $payloadRepository,
            workflowPayloadStore: $payloadStore,
            workflowContextFactory: new WorkflowContextFactory(),
            workflowExecutionLockManager: $this->createStub(WorkflowExecutionLockManagerInterface::class),
            workflowErrorPayloadFactory: new WorkflowErrorPayloadFactory(),
            workflowRunCompletionDecider: new WorkflowRunCompletionDecider(),
            cancellationSynchronizer: new WorkflowCancellationSynchronizer($workflowRunRepository),
            retryScheduler: new WorkflowRetryScheduler(
                $this->createStub(MessageBusInterface::class),
                new RuntimeSettingsManager($settings, 1800, 120, 60, 300, 10),
            ),
            idempotenceResolver: new WorkflowIdempotenceResolver($stepRuns, $payloadRepository, $payloadStore),
        );
    }

    private function startRun(WorkflowDefinition $definition): void
    {
        $run = new WorkflowRun('run-1', $definition->code(), $definition->sourceSystem(), $definition->targetSystem(), 'manual');
        $this->entityManager->persist($run);
        $this->entityManager->flush();
        $this->entityManager->clear();
    }

    private function workflowRun(): WorkflowRun
    {
        $this->entityManager->clear();

        return $this->entityManager->getRepository(WorkflowRun::class)->findOneBy(['runId' => 'run-1']) ?? throw new \RuntimeException('No run.');
    }
}

/**
 * Step whose work is a closure.
 */
final readonly class CallbackStep implements \Fluxx\Workflow\Step\ExecutableWorkflowStepInterface
{
    /**
     * @param \Closure(\Fluxx\Workflow\Step\WorkflowStepInput): WorkflowStepResult $work
     */
    public function __construct(
        private \Closure $work,
    ) {
    }

    public static function staticCode(): string
    {
        return 'callback';
    }

    public function code(): string
    {
        return 'callback';
    }

    public function name(): string
    {
        return 'Callback';
    }

    public function execute(\Fluxx\Workflow\Context\WorkflowContext $context, \Fluxx\Workflow\Step\WorkflowStepInput $input): WorkflowStepResult
    {
        return ($this->work)($input);
    }
}

/**
 * Runs a callback, once, when the runtime checks whether the given dependencies are complete: the
 * moment another worker can slip in.
 */
final class InterleavingStepRunLookup implements WorkflowStepRunLookupInterface
{
    /**
     * @param list<string> $watched
     */
    public function __construct(
        private readonly WorkflowStepRunLookupInterface $inner,
        private readonly array $watched,
        private ?\Closure $interleave,
    ) {
    }

    public function findByWorkflowRunOrdered(WorkflowRun $workflowRun): array
    {
        return $this->inner->findByWorkflowRunOrdered($workflowRun);
    }

    public function lockRunAndFindStepRunsOrdered(WorkflowRun $workflowRun): array
    {
        return $this->inner->lockRunAndFindStepRunsOrdered($workflowRun);
    }

    public function findLatestByWorkflowRunAndStepName(WorkflowRun $workflowRun, string $stepName, ?int $iteration = null): ?WorkflowStepRun
    {
        return $this->inner->findLatestByWorkflowRunAndStepName($workflowRun, $stepName, $iteration);
    }

    public function findCompletedByWorkflowRunAndStepNames(WorkflowRun $workflowRun, array $stepNames, ?int $iteration = null): array
    {
        if (null !== $this->interleave && $stepNames === $this->watched) {
            $interleave = $this->interleave;
            $this->interleave = null;
            $interleave();
        }

        return $this->inner->findCompletedByWorkflowRunAndStepNames($workflowRun, $stepNames, $iteration);
    }

    public function findLatestCompletedByWorkflowNameAndStepNameAndIdempotenceKey(string $workflowName, string $stepName, string $idempotenceKey): ?WorkflowStepRun
    {
        return $this->inner->findLatestCompletedByWorkflowNameAndStepNameAndIdempotenceKey($workflowName, $stepName, $idempotenceKey);
    }
}
