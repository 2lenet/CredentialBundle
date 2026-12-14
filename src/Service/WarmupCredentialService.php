<?php

namespace Lle\CredentialBundle\Service;

use Doctrine\ORM\EntityManagerInterface;
use Lle\CredentialBundle\Entity\Credential;
use Lle\CredentialBundle\Exception\ConfigurationClientUrlNotDefinedException;
use Lle\CredentialBundle\Exception\ConfigurationProjectCodeNotDefinedException;
use Lle\CredentialBundle\Exception\ConfigurationProjectTokenNotDefinedException;
use Lle\CredentialBundle\Factory\CredentialFactory;
use Psr\Cache\CacheItemPoolInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Lle\CredentialBundle\Exception\RemoteApiException;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class WarmupCredentialService
{
    use CredentialServiceTrait;

    public function __construct(
        #[AutowireIterator('credential.warmup')] protected iterable $warmuppers,
        protected ParameterBagInterface $parameterBag,
        protected ClientService $client,
        protected EntityManagerInterface $em,
        protected NormalizerInterface $normalizer,
        protected CacheItemPoolInterface $cache,
        protected TranslatorInterface $translator,
        protected CredentialFactory $credentialFactory,
    ) {
    }

    /**
     * @throws ConfigurationProjectTokenNotDefinedException
     * @throws RemoteApiException
     * @throws ConfigurationClientUrlNotDefinedException
     * @throws ConfigurationProjectCodeNotDefinedException
     */
    public function warmup(): void
    {
        $this->credentialFactory->resetDeclaredRoles();

        foreach ($this->warmuppers as $warmup) {
            $warmup->warmup();
        }

        $credentialRepository = $this->em->getRepository(Credential::class);
        $declaredRoles = $this->credentialFactory->getDeclaredRoles();
        $credentials = $this->getCredentials(
            $declaredRoles !== []
                ? $credentialRepository->findBy(['role' => $declaredRoles])
                : $credentialRepository->findAll()
        );
        $this->client->warmup($credentials);

        $this->resetCache();
    }
}
