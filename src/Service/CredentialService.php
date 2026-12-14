<?php

namespace Lle\CredentialBundle\Service;

use Lle\CredentialBundle\Entity\Credential;
use Lle\CredentialBundle\Entity\Group;
use Lle\CredentialBundle\Entity\GroupCredential;
use Lle\CredentialBundle\Exception\ConfigurationClientUrlNotDefinedException;
use Lle\CredentialBundle\Exception\ConfigurationProjectCodeNotDefinedException;
use Lle\CredentialBundle\Exception\ConfigurationProjectTokenNotDefinedException;
use Lle\CredentialBundle\Exception\RemoteApiException;
use Lle\CredentialBundle\Factory\CredentialFactory;
use Lle\CredentialBundle\Factory\GroupCredentialFactory;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Lle\CredentialBundle\Exception\CredentialException;

class CredentialService
{
    private const int MAX_ROLES_IN_MESSAGE = 5;

    public function __construct(
        protected EntityManagerInterface $em,
        protected GroupCredentialFactory $groupCredentialFactory,
        protected CredentialFactory $credentialFactory,
        protected ClientService $client,
        protected RightsCache $rightsCache,
        protected ?LoggerInterface $logger = null,
    ) {
    }

    /**
     * @throws ConfigurationProjectTokenNotDefinedException
     * @throws RemoteApiException
     * @throws ConfigurationClientUrlNotDefinedException
     * @throws ConfigurationProjectCodeNotDefinedException
     *
     * @param list<Credential>|null $only restricts the change to these credentials (null: all of them)
     */
    public function toggleGroup(Group $group, bool $check, ?array $only = null): void
    {
        $credentials = $only ?? $this->em->getRepository(Credential::class)->findAll();
        $groupCredentials = $this->em->getRepository(GroupCredential::class)->findBy(
            $only === null ? ['groupe' => $group] : ['groupe' => $group, 'credential' => $only],
        );

        $this->createMissingGroupCredentials($groupCredentials, $credentials, $group);
        $changes = $this->checkGroupCredentials($groupCredentials, $check);

        // the local change is committed: purge before the remote call, which may throw
        $this->rightsCache->reset();
        $this->logChange('toggle_group', $group, $check, $changes, $only === null ? [] : ['restricted' => true]);

        $this->callRemote('toggle_group', $group, $only === null
            ? fn() => $this->client->toggleGroup($group, $check)
            : fn() => $this->toggleEachRemotely($only, $group, $check));
    }

    /**
     * @throws ConfigurationProjectTokenNotDefinedException
     * @throws RemoteApiException
     * @throws ConfigurationClientUrlNotDefinedException
     * @throws ConfigurationProjectCodeNotDefinedException
     *
     * @param list<Credential>|null $only restricts the change to these credentials (null: the whole section)
     */
    public function toggleSection(string $section, Group $group, bool $check, ?array $only = null): void
    {
        $credentials = $only ?? $this->em->getRepository(Credential::class)->findBy([
            'section' => $section
        ]);
        $groupCredentials = $this->em->getRepository(GroupCredential::class)->findBy([
            'groupe' => $group,
            'credential' => $credentials
        ]);

        $this->createMissingGroupCredentials($groupCredentials, $credentials, $group);
        $changes = $this->checkGroupCredentials($groupCredentials, $check);

        // the local change is committed: purge before the remote call, which may throw
        $this->rightsCache->reset();
        $this->logChange('toggle_section', $group, $check, $changes, ['section' => $section, 'restricted' => $only !== null]);

        $this->callRemote('toggle_section', $group, $only === null
            ? fn() => $this->client->toggleSection($section, $group, $check)
            : fn() => $this->toggleEachRemotely($only, $group, $check));
    }

    /**
     * @throws ConfigurationProjectTokenNotDefinedException
     * @throws RemoteApiException
     * @throws ConfigurationClientUrlNotDefinedException
     * @throws ConfigurationProjectCodeNotDefinedException
     */
    public function toggleCredential(Credential $credential, Group $group, bool $check): void
    {
        $groupCredentials = $this->em->getRepository(GroupCredential::class)->findBy([
            'groupe' => $group,
            'credential' => $credential
        ]);

        $this->createMissingGroupCredentials($groupCredentials, [$credential], $group);
        $changes = $this->checkGroupCredentials($groupCredentials, $check);

        // the local change is committed: purge before the remote call, which may throw
        $this->rightsCache->reset();
        $this->logChange('toggle_credential', $group, $check, $changes);

        $this->callRemote('toggle_credential', $group, fn() => $this->client->toggleCredential($credential, $group, $check));
    }

    /**
     * @throws ConfigurationProjectTokenNotDefinedException
     * @throws RemoteApiException
     * @throws ConfigurationClientUrlNotDefinedException
     * @throws ConfigurationProjectCodeNotDefinedException
     */
    public function allowStatus(Credential $credential, Group $group, bool $check): void
    {
        $groupCredentials = $this->em->getRepository(GroupCredential::class)->findBy([
            'groupe' => $group,
            'credential' => $credential
        ]);

        $this->createMissingGroupCredentials($groupCredentials, [$credential], $group);
        $changes = $this->allowStatusGroupCredentials($groupCredentials, $check);

        // the local change is committed: purge before the remote call, which may throw
        $this->rightsCache->reset();
        $this->logChange('allow_status', $group, $check, $changes, ['field' => 'statusAllowed']);

        $this->callRemote('allow_status', $group, fn() => $this->client->allowStatus($credential, $group, $check));
    }

    /**
     * @throws ConfigurationProjectTokenNotDefinedException
     * @throws RemoteApiException
     * @throws ConfigurationClientUrlNotDefinedException
     * @throws ConfigurationProjectCodeNotDefinedException
     */
    public function allowForStatus(Credential $credential, Group $group, string $status, bool $check): void
    {
        $credentialForStatus = $this->em->getRepository(Credential::class)->findOneBy([
            'role' => $credential->getRole() . '_' . strtoupper($status)
        ]);
        if (!$credentialForStatus) {
            $credentialForStatus = $this->credentialFactory->create(
                $credential->getRole() . '_' . strtoupper($status),
                $credential->getSection(),
                $credential->getLabel(),
                visible: false,
            );

            $this->em->persist($credentialForStatus);
            $this->em->flush();
        }

        $groupCredentials = $this->em->getRepository(GroupCredential::class)->findBy([
            'groupe' => $group,
            'credential' => $credentialForStatus
        ]);

        $this->createMissingGroupCredentials($groupCredentials, [$credentialForStatus], $group);
        $changes = $this->checkGroupCredentials($groupCredentials, $check);

        // the local change is committed: purge before the remote call, which may throw
        $this->rightsCache->reset();
        $this->logChange('allow_for_status', $group, $check, $changes, ['status' => $status]);

        $this->callRemote(
            'allow_for_status',
            $group,
            fn() => $this->client->allowForStatus($credential, $group, $status, $check),
        );
    }

    /**
     * The remote repository has no endpoint for "these roles only": one call per role instead of the bulk one.
     * A failure does not stop the loop (the remote repository gets as many roles as possible); the error is
     * thrown at the end and names the roles left out of sync.
     *
     * @param list<Credential> $credentials
     *
     * @throws RemoteApiException
     */
    private function toggleEachRemotely(array $credentials, Group $group, bool $check): void
    {
        $unsynchronized = [];
        $first = null;
        foreach ($credentials as $credential) {
            try {
                $this->client->toggleCredential($credential, $group, $check);
            } catch (RemoteApiException $e) {
                $first ??= $e;
                $unsynchronized[] = (string) $credential->getRole();
            }
        }

        if ($first !== null) {
            $this->logger?->warning('Roles not synchronized with the remote repository.', [
                'group' => $group->getName(),
                'roles' => $unsynchronized,
            ]);

            // the message ends up in a toast: the full list is in the log above
            $shown = array_slice($unsynchronized, 0, self::MAX_ROLES_IN_MESSAGE);
            throw new RemoteApiException(
                sprintf(
                    '%d role(s) not synchronized: %s%s. %s',
                    count($unsynchronized),
                    implode(', ', $shown),
                    count($unsynchronized) > count($shown) ? '…' : '',
                    $first->getMessage(),
                ),
                0,
                $first,
            );
        }
    }

    /**
     * @param GroupCredential[] $groupCredentials
     * @param Credential[] $credentials
     */
    public function createMissingGroupCredentials(array &$groupCredentials, array $credentials, Group $group): void
    {
        $existingsGroupCredentials = [];
        foreach ($groupCredentials as $groupCredential) {
            $existingsGroupCredentials[(string) $groupCredential->getCredential()?->getRole()] = $groupCredential;
        }

        foreach ($credentials as $credential) {
            if (!array_key_exists((string)$credential->getRole(), $existingsGroupCredentials)) {
                $groupCredential = $this->groupCredentialFactory->create($group, $credential);

                $this->em->persist($groupCredential);

                $groupCredentials[(string) $credential->getRole()] = $groupCredential;
            }
        }

        $this->em->flush();
    }

    /**
     * @param GroupCredential[] $groupCredentials
     *
     * @return array<string, array{bool, bool}> role => [old value, new value], only for what actually changed
     */
    public function checkGroupCredentials(array $groupCredentials, bool $check): array
    {
        $changes = [];
        foreach ($groupCredentials as $groupCredential) {
            $old = (bool) $groupCredential->isAllowed();
            if ($old !== $check) {
                $changes[(string) $groupCredential->getCredential()?->getRole()] = [$old, $check];
            }
            $groupCredential->setAllowed($check);
        }

        $this->em->flush();

        return $changes;
    }

    /**
     * @param GroupCredential[] $groupCredentials
     *
     * @return array<string, array{bool, bool}> role => [old value, new value], only for what actually changed
     */
    public function allowStatusGroupCredentials(array $groupCredentials, bool $check): array
    {
        $changes = [];
        foreach ($groupCredentials as $groupCredential) {
            $old = (bool) $groupCredential->isStatusAllowed();
            if ($old !== $check) {
                $changes[(string) $groupCredential->getCredential()?->getRole()] = [$old, $check];
            }
            $groupCredential->setStatusAllowed($check);
        }

        $this->em->flush();

        return $changes;
    }

    /**
     * Local audit trail of the rights changes (who, which group, which roles, old and new value).
     *
     * @param array<string, array{bool, bool}> $changes
     * @param array<string, mixed> $context
     */
    private function logChange(string $action, Group $group, bool $check, array $changes, array $context = []): void
    {
        $actor = $this->client->getActorHeaders();

        $this->logger?->info('Credential rights changed.', [
            'action' => $action,
            'group' => $group->getName(),
            'requested' => $check,
            'changed' => count($changes),
            'roles' => array_map(fn(array $change): string => ($change[0] ? 'true' : 'false') . ' -> ' . ($change[1] ? 'true' : 'false'), $changes),
            'actor' => $actor['X-Credential-Actor'] ?? null,
            'ip' => $actor['X-Credential-Actor-Ip'] ?? null,
            ...$context,
        ]);
    }

    /**
     * The local change is already committed when the remote call fails: leave a trace so that the
     * drift between the local matrix and the remote repository can be detected.
     *
     * @param callable(): void $call
     *
     * @throws CredentialException
     */
    private function callRemote(string $action, Group $group, callable $call): void
    {
        try {
            $call();
        } catch (CredentialException $e) {
            $this->logger?->warning('Credential rights change not synchronized with the remote repository.', [
                'action' => $action,
                'group' => $group->getName(),
                'error' => $e->getMessage(),
            ]);

            throw $e;
        }
    }
}
