<?php

namespace Lle\CredentialBundle\Tests\Service;

use Lle\CredentialBundle\Entity\Credential;
use Lle\CredentialBundle\Entity\Group;
use Lle\CredentialBundle\Repository\CredentialRepository;
use Lle\CredentialBundle\Service\GrantPolicy;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

class GrantPolicyTest extends TestCase
{
    private const array PROTECTED = ['ROLE_ADMIN_DROITS', 'ROLE_CREDENTIAL_ACTION_*'];

    /**
     * @param list<string> $held
     * @param list<Credential> $credentials
     * @param list<string> $protected
     */
    private function policy(array $held, array $credentials = [], array $protected = self::PROTECTED): GrantPolicy
    {
        $checker = $this->createMock(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willReturnCallback(fn(string $role): bool => in_array($role, $held, true));

        $repository = $this->createMock(CredentialRepository::class);
        $repository->method('findAll')->willReturn($credentials);
        $repository->method('findBy')->willReturnCallback(
            fn(array $criteria): array => array_values(array_filter(
                $credentials,
                fn(Credential $credential): bool => $credential->getSection() === $criteria['section'],
            )),
        );

        return new GrantPolicy($checker, $repository, $protected);
    }

    public function testRolesMatchingAProtectedPatternAreProtected(): void
    {
        $policy = $this->policy([]);

        $this->assertTrue($policy->isProtected('ROLE_ADMIN_DROITS'));
        $this->assertTrue($policy->isProtected('ROLE_CREDENTIAL_ACTION_TOGGLEGROUP'));
        $this->assertFalse($policy->isProtected('ROLE_ADMIN_DROITS_BIS'));
        $this->assertFalse($policy->isProtected('ROLE_ORDER_EDIT'));
        $this->assertFalse($this->policy([], protected: [])->isProtected('ROLE_ADMIN_DROITS'));
    }

    public function testAUserOnlyGrantsTheRolesHeHolds(): void
    {
        $policy = $this->policy(['ROLE_ORDER_EDIT']);

        $this->assertTrue($policy->canGrant('ROLE_ORDER_EDIT'));
        $this->assertFalse($policy->canGrant('ROLE_ORDER_VIEW'));
        $this->assertFalse($policy->canGrant(null));
        $this->assertFalse($policy->canGrant(''));
    }

    public function testAProtectedRoleIsReservedToTheSuperAdminEvenForItsHolder(): void
    {
        $holder = $this->policy(['ROLE_CREDENTIAL_ACTION_TOGGLEGROUP', 'ROLE_ADMIN_DROITS']);
        $this->assertFalse($holder->canGrant('ROLE_CREDENTIAL_ACTION_TOGGLEGROUP'));
        $this->assertFalse($holder->canGrant('ROLE_ADMIN_DROITS'));

        $superAdmin = $this->policy([GrantPolicy::SUPER_ADMIN_ROLE]);
        $this->assertTrue($superAdmin->canGrant('ROLE_CREDENTIAL_ACTION_TOGGLEGROUP'));
        $this->assertTrue($superAdmin->canGrant('ROLE_NEVER_HELD'));
    }

    public function testAGroupWithoutRequiredRoleIsManageableAndOtherwiseTheRoleIsNeeded(): void
    {
        $free = (new Group())->setName('FREE');
        $emptyRole = (new Group())->setName('EMPTY')->setRequiredRole('');
        $restricted = (new Group())->setName('RESTRICTED')->setRequiredRole('ROLE_MANAGE_RESTRICTED');

        $user = $this->policy([]);
        $this->assertTrue($user->canManageGroup($free));
        $this->assertTrue($user->canManageGroup($emptyRole));
        $this->assertFalse($user->canManageGroup($restricted));

        $this->assertTrue($this->policy(['ROLE_MANAGE_RESTRICTED'])->canManageGroup($restricted));
        $this->assertTrue($this->policy([GrantPolicy::SUPER_ADMIN_ROLE])->canManageGroup($restricted));
    }

    public function testAWholeToggleIsRestrictedToTheRolesTheUserCanGrant(): void
    {
        $edit = (new Credential())->setRole('ROLE_ORDER_EDIT')->setSection('ORDER');
        $view = (new Credential())->setRole('ROLE_ORDER_VIEW')->setSection('ORDER');
        $customer = (new Credential())->setRole('ROLE_CUSTOMER_EDIT')->setSection('CUSTOMER');
        $credentials = [$edit, $view, $customer];

        $partial = $this->policy(['ROLE_ORDER_EDIT', 'ROLE_CUSTOMER_EDIT'], $credentials);
        $this->assertSame([$edit, $customer], $partial->restrictAll());
        $this->assertSame([$edit], $partial->restrictSection('ORDER'));
        $this->assertNull($partial->restrictSection('CUSTOMER'), 'everything of the section can be changed');
        $this->assertSame([], $this->policy([], $credentials)->restrictAll());

        $this->assertNull($this->policy(['ROLE_ORDER_EDIT', 'ROLE_ORDER_VIEW', 'ROLE_CUSTOMER_EDIT'], $credentials)->restrictAll());
        $this->assertNull($this->policy([GrantPolicy::SUPER_ADMIN_ROLE], $credentials)->restrictAll());
    }

    public function testAProtectedRoleIsLeftOutOfAWholeToggle(): void
    {
        $protected = (new Credential())->setRole('ROLE_CREDENTIAL_ACTION_TOGGLEGROUP')->setSection('DROITS');
        $other = (new Credential())->setRole('ROLE_DROITS_OTHER')->setSection('DROITS');
        $credentials = [$protected, $other];

        $policy = $this->policy(['ROLE_CREDENTIAL_ACTION_TOGGLEGROUP', 'ROLE_DROITS_OTHER'], $credentials);

        $this->assertSame([$other], $policy->restrictSection('DROITS'));
        $this->assertNull($this->policy([GrantPolicy::SUPER_ADMIN_ROLE], $credentials)->restrictSection('DROITS'));
    }

    public function testAStatusVariantFollowsTheRoleItBelongsTo(): void
    {
        $edit = (new Credential())->setRole('ROLE_ORDER_EDIT')->setSection('ORDER')->setStatusList(['DRAFT']);
        $editDraft = (new Credential())->setRole('ROLE_ORDER_EDIT_DRAFT')->setSection('ORDER')->setVisible(false);
        $view = (new Credential())->setRole('ROLE_ORDER_VIEW')->setSection('ORDER')->setStatusList(['DRAFT']);
        $viewDraft = (new Credential())->setRole('ROLE_ORDER_VIEW_DRAFT')->setSection('ORDER')->setVisible(false);

        // the user holds ROLE_ORDER_EDIT but not ROLE_ORDER_EDIT_DRAFT
        $policy = $this->policy(['ROLE_ORDER_EDIT'], [$edit, $editDraft, $view, $viewDraft]);

        $this->assertSame([$edit, $editDraft], $policy->restrictSection('ORDER'));
    }

    public function testAStatusVariantOfAProtectedRoleIsLeftOutToo(): void
    {
        $base = (new Credential())->setRole('ROLE_ADMIN_DROITS')->setSection('DROITS')->setStatusList(['X']);
        $variant = (new Credential())->setRole('ROLE_ADMIN_DROITS_X')->setSection('DROITS')->setVisible(false);
        $other = (new Credential())->setRole('ROLE_DROITS_OTHER')->setSection('DROITS');

        $policy = $this->policy(['ROLE_ADMIN_DROITS', 'ROLE_ADMIN_DROITS_X', 'ROLE_DROITS_OTHER'], [$base, $variant, $other]);

        $this->assertSame([$other], $policy->restrictSection('DROITS'));
    }

    public function testHoldingOnlyTheVariantIsNotEnoughToGrantTheRoleItBelongsTo(): void
    {
        $edit = (new Credential())->setRole('ROLE_ORDER_EDIT')->setSection('ORDER')->setStatusList(['DRAFT']);
        $editDraft = (new Credential())->setRole('ROLE_ORDER_EDIT_DRAFT')->setSection('ORDER')->setVisible(false);

        $policy = $this->policy(['ROLE_ORDER_EDIT_DRAFT'], [$edit, $editDraft]);

        $this->assertSame([], $policy->restrictSection('ORDER'));
    }
}
