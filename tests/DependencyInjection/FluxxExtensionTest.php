<?php

declare(strict_types=1);

namespace Fluxx\Tests\DependencyInjection;

use Fluxx\DependencyInjection\FluxxExtension;
use Fluxx\Switchyard\FluxxActivityProvider;
use Fluxx\Switchyard\FluxxHealthDetails;
use Fluxx\Switchyard\FluxxHealthProvider;
use Fluxx\Switchyard\FluxxRecurringTasks;
use Fluxx\Switchyard\FluxxReferenceResolver;
use Fluxx\Switchyard\FluxxSchedulableTargets;
use Fluxx\Switchyard\FluxxSearchProvider;
use Fluxx\Switchyard\FluxxSummaryProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\DependencyInjection\ContainerBuilder;

final class FluxxExtensionTest extends TestCase
{
    #[Test]
    public function theContinuationTransportIsDisabledByDefault(): void
    {
        $container = $this->load([]);

        self::assertNull($container->getParameter('fluxx.runtime.continuation_transport_name'));
        self::assertSame('fluxx', $container->getParameter('fluxx.runtime.transport_name'));
    }

    #[Test]
    public function itExposesTheContinuationTransport(): void
    {
        $container = $this->load(['runtime' => ['continuation_transport_name' => 'fluxx_continue']]);

        self::assertSame('fluxx_continue', $container->getParameter('fluxx.runtime.continuation_transport_name'));
    }

    #[Test]
    public function theContinuationTransportMustDifferFromTheMainOne(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->load(['runtime' => ['transport_name' => 'fluxx', 'continuation_transport_name' => 'fluxx']]);
    }

    #[Test]
    public function anEmptyContinuationTransportNameIsRejected(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->load(['runtime' => ['continuation_transport_name' => '']]);
    }

    #[Test]
    public function itGivesTheSuitePagesFluxxsProviders(): void
    {
        $container = $this->load([]);

        foreach ([
            FluxxHealthProvider::class => 'switchyard.health',
            FluxxHealthDetails::class => 'switchyard.health_details',
            FluxxSummaryProvider::class => 'switchyard.summary',
            FluxxActivityProvider::class => 'switchyard.activity',
            FluxxSearchProvider::class => 'switchyard.search',
        ] as $class => $tag) {
            self::assertTrue($container->hasDefinition($class), $class);
            self::assertTrue($container->getDefinition($class)->hasTag($tag), $class);
        }
    }

    #[Test]
    public function itOffersItsTasksAndWorkflowsToASwitchyardScheduler(): void
    {
        $container = $this->load([]);

        self::assertArrayHasKey(FluxxRecurringTasks::class, $container->findTaggedServiceIds('switchyard.recurring_task_provider'));
        self::assertArrayHasKey(FluxxSchedulableTargets::class, $container->findTaggedServiceIds('switchyard.schedulable_target_provider'));
        self::assertArrayHasKey(FluxxReferenceResolver::class, $container->findTaggedServiceIds('switchyard.reference_resolver'));
        self::assertFalse($container->getDefinition(FluxxRecurringTasks::class)->getArgument('$observerConfigured'));
    }

    /**
     * @param array<string, mixed> $config
     */
    private function load(array $config): ContainerBuilder
    {
        $container = new ContainerBuilder();
        $container->setParameter('kernel.project_dir', sys_get_temp_dir());
        $container->setParameter('kernel.environment', 'test');
        (new FluxxExtension())->load([$config], $container);

        return $container;
    }
}
