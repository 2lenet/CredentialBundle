<?php

namespace Lle\CredentialBundle\Tests\Service;

use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\EntityRepository;
use Lle\CredentialBundle\Contracts\CredentialWarmupInterface;
use Lle\CredentialBundle\Entity\Credential;
use Lle\CredentialBundle\Factory\CredentialFactory;
use Lle\CredentialBundle\Service\ClientService;
use Lle\CredentialBundle\Service\CredentialWarmupTrait;
use Lle\CredentialBundle\Service\WarmupCredentialService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class WarmupCredentialServiceTest extends TestCase
{
    private EntityRepository&MockObject $credentialRepository;

    private EntityManagerInterface&MockObject $entityManager;

    private CredentialFactory $credentialFactory;

    /** @var string[] roles sent to crudit-studio by the last warmup */
    private array $sentRoles = [];

    protected function setUp(): void
    {
        $this->credentialRepository = $this->createMock(EntityRepository::class);
        $this->entityManager = $this->createMock(EntityManagerInterface::class);
        $this->entityManager->method('getRepository')->willReturn($this->credentialRepository);
        $this->credentialFactory = new CredentialFactory($this->entityManager);
    }

    private function makeCredential(string $role): Credential
    {
        $credential = new Credential();
        $credential
            ->setRole($role)
            ->setSection('TEST')
            ->setLabel($role)
            ->setStatusList([]);

        return $credential;
    }

    /**
     * @param string[] $declaredRoles
     */
    private function makeWarmupper(array $declaredRoles): CredentialWarmupInterface
    {
        return new class ($this->entityManager, $this->credentialFactory, $declaredRoles) implements
            CredentialWarmupInterface
        {
            use CredentialWarmupTrait;

            /**
             * @param string[] $declaredRoles
             */
            public function __construct(
                protected EntityManagerInterface $entityManager,
                protected CredentialFactory $credentialFactory,
                protected array $declaredRoles,
            ) {
            }

            public function warmUp(): void
            {
                foreach ($this->declaredRoles as $role) {
                    $this->checkAndCreateCredential($role, 'TEST', $role);
                }
            }
        };
    }

    /**
     * @param CredentialWarmupInterface[] $warmuppers
     */
    private function makeWarmupCredentialService(array $warmuppers): WarmupCredentialService
    {
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) {
            $this->sentRoles = array_column(json_decode($options['body'], true), 'role');

            return new MockResponse('{}');
        });

        $parameterBag = new ParameterBag([
            'lle_credential.client_url' => 'https://crudit-studio.example',
            'lle_credential.project_code' => 'PROJECT',
            'lle_credential.project_token' => 'token',
            'locales' => ['fr'],
        ]);

        $cache = $this->createMock(CacheItemPoolInterface::class);
        $cache->method('getItem')->willReturn($this->createMock(CacheItemInterface::class));

        return new WarmupCredentialService(
            $warmuppers,
            $parameterBag,
            new ClientService(
                $parameterBag,
                $httpClient,
                $this->createMock(NormalizerInterface::class),
                $this->createMock(Security::class),
                new RequestStack(),
                'prod',
            ),
            $this->entityManager,
            $this->createMock(NormalizerInterface::class),
            $cache,
            $this->createMock(TranslatorInterface::class),
            $this->credentialFactory,
        );
    }

    public function testWarmupOnlySendsTheRolesDeclaredByTheWarmuppers(): void
    {
        $this->credentialRepository->method('findOneBy')->willReturnCallback(
            fn(array $criteria): Credential => $this->makeCredential($criteria['role']),
        );
        $this->credentialRepository->expects(self::never())->method('findAll');
        $this->credentialRepository->expects(self::once())
            ->method('findBy')
            ->with(['role' => ['ROLE_A', 'ROLE_B']])
            ->willReturn([$this->makeCredential('ROLE_A'), $this->makeCredential('ROLE_B')]);

        $this->makeWarmupCredentialService([
            $this->makeWarmupper(['ROLE_A']),
            $this->makeWarmupper(['ROLE_B', 'ROLE_A']),
        ])->warmup();

        self::assertSame(['ROLE_A', 'ROLE_B'], $this->sentRoles);
    }

    public function testWarmupForgetsTheRolesDeclaredByAPreviousWarmup(): void
    {
        $this->credentialFactory->markAsDeclared('ROLE_OLD');
        $this->credentialRepository->method('findOneBy')->willReturnCallback(
            fn(array $criteria): Credential => $this->makeCredential($criteria['role']),
        );
        $this->credentialRepository->expects(self::once())
            ->method('findBy')
            ->with(['role' => ['ROLE_A']])
            ->willReturn([$this->makeCredential('ROLE_A')]);

        $this->makeWarmupCredentialService([$this->makeWarmupper(['ROLE_A'])])->warmup();

        self::assertSame(['ROLE_A'], $this->sentRoles);
    }

    public function testWarmupSendsEveryLocalCredentialWhenNoWarmupperDeclaresAnyRole(): void
    {
        $this->credentialRepository->expects(self::never())->method('findBy');
        $this->credentialRepository->expects(self::once())
            ->method('findAll')
            ->willReturn([$this->makeCredential('ROLE_LOCAL')]);

        $this->makeWarmupCredentialService([])->warmup();

        self::assertSame(['ROLE_LOCAL'], $this->sentRoles);
    }
}
