<?php

namespace Lle\CredentialBundle\Tests\Functional;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Lle\CredentialBundle\Controller\CredentialController;
use Lle\CredentialBundle\Entity\Credential;
use Lle\CredentialBundle\Entity\Group;
use Lle\CredentialBundle\Entity\GroupCredential;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Security\Core\User\InMemoryUser;

abstract class FunctionalTestCase extends WebTestCase
{
    protected KernelBrowser $client;

    private string $workDir;

    protected static function getKernelClass(): string
    {
        return TestKernel::class;
    }

    protected function setUp(): void
    {
        // a private directory (database, cache) per test
        $this->workDir = sys_get_temp_dir() . '/lle_credential_' . bin2hex(random_bytes(4));
        $_SERVER[TestKernel::DATABASE_DIR_ENV] = $this->workDir;
        mkdir($this->workDir, 0777, true);

        $this->client = static::createClient();
        $this->client->disableReboot();

        $em = $this->em();
        (new SchemaTool($em))->createSchema($em->getMetadataFactory()->getAllMetadata());
    }

    protected function tearDown(): void
    {
        parent::tearDown();
        unset($_SERVER[TestKernel::DATABASE_DIR_ENV]);
        (new Filesystem())->remove($this->workDir);
    }

    protected function em(): EntityManagerInterface
    {
        /** @var EntityManagerInterface $em */
        $em = static::getContainer()->get('doctrine.orm.entity_manager');

        return $em;
    }

    protected function loginAs(string $username): void
    {
        $user = new InMemoryUser($username, 'x', TestKernel::users()[$username]['roles']);
        $this->client->loginUser($user, 'main');
    }

    protected function createGroup(string $name, bool $active = true, string $requiredRole = ''): Group
    {
        $group = (new Group())->setName($name)->setLabel($name)->setIsRole(true)->setActive($active)
            ->setRequiredRole($requiredRole)->setRank(1);
        $this->em()->persist($group);
        $this->em()->flush();

        return $group;
    }

    protected function createCredential(string $role, bool $visible = true, array $statusList = []): Credential
    {
        $credential = (new Credential())->setRole($role)->setSection('ORDER')->setLabel($role)
            ->setStatusList($statusList)->setVisible($visible)->setCreatedAt(new \DateTimeImmutable());
        $this->em()->persist($credential);
        $this->em()->flush();

        return $credential;
    }

    protected function isAllowed(Group $group, Credential $credential): bool
    {
        $this->em()->clear();
        $groupCredential = $this->em()->getRepository(GroupCredential::class)->findOneBy([
            'groupe' => $group->getId(),
            'credential' => $credential->getId(),
        ]);

        return $groupCredential?->isAllowed() === true;
    }

    /**
     * The token printed in the page, exactly what the JS of the page sends back.
     */
    protected function csrfToken(): string
    {
        $this->client->request('GET', '/admin/credential/');
        self::assertResponseIsSuccessful();
        self::assertSame(1, preg_match('/csrfToken: ("[^"]+")/', (string) $this->client->getResponse()->getContent(), $matches));

        // a JS string literal as written by Twig's js escaper (\u002D, \/ ...): decode it like the browser does
        return (string) json_decode($matches[1], false, 512, JSON_THROW_ON_ERROR);
    }

    protected function post(string $uri, ?string $token): void
    {
        $server = $token === null ? [] : ['HTTP_' . str_replace('-', '_', strtoupper(CredentialController::CSRF_HEADER)) => $token];
        $this->client->request('POST', $uri, [], [], $server);
    }
}
