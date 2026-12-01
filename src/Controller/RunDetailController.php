<?php

declare(strict_types=1);

namespace Fluxx\Controller;

use Fluxx\Ui\RunDetails;
use Fluxx\Ui\RunSectionsInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/workflows/{workflowCode}/runs/{runId}', name: 'fluxx_workflow_run_show', methods: ['GET'])]
#[IsGranted('FLUXX_VIEW')]
final class RunDetailController extends AbstractController
{
    public function __construct(
        private readonly RunDetails $runDetails,
        private readonly ?RunSectionsInterface $sections = null,
    ) {
    }

    public function __invoke(string $workflowCode, string $runId, Request $request): Response
    {
        try {
            $tab = $request->query->get('tab');
            $run = $this->runDetails->forWorkflowCodeAndRunId($workflowCode, $runId, \is_string($tab) ? $tab : null);
        } catch (\InvalidArgumentException $exception) {
            throw $this->createNotFoundException(\sprintf('Run "%s/%s" was not found.', $workflowCode, $runId), $exception);
        }

        $tab = \is_string($tab) ? $tab : '';
        $section = str_starts_with($tab, 'section-') ? substr($tab, 8) : null;
        // The live refresh of another tab replaces only that tab's content: the products are not asked again.
        $sections = null !== $this->sections && (null !== $section || !$request->isXmlHttpRequest()) ? $this->sections->forRun($run->runId()) : [];

        return $this->render('@Fluxx/workflow/run_show.html.twig', [
            'run' => $run,
            'sections' => $sections,
            'active_section' => null !== $section && isset($sections[$section]) ? $section : null,
        ]);
    }
}
