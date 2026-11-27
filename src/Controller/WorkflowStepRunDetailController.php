<?php

declare(strict_types=1);

namespace Fluxx\Controller;

use Fluxx\Ui\StepRunDetails;
use InvalidArgumentException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/fluxx/workflow/{workflowCode}/run/{runId}/step/{stepCode}', name: 'fluxx_workflow_step_run_show', methods: ['GET'])]
#[IsGranted('ROLE_FLUXX_USER')]
final class WorkflowStepRunDetailController extends AbstractController
{
    public function __construct(
        private readonly StepRunDetails $stepRunDetails,
    ) {
    }

    public function __invoke(string $workflowCode, string $runId, string $stepCode, Request $request): Response
    {
        // An inner step of a loop has one step run per batch.
        $iteration = $request->query->getInt('iteration');

        try {
            $stepRun = $this->stepRunDetails->forWorkflowRunAndStepCode($workflowCode, $runId, $stepCode, $iteration > 0 ? $iteration : null);
        } catch (InvalidArgumentException $exception) {
            throw $this->createNotFoundException(
                sprintf('Step run "%s/%s/%s" was not found.', $workflowCode, $runId, $stepCode),
                $exception,
            );
        }

        return $this->render('@Fluxx/workflow/step_run_show.html.twig', [
            'stepRun' => $stepRun,
        ]);
    }
}
