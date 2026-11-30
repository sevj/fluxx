<?php

declare(strict_types=1);

namespace Fluxx\Tests\Integration;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Fluxx\FluxxBundle;
use Fluxx\Tests\Fixture\StubExecutableStep;
use Fluxx\Workflow\Message\RunWorkflowStepMessage;
use Fluxx\Workflow\SynchronizationRegistry;
use Fluxx\Workflow\WorkflowDefinition;
use Fluxx\Workflow\WorkflowInterface;
use Fluxx\Workflow\WorkflowStepDefinition;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Switchyard\Kit\SwitchyardKitBundle;
use Switchyard\Ui\SwitchyardUiBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Symfony\Component\Routing\RouterInterface;

/**
 * Fluxx in an application wired as a Symfony 8 skeleton wires it: the routes imported with @FluxxBundle,
 * the application's controllers through `routing.controllers`, its workflows autoconfigured.
 */
final class HostWiringTest extends TestCase
{
    private ?HostKernel $kernel = null;

    private mixed $exceptionHandler = null;

    protected function tearDown(): void
    {
        if (null !== $this->kernel) {
            $cacheDir = $this->kernel->getCacheDir();
            $this->kernel->shutdown();
            (new Filesystem())->remove(\dirname($cacheDir, 2));
        }

        for ($i = 0; $i < 5 && self::currentExceptionHandler() !== $this->exceptionHandler; ++$i) {
            restore_exception_handler();
        }
    }

    #[Test]
    public function theScreensStayUnderTheirPrefixAndTheApplicationsWorkflowsAreFound(): void
    {
        $this->exceptionHandler = self::currentExceptionHandler();
        $_SERVER['MESSENGER_TRANSPORT_FLUXX_DSN'] = 'in-memory://';
        $this->kernel = new HostKernel('test', false);
        $this->kernel->boot();

        $container = $this->kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $container);

        $router = $container->get('router');
        self::assertInstanceOf(RouterInterface::class, $router);
        self::assertSame('/switchyard/fluxx', $router->getRouteCollection()->get('fluxx_home')?->getPath(), 'routing.controllers does not import Fluxx\'s controllers again, at /.');
        self::assertSame('/switchyard/fluxx/workflows', $router->getRouteCollection()->get('fluxx_workflow_index')?->getPath());

        $registry = $container->get(SynchronizationRegistry::class);
        self::assertInstanceOf(SynchronizationRegistry::class, $registry);
        self::assertSame(['host_sync'], array_map(static fn (WorkflowInterface $workflow): string => $workflow->definition()->code(), $registry->all()), 'An autoconfigured workflow needs no tag.');
    }

    private static function currentExceptionHandler(): mixed
    {
        $handler = set_exception_handler(null);
        restore_exception_handler();

        return $handler;
    }
}

/**
 * A workflow of the application, registered as a Flex application registers its services.
 */
final class HostWorkflow implements WorkflowInterface
{
    public function definition(): WorkflowDefinition
    {
        return new WorkflowDefinition('host_sync', 'Host sync', 'src', 'tgt', [
            new WorkflowStepDefinition('read', 'Read', 'read', new StubExecutableStep('read', 'Read')),
        ]);
    }
}

final class HostKernel extends Kernel
{
    use MicroKernelTrait;

    private readonly string $baseDir;

    public function __construct(string $environment, bool $debug)
    {
        parent::__construct($environment, $debug);
        $this->baseDir = sys_get_temp_dir().'/fluxx-host-'.bin2hex(random_bytes(4));
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new TwigBundle();
        yield new SecurityBundle();
        yield new DoctrineBundle();
        yield new SwitchyardUiBundle();
        yield new SwitchyardKitBundle();
        yield new FluxxBundle();
    }

    public function getProjectDir(): string
    {
        return \dirname(__DIR__, 2);
    }

    public function getCacheDir(): string
    {
        return $this->baseDir.'/cache/'.$this->environment;
    }

    public function getLogDir(): string
    {
        return $this->baseDir.'/log';
    }

    protected function configureContainer(ContainerConfigurator $container): void
    {
        $container->extension('framework', [
            'secret' => 'test',
            'test' => true,
            'mailer' => ['dsn' => 'null://null'],
            'csrf_protection' => true,
            'session' => ['storage_factory_id' => 'session.storage.factory.mock_file'],
            'messenger' => [
                'transports' => ['fluxx' => '%env(MESSENGER_TRANSPORT_FLUXX_DSN)%'],
                'routing' => [RunWorkflowStepMessage::class => 'fluxx'],
            ],
        ]);
        $container->extension('doctrine', ['dbal' => ['url' => 'sqlite:///:memory:'], 'orm' => []]);
        $container->extension('security', [
            'firewalls' => ['switchyard' => ['pattern' => '^/switchyard', 'provider' => 'switchyard_users', 'lazy' => true]],
        ]);

        $container->services()->defaults()->autowire()->autoconfigure()
            ->set(HostWorkflow::class);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        // As a Symfony 8 skeleton and the README write them.
        $routes->import('@FluxxBundle/config/routes.yaml');
        $routes->import('routing.controllers');
    }
}
