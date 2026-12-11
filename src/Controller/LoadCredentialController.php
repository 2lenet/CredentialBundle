<?php

namespace Lle\CredentialBundle\Controller;

use Lle\CredentialBundle\Service\LoadCredentialService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class LoadCredentialController extends AbstractController
{
    public function __construct(
        protected LoadCredentialService $loadCredentialService,
    ) {
    }

    #[IsGranted('ROLE_CREDENTIAL_ACTION_UPDATE')]
    #[Route('/load', name: 'admin_credential_load', methods: ['POST'])]
    public function loadCredentials(Request $request): Response
    {
        if (!$this->isCsrfTokenValid(CredentialController::CSRF_TOKEN_ID, (string) $request->request->get('_token'))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        $this->loadCredentialService->load();

        return $this->redirectToRoute('admin_credential');
    }
}
