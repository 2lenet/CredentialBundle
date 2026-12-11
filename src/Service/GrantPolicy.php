<?php

namespace Lle\CredentialBundle\Service;

use Lle\CredentialBundle\Entity\Credential;
use Lle\CredentialBundle\Entity\Group;
use Lle\CredentialBundle\Repository\CredentialRepository;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

/**
 * Who may change what from the admin page.
 *
 * - ROLE_SUPER_ADMIN may manage every group and grant or revoke every role.
 * - Anyone else may only manage the groups whose required role they hold, and only grant or revoke the roles
 *   they hold themselves, except the protected roles (the ones giving access to this page and its actions),
 *   which are reserved to ROLE_SUPER_ADMIN even for someone who holds them.
 */
class GrantPolicy
{
    public const string SUPER_ADMIN_ROLE = 'ROLE_SUPER_ADMIN';

    /**
     * @param list<string> $protectedRoles fnmatch patterns
     */
    public function __construct(
        private readonly AuthorizationCheckerInterface $authorizationChecker,
        private readonly CredentialRepository $credentialRepository,
        private readonly array $protectedRoles = [],
    ) {
    }

    public function isSuperAdmin(): bool
    {
        return $this->authorizationChecker->isGranted(self::SUPER_ADMIN_ROLE);
    }

    public function isProtected(string $role): bool
    {
        foreach ($this->protectedRoles as $pattern) {
            if (fnmatch($pattern, $role)) {
                return true;
            }
        }

        return false;
    }

    public function canManageGroup(Group $group): bool
    {
        if ($this->isSuperAdmin()) {
            return true;
        }

        $requiredRole = $group->getRequiredRole();

        return $requiredRole === null || $requiredRole === '' || $this->authorizationChecker->isGranted($requiredRole);
    }

    public function canGrant(?string $role): bool
    {
        if ($role === null || $role === '') {
            return false;
        }

        if ($this->isSuperAdmin()) {
            return true;
        }

        return !$this->isProtected($role) && $this->authorizationChecker->isGranted($role);
    }

    /**
     * What a whole-group or whole-section toggle may change for this user: only the roles they can grant.
     * A status variant of a role (ROLE_X_DRAFT, not shown on the page) follows the role it belongs to.
     *
     * @param list<Credential> $credentials everything the toggle would change
     *
     * @return list<Credential>|null null when the user may change all of them (nothing to restrict)
     */
    public function restrict(array $credentials): ?array
    {
        if ($this->isSuperAdmin()) {
            return null;
        }

        $baseRoles = [];
        foreach ($credentials as $credential) {
            foreach ($credential->getStatusList() ?? [] as $status) {
                $baseRoles[$credential->getRole() . '_' . strtoupper((string) $status)] = $credential->getRole();
            }
        }

        $allowed = array_values(array_filter(
            $credentials,
            fn(Credential $credential): bool => $this->canGrant($baseRoles[(string) $credential->getRole()] ?? $credential->getRole()),
        ));

        return count($allowed) === count($credentials) ? null : $allowed;
    }

    /**
     * @return list<Credential>|null
     *
     * @see restrict()
     */
    public function restrictAll(): ?array
    {
        return $this->restrict(array_values($this->credentialRepository->findAll()));
    }

    /**
     * @return list<Credential>|null
     *
     * @see restrict()
     */
    public function restrictSection(string $section): ?array
    {
        return $this->restrict(array_values($this->credentialRepository->findBy(['section' => $section])));
    }
}
