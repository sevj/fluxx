<?php

declare(strict_types=1);

namespace Fluxx;

use Fluxx\DependencyInjection\Compiler\StepRateLimiterPass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Bundle\Bundle;

final class FluxxBundle extends Bundle
{
    public function build(ContainerBuilder $container): void
    {
        parent::build($container);
        $container->addCompilerPass(new StepRateLimiterPass());
    }
}
