<?php

declare(strict_types=1);

namespace Fluxx\Workflow\Loop;

enum LoopOutcome: string
{
    case Running = 'running';
    case Completed = 'completed';
    /** An iteration failed and no step of the loop is active any more. */
    case Failed = 'failed';
    /** The driver asked for another iteration past the loop's max iterations. */
    case MaxIterationsExceeded = 'max_iterations_exceeded';
}
