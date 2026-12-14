<?php

namespace Lle\CredentialBundle\Tests\Controller;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Lle\CredentialBundle\Controller\CredentialManagerController;
use Lle\CredentialBundle\Entity\Credential;
use Lle\CredentialBundle\Repository\CredentialRepository;
use Lle\CredentialBundle\Service\GrantPolicy;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;

class CredentialManagerControllerTest extends TestCase
{
    public function testOnlyVisibleCredentialsAreGroupedBySectionAndTheOthersFallBackToOthers(): void
    {
        $repository = $this->createMock(EntityRepository::class);
        $repository->expects($this->once())->method('findBy')
            ->with(['visible' => true], ['section' => 'ASC', 'type' => 'ASC'])
            ->willReturn([
                (new Credential())->setRole('ROLE_ORDER_SHOW')->setSection('ORDER'),
                (new Credential())->setRole('ROLE_ORDER_EDIT')->setSection('ORDER'),
                (new Credential())->setRole('ROLE_CUSTOM'),
            ]);
        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);

        $sections = (new CredentialManagerController(
            $em,
            new ParameterBag(),
            new GrantPolicy($this->createMock(AuthorizationCheckerInterface::class), $this->createMock(CredentialRepository::class)),
        ))->getCredentialsBySections();

        $this->assertSame(['ORDER', 'Others'], array_keys($sections));
        $this->assertCount(2, $sections['ORDER']);
        $this->assertSame('ROLE_CUSTOM', $sections['Others'][0]->getRole());
    }
}
