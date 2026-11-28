<?php

declare(strict_types=1);

namespace Fluxx\Twig;

use Switchyard\Contracts\Reference\ObjectReference;
use Switchyard\Contracts\Reference\ObjectReferenceResolverInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Turns a reference to another Switchyard product's object ("headway:execution:01J…") into a link, through
 * the resolvers the installed products register. Without switchyard-contracts, or when no product knows
 * the reference, it stays plain text.
 */
final class ReferenceExtension extends AbstractExtension
{
    /**
     * @param iterable<object> $resolvers
     */
    public function __construct(
        #[AutowireIterator('switchyard.reference_resolver')]
        private readonly iterable $resolvers = [],
    ) {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('fluxx_reference_link', $this->link(...)),
        ];
    }

    /**
     * @return array{label: string, url: ?string}
     */
    public function link(string $reference): array
    {
        if (!class_exists(ObjectReference::class)) {
            return ['label' => $reference, 'url' => null];
        }

        try {
            $parsed = ObjectReference::fromString($reference);
        } catch (\InvalidArgumentException) {
            return ['label' => $reference, 'url' => null];
        }

        foreach ($this->resolvers as $resolver) {
            if ($resolver instanceof ObjectReferenceResolverInterface && null !== $resolved = $resolver->resolve($parsed)) {
                return ['label' => $resolved->label, 'url' => $resolved->url];
            }
        }

        return ['label' => $reference, 'url' => null];
    }
}
