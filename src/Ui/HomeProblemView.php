<?php

declare(strict_types=1);

namespace Fluxx\Ui;

/**
 * One thing the home page names when Fluxx is not fine: a workflow whose last run failed, or a health check.
 */
final readonly class HomeProblemView
{
    public function __construct(
        private string $label,
        private ?string $detail,
        private \DateTimeImmutable $at,
        private string $url,
    ) {
    }

    public function label(): string
    {
        return $this->label;
    }

    public function detail(): ?string
    {
        return $this->detail;
    }

    public function at(): \DateTimeImmutable
    {
        return $this->at;
    }

    public function url(): string
    {
        return $this->url;
    }
}
