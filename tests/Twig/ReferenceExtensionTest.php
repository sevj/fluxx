<?php

declare(strict_types=1);

namespace Fluxx\Tests\Twig;

use Fluxx\Twig\ReferenceExtension;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Switchyard\Contracts\Reference\ObjectReference;
use Switchyard\Contracts\Reference\ObjectReferenceResolverInterface;
use Switchyard\Contracts\Reference\ResolvedReference;

final class ReferenceExtensionTest extends TestCase
{
    #[Test]
    public function aReferenceSomeProductKnowsBecomesALink(): void
    {
        $headway = new class implements ObjectReferenceResolverInterface {
            public function resolve(ObjectReference $reference): ?ResolvedReference
            {
                return 'headway' === $reference->product ? new ResolvedReference($reference, '/switchyard/headway/executions/'.$reference->id, 'catalog_sync_2min · 14:06') : null;
            }
        };
        $extension = new ReferenceExtension([$headway]);

        self::assertSame(['label' => 'catalog_sync_2min · 14:06', 'url' => '/switchyard/headway/executions/01JDZ3V8'], $extension->link('headway:execution:01JDZ3V8'));
        self::assertSame(['label' => 'signalbox:call:9', 'url' => null], $extension->link('signalbox:call:9'));
        self::assertSame(['label' => 'not a reference', 'url' => null], $extension->link('not a reference'));
    }
}
