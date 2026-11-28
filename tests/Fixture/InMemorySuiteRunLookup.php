<?php

declare(strict_types=1);

namespace Fluxx\Tests\Fixture;

use Fluxx\Entity\WorkflowRun;
use Fluxx\Repository\SuiteRunLookupInterface;

/**
 * Answers the suite queries with what the test gave it, and records each call with its arguments.
 */
final class InMemorySuiteRunLookup implements SuiteRunLookupInterface
{
    /** @var list<array{string, list<mixed>}> */
    public array $calls = [];

    /**
     * @param list<WorkflowRun> $failures
     * @param list<WorkflowRun> $outcomes
     * @param list<WorkflowRun> $relaunches
     * @param list<WorkflowRun> $matches
     */
    public function __construct(
        public int $runsToday = 0,
        public int $failedToday = 0,
        public int $active = 0,
        public array $failures = [],
        public array $outcomes = [],
        public array $relaunches = [],
        public array $matches = [],
    ) {
    }

    public function countCreatedSince(\DateTimeImmutable $since): array
    {
        $this->calls[] = ['countCreatedSince', [$since]];

        return ['runs' => $this->runsToday, 'failed' => $this->failedToday];
    }

    public function countActive(): int
    {
        $this->calls[] = ['countActive', []];

        return $this->active;
    }

    public function findLatestFailures(\DateTimeImmutable $since, int $limit): array
    {
        $this->calls[] = ['findLatestFailures', [$since, $limit]];

        return \array_slice($this->failures, 0, $limit);
    }

    public function findLatestOutcomes(\DateTimeImmutable $since, int $limit): array
    {
        $this->calls[] = ['findLatestOutcomes', [$since, $limit]];

        return \array_slice($this->outcomes, 0, $limit);
    }

    public function findLatestRelaunches(\DateTimeImmutable $since, int $limit): array
    {
        $this->calls[] = ['findLatestRelaunches', [$since, $limit]];

        return \array_slice($this->relaunches, 0, $limit);
    }

    public function findMatchingIdOrReference(string $text, int $limit): array
    {
        $this->calls[] = ['findMatchingIdOrReference', [$text, $limit]];

        return \array_slice($this->matches, 0, $limit);
    }

    /**
     * @return list<string>
     */
    public function calledMethods(): array
    {
        return array_map(static fn (array $call): string => $call[0], $this->calls);
    }
}
