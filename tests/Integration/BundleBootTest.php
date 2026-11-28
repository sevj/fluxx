<?php

declare(strict_types=1);

namespace Fluxx\Tests\Integration;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Fluxx\FluxxBundle;
use Fluxx\Runtime\FluxxRuntimeSnapshotProvider;
use Fluxx\Switchyard\FluxxActivityProvider;
use Fluxx\Switchyard\FluxxHealthProvider;
use Fluxx\Switchyard\FluxxSearchProvider;
use Fluxx\Switchyard\FluxxSummaryProvider;
use Fluxx\User\SuiteUserMigrator;
use Fluxx\Workflow\Message\RunWorkflowStepMessage;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Switchyard\Kit\Shell\ShellBuilder;
use Switchyard\Kit\SwitchyardKitBundle;
use Switchyard\Ui\SwitchyardUiBundle;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

/**
 * Boots Fluxx in a whole Symfony kernel with Messenger, Doctrine, Security and Twig, as a host does,
 * so a service wired to something only some Symfony versions define fails here instead of in the host.
 */
final class BundleBootTest extends TestCase
{
    private ?BootKernel $kernel = null;

    private mixed $exceptionHandler = null;

    protected function tearDown(): void
    {
        if (null !== $this->kernel) {
            $cacheDir = $this->kernel->getCacheDir();
            $this->kernel->shutdown();
            (new Filesystem())->remove(\dirname($cacheDir, 2));
        }

        // Symfony 7 registers its exception handler when the kernel boots; give PHPUnit its own back.
        for ($i = 0; $i < 5 && self::currentExceptionHandler() !== $this->exceptionHandler; ++$i) {
            restore_exception_handler();
        }
    }

    #[Test]
    public function theBundleBootsInAHostKernelAndBuildsTheRuntimeSnapshotProvider(): void
    {
        $this->exceptionHandler = self::currentExceptionHandler();
        $_SERVER['MESSENGER_TRANSPORT_FLUXX_DSN'] = 'in-memory://';
        $this->kernel = new BootKernel('test', false);
        $this->kernel->boot();

        $container = $this->kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $container);
        self::assertInstanceOf(FluxxRuntimeSnapshotProvider::class, $container->get(FluxxRuntimeSnapshotProvider::class));
    }

    #[Test]
    public function withSwitchyardKitFluxxIsListedAsAProduct(): void
    {
        $this->exceptionHandler = self::currentExceptionHandler();
        $_SERVER['MESSENGER_TRANSPORT_FLUXX_DSN'] = 'in-memory://';
        $this->kernel = new BootKernel('test', false, withKit: true);
        $this->kernel->boot();

        $container = $this->kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $container);
        $requests = $container->get('request_stack');
        self::assertInstanceOf(RequestStack::class, $requests);
        $requests->push(Request::create('/_ops'));
        $shell = $container->get('switchyard_kit.shell_builder');
        self::assertInstanceOf(ShellBuilder::class, $shell);

        $product = $shell->build('fluxx')->product;
        self::assertSame('Fluxx', $product->name);
        self::assertSame('/switchyard/fluxx', $product->href);
        self::assertSame('@Fluxx/switchyard/_mark.html.twig', $product->mark);
    }

    #[Test]
    public function withSwitchyardKitTheSuitePagesGetFluxxsProviders(): void
    {
        $this->exceptionHandler = self::currentExceptionHandler();
        $_SERVER['MESSENGER_TRANSPORT_FLUXX_DSN'] = 'in-memory://';
        $this->kernel = new BootKernel('test', false, withKit: true);
        $this->kernel->boot();

        $container = $this->kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $container);

        foreach ([FluxxHealthProvider::class, FluxxSummaryProvider::class, FluxxActivityProvider::class, FluxxSearchProvider::class] as $provider) {
            self::assertInstanceOf($provider, $container->get($provider));
        }
    }

    #[Test]
    public function withSwitchyardKitTheFluxxProviderIsTheSuitesAndTheMigrationCommandIsThere(): void
    {
        $this->exceptionHandler = self::currentExceptionHandler();
        $_SERVER['MESSENGER_TRANSPORT_FLUXX_DSN'] = 'in-memory://';
        $this->kernel = new BootKernel('test', false, withKit: true);
        $this->kernel->boot();

        $container = $this->kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $container);
        self::assertSame($container->get('switchyard_kit.user_provider'), $container->get('security.user.provider.concrete.fluxx_users'));
        self::assertInstanceOf(SuiteUserMigrator::class, $container->get(SuiteUserMigrator::class));
        self::assertFalse($container->get(SuiteUserMigrator::class)->hasLegacyTable());
        self::assertTrue($container->has('switchyard_kit.user_manager'));
        self::assertTrue($container->getParameter('fluxx.suite_users'));

        $response = $this->kernel->handle(Request::create('/switchyard/fluxx/users/7/edit'));
        self::assertSame(301, $response->getStatusCode());
        self::assertSame('http://localhost/switchyard/users', $response->headers->get('Location'));
    }

    #[Test]
    public function fluxxsLoginIsTheSuitesPageWithFluxxsMarkAndPostsBackToFluxx(): void
    {
        $this->exceptionHandler = self::currentExceptionHandler();
        $_SERVER['MESSENGER_TRANSPORT_FLUXX_DSN'] = 'in-memory://';
        $this->kernel = new BootKernel('test', false, withKit: true);

        $response = $this->kernel->handle(Request::create('/switchyard/fluxx/login'));
        $html = (string) $response->getContent();

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('<form class="sy-login" method="post" action="/switchyard/fluxx/login">', $html);
        self::assertStringContainsString('<span>fluxx</span>', $html);
        self::assertStringContainsString('name="_username"', $html);
        self::assertStringContainsString('name="_csrf_token"', $html);
    }

    #[Test]
    public function withoutSwitchyardKitFluxxRegistersNoUsers(): void
    {
        $this->exceptionHandler = self::currentExceptionHandler();
        $_SERVER['MESSENGER_TRANSPORT_FLUXX_DSN'] = 'in-memory://';
        $this->kernel = new BootKernel('test', false);
        $this->kernel->boot();

        $container = $this->kernel->getContainer()->get('test.service_container');
        self::assertInstanceOf(ContainerInterface::class, $container);
        self::assertFalse($container->has('security.user.provider.concrete.fluxx_users'));
        self::assertFalse($container->has(SuiteUserMigrator::class));
    }

    #[Test]
    public function theAddressesOfEarlierVersionsRedirectUnderTheSuitePrefix(): void
    {
        $this->exceptionHandler = self::currentExceptionHandler();
        $_SERVER['MESSENGER_TRANSPORT_FLUXX_DSN'] = 'in-memory://';
        $this->kernel = new BootKernel('test', false, withKit: true);

        foreach ([
            '/fluxx' => '/switchyard/fluxx',
            '/fluxx/workflow' => '/switchyard/fluxx/workflows',
            '/fluxx/workflow/sync/run/run-1?tab=report' => '/switchyard/fluxx/workflows/sync/runs/run-1?tab=report',
            '/fluxx/workflow/sync/run/run-1/step/read' => '/switchyard/fluxx/workflows/sync/runs/run-1/steps/read',
            '/fluxx/runs/active' => '/switchyard/fluxx/runs/active',
        ] as $old => $new) {
            $response = $this->kernel->handle(Request::create($old));

            self::assertSame(301, $response->getStatusCode(), $old);
            self::assertSame($new, $response->headers->get('Location'), $old);
        }
    }

    private static function currentExceptionHandler(): mixed
    {
        $handler = set_exception_handler(null);
        restore_exception_handler();

        return $handler;
    }
}

final class BootKernel extends Kernel
{
    use MicroKernelTrait;

    private readonly string $baseDir;

    public function __construct(string $environment, bool $debug, private readonly bool $withKit = false)
    {
        parent::__construct($environment, $debug);
        $this->baseDir = sys_get_temp_dir().'/fluxx-boot-'.bin2hex(random_bytes(4));
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new TwigBundle();
        yield new SecurityBundle();
        yield new DoctrineBundle();
        if ($this->withKit) {
            yield new SwitchyardUiBundle();
            yield new SwitchyardKitBundle();
        }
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
        $container->extension('doctrine', [
            'dbal' => ['url' => 'sqlite:///:memory:'],
            'orm' => ['naming_strategy' => 'doctrine.orm.naming_strategy.underscore_number_aware'],
        ]);
        // Without switchyard-kit's bundle (a worker-only kernel, say) Fluxx has no users to offer.
        $container->extension('security', $this->withKit ? [
            'firewalls' => ['fluxx' => ['pattern' => '^/fluxx', 'provider' => 'fluxx_users', 'lazy' => true]],
        ] : [
            'providers' => ['nobody' => ['memory' => null]],
            'firewalls' => ['fluxx' => ['pattern' => '^/fluxx', 'provider' => 'nobody', 'lazy' => true]],
        ]);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import(\dirname(__DIR__, 2).'/config/routes.yaml');
    }
}
