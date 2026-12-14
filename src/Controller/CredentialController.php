<?php

namespace Lle\CredentialBundle\Controller;

use Lle\CredentialBundle\Entity\Credential;
use Lle\CredentialBundle\Entity\Group;
use Lle\CredentialBundle\Service\CredentialService;
use Lle\CredentialBundle\Service\GrantPolicy;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

class CredentialController extends AbstractController
{
    public const string CSRF_TOKEN_ID = 'lle_credential';

    public const string CSRF_HEADER = 'X-CSRF-Token';

    public function __construct(
        protected CredentialService $credentialService,
        protected GrantPolicy $grantPolicy,
    ) {
    }

    #[IsGranted('ROLE_CREDENTIAL_ACTION_TOGGLEGROUP')]
    #[Route('/toggle-group/{group}/{check}', name: 'admin_credential_toggle_group', methods: ['POST'])]
    public function toggleGroup(Request $request, Group $group, bool $check): JsonResponse
    {
        $this->guard($request, $group);
        // a user who cannot grant every role only changes the ones they can
        $scope = $this->grantPolicy->restrictAll();
        $this->denyUnless($scope !== []);

        $this->credentialService->toggleGroup($group, $check, $scope);

        return new JsonResponse();
    }

    #[IsGranted('ROLE_CREDENTIAL_ACTION_TOGGLERUBRIQUE')]
    #[Route('/toggle-section/{section}/{group}/{check}', name: 'admin_credential_toggle_section', methods: ['POST'])]
    public function toggleSection(Request $request, string $section, Group $group, bool $check): JsonResponse
    {
        $this->guard($request, $group);
        $scope = $this->grantPolicy->restrictSection($section);
        $this->denyUnless($scope !== []);

        $this->credentialService->toggleSection($section, $group, $check, $scope);

        return new JsonResponse();
    }

    #[IsGranted('ROLE_CREDENTIAL_ACTION_TOGGLECREDENTIAL')]
    #[Route('/toggle-credential/{credential}/{group}/{check}', name: 'admin_credential_toggle_credential', methods: ['POST'])]
    public function toggleCredential(Request $request, Credential $credential, Group $group, bool $check): JsonResponse
    {
        $this->guard($request, $group, $credential);
        $this->denyUnless($this->grantPolicy->canGrant($credential->getRole()));

        $this->credentialService->toggleCredential($credential, $group, $check);

        return new JsonResponse();
    }

    #[IsGranted('ROLE_CREDENTIAL_ACTION_ALLOWSTATUS')]
    #[Route('/allow-status/{credential}/{group}/{check}', name: 'admin_credential_allow_status', methods: ['POST'])]
    public function allowStatus(Request $request, Credential $credential, Group $group, bool $check): JsonResponse
    {
        $this->guard($request, $group, $credential);
        $this->denyUnless($this->grantPolicy->canGrant($credential->getRole()));

        $this->credentialService->allowStatus($credential, $group, $check);

        return new JsonResponse();
    }

    #[IsGranted('ROLE_CREDENTIAL_ACTION_ALLOWSTATUS')]
    #[Route('/allow-for-status/{credential}/{group}/{status}/{check}', name: 'admin_credential_allow_for_status', methods: ['POST'])]
    public function allowForStatus(Request $request, Credential $credential, Group $group, string $status, bool $check): JsonResponse
    {
        $this->guard($request, $group, $credential);
        $this->denyUnless($this->grantPolicy->canGrant($credential->getRole()));

        if (!in_array($status, $credential->getStatusList() ?? [], true)) {
            throw new NotFoundHttpException('Unknown status for this credential.');
        }

        $this->credentialService->allowForStatus($credential, $group, $status, $check);

        return new JsonResponse();
    }

    /**
     * Checks the CSRF token, then that the target is one the admin page actually offers:
     * an active group other than SUPER_ADMIN that the user is allowed to manage,
     * and a visible credential. Whether the roles concerned may be granted is checked by the action.
     */
    private function guard(Request $request, Group $group, ?Credential $credential = null): void
    {
        if (!$this->isCsrfTokenValid(self::CSRF_TOKEN_ID, (string) $request->headers->get(self::CSRF_HEADER))) {
            throw $this->createAccessDeniedException('Invalid CSRF token.');
        }

        if ($group->isActive() !== true || $group->getName() === 'SUPER_ADMIN') {
            throw new NotFoundHttpException('Unknown group.');
        }

        $this->denyUnless($this->grantPolicy->canManageGroup($group));

        if ($credential !== null && $credential->isVisible() !== true) {
            throw new NotFoundHttpException('Unknown credential.');
        }
    }

    private function denyUnless(bool $allowed): void
    {
        if (!$allowed) {
            throw $this->createAccessDeniedException('You are not allowed to change these rights.');
        }
    }
}
