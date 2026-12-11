<?php

namespace Lle\CredentialBundle\Tests\Service;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Lle\CredentialBundle\Entity\Credential;
use Lle\CredentialBundle\Entity\Group;
use Lle\CredentialBundle\Entity\GroupCredential;
use Lle\CredentialBundle\Exception\RemoteApiException;
use Lle\CredentialBundle\Factory\CredentialFactory;
use Lle\CredentialBundle\Factory\GroupCredentialFactory;
use Lle\CredentialBundle\Security\CredentialVoter;
use Lle\CredentialBundle\Service\ClientService;
use Lle\CredentialBundle\Service\CredentialService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

class CredentialServiceTest extends TestCase
{
    private ArrayAdapter $cache;

    private ClientService $client;

    private CredentialService $service;

    protected function setUp(): void
    {
        $this->cache = new ArrayAdapter();
        foreach ([CredentialVoter::CACHE_KEY_GROUP_RIGHTS, CredentialVoter::CACHE_KEY_ROLES] as $key) {
            $item = $this->cache->getItem($key);
            $item->set(['stale']);
            $this->cache->save($item);
        }
        $version = $this->cache->getItem(CredentialVoter::CACHE_KEY_VERSION);
        $version->set('v1');
        $this->cache->save($version);

        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findBy')->willReturn([]);
        $repository->method('findAll')->willReturn([]);
        $repository->method('findOneBy')->willReturn(null);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);

        $this->client = $this->createMock(ClientService::class);

        $groupCredentialFactory = $this->createMock(GroupCredentialFactory::class);
        $groupCredentialFactory->method('create')->willReturn(new GroupCredential());

        $this->service = new CredentialService(
            $em,
            $groupCredentialFactory,
            $this->createMock(CredentialFactory::class),
            $this->client,
            $this->cache,
        );
    }

    private function assertCacheWasReset(): void
    {
        $this->assertFalse($this->cache->getItem(CredentialVoter::CACHE_KEY_GROUP_RIGHTS)->isHit());
        $this->assertFalse($this->cache->getItem(CredentialVoter::CACHE_KEY_ROLES)->isHit());
        $this->assertNotSame('v1', $this->cache->getItem(CredentialVoter::CACHE_KEY_VERSION)->get());
    }

    public function testToggleCredentialResetsCache(): void
    {
        $this->service->toggleCredential((new Credential())->setRole('ROLE_X'), new Group(), false);

        $this->assertCacheWasReset();
    }

    public function testToggleGroupResetsCache(): void
    {
        $this->service->toggleGroup(new Group(), false);

        $this->assertCacheWasReset();
    }

    public function testToggleSectionResetsCache(): void
    {
        $this->service->toggleSection('SECTION', new Group(), false);

        $this->assertCacheWasReset();
    }

    public function testAllowStatusResetsCache(): void
    {
        $this->service->allowStatus((new Credential())->setRole('ROLE_X'), new Group(), false);

        $this->assertCacheWasReset();
    }

    public function testCacheIsResetEvenWhenRemoteCallFails(): void
    {
        $this->client->method('toggleCredential')->willThrowException(new RemoteApiException('boom'));

        try {
            $this->service->toggleCredential((new Credential())->setRole('ROLE_X'), new Group(), false);
            $this->fail('RemoteApiException expected');
        } catch (RemoteApiException) {
        }

        $this->assertCacheWasReset();
    }
}
