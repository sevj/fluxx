<?php

declare(strict_types=1);

namespace Fluxx\Switchyard\Mcp;

use Fluxx\Repository\WorkflowRunRepository;
use Fluxx\Workflow\SynchronizationRegistry;
use Switchyard\Kit\Mcp\AgentTool;
use Switchyard\Kit\Mcp\AgentToolArguments;
use Switchyard\Kit\Mcp\AgentToolContext;
use Switchyard\Kit\Mcp\AgentToolInterface;
use Switchyard\Kit\Mcp\AgentToolResult;
use Switchyard\Kit\Mcp\InputSchema;
use Switchyard\Kit\Mcp\Markdown;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * Every workflow the application declares, with how its runs went over a window: the worst first.
 *
 * @internal
 */
final readonly class ListWorkflowsTool implements AgentToolInterface
{
    public function __construct(
        private SynchronizationRegistry $workflows,
        private WorkflowRunRepository $runs,
        private UrlGeneratorInterface $urls,
    ) {
    }

    public function definition(): AgentTool
    {
        return new AgentTool(
            'fluxx_list_workflows',
            'Fluxx workflows',
            'Every workflow the application declares, with its runs over a window: how many, how many failed and the failure rate, with warnings, still going, when one last failed, and its latest run whatever its date with its status and error. The most failures first, then the workflows that did not run in the window. Use it to see which workflows go wrong, or whether one runs at all; then fluxx_list_runs with the workflow\'s code for its runs.',
            new InputSchema()
                ->string('search', 'Only the workflows whose code, name, systems or category contain this text.')
                ->boolean('failing_only', 'Only the workflows with a failed run in the window. Default false.')
                ->period(),
            'fluxx',
        );
    }

    public function call(AgentToolArguments $arguments, AgentToolContext $context): AgentToolResult
    {
        $period = $arguments->period();
        $search = mb_strtolower($arguments->string('search') ?? '');
        $summary = $this->runs->summarizeBetween($period->from, $period->to);

        $entries = [];
        foreach ($this->workflows->all() as $workflow) {
            $definition = $workflow->definition();
            $haystack = mb_strtolower(implode(' ', [$definition->code(), $definition->name(), $definition->sourceSystem(), $definition->targetSystem(), $definition->category() ?? '']));
            if ('' !== $search && !str_contains($haystack, $search)) {
                continue;
            }
            $stats = $summary[$definition->code()] ?? ['runs' => 0, 'failed' => 0, 'warnings' => 0, 'active' => 0, 'lastFailedAt' => null, 'latest' => null];
            if ($arguments->boolean('failing_only') && 0 === $stats['failed']) {
                continue;
            }
            $latest = $stats['latest'];
            $entries[] = [
                'code' => $definition->code(),
                'reference' => 'fluxx:workflow:'.$definition->code(),
                'name' => $definition->name(),
                'category' => $definition->category(),
                'source' => $definition->sourceSystem(),
                'target' => $definition->targetSystem(),
                'runs' => $stats['runs'],
                'failed' => $stats['failed'],
                'failure_rate' => 0 === $stats['runs'] ? null : round($stats['failed'] / $stats['runs'] * 100, 1),
                'warnings' => $stats['warnings'],
                'active' => $stats['active'],
                'last_failed_at' => $stats['lastFailedAt']?->format(\DATE_ATOM),
                'latest_run' => null === $latest ? null : [
                    'reference' => 'fluxx:run:'.$latest['runId'],
                    'status' => $latest['status'],
                    'created_at' => $latest['createdAt']?->format(\DATE_ATOM),
                    'error' => $latest['errorMessage'],
                ],
                'url' => $context->absolute($this->urls->generate('fluxx_workflow_show', ['code' => $definition->code()])),
            ];
        }
        usort($entries, static fn (array $a, array $b): int => [$b['failed'], $b['failure_rate'] ?? -1, $b['runs']] <=> [$a['failed'], $a['failure_rate'] ?? -1, $a['runs']]);

        $rows = array_map(static fn (array $entry): array => [
            Markdown::link($entry['code'], $entry['url']),
            Markdown::cell($entry['source'].' → '.$entry['target']),
            (string) $entry['runs'],
            0 === $entry['failed'] ? '0' : \sprintf('%d (%s %%)', $entry['failed'], $entry['failure_rate']),
            (string) $entry['warnings'],
            (string) $entry['active'],
            null === $entry['latest_run'] ? 'never ran' : \sprintf('%s, %s', $entry['latest_run']['status'], str_replace('T', ' ', substr((string) $entry['latest_run']['created_at'], 0, 16))),
            Markdown::cell(null === $entry['latest_run'] ? null : $entry['latest_run']['error']),
        ], $entries);

        $failing = \count(array_filter($entries, static fn (array $entry): bool => $entry['failed'] > 0));
        $idle = \count(array_filter($entries, static fn (array $entry): bool => 0 === $entry['runs']));
        $text = [] === $rows
            ? 'No workflow matches.'
            : \sprintf("%d workflows; in %s, %d had a failed run and %d did not run.\n\n%s", \count($entries), $period->describe(), $failing, $idle, Markdown::table(['Workflow', 'Systems', 'Runs', 'Failed', 'Warnings', 'Going on', 'Latest run (UTC)', 'Latest error'], $rows));

        return new AgentToolResult($text, ['workflows' => $entries]);
    }
}
