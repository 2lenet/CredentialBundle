<?php

namespace Lle\CredentialBundle\Tests\Functional;

use Lle\CredentialBundle\Entity\Credential;
use Lle\CredentialBundle\Entity\Group;

/**
 * Nobody grants what they do not hold, the roles opening the actions are reserved to ROLE_SUPER_ADMIN,
 * and a group can only be managed by whoever holds its required role.
 *
 * Users: "admin" holds ROLE_ORDER_EDIT and ROLE_ORDER_HIDDEN, "manager" holds no role of the application,
 * "superadmin" holds ROLE_SUPER_ADMIN (see TestKernel::users()).
 */
class DelegationTest extends FunctionalTestCase
{
    private function toggle(Credential $credential, Group $group, bool $check = true): void
    {
        $this->post(
            sprintf('/admin/credential/toggle-credential/%d/%d/%d', $credential->getId(), $group->getId(), $check ? 1 : 0),
            $this->csrfToken(),
        );
    }

    public function testARoleCanBeGrantedByWhoeverHoldsIt(): void
    {
        $group = $this->createGroup('EDITOR');
        $credential = $this->createCredential('ROLE_ORDER_EDIT');
        $this->loginAs('admin');

        $this->toggle($credential, $group);

        self::assertResponseIsSuccessful();
        self::assertTrue($this->isAllowed($group, $credential));
    }

    public function testARoleTheUserDoesNotHoldCannotBeGrantedNorRevoked(): void
    {
        $group = $this->createGroup('EDITOR');
        $credential = $this->createCredential('ROLE_ORDER_VIEW');
        $this->loginAs('admin');

        $this->toggle($credential, $group, true);
        self::assertResponseStatusCodeSame(403);
        self::assertFalse($this->isAllowed($group, $credential));

        // granted by someone else: still cannot be taken away
        $this->loginAs('superadmin');
        $this->toggle($credential, $group, true);
        self::assertTrue($this->isAllowed($group, $credential));

        $this->loginAs('admin');
        $this->toggle($credential, $group, false);
        self::assertResponseStatusCodeSame(403);
        self::assertTrue($this->isAllowed($group, $credential));
    }

    /**
     * The self-elevation of the audit: a member of a group with the right to tick rights ticks the roles
     * that open the matrix for its own group, or for another one.
     */
    public function testARoleOpeningTheMatrixIsReservedToTheSuperAdminEvenForItsHolder(): void
    {
        $own = $this->createGroup('COMMERCIAL');
        $other = $this->createGroup('EDITOR');
        $roles = [
            $this->createCredential('ROLE_ADMIN_DROITS'),
            $this->createCredential('ROLE_CREDENTIAL_ACTION_TOGGLEGROUP'),
            $this->createCredential('ROLE_CREDENTIAL_ACTION_TOGGLECREDENTIAL'),
        ];

        // "admin" holds all of them
        $this->loginAs('admin');
        foreach ($roles as $role) {
            foreach ([$own, $other] as $group) {
                $this->toggle($role, $group);
                self::assertResponseStatusCodeSame(403);
                self::assertFalse($this->isAllowed($group, $role), $role->getRole() . ' for ' . $group->getName());
            }
        }

        $this->loginAs('superadmin');
        foreach ($roles as $role) {
            $this->toggle($role, $own);
            self::assertResponseIsSuccessful();
            self::assertTrue($this->isAllowed($own, $role));
        }

        // and it cannot be revoked by the holder either
        $this->loginAs('admin');
        $this->toggle($roles[0], $own, false);
        self::assertResponseStatusCodeSame(403);
        self::assertTrue($this->isAllowed($own, $roles[0]));
    }

    public function testTheSuperAdminGrantsARoleItDoesNotHold(): void
    {
        $group = $this->createGroup('EDITOR');
        $credential = $this->createCredential('ROLE_ORDER_VIEW');
        $this->loginAs('superadmin');

        $this->toggle($credential, $group);

        self::assertResponseIsSuccessful();
        self::assertTrue($this->isAllowed($group, $credential));
    }

    public function testTheStatusRoutesFollowTheSameRule(): void
    {
        $group = $this->createGroup('EDITOR');
        $held = $this->createCredential('ROLE_ORDER_EDIT', statusList: ['DRAFT']);
        $notHeld = $this->createCredential('ROLE_ORDER_VIEW', statusList: ['DRAFT']);
        $this->loginAs('admin');
        $token = $this->csrfToken();

        $this->post(sprintf('/admin/credential/allow-status/%d/%d/1', $notHeld->getId(), $group->getId()), $token);
        self::assertResponseStatusCodeSame(403);
        $this->post(sprintf('/admin/credential/allow-for-status/%d/%d/DRAFT/1', $notHeld->getId(), $group->getId()), $token);
        self::assertResponseStatusCodeSame(403);

        $this->post(sprintf('/admin/credential/allow-status/%d/%d/1', $held->getId(), $group->getId()), $token);
        self::assertResponseIsSuccessful();
        $this->post(sprintf('/admin/credential/allow-for-status/%d/%d/DRAFT/1', $held->getId(), $group->getId()), $token);
        self::assertResponseIsSuccessful();
    }

    /**
     * "Check the whole section" only checks what the user may change: never the other roles.
     */
    public function testTogglingASectionOnlyChangesTheRolesTheUserCanGrant(): void
    {
        $group = $this->createGroup('EDITOR');
        $held = $this->createCredential('ROLE_ORDER_EDIT');
        $notHeld = $this->createCredential('ROLE_ORDER_VIEW');
        $protected = $this->createCredential('ROLE_CREDENTIAL_ACTION_TOGGLEGROUP');
        $this->loginAs('admin');

        $this->post(sprintf('/admin/credential/toggle-section/ORDER/%d/1', $group->getId()), $this->csrfToken());

        self::assertResponseIsSuccessful();
        self::assertTrue($this->isAllowed($group, $held));
        self::assertFalse($this->isAllowed($group, $notHeld));
        self::assertFalse($this->isAllowed($group, $protected));
    }

    public function testTogglingAGroupOnlyChangesTheRolesTheUserCanGrantAndTheSuperAdminChangesAll(): void
    {
        $group = $this->createGroup('EDITOR');
        $held = $this->createCredential('ROLE_ORDER_EDIT');
        $notHeld = $this->createCredential('ROLE_ORDER_VIEW');
        $protected = $this->createCredential('ROLE_ADMIN_DROITS');

        $this->loginAs('admin');
        $this->post(sprintf('/admin/credential/toggle-group/%d/1', $group->getId()), $this->csrfToken());
        self::assertResponseIsSuccessful();
        self::assertTrue($this->isAllowed($group, $held));
        self::assertFalse($this->isAllowed($group, $notHeld));
        self::assertFalse($this->isAllowed($group, $protected));

        // an uncheck does not touch what the user cannot grant either
        $this->loginAs('superadmin');
        $this->post(sprintf('/admin/credential/toggle-section/ORDER/%d/1', $group->getId()), $this->csrfToken());
        self::assertTrue($this->isAllowed($group, $notHeld));

        $this->loginAs('admin');
        $this->post(sprintf('/admin/credential/toggle-group/%d/0', $group->getId()), $this->csrfToken());
        self::assertResponseIsSuccessful();
        self::assertFalse($this->isAllowed($group, $held));
        self::assertTrue($this->isAllowed($group, $notHeld), 'not held: left as it was');

        $this->loginAs('superadmin');
        $this->post(sprintf('/admin/credential/toggle-group/%d/1', $group->getId()), $this->csrfToken());
        self::assertResponseIsSuccessful();
        self::assertTrue($this->isAllowed($group, $held));
        self::assertTrue($this->isAllowed($group, $protected));
    }

    public function testAWholeToggleWithNothingToGrantIsForbidden(): void
    {
        $group = $this->createGroup('EDITOR');
        $notHeld = $this->createCredential('ROLE_ORDER_VIEW');
        $this->loginAs('admin');

        $this->post(sprintf('/admin/credential/toggle-section/ORDER/%d/1', $group->getId()), $this->csrfToken());

        self::assertResponseStatusCodeSame(403);
        self::assertFalse($this->isAllowed($group, $notHeld));
    }

    public function testAGroupWhoseRequiredRoleIsNotHeldCannotBeManaged(): void
    {
        $open = $this->createGroup('EDITOR');
        $restricted = $this->createGroup('DIRECTION', requiredRole: 'ROLE_MANAGE_DIRECTION');
        $credential = $this->createCredential('ROLE_ORDER_EDIT');

        $this->loginAs('admin');
        $this->toggle($credential, $restricted);
        self::assertResponseStatusCodeSame(403);
        self::assertFalse($this->isAllowed($restricted, $credential));

        $this->toggle($credential, $open);
        self::assertResponseIsSuccessful();

        // ROLE_SUPER_ADMIN manages every group
        $this->loginAs('superadmin');
        $this->toggle($credential, $restricted);
        self::assertResponseIsSuccessful();
        self::assertTrue($this->isAllowed($restricted, $credential));
    }

    public function testThePageOnlyShowsWhatTheUserCanChange(): void
    {
        $this->createGroup('EDITOR');
        $this->createGroup('DIRECTION', requiredRole: 'ROLE_MANAGE_DIRECTION');
        $this->createCredential('ROLE_ORDER_EDIT');
        $this->createCredential('ROLE_ORDER_VIEW');
        $this->createCredential('ROLE_CREDENTIAL_ACTION_TOGGLEGROUP');

        $this->loginAs('admin');
        $crawler = $this->client->request('GET', '/admin/credential/');
        self::assertResponseIsSuccessful();
        $content = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('EDITOR', $content);
        self::assertStringNotContainsString('DIRECTION', $content, 'a group the user cannot manage');
        self::assertStringContainsString('ROLE_ORDER_EDIT', $content);
        self::assertStringNotContainsString('ROLE_ORDER_VIEW', $content, 'a role the user does not hold');
        self::assertStringNotContainsString('ROLE_CREDENTIAL_ACTION_TOGGLEGROUP', $content, 'a protected role');
        self::assertCount(1, $crawler->filter('input.lle-credential-checkbox'));

        $this->loginAs('superadmin');
        $this->client->request('GET', '/admin/credential/');
        $content = (string) $this->client->getResponse()->getContent();
        self::assertStringContainsString('DIRECTION', $content);
        self::assertStringContainsString('ROLE_ORDER_VIEW', $content);
        self::assertStringContainsString('ROLE_CREDENTIAL_ACTION_TOGGLEGROUP', $content);
    }

    public function testNoBulkActionIsOfferedWhenNothingIsLeftToChange(): void
    {
        $this->createGroup('EDITOR');
        $this->createCredential('ROLE_ORDER_VIEW');

        $this->loginAs('admin');
        $crawler = $this->client->request('GET', '/admin/credential/');

        self::assertResponseIsSuccessful();
        self::assertCount(0, $crawler->filter('input.lle-credential-checkbox-group'));
        self::assertCount(0, $crawler->filter('input.lle-credential-checkbox-group-section'));
        self::assertCount(0, $crawler->filter('#lle-credential-matrice .card'));
    }
}
