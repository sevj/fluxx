<?php

declare(strict_types=1);

namespace Fluxx\Switchyard\Link;

use Fluxx\Entity\Enum\WorkflowRunStatus;
use Fluxx\Repository\RunStartsInterface;
use Switchyard\Contracts\Link\Link;
use Switchyard\Contracts\Link\LinkActivity;
use Switchyard\Contracts\Link\LinkActivityProviderInterface;
use Switchyard\Contracts\Link\LinkEnd;
use Switchyard\Contracts\Link\LinkKind;

/**
 * What started Fluxx's runs, as link activity: a run whose cause is another product's object (a Tollbooth reception
 * a host handler started it from) counts on the `starts` link from that object to its workflow, which the suite
 * brings back to the declared end (the source). A run Headway started is counted by Headway, on its `schedules`
 * link; a product that watches the same traffic is counted once (switchyard-kit 1.6.1).
 *
 * @internal
 */
final readonly class FluxxRunStarts implements LinkActivityProviderInterface
{
    /** The runs read at most for a window: the latest. */
    public const int RUNS = 5000;

    public function __construct(private RunStartsInterface $runs)
    {
    }

    public function activity(\DateTimeImmutable $since): iterable
    {
        /** @var array<string, array{link: Link, count: int, failed: int, lastAt: ?\DateTimeImmutable, lastFailedAt: ?\DateTimeImmutable}> $seen */
        $seen = [];
        foreach ($this->runs->findCreatedSince($since, self::RUNS) as $run) {
            $cause = $run->cause();
            if (null === $cause || 'headway' === $run->trigger() || str_starts_with($cause, FluxxLinks::PRODUCT.':')) {
                continue;
            }
            try {
                $link = new Link(LinkEnd::fromString($cause), LinkEnd::fromString(FluxxLinks::PRODUCT.':workflow:'.$run->workflowName()), LinkKind::Starts, FluxxLinks::PRODUCT);
            } catch (\InvalidArgumentException) {
                continue;
            }
            $failed = \in_array($run->status(), [WorkflowRunStatus::Failed, WorkflowRunStatus::PartiallyFailed], true);
            $key = $link->key();
            $entry = $seen[$key] ?? ['link' => $link, 'count' => 0, 'failed' => 0, 'lastAt' => null, 'lastFailedAt' => null];
            ++$entry['count'];
            $entry['lastAt'] = max($entry['lastAt'] ?? $run->createdAt(), $run->createdAt());
            if ($failed) {
                ++$entry['failed'];
                $entry['lastFailedAt'] = max($entry['lastFailedAt'] ?? $run->createdAt(), $run->createdAt());
            }
            $seen[$key] = $entry;
        }

        foreach ($seen as $entry) {
            yield new LinkActivity($entry['link'], $entry['count'], $entry['failed'], $entry['lastAt'], $entry['lastFailedAt']);
        }
    }
}
