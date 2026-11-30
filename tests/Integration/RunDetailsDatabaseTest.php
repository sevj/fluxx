<?php

declare(strict_types=1);

namespace Fluxx\Tests\Integration;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\Mapping\UnderscoreNamingStrategy;
use Doctrine\ORM\ORMSetup;
use Doctrine\ORM\Tools\SchemaTool;
use Doctrine\Persistence\ManagerRegistry;
use Fluxx\Entity\Enum\WorkflowStepType;
use Fluxx\Entity\WorkflowRun;
use Fluxx\Entity\WorkflowRunReport;
use Fluxx\Entity\WorkflowStepRun;
use Fluxx\Repository\WorkflowRunReportRepository;
use Fluxx\Repository\WorkflowRunRepository;
use Fluxx\Repository\WorkflowStepRunRepository;
use Fluxx\StepType\StepTypeRegistry;
use Fluxx\Tests\Fixture\FixtureWorkflow;
use Fluxx\Tests\Fixture\RunReportContent;
use Fluxx\Tests\Fixture\StubExecutableStep;
use Fluxx\Ui\RunDetails;
use Fluxx\Ui\RunDetailView;
use Fluxx\Ui\RunRelaunchView;
use Fluxx\Ui\RunTimeline;
use Fluxx\Workflow\SynchronizationRegistry;
use Fluxx\Workflow\WorkflowDefinition;
use Fluxx\Workflow\WorkflowStepDefinition;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Runs against SQLite by default. Set FLUXX_TEST_DATABASE_URL to use another database:
 * its Fluxx tables are dropped and created again, so point it at a throwaway one.
 */
final class RunDetailsDatabaseTest extends TestCase
{
    private Connection $connection;
    private EntityManager $entityManager;
    private SchemaTool $schemaTool;

    /** @var list<\Doctrine\ORM\Mapping\ClassMetadata<object>> */
    private array $metadata;

    protected function setUp(): void
    {
        $url = getenv('FLUXX_TEST_DATABASE_URL') ?: null;

        if (null === $url && !\extension_loaded('pdo_sqlite')) {
            self::markTestSkipped('Requires pdo_sqlite or FLUXX_TEST_DATABASE_URL.');
        }

        $this->connection = DriverManager::getConnection(
            null !== $url
                ? (new DsnParser(['postgresql' => 'pdo_pgsql', 'mysql' => 'pdo_mysql']))->parse($url)
                : ['driver' => 'pdo_sqlite', 'memory' => true],
        );

        $configuration = ORMSetup::createAttributeMetadataConfig([__DIR__.'/../../src/Entity'], true);
        $configuration->setNamingStrategy(new UnderscoreNamingStrategy(\CASE_LOWER, true));
        $configuration->enableNativeLazyObjects(true);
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

    #[Test]
    public function itLinksARunToTheRunsThatRelaunchedItAndNothingElse(): void
    {
        $original = $this->workflowRun('run-1');
        $this->entityManager->persist($original);
        $this->entityManager->persist($this->workflowRun('first-relaunch', 'contacts', ['relaunch' => ['original_run_id' => 'run-1']]));
        $this->entityManager->persist($this->workflowRun('second-relaunch', 'contacts', ['relaunch' => ['original_run_id' => 'run-1']]));
        $this->entityManager->persist($this->workflowRun('longer-id', 'contacts', ['relaunch' => ['original_run_id' => 'run-10']]));
        $this->entityManager->persist($this->workflowRun('in-a-parameter', 'contacts', ['original_run_id' => 'run-1']));
        $this->entityManager->persist($this->workflowRun('other-workflow', 'companies', ['relaunch' => ['original_run_id' => 'run-1']]));
        $this->entityManager->flush();

        self::assertSame(
            ['first-relaunch', 'second-relaunch'],
            array_map(static fn (RunRelaunchView $relaunch): string => $relaunch->runId(), $this->details('run-1')->relaunches()),
        );
        self::assertSame([], $this->details('first-relaunch')->relaunches());
    }

    #[Test]
    public function itExposesTheLaunchParametersAndWhetherTheRunIsActive(): void
    {
        $run = $this->workflowRun('run-1', 'contacts', ['siret' => '123', 'error' => ['message' => 'boom']]);
        $run->markRunning();
        $this->entityManager->persist($run);
        $this->entityManager->flush();

        $details = $this->details('run-1');

        self::assertTrue($details->isActive());
        self::assertSame(['siret' => '123'], json_decode((string) $details->parametersJson(), true));
    }

    #[Test]
    public function itAsksWhatTheRunAndEachOfItsStepsStarted(): void
    {
        $run = $this->workflowRun('run-1', 'contacts');
        $this->entityManager->persist($run);
        $this->entityManager->persist(new WorkflowStepRun($run, 'read', 'read', 1));
        $this->entityManager->persist(new WorkflowStepRun($run, 'write', 'push', 2, iteration: 1));
        $this->entityManager->persist(new WorkflowStepRun($run, 'write', 'push', 2, iteration: 2));
        $this->entityManager->flush();

        self::assertSame(
            ['fluxx:run:run-1', 'fluxx:step:run-1/read', 'fluxx:step:run-1/push'],
            $this->details('run-1')->startedFrom(),
            'A step that ran in several batches is asked once: StepCause names it without its iteration.',
        );
    }

    #[Test]
    public function itLoadsTheStoredReportOfTheRun(): void
    {
        $run = $this->workflowRun('run-1');
        $this->entityManager->persist($run);
        $this->entityManager->persist(new WorkflowRunReport($run, 1, RunReportContent::sample()));
        $this->entityManager->persist($this->workflowRun('run-2'));
        $this->entityManager->flush();

        $details = $this->details('run-1', 'report');

        self::assertTrue($details->hasReport());
        self::assertSame('report', $details->activeTab());
        self::assertSame('Efficy sync', $details->report()?->workflowName);
        self::assertNull($this->details('run-1')->report(), 'the report is only read on its tab');
        self::assertSame('execution', $this->details('run-1')->activeTab());
        self::assertSame('execution', $this->details('run-2', 'report')->activeTab());
        self::assertFalse($this->details('run-2')->hasReport());
        self::assertNull($this->details('run-2')->report());
    }

    #[Test]
    public function anUnreadableReportIsFlaggedWithoutBreakingThePage(): void
    {
        $run = $this->workflowRun('run-1');
        $this->entityManager->persist($run);
        $this->entityManager->persist(new WorkflowRunReport($run, 1, ['format_version' => 1, 'summary' => ['status' => 'completed', 'objects' => 'oops'], 'steps' => 'oops', 'anomalies' => [['lines' => 'oops']]]));
        $this->entityManager->flush();
        $this->connection->executeStatement('UPDATE fluxx_workflow_run_report SET format_version = 2');
        $this->entityManager->clear();

        $details = $this->details('run-1', 'report');

        self::assertTrue($details->hasReport());
        self::assertSame('report', $details->activeTab());
        self::assertNull($details->report());
    }

    #[Test]
    public function aRunWithWarningsOpensOnItsReport(): void
    {
        $warned = $this->workflowRun('run-1');
        $warned->markRunning();
        $warned->incrementWarningCount();
        $warned->markCompletedWithWarnings();
        $completed = $this->workflowRun('run-2');
        $completed->markRunning();
        $completed->markCompleted();
        $unreported = $this->workflowRun('run-3');
        $unreported->markRunning();
        $unreported->markCompletedWithWarnings();
        foreach ([$warned, $completed, $unreported] as $run) {
            $this->entityManager->persist($run);
        }
        $this->entityManager->persist(new WorkflowRunReport($warned, 1, RunReportContent::sample()));
        $this->entityManager->persist(new WorkflowRunReport($completed, 1, RunReportContent::sample()));
        $this->entityManager->flush();

        self::assertSame('report', $this->details('run-1')->activeTab());
        self::assertNotNull($this->details('run-1')->report());
        self::assertSame('execution', $this->details('run-1', 'execution')->activeTab());
        self::assertSame('execution', $this->details('run-2')->activeTab());
        self::assertSame('execution', $this->details('run-3')->activeTab());
    }

    #[Test]
    public function completedAndPrunedRunsCanHaveTheirReportRebuilt(): void
    {
        $completed = $this->workflowRun('run-1');
        $completed->markRunning();
        $completed->markCompleted();
        $failed = $this->workflowRun('run-2');
        $failed->markRunning();
        $failed->markFailed('boom');
        $pruned = $this->workflowRun('run-3');
        $pruned->markRunning();
        $read = new WorkflowStepRun($pruned, 'read', 'read', 1);
        $read->markRunning();
        $read->markCompleted(1, 1);
        $pruned->markCompleted();
        $prunedFailed = $this->workflowRun('run-4');
        $prunedFailed->markRunning();
        $broken = new WorkflowStepRun($prunedFailed, 'read', 'read', 1);
        $broken->markRunning();
        $broken->markFailed('boom');
        $prunedFailed->markFailed('boom');
        foreach ([$completed, $failed, $pruned, $prunedFailed] as $run) {
            $this->entityManager->persist($run);
        }
        $this->entityManager->flush();
        $this->connection->executeStatement("UPDATE fluxx_workflow_run SET status = 'payloads_pruned' WHERE run_id IN ('run-3', 'run-4')");
        $this->entityManager->clear();

        self::assertTrue($this->details('run-1')->isReportRebuildable());
        self::assertFalse($this->details('run-2')->isReportRebuildable());
        self::assertTrue($this->details('run-3')->isReportRebuildable());
        self::assertFalse($this->details('run-4')->isReportRebuildable());
    }

    private function details(string $runId, ?string $tab = null): RunDetailView
    {
        $definition = new WorkflowDefinition(
            code: 'contacts',
            name: 'Contacts',
            sourceSystem: 'CSV',
            targetSystem: 'Hubspot',
            steps: [
                new WorkflowStepDefinition('read', 'Read', WorkflowStepType::Read, new StubExecutableStep('read', 'Read')),
                new WorkflowStepDefinition('write', 'Write', WorkflowStepType::Write, new StubExecutableStep('write', 'Write'), ['read']),
            ],
        );
        $synchronizationRegistry = new SynchronizationRegistry([new FixtureWorkflow($definition)]);
        $stepTypes = new StepTypeRegistry([]);

        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($this->entityManager);
        $runRepository = new WorkflowRunRepository($registry);

        return (new RunDetails(
            registry: $synchronizationRegistry,
            stepTypeRegistry: $stepTypes,
            workflowRunRepository: $runRepository,
            workflowStepRunRepository: new WorkflowStepRunRepository($registry),
            runTimeline: new RunTimeline($synchronizationRegistry, $stepTypes),
            workflowRunReportRepository: new WorkflowRunReportRepository($registry),
        ))->forWorkflowCodeAndRunId('contacts', $runId, $tab);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function workflowRun(string $runId, string $workflowName = 'contacts', array $metadata = []): WorkflowRun
    {
        return new WorkflowRun(runId: $runId, workflowName: $workflowName, sourceSystem: 'CSV', targetSystem: 'Hubspot', trigger: 'manual', metadata: $metadata);
    }
}
