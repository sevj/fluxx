<?php

declare(strict_types=1);

namespace Fluxx\Runtime\RateLimiter;

/**
 * Names the keys a rate limiter is consumed with, so the runtime page shows each counter: Symfony cannot list them.
 * Implemented by the host; its services are picked up by autoconfiguration (tag `fluxx.rate_limiter_keys`).
 */
interface RateLimiterKeysInterface
{
    /**
     * The limiter's name in `framework.rate_limiter`.
     */
    public function limiter(): string;

    /**
     * Each key given to `$factory->create($key)`, with the label the page shows. Read at every refresh of the page:
     * keep it short, and cheap to build.
     *
     * @return iterable<string|int, string>
     */
    public function keys(): iterable;
}
