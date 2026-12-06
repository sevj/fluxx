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
use Fluxx\Entity\WorkflowStepRun;
use Fluxx\Repository\WorkflowRunRepository;
use Fluxx\Repository\WorkflowStepRunRepository;
use Fluxx\Switchyard\Mcp\GetRunTool;
use Fluxx\Switchyard\Mcp\ListRunsTool;
use Fluxx\Switchyard\Mcp\ListWorkflowsTool;
use Fluxx\Tests\Fixture\FixtureWorkflow;
use Fluxx\Tests\Fixture\StubExecutableStep;
use Fluxx\Workflow\SynchronizationRegistry;
use Fluxx\Workflow\WorkflowDefinition;
use Fluxx\Workflow\WorkflowStepDefinition;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Switchyard\Kit\Mcp\AgentToolArguments;
use Switchyard\Kit\Mcp\AgentToolContext;
use Switchyard\Kit\Mcp\AgentToolFailure;
use Switchyard\Kit\Mcp\AgentToolInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * An agent goes from the failed runs to the failing step's error (switchyard-kit's MCP server).
 */
final class AgentToolsDatabaseTest extends TestCase
{
    private Connection $connection;
    private EntityManager $entityManager;
    private SchemaTool $schemaTool;
    private ListRunsTool $list;
    private GetRunTool $get;
    private WorkflowRunRepository $runs;
    private UrlGeneratorInterface $urls;

    /** @var list<\Doctrine\ORM\Mapping\ClassMetadata<object>> */
    private array $metadata;

    protected function setUp(): void
    {
        if (!interface_exists(AgentToolInterface::class)) {
            self::markTestSkipped('The agent tools need switchyard-kit 1.10.');
        }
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
        $urls = $this->createStub(UrlGeneratorInterface::class);
        $urls->method('generate')->willReturnCallback(static fn (string $name, array $parameters): string => \sprintf('/switchyard/fluxx/workflows/%s/runs/%s', \is_string($parameters['workflowCode'] ?? null) ? $parameters['workflowCode'] : '', \is_string($parameters['runId'] ?? null) ? $parameters['runId'] : ''));
        $this->runs = $runs = new WorkflowRunRepository($registry);
        $this->urls = $urls;
        $this->list = new ListRunsTool($runs, $urls);
        $this->get = new GetRunTool($runs, new WorkflowStepRunRepository($registry), $urls);
    }

    protected function tearDown(): void
    {
        if (isset($this->schemaTool)) {
            $this->schemaTool->dropSchema($this->metadata);
            $this->connection->close();
        }
    }

    #[Test]
    public function anAgentGoesFromTheFailedRunsToTheFailingStepsError(): void
    {
        $failed = new WorkflowRun('a1b2c3d4e5f60718', 'orders_to_erp', 'shop', 'erp', 'api', null, ['cause' => 'tollbooth:call:01JD', 'parameters' => ['secret' => 'never-shown']]);
        $this->entityManager->persist($failed);
        $read = new WorkflowStepRun($failed, 'fetch', 'read_orders', 1);
        $read->markCompleted(12, 12, durationMs: 40);
        $push = new WorkflowStepRun($failed, 'call', 'push_orders', 2);
        $push->markFailed('ERP refused order 42: unknown customer', 12, 11, 1, 900, errorPayload: ['category' => 'business', 'class' => 'App\\Erp\\RefusedOrder', 'message' => 'ERP refused order 42: unknown customer', 'code' => 'E42']);
        $failed->markFailed('Step push_orders failed', errorPayload: ['category' => 'business', 'class' => 'App\\Erp\\RefusedOrder', 'message' => 'ERP refused order 42: unknown customer']);
        $this->entityManager->persist($read);
        $this->entityManager->persist($push);
        $fine = new WorkflowRun('ffff000011112222', 'orders_to_erp', 'shop', 'erp', 'cron');
        $fine->markCompleted();
        $this->entityManager->persist($fine);
        $this->entityManager->flush();
        $this->entityManager->clear();
        $context = AgentToolContext::for(baseUrl: 'https://app.example.com');

        $listed = $this->list->call(AgentToolArguments::of(['errors_only' => true], $this->list->definition()->input), $context);
        self::assertStringContainsString('1 runs match', $listed->text);
        self::assertStringContainsString('[a1b2c3d4](https://app.example.com/switchyard/fluxx/workflows/orders_to_erp/runs/a1b2c3d4e5f60718)', $listed->text);
        self::assertStringContainsString('`tollbooth:call:01JD`', $listed->text);
        self::assertStringNotContainsString('ffff0000', $listed->text);

        $run = $this->get->call(AgentToolArguments::of(['run' => 'a1b2c3d4'], $this->get->definition()->input), $context);
        self::assertStringContainsString('## Failing step: push_orders (call)', $run->text);
        self::assertStringContainsString('Error class `App\\Erp\\RefusedOrder`, category business (retrying will not help', $run->text);
        self::assertStringContainsString('ERP refused order 42: unknown customer', $run->text);
        self::assertStringContainsString('Started by `tollbooth:call:01JD`', $run->text);
        self::assertStringContainsString('| 1 | read_orders | completed | 40 | 0 | 12 / 12 |', $run->text);
        self::assertStringNotContainsString('never-shown', $run->text.json_encode($run->data), 'No launch parameter.');
        self::assertSame('fluxx:run:a1b2c3d4e5f60718', $run->data['reference']);

        $step = static fn (string $code): WorkflowStepDefinition => new WorkflowStepDefinition($code, $code, 'read', new StubExecutableStep($code, $code));
        $workflows = new ListWorkflowsTool(new SynchronizationRegistry([
            new FixtureWorkflow(new WorkflowDefinition('orders_to_erp', 'Orders to ERP', 'shop', 'erp', [$step('read_orders')])),
            new FixtureWorkflow(new WorkflowDefinition('catalog_sync', 'Catalog', 'erp', 'shop', [$step('read')])),
        ]), $this->runs, $this->urls);
        $listed = $workflows->call(AgentToolArguments::of([], $workflows->definition()->input), $context);
        self::assertStringContainsString('2 workflows; in the last 24h, 1 had a failed run and 1 did not run.', $listed->text);
        self::assertStringContainsString('| 2 | 1 (50 %) | 0 | 0 | completed, ', $listed->text, 'Its latest run, whichever it is.');
        self::assertStringContainsString('| 0 | 0 | 0 | 0 | never ran |', $listed->text);
        self::assertStringContainsString('orders_to_erp', strstr($listed->text, 'catalog_sync', true) ?: '', 'The failures first.');

        $this->expectException(AgentToolFailure::class);
        $this->get->call(AgentToolArguments::of(['run' => 'fluxx:run:0000000000000000'], $this->get->definition()->input), $context);
    }
}
