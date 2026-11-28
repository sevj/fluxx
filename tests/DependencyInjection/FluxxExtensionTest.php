<?php

declare(strict_types=1);

namespace Fluxx\Tests\DependencyInjection;

use Fluxx\DependencyInjection\FluxxExtension;
use Fluxx\Switchyard\FluxxActivityProvider;
use Fluxx\Switchyard\FluxxHealthProvider;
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
            FluxxSummaryProvider::class => 'switchyard.summary',
            FluxxActivityProvider::class => 'switchyard.activity',
            FluxxSearchProvider::class => 'switchyard.search',
        ] as $class => $tag) {
            self::assertTrue($container->hasDefinition($class), $class);
            self::assertTrue($container->getDefinition($class)->hasTag($tag), $class);
        }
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
