<?php

declare(strict_types=1);

namespace Fluxx\Ui;

/**
 * Human readable sizes: bytes under a kilobyte, then kilobytes, megabytes or gigabytes with one decimal
 * (binary multiples, as the memory peaks and payload sizes are counted).
 */
final class ByteFormatter
{
    private const UNITS = ['KB', 'MB', 'GB', 'TB'];

    public static function format(int|float|null $bytes): string
    {
        if (null === $bytes) {
            return '-';
        }

        $bytes = max(0, (int) round($bytes));

        if ($bytes < 1024) {
            return \sprintf('%d B', $bytes);
        }

        $value = (float) $bytes;
        $unit = '';

        foreach (self::UNITS as $unit) {
            $value /= 1024;

            if ($value < 1024) {
                break;
            }
        }

        return \sprintf('%s %s', number_format($value, 1, '.', ''), $unit);
    }
}
