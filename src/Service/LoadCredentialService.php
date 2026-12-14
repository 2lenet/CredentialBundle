<?php

namespace Lle\CredentialBundle\Service;

use Lle\CredentialBundle\Exception\ConfigurationClientUrlNotDefinedException;
use Lle\CredentialBundle\Exception\ConfigurationProjectCodeNotDefinedException;
use Lle\CredentialBundle\Exception\ConfigurationProjectTokenNotDefinedException;
use Lle\CredentialBundle\Exception\RemoteApiException;
use Doctrine\ORM\EntityManagerInterface;
use Lle\CredentialBundle\Entity\Credential;
use Lle\CredentialBundle\Entity\GroupCredential;
use Lle\CredentialBundle\Factory\CredentialFactory;
use Lle\CredentialBundle\Factory\GroupCredentialFactory;
use Lle\CredentialBundle\Factory\GroupFactory;
use Lle\CredentialBundle\EventListener\GroupListener;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class LoadCredentialService
{
    use CredentialServiceTrait;

    public function __construct(
        protected ParameterBagInterface $parameterBag,
        protected EntityManagerInterface $em,
        protected RightsCache $rightsCache,
        protected CredentialFactory $credentialFactory,
        protected GroupFactory $groupFactory,
        protected GroupCredentialFactory $groupCredentialFactory,
        protected ClientService $client,
        protected TranslatorInterface $translator,
        protected GroupListener $groupListener,
        protected ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @throws RemoteApiException
     * @throws ConfigurationProjectCodeNotDefinedException
     * @throws ConfigurationClientUrlNotDefinedException
     * @throws ConfigurationProjectTokenNotDefinedException
     */
    public function load(): void
    {
        $credentials = $this->client->load();

        // nothing is deleted before the whole response is known to be usable
        $this->validate($credentials);

        $before = $this->allowedRights();

        // EntityManagerInterface::wrapInTransaction() does not exist on every supported doctrine/orm version
        $connection = $this->em->getConnection();
        $connection->beginTransaction();

        try {
            $this->em->getRepository(GroupCredential::class)->createQueryBuilder('g')->delete()->getQuery()->execute();
            $this->em->getRepository(Credential::class)->createQueryBuilder('c')->delete()->getQuery()->execute();

            $this->groupListener->disable();

            try {
                $this->loadCredentials($credentials['credentials']);
                $this->loadGroups($credentials['groups']);
                $this->loadGroupCredentials($credentials['group_credentials']);
            } finally {
                $this->groupListener->enable();
            }

            $connection->commit();
        } catch (\Throwable $e) {
            $connection->rollBack();
            $this->em->clear();

            throw $e;
        }

        // only once the transaction is committed, otherwise the cache would be rebuilt from the old data
        $this->rightsCache->reset();

        $after = $this->allowedRights();
        $this->logger?->warning('Rights replaced by the remote repository content.', [
            'granted' => count(array_diff_key($after, $before)),
            'revoked' => count(array_diff_key($before, $after)),
            'total' => count($after),
        ]);
    }

    /**
     * The granted rights as a set of "group|role" keys.
     *
     * @return array<string, true>
     */
    private function allowedRights(): array
    {
        // plain values, no entity: nothing stays managed by the EntityManager once the DQL deletes have run
        /** @var list<array{name: string, role: string}> $rows */
        $rows = $this->em->getRepository(GroupCredential::class)->createQueryBuilder('gc')
            ->select('g.name AS name', 'c.role AS role')
            ->join('gc.groupe', 'g')
            ->join('gc.credential', 'c')
            ->where('gc.allowed = true')
            ->getQuery()
            ->getArrayResult();

        $rights = [];
        foreach ($rows as $row) {
            $rights[$row['name'] . '|' . $row['role']] = true;
        }

        return $rights;
    }

    /**
     * @throws RemoteApiException
     */
    private function validate(array $data): void
    {
        $required = [
            'credentials' => 'role',
            'groups' => 'name',
            'group_credentials' => ['group', 'credential'],
        ];

        foreach ($required as $key => $fields) {
            if (!isset($data[$key]) || !is_array($data[$key])) {
                throw new RemoteApiException(sprintf('Invalid response from the remote repository: "%s" is missing.', $key));
            }

            foreach ($data[$key] as $index => $item) {
                foreach ((array) $fields as $field) {
                    if (!is_array($item) || !isset($item[$field]) || !is_string($item[$field]) || $item[$field] === '') {
                        throw new RemoteApiException(sprintf(
                            'Invalid response from the remote repository: "%s[%s]" has no valid "%s".',
                            $key,
                            $index,
                            $field,
                        ));
                    }
                }
            }
        }
    }

    public function loadCredentials(array $credentials): void
    {
        foreach ($credentials as $credential) {
            $this->credentialFactory->createFromArray($credential);
        }

        $this->em->flush();
    }

    public function loadGroups(array $groups): void
    {
        foreach ($groups as $group) {
            $this->groupFactory->createFromArray($group);
        }

        // GroupCredentialFactory looks the groups up by name: they must be in the database first
        $this->em->flush();
    }

    public function loadGroupCredentials(array $groupCredentials): void
    {
        foreach ($groupCredentials as $groupCredential) {
            $this->groupCredentialFactory->createFromArray($groupCredential);
        }

        $this->em->flush();
    }
}
