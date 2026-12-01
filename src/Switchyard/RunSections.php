<?php

declare(strict_types=1);

namespace Fluxx\Switchyard;

use Fluxx\Ui\RunSectionsInterface;
use Psr\Log\LoggerInterface;
use Switchyard\Contracts\Correlation\ObjectSection;
use Switchyard\Contracts\Correlation\ObjectSectionProviderInterface;
use Switchyard\Contracts\Reference\ObjectReference;

/**
 * What the other Switchyard products show on a run's page, each as a tab: Signalbox's partner calls. A product
 * that fails is left out of the page and logged.
 *
 * @internal
 */
final readonly class RunSections implements RunSectionsInterface
{
    /**
     * @param iterable<object> $providers services tagged switchyard.object_section_provider
     */
    public function __construct(
        private iterable $providers = [],
        private ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @return array<string, ObjectSection> by product, in the providers' order
     */
    public function forRun(string $runId): array
    {
        $run = new ObjectReference('fluxx', 'run', $runId);
        $sections = [];
        foreach ($this->providers as $provider) {
            if (!$provider instanceof ObjectSectionProviderInterface || 'fluxx' === $provider->product()) {
                continue;
            }
            try {
                $section = $provider->section($run);
            } catch (\Throwable $exception) {
                $this->logger?->error('The {product} section of run {run} failed: {message}', ['product' => $provider->product(), 'run' => $runId, 'message' => $exception->getMessage(), 'exception' => $exception]);

                continue;
            }
            if (null !== $section && 1 === preg_match('/^[a-z][a-z0-9_]*$/', $provider->product())) {
                $sections[$provider->product()] ??= $section;
            }
        }

        return $sections;
    }
}
