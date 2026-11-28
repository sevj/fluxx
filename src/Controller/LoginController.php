<?php

declare(strict_types=1);

namespace Fluxx\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

/**
 * Fluxx's login, drawn as the suite's (switchyard-kit's page) with Fluxx's mark. The form posts back here,
 * so hosts whose firewall checks `fluxx_login` keep working.
 */
#[Route('/login', name: 'fluxx_login', methods: ['GET', 'POST'])]
final class LoginController extends AbstractController
{
    public function __invoke(AuthenticationUtils $authenticationUtils): Response
    {
        if (null !== $this->getUser()) {
            return $this->redirectToRoute('fluxx_workflow_index');
        }

        return $this->render('@SwitchyardKit/login.html.twig', [
            'brand' => ['id' => 'fluxx', 'name' => 'Fluxx', 'mark' => '@Fluxx/switchyard/_mark.html.twig'],
            'last_username' => $authenticationUtils->getLastUsername(),
            'error' => $authenticationUtils->getLastAuthenticationError(),
            'action' => $this->generateUrl('fluxx_login'),
        ]);
    }
}
