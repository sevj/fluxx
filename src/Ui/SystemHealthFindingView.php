<?php

declare(strict_types=1);

namespace Fluxx\Ui;

use Symfony\Contracts\Translation\TranslatableInterface;

final readonly class SystemHealthFindingView
{
    public function __construct(
        private string $state,
        private string|TranslatableInterface $title,
        private string|TranslatableInterface $message,
    ) {
    }

    public function state(): string
    {
        return $this->state;
    }

    public function title(): string|TranslatableInterface
    {
        return $this->title;
    }

    public function message(): string|TranslatableInterface
    {
        return $this->message;
    }
}
