<?php

declare(strict_types=1);

namespace Fluxx\Switchyard;

use Fluxx\Ui\FluxxVersion;
use Switchyard\Kit\Product\ProductInterface;

/**
 * Fluxx as a product of the Switchyard back office: registered only when switchyard-kit is installed,
 * so the suite bar of the other products lists Fluxx in its launcher.
 */
final readonly class FluxxProduct implements ProductInterface
{
    public function __construct(private FluxxVersion $version)
    {
    }

    public function id(): string
    {
        return 'fluxx';
    }

    public function name(): string
    {
        return 'Fluxx';
    }

    public function version(): string
    {
        return $this->version->current();
    }

    public function homeRoute(): string
    {
        return 'fluxx_home';
    }

    public function mark(): string
    {
        return '@Fluxx/switchyard/_mark.html.twig';
    }

    public function tagline(): ?string
    {
        return null;
    }
}
