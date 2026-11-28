<?php

declare(strict_types=1);

namespace Fluxx\Tests\Switchyard;

use Fluxx\Switchyard\FluxxSearchProvider;
use Fluxx\Tests\Fixture\FixtureWorkflow;
use Fluxx\Tests\Fixture\InMemorySuiteRunLookup;
use Fluxx\Workflow\SynchronizationRegistry;
use Fluxx\Workflow\WorkflowDefinition;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Switchyard\Kit\Navigation\Tone;
use Switchyard\Kit\Search\SearchQuery;
use Switchyard\Kit\Search\SearchResult;

final class FluxxSearchProviderTest extends TestCase
{
    use SuitePageDoubles;

    #[Test]
    public function itFindsWorkflowsByCodeOrNameExactCodeFirst(): void
    {
        $results = $this->search('catalog', new InMemorySuiteRunLookup());

        self::assertSame([
            ['Workflows', 'Catalog sync', '/fluxx_workflow_show?code=catalog', 'catalog · erp → shop', null],
            ['Workflows', 'Catalog images', '/fluxx_workflow_show?code=catalog_images', 'catalog_images · dam → shop', null],
            ['Workflows', 'Nightly export', '/fluxx_workflow_show?code=export_catalog', 'export_catalog · shop → bi', null],
        ], self::rows($results));
    }

    #[Test]
    public function itMatchesWorkflowNamesWhateverTheCase(): void
    {
        self::assertSame(['Nightly export'], array_column(self::rows($this->search('NIGHTLY', new InMemorySuiteRunLookup())), 1));
    }

    #[Test]
    public function itFindsRunsByIdOrReferenceInOneBoundedQuery(): void
    {
        $failed = self::workflowRun('3f2a9c1b00000000');
        $failed->markFailed();
        new \ReflectionProperty($failed, 'createdAt')->setValue($failed, new \DateTimeImmutable('2026-11-28 13:02'));
        $batch = self::workflowRun('77aa000000000000', 'orders_export', batchId: '3f2a');
        $batch->markCompleted();
        new \ReflectionProperty($batch, 'createdAt')->setValue($batch, new \DateTimeImmutable('2026-11-28 12:00'));
        $runs = new InMemorySuiteRunLookup(matches: [$batch, $failed]);

        $results = $this->search('3f2a', $runs, limit: 4);

        self::assertSame([
            ['Runs', 'orders_export · 77aa000000000000', '/fluxx_workflow_run_show?workflowCode=orders_export&runId=77aa000000000000', 'Completed · 2026-11-28 12:00 · batch 3f2a', Tone::Ok],
            ['Runs', 'catalog_sync · 3f2a9c1b00000000', '/fluxx_workflow_run_show?workflowCode=catalog_sync&runId=3f2a9c1b00000000', 'Failed · 2026-11-28 13:02', Tone::Bad],
        ], self::rows($results));
        self::assertSame([['findMatchingIdOrReference', ['3f2a', 4]]], $runs->calls);
    }

    #[Test]
    public function itStopsBeforeTheRunQueryOnceTheBudgetIsSpent(): void
    {
        $runs = new InMemorySuiteRunLookup(matches: [self::workflowRun('catalog0')]);
        $provider = new FluxxSearchProvider(self::registry(), $runs, self::translator(), $this->urls(), $this->viewer());

        $results = iterator_to_array($provider->search(new SearchQuery('catalog', 5, SearchQuery::now() - 1)), false);

        self::assertCount(3, $results);
        self::assertSame([], $runs->calls);
    }

    #[Test]
    public function itNeverReturnsMoreThanTheLimitPerType(): void
    {
        $runs = new InMemorySuiteRunLookup();

        self::assertCount(2, $this->search('a', $runs, limit: 2));
        self::assertSame(2, $runs->calls[0][1][1]);
    }

    #[Test]
    public function itSpeaksFrench(): void
    {
        $run = self::workflowRun('3f2a9c1b00000000', batchId: 'B-12');
        $run->markCancelled();
        new \ReflectionProperty($run, 'createdAt')->setValue($run, new \DateTimeImmutable('2026-11-28 09:15'));
        $provider = new FluxxSearchProvider(self::registry(), new InMemorySuiteRunLookup(matches: [$run]), self::translator('fr'), $this->urls(), $this->viewer());

        $rows = self::rows(iterator_to_array($provider->search(SearchQuery::within('3f2a', 5, 1000)), false));

        self::assertSame([['Exécutions', 'catalog_sync · 3f2a9c1b00000000', '/fluxx_workflow_run_show?workflowCode=catalog_sync&runId=3f2a9c1b00000000', 'Annulée · 2026-11-28 09:15 · lot B-12', Tone::Off]], $rows);
    }

    #[Test]
    public function aUserWhoCannotViewFluxxFindsNothingAndCostsNoQuery(): void
    {
        $runs = new InMemorySuiteRunLookup(matches: [self::workflowRun('catalog0')]);
        $provider = new FluxxSearchProvider(self::registry(), $runs, self::translator(), $this->urls(), $this->viewer(false));

        self::assertSame([], iterator_to_array($provider->search(SearchQuery::within('catalog', 5, 1000)), false));
        self::assertSame([], $runs->calls);
        self::assertSame('fluxx', $provider->product());
    }

    /**
     * @return list<SearchResult>
     */
    private function search(string $text, InMemorySuiteRunLookup $runs, int $limit = 5): array
    {
        $provider = new FluxxSearchProvider(self::registry(), $runs, self::translator(), $this->urls(), $this->viewer());

        return iterator_to_array($provider->search(SearchQuery::within($text, $limit, 1000)), false);
    }

    private static function registry(): SynchronizationRegistry
    {
        return new SynchronizationRegistry([
            new FixtureWorkflow(new WorkflowDefinition('export_catalog', 'Nightly export', 'shop', 'bi', [])),
            new FixtureWorkflow(new WorkflowDefinition('catalog_images', 'Catalog images', 'dam', 'shop', [])),
            new FixtureWorkflow(new WorkflowDefinition('contacts', 'Contacts', 'crm', 'shop', [])),
            new FixtureWorkflow(new WorkflowDefinition('catalog', 'Catalog sync', 'erp', 'shop', [])),
        ]);
    }

    /**
     * @param list<SearchResult> $results
     *
     * @return list<array{string, string, string, ?string, ?Tone}>
     */
    private static function rows(array $results): array
    {
        return array_map(static fn (SearchResult $result): array => [$result->type, $result->label, $result->url, $result->secondary, $result->tone], $results);
    }
}
