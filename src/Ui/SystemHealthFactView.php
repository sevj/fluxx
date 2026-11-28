<?php

declare(strict_types=1);

namespace Fluxx\Ui;

use Symfony\Component\Translation\TranslatableMessage;

/**
 * One line of the health page's facts. The value is the raw one sent to the Fluxx Observer; when it is
 * worded (OPcache's state, the disk's free space), the page shows its translated wording instead.
 */
final readonly class SystemHealthFactView
{
    public function __construct(
        private string $labelKey,
        private string $value,
        private string $tone = 'default',
        private ?TranslatableMessage $wording = null,
    ) {
    }

    public function labelKey(): string
    {
        return $this->labelKey;
    }

    public function value(): string
    {
        return $this->value;
    }

    public function tone(): string
    {
        return $this->tone;
    }

    public function wording(): ?TranslatableMessage
    {
        return $this->wording;
    }
}
