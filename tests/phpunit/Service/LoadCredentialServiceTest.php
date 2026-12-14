<?php

namespace Lle\CredentialBundle\Tests\Service;

use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Doctrine\ORM\QueryBuilder;
use Doctrine\ORM\Query;
use Lle\CredentialBundle\EventListener\GroupListener;
use Lle\CredentialBundle\Exception\RemoteApiException;
use Lle\CredentialBundle\Factory\CredentialFactory;
use Lle\CredentialBundle\Factory\GroupCredentialFactory;
use Lle\CredentialBundle\Factory\GroupFactory;
use Lle\CredentialBundle\Security\CredentialVoter;
use Lle\CredentialBundle\Service\ClientService;
use Lle\CredentialBundle\Service\LoadCredentialService;
use Lle\CredentialBundle\Service\RightsCache;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Log\LoggerInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class LoadCredentialServiceTest extends TestCase
{
    private ArrayAdapter $cache;

    private EntityManagerInterface&MockObject $em;

    private ClientService&MockObject $client;

    private ?LoggerInterface $logger = null;

    /** @var list<string> */
    private array $events = [];

    /** @var list<list<array{name: string, role: string}>> */
    private array $rightsReads = [];

    /**
     * @return list<array{name: string, role: string}>
     */
    private function nextRightsRead(): array
    {
        return array_shift($this->rightsReads) ?? [];
    }

    protected function setUp(): void
    {
        $this->events = [];
        $this->rightsReads = [];
        $this->cache = new ArrayAdapter();
        $version = $this->cache->getItem(CredentialVoter::CACHE_KEY_VERSION);
        $version->set('v1');
        $this->cache->save($version);

        $query = $this->createMock(Query::class);
        // one answer per read of the rights (before, after the load); [] when none is queued
        $query->method('getArrayResult')->willReturnCallback($this->nextRightsRead(...));
        $query->method('execute')->willReturnCallback(function (): int {
            $this->events[] = 'delete';

            return 0;
        });
        $queryBuilder = $this->createMock(QueryBuilder::class);
        foreach (['delete', 'select', 'join', 'where'] as $method) {
            $queryBuilder->method($method)->willReturnSelf();
        }
        $queryBuilder->method('getQuery')->willReturn($query);
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('createQueryBuilder')->willReturn($queryBuilder);
        // older versions of the ORM declare no return type: a mock would answer null
        $repository->method('findBy')->willReturn([]);

        $this->em = $this->createMock(EntityManagerInterface::class);
        $this->em->method('getRepository')->willReturn($repository);
        $this->em->method('flush')->willReturnCallback(function (): void {
            $this->events[] = 'flush';
        });
        $connection = $this->createMock(Connection::class);
        $connection->method('beginTransaction')->willReturnCallback(function (): bool {
            $this->events[] = 'begin';
            // the cache must still be untouched while the transaction is open
            $this->assertSame('v1', $this->cache->getItem(CredentialVoter::CACHE_KEY_VERSION)->get());

            return true;
        });
        $connection->method('commit')->willReturnCallback(function (): bool {
            $this->events[] = 'commit';

            return true;
        });
        $connection->method('rollBack')->willReturnCallback(function (): bool {
            $this->events[] = 'rollback';

            return true;
        });
        $this->em->method('getConnection')->willReturn($connection);

        $this->client = $this->createMock(ClientService::class);
    }

    private function makeService(): LoadCredentialService
    {
        return new LoadCredentialService(
            $this->createMock(ParameterBagInterface::class),
            $this->em,
            new RightsCache($this->cache),
            $this->createMock(CredentialFactory::class),
            $this->createMock(GroupFactory::class),
            $this->createMock(GroupCredentialFactory::class),
            $this->client,
            $this->createMock(TranslatorInterface::class),
            $this->createMock(GroupListener::class),
            $this->logger,
        );
    }

    /**
     * @return iterable<string, array{array}>
     */
    public static function invalidResponses(): iterable
    {
        yield 'no groups key' => [['credentials' => [], 'group_credentials' => []]];
        yield 'groups not an array' => [['credentials' => [], 'groups' => 'x', 'group_credentials' => []]];
        yield 'credential without role' => [
            ['credentials' => [['label' => 'x']], 'groups' => [], 'group_credentials' => []],
        ];
        yield 'group without name' => [
            ['credentials' => [], 'groups' => [['label' => 'x']], 'group_credentials' => []],
        ];
        yield 'group credential without credential' => [
            ['credentials' => [], 'groups' => [], 'group_credentials' => [['group' => 'A']]],
        ];
        yield 'empty response' => [[]];
    }

    #[DataProvider('invalidResponses')]
    public function testInvalidResponseLeavesDatabaseAndCacheUntouched(array $response): void
    {
        $this->client->method('load')->willReturn($response);

        try {
            $this->makeService()->load();
            $this->fail('RemoteApiException expected');
        } catch (RemoteApiException) {
        }

        $this->assertSame([], $this->events, 'nothing must be deleted or written');
        $this->assertSame('v1', $this->cache->getItem(CredentialVoter::CACHE_KEY_VERSION)->get());
    }

    public function testValidResponseReplacesDataInOneTransactionThenResetsCache(): void
    {
        $this->client->method('load')->willReturn([
            'credentials' => [['role' => 'ROLE_A_B']],
            'groups' => [['name' => 'A']],
            'group_credentials' => [['group' => 'A', 'credential' => 'ROLE_A_B']],
        ]);

        $this->makeService()->load();

        $this->assertSame(['begin', 'delete', 'delete', 'flush', 'flush', 'flush', 'commit'], $this->events);
        $this->assertNotSame('v1', $this->cache->getItem(CredentialVoter::CACHE_KEY_VERSION)->get());
    }

    public function testAppliedChangesAreLogged(): void
    {
        $this->client->method('load')->willReturn(['credentials' => [], 'groups' => [], 'group_credentials' => []]);
        // before: A (stays) and B (revoked); after: A and C (granted)
        $this->rightsReads = [
            [['name' => 'EDITOR', 'role' => 'ROLE_A'], ['name' => 'EDITOR', 'role' => 'ROLE_B']],
            [['name' => 'EDITOR', 'role' => 'ROLE_A'], ['name' => 'EDITOR', 'role' => 'ROLE_C']],
        ];
        $logger = $this->createMock(LoggerInterface::class);
        $this->logger = $logger;
        $logger->expects($this->once())->method('warning')->with(
            $this->stringContains('remote repository'),
            $this->equalTo(['granted' => 1, 'revoked' => 1, 'total' => 2]),
        );

        $this->makeService()->load();
    }

    public function testFailureDuringRebuildRollsBackAndDoesNotResetCache(): void
    {
        $this->client->method('load')->willReturn([
            'credentials' => [['role' => 'ROLE_A_B']],
            'groups' => [],
            'group_credentials' => [],
        ]);
        $this->em = $this->createMock(EntityManagerInterface::class);
        $this->em->method('getConnection')->willReturn($this->makeFailingConnection());
        $repository = $this->createMock(EntityRepository::class);
        $repository->method('findBy')->willReturn([]);
        $failing = $this->createMock(QueryBuilder::class);
        foreach (['select', 'join', 'where'] as $method) {
            $failing->method($method)->willReturnSelf();
        }
        $read = $this->createMock(Query::class);
        $read->method('getArrayResult')->willReturn([]);
        $failing->method('getQuery')->willReturn($read);
        // the read of the rights before the load works, the delete inside the transaction fails
        $failing->method('delete')->willThrowException(new \RuntimeException('database error'));
        $repository->method('createQueryBuilder')->willReturn($failing);
        $this->em->method('getRepository')->willReturn($repository);

        try {
            $this->makeService()->load();
            $this->fail('RuntimeException expected');
        } catch (\RuntimeException) {
        }

        $this->assertSame(['begin', 'rollback'], $this->events);
        $this->assertSame('v1', $this->cache->getItem(CredentialVoter::CACHE_KEY_VERSION)->get());
    }

    private function makeFailingConnection(): Connection
    {
        $connection = $this->createMock(Connection::class);
        $connection->method('beginTransaction')->willReturnCallback(function (): bool {
            $this->events[] = 'begin';

            return true;
        });
        $connection->method('rollBack')->willReturnCallback(function (): bool {
            $this->events[] = 'rollback';

            return true;
        });

        return $connection;
    }
}
