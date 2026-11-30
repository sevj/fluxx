<?php

declare(strict_types=1);

namespace Fluxx;

use Fluxx\DependencyInjection\Compiler\KeepOwnRoutesPass;
use Fluxx\DependencyInjection\Compiler\StepRateLimiterPass;
use Symfony\Component\DependencyInjection\Compiler\PassConfig;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Bundle\Bundle;

final class FluxxBundle extends Bundle
{
    public function build(ContainerBuilder $container): void
    {
        parent::build($container);
        $container->addCompilerPass(new StepRateLimiterPass());
        $container->addCompilerPass(new KeepOwnRoutesPass(), PassConfig::TYPE_BEFORE_OPTIMIZATION, 10);
    }

    /**
     * The package's root, where config/ is: `@FluxxBundle/config/routes.yaml` resolves.
     */
    public function getPath(): string
    {
        return \dirname(__DIR__);
    }
}
