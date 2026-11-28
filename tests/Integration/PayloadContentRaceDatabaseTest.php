<?php

declare(strict_types=1);

namespace Fluxx\Tests\Integration;

use Closure;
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
use Fluxx\Entity\WorkflowPayload;
use Fluxx\Entity\WorkflowPayloadContent;
use Fluxx\Entity\WorkflowRun;
use Fluxx\Entity\WorkflowStepRun;
use Fluxx\Workflow\Payload\WorkflowPayloadStore;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * Two workers store the same payload content for two batches of a run at the same moment: each worker looks the
 * content up before the other has committed it. Needs FLUXX_TEST_DATABASE_URL (two real connections).
 */
final class PayloadContentRaceDatabaseTest extends TestCase
{
    private ?string $url = null;

    /** @var list<EntityManager> */
    private array $entityManagers = [];

    protected function setUp(): void
    {
        $this->url = getenv('FLUXX_TEST_DATABASE_URL') ?: null;

        if ($this->url === null) {
            self::markTestSkipped('Two concurrent workers need FLUXX_TEST_DATABASE_URL.');
        }

        $entityManager = $this->entityManager();
        $metadata = $entityManager->getMetadataFactory()->getAllMetadata();
        $schemaTool = new SchemaTool($entityManager);
        $schemaTool->dropSchema($metadata);
        $schemaTool->createSchema($metadata);
    }

    protected function tearDown(): void
    {
        foreach ($this->entityManagers as $entityManager) {
            $entityManager->getConnection()->close();
        }
    }

    #[Test]
    public function two_workers_storing_the_same_content_for_two_batches_both_succeed(): void
    {
        $setup = $this->entityManager();
        $run = new WorkflowRun('run-1', 'contacts', 'API', 'Hubspot', 'manual');
        $setup->persist($run);
        $setup->persist(new WorkflowStepRun($run, 'splitter', 'split', 2, iteration: 1));
        $setup->persist(new WorkflowStepRun($run, 'splitter', 'split', 2, iteration: 2));
        $setup->flush();

        $first = $this->entityManager();
        $second = $this->entityManager();
        $records = [['group' => 0]];

        // Worker 2 looks the content up first: nobody stored it yet.
        $second->beginTransaction();
        (new WorkflowPayloadStore($second))->storeStepInput($this->runIn($second), $this->batchIn($second, 2), 'write', 'write', $records, 1);

        // Worker 1 stores the same content for its batch and commits.
        $first->beginTransaction();
        (new WorkflowPayloadStore($first))->storeStepInput($this->runIn($first), $this->batchIn($first, 1), 'write', 'write', $records, 1);
        $first->flush();
        $first->commit();

        // Worker 2 then writes what it stored.
        $second->flush();
        $second->commit();

        $check = $this->entityManager();
        self::assertCount(2, $check->getRepository(WorkflowPayload::class)->findAll());
        self::assertTrue($second->isOpen(), 'The worker keeps a usable entity manager.');
        self::assertCount(2, $check->getRepository(WorkflowPayloadContent::class)->findAll(), 'Each batch keeps its own content.');
    }

    #[Test]
    public function the_branches_of_one_step_still_share_one_content(): void
    {
        $entityManager = $this->entityManager();
        $run = new WorkflowRun('run-1', 'contacts', 'API', 'Hubspot', 'manual');
        $source = new WorkflowStepRun($run, 'read', 'read', 1);
        $entityManager->persist($run);
        $entityManager->persist($source);
        $entityManager->flush();

        $store = new WorkflowPayloadStore($entityManager);
        $store->storeStepInput($run, $source, 'write', 'write_contacts', [['id' => 1]], 1);
        $store->storeStepInput($run, $source, 'write', 'write_companies', [['id' => 1]], 1);
        $entityManager->flush();

        self::assertCount(1, $entityManager->getRepository(WorkflowPayloadContent::class)->findAll());
    }

    private function runIn(EntityManagerInterface $entityManager): WorkflowRun
    {
        return $entityManager->getRepository(WorkflowRun::class)->findOneBy(['runId' => 'run-1']) ?? throw new \RuntimeException('No run.');
    }

    private function batchIn(EntityManagerInterface $entityManager, int $iteration): WorkflowStepRun
    {
        return $entityManager->getRepository(WorkflowStepRun::class)->findOneBy(['stepName' => 'split', 'iteration' => $iteration])
            ?? throw new \RuntimeException('No batch.');
    }

    private function entityManager(): EntityManager
    {
        $connection = DriverManager::getConnection((new DsnParser(['postgresql' => 'pdo_pgsql']))->parse((string) $this->url));
        $configuration = ORMSetup::createAttributeMetadataConfig([__DIR__ . '/../../src/Entity'], true);
        $configuration->setNamingStrategy(new UnderscoreNamingStrategy(CASE_LOWER, true));
        $configuration->enableNativeLazyObjects(true);
        $entityManager = null;
        $registry = function () use (&$entityManager): ManagerRegistry {
            $registry = $this->createStub(ManagerRegistry::class);
            $registry->method('getManagerForClass')->willReturn($entityManager);
            $registry->method('getManager')->willReturn($entityManager);

            return $registry;
        };
        $configuration->setRepositoryFactory(new class ($registry) implements RepositoryFactory {
            /** @var array<string, EntityRepository<object>> */
            private array $repositories = [];

            public function __construct(private readonly Closure $registry)
            {
            }

            public function getRepository(EntityManagerInterface $entityManager, string $entityName): EntityRepository
            {
                $class = $entityManager->getClassMetadata($entityName)->customRepositoryClassName ?? EntityRepository::class;

                return $this->repositories[$entityName] ??= $class === EntityRepository::class
                    ? new EntityRepository($entityManager, $entityManager->getClassMetadata($entityName))
                    : new $class(($this->registry)());
            }
        });
        $entityManager = new EntityManager($connection, $configuration);
        $this->entityManagers[] = $entityManager;

        return $entityManager;
    }
}
