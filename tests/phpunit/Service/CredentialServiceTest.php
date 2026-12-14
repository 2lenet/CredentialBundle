<?php

namespace Lle\CredentialBundle\Tests\Service;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Lle\CredentialBundle\Entity\Credential;
use Lle\CredentialBundle\Entity\Group;
use Lle\CredentialBundle\Exception\RemoteApiException;
use Lle\CredentialBundle\Factory\CredentialFactory;
use Lle\CredentialBundle\Factory\GroupCredentialFactory;
use Lle\CredentialBundle\Security\CredentialVoter;
use Lle\CredentialBundle\Service\ClientService;
use Lle\CredentialBundle\Service\CredentialService;
use Lle\CredentialBundle\Service\RightsCache;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Lle\CredentialBundle\Entity\GroupCredential;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

class CredentialServiceTest extends TestCase
{
    private ArrayAdapter $cache;

    private ClientService&MockObject $client;

    private CredentialService $service;

    private LoggerInterface&MockObject $logger;

    /** @var GroupCredential[] */
    private array $groupCredentials = [];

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
        $repository->method('findBy')->willReturnCallback(fn(): array => $this->groupCredentials);
        $repository->method('findAll')->willReturn([]);
        $repository->method('findOneBy')->willReturn(null);

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturn($repository);

        $this->client = $this->createMock(ClientService::class);
        $this->client->method('getActorHeaders')->willReturn([
            'X-Credential-Actor' => 'alice',
            'X-Credential-Actor-Ip' => '10.0.0.1',
        ]);
        $this->logger = $this->createMock(LoggerInterface::class);

        $groupCredentialFactory = $this->createMock(GroupCredentialFactory::class);
        $groupCredentialFactory->method('create')->willReturn(new GroupCredential());

        $this->service = new CredentialService(
            $em,
            $groupCredentialFactory,
            $this->createMock(CredentialFactory::class),
            $this->client,
            new RightsCache($this->cache),
            $this->logger,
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

    public function testAnUnrestrictedWholeToggleUsesTheBulkEndpoints(): void
    {
        $this->client->expects($this->once())->method('toggleGroup');
        $this->client->expects($this->once())->method('toggleSection');
        $this->client->expects($this->never())->method('toggleCredential');

        $this->service->toggleGroup(new Group(), true);
        $this->service->toggleSection('SECTION', new Group(), true);
    }

    public function testARestrictedWholeToggleOnlyTouchesTheGivenRolesLocallyAndRemotely(): void
    {
        $edit = (new Credential())->setRole('ROLE_ORDER_EDIT');
        $other = (new Credential())->setRole('ROLE_ORDER_OTHER');
        $group = new Group();

        $this->client->expects($this->never())->method('toggleGroup');
        $this->client->expects($this->never())->method('toggleSection');
        $remote = [];
        $this->client->expects($this->exactly(4))->method('toggleCredential')->willReturnCallback(
            function (Credential $credential, Group $g, bool $check) use (&$remote, $group): void {
                $this->assertSame($group, $g);
                $remote[] = $credential->getRole() . ':' . ($check ? '1' : '0');
            },
        );

        $this->service->toggleGroup($group, true, [$edit, $other]);
        $this->service->toggleSection('ORDER', $group, false, [$edit, $other]);

        $this->assertSame(
            ['ROLE_ORDER_EDIT:1', 'ROLE_ORDER_OTHER:1', 'ROLE_ORDER_EDIT:0', 'ROLE_ORDER_OTHER:0'],
            $remote,
        );
        $this->assertCacheWasReset();
    }

    public function testARestrictedToggleKeepsGoingAfterAFailureAndNamesTheRolesNotSynchronized(): void
    {
        $first = (new Credential())->setRole('ROLE_ORDER_FIRST');
        $second = (new Credential())->setRole('ROLE_ORDER_SECOND');
        $third = (new Credential())->setRole('ROLE_ORDER_THIRD');

        $called = [];
        $this->client->method('toggleCredential')->willReturnCallback(
            function (Credential $credential) use (&$called): void {
                $called[] = $credential->getRole();
                if ($credential->getRole() !== 'ROLE_ORDER_SECOND') {
                    throw new RemoteApiException('HTTP 500');
                }
            },
        );
        $this->logger->expects($this->atLeastOnce())->method('warning')->with(
            $this->anything(),
            $this->callback(fn(array $context): bool => ($context['roles'] ?? null) === ['ROLE_ORDER_FIRST', 'ROLE_ORDER_THIRD'] || isset($context['action'])),
        );

        try {
            $this->service->toggleGroup(new Group(), true, [$first, $second, $third]);
            $this->fail('The remote error must be thrown at the end.');
        } catch (RemoteApiException $e) {
            $this->assertStringContainsString('ROLE_ORDER_FIRST, ROLE_ORDER_THIRD', $e->getMessage());
            $this->assertStringNotContainsString('ROLE_ORDER_SECOND', $e->getMessage());
        }

        $this->assertSame(['ROLE_ORDER_FIRST', 'ROLE_ORDER_SECOND', 'ROLE_ORDER_THIRD'], $called, 'the loop goes on');
        $this->assertCacheWasReset();
    }

    public function testTheErrorMessageOfAPartialSyncNamesFewRolesButCountsThemAll(): void
    {
        $credentials = [];
        for ($i = 1; $i <= 42; $i++) {
            $credentials[] = (new Credential())->setRole('ROLE_ORDER_' . $i);
        }
        $this->client->method('toggleCredential')->willThrowException(new RemoteApiException('down'));

        try {
            $this->service->toggleGroup(new Group(), true, $credentials);
            $this->fail('The remote error must be thrown.');
        } catch (RemoteApiException $e) {
            $this->assertStringContainsString('42 role(s) not synchronized', $e->getMessage());
            $this->assertStringContainsString('ROLE_ORDER_5…', $e->getMessage());
            $this->assertStringNotContainsString('ROLE_ORDER_6,', $e->getMessage());
            $this->assertStringNotContainsString('ROLE_ORDER_42', $e->getMessage());
        }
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

    private function groupCredential(string $role, bool $allowed): GroupCredential
    {
        return (new GroupCredential())
            ->setCredential((new Credential())->setRole($role))
            ->setAllowed($allowed);
    }

    public function testChangeIsLoggedWithActorGroupRoleAndOldAndNewValue(): void
    {
        $this->groupCredentials = [$this->groupCredential('ROLE_X', true)];
        $this->logger->expects($this->once())->method('info')->with(
            'Credential rights changed.',
            [
                'action' => 'toggle_credential',
                'group' => 'COMMERCIAL',
                'requested' => false,
                'changed' => 1,
                'roles' => ['ROLE_X' => 'true -> false'],
                'actor' => 'alice',
                'ip' => '10.0.0.1',
            ],
        );

        $this->service->toggleCredential(
            (new Credential())->setRole('ROLE_X'),
            (new Group())->setName('COMMERCIAL'),
            false,
        );
    }

    public function testOnlyRightsThatActuallyChangedAreListed(): void
    {
        $this->groupCredentials = [
            $this->groupCredential('ROLE_A', true),
            $this->groupCredential('ROLE_B', false),
        ];
        $this->logger->expects($this->once())->method('info')->with(
            $this->anything(),
            $this->callback(
                fn(array $context): bool => $context['changed'] === 1 && array_keys($context['roles']) === ['ROLE_A']
            ),
        );

        $this->service->toggleGroup((new Group())->setName('COMMERCIAL'), false);
    }

    public function testRemoteFailureIsLoggedAndStillPropagated(): void
    {
        $this->client->method('toggleCredential')->willThrowException(new RemoteApiException('boom'));
        $this->logger->expects($this->once())->method('warning')->with(
            $this->stringContains('not synchronized'),
            $this->callback(fn(array $context): bool => $context['action'] === 'toggle_credential' && $context['error'] === 'boom'),
        );

        $this->expectException(RemoteApiException::class);

        $this->service->toggleCredential((new Credential())->setRole('ROLE_X'), (new Group())->setName('A'), true);
    }
}
