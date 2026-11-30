<?php

declare(strict_types=1);

namespace Fluxx\Workflow\Step;

/**
 * A step handler that declares the rate limiters it is subject to, when its definition declares none.
 */
interface RateLimitedStepInterface
{
    /**
     * Names of services tagged `rate_limiter`; a name ending in `*` stands for all those it starts.
     *
     * @return list<string>
     */
    public function rateLimiters(): array;
}
