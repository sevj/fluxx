<?php

declare(strict_types=1);

namespace Fluxx\Tests\Workflow;

use Fluxx\Workflow\SynchronousFluxxEngine;
use Fluxx\Workflow\SynchronousFluxxEngineInterface;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class SynchronousFluxxEngineInterfaceTest extends TestCase
{
    #[Test]
    public function synchronousEngineImplementsInterface(): void
    {
        self::assertContains(
            SynchronousFluxxEngineInterface::class,
            class_implements(SynchronousFluxxEngine::class) ?: [],
        );
    }
}
