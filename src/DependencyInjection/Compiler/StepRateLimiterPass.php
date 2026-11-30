<?php

declare(strict_types=1);

namespace Fluxx\DependencyInjection\Compiler;

use Fluxx\Workflow\Runtime\StepRateLimiter;
use Symfony\Component\DependencyInjection\Compiler\CompilerPassInterface;
use Symfony\Component\DependencyInjection\Compiler\ServiceLocatorTagPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Reference;

/**
 * Gives the steps' rate limiter every service tagged `rate_limiter`, by name, with the product that owns it.
 */
final class StepRateLimiterPass implements CompilerPassInterface
{
    public function process(ContainerBuilder $container): void
    {
        if (!$container->hasDefinition(StepRateLimiter::class)) {
            return;
        }

        $references = [];
        $owners = [];
        foreach ($container->findTaggedServiceIds('rate_limiter') as $id => $tags) {
            foreach ($tags as $tag) {
                if (!\is_array($tag)) {
                    continue;
                }
                $name = \is_string($tag['name'] ?? null) ? $tag['name'] : $id;
                $references[$name] = new Reference($id);
                $owners[$name] = \is_string($tag['owner'] ?? null) ? $tag['owner'] : null;
            }
        }

        $container->getDefinition(StepRateLimiter::class)
            ->setArgument('$limiters', ServiceLocatorTagPass::register($container, $references))
            ->setArgument('$owners', $owners);
    }
}
