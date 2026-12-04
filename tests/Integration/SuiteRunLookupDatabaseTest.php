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
use Fluxx\Entity\Enum\WorkflowRunStatus;
use Fluxx\Entity\WorkflowRun;
use Fluxx\Repository\WorkflowRunRepository;
use Fluxx\Switchyard\FluxxCausedRuns;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Switchyard\Contracts\Reference\ObjectReference;

/**
 * The bounded queries of the suite pages (SuiteRunLookupInterface).
 *
 * Runs against SQLite by default. Set FLUXX_TEST_DATABASE_URL to use another database:
 * its Fluxx tables are dropped and created again, so point it at a throwaway one.
 */
final class SuiteRunLookupDatabaseTest extends TestCase
{
    private Connection $connection;
    private EntityManager $entityManager;
    private SchemaTool $schemaTool;
    private WorkflowRunRepository $repository;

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
        $configuration->setNamingStrategy(new UnderscoreNamingStrategy(\CASE_LOWER));
        $configuration->enableNativeLazyObjects(true);
        $this->entityManager = new EntityManager($this->connection, $configuration);

        $this->metadata = $this->entityManager->getMetadataFactory()->getAllMetadata();
        $this->schemaTool = new SchemaTool($this->entityManager);
        $this->schemaTool->dropSchema($this->metadata);
        $this->schemaTool->createSchema($this->metadata);

        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($this->entityManager);
        $this->repository = new WorkflowRunRepository($registry);
    }

    protected function tearDown(): void
    {
        if (isset($this->schemaTool)) {
            $this->schemaTool->dropSchema($this->metadata);
            $this->connection->close();
        }
    }

    #[Test]
    public function itCountsTheRunsCreatedSinceAnInstantAndTheFailedOnes(): void
    {
        $this->storeRun('a1', WorkflowRunStatus::Completed, '-1 hour', '-50 minutes');
        $this->storeRun('a2', WorkflowRunStatus::Failed, '-2 hours', '-1 hour');
        $this->storeRun('a3', WorkflowRunStatus::PartiallyFailed, '-3 hours', '-2 hours');
        $this->storeRun('a4', WorkflowRunStatus::Running, '-10 minutes');
        $this->storeRun('old', WorkflowRunStatus::Failed, '-3 days', '-3 days');

        self::assertSame(['runs' => 4, 'failed' => 2], $this->repository->countCreatedSince(new \DateTimeImmutable('-1 day')));
        self::assertSame(['runs' => 0, 'failed' => 0], $this->repository->countCreatedSince(new \DateTimeImmutable('+1 hour')));
    }

    #[Test]
    public function itCountsTheActiveRuns(): void
    {
        $this->storeRun('pending', WorkflowRunStatus::Pending, '-1 minute');
        $this->storeRun('running', WorkflowRunStatus::Running, '-2 minutes');
        $this->storeRun('retrying', WorkflowRunStatus::Retrying, '-3 minutes');
        $this->storeRun('done', WorkflowRunStatus::Completed, '-1 hour', '-50 minutes');

        self::assertSame(3, $this->repository->countActive());
    }

    #[Test]
    public function itFindsTheLatestFailuresAndOutcomesFinishedSinceAnInstant(): void
    {
        $this->storeRun('failed', WorkflowRunStatus::Failed, '-2 hours', '-30 minutes');
        $this->storeRun('partial', WorkflowRunStatus::PartiallyFailed, '-2 hours', '-20 minutes');
        $this->storeRun('warnings', WorkflowRunStatus::CompletedWithWarnings, '-2 hours', '-10 minutes');
        $this->storeRun('cancelled', WorkflowRunStatus::Cancelled, '-2 hours', '-5 minutes');
        $this->storeRun('completed', WorkflowRunStatus::Completed, '-2 hours', '-1 minute');
        $this->storeRun('old-failure', WorkflowRunStatus::Failed, '-10 days', '-10 days');

        $since = new \DateTimeImmutable('-7 days');

        self::assertSame(['partial', 'failed'], self::runIds($this->repository->findLatestFailures($since, 5)));
        self::assertSame(['partial'], self::runIds($this->repository->findLatestFailures($since, 1)));
        self::assertSame(['cancelled', 'warnings', 'partial', 'failed'], self::runIds($this->repository->findLatestOutcomes($since, 10)));
        self::assertSame(['cancelled', 'warnings'], self::runIds($this->repository->findLatestOutcomes($since, 2)));
    }

    #[Test]
    public function itFindsTheActivityPageByPageWithTheRunsGoingOnOnTheFirstPageOnly(): void
    {
        $this->storeRun('completed', WorkflowRunStatus::Completed, '-2 hours', '-1 minute');
        $this->storeRun('running', WorkflowRunStatus::Running, '-20 minutes');
        $this->storeRun('failed', WorkflowRunStatus::Failed, '-2 hours', '-30 minutes');
        $this->storeRun('pending', WorkflowRunStatus::Pending, '-5 minutes');
        $this->storeRun('retrying', WorkflowRunStatus::Retrying, '-3 hours');
        $this->storeRun('pruned', WorkflowRunStatus::PayloadsPruned, '-3 days', '-3 days');
        $this->storeRun('old', WorkflowRunStatus::Completed, '-10 days', '-10 days');

        $since = new \DateTimeImmutable('-7 days');

        self::assertSame(['pending', 'running', 'retrying', 'completed', 'failed', 'pruned'], self::runIds($this->repository->findActivity($since, null, 10)), 'the runs going on first, latest created first, then the runs that ended, latest ended first');
        self::assertSame(['pending', 'completed'], self::runIds($this->repository->findActivity($since, null, 1)));
        self::assertSame(['failed', 'pruned'], self::runIds($this->repository->findActivity($since, new \DateTimeImmutable('-10 minutes'), 10)), 'an older page has only runs that ended before it');
        self::assertSame(['retrying', 'failed'], self::runIds($this->repository->findActivity($since, null, 10, true)), 'what needs attention only');
    }

    #[Test]
    public function itFindsTheRunsCreatedSinceAnInstantLatestFirst(): void
    {
        $this->storeRun('new', WorkflowRunStatus::Running, '-5 minutes');
        $this->storeRun('older', WorkflowRunStatus::Completed, '-2 hours', '-1 hour');
        $this->storeRun('old', WorkflowRunStatus::Completed, '-3 days', '-3 days');

        self::assertSame(['new', 'older'], self::runIds($this->repository->findCreatedSince(new \DateTimeImmutable('-1 day'), 10)));
        self::assertSame(['new'], self::runIds($this->repository->findCreatedSince(new \DateTimeImmutable('-1 day'), 1)));
    }

    #[Test]
    public function itFindsTheLatestRelaunches(): void
    {
        $this->storeRun('original', WorkflowRunStatus::Failed, '-3 hours', '-2 hours');
        $this->storeRun('relaunch-1', WorkflowRunStatus::Completed, '-90 minutes', '-80 minutes', ['relaunch' => ['original_run_id' => 'original', 'trigger' => 'ui']]);
        $this->storeRun('relaunch-2', WorkflowRunStatus::Running, '-10 minutes', null, ['relaunch' => ['original_run_id' => 'relaunch-1', 'trigger' => 'cli']]);
        $this->storeRun('old-relaunch', WorkflowRunStatus::Completed, '-10 days', '-10 days', ['relaunch' => ['original_run_id' => 'original']]);
        $this->storeRun('lookalike', WorkflowRunStatus::Completed, '-5 minutes', '-4 minutes', ['note' => ['relaunch' => 'manual', 'original_run_id' => 'not a relaunch']]);

        $since = new \DateTimeImmutable('-7 days');

        self::assertSame(['relaunch-2', 'relaunch-1'], self::runIds($this->repository->findLatestRelaunches($since, 5)));
        self::assertSame(['relaunch-2'], self::runIds($this->repository->findLatestRelaunches($since, 1)));
    }

    #[Test]
    public function itFindsRunsByIdPrefixOrReferenceWithExactMatchesFirst(): void
    {
        $this->storeRun('3f2a9c1b00000000', WorkflowRunStatus::Completed, '-3 hours', '-2 hours');
        $this->storeRun('3f2a000000000000', WorkflowRunStatus::Failed, '-1 hour', '-50 minutes');
        $this->storeRun('aaaa000000000000', WorkflowRunStatus::Completed, '-30 minutes', '-20 minutes', batchId: '3f2a');
        $this->storeRun('bbbb000000000000', WorkflowRunStatus::Completed, '-10 minutes', '-5 minutes', batchId: 'order_100%');
        $this->storeRun('cccc000000000000', WorkflowRunStatus::Completed, '-9 minutes', '-5 minutes', batchId: 'order_1000');

        self::assertSame(['aaaa000000000000', '3f2a000000000000', '3f2a9c1b00000000'], self::runIds($this->repository->findMatchingIdOrReference('3f2a', 5)));
        self::assertSame(['3f2a9c1b00000000'], self::runIds($this->repository->findMatchingIdOrReference('3F2A9C', 5)));
        self::assertSame(['aaaa000000000000'], self::runIds($this->repository->findMatchingIdOrReference('3f2a', 1)));
        // Wildcards in the text are literal.
        self::assertSame(['bbbb000000000000'], self::runIds($this->repository->findMatchingIdOrReference('order_100%', 5)));
        self::assertSame([], self::runIds($this->repository->findMatchingIdOrReference('order%1', 5)));
        self::assertSame([], $this->repository->findMatchingIdOrReference('  ', 5));
    }

    /**
     * @param list<WorkflowRun> $runs
     *
     * @return list<string>
     */
    private static function runIds(array $runs): array
    {
        return array_map(static fn (WorkflowRun $run): string => $run->runId(), $runs);
    }

    #[Test]
    public function itFindsTheRunsAnObjectCausedMostRecentFirstAndOnlyThatObjects(): void
    {
        $this->storeRun('c1', WorkflowRunStatus::Completed, '-3 hours', metadata: ['cause' => 'tollbooth:call:01ABC']);
        $this->storeRun('c2', WorkflowRunStatus::Running, '-1 hour', metadata: ['cause' => 'tollbooth:call:01ABC']);
        $this->storeRun('c3', WorkflowRunStatus::Completed, '-2 hours', metadata: ['cause' => 'tollbooth:call:01ABCD']);
        $this->storeRun('c4', WorkflowRunStatus::Completed, '-30 minutes', metadata: ['note' => 'tollbooth:call:01ABC']);
        $this->storeRun('c5', WorkflowRunStatus::Completed, '-10 minutes');

        self::assertSame(['c2', 'c1'], array_map(static fn (WorkflowRun $run): string => $run->runId(), $this->repository->findCausedBy('tollbooth:call:01ABC', 20)));
        self::assertSame(['c2'], array_map(static fn (WorkflowRun $run): string => $run->runId(), $this->repository->findCausedBy('tollbooth:call:01ABC', 1)));
        self::assertSame([], $this->repository->findCausedBy('tollbooth:call:01_BC', 20));

        $references = (new FluxxCausedRuns($this->repository))->causedBy(ObjectReference::fromString('tollbooth:call:01ABCD'));
        self::assertSame(['fluxx:run:c3'], array_map('strval', $references));

        $each = (new FluxxCausedRuns($this->repository))->causedByEach(array_map(ObjectReference::fromString(...), ['tollbooth:call:01ABC', 'tollbooth:call:01ABCD', 'tollbooth:call:02']), 1);
        self::assertSame(['tollbooth:call:01ABC' => ['fluxx:run:c2'], 'tollbooth:call:01ABCD' => ['fluxx:run:c3']], array_map(static fn (array $runs): array => array_map('strval', $runs), $each));
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function storeRun(
        string $runId,
        WorkflowRunStatus $status,
        string $createdAt,
        ?string $finishedAt = null,
        array $metadata = [],
        ?string $batchId = null,
    ): void {
        $this->entityManager->persist(new WorkflowRun($runId, 'catalog_sync', 'erp', 'shop', 'cron', $batchId, $metadata));
        $this->entityManager->flush();

        $this->connection->update('fluxx_workflow_run', [
            'status' => $status->value,
            'created_at' => (new \DateTimeImmutable($createdAt))->format('Y-m-d H:i:s'),
            'finished_at' => null !== $finishedAt ? (new \DateTimeImmutable($finishedAt))->format('Y-m-d H:i:s') : null,
        ], ['run_id' => $runId]);

        $this->entityManager->clear();
    }
}
