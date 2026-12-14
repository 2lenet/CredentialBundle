<?php

namespace Lle\CredentialBundle\Tests\Functional;

use Lle\CredentialBundle\Entity\GroupCredential;
use Lle\CredentialBundle\Exception\RemoteApiException;
use Lle\CredentialBundle\Service\ClientService;
use Lle\CredentialBundle\Service\CredentialService;
use Lle\CredentialBundle\Service\LoadCredentialService;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\User\InMemoryUser;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\HttpKernel\DependencyInjection\ServicesResetterInterface;

/**
 * The bundle inside a real kernel: routing, security, Twig, Doctrine and the voter working together.
 */
class AdminPageTest extends FunctionalTestCase
{
    public function testTheMatrixPageRendersGroupsSectionsAndTheRoutesForTheScript(): void
    {
        $this->createGroup('EDITOR');
        $this->createCredential('ROLE_ORDER_EDIT');
        $this->loginAs('admin');

        $this->client->request('GET', '/admin/credential/');

        self::assertResponseIsSuccessful();
        // Twig's js escaper writes "/" as "\/" and "-" as "\u002D" inside the script
        $html = str_replace(['\/', '\u002D'], ['/', '-'], (string) $this->client->getResponse()->getContent());
        self::assertStringContainsString('lle-credential-matrice', $html);
        self::assertStringContainsString('data-section-name="ORDER"', $html);
        self::assertStringContainsString('/admin/credential/toggle-credential/__CREDENTIAL__/__GROUP__/__CHECK__', $html);
        self::assertMatchesRegularExpression('/csrfToken: "[^"]{20,}"/', $html);
    }

    public function testAnonymousVisitorsCannotSeeThePage(): void
    {
        $this->client->request('GET', '/admin/credential/');

        self::assertResponseStatusCodeSame(401);
    }

    public function testRightsChangingRoutesRefuseGet(): void
    {
        $this->loginAs('admin');

        $this->client->request('GET', '/admin/credential/toggle-credential/1/1/1');

        self::assertResponseStatusCodeSame(405);
    }

    public function testToggleWithoutATokenIsForbiddenAndChangesNothing(): void
    {
        $group = $this->createGroup('EDITOR');
        $credential = $this->createCredential('ROLE_ORDER_EDIT');
        $this->loginAs('admin');

        $this->post(sprintf('/admin/credential/toggle-credential/%d/%d/1', $credential->getId(), $group->getId()), null);
        self::assertResponseStatusCodeSame(403);

        $this->post(sprintf('/admin/credential/toggle-credential/%d/%d/1', $credential->getId(), $group->getId()), 'forged');
        self::assertResponseStatusCodeSame(403);

        self::assertFalse($this->isAllowed($group, $credential));
    }

    public function testToggleNeedsTheRoleOfTheAction(): void
    {
        $group = $this->createGroup('EDITOR');
        $credential = $this->createCredential('ROLE_ORDER_EDIT');
        $this->loginAs('viewer');
        $token = $this->csrfToken();

        $this->post(sprintf('/admin/credential/toggle-credential/%d/%d/1', $credential->getId(), $group->getId()), $token);

        self::assertResponseStatusCodeSame(403);
        self::assertFalse($this->isAllowed($group, $credential));
    }

    public function testToggleWithATokenSavesTheRight(): void
    {
        $group = $this->createGroup('EDITOR');
        $credential = $this->createCredential('ROLE_ORDER_EDIT');
        $this->loginAs('admin');

        $this->post(
            sprintf('/admin/credential/toggle-credential/%d/%d/1', $credential->getId(), $group->getId()),
            $this->csrfToken(),
        );

        self::assertResponseIsSuccessful();
        self::assertTrue($this->isAllowed($group, $credential));
    }

    /**
     * The change is saved locally: the page must be told "saved, but not synchronized" (200 + remoteError),
     * not "failed" (a custom 2xx set by an exception listener is turned into a 500 by HttpKernel otherwise).
     */
    public function testARemoteErrorAfterALocalChangeIsAWarningAnswered200(): void
    {
        $group = $this->createGroup('EDITOR');
        $credential = $this->createCredential('ROLE_ORDER_EDIT');
        // ClientService is already built and shared (and does nothing in the test environment): swap the one the service uses
        $remote = $this->createMock(ClientService::class);
        $remote->method('toggleCredential')->willThrowException(new RemoteApiException('crudit-studio is down'));
        $service = static::getContainer()->get(CredentialService::class);
        (new \ReflectionProperty(CredentialService::class, 'client'))->setValue($service, $remote);

        $this->loginAs('admin');
        $token = $this->csrfToken();

        $this->post(sprintf('/admin/credential/toggle-credential/%d/%d/1', $credential->getId(), $group->getId()), $token);

        self::assertResponseStatusCodeSame(200);
        $body = json_decode((string) $this->client->getResponse()->getContent(), true);
        self::assertIsArray($body);
        self::assertArrayHasKey('remoteError', $body);
        self::assertStringContainsString('crudit-studio is down', $body['remoteError']);
        self::assertTrue($this->isAllowed($group, $credential), 'the local change is kept');
    }

    /**
     * The bug at the origin of the audit: a revocation saved from the page was not applied by the voter.
     */
    public function testARevocationMadeFromThePageIsAppliedByTheVoter(): void
    {
        $group = $this->createGroup('EDITOR');
        $credential = $this->createCredential('ROLE_ORDER_EDIT');
        $this->loginAs('admin');
        $token = $this->csrfToken();
        $url = fn(int $check): string => sprintf(
            '/admin/credential/toggle-credential/%d/%d/%d',
            $credential->getId(),
            $group->getId(),
            $check,
        );

        $this->post($url(1), $token);
        self::assertTrue($this->editorIsGranted('ROLE_ORDER_EDIT'), 'granted from the page');

        $this->post($url(0), $token);
        self::assertFalse($this->editorIsGranted('ROLE_ORDER_EDIT'), 'revoked from the page');
    }

    public function testAnInactiveGroupAnInvisibleCredentialAndAnUnknownStatusAreNotFound(): void
    {
        $inactive = $this->createGroup('OLD', active: false);
        $superAdmin = $this->createGroup('SUPER_ADMIN');
        $active = $this->createGroup('EDITOR');
        $visible = $this->createCredential('ROLE_ORDER_EDIT', statusList: ['OPEN']);
        $hidden = $this->createCredential('ROLE_ORDER_HIDDEN', visible: false);
        $this->loginAs('admin');
        $token = $this->csrfToken();
        $toggle = '/admin/credential/toggle-credential/%d/%d/1';

        $this->post(sprintf($toggle, $visible->getId(), $inactive->getId()), $token);
        self::assertResponseStatusCodeSame(404);
        $this->post(sprintf($toggle, $visible->getId(), $superAdmin->getId()), $token);
        self::assertResponseStatusCodeSame(404);
        $this->post(sprintf($toggle, $hidden->getId(), $active->getId()), $token);
        self::assertResponseStatusCodeSame(404);
        $this->post(sprintf('/admin/credential/allow-for-status/%d/%d/NOPE/1', $visible->getId(), $active->getId()), $token);
        self::assertResponseStatusCodeSame(404);

        self::assertSame(0, $this->em()->getRepository(GroupCredential::class)->count([]));

        $this->post(sprintf('/admin/credential/allow-for-status/%d/%d/OPEN/1', $visible->getId(), $active->getId()), $token);
        self::assertResponseIsSuccessful();
    }

    public function testLoadWithoutRemoteConfigurationGoesBackToTheMatrixWithAFlash(): void
    {
        $this->loginAs('admin');

        $this->post('/admin/credential/load', null);
        self::assertResponseStatusCodeSame(403);

        $token = $this->csrfToken();
        $this->client->request('POST', '/admin/credential/load', ['_token' => $token]);

        self::assertResponseRedirects('/admin/credential/');
    }

    /**
     * A load that succeeds, on the real database: it also runs the query reading the rights before and after.
     */
    public function testALoadReplacesTheMatrixWithTheRemoteOne(): void
    {
        $group = $this->createGroup('EDITOR');
        $view = $this->createCredential('ROLE_ORDER_VIEW');
        $this->em()->persist((new GroupCredential())->setGroupe($group)->setCredential($view)->setAllowed(true));
        $this->em()->flush();
        $this->loginAs('admin');

        $remote = $this->createMock(ClientService::class);
        $remote->method('load')->willReturn([
            'credentials' => [['role' => 'ROLE_ORDER_EDIT', 'section' => 'ORDER']],
            'groups' => [['name' => 'EDITOR', 'label' => 'Editor', 'isRole' => true]],
            'group_credentials' => [['group' => 'EDITOR', 'credential' => 'ROLE_ORDER_EDIT', 'allowed' => true]],
        ]);
        $service = static::getContainer()->get(LoadCredentialService::class);
        (new \ReflectionProperty(LoadCredentialService::class, 'client'))->setValue($service, $remote);
        $token = $this->csrfToken();

        $this->client->request('POST', '/admin/credential/load', ['_token' => $token]);

        self::assertResponseRedirects('/admin/credential/');
        $this->em()->clear();
        $rows = $this->em()->getRepository(GroupCredential::class)->findAll();
        self::assertCount(1, $rows);
        self::assertSame('ROLE_ORDER_EDIT', $rows[0]->getCredential()?->getRole());
        self::assertTrue($rows[0]->isAllowed());
        self::assertSame('EDITOR', $rows[0]->getGroupe()?->getName());
    }

    public function testTheMatrixIsNotTouchedByAFailedLoad(): void
    {
        $group = $this->createGroup('EDITOR');
        $credential = $this->createCredential('ROLE_ORDER_EDIT');
        $this->loginAs('admin');

        $this->client->request('POST', '/admin/credential/load', ['_token' => $this->csrfToken()]);

        self::assertResponseRedirects();
        self::assertCount(1, $this->em()->getRepository(\Lle\CredentialBundle\Entity\Credential::class)->findAll());
        self::assertNotNull($credential->getId());
        self::assertNotNull($group->getId());
    }

    private function editorIsGranted(string $role): bool
    {
        // what the next request of a long-lived worker does before voting
        /** @var ServicesResetterInterface $resetter */
        $resetter = static::getContainer()->get('services_resetter');
        $resetter->reset();

        $user = new InMemoryUser('editor', 'x', TestKernel::users()['editor']['roles']);
        /** @var TokenStorageInterface $storage */
        $storage = static::getContainer()->get('security.token_storage');
        $storage->setToken($this->tokenFor($user));

        /** @var AuthorizationCheckerInterface $checker */
        $checker = static::getContainer()->get('security.authorization_checker');

        return $checker->isGranted($role);
    }

    private function tokenFor(UserInterface $user): UsernamePasswordToken
    {
        return new UsernamePasswordToken($user, 'main', $user->getRoles());
    }
}
