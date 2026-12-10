<?php

declare(strict_types=1);

namespace Fluxx\DependencyInjection;

use Fluxx\Command\MigrateUsersCommand;
use Fluxx\Mapper\MapperInterface;
use Fluxx\Persistence\FluxxSchema;
use Fluxx\Runtime\RateLimiter\RateLimiterKeysInterface;
use Fluxx\StepType\StepTypeProviderInterface;
use Fluxx\Switchyard\FluxxActivityProvider;
use Fluxx\Switchyard\FluxxAlertTypes;
use Fluxx\Switchyard\FluxxCausedRuns;
use Fluxx\Switchyard\FluxxDigestSections;
use Fluxx\Switchyard\FluxxHealthDetails;
use Fluxx\Switchyard\FluxxHealthProvider;
use Fluxx\Switchyard\FluxxNavigation;
use Fluxx\Switchyard\FluxxProduct;
use Fluxx\Switchyard\FluxxRecurringTasks;
use Fluxx\Switchyard\FluxxReferenceResolver;
use Fluxx\Switchyard\FluxxSchedulableTargets;
use Fluxx\Switchyard\FluxxSearchProvider;
use Fluxx\Switchyard\FluxxStates;
use Fluxx\Switchyard\FluxxSummaryProvider;
use Fluxx\Switchyard\Inbound\InboundReceptions;
use Fluxx\Switchyard\Inbound\InboundRunEnd;
use Fluxx\Switchyard\Link\FluxxLinks;
use Fluxx\Switchyard\Link\FluxxRunStarts;
use Fluxx\Switchyard\Mcp\GetRunTool;
use Fluxx\Switchyard\Mcp\ListRunsTool;
use Fluxx\Switchyard\Mcp\ListWorkflowsTool;
use Fluxx\Switchyard\ReferencedRuns;
use Fluxx\Switchyard\RunEnds;
use Fluxx\Switchyard\RunSections;
use Fluxx\Switchyard\RunSignals;
use Fluxx\Switchyard\StepCause;
use Fluxx\Switchyard\StepOriginCause;
use Fluxx\User\SuiteUserMigrator;
use Fluxx\Workflow\Report\RunReportSectionInterface;
use Fluxx\Workflow\WorkflowInterface;
use Switchyard\Contracts\Correlation\CausedObjectsProviderInterface;
use Switchyard\Contracts\Correlation\CurrentCauseProviderInterface;
use Switchyard\Contracts\Correlation\ObjectSectionProviderInterface;
use Switchyard\Contracts\Digest\DigestSectionProviderInterface;
use Switchyard\Contracts\Inbound\ReceptionFeedInterface;
use Switchyard\Contracts\Link\CurrentOriginProviderInterface;
use Switchyard\Contracts\Link\LinkActivityProviderInterface;
use Switchyard\Contracts\Link\LinkProviderInterface;
use Switchyard\Contracts\Schedule\SchedulableTargetProviderInterface;
use Switchyard\Contracts\Schedule\TargetFinished;
use Switchyard\Contracts\Signal\AlertTypeProviderInterface;
use Switchyard\Kit\Activity\ActivityProviderInterface;
use Switchyard\Kit\Doctrine\UtcDateTimeImmutableType;
use Switchyard\Kit\Health\HealthCheckProviderInterface;
use Switchyard\Kit\Health\ProductHealthDetailsProviderInterface;
use Switchyard\Kit\Link\LinkCauseResolverInterface;
use Switchyard\Kit\Mcp\AgentToolInterface;
use Switchyard\Kit\Product\ProductInterface;
use Switchyard\Kit\Search\SearchProviderInterface;
use Switchyard\Kit\Summary\ProductSummaryProviderInterface;
use Switchyard\Kit\User\User as SuiteUser;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\Argument\TaggedIteratorArgument;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Extension\Extension;
use Symfony\Component\DependencyInjection\Extension\PrependExtensionInterface;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\DependencyInjection\Reference;

final class FluxxExtension extends Extension implements PrependExtensionInterface
{
    /**
     * Fluxx's providers of the suite pages, each registered when the installed switchyard-kit has its interface.
     */
    private const array SUITE_PROVIDERS = [
        HealthCheckProviderInterface::class => [FluxxHealthProvider::class, 'switchyard.health'],
        ProductHealthDetailsProviderInterface::class => [FluxxHealthDetails::class, 'switchyard.health_details'],
        ProductSummaryProviderInterface::class => [FluxxSummaryProvider::class, 'switchyard.summary'],
        ActivityProviderInterface::class => [FluxxActivityProvider::class, 'switchyard.activity'],
        SearchProviderInterface::class => [FluxxSearchProvider::class, 'switchyard.search'],
    ];

    public function prepend(ContainerBuilder $container): void
    {
        if ($container->hasExtension('doctrine')) {
            $mappings = [
                'Fluxx' => [
                    'type' => 'attribute',
                    'is_bundle' => false,
                    'dir' => __DIR__.'/../../src/Entity',
                    'prefix' => 'Fluxx\\Entity',
                    'alias' => 'Fluxx',
                ],
            ];
            $entityManager = $this->resolveFluxxConfig($container)['entity_manager'] ?? null;
            $entityManager = \is_string($entityManager) && '' !== $entityManager ? $entityManager : null;
            $container->prependExtensionConfig('doctrine', [
                'orm' => null === $entityManager
                    ? ['mappings' => $mappings]
                    : ['entity_managers' => [$entityManager => ['mappings' => $mappings]]],
            ]);
            // The suite's UTC date column, which Fluxx's entities use (switchyard-kit registers it too).
            $container->prependExtensionConfig('doctrine', ['dbal' => ['types' => [UtcDateTimeImmutableType::NAME => UtcDateTimeImmutableType::class]]]);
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

        $fluxxSecurity = ($config['security']['enabled'] ?? true) && $container->hasExtension('security');
        $fluxxUsers = $fluxxSecurity && $container->hasExtension('switchyard');
        $suiteUsersByHost = self::suiteUsersEnabledByHost($container);

        // The users are the Switchyard suite's. With fluxx.security.enabled (the default), Fluxx turns them
        // on for the host and keeps the `fluxx_users` provider name, now the suite's provider, so a firewall
        // written for Fluxx 1.x keeps working (`fluxx:user:migrate` brings the 1.x users over).
        // switchyard-kit adds its own provider in its prepend, which runs before Fluxx's, so Fluxx adds it
        // here when the host did not turn the users on itself.
        if ($fluxxUsers) {
            if (!$suiteUsersByHost) {
                $container->prependExtensionConfig('switchyard', ['security' => ['enabled' => true]]);
                $container->prependExtensionConfig('security', [
                    'password_hashers' => [SuiteUser::class => 'auto'],
                    'providers' => ['switchyard_users' => ['id' => 'switchyard_kit.user_provider']],
                ]);
            }

            $container->prependExtensionConfig('security', [
                'role_hierarchy' => [
                    'ROLE_ADMIN' => ['ROLE_FLUXX_USER'],
                ],
                'providers' => [
                    'fluxx_users' => ['id' => 'switchyard_kit.user_provider'],
                ],
            ]);
        }

        $container->setParameter('fluxx.suite_users', $fluxxUsers || $suiteUsersByHost);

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

        $container->setParameter('fluxx.table_prefix', \is_string($config['table_prefix']) ? $config['table_prefix'] : 'fluxx_');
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
        $runtimeDefaults = \is_array($config['runtime'] ?? null) && \is_array($config['runtime']['defaults'] ?? null) ? $config['runtime']['defaults'] : [];
        $container->setParameter('fluxx.runtime.defaults.lock_conflict_max_wait_seconds', \is_int($runtimeDefaults['lock_conflict_max_wait_seconds'] ?? null) ? $runtimeDefaults['lock_conflict_max_wait_seconds'] : 1800);
        $container->setParameter('fluxx.runtime.defaults.lock_conflict_retry_seconds', \is_int($runtimeDefaults['lock_conflict_retry_seconds'] ?? null) ? $runtimeDefaults['lock_conflict_retry_seconds'] : 30);
        $container->setParameter('fluxx.runtime.defaults.max_global_retries', $config['runtime']['defaults']['max_global_retries']);
        $container->setParameter('fluxx.runtime.defaults.max_payload_records', $config['runtime']['defaults']['max_payload_records']);
        $container->setParameter('fluxx.error_classification.enabled', $config['error_classification']['enabled']);
        $container->setParameter('fluxx.error_classification.business_exception_classes', $config['error_classification']['business_exception_classes']);
        $container->setParameter('fluxx.observer.url', (string) $config['observer']['url']);
        $container->setParameter('fluxx.observer.token', (string) $config['observer']['token']);
        $container->setParameter('fluxx.observer.timeout_seconds', $config['observer']['timeout_seconds']);

        $container->registerForAutoconfiguration(RunReportSectionInterface::class)
            ->addTag('fluxx.run_report_section');
        // The application's own workflows, step types and mappers, as for Fluxx's (config/services.yaml).
        $container->registerForAutoconfiguration(WorkflowInterface::class)->addTag('fluxx.workflow');
        $container->registerForAutoconfiguration(StepTypeProviderInterface::class)->addTag('fluxx.step_type_provider');
        $container->registerForAutoconfiguration(MapperInterface::class)->addTag('fluxx.mapper');
        $container->registerForAutoconfiguration(RateLimiterKeysInterface::class)->addTag('fluxx.rate_limiter_keys');

        $loader = new YamlFileLoader($container, new FileLocator(__DIR__.'/../../config'));
        $loader->load('services.yaml');

        if ($container->hasParameter('fluxx.suite_users') && true === $container->getParameter('fluxx.suite_users')) {
            $container->register(SuiteUserMigrator::class, SuiteUserMigrator::class)
                ->setArguments([new Reference('doctrine.dbal.default_connection'), new Reference('switchyard_kit.user_manager')]);
            $container->register(MigrateUsersCommand::class, MigrateUsersCommand::class)
                ->setAutowired(true)
                ->addTag('console.command');
        }

        if (interface_exists(ProductInterface::class)) {
            $container->register(FluxxProduct::class, FluxxProduct::class)
                ->setAutowired(true)
                ->addTag('switchyard.product');
            $container->register(FluxxNavigation::class, FluxxNavigation::class)
                ->setAutowired(true)
                ->setArgument('$suiteUsers', '%fluxx.suite_users%')
                ->setArgument('$products', new TaggedIteratorArgument('switchyard.product'))
                ->addTag('switchyard.navigation');
            foreach (self::SUITE_PROVIDERS as $interface => [$class, $tag]) {
                if (interface_exists($interface)) {
                    $container->register($class, $class)
                        ->setAutowired(true)
                        ->addTag($tag);
                }
            }
        }

        // Fluxx's tables for switchyard:setup and fluxx:setup.
        $container->register(FluxxSchema::class, FluxxSchema::class)
            ->setAutowired(true)
            ->addTag('switchyard.schema');

        // The runs the reference and cause resolvers below read together.
        $container->register(ReferencedRuns::class, ReferencedRuns::class)
            ->setAutowired(true)
            ->addTag('kernel.reset', ['method' => 'reset']);

        if (interface_exists(SchedulableTargetProviderInterface::class)) {
            $container->register(FluxxRecurringTasks::class, FluxxRecurringTasks::class)
                ->setArgument('$observerConfigured', '' !== $container->getParameter('fluxx.observer.url') && '' !== $container->getParameter('fluxx.observer.token'))
                ->addTag('switchyard.recurring_task_provider');
            $container->register(FluxxSchedulableTargets::class, FluxxSchedulableTargets::class)
                ->setAutowired(true)
                ->addTag('switchyard.schedulable_target_provider');
            if (class_exists(TargetFinished::class)) {
                $container->register(RunEnds::class, RunEnds::class)
                    ->setArgument('$events', new Reference('event_dispatcher'))
                    ->addTag('doctrine.event_listener', ['event' => 'postUpdate'])
                    ->addTag('doctrine.event_listener', ['event' => 'postFlush']);
            }
            $container->register(FluxxReferenceResolver::class, FluxxReferenceResolver::class)
                ->setAutowired(true)
                ->addTag('switchyard.reference_resolver');
        }

        if (interface_exists(LinkProviderInterface::class) && interface_exists(LinkCauseResolverInterface::class)) {
            $container->register(FluxxLinks::class, FluxxLinks::class)
                ->setAutowired(true)
                ->setArgument('$logger', new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE))
                ->addTag('switchyard.link_provider')
                ->addTag('switchyard.link_origin_provider')
                ->addTag('switchyard.link_cause_resolver');
        }
        // What started the runs, counted on the `starts` links (a source whose host handler starts a workflow).
        if (interface_exists(LinkActivityProviderInterface::class)) {
            $container->register(FluxxRunStarts::class, FluxxRunStarts::class)
                ->setAutowired(true)
                ->addTag('switchyard.link_activity_provider');
        }

        if (interface_exists(CausedObjectsProviderInterface::class)) {
            $container->register(FluxxCausedRuns::class, FluxxCausedRuns::class)
                ->setAutowired(true)
                ->addTag('switchyard.caused_objects_provider');
        }

        // Agents read the runs through the suite's MCP server (switchyard-kit 1.10).
        if (interface_exists(AgentToolInterface::class)) {
            foreach ([ListWorkflowsTool::class, ListRunsTool::class, GetRunTool::class] as $tool) {
                $container->register($tool, $tool)
                    ->setAutowired(true)
                    ->addTag('switchyard.agent_tool');
            }
        }

        // The other products' sections on a run's page (Signalbox's partner calls), one tab each.
        if (interface_exists(ObjectSectionProviderInterface::class)) {
            $container->register(RunSections::class, RunSections::class)
                ->setArgument('$providers', new TaggedIteratorArgument('switchyard.object_section_provider'))
                ->setArgument('$logger', new Reference('logger', ContainerInterface::NULL_ON_INVALID_REFERENCE));
            // The run page asks for it through Fluxx\Ui, which may not know the Switchyard layer.
            $container->setAlias('Fluxx\\Ui\\RunSectionsInterface', RunSections::class);
        }

        if (interface_exists(CurrentCauseProviderInterface::class)) {
            // Before Tollbooth's API call: a workflow run while a call is served groups what it caused under its run,
            // and the run links to the call that started it (caused-work.md, decision 4).
            // With the declared end of the step's workflow when the contracts know it: its sends count on that link.
            $origin = interface_exists(CurrentOriginProviderInterface::class);
            $cause = $container->register(StepCause::class, $origin ? StepOriginCause::class : StepCause::class)
                ->setAutowired(true)
                ->addTag('switchyard.cause_provider', ['priority' => 10]);
            if ($origin) {
                $cause->addTag('kernel.reset', ['method' => 'reset']);
            }
        }

        // Receptions read in batches from an inbound product (Tollbooth's sources marked "pull: true").
        if (interface_exists(ReceptionFeedInterface::class)) {
            $container->register(InboundReceptions::class, InboundReceptions::class)
                ->setArgument('$feeds', new TaggedIteratorArgument('switchyard.reception_feed'))
                ->setPublic(true);
            $container->register(InboundRunEnd::class, InboundRunEnd::class)
                ->setAutowired(true)
                ->addTag('doctrine.event_listener', ['event' => 'postUpdate'])
                ->addTag('doctrine.event_listener', ['event' => 'postFlush']);
        }

        // Fluxx's sections of the suite's digests (Flagman), which take over the daily recap.
        if (interface_exists(DigestSectionProviderInterface::class)) {
            $container->register(FluxxDigestSections::class, FluxxDigestSections::class)
                ->setAutowired(true)
                ->addTag('switchyard.digest_section_provider')
                ->addTag('kernel.reset', ['method' => 'reset']);
        }

        if (interface_exists(AlertTypeProviderInterface::class)) {
            $container->register(FluxxAlertTypes::class, FluxxAlertTypes::class)
                ->setAutowired(true)
                ->addTag('switchyard.alert_type_provider');
            $container->register(FluxxStates::class, FluxxStates::class)
                ->setAutowired(true)
                ->addTag('switchyard.signal_state_provider');
            $container->register(RunSignals::class, RunSignals::class)
                ->setArgument('$events', new Reference('event_dispatcher'))
                ->addTag('doctrine.event_listener', ['event' => 'postUpdate'])
                ->addTag('doctrine.event_listener', ['event' => 'postFlush']);
        }
    }

    /**
     * Whether the host turned the suite's users on itself (switchyard.security.enabled).
     */
    private static function suiteUsersEnabledByHost(ContainerBuilder $container): bool
    {
        $enabled = false;

        foreach ($container->getExtensionConfig('switchyard') as $config) {
            if (\is_array($config) && \is_array($config['security'] ?? null) && \array_key_exists('enabled', $config['security'])) {
                $enabled = (bool) $container->getParameterBag()->resolveValue($config['security']['enabled']);
            }
        }

        return $enabled;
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
