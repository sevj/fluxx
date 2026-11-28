<?php

declare(strict_types=1);

namespace Fluxx\Repository;

use Fluxx\Entity\WorkflowRun;

/**
 * The bounded run queries behind Fluxx's card, activity and search on the Switchyard suite pages.
 * Every query runs once per call, with a LIMIT.
 */
interface SuiteRunLookupInterface
{
    /**
     * Runs created since the given instant, and how many of them failed or partially failed.
     *
     * @return array{runs: int, failed: int}
     */
    public function countCreatedSince(\DateTimeImmutable $since): array;

    /**
     * Runs pending, relaunched, retrying, waiting or running.
     */
    public function countActive(): int;

    /**
     * Failed and partially failed runs finished since the given instant, latest first.
     *
     * @return list<WorkflowRun>
     */
    public function findLatestFailures(\DateTimeImmutable $since, int $limit): array;

    /**
     * Runs that ended failed, partially failed, completed with warnings or cancelled since the
     * given instant, latest finished first.
     *
     * @return list<WorkflowRun>
     */
    public function findLatestOutcomes(\DateTimeImmutable $since, int $limit): array;

    /**
     * Runs started by relaunching another run since the given instant, latest first.
     *
     * @return list<WorkflowRun>
     */
    public function findLatestRelaunches(\DateTimeImmutable $since, int $limit): array;

    /**
     * Runs whose id starts with the given text, or whose batch reference is or starts with it;
     * exact matches first, then the latest.
     *
     * @return list<WorkflowRun>
     */
    public function findMatchingIdOrReference(string $text, int $limit): array;
}
