<?php

namespace Lle\CredentialBundle\Tests\Service;

use Doctrine\ORM\EntityManagerInterface;
use Lle\CredentialBundle\Contracts\CredentialWarmupInterface;
use Lle\CredentialBundle\Entity\Credential;
use Lle\CredentialBundle\Entity\Group;
use Lle\CredentialBundle\Entity\GroupCredential;
use Lle\CredentialBundle\Exception\ProjectAlreadyInitializedException;
use Lle\CredentialBundle\Exception\RemoteApiException;
use Lle\CredentialBundle\Factory\CredentialFactory;
use Lle\CredentialBundle\Repository\CredentialRepository;
use Lle\CredentialBundle\Repository\GroupRepository;
use Lle\CredentialBundle\Service\ClientService;
use Lle\CredentialBundle\Service\InitCredentialService;
use Lle\CredentialBundle\Service\RightsCache;
use Lle\CredentialBundle\Service\WarmupCredentialService;
use PHPUnit\Framework\MockObject\MockObject;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class InitAndWarmupCredentialServiceTest extends TestCase
{
    private ClientService&MockObject $client;

    private ArrayAdapter $pool;

    private EntityManagerInterface&MockObject $em;

    private NormalizerInterface&MockObject $normalizer;

    private TranslatorInterface&MockObject $translator;

    protected function setUp(): void
    {
        $this->client = $this->createMock(ClientService::class);
        $this->pool = new ArrayAdapter();
        $version = $this->pool->getItem(RightsCache::KEY_VERSION);
        $version->set('v1');
        $this->pool->save($version);

        $credential = (new Credential())
            ->setRole('ROLE_ORDER_EDIT')
            ->setSection('ORDER')
            ->setLabel('role.order.edit')
            ->setStatusList(['OPEN'])
            ->setVisible(true);

        $credentialRepository = $this->createMock(CredentialRepository::class);
        $credentialRepository->method('findAllOrdered')->willReturn([$credential]);
        $credentialRepository->method('findAll')->willReturn([$credential]);
        $groupRepository = $this->createMock(GroupRepository::class);
        $groupRepository->method('findAllOrdered')->willReturn([(new Group())->setName('A')]);
        $groupCredentialRepository = $this->createMock(\Doctrine\ORM\EntityRepository::class);
        $groupCredentialRepository->method('findAll')->willReturn([new GroupCredential()]);

        $this->em = $this->createMock(EntityManagerInterface::class);
        $this->em->method('getRepository')->willReturnCallback(fn(string $class) => match ($class) {
            Credential::class => $credentialRepository,
            Group::class => $groupRepository,
            default => $groupCredentialRepository,
        });

        $this->normalizer = $this->createMock(NormalizerInterface::class);
        $this->normalizer->method('normalize')->willReturn([]);
        $this->translator = $this->createMock(TranslatorInterface::class);
        $this->translator->method('trans')->willReturnCallback(
            fn(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string => $id . '@' . $locale
        );
    }

    private function versionWasReset(): bool
    {
        return $this->pool->getItem(RightsCache::KEY_VERSION)->get() !== 'v1';
    }

    private function makeInit(): InitCredentialService
    {
        return new InitCredentialService(
            new ParameterBag(['locales' => ['fr', 'en']]),
            $this->em,
            $this->normalizer,
            $this->client,
            new RightsCache($this->pool),
            $this->translator,
        );
    }

    /**
     * @param iterable<CredentialWarmupInterface> $warmuppers
     */
    private function makeWarmup(iterable $warmuppers = []): WarmupCredentialService
    {
        return new WarmupCredentialService(
            $warmuppers,
            new ParameterBag(['locales' => ['fr', 'en']]),
            $this->client,
            $this->em,
            $this->normalizer,
            new RightsCache($this->pool),
            $this->translator,
            new CredentialFactory($this->em),
        );
    }

    public function testInitSendsTheCredentialsWithTheirTranslationsThenResetsTheCache(): void
    {
        $this->client->expects($this->once())->method('init')->with($this->callback(function (array $data): bool {
            $credential = $data['credentials'][0];

            return $credential['role'] === 'ROLE_ORDER_EDIT'
                && $credential['statusList'] === ['OPEN']
                && $credential['labelTranslations'] === ['fr' => 'role.order.edit@fr', 'en' => 'role.order.edit@en']
                && array_key_exists('groups', $data)
                && array_key_exists('groupCredentials', $data);
        }));

        $this->makeInit()->init();

        $this->assertTrue($this->versionWasReset());
    }

    public function testInitDoesNotResetTheCacheWhenTheRemoteRefuses(): void
    {
        $this->client->method('init')->willThrowException(new ProjectAlreadyInitializedException('exists'));

        try {
            $this->makeInit()->init();
            $this->fail('ProjectAlreadyInitializedException expected');
        } catch (ProjectAlreadyInitializedException) {
        }

        $this->assertFalse($this->versionWasReset());
    }

    public function testWarmupRunsEveryWarmupperThenSendsTheCredentialsAndResetsTheCache(): void
    {
        $calls = [];
        $warmupper = $this->createMock(CredentialWarmupInterface::class);
        $warmupper->expects($this->once())->method('warmup')->willReturnCallback(function () use (&$calls): void {
            $calls[] = 'warmupper';
        });
        $this->client->expects($this->once())->method('warmup')->willReturnCallback(
            function (array $credentials) use (&$calls): void {
                $calls[] = 'client:' . $credentials[0]['role'];
            }
        );

        $this->makeWarmup([$warmupper])->warmup();

        $this->assertSame(['warmupper', 'client:ROLE_ORDER_EDIT'], $calls);
        $this->assertTrue($this->versionWasReset());
    }

    public function testWarmupDoesNotResetTheCacheWhenTheRemoteFails(): void
    {
        $this->client->method('warmup')->willThrowException(new RemoteApiException('boom'));

        try {
            $this->makeWarmup()->warmup();
            $this->fail('RemoteApiException expected');
        } catch (RemoteApiException) {
        }

        $this->assertFalse($this->versionWasReset());
    }
}
