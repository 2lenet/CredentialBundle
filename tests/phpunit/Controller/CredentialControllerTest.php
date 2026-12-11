<?php

namespace Lle\CredentialBundle\Tests\Controller;

use Lle\CredentialBundle\Controller\CredentialController;
use Lle\CredentialBundle\Controller\LoadCredentialController;
use Lle\CredentialBundle\Entity\Credential;
use Lle\CredentialBundle\Entity\Group;
use Lle\CredentialBundle\Service\CredentialService;
use Lle\CredentialBundle\Service\LoadCredentialService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class CredentialControllerTest extends TestCase
{
    private const TOKEN = 'valid-token';

    /**
     * @return iterable<string, array{class-string, string}>
     */
    public static function mutatingActions(): iterable
    {
        foreach (
            [
                'toggleGroup', 'toggleSection', 'toggleCredential', 'allowStatus', 'allowForStatus',
            ] as $method
        ) {
            yield $method => [CredentialController::class, $method];
        }
        yield 'loadCredentials' => [LoadCredentialController::class, 'loadCredentials'];
    }

    #[DataProvider('mutatingActions')]
    public function testRoutesOnlyAcceptPost(string $class, string $method): void
    {
        $attributes = (new \ReflectionMethod($class, $method))->getAttributes(Route::class);

        $this->assertCount(1, $attributes);
        $route = $attributes[0]->newInstance();
        $this->assertSame(['POST'], $route->methods);
        $this->assertNotNull($route->name);
    }

    public function testActionRejectsMissingOrWrongToken(): void
    {
        $service = $this->createMock(CredentialService::class);
        $service->expects($this->never())->method('toggleCredential');
        $controller = $this->makeController($service);

        foreach ([null, 'forged'] as $token) {
            $request = new Request();
            if ($token !== null) {
                $request->headers->set(CredentialController::CSRF_HEADER, $token);
            }

            try {
                $controller->toggleCredential($request, new Credential(), new Group(), true);
                $this->fail('AccessDeniedException expected');
            } catch (AccessDeniedException) {
            }
        }
    }

    public function testActionAcceptsValidToken(): void
    {
        $service = $this->createMock(CredentialService::class);
        $service->expects($this->once())->method('toggleCredential');
        $controller = $this->makeController($service);

        $request = new Request();
        $request->headers->set(CredentialController::CSRF_HEADER, self::TOKEN);

        $response = $controller->toggleCredential($request, new Credential(), new Group(), true);

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testLoadRejectsInvalidToken(): void
    {
        $service = $this->createMock(LoadCredentialService::class);
        $service->expects($this->never())->method('load');
        $controller = new LoadCredentialController($service, $this->createMock(TranslatorInterface::class));
        $controller->setContainer($this->makeContainer());

        $this->expectException(AccessDeniedException::class);

        $controller->loadCredentials(new Request([], ['_token' => 'forged']));
    }

    private function makeController(CredentialService $service): CredentialController
    {
        $controller = new CredentialController(
            $service,
            $this->createMock(Security::class),
            $this->createMock(TranslatorInterface::class),
        );
        $controller->setContainer($this->makeContainer());

        return $controller;
    }

    private function makeContainer(): Container
    {
        $manager = $this->createMock(CsrfTokenManagerInterface::class);
        $manager->method('isTokenValid')->willReturnCallback(
            fn(CsrfToken $token): bool => $token->getId() === CredentialController::CSRF_TOKEN_ID
                && $token->getValue() === self::TOKEN
        );

        $container = new Container();
        $container->set('security.csrf.token_manager', $manager);

        return $container;
    }
}
