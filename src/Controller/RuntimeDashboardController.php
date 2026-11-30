<?php

declare(strict_types=1);

namespace Fluxx\Controller;

use Fluxx\Ui\SuiteHealth;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/runtime', name: 'fluxx_runtime_index', methods: ['GET'])]
#[IsGranted('FLUXX_ADMIN')]
final class RuntimeDashboardController extends AbstractController
{
    public function __construct(
        private readonly UrlGeneratorInterface $urls,
    ) {
    }

    public function __invoke(): Response
    {
        return $this->render('@Fluxx/runtime/index.html.twig', ['health_url' => SuiteHealth::url($this->urls)]);
    }
}
