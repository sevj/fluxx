<?php

declare(strict_types=1);

namespace Fluxx\Tests\Switchyard;

use Fluxx\Entity\Enum\WorkflowRunStatus;
use Fluxx\Switchyard\RunStatusTone;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Switchyard\Kit\Navigation\Tone;

final class RunStatusToneTest extends TestCase
{
    #[Test]
    public function everyRunStatusHasTheToneOfItsBadge(): void
    {
        $tones = [];

        foreach (WorkflowRunStatus::cases() as $status) {
            $tones[$status->value] = RunStatusTone::of($status);
        }

        self::assertSame([
            'pending' => Tone::Neutral,
            'relaunched' => Tone::Info,
            'retrying' => Tone::Warning,
            'waiting' => Tone::Waiting,
            'running' => Tone::Running,
            'cancelled' => Tone::Off,
            'completed' => Tone::Ok,
            'completed_with_warnings' => Tone::Ok,
            'failed' => Tone::Bad,
            'partially_failed' => Tone::Bad,
            'payloads_pruned' => Tone::Off,
        ], $tones);
    }
}
