<?php

declare(strict_types=1);

namespace Fluxx\Controller;

use Fluxx\Settings\RuntimeSettingsManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Translation\TranslatableMessage;

#[Route('/configuration', name: 'fluxx_configuration_', methods: ['GET', 'POST'])]
#[IsGranted('FLUXX_ADMIN')]
final class ConfigurationController extends AbstractController
{
    public function __construct(
        private readonly RuntimeSettingsManager $runtimeSettingsManager,
    ) {
    }

    #[Route('', name: 'index')]
    public function __invoke(Request $request): Response
    {
        if ($request->isMethod('POST')) {
            return $this->handlePost($request);
        }

        return $this->render('@Fluxx/configuration/index.html.twig', [
            'runtimeSettings' => $this->runtimeSettingsManager->get(),
        ]);
    }

    private function handlePost(Request $request): Response
    {
        if (!$this->isCsrfTokenValid('fluxx.configuration.runtime', (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException();
        }

        try {
            $this->runtimeSettingsManager->save([
                'stale_lock_timeout_seconds' => $request->request->get('stale_lock_timeout_seconds', ''),
                'worker_heartbeat_timeout_seconds' => $request->request->get('worker_heartbeat_timeout_seconds', ''),
                'health_warning_threshold_seconds' => $request->request->get('health_warning_threshold_seconds', ''),
                'health_critical_threshold_seconds' => $request->request->get('health_critical_threshold_seconds', ''),
                'max_global_retries' => $request->request->get('max_global_retries', ''),
            ]);

            $this->addFlash('success', new TranslatableMessage('flash.configuration_saved', domain: 'fluxx'));
        } catch (\InvalidArgumentException $exception) {
            $this->addFlash('error', $exception->getMessage());
        }

        return $this->redirectToRoute('fluxx_configuration_index');
    }
}
