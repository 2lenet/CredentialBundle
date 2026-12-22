<?php

namespace Lle\CredentialBundle\Tests\Routing;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\Config\Loader\DelegatingLoader;
use Symfony\Component\Config\Loader\LoaderResolver;
use Symfony\Component\Routing\Loader\AttributeClassLoader;
use Symfony\Component\Routing\Loader\AttributeDirectoryLoader;
use Symfony\Component\Routing\Loader\AttributeFileLoader;
use Symfony\Component\Routing\Loader\YamlFileLoader;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * Loads the routes the way a host application does (Resources/config/routes.yaml) and checks the
 * contract of the admin routes: prefix, names, and no state change reachable by GET.
 */
class RoutesTest extends TestCase
{
    private static function routes(): RouteCollection
    {
        $locator = new FileLocator(__DIR__ . '/../../../src/Resources/config');
        $classLoader = new class extends AttributeClassLoader {
            protected function configureRoute(
                Route $route,
                \ReflectionClass $class,
                \ReflectionMethod $method,
                object $attr,
            ): void {
                $route->setDefault('_controller', $class->getName() . '::' . $method->getName());
            }
        };
        $resolver = new LoaderResolver();
        $resolver->addLoader(new YamlFileLoader($locator));
        $resolver->addLoader(new AttributeDirectoryLoader($locator, $classLoader));
        $resolver->addLoader(new AttributeFileLoader($locator, $classLoader));

        $routes = (new DelegatingLoader($resolver))->load('routes.yaml');
        self::assertInstanceOf(RouteCollection::class, $routes);

        return $routes;
    }

    /**
     * @return iterable<string, array{string, string}>
     */
    public static function postRoutes(): iterable
    {
        yield 'toggle group' => ['admin_credential_toggle_group', '/admin/credential/toggle-group/{group}/{check}'];
        yield 'toggle section' => ['admin_credential_toggle_section', '/admin/credential/toggle-section/{section}/{group}/{check}'];
        yield 'toggle credential' => ['admin_credential_toggle_credential', '/admin/credential/toggle-credential/{credential}/{group}/{check}'];
        yield 'allow status' => ['admin_credential_allow_status', '/admin/credential/allow-status/{credential}/{group}/{check}'];
        yield 'allow for status' => ['admin_credential_allow_for_status', '/admin/credential/allow-for-status/{credential}/{group}/{status}/{check}'];
        yield 'load' => ['admin_credential_load', '/admin/credential/load'];
    }

    #[DataProvider('postRoutes')]
    public function testRightsChangingRoutesArePostOnly(string $name, string $path): void
    {
        $route = self::routes()->get($name);

        $this->assertNotNull($route, $name . ' is not registered');
        $this->assertSame($path, $route->getPath());
        $this->assertSame(['POST'], $route->getMethods());
    }

    public function testTheMatrixPageIsTheOnlyOtherRoute(): void
    {
        $routes = self::routes();

        $this->assertSame('/admin/credential/', $routes->get('admin_credential')?->getPath());
        // the matrix page + the six POST routes: a new route must be added to this test on purpose
        $this->assertCount(7, $routes);
    }
}
