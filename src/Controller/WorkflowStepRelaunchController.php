<?php

declare(strict_types=1);

namespace Fluxx\Controller;

use Fluxx\Http\InternalRedirectTarget;
use Fluxx\Workflow\Lock\WorkflowExecutionLockConflict;
use Fluxx\Workflow\Relaunch\RunStillActiveException;
use Fluxx\Workflow\Relaunch\WorkflowRelaunchMode;
use Fluxx\Workflow\Relaunch\WorkflowRelaunchService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;

#[Route('/fluxx/workflow/{workflowCode}/run/{runId}/step/{stepCode}/relaunch', name: 'fluxx_workflow_step_run_relaunch', methods: ['POST'])]
#[IsGranted('ROLE_ADMIN')]
final class WorkflowStepRelaunchController extends AbstractController
{
    public function __construct(
        private readonly WorkflowRelaunchService $workflowRelaunchService,
    ) {
    }

    public function __invoke(string $workflowCode, string $runId, string $stepCode, Request $request): RedirectResponse
    {
        $token = (string) $request->request->get('_token');

        if (!$this->isCsrfTokenValid('fluxx.relaunch.step.' . $runId . '.' . $stepCode, $token)) {
            throw $this->createAccessDeniedException('Invalid relaunch token.');
        }

        $reason = $request->request->get('reason');
        // With a loop as step: the batch to resume it from.
        $iteration = $request->request->get('iteration');
        $fromIteration = is_numeric($iteration) && (int) $iteration > 0 ? (int) $iteration : null;

        try {
            $newRunId = $this->workflowRelaunchService->relaunch(
                originalRunId: $runId,
                mode: WorkflowRelaunchMode::Step,
                restartStepCode: $stepCode,
                trigger: 'ui',
                reason: is_string($reason) && $reason !== '' ? $reason : null,
                operatorUser: $this->getUser()?->getUserIdentifier(),
                fromIteration: $fromIteration,
            );
            $this->addFlash('success', $fromIteration === null
                ? new TranslatableMessage('flash.step_relaunched', ['%runId%' => $newRunId], 'fluxx')
                : new TranslatableMessage('flash.loop_relaunched', ['%runId%' => $newRunId, '%iteration%' => $fromIteration], 'fluxx'));
        } catch (WorkflowExecutionLockConflict $exception) {
            $this->addFlash('error', new TranslatableMessage('flash.workflow_locked', [
                '%workflow%' => $exception->workflowCode(),
                '%runId%' => $exception->activeRunId(),
                '%lockKey%' => $exception->lockKey(),
            ], 'fluxx'));
        } catch (RunStillActiveException) {
            $this->addFlash('error', new TranslatableMessage('flash.run_still_active', ['%runId%' => $runId], 'fluxx'));
        } catch (\Throwable $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        $redirect = InternalRedirectTarget::extract($request);

        if ($redirect !== null) {
            return $this->redirect($redirect);
        }

        return $this->redirectToRoute('fluxx_workflow_step_run_show', [
            'workflowCode' => $workflowCode,
            'runId' => $runId,
            'stepCode' => $stepCode,
        ]);
    }
}
