<?php

namespace Lle\CredentialBundle\Tests\Functional;

use Doctrine\Bundle\DoctrineBundle\DoctrineBundle;
use Lle\CredentialBundle\LleCredentialBundle;
use Psr\Log\NullLogger;
use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Bundle\SecurityBundle\SecurityBundle;
use Symfony\Bundle\TwigBundle\TwigBundle;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpKernel\Kernel;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;
use Symfony\Component\Security\Core\User\InMemoryUser;

/**
 * Smallest application hosting the bundle: a sqlite database, in-memory users, no remote repository.
 */
class TestKernel extends Kernel
{
    use MicroKernelTrait;

    public const array MATRIX_ROLES = [
        'ROLE_ADMIN_DROITS',
        'ROLE_CREDENTIAL_ACTION_TOGGLEGROUP',
        'ROLE_CREDENTIAL_ACTION_TOGGLERUBRIQUE',
        'ROLE_CREDENTIAL_ACTION_TOGGLECREDENTIAL',
        'ROLE_CREDENTIAL_ACTION_ALLOWSTATUS',
        'ROLE_CREDENTIAL_ACTION_UPDATE',
    ];

    public const string DATABASE_DIR_ENV = 'LLE_CREDENTIAL_TEST_DIR';

    /**
     * @return iterable<object>
     */
    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new SecurityBundle();
        yield new TwigBundle();
        yield new DoctrineBundle();
        yield new LleCredentialBundle();
    }

    public function getCacheDir(): string
    {
        return $this->workDir() . '/cache';
    }

    public function getLogDir(): string
    {
        return $this->workDir() . '/log';
    }

    public function getDatabasePath(): string
    {
        return $this->workDir() . '/test.sqlite';
    }

    private function workDir(): string
    {
        return $_SERVER[self::DATABASE_DIR_ENV] ?? sys_get_temp_dir() . '/lle_credential_tests';
    }

    protected function configureContainer(ContainerBuilder $container, LoaderInterface $loader): void
    {
        $container->setParameter('locales', ['fr', 'en']);
        $container->setParameter('kernel.secret', 'test');

        $container->loadFromExtension('framework', [
            'secret' => 'test',
            'test' => true,
            'http_method_override' => false,
            'handle_all_throwables' => true,
            'php_errors' => ['log' => true],
            'csrf_protection' => true,
            'session' => ['storage_factory_id' => 'session.storage.factory.mock_file'],
            'default_locale' => 'en',
            'translator' => ['enabled' => true],
            'serializer' => ['enabled' => true],
            'http_client' => ['enabled' => true],
        ]);

        $container->loadFromExtension('twig', [
            'paths' => [__DIR__ . '/templates'],
        ]);

        $container->loadFromExtension('doctrine', [
            'dbal' => ['url' => 'sqlite:///' . $this->getDatabasePath()],
            'orm' => [
                'auto_mapping' => false,
                'mappings' => [
                    'LleCredential' => [
                        'type' => 'attribute',
                        'is_bundle' => false,
                        'dir' => __DIR__ . '/../../../src/Entity',
                        'prefix' => 'Lle\\CredentialBundle\\Entity',
                    ],
                ],
            ],
        ]);

        $container->loadFromExtension('security', [
            'providers' => [
                'users' => ['memory' => ['users' => self::users()]],
            ],
            'password_hashers' => [InMemoryUser::class => 'plaintext'],
            'firewalls' => [
                'main' => ['lazy' => true, 'provider' => 'users', 'http_basic' => true],
            ],
        ]);

        $container->loadFromExtension('lle_credential', []);

        // the default logger prints on stderr
        $container->register('logger', NullLogger::class);
    }

    protected function configureRoutes(RoutingConfigurator $routes): void
    {
        $routes->import(__DIR__ . '/../../../src/Resources/config/routes.yaml');
    }

    /**
     * @return array<string, array{password: string, roles: list<string>}>
     */
    public static function users(): array
    {
        return [
            // manages the matrix; holds ROLE_ORDER_EDIT (and ROLE_ORDER_HIDDEN), so may grant it, but not ROLE_ORDER_VIEW
            'admin' => ['password' => 'x', 'roles' => [...self::MATRIX_ROLES, 'ROLE_ORDER_EDIT', 'ROLE_ORDER_HIDDEN']],
            // same actions, but holds none of the roles of the application
            'manager' => ['password' => 'x', 'roles' => self::MATRIX_ROLES],
            // ROLE_SUPER_ADMIN can do anything, holding no other role than the ones opening the actions
            'superadmin' => ['password' => 'x', 'roles' => [...self::MATRIX_ROLES, 'ROLE_SUPER_ADMIN']],
            // member of the group EDITOR: its rights come from the matrix
            'editor' => ['password' => 'x', 'roles' => ['ROLE_EDITOR']],
            // may open the page but change nothing
            'viewer' => ['password' => 'x', 'roles' => ['ROLE_ADMIN_DROITS']],
        ];
    }
}
