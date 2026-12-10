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
use Fluxx\Entity\WorkflowRun;
use Fluxx\Reporting\DailyWorkflowRecapBuilder;
use Fluxx\Reporting\WorkflowStepRunStatistics;
use Fluxx\Repository\WorkflowRunRepository;
use Fluxx\Switchyard\FluxxDigestSections;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Switchyard\Contracts\Digest\DigestPeriod;
use Switchyard\Contracts\Reference\Tone;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Translation\IdentityTranslator;

/**
 * Runs against SQLite by default. Set FLUXX_TEST_DATABASE_URL to use another database:
 * its Fluxx tables are dropped and created again, so point it at a throwaway one.
 */
final class DigestSectionsDatabaseTest extends TestCase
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
        $configuration->setNamingStrategy(new UnderscoreNamingStrategy(\CASE_LOWER));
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
    public function theRunsSectionSumsUpThePeriodAndListsWhatFailed(): void
    {
        $this->storeRun('ok-1', 'contacts', null);
        $this->storeRun('ok-2', 'contacts', null);
        $this->storeRun('ko-1', 'orders', 'Shopify answered 503');
        $this->entityManager->flush();

        $sections = $this->sections();
        $runs = $sections->digestSection(FluxxDigestSections::RUNS, $this->period(), 'en');

        self::assertNotNull($runs);
        self::assertSame(Tone::Bad, $runs->tone);
        self::assertSame(3, $runs->count);
        self::assertSame(['2', '1', '0'], array_map(static fn ($fact): string => $fact->value, \array_slice($runs->facts, 0, 3)));
        self::assertNotNull($runs->table);
        self::assertCount(1, $runs->table->rows);
        self::assertSame('orders · ko-1', $runs->table->rows[0]->cells[0]->text);
        self::assertSame('https://ops.test/fluxx_workflow_run_show?workflowCode=orders&runId=ko-1', $runs->table->rows[0]->cells[0]->url);
        self::assertSame('Shopify answered 503', $runs->table->rows[0]->cells[3]->text);

        $workflows = $sections->digestSection(FluxxDigestSections::WORKFLOWS, $this->period(), 'en');
        self::assertNotNull($workflows);
        self::assertNotNull($workflows->table);
        self::assertSame(['orders', 'contacts'], array_map(static fn ($row): string => $row->cells[0]->text, $workflows->table->rows));
        self::assertSame(Tone::Bad, $workflows->table->rows[0]->tone);
    }

    #[Test]
    public function aPeriodWithoutRunHasNothingToSay(): void
    {
        self::assertNull($this->sections()->digestSection(FluxxDigestSections::RUNS, $this->period(), 'en'));
        self::assertNull($this->sections()->digestSection('fluxx.unknown', $this->period(), 'en'));
    }

    private function storeRun(string $id, string $workflow, ?string $error): void
    {
        $run = new WorkflowRun(runId: $id, workflowName: $workflow, sourceSystem: 'CSV', targetSystem: 'Hubspot', trigger: 'manual');
        $run->markRunning();
        null === $error ? $run->markCompleted() : $run->markFailed($error);
        $this->entityManager->persist($run);
    }

    private function period(): DigestPeriod
    {
        return new DigestPeriod(new \DateTimeImmutable('-1 hour'), new \DateTimeImmutable('+1 hour'), 'Europe/Paris');
    }

    private function sections(): FluxxDigestSections
    {
        $urls = $this->createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturnCallback(static fn (string $route, array $parameters): string => 'https://ops.test/'.$route.([] === $parameters ? '' : '?'.http_build_query($parameters)));

        return new FluxxDigestSections(new DailyWorkflowRecapBuilder($this->runRepository(), new WorkflowStepRunStatistics($this->registry())), new IdentityTranslator(), $urls);
    }

    private function registry(): ManagerRegistry
    {
        $registry = $this->createStub(ManagerRegistry::class);
        $registry->method('getManagerForClass')->willReturn($this->entityManager);
        $registry->method('getManager')->willReturn($this->entityManager);

        return $registry;
    }

    private function runRepository(): WorkflowRunRepository
    {
        return new WorkflowRunRepository($this->registry());
    }
}
