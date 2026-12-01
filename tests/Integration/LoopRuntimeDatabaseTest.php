<?php

declare(strict_types=1);

namespace Fluxx\Tests\Integration;

use Closure;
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
use Fluxx\Entity\Enum\WorkflowLoopRunStatus;
use Fluxx\Entity\Enum\WorkflowRunStatus;
use Fluxx\Entity\Enum\WorkflowStepRunStatus;
use Fluxx\Entity\Enum\WorkflowStepType;
use Fluxx\Entity\WorkflowLoopRun;
use Fluxx\Entity\WorkflowPayload;
use Fluxx\Entity\WorkflowRun;
use Fluxx\Entity\WorkflowStepRun;
use Fluxx\Operations\LostStepRedispatcher;
use Fluxx\Repository\FluxxSettingLookupInterface;
use Fluxx\Repository\RuntimeWorkerStateRepository;
use Fluxx\Repository\WorkflowLoopRunRepository;
use Fluxx\Repository\WorkflowPayloadRepository;
use Fluxx\Repository\WorkflowRunReportRepository;
use Fluxx\Repository\WorkflowRunRepository;
use Fluxx\Repository\WorkflowStepRunRepository;
use Fluxx\Settings\RuntimeSettingsManager;
use Fluxx\StepType\BuiltinStepTypeProvider;
use Fluxx\StepType\StepTypeRegistry;
use Fluxx\Ui\ActiveRunBoard;
use Fluxx\Ui\ActiveRunsViewFactory;
use Fluxx\Ui\RunDetails;
use Fluxx\Ui\RunTimeline;
use Fluxx\Ui\StepRunDetails;
use Fluxx\Workflow\Context\WorkflowContext;
use Fluxx\Workflow\Context\WorkflowContextFactory;
use Fluxx\Workflow\Error\BusinessWorkflowException;
use Fluxx\Workflow\Error\WorkflowErrorPayloadFactory;
use Fluxx\Workflow\Lock\RetryableWorkflowExecutionLockConflict;
use Fluxx\Workflow\Lock\WorkflowExecutionLockManagerInterface;
use Fluxx\Workflow\Loop\LoopControl;
use Fluxx\Workflow\Message\RunWorkflowStepMessage;
use Fluxx\Workflow\Payload\WorkflowPayloadStore;
use Fluxx\Workflow\Poll\PollOutcome;
use Fluxx\Workflow\Progress\StepProgressStoreInterface;
use Fluxx\Workflow\Relaunch\WorkflowRelaunchMode;
use Fluxx\Workflow\Relaunch\WorkflowRelaunchPlanner;
use Fluxx\Workflow\Relaunch\WorkflowRelaunchService;
use Fluxx\Workflow\Report\RunReportBuilder;
use Fluxx\Workflow\Report\StepReport;
use Fluxx\Workflow\Result\WorkflowStepResult;
use Fluxx\Workflow\Runtime\FluxxRuntime;
use Fluxx\Workflow\Runtime\StepRateLimiter;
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
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Switchyard\Contracts\Failure\RetryLaterFailure;
use Symfony\Component\DependencyInjection\ServiceLocator;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

/**
 * Runs loops and polling steps end to end through FluxxRuntime, with workers simulated by a queue
 * processed in several orders. Runs against SQLite by default, FLUXX_TEST_DATABASE_URL otherwise.
 */
final class LoopRuntimeDatabaseTest extends TestCase
{
    private ?string $url = null;
    private Connection $connection;
    private EntityManager $entityManager;
    private SchemaTool $schemaTool;

    /** @var list<\Doctrine\ORM\Mapping\ClassMetadata<object>> */
    private array $metadata;

    /** @var list<string> */
    private array $written = [];

    private ?int $failOnPage = null;

    /** @var list<list<string>> what the step after the loop read of its output, one list per time it ran */
    private array $summarized = [];

    protected function setUp(): void
    {
        $this->url = getenv('FLUXX_TEST_DATABASE_URL') ?: null;

        if (null === $this->url && !\extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('Requires pdo_sqlite or FLUXX_TEST_DATABASE_URL.');
        }

        $this->connection = DriverManager::getConnection(
            null !== $this->url
                ? (new DsnParser(['postgresql' => 'pdo_pgsql']))->parse($this->url)
                : ['driver' => 'pdo_sqlite', 'memory' => true],
        );

        $configuration = ORMSetup::createAttributeMetadataConfig([__DIR__.'/../../src/Entity'], true);
        $configuration->setNamingStrategy(new UnderscoreNamingStrategy(\CASE_LOWER, true));
        $configuration->enableNativeLazyObjects(true);
        $configuration->setRepositoryFactory(new class($this->registry(...)) implements RepositoryFactory {
            /** @var array<string, EntityRepository<object>> */
            private array $repositories = [];

            public function __construct(private readonly \Closure $registry)
            {
            }

            public function getRepository(EntityManagerInterface $entityManager, string $entityName): EntityRepository
            {
                $class = $entityManager->getClassMetadata($entityName)->customRepositoryClassName ?? EntityRepository::class;

                return $this->repositories[$entityName] ??= EntityRepository::class === $class
                    ? new EntityRepository($entityManager, $entityManager->getClassMetadata($entityName))
                    : new $class(($this->registry)());
            }
        });
        $this->entityManager = new EntityManager($this->connection, $configuration);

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

    /**
     * @return iterable<string, array{string}>
     */
    public static function workerOrders(): iterable
    {
        yield 'oldest message first' => ['fifo'];
        yield 'newest message first' => ['lifo'];
        yield 'random workers' => ['random'];
    }

    #[Test]
    #[DataProvider('workerOrders')]
    public function aPipelinedLoopProcessesEveryBatchOnceAndWritesThemInOrder(string $order): void
    {
        $definition = $this->contactsWorkflow(pages: 5, maxInFlight: 3);

        $this->drive($definition, $order);

        $run = $this->workflowRun();
        self::assertSame(WorkflowRunStatus::Completed, $run->status());
        self::assertSame(['P1-A', 'P1-B', 'P2-A', 'P2-B', 'P3-A', 'P3-B', 'P4-A', 'P4-B', 'P5-A', 'P5-B'], $this->written);

        $loopRun = $this->loopRun();
        self::assertSame(WorkflowLoopRunStatus::Completed, $loopRun->status());
        self::assertSame(5, $loopRun->openedCount());
        self::assertSame(5, $loopRun->completedCount());
        self::assertSame(5, $loopRun->lastIteration());

        $loopStepRun = $this->stepRun('batches');
        self::assertSame(WorkflowStepRunStatus::Completed, $loopStepRun->status());
        self::assertSame(10, $loopStepRun->processedCount());
        self::assertCount(15, array_filter($this->stepRuns(), static fn (WorkflowStepRun $stepRun): bool => null !== $stepRun->iteration()));
        self::assertSame(WorkflowStepRunStatus::Completed, $this->stepRun('summary')->status());
        self::assertSame(['page' => 3], $this->stepRun('read_batch', 3)->loopCursor());
        self::assertNull($this->stepRun('read_batch', 1)->loopCursor());
    }

    #[Test]
    #[DataProvider('workerOrders')]
    public function anInnerStepReadsAnInnerAncestorOfItsOwnBatch(string $order): void
    {
        $read = new LoopCallbackStep(static function (WorkflowStepInput $input): WorkflowStepResult {
            $page = $input->loopCursor()['page'] ?? 1;

            return new WorkflowStepResult(
                records: [['page' => $page]],
                loop: $page < 6 ? LoopControl::next(['page' => $page + 1]) : LoopControl::done(),
            );
        });
        $write = new LoopCallbackStep(function (WorkflowStepInput $input): WorkflowStepResult {
            $this->written[] = \sprintf('%d:%d', $input->iteration(), $input->recordsFromAncestor('read_batch')[0]['page']);

            return new WorkflowStepResult();
        });
        $definition = new WorkflowDefinition('contacts', 'Contacts', 'API', 'Hubspot', [
            WorkflowStepDefinition::loop('batches', 'Batches', maxIterations: 10, maxInFlight: 3, steps: [
                new WorkflowStepDefinition('read_batch', 'Read', WorkflowStepType::Read, $read),
                new WorkflowStepDefinition('map', 'Map', WorkflowStepType::Transform, new LoopCallbackStep(static fn (): WorkflowStepResult => new WorkflowStepResult(records: [['mapped' => true]])), ['read_batch']),
                new WorkflowStepDefinition('write', 'Write', WorkflowStepType::Write, $write, ['map'], reads: ['read_batch']),
            ]),
        ]);

        $this->drive($definition, $order);

        self::assertSame(WorkflowRunStatus::Completed, $this->workflowRun()->status());
        $written = $this->written;
        sort($written);
        self::assertSame(['1:1', '2:2', '3:3', '4:4', '5:5', '6:6'], $written, 'Each batch reads the output of its own batch.');
    }

    #[Test]
    public function aJoinThatForwardsRecordsPassesOnTheRecordsOfItsBranchesWithinEachBatch(): void
    {
        $read = new LoopCallbackStep(static function (WorkflowStepInput $input): WorkflowStepResult {
            $page = $input->loopCursor()['page'] ?? 1;

            return new WorkflowStepResult(
                records: [['page' => $page]],
                loop: $page < 3 ? LoopControl::next(['page' => $page + 1]) : LoopControl::done(),
            );
        });
        $branch = static fn (string $label): LoopCallbackStep => new LoopCallbackStep(static fn (WorkflowStepInput $input): WorkflowStepResult => new WorkflowStepResult(
            records: [['from' => $label, 'page' => $input->mergedRecords()[0]['page']]],
        ));
        $link = new LoopCallbackStep(function (WorkflowStepInput $input): WorkflowStepResult {
            $records = $input->mergedRecords();
            usort($records, static fn (array $left, array $right): int => $left['from'] <=> $right['from']);
            $this->written[] = \sprintf('%d:%s', $input->iteration(), implode(',', array_map(static fn (array $record): string => $record['from'].$record['page'], $records)));

            return new WorkflowStepResult();
        });
        $definition = new WorkflowDefinition('contacts', 'Contacts', 'API', 'Hubspot', [
            WorkflowStepDefinition::loop('batches', 'Batches', maxIterations: 10, maxInFlight: 3, steps: [
                new WorkflowStepDefinition('read_batch', 'Read', WorkflowStepType::Read, $read),
                new WorkflowStepDefinition('write_a', 'Write A', WorkflowStepType::Write, $branch('a'), ['read_batch']),
                new WorkflowStepDefinition('write_b', 'Write B', WorkflowStepType::Write, $branch('b'), ['read_batch']),
                WorkflowStepDefinition::join('writes_done', 'Writes done', ['write_a', 'write_b'], forwardRecords: true),
                new WorkflowStepDefinition('link', 'Link', WorkflowStepType::Linker, $link, ['writes_done']),
            ]),
        ]);

        $this->drive($definition, 'random');

        self::assertSame(WorkflowRunStatus::Completed, $this->workflowRun()->status());
        $written = $this->written;
        sort($written);
        self::assertSame(['1:a1,b1', '2:a2,b2', '3:a3,b3'], $written);
    }

    #[Test]
    #[DataProvider('workerOrders')]
    public function anIdleLoopWaitsForTheWorkItsBatchesAddThenEnds(string $order): void
    {
        // A snowball queue: each item processed below 4 adds two more, as discovered relations would.
        $queue = [1];
        $read = new LoopCallbackStep(static function (WorkflowStepInput $input) use (&$queue): WorkflowStepResult {
            if ([] === $queue) {
                return new WorkflowStepResult(loop: LoopControl::idle(1));
            }

            return new WorkflowStepResult(records: [['item' => array_shift($queue)]], loop: LoopControl::next([]));
        });
        $write = new LoopCallbackStep(function (WorkflowStepInput $input) use (&$queue): WorkflowStepResult {
            foreach ($input->mergedRecords() as $record) {
                $this->written[] = $record['item'];

                if ($record['item'] < 4) {
                    $queue[] = $record['item'] * 2;
                    $queue[] = $record['item'] * 2 + 1;
                }
            }

            return new WorkflowStepResult();
        });
        $definition = new WorkflowDefinition('contacts', 'Contacts', 'API', 'Hubspot', [
            WorkflowStepDefinition::loop('batches', 'Batches', maxIterations: 50, maxInFlight: 3, steps: [
                new WorkflowStepDefinition('read_batch', 'Read', WorkflowStepType::Read, $read),
                new WorkflowStepDefinition('write', 'Write', WorkflowStepType::Write, $write, ['read_batch']),
            ]),
        ]);

        $this->drive($definition, $order);

        self::assertSame(WorkflowRunStatus::Completed, $this->workflowRun()->status());
        $written = $this->written;
        sort($written);
        self::assertSame([1, 2, 3, 4, 5, 6, 7], $written, 'Every item the batches added is processed.');
        self::assertSame(WorkflowLoopRunStatus::Completed, $this->loopRun()->status());
        self::assertSame(7, $this->loopRun()->lastIteration(), 'The request that found nothing left opens no batch.');
        self::assertCount(7, array_filter($this->stepRuns(), static fn (WorkflowStepRun $stepRun): bool => 'write' === $stepRun->stepName()), 'No inner step runs on an empty batch.');
        self::assertSame('nothing_left', $this->stepRun('read_batch', 8)->metadata()['loop_end'] ?? null);
    }

    #[Test]
    public function anIdleLoopWithNothingInFlightEndsAfterAskingTwice(): void
    {
        $asked = 0;
        $definition = new WorkflowDefinition('contacts', 'Contacts', 'API', 'Hubspot', [
            WorkflowStepDefinition::loop('batches', 'Batches', maxIterations: 50, steps: [
                new WorkflowStepDefinition('read_batch', 'Read', WorkflowStepType::Read, new LoopCallbackStep(static function () use (&$asked): WorkflowStepResult {
                    ++$asked;

                    return new WorkflowStepResult(loop: LoopControl::idle(1));
                })),
            ]),
        ]);

        $this->drive($definition, 'fifo');

        self::assertSame(WorkflowRunStatus::Completed, $this->workflowRun()->status());
        self::assertSame(2, $asked);
        self::assertSame(1, $this->stepRun('read_batch', 1)->pollAttempts());
    }

    #[Test]
    public function aSequentialLoopNeverOpensAnIterationBeforeThePreviousOneCompleted(): void
    {
        $opened = [];
        $definition = $this->contactsWorkflow(pages: 3, maxInFlight: 1, onRead: function (int $page) use (&$opened): void {
            $opened[] = [$page, \count($this->written)];
        });

        $this->drive($definition, 'random');

        self::assertSame([[1, 0], [2, 2], [3, 4]], $opened);
        self::assertSame(WorkflowRunStatus::Completed, $this->workflowRun()->status());
    }

    #[Test]
    public function aFailedBatchStopsTheLoopOnceTheBatchesInFlightHaveFinished(): void
    {
        $definition = $this->contactsWorkflow(pages: 8, maxInFlight: 3, failOnPage: 3);

        $failures = $this->drive($definition, 'fifo');

        $run = $this->workflowRun();
        self::assertSame(1, $failures);
        self::assertSame(WorkflowRunStatus::PartiallyFailed, $run->status());
        self::assertStringContainsString('Iteration 3 of loop "batches" failed at step "write"', (string) $run->errorMessage());

        $loopRun = $this->loopRun();
        self::assertSame(WorkflowLoopRunStatus::Failed, $loopRun->status());
        self::assertSame(3, $loopRun->failedIteration());
        self::assertLessThanOrEqual(5, $loopRun->openedCount(), 'No iteration opens once a batch failed.');
        self::assertSame(['P1-A', 'P1-B', 'P2-A', 'P2-B'], $this->written);
        self::assertSame(WorkflowStepRunStatus::Failed, $this->stepRun('batches')->status());
        self::assertNull($this->findStepRun('summary'));
    }

    #[Test]
    public function aDriverAskingForMoreThanMaxIterationsFailsTheLoop(): void
    {
        $definition = $this->contactsWorkflow(pages: 100, maxInFlight: 2, maxIterations: 4);

        $this->drive($definition, 'fifo');

        self::assertSame(WorkflowRunStatus::PartiallyFailed, $this->workflowRun()->status());
        self::assertSame(4, $this->loopRun()->openedCount());
        self::assertStringContainsString('asked for iteration 5, past its max of 4 iterations', (string) $this->stepRun('batches')->errorMessage());
        self::assertCount(8, $this->written, 'The four iterations opened still complete.');
    }

    #[Test]
    public function aDriverReturningNoLoopControlFailsItsIteration(): void
    {
        $definition = new WorkflowDefinition('contacts', 'Contacts', 'API', 'Hubspot', [
            WorkflowStepDefinition::loop('batches', 'Batches', maxIterations: 5, steps: [
                new WorkflowStepDefinition('read_batch', 'Read', WorkflowStepType::Read, new LoopCallbackStep(static fn (): WorkflowStepResult => new WorkflowStepResult(records: [['id' => 1]]))),
            ]),
        ]);

        $this->drive($definition, 'fifo');

        self::assertSame(WorkflowRunStatus::Failed, $this->workflowRun()->status());
        self::assertStringContainsString('returned no LoopControl', (string) $this->stepRun('read_batch', 1)->errorMessage());
    }

    #[Test]
    public function payloadsOfCompletedIterationsCanBePrunedDuringTheRun(): void
    {
        $definition = $this->contactsWorkflow(pages: 3, maxInFlight: 2, prune: true);

        $this->drive($definition, 'fifo');

        self::assertSame(WorkflowRunStatus::Completed, $this->workflowRun()->status());
        self::assertCount(6, $this->written);
        $innerPayloads = array_filter(
            $this->entityManager->getRepository(WorkflowPayload::class)->findAll(),
            static fn (WorkflowPayload $payload): bool => \in_array($payload->targetStepName(), ['map', 'write'], true),
        );
        self::assertSame([], $innerPayloads);
        self::assertSame(['page' => 2], $this->stepRun('read_batch', 2)->loopCursor(), 'The cursor survives the pruning.');
    }

    #[Test]
    #[DataProvider('workerOrders')]
    public function theStepAfterALoopReadsTheOutputOfEveryBatchInBatchOrder(string $order): void
    {
        $definition = $this->contactsWorkflow(pages: 5, maxInFlight: 3, prune: true, output: 'map');

        $this->drive($definition, $order);

        self::assertSame(WorkflowRunStatus::Completed, $this->workflowRun()->status());
        self::assertSame([['P1-A', 'P1-B', 'P2-A', 'P2-B', 'P3-A', 'P3-B', 'P4-A', 'P4-B', 'P5-A', 'P5-B']], $this->summarized, 'Batch 1 first, and pruning keeps the output.');
        $innerPayloads = array_filter(
            $this->entityManager->getRepository(WorkflowPayload::class)->findAll(),
            static fn (WorkflowPayload $payload): bool => \in_array($payload->targetStepName(), ['map', 'write'], true),
        );
        self::assertSame([], $innerPayloads, 'The inner payloads are still pruned.');
    }

    #[Test]
    public function aBatchWhoseOutputWasDeletedFailsTheStepThatReadsIt(): void
    {
        $definition = $this->contactsWorkflow(pages: 3, maxInFlight: 1, output: 'map');
        $this->drive($definition, 'fifo');

        // As a payload purge running during a long run would do.
        $this->entityManager->createQueryBuilder()
            ->delete(WorkflowPayload::class, 'workflow_payload')
            ->where('workflow_payload.targetStepName = :loop')
            ->andWhere('workflow_payload.sequence = 2')
            ->setParameter('loop', 'batches')
            ->getQuery()
            ->execute();
        $this->summarized = [];

        [$runId, $messages] = $this->relaunch($definition, WorkflowRelaunchMode::Step, 'summary');
        $this->drive($definition, 'fifo', $runId, $messages);

        self::assertSame(WorkflowRunStatus::Failed, $this->workflowRun($runId)->status());
        self::assertStringContainsString('batches 2 have none', (string) $this->stepRun('summary', null, $runId)->errorMessage());
        self::assertSame([], $this->summarized);
    }

    #[Test]
    public function aLoopResumedFromAFailedBatchKeepsOneOutputPerBatch(): void
    {
        $definition = $this->contactsWorkflow(pages: 5, maxInFlight: 2, failOnPage: 3, output: 'map');
        $this->drive($definition, 'fifo');
        self::assertSame([], $this->summarized, 'The step after a failed loop does not run.');
        $this->failOnPage = null;

        [$runId, $messages] = $this->relaunch($definition, WorkflowRelaunchMode::Resume);
        $this->drive($definition, 'random', $runId, $messages);

        self::assertSame(WorkflowRunStatus::Completed, $this->workflowRun($runId)->status());
        self::assertSame([['P1-A', 'P1-B', 'P2-A', 'P2-B', 'P3-A', 'P3-B', 'P4-A', 'P4-B', 'P5-A', 'P5-B']], $this->summarized, 'Batches 1 and 2 carried over, batch 3 run again once.');
    }

    #[Test]
    public function aLoopRelaunchedFromABatchCarriesTheOutputOfTheBatchesBefore(): void
    {
        $definition = $this->contactsWorkflow(pages: 5, maxInFlight: 2, output: 'map');
        $this->drive($definition, 'fifo');
        $this->summarized = [];

        [$runId, $messages] = $this->relaunch($definition, WorkflowRelaunchMode::Step, 'batches', fromIteration: 4);
        $this->drive($definition, 'lifo', $runId, $messages);

        self::assertSame(WorkflowRunStatus::Completed, $this->workflowRun($runId)->status());
        self::assertSame(['P4-A', 'P4-B', 'P5-A', 'P5-B'], $this->written, 'Only batches 4 and 5 run again.');
        self::assertSame([['P1-A', 'P1-B', 'P2-A', 'P2-B', 'P3-A', 'P3-B', 'P4-A', 'P4-B', 'P5-A', 'P5-B']], $this->summarized);
    }

    #[Test]
    public function aStepRelaunchedAfterAPreservedLoopStillReadsItsOutput(): void
    {
        $definition = $this->contactsWorkflow(pages: 3, maxInFlight: 2, output: 'map');
        $this->drive($definition, 'fifo');
        $this->summarized = [];

        [$runId, $messages] = $this->relaunch($definition, WorkflowRelaunchMode::Step, 'summary');
        $this->drive($definition, 'fifo', $runId, $messages);

        self::assertSame(WorkflowRunStatus::Completed, $this->workflowRun($runId)->status());
        self::assertSame([], $this->written, 'No batch runs again.');
        self::assertSame([['P1-A', 'P1-B', 'P2-A', 'P2-B', 'P3-A', 'P3-B']], $this->summarized);
    }

    #[Test]
    public function aResumePicksTheLoopUpAgainFromTheFailedBatch(): void
    {
        $definition = $this->contactsWorkflow(pages: 8, maxInFlight: 3, failOnPage: 3);
        $this->drive($definition, 'fifo');
        $this->failOnPage = null;

        [$runId, $messages] = $this->relaunch($definition, WorkflowRelaunchMode::Resume);

        self::assertSame([['code' => 'batches', 'iteration' => null]], $messages);
        $this->drive($definition, 'random', $runId, $messages);

        self::assertSame(WorkflowRunStatus::Completed, $this->workflowRun($runId)->status());
        self::assertSame(['P3-A', 'P3-B', 'P4-A', 'P4-B', 'P5-A', 'P5-B', 'P6-A', 'P6-B', 'P7-A', 'P7-B', 'P8-A', 'P8-B'], $this->written);
        self::assertSame(['page' => 3], $this->stepRun('read_batch', 3, $runId)->loopCursor());
        self::assertSame('preserved', $this->stepRun('write', 2, $runId)->metadata()['relaunch']['status']);
        self::assertSame(8, $this->loopRun($runId)->openedCount());
        self::assertSame(16, $this->stepRun('batches', null, $runId)->processedCount(), 'Preserved batches count in the loop total.');
    }

    #[Test]
    public function aLoopRelaunchedFromAnIterationReplaysOnlyTheBatchesFromThere(): void
    {
        $definition = $this->contactsWorkflow(pages: 5, maxInFlight: 2);
        $this->drive($definition, 'fifo');

        [$runId, $messages] = $this->relaunch($definition, WorkflowRelaunchMode::Step, 'batches', fromIteration: 4);
        $this->drive($definition, 'lifo', $runId, $messages);

        self::assertSame(WorkflowRunStatus::Completed, $this->workflowRun($runId)->status());
        self::assertSame(['P4-A', 'P4-B', 'P5-A', 'P5-B'], $this->written);
        self::assertCount(9, array_filter(
            $this->stepRuns($runId),
            static fn (WorkflowStepRun $stepRun): bool => ($stepRun->metadata()['relaunch']['status'] ?? null) === 'preserved' && null !== $stepRun->iteration(),
        ));
        self::assertSame(WorkflowStepRunStatus::Completed, $this->stepRun('summary', null, $runId)->status());
    }

    #[Test]
    public function aLoopCannotBeRelaunchedFromAnIterationItNeverOpened(): void
    {
        $definition = $this->contactsWorkflow(pages: 3, maxInFlight: 1);
        $this->drive($definition, 'fifo');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Iteration 7 of loop "batches" was never opened');

        $this->relaunch($definition, WorkflowRelaunchMode::Step, 'batches', fromIteration: 7);
    }

    #[Test]
    public function theRunReportAddsUpEveryBatchOfALoop(): void
    {
        $definition = $this->contactsWorkflow(pages: 5, maxInFlight: 3);
        $this->drive($definition, 'random');
        $workflow = $this->createStub(WorkflowInterface::class);
        $workflow->method('definition')->willReturn($definition);

        $report = (new RunReportBuilder(
            new SynchronizationRegistry([$workflow]),
            new WorkflowStepRunRepository($this->registry()),
            $this->createStub(ContainerInterface::class),
        ))->build($this->workflowRun());

        self::assertSame(10, $report['summary']['objects']['created']);
        self::assertCount(1, $report['anomalies'], 'The same anomaly raised by every batch is reported once.');
        self::assertSame(5, $report['anomalies'][0]['lines']['K_USER 2']);
        self::assertSame(6, $report['anomalies'][0]['line_total']);
        // The loop is one node of the critical path; finish times to the second may leave out the quick last step.
        self::assertSame(['open', 'batches'], \array_slice($report['critical_path'], 0, 2));

        $write = array_values(array_filter($report['steps'], static fn (array $step): bool => 'write' === $step['code']))[0];
        self::assertSame('Write', $write['name']);
        self::assertSame('batches', $write['loop']);
        self::assertSame(5, $write['iterations']);
        self::assertSame(10, $write['processed_count']);
        self::assertSame('step', $write['report']);
    }

    #[Test]
    public function aBatchStepWhoseMessageWasLostIsSentAgainBySelfHealing(): void
    {
        $definition = $this->contactsWorkflow(pages: 4, maxInFlight: 2);
        $this->drive($definition, 'fifo', lose: static fn (array $step): bool => 'map' === $step['code'] && ($step['iteration'] ?? null) === 2);

        self::assertSame(WorkflowRunStatus::Running, $this->workflowRun()->status(), 'The lost batch holds the run.');
        self::assertSame(WorkflowStepRunStatus::Pending, $this->stepRun('map', 2)->status());

        sleep(2);
        $dispatched = [];
        $messageBus = $this->createStub(MessageBusInterface::class);
        $messageBus->method('dispatch')->willReturnCallback(static function (object $message) use (&$dispatched): Envelope {
            $envelope = $message instanceof Envelope ? $message : new Envelope($message);
            $inner = $envelope->getMessage();

            if ($inner instanceof RunWorkflowStepMessage) {
                $dispatched[] = ['code' => $inner->stepCode(), 'iteration' => $inner->iteration()];
            }

            return $envelope;
        });
        $registry = $this->registry();
        $settings = $this->createStub(FluxxSettingLookupInterface::class);
        $settings->method('findValue')->willReturn(null);

        $redispatched = (new LostStepRedispatcher(
            new WorkflowRunRepository($registry),
            new WorkflowStepRunRepository($registry),
            new RuntimeWorkerStateRepository($registry),
            new RuntimeSettingsManager($settings, 1800, 120, 60, 300, 10),
            $messageBus,
        ))->redispatch(staleSeconds: 1);

        self::assertSame([['runId' => 'run-1', 'workflowCode' => 'contacts', 'stepCode' => 'map', 'iteration' => 2]], $redispatched);
        $this->entityManager->clear();
        $this->drive($definition, 'fifo', 'run-1', $dispatched);

        self::assertSame(WorkflowRunStatus::Completed, $this->workflowRun()->status());
        self::assertCount(8, $this->written);
    }

    #[Test]
    public function aBatchStepLeftRunningByAKilledWorkerIsRunAgainBySelfHealing(): void
    {
        $definition = $this->contactsWorkflow(pages: 4, maxInFlight: 2);
        $this->drive($definition, 'fifo', lose: static fn (array $step): bool => 'map' === $step['code'] && ($step['iteration'] ?? null) === 2);
        // The worker took the message, marked the step running, then was killed (SIGKILL) before saving anything.
        $this->connection->executeStatement(
            "UPDATE fluxx_workflow_step_run SET status = 'running', started_at = :startedAt WHERE step_name = 'map' AND iteration = 2",
            ['startedAt' => (new \DateTimeImmutable('-1 hour'))->format('Y-m-d H:i:s')],
        );

        $dispatched = [];
        $messageBus = $this->createStub(MessageBusInterface::class);
        $messageBus->method('dispatch')->willReturnCallback(static function (object $message) use (&$dispatched): Envelope {
            $envelope = $message instanceof Envelope ? $message : new Envelope($message);
            $inner = $envelope->getMessage();

            if ($inner instanceof RunWorkflowStepMessage) {
                $dispatched[] = ['code' => $inner->stepCode(), 'iteration' => $inner->iteration()];
            }

            return $envelope;
        });
        $registry = $this->registry();
        $settings = $this->createStub(FluxxSettingLookupInterface::class);
        $settings->method('findValue')->willReturn(null);
        $this->entityManager->clear();

        $redispatched = (new LostStepRedispatcher(
            new WorkflowRunRepository($registry),
            new WorkflowStepRunRepository($registry),
            new RuntimeWorkerStateRepository($registry),
            new RuntimeSettingsManager($settings, 1800, 120, 60, 300, 10),
            $messageBus,
            $this->entityManager,
        ))->redispatch(staleSeconds: 60);

        self::assertSame([['runId' => 'run-1', 'workflowCode' => 'contacts', 'stepCode' => 'map', 'iteration' => 2]], $redispatched);
        self::assertSame('retrying', $this->connection->fetchOne("SELECT status FROM fluxx_workflow_step_run WHERE step_name = 'map' AND iteration = 2"));
        $this->entityManager->clear();
        $this->drive($definition, 'fifo', 'run-1', $dispatched);

        self::assertSame(WorkflowRunStatus::Completed, $this->workflowRun()->status());
        self::assertSame(1, $this->stepRun('map', 2)->retryCount());
    }

    #[Test]
    public function theActiveRunsBoardShowsARunHeldInItsLoop(): void
    {
        $definition = $this->contactsWorkflow(pages: 4, maxInFlight: 2);
        $this->drive($definition, 'fifo', lose: static fn (array $step): bool => 'map' === $step['code'] && ($step['iteration'] ?? null) === 2);
        $registry = $this->registry();
        $settings = $this->createStub(FluxxSettingLookupInterface::class);
        $settings->method('findValue')->willReturn(null);
        $workflow = $this->createStub(WorkflowInterface::class);
        $workflow->method('definition')->willReturn($definition);
        $progressStore = $this->createStub(StepProgressStoreInterface::class);
        $progressStore->method('forRun')->willReturn([]);

        $page = (new ActiveRunBoard(
            new WorkflowRunRepository($registry),
            new WorkflowStepRunRepository($registry),
            new WorkflowLoopRunRepository($registry),
            new RuntimeWorkerStateRepository($registry),
            new RuntimeSettingsManager($settings, 1800, 120, 60, 300, 10),
            new ActiveRunsViewFactory(new SynchronizationRegistry([$workflow]), new StepTypeRegistry([new BuiltinStepTypeProvider()])),
            $progressStore,
        ))->page();

        self::assertCount(1, $page->rows());
        $loop = $page->rows()[0]->currentSteps()[0]->loop();
        self::assertNotNull($loop);
        self::assertSame([['code' => 'map', 'name' => 'Map', 'iterations' => '2']], $loop->inFlight());

        // The run page and the page of one batch of an inner step, built as their controllers build them.
        $stepTypes = new StepTypeRegistry([new BuiltinStepTypeProvider()]);
        $workflows = new SynchronizationRegistry([$workflow]);
        $run = (new RunDetails(
            $workflows,
            $stepTypes,
            new WorkflowRunRepository($registry),
            new WorkflowStepRunRepository($registry),
            new RunTimeline($workflows, $stepTypes),
            new WorkflowRunReportRepository($registry),
        ))->forWorkflowCodeAndRunId('contacts', 'run-1');
        // One row per inner step under its loop, adding up its batches, never one row per batch.
        self::assertSame(['open', 'batches', 'read_batch', 'map', 'write'], array_map(static fn ($step): string => $step->code(), $run->steps()));
        $readRow = $run->steps()[2];
        self::assertTrue($readRow->isBatchSummary());
        self::assertSame('Read a batch', $readRow->name());
        self::assertGreaterThanOrEqual(2, $run->steps()[3]->batchCount(), 'map ran for batch 1 and was claimed for batch 2.');
        self::assertGreaterThanOrEqual(1, $run->steps()[3]->activeBatchCount(), 'The batch whose message was lost is still in progress.');
        self::assertSame('running', $run->steps()[3]->status());
        self::assertSame(2 * (int) $readRow->batchCount(), $readRow->processedCount(), 'read_batch reads 2 records per batch.');
        self::assertFalse($run->steps()[1]->isBatchSummary());
        $loopRow = array_values(array_filter($run->timeline()->steps(), static fn ($step): bool => 'batches' === $step->code()))[0];
        self::assertSame(['read_batch', 'map', 'write'], array_column($loopRow->loop()?->lanes() ?? [], 'code'));

        $batch = (new StepRunDetails(
            $workflows,
            $stepTypes,
            new WorkflowStepRunRepository($registry),
            new WorkflowPayloadRepository($registry),
            new WorkflowPayloadStore($this->entityManager),
        ))->forWorkflowRunAndStepCode('contacts', 'run-1', 'read_batch', 3);
        self::assertSame(3, $batch->iteration());
        self::assertSame('batches', $batch->loopCode());
        self::assertSame('{"page":3}', $batch->loopCursorJson());
    }

    #[Test]
    public function aBatchWhoseFlushClosesTheEntityManagerStillFailsItsLoop(): void
    {
        $entityManager = $this->entityManager;
        $definition = new WorkflowDefinition('contacts', 'Contacts', 'API', 'Hubspot', [
            WorkflowStepDefinition::loop('batches', 'Batches', maxIterations: 5, steps: [
                new WorkflowStepDefinition('read_batch', 'Read', WorkflowStepType::Read, new LoopCallbackStep(static function () use ($entityManager): WorkflowStepResult {
                    // A second loop run for the same loop: its insert breaks a unique key when the step is saved.
                    $run = $entityManager->getRepository(WorkflowRun::class)->findOneBy(['runId' => 'run-1']);
                    $entityManager->persist(new WorkflowLoopRun($run, 'batches', 5, 1));

                    return new WorkflowStepResult(records: [['id' => 1]], loop: LoopControl::done());
                })),
            ]),
        ]);
        $runtime = $this->runtime($definition);
        $this->startRun($definition);
        $next = $runtime->runStep('run-1', 'batches');

        try {
            $runtime->runStep('run-1', $next[0]['code'], $next[0]['iteration']);
            self::fail('The step must fail.');
        } catch (\Throwable $exception) {
            self::assertFalse($this->entityManager->isOpen(), \sprintf('The failed flush closed the entity manager (%s).', $exception->getMessage()));
        }

        $connection = $this->connection;
        self::assertSame('failed', $connection->fetchOne("SELECT status FROM fluxx_workflow_run WHERE run_id = 'run-1'"));
        self::assertSame('failed', $connection->fetchOne("SELECT status FROM fluxx_workflow_loop_run WHERE loop_code = 'batches'"), 'The loop does not stay running.');
        self::assertSame(1, (int) $connection->fetchOne("SELECT failed_iteration FROM fluxx_workflow_loop_run WHERE loop_code = 'batches'"));
        self::assertSame('failed', $connection->fetchOne("SELECT status FROM fluxx_workflow_step_run WHERE step_name = 'batches' AND iteration IS NULL"));
    }

    #[Test]
    public function aPollingStepWaitsThenCompletesOnceReady(): void
    {
        $attempts = 0;
        $definition = new WorkflowDefinition('invoices', 'Invoices', 'ERP', 'Accounting', [
            new WorkflowStepDefinition('request', 'Request export', WorkflowStepType::Write, new LoopCallbackStep(static fn (): WorkflowStepResult => new WorkflowStepResult(records: [['export_id' => 42]]))),
            WorkflowStepDefinition::poll('export_ready', 'Export ready?', new LoopCallbackStep(static function (WorkflowStepInput $input) use (&$attempts): WorkflowStepResult {
                ++$attempts;

                return $attempts < 3
                    ? new WorkflowStepResult(poll: PollOutcome::notYet(\sprintf('Export at %d%%', $attempts * 40)))
                    : new WorkflowStepResult(records: [['url' => 'https://erp.test/exports/'.$input->mergedRecords()[0]['export_id']]], poll: PollOutcome::ready());
            }), everySeconds: 30, timeoutSeconds: 3600, dependsOn: ['request']),
            new WorkflowStepDefinition('download', 'Download', WorkflowStepType::Read, new LoopCallbackStep(function (WorkflowStepInput $input): WorkflowStepResult {
                $this->written[] = $input->mergedRecords()[0]['url'];

                return new WorkflowStepResult();
            }), ['export_ready']),
        ]);

        $runtime = $this->runtime($definition);
        $this->startRun($definition);

        self::assertSame([['code' => 'export_ready', 'type' => 'poll']], $runtime->runStep('run-1', 'request'));

        $next = $runtime->runStep('run-1', 'export_ready');
        self::assertSame('export_ready', $next[0]['code']);
        self::assertSame(30000, $next[0]['delay_ms']);
        $this->entityManager->clear();
        self::assertSame(WorkflowStepRunStatus::Waiting, $this->stepRun('export_ready')->status());
        self::assertSame('Export at 40%', $this->stepRun('export_ready')->pollMessage());
        self::assertSame(WorkflowRunStatus::Waiting, $this->workflowRun()->status());

        $runtime->runStep('run-1', 'export_ready');
        self::assertSame([['code' => 'download', 'type' => 'read']], $runtime->runStep('run-1', 'export_ready'));
        $runtime->runStep('run-1', 'download');

        $this->entityManager->clear();
        self::assertSame(WorkflowRunStatus::Completed, $this->workflowRun()->status());
        self::assertSame(2, $this->stepRun('export_ready')->pollAttempts());
        self::assertSame(['https://erp.test/exports/42'], $this->written);
    }

    #[Test]
    public function aPollingStepFailsPastItsTimeout(): void
    {
        $definition = new WorkflowDefinition('invoices', 'Invoices', 'ERP', 'Accounting', [
            WorkflowStepDefinition::poll('export_ready', 'Export ready?', new LoopCallbackStep(
                static fn (): WorkflowStepResult => new WorkflowStepResult(poll: PollOutcome::notYet('Export at 10%')),
            ), everySeconds: 1, timeoutSeconds: 1),
        ]);

        $runtime = $this->runtime($definition);
        $this->startRun($definition);
        $runtime->runStep('run-1', 'export_ready');
        sleep(2);

        try {
            $runtime->runStep('run-1', 'export_ready');
            self::fail('The polling step must fail past its timeout.');
        } catch (WorkflowStepFailedException $exception) {
            self::assertStringContainsString('still not ready after 2 attempts in 1 seconds: Export at 10%', $exception->getMessage());
        }

        $this->entityManager->clear();
        self::assertSame(WorkflowRunStatus::Failed, $this->workflowRun()->status());
    }

    #[Test]
    public function aStepOverItsRateLimitWaitsWithoutRunningNorCountingAnAttempt(): void
    {
        $crm = new RateLimiterFactory(['id' => 'crm', 'policy' => 'fixed_window', 'limit' => 1, 'interval' => '60 seconds'], new InMemoryStorage());
        $crm->create()->consume(1);
        $ran = 0;
        $definition = new WorkflowDefinition('contacts', 'Contacts', 'ERP', 'CRM', [
            new WorkflowStepDefinition('push', 'Push contacts', WorkflowStepType::Write, new LoopCallbackStep(static function () use (&$ran): WorkflowStepResult {
                ++$ran;

                return new WorkflowStepResult();
            }), rateLimiters: ['crm']),
        ]);

        $runtime = $this->runtime($definition, new StepRateLimiter(self::limiters(['crm' => $crm]), ['crm' => null]));
        $this->startRun($definition);
        $next = $runtime->runStep('run-1', 'push');

        self::assertSame(0, $ran, 'the step did not run');
        self::assertSame('push', $next[0]['code']);
        self::assertGreaterThan(50_000, $next[0]['delay_ms'] ?? 0, 'it runs again once the window is over');
        $step = $this->stepRun('push');
        self::assertSame(WorkflowStepRunStatus::Waiting, $step->status());
        self::assertSame('Rate limit crm reached', $step->pollMessage());
        self::assertSame([0, 0], [$step->retryCount(), $step->pollAttempts()]);
        $held = $step->metadata()['held'] ?? null;
        self::assertIsArray($held);
        self::assertSame(1, $held['count'] ?? null);
        self::assertSame(WorkflowRunStatus::Waiting, $this->workflowRun()->status());
    }

    #[Test]
    public function aLimiterOwnedByAnotherProductIsCheckedNotConsumed(): void
    {
        $owned = new RateLimiterFactory(['id' => 'signalbox.loopline.minute', 'policy' => 'fixed_window', 'limit' => 2, 'interval' => '60 seconds'], new InMemoryStorage());
        $own = new RateLimiterFactory(['id' => 'loopline_pushes', 'policy' => 'fixed_window', 'limit' => 5, 'interval' => '60 seconds'], new InMemoryStorage());
        $definition = new WorkflowDefinition('stock', 'Stock', 'ERP', 'Loopline', [
            new WorkflowStepDefinition('push', 'Push stock', WorkflowStepType::Write, new LoopCallbackStep(static fn (): WorkflowStepResult => new WorkflowStepResult()), rateLimiters: ['signalbox.loopline.*', 'loopline_pushes']),
        ]);

        $runtime = $this->runtime($definition, new StepRateLimiter(
            self::limiters(['signalbox.loopline.minute' => $owned, 'loopline_pushes' => $own]),
            ['signalbox.loopline.minute' => 'signalbox', 'loopline_pushes' => null],
        ));
        $this->startRun($definition);
        $runtime->runStep('run-1', 'push');

        self::assertSame(WorkflowRunStatus::Completed, $this->workflowRun()->status());
        self::assertSame(2, $owned->create()->consume(0)->getRemainingTokens(), 'Signalbox counts its own calls');
        self::assertSame(4, $own->create()->consume(0)->getRemainingTokens(), 'the application\'s limiter counts the run');
    }

    #[Test]
    public function aStepToldToRetryLaterWaitsThenRunsAgain(): void
    {
        $attempts = 0;
        $definition = new WorkflowDefinition('stock', 'Stock', 'ERP', 'Loopline', [
            new WorkflowStepDefinition('push', 'Push stock', WorkflowStepType::Write, new LoopCallbackStep(static function () use (&$attempts): WorkflowStepResult {
                if (1 === ++$attempts) {
                    // A step that wraps Signalbox's error still waits.
                    throw new \RuntimeException('Push failed.', 0, new HeldPartnerCall(new \DateTimeImmutable('+90 seconds'), 'loopline quota (60/minute)'));
                }

                return new WorkflowStepResult();
            })),
        ]);

        $runtime = $this->runtime($definition);
        $this->startRun($definition);
        $next = $runtime->runStep('run-1', 'push');

        self::assertEqualsWithDelta(90_000, $next[0]['delay_ms'] ?? 0, 2000);
        $step = $this->stepRun('push');
        self::assertSame(WorkflowStepRunStatus::Waiting, $step->status());
        self::assertSame('loopline quota (60/minute)', $step->pollMessage());
        self::assertSame(0, $step->retryCount(), 'waiting for a quota is not a retry');

        $runtime->runStep('run-1', 'push');
        self::assertSame(WorkflowRunStatus::Completed, $this->workflowRun()->status());
    }

    #[Test]
    public function aStepThatMeetsALockedWorkflowWaitsInsteadOfFailing(): void
    {
        $attempts = 0;
        $definition = new WorkflowDefinition('stock', 'Stock', 'ERP', 'Loopline', [
            new WorkflowStepDefinition('start', 'Start the export', WorkflowStepType::Write, new LoopCallbackStep(static function () use (&$attempts): WorkflowStepResult {
                if (1 === ++$attempts) {
                    // What FluxxEngine::run() throws when the step starts a run whose workflow another run holds.
                    throw new RetryableWorkflowExecutionLockConflict('export', 'export:crm', 'run-0', new \DateTimeImmutable('+30 seconds'));
                }

                return new WorkflowStepResult();
            })),
        ]);

        $runtime = $this->runtime($definition);
        $this->startRun($definition);
        $next = $runtime->runStep('run-1', 'start');

        self::assertEqualsWithDelta(30_000, $next[0]['delay_ms'] ?? 0, 2000);
        $step = $this->stepRun('start');
        self::assertSame(WorkflowStepRunStatus::Waiting, $step->status());
        self::assertSame('run run-0 is running on export:crm', $step->pollMessage());
        self::assertSame(0, $step->retryCount(), 'waiting for another run is not a retry');

        $runtime->runStep('run-1', 'start');
        self::assertSame(WorkflowRunStatus::Completed, $this->workflowRun()->status());
    }

    #[Test]
    public function aStepStopsWaitingForALockAfterTheMaximumWait(): void
    {
        $definition = new WorkflowDefinition('stock', 'Stock', 'ERP', 'Loopline', [
            new WorkflowStepDefinition('start', 'Start the export', WorkflowStepType::Write, new LoopCallbackStep(static function (): WorkflowStepResult {
                throw new RetryableWorkflowExecutionLockConflict('export', 'export:crm', 'run-0', new \DateTimeImmutable('+30 seconds'));
            })),
        ]);

        $runtime = $this->runtime($definition, lockConflictMaxWaitSeconds: 600);
        $this->startRun($definition);
        $runtime->runStep('run-1', 'start');
        self::assertSame(WorkflowStepRunStatus::Waiting, $this->stepRun('start')->status());

        // It has been waiting for longer than the maximum: the conflict is an error again, as before Fluxx 2.2.
        $this->entityManager->getConnection()->executeStatement(
            'UPDATE fluxx_workflow_step_run SET metadata = ? WHERE step_name = ?',
            [json_encode(['held' => ['lock_since' => new \DateTimeImmutable('-11 minutes')->format(\DATE_ATOM), 'count' => 20]], \JSON_THROW_ON_ERROR), 'start'],
        );
        $this->entityManager->clear();
        try {
            $runtime->runStep('run-1', 'start');
            self::fail('The conflict is an error once the maximum wait is over.');
        } catch (WorkflowStepFailedException) {
        }

        $step = $this->stepRun('start');
        $held = $step->metadata()['held'] ?? null;
        self::assertIsArray($held);
        self::assertSame(20, $held['count'] ?? null, 'it is not held once more');
        self::assertStringContainsString('is already locked by run "run-0"', (string) $step->errorMessage());
        // This step has no retry policy: the conflict, an error again, fails it.
        self::assertSame(WorkflowStepRunStatus::Failed, $step->status());
        self::assertSame(0, $step->retryCount());
    }

    /**
     * @param array<string, RateLimiterFactory> $limiters
     */
    private static function limiters(array $limiters): ContainerInterface
    {
        return new ServiceLocator(array_map(static fn (RateLimiterFactory $factory): \Closure => static fn (): RateLimiterFactory => $factory, $limiters));
    }

    /**
     * Pages of two contacts each; the driver reads page N from the cursor, the writer records them in order.
     */
    private function contactsWorkflow(
        int $pages,
        int $maxInFlight,
        int $maxIterations = 50,
        ?int $failOnPage = null,
        bool $prune = false,
        ?\Closure $onRead = null,
        ?string $output = null,
    ): WorkflowDefinition {
        $read = new LoopCallbackStep(static function (WorkflowStepInput $input) use ($pages, $onRead): WorkflowStepResult {
            $page = $input->loopCursor()['page'] ?? 1;
            $onRead?->__invoke($page);

            return new WorkflowStepResult(
                records: [['name' => \sprintf('p%d-a', $page)], ['name' => \sprintf('p%d-b', $page)]],
                loop: $page < $pages ? LoopControl::next(['page' => $page + 1], total: $pages) : LoopControl::done(),
            );
        });
        $map = new LoopCallbackStep(static fn (WorkflowStepInput $input): WorkflowStepResult => new WorkflowStepResult(
            records: array_map(static fn (array $record): array => ['name' => strtoupper($record['name'])], $input->mergedRecords()),
        ));
        $this->failOnPage = $failOnPage;
        $write = new LoopCallbackStep(function (WorkflowStepInput $input): WorkflowStepResult {
            if ($input->iteration() === $this->failOnPage) {
                throw new BusinessWorkflowException('Hubspot refused the batch.', 'refused');
            }

            foreach ($input->mergedRecords() as $record) {
                $this->written[] = $record['name'];
            }

            return new WorkflowStepResult(
                processedCount: \count($input->mergedRecords()),
                report: StepReport::objects('Contacts')->created(\count($input->mergedRecords()))->anomaly('Unresolved owners', ['K_USER 2' => 1, \sprintf('Batch %d', $input->iteration()) => 1]),
            );
        });

        return new WorkflowDefinition('contacts', 'Contacts', 'API', 'Hubspot', [
            new WorkflowStepDefinition('open', 'Open', WorkflowStepType::Read, new LoopCallbackStep(static fn (): WorkflowStepResult => new WorkflowStepResult(records: [['pages' => $pages]]))),
            WorkflowStepDefinition::loop('batches', 'Contact batches', maxIterations: $maxIterations, dependsOn: ['open'], maxInFlight: $maxInFlight, pruneCompletedIterations: $prune, output: $output, steps: [
                new WorkflowStepDefinition('read_batch', 'Read a batch', WorkflowStepType::Read, $read),
                new WorkflowStepDefinition('map', 'Map', WorkflowStepType::Transform, $map, ['read_batch']),
                new WorkflowStepDefinition('write', 'Write', WorkflowStepType::Write, $write, ['map'], concurrency: 1),
            ]),
            new WorkflowStepDefinition('summary', 'Summary', WorkflowStepType::Transform, new LoopCallbackStep(function (WorkflowStepInput $input) use ($output): WorkflowStepResult {
                if (null !== $output) {
                    $this->summarized[] = array_map(static fn (array $record): string => \is_string($record['name'] ?? null) ? $record['name'] : '', $input->recordsFromAncestor('batches'));
                }

                return new WorkflowStepResult();
            }), ['batches'], reads: null === $output ? [] : ['batches']),
        ]);
    }

    /**
     * Runs the workflow to its end, taking queued messages in the given order, as workers would.
     *
     * @param list<array{code: string, iteration?: int|null}>|null $queue messages of a run already started; null starts run-1
     *
     * @return int the number of step failures
     */
    private function drive(WorkflowDefinition $definition, string $order, string $runId = 'run-1', ?array $queue = null, ?\Closure $lose = null): int
    {
        $runtime = $this->runtime($definition);

        if (null === $queue) {
            $this->startRun($definition);
            $queue = array_map(static fn (WorkflowStepDefinition $step): array => ['code' => $step->code()], $definition->rootSteps());
        }

        mt_srand(7);
        $failures = 0;

        $delayed = [];

        for ($guard = 0; ([] !== $queue || [] !== $delayed) && $guard < 500; ++$guard) {
            // Time passes only when nothing is due right now: delayed messages wait for the others.
            if ([] === $queue) {
                $queue = $delayed;
                $delayed = [];
            }

            $index = match ($order) {
                'fifo' => 0,
                'lifo' => \count($queue) - 1,
                default => mt_rand(0, \count($queue) - 1),
            };
            [$message] = array_splice($queue, $index, 1);

            try {
                $next = $runtime->runStep($runId, $message['code'], $message['iteration'] ?? null);
            } catch (WorkflowStepFailedException $exception) {
                ++$failures;
                $next = $exception->nextSteps();
            }

            // A worker handles one message at a time, with a fresh unit of work.
            $this->entityManager->clear();

            foreach ($next as $step) {
                // A worker that dies between its commit and its dispatch loses this message.
                if (null !== $lose && $lose($step)) {
                    $lose = null;

                    continue;
                }

                if (($step['delay_ms'] ?? 0) > 0) {
                    $delayed[] = $step;
                } else {
                    $queue[] = $step;
                }
            }
        }

        self::assertSame([], [...$queue, ...$delayed], 'The run did not settle.');

        return $failures;
    }

    private function registry(): ManagerRegistry
    {
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($this->entityManager);
        $registry->method('getManager')->willReturn($this->entityManager);

        return $registry;
    }

    private function runtime(WorkflowDefinition $definition, ?StepRateLimiter $rateLimiter = null, int $lockConflictMaxWaitSeconds = 1800): FluxxRuntime
    {
        $registry = $this->registry();
        $workflowRunRepository = new WorkflowRunRepository($registry);
        $workflowStepRunRepository = new WorkflowStepRunRepository($registry);
        $payloadRepository = new WorkflowPayloadRepository($registry);
        $payloadStore = new WorkflowPayloadStore($this->entityManager);
        $settings = $this->createStub(FluxxSettingLookupInterface::class);
        $settings->method('findValue')->willReturn(null);
        $workflow = $this->createStub(WorkflowInterface::class);
        $workflow->method('definition')->willReturn($definition);

        return new FluxxRuntime(
            registry: new SynchronizationRegistry([$workflow]),
            entityManager: $this->entityManager,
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
            idempotenceResolver: new WorkflowIdempotenceResolver($workflowStepRunRepository, $payloadRepository, $payloadStore),
            rateLimiter: $rateLimiter,
            lockConflictMaxWaitSeconds: $lockConflictMaxWaitSeconds,
        );
    }

    private function startRun(WorkflowDefinition $definition): void
    {
        $run = new WorkflowRun('run-1', $definition->code(), $definition->sourceSystem(), $definition->targetSystem(), 'manual');
        $this->entityManager->persist($run);
        $this->entityManager->flush();
        $this->entityManager->clear();
        $this->written = [];
    }

    /**
     * Relaunches run-1 and returns the new run id with the messages the relaunch dispatched.
     *
     * @return array{string, list<array{code: string, iteration: int|null}>}
     */
    private function relaunch(WorkflowDefinition $definition, WorkflowRelaunchMode $mode, ?string $step = null, ?int $fromIteration = null): array
    {
        $dispatched = [];
        $messageBus = $this->createStub(MessageBusInterface::class);
        $messageBus->method('dispatch')->willReturnCallback(static function (object $message) use (&$dispatched): Envelope {
            $envelope = $message instanceof Envelope ? $message : new Envelope($message);
            $inner = $envelope->getMessage();

            if ($inner instanceof RunWorkflowStepMessage) {
                $dispatched[] = ['code' => $inner->stepCode(), 'iteration' => $inner->iteration()];
            }

            return $envelope;
        });
        $registry = $this->registry();
        $workflow = $this->createStub(WorkflowInterface::class);
        $workflow->method('definition')->willReturn($definition);

        $runId = (new WorkflowRelaunchService(
            registry: new SynchronizationRegistry([$workflow]),
            entityManager: $this->entityManager,
            messageBus: $messageBus,
            workflowRunRepository: new WorkflowRunRepository($registry),
            workflowStepRunRepository: new WorkflowStepRunRepository($registry),
            workflowPayloadRepository: new WorkflowPayloadRepository($registry),
            workflowPayloadStore: new WorkflowPayloadStore($this->entityManager),
            workflowExecutionLockManager: $this->createStub(WorkflowExecutionLockManagerInterface::class),
            workflowRelaunchPlanner: new WorkflowRelaunchPlanner(),
        ))->relaunch('run-1', $mode, $step, fromIteration: $fromIteration);
        $this->entityManager->clear();
        $this->written = [];

        return [$runId, $dispatched];
    }

    private function workflowRun(string $runId = 'run-1'): WorkflowRun
    {
        $this->entityManager->clear();

        return $this->entityManager->getRepository(WorkflowRun::class)->findOneBy(['runId' => $runId]) ?? throw new \RuntimeException('No run.');
    }

    private function loopRun(string $runId = 'run-1'): WorkflowLoopRun
    {
        return $this->entityManager->getRepository(WorkflowLoopRun::class)->findOneBy(['loopCode' => 'batches', 'workflowRun' => $this->workflowRun($runId)])
            ?? throw new \RuntimeException('No loop run.');
    }

    /**
     * @return list<WorkflowStepRun>
     */
    private function stepRuns(string $runId = 'run-1'): array
    {
        return $this->entityManager->getRepository(WorkflowStepRun::class)->findBy(['workflowRun' => $this->workflowRun($runId)], ['id' => 'ASC']);
    }

    private function findStepRun(string $stepName, ?int $iteration = null, string $runId = 'run-1'): ?WorkflowStepRun
    {
        return $this->entityManager->getRepository(WorkflowStepRun::class)->findOneBy([
            'stepName' => $stepName,
            'iteration' => $iteration,
            'workflowRun' => $this->workflowRun($runId),
        ]);
    }

    private function stepRun(string $stepName, ?int $iteration = null, string $runId = 'run-1'): WorkflowStepRun
    {
        return $this->findStepRun($stepName, $iteration, $runId) ?? throw new \RuntimeException(\sprintf('No step run for "%s".', $stepName));
    }
}

/**
 * Step whose work is a closure receiving the step input.
 */
final readonly class LoopCallbackStep implements ExecutableWorkflowStepInterface
{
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

    public function execute(WorkflowContext $context, WorkflowStepInput $input): WorkflowStepResult
    {
        return ($this->work)($input);
    }
}

/**
 * What Signalbox throws for a call it held: switchyard-contracts' RetryLaterFailure.
 */
final class HeldPartnerCall extends \RuntimeException implements RetryLaterFailure
{
    public function __construct(private readonly \DateTimeImmutable $retryAt, private readonly string $reason)
    {
        parent::__construct($reason);
    }

    public function isBusinessFailure(): bool
    {
        return false;
    }

    public function retryAt(): \DateTimeImmutable
    {
        return $this->retryAt;
    }

    public function reason(): string
    {
        return $this->reason;
    }
}
