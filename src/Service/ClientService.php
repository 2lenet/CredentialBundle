<?php

namespace Lle\CredentialBundle\Service;

use Lle\CredentialBundle\Entity\Credential;
use Lle\CredentialBundle\Entity\Group;
use Lle\CredentialBundle\Exception\ConfigurationClientUrlNotDefinedException;
use Lle\CredentialBundle\Exception\ConfigurationProjectCodeNotDefinedException;
use Lle\CredentialBundle\Exception\ConfigurationProjectTokenNotDefinedException;
use Lle\CredentialBundle\Exception\ProjectAlreadyInitializedException;
use Lle\CredentialBundle\Exception\RemoteApiException;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBagInterface;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;

class ClientService
{
    private const string TEST_ENVIRONMENT = 'test';
    private const string QUERY_PARAMETER_GROUP_NAME = 'groupName';

    private ?string $clientUrl;
    private ?string $projectCode;
    private ?string $projectToken;

    public function __construct(
        protected ParameterBagInterface $parameterBag,
        protected HttpClientInterface $client,
        protected NormalizerInterface $normalizer,
        protected Security $security,
        protected RequestStack $requestStack,
        #[Autowire(param: 'kernel.environment')] protected string $environment = 'prod',
    )
    {
        /** @var ?string $clientUrl */
        $clientUrl = $this->parameterBag->get('lle_credential.client_url');
        $this->clientUrl = $clientUrl;

        /** @var ?string $projectCode */
        $projectCode = $this->parameterBag->get('lle_credential.project_code');
        $this->projectCode = $projectCode;

        /** @var ?string $projectToken */
        $projectToken = $this->parameterBag->get('lle_credential.project_token');
        $this->projectToken = $projectToken ? 'Bearer ' . $projectToken : $projectToken;
    }

    /**
     * Best-effort identification of the end user behind a call, forwarded to crudit-studio for its
     * audit trail. Both are naturally absent in CLI contexts (e.g. lle:credential:load), since a
     * scheduled sync isn't attributable to a person. Older crudit-studio versions simply ignore these.
     *
     * @return array<string, string>
     */
    public function getActorHeaders(): array
    {
        $headers = [];

        $user = $this->security->getUser();
        if ($user) {
            $headers['X-Credential-Actor'] = $user->getUserIdentifier();
        }

        $ip = $this->requestStack->getCurrentRequest()?->getClientIp();
        if ($ip) {
            $headers['X-Credential-Actor-Ip'] = $ip;
        }

        return $headers;
    }

    /**
     * @throws ConfigurationProjectCodeNotDefinedException
     * @throws ConfigurationClientUrlNotDefinedException
     * @throws RemoteApiException
     * @throws ConfigurationProjectTokenNotDefinedException
     */
    public function load(): array
    {
        $this->checkClientConfig();

        $response = $this->client->request(
            'GET',
            $this->buildUrl('/api/project/pull/' . rawurlencode((string)$this->projectCode)),
            [
                'headers' => [
                    'Authorization' => $this->projectToken,
                    ...$this->getActorHeaders(),
                ]
            ]
        );

        $this->throwIfRemoteError($response);

        $data = json_decode($response->getContent(false), true);
        if (!is_array($data)) {
            throw new RemoteApiException('Invalid response from the remote repository: JSON object expected.');
        }

        return $data;
    }

    /**
     * @throws ConfigurationClientUrlNotDefinedException
     * @throws ConfigurationProjectCodeNotDefinedException
     * @throws ConfigurationProjectTokenNotDefinedException
     * @throws RemoteApiException
     */
    public function warmup(array $credentials): void
    {
        if (!$this->shouldCallRemote()) {
            return;
        }

        $response = $this->client->request(
            'POST',
            $this->buildUrl('/api/project/warmup/' . rawurlencode((string)$this->projectCode)),
            [
                'headers' => [
                    'Content-Type' => 'application/json',
                    'Authorization' => $this->projectToken,
                    ...$this->getActorHeaders(),
                ],
                'body' => json_encode($credentials)
            ]
        );

        $this->throwIfRemoteError($response);
    }

    /**
     * @throws ConfigurationProjectCodeNotDefinedException
     * @throws ConfigurationClientUrlNotDefinedException
     * @throws ProjectAlreadyInitializedException
     * @throws RemoteApiException
     * @throws ConfigurationProjectTokenNotDefinedException
     */
    public function init(array $data): void
    {
        $this->checkClientConfig();

        $response = $this->client->request(
            'POST',
            $this->buildUrl('/api/project/init/' . rawurlencode((string)$this->projectCode)),
            [
                'headers' => [
                    'Content-Type' => 'application/json',
                    'Authorization' => $this->projectToken,
                    ...$this->getActorHeaders(),
                ],
                'body' => json_encode(
                    $data,
                    JSON_PRETTY_PRINT
                )
            ]
        );

        try {
            if ($response->getStatusCode() === Response::HTTP_BAD_REQUEST) {
                throw new ProjectAlreadyInitializedException($response->getContent(false));
            }
        } catch (TransportExceptionInterface $e) {
            throw new RemoteApiException($e->getMessage());
        }

        $this->throwIfRemoteError($response);
    }

    /**
     * @throws ConfigurationClientUrlNotDefinedException
     * @throws ConfigurationProjectCodeNotDefinedException
     * @throws ConfigurationProjectTokenNotDefinedException
     * @throws RemoteApiException
     */
    public function toggleGroup(Group $group, bool $check): void
    {
        if (!$this->shouldCallRemote()) {
            return;
        }

        $response = $this->client->request(
            'POST',
            $this->buildUrl(
                '/api/project/toggle-group/'
                . rawurlencode((string)$this->projectCode)
                . '/'
                . ($check ? 1 : 0),
                [self::QUERY_PARAMETER_GROUP_NAME => (string)$group->getName()],
            ),
            [
                'headers' => [
                    'Content-Type' => 'application/json',
                    'Authorization' => $this->projectToken,
                    ...$this->getActorHeaders(),
                ],
            ]
        );

        $this->throwIfRemoteError($response);
    }

    /**
     * @throws ConfigurationClientUrlNotDefinedException
     * @throws ConfigurationProjectCodeNotDefinedException
     * @throws ConfigurationProjectTokenNotDefinedException
     * @throws RemoteApiException
     */
    public function toggleSection(string $section, Group $group, bool $check): void
    {
        if (!$this->shouldCallRemote()) {
            return;
        }

        $response = $this->client->request(
            'POST',
            $this->buildUrl(
                '/api/project/toggle-section/'
                . rawurlencode((string)$this->projectCode)
                . '/'
                . rawurlencode($section)
                . '/'
                . ($check ? 1 : 0),
                [self::QUERY_PARAMETER_GROUP_NAME => (string)$group->getName()],
            ),
            [
                'headers' => [
                    'Content-Type' => 'application/json',
                    'Authorization' => $this->projectToken,
                    ...$this->getActorHeaders(),
                ],
            ]
        );

        $this->throwIfRemoteError($response);
    }

    /**
     * @throws ConfigurationClientUrlNotDefinedException
     * @throws ConfigurationProjectCodeNotDefinedException
     * @throws ConfigurationProjectTokenNotDefinedException
     * @throws RemoteApiException
     */
    public function toggleCredential(Credential $credential, Group $group, bool $check): void
    {
        if (!$this->shouldCallRemote()) {
            return;
        }

        $response = $this->client->request(
            'POST',
            $this->buildUrl(
                '/api/project/toggle-credential/'
                . rawurlencode((string)$this->projectCode)
                . '/'
                . rawurlencode((string)$credential->getRole())
                . '/'
                . ($check ? 1 : 0),
                [self::QUERY_PARAMETER_GROUP_NAME => (string)$group->getName()],
            ),
            [
                'headers' => [
                    'Content-Type' => 'application/json',
                    'Authorization' => $this->projectToken,
                    ...$this->getActorHeaders(),
                ],
            ]
        );

        $this->throwIfRemoteError($response);
    }

    /**
     * @throws ConfigurationClientUrlNotDefinedException
     * @throws ConfigurationProjectCodeNotDefinedException
     * @throws ConfigurationProjectTokenNotDefinedException
     * @throws RemoteApiException
     */
    public function allowStatus(Credential $credential, Group $group, bool $check): void
    {
        if (!$this->shouldCallRemote()) {
            return;
        }

        $response = $this->client->request(
            'POST',
            $this->buildUrl(
                '/api/project/allow-status/'
                . rawurlencode((string)$this->projectCode)
                . '/'
                . rawurlencode((string)$credential->getRole())
                . '/'
                . ($check ? 1 : 0),
                [self::QUERY_PARAMETER_GROUP_NAME => (string)$group->getName()],
            ),
            [
                'headers' => [
                    'Content-Type' => 'application/json',
                    'Authorization' => $this->projectToken,
                    ...$this->getActorHeaders(),
                ],
            ]
        );

        $this->throwIfRemoteError($response);
    }

    /**
     * @throws ConfigurationClientUrlNotDefinedException
     * @throws ConfigurationProjectCodeNotDefinedException
     * @throws ConfigurationProjectTokenNotDefinedException
     * @throws RemoteApiException
     */
    public function allowForStatus(Credential $credential, Group $group, string $status, bool $check): void
    {
        if (!$this->shouldCallRemote()) {
            return;
        }

        $response = $this->client->request(
            'POST',
            $this->buildUrl(
                '/api/project/allow-for-status/'
                . rawurlencode((string)$this->projectCode)
                . '/'
                . rawurlencode((string)$credential->getRole())
                . '/'
                . rawurlencode($status)
                . '/'
                . ($check ? 1 : 0),
                [self::QUERY_PARAMETER_GROUP_NAME => (string)$group->getName()],
            ),
            [
                'headers' => [
                    'Content-Type' => 'application/json',
                    'Authorization' => $this->projectToken,
                    ...$this->getActorHeaders(),
                ],
            ]
        );

        $this->throwIfRemoteError($response);
    }

    /**
     * @throws ConfigurationClientUrlNotDefinedException
     * @throws ConfigurationProjectCodeNotDefinedException
     * @throws ConfigurationProjectTokenNotDefinedException
     * @throws RemoteApiException
     */
    public function createGroup(Group $group): void
    {
        if (!$this->shouldCallRemote()) {
            return;
        }

        $response = $this->client->request(
            'POST',
            $this->buildUrl('/api/project/group/create/' . rawurlencode((string)$this->projectCode)),
            [
                'headers' => [
                    'Content-Type' => 'application/json',
                    'Authorization' => $this->projectToken,
                    ...$this->getActorHeaders(),
                ],
                'body' => json_encode($this->normalizer->normalize($group, 'array', [
                    'groups' => Group::GROUP_API_GROUP,
                ])),
            ]
        );

        $this->throwIfRemoteError($response);
    }

    /**
     * @throws ConfigurationClientUrlNotDefinedException
     * @throws ConfigurationProjectCodeNotDefinedException
     * @throws ConfigurationProjectTokenNotDefinedException
     * @throws RemoteApiException
     */
    public function editGroup(string $oldName, Group $group): void
    {
        if (!$this->shouldCallRemote()) {
            return;
        }

        $response = $this->client->request(
            'POST',
            $this->buildUrl(
                '/api/project/group/edit/' . rawurlencode((string)$this->projectCode),
                [self::QUERY_PARAMETER_GROUP_NAME => $oldName],
            ),
            [
                'headers' => [
                    'Content-Type' => 'application/json',
                    'Authorization' => $this->projectToken,
                    ...$this->getActorHeaders(),
                ],
                'body' => json_encode($this->normalizer->normalize($group, 'array', [
                    'groups' => Group::GROUP_API_GROUP,
                ])),
            ]
        );

        $this->throwIfRemoteError($response);
    }

    /**
     * @throws ConfigurationClientUrlNotDefinedException
     * @throws ConfigurationProjectCodeNotDefinedException
     * @throws ConfigurationProjectTokenNotDefinedException
     * @throws RemoteApiException
     */
    public function deleteGroup(Group $group): void
    {
        if (!$this->shouldCallRemote()) {
            return;
        }

        $response = $this->client->request(
            'DELETE',
            $this->buildUrl(
                '/api/project/group/delete/' . rawurlencode((string)$this->projectCode),
                [self::QUERY_PARAMETER_GROUP_NAME => (string)$group->getName()],
            ),
            [
                'headers' => [
                    'Authorization' => $this->projectToken,
                    ...$this->getActorHeaders(),
                ],
            ]
        );

        $this->throwIfRemoteError($response);
    }

    /**
     * @throws ConfigurationClientUrlNotDefinedException
     * @throws ConfigurationProjectCodeNotDefinedException
     * @throws ConfigurationProjectTokenNotDefinedException
     * @throws RemoteApiException
     */
    public function syncGroups(array $groups): void
    {
        $this->checkClientConfig();

        if ($this->environment === self::TEST_ENVIRONMENT) {
            throw new RemoteApiException(
                'Refusing to sync groups to the remote repository from the test environment.'
            );
        }

        $response = $this->client->request(
            'POST',
            $this->buildUrl('/api/project/group/sync/' . rawurlencode((string)$this->projectCode)),
            [
                'headers' => [
                    'Content-Type' => 'application/json',
                    'Authorization' => $this->projectToken,
                    ...$this->getActorHeaders(),
                ],
                'body' => json_encode($groups),
            ]
        );

        $this->throwIfRemoteError($response);
    }

    /**
     * Free-text identifiers (a group name may contain a "/") travel in the query string: a path
     * segment cannot carry one, and %2F never survives routing.
     *
     * @param array<string, string> $query
     */
    private function buildUrl(string $path, array $query = []): string
    {
        $url = $this->clientUrl . $path;

        if ($query) {
            $url .= '?' . http_build_query($query);
        }

        return $url;
    }

    /**
     * @throws RemoteApiException
     */
    private function throwIfRemoteError(ResponseInterface $response): void
    {
        try {
            $statusCode = $response->getStatusCode();
            if ($statusCode >= 400) {
                $body = json_decode($response->getContent(false), true) ?? [];
                throw new RemoteApiException($body['message'] ?? 'Remote API error.');
            }
        } catch (TransportExceptionInterface $e) {
            throw new RemoteApiException($e->getMessage());
        }
    }

    /**
     * @throws ConfigurationClientUrlNotDefinedException
     * @throws ConfigurationProjectCodeNotDefinedException
     * @throws ConfigurationProjectTokenNotDefinedException
     */
    public function checkClientConfig(): void
    {
        if (!$this->clientUrl) {
            throw new ConfigurationClientUrlNotDefinedException();
        }

        if (!$this->projectCode) {
            throw new ConfigurationProjectCodeNotDefinedException();
        }

        if (!$this->projectToken) {
            throw new ConfigurationProjectTokenNotDefinedException();
        }
    }

    public function hasClientConfig(): bool
    {
        if (!$this->clientUrl || !$this->projectCode || !$this->projectToken) {
            return false;
        }

        return true;
    }

    /**
     * Returns false if no remote config is set at all (remote is optional).
     * Throws if config is partially set (misconfiguration).
     * Returns true if all config is present and valid.
     *
     * @throws ConfigurationClientUrlNotDefinedException
     * @throws ConfigurationProjectCodeNotDefinedException
     * @throws ConfigurationProjectTokenNotDefinedException
     */
    private function shouldCallRemote(): bool
    {
        if ($this->environment === self::TEST_ENVIRONMENT) {
            return false;
        }

        if (!$this->clientUrl && !$this->projectCode && !$this->projectToken) {
            return false;
        }

        $this->checkClientConfig();

        return true;
    }
}
