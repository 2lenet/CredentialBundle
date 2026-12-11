<?php

namespace Lle\CredentialBundle\Tests\Service;

use Lle\CredentialBundle\Entity\Credential;
use Lle\CredentialBundle\Entity\Group;
use Lle\CredentialBundle\Service\ClientService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\ParameterBag\ParameterBag;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Serializer\Normalizer\NormalizerInterface;
use Lle\CredentialBundle\Exception\RemoteApiException;

class ClientServiceTest extends TestCase
{
    private function makeClientService(
        string $environment,
        MockHttpClient $httpClient,
        string $clientUrl = 'https://crudit-studio.example',
    ): ClientService
    {
        $normalizer = $this->createMock(NormalizerInterface::class);
        $normalizer->method('normalize')->willReturn(['name' => 'SUPER_ADMIN']);

        return new ClientService(
            new ParameterBag([
                'lle_credential.client_url' => $clientUrl,
                'lle_credential.project_code' => 'PROJECT',
                'lle_credential.project_token' => 'token',
            ]),
            $httpClient,
            $normalizer,
            $this->createMock(Security::class),
            new RequestStack(),
            $environment,
        );
    }

    private function makeGroup(string $name = 'SUPER_ADMIN'): Group
    {
        $group = new Group();
        $group->setName($name);

        return $group;
    }

    public function testCreateGroupDoesNotReachTheRemoteFromTheTestEnvironment(): void
    {
        $httpClient = new MockHttpClient();

        $this->makeClientService('test', $httpClient)->createGroup($this->makeGroup());

        self::assertSame(0, $httpClient->getRequestsCount());
    }

    public function testWarmupDoesNotReachTheRemoteFromTheTestEnvironment(): void
    {
        $httpClient = new MockHttpClient();

        $this->makeClientService('test', $httpClient)->warmup([]);

        self::assertSame(0, $httpClient->getRequestsCount());
    }

    public function testCreateGroupReachesTheRemoteFromAnyOtherEnvironment(): void
    {
        $httpClient = new MockHttpClient(new MockResponse('{}'));

        $this->makeClientService('prod', $httpClient)->createGroup($this->makeGroup());

        self::assertSame(1, $httpClient->getRequestsCount());
    }

    public function testSyncGroupsRefusesToReachTheRemoteFromTheTestEnvironment(): void
    {
        $httpClient = new MockHttpClient();

        self::expectException(RemoteApiException::class);

        try {
            $this->makeClientService('test', $httpClient)->syncGroups([]);
        } finally {
            self::assertSame(0, $httpClient->getRequestsCount());
        }
    }

    public function testSyncGroupsReachesTheRemoteFromAnyOtherEnvironment(): void
    {
        $httpClient = new MockHttpClient(new MockResponse('{}'));

        $this->makeClientService('prod', $httpClient)->syncGroups([]);

        self::assertSame(1, $httpClient->getRequestsCount());
    }

    public function testLoadStillReachesTheRemoteFromTheTestEnvironment(): void
    {
        $httpClient = new MockHttpClient(new MockResponse('{}'));

        $this->makeClientService('test', $httpClient)->load();

        self::assertSame(1, $httpClient->getRequestsCount());
    }

    public function testToggleGroupSendsTheGroupNameInTheQueryString(): void
    {
        $requestedUrl = null;
        $httpClient = new MockHttpClient(function (string $method, string $url) use (&$requestedUrl) {
            $requestedUrl = $url;

            return new MockResponse('{}');
        });

        $this->makeClientService('prod', $httpClient)->toggleGroup($this->makeGroup('admin/local'), true);

        self::assertSame(
            'https://crudit-studio.example/api/project/toggle-group/PROJECT/1?groupName=admin%2Flocal',
            $requestedUrl,
        );
    }

    public function testAllowForStatusSendsTheGroupNameInTheQueryString(): void
    {
        $requestedUrl = null;
        $httpClient = new MockHttpClient(function (string $method, string $url) use (&$requestedUrl) {
            $requestedUrl = $url;

            return new MockResponse('{}');
        });

        $credential = new Credential();
        $credential->setRole('ROLE_C');

        $this->makeClientService('prod', $httpClient)
            ->allowForStatus($credential, $this->makeGroup('admin/local'), 'A', false);

        self::assertSame(
            'https://crudit-studio.example/api/project/allow-for-status/PROJECT/ROLE_C/A/0?groupName=admin%2Flocal',
            $requestedUrl,
        );
    }

    public function testDeleteGroupSendsTheGroupNameInTheQueryString(): void
    {
        $requestedUrl = null;
        $httpClient = new MockHttpClient(function (string $method, string $url) use (&$requestedUrl) {
            $requestedUrl = $url;

            return new MockResponse('{}');
        });

        $this->makeClientService('prod', $httpClient)->deleteGroup($this->makeGroup('admin/local'));

        self::assertSame(
            'https://crudit-studio.example/api/project/group/delete/PROJECT?groupName=admin%2Flocal',
            $requestedUrl,
        );
    }

    public function testEditGroupSendsTheOldGroupNameInTheQueryString(): void
    {
        $requestedUrl = null;
        $httpClient = new MockHttpClient(function (string $method, string $url) use (&$requestedUrl) {
            $requestedUrl = $url;

            return new MockResponse('{}');
        });

        $this->makeClientService('prod', $httpClient)->editGroup('admin/local', $this->makeGroup('admin/remote'));

        self::assertSame(
            'https://crudit-studio.example/api/project/group/edit/PROJECT?groupName=admin%2Flocal',
            $requestedUrl,
        );
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function insecureUrls(): iterable
    {
        yield 'http on a public host in prod' => ['prod', 'http://crudit-studio.example'];
        yield 'http on an ip address in prod' => ['prod', 'http://10.0.0.5'];
        yield 'unknown scheme' => ['dev', 'ftp://crudit-studio.example'];
    }

    #[DataProvider('insecureUrls')]
    public function testInsecureClientUrlIsRefusedBeforeAnyRequest(string $environment, string $url): void
    {
        $httpClient = new MockHttpClient(new MockResponse('{}'));

        try {
            $this->makeClientService($environment, $httpClient, $url)->load();
            self::fail('RemoteApiException expected');
        } catch (RemoteApiException $e) {
            self::assertStringContainsString('https', $e->getMessage());
        }

        self::assertSame(0, $httpClient->getRequestsCount(), 'the token must not be sent');
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function acceptedUrls(): iterable
    {
        yield 'https' => ['prod', 'https://crudit-studio.example'];
        yield 'docker service name' => ['prod', 'http://remote-repository'];
        yield 'localhost' => ['prod', 'http://localhost:8080'];
        yield 'loopback' => ['prod', 'http://127.0.0.1'];
        yield 'http in dev' => ['dev', 'http://crudit-studio.example'];
    }

    #[DataProvider('acceptedUrls')]
    public function testSecureOrInternalClientUrlIsAccepted(string $environment, string $url): void
    {
        $httpClient = new MockHttpClient(new MockResponse('{}'));

        $this->makeClientService($environment, $httpClient, $url)->load();

        self::assertSame(1, $httpClient->getRequestsCount());
    }

    public function testRedirectionsAreNotFollowed(): void
    {
        $maxRedirects = null;
        $httpClient = new MockHttpClient(function (string $method, string $url, array $options) use (&$maxRedirects) {
            $maxRedirects = $options['max_redirects'];

            return new MockResponse('', ['http_code' => 302, 'response_headers' => ['Location: https://evil.example']]);
        });

        try {
            $this->makeClientService('prod', $httpClient)->load();
            self::fail('RemoteApiException expected');
        } catch (RemoteApiException $e) {
            self::assertStringContainsString('redirection', $e->getMessage());
        }

        self::assertSame(0, $maxRedirects);
        self::assertSame(1, $httpClient->getRequestsCount());
    }

    public function testTransportErrorDoesNotLeakTheUrlInTheMessage(): void
    {
        $httpClient = new MockHttpClient(function (): never {
            throw new TransportException('Could not resolve host https://crudit-studio.example/api/project/pull/PROJECT');
        });

        try {
            $this->makeClientService('prod', $httpClient)->load();
            self::fail('RemoteApiException expected');
        } catch (RemoteApiException $e) {
            self::assertStringNotContainsString('crudit-studio', $e->getMessage());
            self::assertStringNotContainsString('PROJECT', $e->getMessage());
            self::assertInstanceOf(TransportException::class, $e->getPrevious());
        }
    }

    public function testRemoteErrorMessageIsBoundedAndStripped(): void
    {
        $message = "<script>alert(1)</script>bad\nline " . str_repeat('x', 500);
        $httpClient = new MockHttpClient(
            new MockResponse((string) json_encode(['message' => $message]), ['http_code' => 500])
        );

        try {
            $this->makeClientService('prod', $httpClient)->load();
            self::fail('RemoteApiException expected');
        } catch (RemoteApiException $e) {
            self::assertStringNotContainsString('<script>', $e->getMessage());
            self::assertStringNotContainsString("\n", $e->getMessage());
            self::assertLessThanOrEqual(200, mb_strlen($e->getMessage()));
        }
    }
}
