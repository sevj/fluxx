<?php

declare(strict_types=1);

namespace Fluxx\Controller;

use Fluxx\Ui\SuiteHealth;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Fluxx's health page moved to its block of the suite's general page: its checks, findings and facts are there.
 * The old address leads to it. The runtime screen, where workers and locks are handled, stays.
 */
#[Route('/health', name: 'fluxx_system_health', methods: ['GET'])]
final readonly class SystemHealthController
{
    public function __construct(
        private UrlGeneratorInterface $urls,
    ) {
    }

    public function __invoke(): RedirectResponse
    {
        return new RedirectResponse(SuiteHealth::url($this->urls), 301);
    }
}
