<?php

declare(strict_types=1);

namespace Fluxx\Tests\Runtime;

use Fluxx\Runtime\RateLimiter\RateLimiterKeysInterface;
use Fluxx\Runtime\RateLimiter\RateLimiterSnapshotProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\RateLimiter\CompoundRateLimiterFactory;
use Symfony\Component\RateLimiter\LimiterInterface;
use Symfony\Component\RateLimiter\RateLimit;
use Symfony\Component\RateLimiter\RateLimiterFactory;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\RateLimiter\Reservation;
use Symfony\Component\RateLimiter\Storage\InMemoryStorage;

final class RateLimiterSnapshotProviderTest extends TestCase
{
    private const REFRESHED_AT = '2026-10-17 12:00:00';

    #[Test]
    public function itReportsAvailabilityOfEveryLimiterSortedByName(): void
    {
        $refreshedAt = new \DateTimeImmutable(self::REFRESHED_AT);
        $provider = new RateLimiterSnapshotProvider([
            'second_limiter' => new FakeRateLimiterFactory(
                new FakeLimiter(new RateLimit(37, $refreshedAt->modify('+40 seconds'), true, 100))
            ),
            'first_limiter' => new FakeRateLimiterFactory(
                new FakeLimiter(new RateLimit(35500, $refreshedAt->modify('+1 hour'), true, 36000))
            ),
        ]);

        $snapshot = $provider->snapshot($refreshedAt);

        self::assertTrue($snapshot['ok']);
        self::assertNull($snapshot['error']);
        self::assertSame(['first_limiter', 'second_limiter'], array_column($snapshot['limiters'], 'name'));

        $first = $snapshot['limiters'][0];
        self::assertSame(36000, $first['limit']);
        self::assertSame(35500, $first['remaining']);
        self::assertSame(1, $first['usedPercent']);
        self::assertTrue($first['accepted']);
        self::assertSame('2026-10-17T13:00:00+00:00', $first['retryAfterAt']);
        self::assertSame(3600000, $first['retryAfterMs']);

        $second = $snapshot['limiters'][1];
        self::assertSame(100, $second['limit']);
        self::assertSame(37, $second['remaining']);
        self::assertSame(63, $second['usedPercent']);
        self::assertSame(40000, $second['retryAfterMs']);
    }

    #[Test]
    public function itExhaustedLimiterReportsNotAcceptedAndFullUsage(): void
    {
        $refreshedAt = new \DateTimeImmutable(self::REFRESHED_AT);
        $provider = new RateLimiterSnapshotProvider([
            'warcraftlog_api_global' => new FakeRateLimiterFactory(
                new FakeLimiter(new RateLimit(0, $refreshedAt->modify('+11 minutes'), false, 1500))
            ),
        ]);

        $snapshot = $provider->snapshot($refreshedAt);

        $row = $snapshot['limiters'][0];
        self::assertFalse($row['accepted']);
        self::assertSame(0, $row['remaining']);
        self::assertSame(100, $row['usedPercent']);
        self::assertSame(660000, $row['retryAfterMs']);
    }

    #[Test]
    public function itKeepsTheSnapshotOkWhenASingleLimiterFails(): void
    {
        $refreshedAt = new \DateTimeImmutable(self::REFRESHED_AT);
        $provider = new RateLimiterSnapshotProvider([
            'broken' => new ThrowingRateLimiterFactory(),
            'healthy' => new FakeRateLimiterFactory(
                new FakeLimiter(new RateLimit(5, $refreshedAt->modify('+2 seconds'), true, 10))
            ),
        ]);

        $snapshot = $provider->snapshot($refreshedAt);

        self::assertTrue($snapshot['ok']);

        $broken = $snapshot['limiters'][0];
        self::assertSame('broken', $broken['name']);
        self::assertFalse($broken['ok']);
        self::assertNotSame('', $broken['error']);
        self::assertNull($broken['remaining']);

        $healthy = $snapshot['limiters'][1];
        self::assertTrue($healthy['ok']);
        self::assertSame(5, $healthy['remaining']);
    }

    #[Test]
    public function itOmitsCompoundLimitersWhoseStateLivesInTheirChildren(): void
    {
        $refreshedAt = new \DateTimeImmutable(self::REFRESHED_AT);
        $provider = new RateLimiterSnapshotProvider([
            'battlenet_api_compound' => new CompoundRateLimiterFactory([
                'perHour' => new FakeRateLimiterFactory(
                    new FakeLimiter(new RateLimit(35000, $refreshedAt->modify('+40 minutes'), true, 36000))
                ),
                'perSecond' => new FakeRateLimiterFactory(
                    new FakeLimiter(new RateLimit(0, $refreshedAt->modify('+3 seconds'), false, 100))
                ),
            ]),
            'warcraftlog_api_global' => new FakeRateLimiterFactory(
                new FakeLimiter(new RateLimit(1500, $refreshedAt->modify('+1 hour'), true, 1500))
            ),
        ]);

        $snapshot = $provider->snapshot($refreshedAt);

        self::assertSame(['warcraftlog_api_global'], array_column($snapshot['limiters'], 'name'));
    }

    #[Test]
    public function itReadsTheCounterOfEachDeclaredKey(): void
    {
        $factory = new RateLimiterFactory(['id' => 'crm', 'policy' => 'fixed_window', 'limit' => 100, 'interval' => '1 hour'], new InMemoryStorage());
        $factory->create('customer_1')->consume(30);
        $factory->create('2')->consume(5);
        $provider = new RateLimiterSnapshotProvider(['crm' => $factory, 'other' => $factory], [
            new FakeKeys('crm', ['customer_1' => 'Zeta', '2' => 'Acme']),
            new FakeKeys('unknown', ['x' => 'X']),
        ]);

        $rows = $provider->snapshot(new \DateTimeImmutable())['limiters'];

        self::assertSame([['crm', 'Acme', 95], ['crm', 'Zeta', 70], ['other', null, 100]], array_map(static fn (array $row): array => [$row['name'], $row['label'], $row['remaining']], $rows));
        self::assertNotNull($rows[1]['resetMs']);
    }

    #[Test]
    public function itShowsTheKeylessCounterWhenNoKeyIsGiven(): void
    {
        $limiter = new FakeRateLimiterFactory(new FakeLimiter(new RateLimit(5, new \DateTimeImmutable(), true, 10)));

        $rows = (new RateLimiterSnapshotProvider(['crm' => $limiter], [new FakeKeys('crm', [])]))->snapshot(new \DateTimeImmutable())['limiters'];

        self::assertSame([['crm', null]], array_map(static fn (array $row): array => [$row['name'], $row['label']], $rows));
    }

    #[Test]
    public function itKeepsTheOtherLimitersWhenTheKeysCannotBeRead(): void
    {
        $limiter = new FakeRateLimiterFactory(new FakeLimiter(new RateLimit(5, new \DateTimeImmutable(), true, 10)));
        $broken = new class implements RateLimiterKeysInterface {
            public function limiter(): string
            {
                return 'crm';
            }

            public function keys(): iterable
            {
                throw new \RuntimeException('no database');
            }
        };

        $snapshot = (new RateLimiterSnapshotProvider(['crm' => $limiter, 'other' => $limiter], [$broken]))->snapshot(new \DateTimeImmutable());

        self::assertTrue($snapshot['ok']);
        self::assertSame([['crm', 'no database'], ['other', null]], array_map(static fn (array $row): array => [$row['name'], $row['error']], $snapshot['limiters']));
    }

    #[Test]
    public function itReturnsAnEmptySnapshotWithoutAnyRegisteredLimiter(): void
    {
        $provider = new RateLimiterSnapshotProvider([]);

        $snapshot = $provider->snapshot(new \DateTimeImmutable(self::REFRESHED_AT));

        self::assertTrue($snapshot['ok']);
        self::assertSame([], $snapshot['limiters']);
    }
}

final readonly class FakeKeys implements RateLimiterKeysInterface
{
    /**
     * @param array<string|int, string> $keys
     */
    public function __construct(private string $limiter, private array $keys)
    {
    }

    public function limiter(): string
    {
        return $this->limiter;
    }

    public function keys(): iterable
    {
        return $this->keys;
    }
}

final class FakeRateLimiterFactory implements RateLimiterFactoryInterface
{
    public function __construct(private FakeLimiter $limiter)
    {
    }

    public function create(?string $key = null): LimiterInterface
    {
        return $this->limiter;
    }
}

final class ThrowingRateLimiterFactory implements RateLimiterFactoryInterface
{
    public function create(?string $key = null): LimiterInterface
    {
        throw new \RuntimeException('storage backend is unreachable');
    }
}

final class FakeLimiter implements LimiterInterface
{
    public function __construct(private RateLimit $rateLimit)
    {
    }

    public function reserve(int $tokens = 1, ?float $maxTime = null): Reservation
    {
        throw new \LogicException('Reservation is not part of this fake.');
    }

    public function consume(int $tokens = 1): RateLimit
    {
        return $this->rateLimit;
    }

    public function reset(): void
    {
    }
}
