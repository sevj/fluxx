<?php

declare(strict_types=1);

namespace Fluxx\Workflow\MessageHandler;

use Fluxx\Repository\WorkflowRunLookupInterface;
use Fluxx\Repository\WorkflowRunReportRepository;
use Fluxx\Workflow\Message\BuildRunReportMessage;
use Fluxx\Workflow\Report\RunNotReportableException;
use Fluxx\Workflow\Report\RunReportBuilder;
use Fluxx\Workflow\SynchronizationRegistry;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
final readonly class BuildRunReportHandler
{
    public function __construct(
        private WorkflowRunLookupInterface $workflowRunRepository,
        private SynchronizationRegistry $registry,
        private RunReportBuilder $builder,
        private WorkflowRunReportRepository $reportRepository,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    public function __invoke(BuildRunReportMessage $message): void
    {
        $run = $this->workflowRunRepository->findOneByRunId($message->runId());

        if ($run === null
            || !$this->registry->has($run->workflowName())
            || $this->registry->get($run->workflowName())->definition()->report() === null) {
            return;
        }

        try {
            $content = $this->builder->build($run);
        } catch (RunNotReportableException $exception) {
            // Only a completed run requests its report: a refusal here is never expected.
            $this->logger->error('The report of run "{run_id}" was not built: {message} Build it with "fluxx:run:report {run_id}".', [
                'run_id' => $run->runId(),
                'message' => $exception->getMessage(),
            ]);

            return;
        }

        $this->reportRepository->save($run, RunReportBuilder::FORMAT_VERSION, $content);
    }
}
