<?php

declare(strict_types=1);

namespace Fluxx\Twig;

use Fluxx\Ui\ByteFormatter;
use Fluxx\Ui\DurationFormatter;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * Durations and sizes as the screens show them (fluxx_duration, fluxx_bytes).
 */
final class DurationExtension extends AbstractExtension
{
    public function getFilters(): array
    {
        return [
            new TwigFilter('fluxx_duration', [DurationFormatter::class, 'format']),
            new TwigFilter('fluxx_bytes', [ByteFormatter::class, 'format']),
        ];
    }
}
