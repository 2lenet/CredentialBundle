<?php

namespace Lle\CredentialBundle\Tests\Factory;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Lle\CredentialBundle\Entity\Credential;
use Lle\CredentialBundle\Entity\Group;
use Lle\CredentialBundle\Factory\CredentialFactory;
use Lle\CredentialBundle\Factory\GroupCredentialFactory;
use Lle\CredentialBundle\Factory\GroupFactory;
use PHPUnit\Framework\TestCase;

/**
 * The factories rebuild the matrix from what the remote repository sends (lle:credential:load).
 */
class ImportFactoriesTest extends TestCase
{
    private function emFinding(array $found): EntityManagerInterface
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findOneBy')->willReturnCallback(
            fn(array $criteria): ?object => $found[json_encode($criteria)] ?? null
        );

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);

        return $em;
    }

    public function testCredentialWithOnlyARoleGetsSafeDefaults(): void
    {
        $credential = (new CredentialFactory($this->createMock(EntityManagerInterface::class)))
            ->createFromArray(['role' => 'ROLE_ORDER_EDIT']);

        $this->assertSame('ORDER', $credential->getSection());
        $this->assertSame('ROLE_ORDER_EDIT', $credential->getLabel());
        $this->assertSame([], $credential->getStatusList());
        $this->assertTrue($credential->isVisible());
        $this->assertNull($credential->getType());
    }

    public function testSectionOfARoleWithoutUnderscoreIsTheRoleItself(): void
    {
        $factory = new CredentialFactory($this->createMock(EntityManagerInterface::class));

        $this->assertSame('ADMIN', $factory->generateSection('admin'));
        $this->assertSame('ORDER', $factory->generateSection('ROLE_ORDER_EDIT'));
    }

    public function testGroupWithOnlyANameGetsSafeDefaults(): void
    {
        $group = (new GroupFactory($this->emFinding([])))->createFromArray(['name' => 'COMMERCIAL', 'rank' => 3]);

        $this->assertSame('COMMERCIAL', $group->getName());
        $this->assertNull($group->getLabel());
        $this->assertFalse($group->isRole());
        $this->assertTrue($group->isActive());
        $this->assertSame('', $group->getRequiredRole());
        $this->assertSame(3, $group->getRank());
    }

    public function testExistingGroupIsUpdatedInsteadOfDuplicated(): void
    {
        $existing = (new Group())->setName('COMMERCIAL')->setLabel('Old');
        $factory = new GroupFactory($this->emFinding([json_encode(['name' => 'COMMERCIAL']) => $existing]));

        $group = $factory->createFromArray(['name' => 'COMMERCIAL', 'label' => 'New', 'rank' => 1]);

        $this->assertSame($existing, $group);
        $this->assertSame('New', $group->getLabel());
    }

    public function testGroupCredentialIsSkippedWhenItsGroupOrCredentialIsUnknown(): void
    {
        $factory = new GroupCredentialFactory($this->emFinding([]));

        $this->assertNull($factory->createFromArray(['group' => 'A', 'credential' => 'ROLE_X_Y']));
    }

    public function testGroupCredentialLinksTheKnownGroupAndCredential(): void
    {
        $group = (new Group())->setName('A');
        $credential = (new Credential())->setRole('ROLE_X_Y');
        $factory = new GroupCredentialFactory($this->emFinding([
            json_encode(['name' => 'A']) => $group,
            json_encode(['role' => 'ROLE_X_Y']) => $credential,
        ]));

        $groupCredential = $factory->createFromArray(['group' => 'A', 'credential' => 'ROLE_X_Y', 'allowed' => true]);

        $this->assertNotNull($groupCredential);
        $this->assertSame($group, $groupCredential->getGroupe());
        $this->assertSame($credential, $groupCredential->getCredential());
        $this->assertTrue($groupCredential->isAllowed());
        $this->assertFalse($groupCredential->isStatusAllowed());
    }
}
