<?php

declare(strict_types=1);

namespace Fluxx\Tests\Ui;

use Fluxx\Ui\SystemHealthFactView;
use Fluxx\Ui\SystemHealthView;
use PHPUnit\Framework\TestCase;

final class SystemHealthViewTest extends TestCase
{
    public function testEachFactIsWorkedOutWhenShownAndOnce(): void
    {
        $reads = [];
        $fact = static function (string $key, string $value) use (&$reads): \Closure {
            return static function () use (&$reads, $key, $value): SystemHealthFactView {
                $reads[] = $key;

                return new SystemHealthFactView($key, $value);
            };
        };
        $health = new SystemHealthView(
            ok: true,
            overallState: 'ok',
            refreshedAt: new \DateTimeImmutable(),
            summary: [],
            facts: [
                'system_health.fact_db_size' => $fact('system_health.fact_db_size', '12 MB'),
                'system_health.fact_migrations' => $fact('system_health.fact_migrations', 'Up to date'),
            ],
            metrics: [],
            checks: [],
            findings: [],
            workers: [],
            activeLocks: [],
        );

        self::assertSame([], $health->checks());
        self::assertSame([], $reads, 'The checks alone, as the alert signals read them, cost no fact.');

        $left = $health->factsWithout(['system_health.fact_db_size']);
        self::assertSame(['Up to date'], array_map(static fn (SystemHealthFactView $view): string => $view->value(), $left));
        self::assertSame(['system_health.fact_migrations'], $reads, 'A fact left out is never worked out.');

        self::assertSame(['12 MB', 'Up to date'], array_map(static fn (SystemHealthFactView $view): string => $view->value(), $health->facts()));
        $health->facts();
        self::assertSame(['system_health.fact_migrations', 'system_health.fact_db_size'], $reads);
    }
}
