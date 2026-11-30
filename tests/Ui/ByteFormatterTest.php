<?php

declare(strict_types=1);

namespace Fluxx\Tests\Ui;

use Fluxx\Ui\ByteFormatter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ByteFormatterTest extends TestCase
{
    /**
     * @return iterable<string, array{int|float|null, string}>
     */
    public static function sizes(): iterable
    {
        yield 'unknown' => [null, '-'];
        yield 'zero' => [0, '0 B'];
        yield 'bytes' => [842, '842 B'];
        yield 'one kilobyte' => [1024, '1.0 KB'];
        yield 'kilobytes' => [15_360, '15.0 KB'];
        yield 'megabytes' => [8_388_608, '8.0 MB'];
        yield 'float input' => [1_572_864.4, '1.5 MB'];
        yield 'gigabytes' => [3 * 1024 ** 3, '3.0 GB'];
    }

    #[DataProvider('sizes')]
    public function testFormat(int|float|null $bytes, string $expected): void
    {
        self::assertSame($expected, ByteFormatter::format($bytes));
    }
}
