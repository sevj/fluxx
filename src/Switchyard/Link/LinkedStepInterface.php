<?php

declare(strict_types=1);

namespace Fluxx\Switchyard\Link;

use Switchyard\Contracts\Link\LinkEnd;
use Switchyard\Contracts\Link\LinkKind;

/**
 * A step that knows the exchange it makes: reading a Tollbooth source, calling a partner through a Signalbox
 * client, dropping a file through a Signalbox file channel. Every workflow that uses it declares the link,
 * without running anything.
 *
 * @experimental like switchyard-contracts' Link
 */
interface LinkedStepInterface
{
    /**
     * @return iterable<array{LinkEnd, LinkKind}> what the step reaches, and how
     */
    public function linkTargets(): iterable;
}
