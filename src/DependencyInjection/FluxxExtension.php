<?php

declare(strict_types=1);

namespace Fluxx\DependencyInjection;

use Fluxx\Switchyard\FluxxActivityProvider;
use Fluxx\Switchyard\FluxxHealthProvider;
use Fluxx\Switchyard\FluxxNavigation;
use Fluxx\Switchyard\FluxxProduct;
use Fluxx\Switchyard\FluxxRecurringTasks;
use Fluxx\Switchyard\FluxxReferenceResolver;
use Fluxx\Switchyard\FluxxSchedulableTargets;
use Fluxx\Switchyard\FluxxSearchProvider;
use Fluxx\Switchyard\FluxxSummaryProvider;
use Fluxx\Workflow\Report\RunReportSectionInterface;
use Switchyard\Contracts\Schedule\SchedulableTargetProviderInterface;
use Switchyard\Kit\Activity\ActivityProviderInterface;
use Switchyard\Kit\Health\HealthCheckProviderInterface;
use Switchyard\Kit\Product\ProductInterface;
use Switchyard\Kit\Search\SearchProviderInterface;
use Switchyard\Kit\Summary\ProductSummaryProviderInterface;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;

final class FluxxExtension extends Extension implements PrependExtensionInterface
{
    /**
     * Fluxx's providers of the suite pages, each registered when the installed switchyard-kit has its interface.
     */
    private const array SUITE_PROVIDERS = [
        HealthCheckProviderInterface::class => [FluxxHealthProvider::class, 'switchyard.health'],
        ProductSummaryProviderInterface::class => [FluxxSummaryProvider::class, 'switchyard.summary'],
        ActivityProviderInterface::class => [FluxxActivityProvider::class, 'switchyard.activity'],
        SearchProviderInterface::class => [FluxxSearchProvider::class, 'switchyard.search'],
    ];

    public function prepend(ContainerBuilder $container): void
    {
        if ($container->hasExtension('doctrine')) {
            $container->prependExtensionConfig('doctrine', [
                'orm' => [
                    'mappings' => [
                        'Fluxx' => [
                            'type' => 'attribute',
                            'is_bundle' => false,
                            'dir' => __DIR__.'/../../src/Entity',
                            'prefix' => 'Fluxx\\Entity',
                            'alias' => 'Fluxx',
                        ],
                    ],
                ],
            ]);
        }

        if ($container->hasExtension('twig')) {
            $container->prependExtensionConfig('twig', [
                'paths' => [
                    __DIR__.'/../../templates' => 'Fluxx',
                ],
            ]);
        }

        if ($container->hasExtension('framework')) {
            $container->prependExtensionConfig('framework', [
                'translator' => [
                    'paths' => [
                        __DIR__.'/../../translations',
                    ],
                ],
            ]);
        }

        $config = $this->resolveFluxxConfig($container);

        if (($config['security']['enabled'] ?? true) && $container->hasExtension('security')) {
            $container->prependExtensionConfig('security', [
                'password_hashers' => [
                    'Fluxx\\Entity\\User' => 'auto',
                ],
                'role_hierarchy' => [
                    'ROLE_ADMIN' => ['ROLE_FLUXX_USER'],
                ],
                'providers' => [
                    'fluxx_users' => [
                        'entity' => [
                            'class' => 'Fluxx\\Entity\\User',
                            'property' => 'email',
                        ],
                    ],
                ],
            ]);
        }

        if ($container->hasExtension('security')) {
            $container->prependExtensionConfig('security', [
                'role_hierarchy' => [
                    'ROLE_FLUXX_VIEWER' => ['ROLE_FLUXX_USER'],
                ],
            ]);
        }

        if ($container->hasExtension('switchyard_ui')) {
            $container->prependExtensionConfig('switchyard_ui', ['route_prefixes' => ['fluxx_']]);
        }
    }

    public function load(array $configs, ContainerBuilder $container): void
    {
        $configuration = new Configuration();
        $config = $this->processConfiguration($configuration, $configs);

        $container->setParameter('fluxx.security.enabled', $config['security']['enabled']);
        $container->setParameter('fluxx.runtime.transport_name', $config['runtime']['transport_name']);

        if ($config['runtime']['continuation_transport_name'] === $config['runtime']['transport_name']) {
            throw new InvalidConfigurationException('fluxx.runtime.continuation_transport_name must name another transport than fluxx.runtime.transport_name.');
        }

        $container->setParameter('fluxx.runtime.continuation_transport_name', $config['runtime']['continuation_transport_name']);
        $container->setParameter('fluxx.runtime.defaults.stale_lock_timeout_seconds', $config['runtime']['defaults']['stale_lock_timeout_seconds']);
        $container->setParameter('fluxx.runtime.defaults.worker_heartbeat_timeout_seconds', $config['runtime']['defaults']['worker_heartbeat_timeout_seconds']);
        $container->setParameter('fluxx.runtime.defaults.health_warning_threshold_seconds', $config['runtime']['defaults']['health_warning_threshold_seconds']);
        $container->setParameter('fluxx.runtime.defaults.health_critical_threshold_seconds', $config['runtime']['defaults']['health_critical_threshold_seconds']);
        $container->setParameter('fluxx.runtime.defaults.max_global_retries', $config['runtime']['defaults']['max_global_retries']);
        $container->setParameter('fluxx.runtime.defaults.max_payload_records', $config['runtime']['defaults']['max_payload_records']);
        $container->setParameter('fluxx.error_classification.enabled', $config['error_classification']['enabled']);
        $container->setParameter('fluxx.error_classification.business_exception_classes', $config['error_classification']['business_exception_classes']);
        $container->setParameter('fluxx.observer.url', (string) $config['observer']['url']);
        $container->setParameter('fluxx.observer.token', (string) $config['observer']['token']);
        $container->setParameter('fluxx.observer.timeout_seconds', $config['observer']['timeout_seconds']);

        $container->registerForAutoconfiguration(RunReportSectionInterface::class)
            ->addTag('fluxx.run_report_section');

        $loader = new YamlFileLoader($container, new FileLocator(__DIR__.'/../../config'));
        $loader->load('services.yaml');

        if (interface_exists(ProductInterface::class)) {
            $container->register(FluxxProduct::class, FluxxProduct::class)
                ->setAutowired(true)
                ->addTag('switchyard.product');
            $container->register(FluxxNavigation::class, FluxxNavigation::class)
                ->setAutowired(true)
                ->addTag('switchyard.navigation');
            foreach (self::SUITE_PROVIDERS as $interface => [$class, $tag]) {
                if (interface_exists($interface)) {
                    $container->register($class, $class)
                        ->setAutowired(true)
                        ->addTag($tag);
                }
            }
        }

        if (interface_exists(SchedulableTargetProviderInterface::class)) {
            $container->register(FluxxRecurringTasks::class, FluxxRecurringTasks::class)
                ->setArgument('$observerConfigured', '' !== $container->getParameter('fluxx.observer.url') && '' !== $container->getParameter('fluxx.observer.token'))
                ->addTag('switchyard.recurring_task_provider');
            $container->register(FluxxSchedulableTargets::class, FluxxSchedulableTargets::class)
                ->setAutowired(true)
                ->addTag('switchyard.schedulable_target_provider');
            $container->register(FluxxReferenceResolver::class, FluxxReferenceResolver::class)
                ->setAutowired(true)
                ->addTag('switchyard.reference_resolver');
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function resolveFluxxConfig(ContainerBuilder $container): array
    {
        $configs = $container->getExtensionConfig($this->getAlias());

        try {
            return $this->processConfiguration(new Configuration(), $configs);
        } catch (\Throwable) {
            return [];
        }
    }
}
