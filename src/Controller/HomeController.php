<?php

declare(strict_types=1);

namespace Fluxx\Controller;

use Fluxx\Ui\HomeStatus;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Fluxx's home page: one sentence on how Fluxx is doing, and a way to what needs someone. The figures live on the
 * statistics page; nothing is done from here.
 */
#[Route('', name: 'fluxx_home', methods: ['GET'])]
#[IsGranted('FLUXX_VIEW')]
final class HomeController extends AbstractController
{
    public function __construct(
        private readonly HomeStatus $status,
    ) {
    }

    public function __invoke(): Response
    {
        return $this->render('@Fluxx/home/index.html.twig', [
            'status' => $this->status->current(),
        ]);
    }
}
