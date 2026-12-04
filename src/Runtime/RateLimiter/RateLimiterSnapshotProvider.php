<?php

declare(strict_types=1);

namespace Fluxx\Runtime\RateLimiter;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\RateLimiter\CompoundRateLimiterFactory;
use Symfony\Component\RateLimiter\Policy\Window;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\RateLimiter\Storage\StorageInterface;

/**
 * @phpstan-type LimiterRow array{name: string, label: string|null, ok: bool, error: string|null, limit: int|null, remaining: int|null, usedPercent: int|null, accepted: bool|null, retryAfterAt: string|null, retryAfterMs: int|null, resetAt: string|null, resetMs: int|null}
 */
final readonly class RateLimiterSnapshotProvider
{
    public function __construct(
        /** @var iterable<string, RateLimiterFactoryInterface> */
        #[AutowireIterator(tag: 'rate_limiter', indexAttribute: 'name')]
        private iterable $limiters,
        /** @var iterable<RateLimiterKeysInterface> */
        #[AutowireIterator(tag: 'fluxx.rate_limiter_keys')]
        private iterable $keys = [],
    ) {
    }

    /**
     * @return array{ok: bool, error: string|null, limiters: list<LimiterRow>}
     */
    public function snapshot(\DateTimeImmutable $refreshedAt): array
    {
        try {
            $rows = [];

            foreach ($this->limiters as $name => $limiterFactory) {
                if ($limiterFactory instanceof CompoundRateLimiterFactory) {
                    continue;
                }

                try {
                    $keys = $this->keysOf($name);
                } catch (\Throwable $exception) {
                    $rows[] = $this->failedRow($name, null, $exception);

                    continue;
                }

                foreach ([] === $keys ? [[null, null]] : $keys as [$key, $label]) {
                    $rows[] = $this->buildRow($name, $limiterFactory, $refreshedAt, $key, $label);
                }
            }

            usort($rows, static fn (array $left, array $right): int => strcasecmp($left['name'], $right['name']) ?: strnatcasecmp($left['label'] ?? '', $right['label'] ?? ''));

            return ['ok' => true, 'error' => null, 'limiters' => $rows];
        } catch (\Throwable $exception) {
            return ['ok' => false, 'error' => $exception->getMessage(), 'limiters' => []];
        }
    }

    /**
     * @return list<array{string, string}> each key the host declares for the limiter, with its label
     */
    private function keysOf(string $name): array
    {
        $keys = [];
        foreach ($this->keys as $provider) {
            if ($provider->limiter() !== $name) {
                continue;
            }
            foreach ($provider->keys() as $key => $label) {
                $keys[] = [(string) $key, $label];
            }
        }

        return $keys;
    }

    /**
     * @return LimiterRow
     */
    private function buildRow(string $name, RateLimiterFactoryInterface $limiterFactory, \DateTimeImmutable $refreshedAt, ?string $key, ?string $label): array
    {
        try {
            $rateLimit = $limiterFactory->create($key)->consume(0);
            $retryAfter = $rateLimit->getRetryAfter();
            $limit = $rateLimit->getLimit();
            $remaining = max($rateLimit->getRemainingTokens(), 0);
            $usedPercent = $limit > 0 ? (int) round((($limit - $remaining) / $limit) * 100) : null;
            $resetInSeconds = $this->resetInSeconds($name.'-'.$key, $limiterFactory, $limit, $refreshedAt);

            return [
                'name' => $name,
                'label' => $label,
                'ok' => true,
                'error' => null,
                'limit' => $limit,
                'remaining' => $remaining,
                'usedPercent' => $usedPercent,
                'accepted' => $rateLimit->isAccepted(),
                'retryAfterAt' => $retryAfter->format(\DATE_ATOM),
                'retryAfterMs' => max(0, ((int) $retryAfter->format('Uv')) - ((int) $refreshedAt->format('Uv'))),
                'resetAt' => null !== $resetInSeconds ? $refreshedAt->modify(\sprintf('+%d seconds', $resetInSeconds))->format(\DATE_ATOM) : null,
                'resetMs' => null !== $resetInSeconds ? $resetInSeconds * 1000 : null,
            ];
        } catch (\Throwable $exception) {
            return $this->failedRow($name, $label, $exception);
        }
    }

    /**
     * @return LimiterRow
     */
    private function failedRow(string $name, ?string $label, \Throwable $exception): array
    {
        return [
            'name' => $name,
            'label' => $label,
            'ok' => false,
            'error' => $exception->getMessage(),
            'limit' => null,
            'remaining' => null,
            'usedPercent' => null,
            'accepted' => null,
            'retryAfterAt' => null,
            'retryAfterMs' => null,
            'resetAt' => null,
            'resetMs' => null,
        ];
    }

    private function resetInSeconds(string $bucket, RateLimiterFactoryInterface $limiterFactory, int $limit, \DateTimeImmutable $refreshedAt): ?int
    {
        $storage = $this->storageOf($limiterFactory);

        if (null === $storage || $limit < 1) {
            return null;
        }

        $window = $storage->fetch($bucket);

        if (!$window instanceof Window || $window->getHitCount() < 1) {
            return null;
        }

        $seconds = $window->calculateTimeForTokens($limit, (float) $refreshedAt->format('U.u'));

        return $seconds > 0 ? $seconds : null;
    }

    private function storageOf(RateLimiterFactoryInterface $limiterFactory): ?StorageInterface
    {
        if (!$limiterFactory instanceof RateLimiterFactory) {
            return null;
        }

        try {
            $storage = (new \ReflectionProperty(RateLimiterFactory::class, 'storage'))->getValue($limiterFactory);
        } catch (\ReflectionException) {
            return null;
        }

        return $storage instanceof StorageInterface ? $storage : null;
    }
}
