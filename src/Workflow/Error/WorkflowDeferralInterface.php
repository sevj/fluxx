<?php

declare(strict_types=1);

namespace Fluxx\Workflow\Error;

interface WorkflowDeferralInterface
{
    public function deferredUntil(): \DateTimeImmutable;
}
