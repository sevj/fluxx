<?php

declare(strict_types=1);

namespace Fluxx\Switchyard\Mcp;

use Fluxx\Entity\Enum\WorkflowRunStatus;
use Fluxx\Repository\WorkflowRunRepository;
use Fluxx\Ui\WorkflowRunFilters;
use Switchyard\Kit\Mcp\AgentTool;
use Switchyard\Kit\Mcp\AgentToolArguments;
use Switchyard\Kit\Mcp\AgentToolContext;
use Switchyard\Kit\Mcp\AgentToolFailure;
use Switchyard\Kit\Mcp\AgentToolInterface;
use Switchyard\Kit\Mcp\AgentToolResult;
use Switchyard\Kit\Mcp\InputSchema;
use Switchyard\Kit\Mcp\Markdown;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/**
 * The runs the runs screen lists, with its filters, newest first.
 *
 * @internal
 */
final readonly class ListRunsTool implements AgentToolInterface
{
    public function __construct(
        private WorkflowRunRepository $runs,
        private UrlGeneratorInterface $urls,
    ) {
    }

    public function definition(): AgentTool
    {
        return new AgentTool(
            'fluxx_list_runs',
            'Fluxx runs',
            'The workflow runs started in a window, newest first: workflow, status, trigger, source and target systems, what started the run in another product, and the error of a failed one. Filter by workflow, status, or keep only the runs with an error. Use it to find a failed run; then fluxx_get_run for its steps and the failing step\'s error. It never returns payloads or launch parameters.',
            new InputSchema()
                ->string('workflow', 'Only this workflow\'s runs, by its code ("orders_to_erp").')
                ->enum('status', array_map(static fn (WorkflowRunStatus $status): string => $status->value, WorkflowRunStatus::cases()), 'Only the runs in this status.')
                ->boolean('errors_only', 'Only the runs that recorded an error. Default false.')
                ->string('search', 'Runs whose id, reference or error contains this text.')
                ->period()
                ->limit()
                ->cursor(),
            'fluxx',
        );
    }

    public function call(AgentToolArguments $arguments, AgentToolContext $context): AgentToolResult
    {
        $period = $arguments->period();
        $cursor = $arguments->cursor();
        if (null !== $cursor && 1 !== preg_match('/^\d{1,7}$/', $cursor)) {
            throw new AgentToolFailure('This cursor was not given by fluxx_list_runs.');
        }
        $filters = new WorkflowRunFilters(
            searchQuery: $arguments->string('search') ?? '',
            workflowCode: $arguments->string('workflow'),
            status: $arguments->string('status'),
            errorPresence: $arguments->boolean('errors_only') ? 'with' : 'all',
            dateFrom: $period->from,
            dateTo: $period->to,
        );
        $offset = (int) ($cursor ?? 0);
        $limit = $arguments->limit();
        $total = $this->runs->countByFilters($filters);
        $runs = $this->runs->findPaginatedByFilters($filters, $limit, $offset);

        $rows = [];
        $data = [];
        foreach ($runs as $run) {
            $url = $context->absolute($this->urls->generate('fluxx_workflow_run_show', ['workflowCode' => $run->workflowName(), 'runId' => $run->runId()]));
            $rows[] = [
                Markdown::link(substr($run->runId(), 0, 8), $url),
                Markdown::cell($run->workflowName()),
                $run->status()->value,
                $run->createdAt()->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
                RunFacts::duration($run),
                Markdown::cell($run->trigger()),
                null === $run->cause() ? '' : Markdown::reference($run->cause()),
                Markdown::cell($run->errorMessage()),
            ];
            $data[] = RunFacts::of($run) + ['url' => $url];
        }

        $next = $offset + \count($runs) < $total ? (string) ($offset + \count($runs)) : null;
        $text = [] === $rows
            ? \sprintf('No run matches in %s.', $period->describe())
            : \sprintf("%d runs match in %s, newest first.\n\n%s", $total, $period->describe(), Markdown::table(['Run', 'Workflow', 'Status', 'Created (UTC)', 'Took', 'Trigger', 'Caused by', 'Error'], $rows));
        if (null !== $next) {
            $text .= \sprintf("\n\nMore runs: next_cursor \"%s\".", $next);
        }

        return new AgentToolResult($text, ['total' => $total, 'runs' => $data, 'next_cursor' => $next]);
    }
}
