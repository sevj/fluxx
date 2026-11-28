<?php

declare(strict_types=1);

namespace Fluxx\Switchyard;

use Fluxx\Repository\SuiteRunLookupInterface;
use Fluxx\Workflow\SynchronizationRegistry;
use Fluxx\Workflow\WorkflowDefinition;
use Switchyard\Kit\Search\SearchProviderInterface;
use Switchyard\Kit\Search\SearchQuery;
use Switchyard\Kit\Search\SearchResult;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Fluxx's results in the suite search (switchyard-kit, Ctrl K): workflows by name or code, read
 * from the registry without a query, then runs by id prefix or batch reference, in one bounded
 * query when the time budget allows. Every result needs FLUXX_VIEW, which opens both screens.
 */
final readonly class FluxxSearchProvider implements SearchProviderInterface
{
    public function __construct(
        private SynchronizationRegistry $workflows,
        private SuiteRunLookupInterface $runs,
        private TranslatorInterface $translator,
        private UrlGeneratorInterface $urls,
        private AuthorizationCheckerInterface $authorization,
    ) {
    }

    public function product(): string
    {
        return 'fluxx';
    }

    public function search(SearchQuery $query): iterable
    {
        $text = trim($query->text);

        if ('' === $text || $query->limit < 1 || !$this->authorization->isGranted('FLUXX_VIEW')) {
            return;
        }

        $type = $this->translator->trans('switchyard.search.workflows', [], 'fluxx');

        foreach ($this->matchingWorkflows($text, $query->limit) as $definition) {
            yield new SearchResult(
                $type,
                $definition->name(),
                $this->urls->generate('fluxx_workflow_show', ['code' => $definition->code()]),
                $this->translator->trans('switchyard.search.workflow_secondary', [
                    '%code%' => $definition->code(),
                    '%source%' => $definition->sourceSystem(),
                    '%target%' => $definition->targetSystem(),
                ], 'fluxx'),
            );
        }

        if ($query->expired()) {
            return;
        }

        $type = $this->translator->trans('switchyard.search.runs', [], 'fluxx');

        foreach ($this->runs->findMatchingIdOrReference($text, $query->limit) as $run) {
            $parameters = [
                '%status%' => $this->translator->trans('workflow_status.'.$run->status()->value, [], 'fluxx'),
                '%date%' => $run->createdAt()->format('Y-m-d H:i'),
                '%batch%' => (string) $run->batchId(),
            ];

            yield new SearchResult(
                $type,
                $this->translator->trans('switchyard.search.run_label', ['%workflow%' => $run->workflowName(), '%run%' => $run->runId()], 'fluxx'),
                RunText::url($this->urls, $run),
                $this->translator->trans(null === $run->batchId() ? 'switchyard.search.run_secondary' : 'switchyard.search.run_secondary_batch', $parameters, 'fluxx'),
                RunStatusTone::of($run->status()),
            );
        }
    }

    /**
     * Workflows whose code or name contains the text: exact code first, then those starting with
     * it, then by name.
     *
     * @return list<WorkflowDefinition>
     */
    private function matchingWorkflows(string $text, int $limit): array
    {
        $needle = mb_strtolower($text);
        $ranked = [];

        foreach ($this->workflows->all() as $workflow) {
            $definition = $workflow->definition();
            $code = mb_strtolower($definition->code());
            $name = mb_strtolower($definition->name());

            if (!str_contains($code, $needle) && !str_contains($name, $needle)) {
                continue;
            }

            $rank = match (true) {
                $code === $needle => 0,
                str_starts_with($code, $needle), str_starts_with($name, $needle) => 1,
                default => 2,
            };
            $ranked[] = [$rank, $name, $definition];
        }

        usort($ranked, static fn (array $a, array $b): int => [$a[0], $a[1]] <=> [$b[0], $b[1]]);

        return array_map(static fn (array $entry): WorkflowDefinition => $entry[2], \array_slice($ranked, 0, $limit));
    }
}
