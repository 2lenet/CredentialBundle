<?php

namespace Lle\CredentialBundle\Tests\Controller;

use Lle\CredentialBundle\Controller\CredentialController;
use Lle\CredentialBundle\Controller\LoadCredentialController;
use Lle\CredentialBundle\Entity\Credential;
use Lle\CredentialBundle\Entity\Group;
use Lle\CredentialBundle\Repository\CredentialRepository;
use Lle\CredentialBundle\Service\CredentialService;
use Lle\CredentialBundle\Service\GrantPolicy;
use Lle\CredentialBundle\Service\LoadCredentialService;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Core\Authorization\AuthorizationCheckerInterface;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;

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
                $controller->toggleCredential($request, $this->credential(), $this->group(), true);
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

        $response = $controller->toggleCredential($request, $this->credential(), $this->group(), true);

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testLoadRejectsInvalidToken(): void
    {
        $service = $this->createMock(LoadCredentialService::class);
        $service->expects($this->never())->method('load');
        $controller = new LoadCredentialController($service);
        $controller->setContainer($this->makeContainer($this->createMock(AuthorizationCheckerInterface::class)));

        $this->expectException(AccessDeniedException::class);

        $controller->loadCredentials(new Request([], ['_token' => 'forged']));
    }

    private function group(string $name = 'COMMERCIAL', bool $active = true, string $requiredRole = ''): Group
    {
        return (new Group())->setName($name)->setActive($active)->setRequiredRole($requiredRole);
    }

    private function credential(bool $visible = true, array $statusList = []): Credential
    {
        return (new Credential())->setRole('ROLE_X_Y')->setVisible($visible)->setStatusList($statusList);
    }

    private function validRequest(): Request
    {
        $request = new Request();
        $request->headers->set(CredentialController::CSRF_HEADER, self::TOKEN);

        return $request;
    }

    public function testInactiveGroupIsRefused(): void
    {
        $service = $this->createMock(CredentialService::class);
        $service->expects($this->never())->method($this->anything());

        $this->expectException(NotFoundHttpException::class);

        $this->makeController($service)->toggleGroup($this->validRequest(), $this->group(active: false), true);
    }

    public function testSuperAdminGroupIsRefused(): void
    {
        $service = $this->createMock(CredentialService::class);
        $service->expects($this->never())->method($this->anything());

        $this->expectException(NotFoundHttpException::class);

        $this->makeController($service)->toggleCredential(
            $this->validRequest(),
            $this->credential(),
            $this->group('SUPER_ADMIN'),
            true,
        );
    }

    public function testInvisibleCredentialIsRefused(): void
    {
        $service = $this->createMock(CredentialService::class);
        $service->expects($this->never())->method($this->anything());

        $this->expectException(NotFoundHttpException::class);

        $this->makeController($service)->toggleCredential(
            $this->validRequest(),
            $this->credential(visible: false),
            $this->group(),
            true,
        );
    }

    public function testGroupRequiredRoleMustBeGranted(): void
    {
        $service = $this->createMock(CredentialService::class);
        $service->expects($this->never())->method($this->anything());

        $this->expectException(AccessDeniedException::class);

        $this->makeController($service, granted: false)->toggleGroup(
            $this->validRequest(),
            $this->group(requiredRole: 'ROLE_ADMIN_COMMERCIAL'),
            true,
        );
    }

    public function testGroupRequiredRoleGrantedIsAccepted(): void
    {
        $service = $this->createMock(CredentialService::class);
        $service->expects($this->once())->method('toggleGroup');

        $response = $this->makeController($service)->toggleGroup(
            $this->validRequest(),
            $this->group(requiredRole: 'ROLE_ADMIN_COMMERCIAL'),
            true,
        );

        $this->assertSame(200, $response->getStatusCode());
    }

    public function testUnknownStatusIsRefused(): void
    {
        $service = $this->createMock(CredentialService::class);
        $service->expects($this->never())->method('allowForStatus');

        $this->expectException(NotFoundHttpException::class);

        $this->makeController($service)->allowForStatus(
            $this->validRequest(),
            $this->credential(statusList: ['A', 'B']),
            $this->group(),
            'NOT-IN-LIST',
            true,
        );
    }

    public function testKnownStatusIsAccepted(): void
    {
        $service = $this->createMock(CredentialService::class);
        $service->expects($this->once())->method('allowForStatus');

        $this->makeController($service)->allowForStatus(
            $this->validRequest(),
            $this->credential(statusList: ['A', 'B']),
            $this->group(),
            'A',
            true,
        );
    }

    private function makeController(CredentialService $service, bool $granted = true): CredentialController
    {
        $checker = $this->createMock(AuthorizationCheckerInterface::class);
        $checker->method('isGranted')->willReturn($granted);

        // older versions of the ORM declare no return type: a mock would answer null
        $repository = $this->createMock(CredentialRepository::class);
        $repository->method('findAll')->willReturn([]);
        $repository->method('findBy')->willReturn([]);

        $controller = new CredentialController($service, new GrantPolicy($checker, $repository));
        $controller->setContainer($this->makeContainer($checker));

        return $controller;
    }

    private function makeContainer(AuthorizationCheckerInterface $checker): Container
    {
        $manager = $this->createMock(CsrfTokenManagerInterface::class);
        $manager->method('isTokenValid')->willReturnCallback(
            fn(CsrfToken $token): bool => $token->getId() === CredentialController::CSRF_TOKEN_ID
                && $token->getValue() === self::TOKEN
        );

        $container = new Container();
        $container->set('security.csrf.token_manager', $manager);

        $container->set('security.authorization_checker', $checker);

        return $container;
    }
}
