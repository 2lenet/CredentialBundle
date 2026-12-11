<?php

namespace Lle\CredentialBundle\Tests\Security;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Lle\CredentialBundle\Contracts\StatusPropertyInterface;
use Lle\CredentialBundle\Entity\Credential;
use Lle\CredentialBundle\Entity\Group;
use Lle\CredentialBundle\Entity\GroupCredential;
use Lle\CredentialBundle\Security\CredentialVoter;
use Lle\CredentialBundle\Service\CredentialServiceTrait;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Contracts\Translation\TranslatorInterface;

class CredentialVoterTest extends TestCase
{
    private const ROLE_VIEW = 'ROLE_ORDER_SHOW';
    private const ROLE_EDIT = 'ROLE_ORDER_EDIT';
    private const GROUP = 'EDITOR';

    private CacheItemPoolInterface $cache;

    /** @var array<int, array{string, bool}> */
    private array $rights = [];

    private int $databaseReads = 0;

    protected function setUp(): void
    {
        $this->cache = new ArrayAdapter();
        $this->rights = [[self::ROLE_VIEW, true], [self::ROLE_EDIT, false]];
        $this->databaseReads = 0;
    }

    public function testRightsAreNotReadAgainWhenNothingChanged(): void
    {
        $voter = $this->makeVoter();
        $voter->reset();

        $this->assertTrue($this->isGranted($voter, self::ROLE_VIEW));
        $this->assertSame(2, $this->databaseReads);
    }

    public function testRightsAreReloadedOnNextRequestAfterCacheReset(): void
    {
        $voter = $this->makeVoter();
        $this->assertFalse($this->isGranted($voter, self::ROLE_EDIT));

        $this->rights = [[self::ROLE_VIEW, true], [self::ROLE_EDIT, true]];
        $this->resetCredentialCache();
        $voter->reset();

        $this->assertTrue($this->isGranted($voter, self::ROLE_EDIT));
    }

    public function testRightsAreCheckedOnlyOncePerRequest(): void
    {
        $voter = $this->makeVoter();
        $voter->reset();
        $this->assertFalse($this->isGranted($voter, self::ROLE_EDIT));

        $this->rights = [[self::ROLE_VIEW, true], [self::ROLE_EDIT, true]];
        $this->resetCredentialCache();

        $this->assertFalse($this->isGranted($voter, self::ROLE_EDIT));
    }

    public function testRightsAreKeptWhenCacheIsResetWithoutNewRequest(): void
    {
        $voter = $this->makeVoter();
        $this->resetCredentialCache();

        $this->assertTrue($this->isGranted($voter, self::ROLE_VIEW));
    }

    private function resetCredentialCache(): void
    {
        $cache = $this->cache;
        $service = new class ($cache) {
            use CredentialServiceTrait;

            protected ParameterBagInterface $parameterBag;

            protected TranslatorInterface $translator;

            public function __construct(protected CacheItemPoolInterface $cache)
            {
            }
        };
        $service->resetCache();
    }

    private function isGranted(CredentialVoter $voter, string $role): bool
    {
        $token = new UsernamePasswordToken(new InMemoryUser('user', null, ['ROLE_' . self::GROUP]), 'main');

        return $voter->vote($token, null, [$role]) === CredentialVoter::ACCESS_GRANTED;
    }

    private function makeVoter(): CredentialVoter
    {
        $groupRepository = $this->createMock(EntityRepository::class);
        $groupRepository->method('findAll')->willReturnCallback(function (): array {
            $this->databaseReads++;
            $group = (new Group())->setName(self::GROUP);
            $groupCredentials = [];
            foreach ($this->rights as [$role, $allowed]) {
                $groupCredentials[] = (new GroupCredential())
                    ->setGroupe($group)
                    ->setCredential((new Credential())->setRole($role))
                    ->setAllowed($allowed);
            }

            return $groupCredentials;
        });

        $credentialRepository = $this->createMock(EntityRepository::class);
        $credentialRepository->method('findAll')->willReturnCallback(function (): array {
            $this->databaseReads++;

            return array_map(
                fn(array $right): Credential => (new Credential())->setRole($right[0]),
                $this->rights,
            );
        });

        $em = $this->createMock(EntityManagerInterface::class);
        $em->method('getRepository')->willReturnCallback(
            fn(string $class): EntityRepository => $class === GroupCredential::class
                ? $groupRepository
                : $credentialRepository
        );

        return new CredentialVoter($em, $this->cache);
    }

    /**
     * @param array<string, array<string, array{listeStatus: ?array, statusAllowed: bool}>> $groupRights
     */
    private function makeVoterWithCachedRights(array $groupRights): CredentialVoter
    {
        foreach (
            [
                CredentialVoter::CACHE_KEY_GROUP_RIGHTS => $groupRights,
                CredentialVoter::CACHE_KEY_ROLES => [self::ROLE_EDIT, self::ROLE_EDIT . '_OPEN'],
            ] as $key => $value
        ) {
            $item = $this->cache->getItem($key);
            $item->set($value);
            $this->cache->save($item);
        }

        return new CredentialVoter($this->createMock(EntityManagerInterface::class), $this->cache);
    }

    private function subjectWithStatus(string $status): StatusPropertyInterface
    {
        return new class ($status) implements StatusPropertyInterface {
            public function __construct(private string $status)
            {
            }

            public function getStatusPropertyValue(): string
            {
                return $this->status;
            }
        };
    }

    private function statusGatedRights(): array
    {
        return [
            self::GROUP => [
                self::ROLE_EDIT => ['listeStatus' => ['OPEN', 'CLOSED'], 'statusAllowed' => true],
                self::ROLE_EDIT . '_OPEN' => ['listeStatus' => null, 'statusAllowed' => false],
            ],
        ];
    }

    public function testStatusGatedRightIsGrantedOnlyForAnAllowedStatus(): void
    {
        $voter = $this->makeVoterWithCachedRights($this->statusGatedRights());

        $this->assertTrue($voter->getVote(self::ROLE_EDIT, $this->subjectWithStatus('open'), self::GROUP));
        $this->assertFalse($voter->getVote(self::ROLE_EDIT, $this->subjectWithStatus('closed'), self::GROUP));
    }

    public function testStatusGatedRightIsDeniedForASubjectWithoutStatus(): void
    {
        $voter = $this->makeVoterWithCachedRights($this->statusGatedRights());

        $this->assertFalse($voter->getVote(self::ROLE_EDIT, new \stdClass(), self::GROUP));
        $this->assertFalse($voter->getVote(self::ROLE_EDIT, 'a string', self::GROUP));
    }

    public function testStatusGatedRightIsStillGrantedWithoutSubject(): void
    {
        $voter = $this->makeVoterWithCachedRights($this->statusGatedRights());

        $this->assertTrue($voter->getVote(self::ROLE_EDIT, null, self::GROUP));
    }

    public function testNullAttributeOrGroupIsDenied(): void
    {
        $voter = $this->makeVoterWithCachedRights($this->statusGatedRights());

        $this->assertFalse($voter->getVote(null, null, self::GROUP));
        $this->assertFalse($voter->getVote(self::ROLE_EDIT, null, null));
    }

    public function testOnlyTheRolePrefixIsRemovedToFindTheGroup(): void
    {
        $voter = $this->makeVoterWithCachedRights([
            'ROLE_EDITOR' => [self::ROLE_EDIT => ['listeStatus' => null, 'statusAllowed' => false]],
        ]);
        $token = fn(string $role): UsernamePasswordToken => new UsernamePasswordToken(
            new InMemoryUser('user', null, [$role]),
            'main',
        );

        // group "ROLE_EDITOR" is reached through the role ROLE_ROLE_EDITOR only
        $this->assertSame(
            CredentialVoter::ACCESS_GRANTED,
            $voter->vote($token('ROLE_ROLE_EDITOR'), null, [self::ROLE_EDIT]),
        );
        // ROLE_EDITOR must not match through a "ROLE_" removed everywhere
        $this->assertSame(
            CredentialVoter::ACCESS_DENIED,
            $voter->vote($token('ROLE_EDITOR'), null, [self::ROLE_EDIT]),
        );
    }
}
