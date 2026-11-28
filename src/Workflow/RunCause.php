<?php

declare(strict_types=1);

namespace Fluxx\Workflow;

use Switchyard\Contracts\Correlation\CurrentCauseProviderInterface;

/**
 * Records on a new run what caused it, when the caller did not say: the Switchyard products that serve
 * outside work (Tollbooth's API call) tell it through switchyard-contracts' CurrentCauseProviderInterface.
 * Without switchyard-contracts, or outside such work, the metadata is left as it is.
 *
 * @internal
 */
final readonly class RunCause
{
    /**
     * @param iterable<object> $providers services tagged switchyard.cause_provider
     */
    public function __construct(private iterable $providers = [])
    {
    }

    /**
     * @param array<string, mixed> $metadata
     *
     * @return array<string, mixed>
     */
    public function complete(array $metadata): array
    {
        if (isset($metadata['cause']) && '' !== $metadata['cause']) {
            return $metadata;
        }

        foreach ($this->providers as $provider) {
            if (!$provider instanceof CurrentCauseProviderInterface) {
                continue;
            }

            $cause = $provider->currentCause();

            if (null !== $cause) {
                return [...$metadata, 'cause' => (string) $cause];
            }
        }

        return $metadata;
    }
}
