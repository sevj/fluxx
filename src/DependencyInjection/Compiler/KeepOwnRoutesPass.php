<?php

declare(strict_types=1);

namespace Fluxx\DependencyInjection\Compiler;

use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Fluxx's controllers get their routes from Fluxx's routes file, under /switchyard/fluxx. Symfony tags every
 * service with a #[Route] as `routing.controller`, and the `routing.controllers` import of a Symfony 7.3+
 * application loads those a second time, without the prefix: Fluxx then answered at /. Runs after the
 * autoconfiguration (priority 100), before Symfony's RoutingControllerPass (priority 0).
 *
 * @internal
 */
final class KeepOwnRoutesPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        foreach (array_keys($container->findTaggedServiceIds('routing.controller')) as $id) {
            $class = $container->getDefinition($id)->getClass() ?? $id;
            if (str_starts_with($class, 'Fluxx\\')) {
                $container->getDefinition($id)->clearTag('routing.controller');
            }
        }
    }
}
