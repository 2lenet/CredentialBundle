<?php

namespace Lle\CredentialBundle\Tests\EventListener;

use Lle\CredentialBundle\EventListener\RemoteErrorSubscriber;
use Lle\CredentialBundle\Exception\ConfigurationClientUrlNotDefinedException;
use Lle\CredentialBundle\Exception\RemoteApiException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Session\Flash\FlashBag;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

class RemoteErrorSubscriberTest extends TestCase
{
    private RemoteErrorSubscriber $subscriber;

    protected function setUp(): void
    {
        $translator = $this->createMock(TranslatorInterface::class);
        $translator->method('trans')->willReturnCallback(
            fn(string $key, array $parameters): string => $key . ($parameters ? ' ' . json_encode($parameters) : '')
        );
        $urlGenerator = $this->createMock(UrlGeneratorInterface::class);
        $urlGenerator->method('generate')->willReturn('/admin/credential/');

        $this->subscriber = new RemoteErrorSubscriber($translator, $urlGenerator);
    }

    private function dispatch(string $route, \Throwable $exception, ?Session $session = null): ExceptionEvent
    {
        $request = new Request();
        $request->attributes->set('_route', $route);
        if ($session) {
            $request->setSession($session);
        }

        $event = new ExceptionEvent(
            $this->createMock(HttpKernelInterface::class),
            $request,
            HttpKernelInterface::MAIN_REQUEST,
            $exception,
        );
        $this->subscriber->onKernelException($event);

        return $event;
    }

    public function testRemoteErrorOnARightsRouteIsAWarningNotAFailure(): void
    {
        $event = $this->dispatch('admin_credential_toggle_group', new RemoteApiException('boom'));

        $response = $event->getResponse();
        $this->assertInstanceOf(JsonResponse::class, $response);
        $this->assertSame(200, $response->getStatusCode());
        $this->assertStringContainsString(
            'flash.credential.toggle_group.remote_sync_failed',
            (string) $response->getContent(),
        );
        $this->assertStringContainsString('boom', (string) $response->getContent());
    }

    public function testConfigurationErrorOnARightsRouteIsAFailure(): void
    {
        $event = $this->dispatch('admin_credential_allow_for_status', new ConfigurationClientUrlNotDefinedException());

        $this->assertNotNull($event->getResponse());
        $this->assertSame(500, $event->getResponse()->getStatusCode());
        $this->assertStringContainsString('flash.credential.misconfigured', (string) $event->getResponse()->getContent());
    }

    public function testEveryRightsRouteIsHandled(): void
    {
        foreach (array_keys(RemoteErrorSubscriber::RIGHTS_ROUTES) as $route) {
            $this->assertNotNull($this->dispatch($route, new RemoteApiException('x'))->getResponse(), $route);
        }
    }

    public function testLoadRouteFlashesTheErrorAndRedirects(): void
    {
        $session = new Session(new MockArraySessionStorage());

        $event = $this->dispatch('admin_credential_load', new RemoteApiException('boom'), $session);

        $this->assertInstanceOf(RedirectResponse::class, $event->getResponse());
        /** @var FlashBag $flashBag */
        $flashBag = $session->getFlashBag();
        $messages = $flashBag->get('danger');
        $this->assertCount(1, $messages);
        $this->assertStringContainsString('flash.load.remote_error', $messages[0]);
    }

    public function testOtherErrorsAndOtherRoutesAreLeftAlone(): void
    {
        $this->assertNull($this->dispatch('admin_credential_toggle_group', new \RuntimeException('x'))->getResponse());
        $this->assertNull($this->dispatch('some_other_route', new RemoteApiException('x'))->getResponse());
    }
}
