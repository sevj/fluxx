<?php

declare(strict_types=1);

namespace Fluxx\Workflow\Runtime;

use Fluxx\Workflow\Error\StepHeldException;
use Fluxx\Workflow\Step\RateLimitedStepInterface;
use Fluxx\Workflow\WorkflowStepDefinition;
use Psr\Container\ContainerInterface;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/**
 * The rate limiters a step declares, checked before it runs. A limiter of the application is consumed, once a
 * run, or once an iteration for a step in a loop. A limiter another product owns (tagged with an `owner`, as
 * Signalbox's `signalbox.<client>.<window>`) is only checked: that product counts the calls when it makes them.
 */
final readonly class StepRateLimiter
{
    /**
     * @param array<string, string|null> $owners every limiter's name, with the product that owns it, if any
     */
    public function __construct(
        private ContainerInterface $limiters,
        private array $owners = [],
    ) {
    }

    /**
     * The limiters of the step: those of its definition, or else those its handler declares.
     *
     * @return list<string>
     */
    public function limitersOf(WorkflowStepDefinition $step): array
    {
        $declared = $step->rateLimiters();
        if ([] === $declared && $step->handler() instanceof RateLimitedStepInterface) {
            $declared = $step->handler()->rateLimiters();
        }

        $names = [];
        foreach ($declared as $pattern) {
            if (str_ends_with($pattern, '*')) {
                $prefix = substr($pattern, 0, -1);
                foreach (array_keys($this->owners) as $name) {
                    if (str_starts_with($name, $prefix)) {
                        $names[] = $name;
                    }
                }
            } elseif (\array_key_exists($pattern, $this->owners)) {
                $names[] = $pattern;
            } else {
                throw new \LogicException(\sprintf('Step "%s" declares the rate limiter "%s", which is not a service tagged rate_limiter.', $step->code(), $pattern));
            }
        }

        return array_values(array_unique($names));
    }

    /**
     * Lets the step run, consuming its own limiters, or throws when one of them is reached.
     *
     * @throws StepHeldException
     */
    public function acquire(WorkflowStepDefinition $step): void
    {
        $names = $this->limitersOf($step);
        $hold = null;
        foreach ($names as $name) {
            $rate = $this->limiter($name)->create()->consume(0);
            if ($rate->getRemainingTokens() < 1) {
                $hold = $this->later($hold, $rate->getRetryAfter(), $name);
            }
        }

        foreach ($names as $name) {
            if (null !== $hold) {
                break;
            }
            if (null === ($this->owners[$name] ?? null)) {
                $rate = $this->limiter($name)->create()->consume(1);
                if (!$rate->isAccepted()) {
                    $hold = $this->later(null, $rate->getRetryAfter(), $name);
                }
            }
        }

        if (null !== $hold) {
            throw $hold;
        }
    }

    private function later(?StepHeldException $hold, \DateTimeInterface $retryAt, string $name): StepHeldException
    {
        $retryAt = \DateTimeImmutable::createFromInterface($retryAt);

        return null !== $hold && $hold->retryAt() >= $retryAt ? $hold : new StepHeldException($retryAt, \sprintf('Rate limit %s reached', $name));
    }

    private function limiter(string $name): RateLimiterFactoryInterface
    {
        $limiter = $this->limiters->get($name);
        if (!$limiter instanceof RateLimiterFactoryInterface) {
            throw new \LogicException(\sprintf('The service tagged rate_limiter "%s" is not a rate limiter factory.', $name));
        }

        return $limiter;
    }
}
