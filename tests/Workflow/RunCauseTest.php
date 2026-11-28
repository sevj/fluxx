<?php

declare(strict_types=1);

namespace Fluxx\Tests\Workflow;

use Fluxx\Workflow\RunCause;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Switchyard\Contracts\Correlation\CurrentCauseProviderInterface;
use Switchyard\Contracts\Reference\ObjectReference;

final class RunCauseTest extends TestCase
{
    #[Test]
    public function aRunGetsTheFirstCauseAProviderTells(): void
    {
        $causes = new RunCause([self::provider(null), self::provider('tollbooth:call:01ABC'), self::provider('other:thing:1')]);

        self::assertSame(['batch' => 'b1', 'cause' => 'tollbooth:call:01ABC'], $causes->complete(['batch' => 'b1']));
    }

    #[Test]
    public function aCauseGivenByTheCallerIsKept(): void
    {
        $causes = new RunCause([self::provider('tollbooth:call:01ABC')]);

        self::assertSame(['cause' => 'headway:execution:9'], $causes->complete(['cause' => 'headway:execution:9']));
    }

    #[Test]
    public function withoutAnyCauseTheMetadataIsLeftAsItIs(): void
    {
        self::assertSame(['a' => 1], (new RunCause([self::provider(null)]))->complete(['a' => 1]));
        self::assertSame([], (new RunCause())->complete([]));
    }

    private static function provider(?string $cause): CurrentCauseProviderInterface
    {
        return new readonly class($cause) implements CurrentCauseProviderInterface {
            public function __construct(private ?string $cause)
            {
            }

            public function currentCause(): ?ObjectReference
            {
                return null === $this->cause ? null : ObjectReference::fromString($this->cause);
            }
        };
    }
}
