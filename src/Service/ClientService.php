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
     * @throws ConfigurationClientUrlNotDefinedException
     * @throws ConfigurationProjectCodeNotDefinedException
     * @throws ConfigurationProjectTokenNotDefinedException
     * @throws RemoteApiException
     */
    public function load(): array
    {
        $this->checkClientConfig();

        $response = $this->call('GET', $this->endpoint('pull'));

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

        $this->call('POST', $this->endpoint('warmup'), body: json_encode($credentials));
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

        $response = $this->send('POST', $this->endpoint('init'), body: json_encode($data, JSON_PRETTY_PRINT));

        try {
            if ($response->getStatusCode() === Response::HTTP_BAD_REQUEST) {
                throw new ProjectAlreadyInitializedException(
                    $this->sanitizeRemoteMessage($response->getContent(false))
                );
            }
        } catch (TransportExceptionInterface $e) {
            throw $this->transportError($e);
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

        $this->call('POST', $this->endpoint('toggle-group', (string) (int) $check), $this->groupQuery($group));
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

        $this->call('POST', $this->endpoint('toggle-section', $section, (string) (int) $check), $this->groupQuery($group));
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

        $this->call(
            'POST',
            $this->endpoint('toggle-credential', (string) $credential->getRole(), (string) (int) $check),
            $this->groupQuery($group),
        );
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

        $this->call(
            'POST',
            $this->endpoint('allow-status', (string) $credential->getRole(), (string) (int) $check),
            $this->groupQuery($group),
        );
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

        $this->call(
            'POST',
            $this->endpoint('allow-for-status', (string) $credential->getRole(), $status, (string) (int) $check),
            $this->groupQuery($group),
        );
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

        $this->call('POST', $this->endpoint('group/create'), body: $this->encodeGroup($group));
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

        $this->call(
            'POST',
            $this->endpoint('group/edit'),
            [self::QUERY_PARAMETER_GROUP_NAME => $oldName],
            $this->encodeGroup($group),
        );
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

        $this->call('DELETE', $this->endpoint('group/delete'), $this->groupQuery($group));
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

        $this->call('POST', $this->endpoint('group/sync'), body: json_encode($groups));
    }

    /**
     * /api/project/{action}/{projectCode}/{segments...}, every segment url-encoded.
     */
    private function endpoint(string $action, string ...$segments): string
    {
        $path = '/api/project/' . $action . '/' . rawurlencode((string) $this->projectCode);
        foreach ($segments as $segment) {
            $path .= '/' . rawurlencode($segment);
        }

        return $path;
    }

    /**
     * Free-text identifiers (a group name may contain a "/") travel in the query string: a path
     * segment cannot carry one, and %2F never survives routing.
     *
     * @return array<string, string>
     */
    private function groupQuery(Group $group): array
    {
        return [self::QUERY_PARAMETER_GROUP_NAME => (string) $group->getName()];
    }

    private function encodeGroup(Group $group): string|false
    {
        return json_encode($this->normalizer->normalize($group, 'array', [
            'groups' => Group::GROUP_API_GROUP,
        ]));
    }

    /**
     * Sends the request and turns an error answer into a RemoteApiException.
     *
     * @param array<string, string> $query
     *
     * @throws RemoteApiException
     */
    private function call(string $method, string $path, array $query = [], string|false|null $body = null): ResponseInterface
    {
        $response = $this->send($method, $path, $query, $body);
        $this->throwIfRemoteError($response);

        return $response;
    }

    /**
     * Every call carries the project token, so it never goes out over a clear-text connection to a
     * remote host and is never replayed to another host through a redirect.
     *
     * @param array<string, string> $query
     *
     * @throws RemoteApiException
     */
    private function send(string $method, string $path, array $query = [], string|false|null $body = null): ResponseInterface
    {
        $url = $this->buildUrl($path, $query);
        $this->assertSecureUrl($url);

        $headers = ['Authorization' => $this->projectToken, ...$this->getActorHeaders()];
        if ($method === 'POST') {
            $headers['Content-Type'] = 'application/json';
        }

        $options = ['headers' => $headers, 'max_redirects' => 0];
        if ($body !== null && $body !== false) {
            $options['body'] = $body;
        }

        try {
            return $this->client->request($method, $url, $options);
        } catch (TransportExceptionInterface $e) {
            throw $this->transportError($e);
        }
    }

    /**
     * Plain http is only accepted towards the local machine or an internal single-label host name
     * (Docker service, e.g. http://remote-repository), or outside of production.
     *
     * @throws RemoteApiException
     */
    private function assertSecureUrl(string $url): void
    {
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));
        if ($scheme === 'https') {
            return;
        }

        $host = strtolower(trim((string) parse_url($url, PHP_URL_HOST), '[]'));
        $isInternal = $host === 'localhost' || $host === '127.0.0.1' || $host === '::1'
            || ($host !== '' && !str_contains($host, '.') && !str_contains($host, ':'));

        if ($scheme === 'http' && ($isInternal || in_array($this->environment, ['dev', self::TEST_ENVIRONMENT], true))) {
            return;
        }

        throw new RemoteApiException(
            'The remote repository url must use https (http is only accepted for localhost, '
            . 'a single-label host name or the dev and test environments).'
        );
    }

    /**
     * The message of a transport error contains the url and the project code: it is kept out of the
     * message shown to users, but stays reachable through getPrevious() for the logs.
     */
    private function transportError(TransportExceptionInterface $e): RemoteApiException
    {
        return new RemoteApiException('Unable to reach the remote repository.', 0, $e);
    }

    /**
     * A message written by the remote repository is displayed to users: bound its size and drop
     * control characters and markup.
     */
    private function sanitizeRemoteMessage(string $message): string
    {
        $message = strip_tags($message);
        $message = (string) preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $message);

        return trim(mb_substr($message, 0, 200));
    }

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
            if ($statusCode >= 300 && $statusCode < 400) {
                // redirections are not followed (see request()): do not take a 3xx for a success
                throw new RemoteApiException('Unexpected redirection from the remote repository.');
            }
            if ($statusCode >= 400) {
                $body = json_decode($response->getContent(false), true);
                $message = is_array($body) && is_string($body['message'] ?? null) ? $body['message'] : '';

                throw new RemoteApiException($this->sanitizeRemoteMessage($message) ?: 'Remote API error.');
            }
        } catch (TransportExceptionInterface $e) {
            throw $this->transportError($e);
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
