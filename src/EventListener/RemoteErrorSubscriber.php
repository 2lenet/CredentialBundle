<?php

namespace Lle\CredentialBundle\EventListener;

use Lle\CredentialBundle\Exception\ConfigurationClientUrlNotDefinedException;
use Lle\CredentialBundle\Exception\ConfigurationProjectCodeNotDefinedException;
use Lle\CredentialBundle\Exception\ConfigurationProjectTokenNotDefinedException;
use Lle\CredentialBundle\Exception\RemoteApiException;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\Session\FlashBagAwareSessionInterface;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Contracts\Translation\TranslatorInterface;

/**
 * Turns the errors of the remote repository raised by the admin page routes into the answer the
 * page expects, so that the controllers do not have to catch them one by one:
 *  - the rights routes (called by the JS) answer in JSON: a configuration error is a failure (500),
 *    a remote error is only a warning since the local change has been saved;
 *  - the load route flashes the error and goes back to the matrix.
 */
class RemoteErrorSubscriber implements EventSubscriberInterface
{
    /** route name => translation key of the action */
    public const array RIGHTS_ROUTES = [
        'admin_credential_toggle_group' => 'toggle_group',
        'admin_credential_toggle_section' => 'toggle_section',
        'admin_credential_toggle_credential' => 'toggle_credential',
        'admin_credential_allow_status' => 'allow_status',
        'admin_credential_allow_for_status' => 'allow_for_status',
    ];

    public const string LOAD_ROUTE = 'admin_credential_load';

    public function __construct(
        protected TranslatorInterface $translator,
        protected UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        // before Symfony's ErrorListener (priority 0), which would log it as an error
        return [KernelEvents::EXCEPTION => ['onKernelException', 10]];
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        $exception = $event->getThrowable();
        $isConfigurationError = $exception instanceof ConfigurationClientUrlNotDefinedException
            || $exception instanceof ConfigurationProjectCodeNotDefinedException
            || $exception instanceof ConfigurationProjectTokenNotDefinedException;

        if (!$isConfigurationError && !$exception instanceof RemoteApiException) {
            return;
        }

        $route = $event->getRequest()->attributes->get('_route');

        if (is_string($route) && isset(self::RIGHTS_ROUTES[$route])) {
            // without it HttpKernel turns a 2xx answer set by an exception listener into a 500
            $event->allowCustomResponseCode();
            $event->setResponse($isConfigurationError
                ? new JsonResponse(['error' => $this->trans('flash.credential.misconfigured')], Response::HTTP_INTERNAL_SERVER_ERROR)
                : new JsonResponse(['remoteError' => $this->trans(
                    'flash.credential.' . self::RIGHTS_ROUTES[$route] . '.remote_sync_failed',
                    ['%error%' => $exception->getMessage()],
                )]));

            return;
        }

        if ($route === self::LOAD_ROUTE) {
            $this->flash($event, 'danger', $isConfigurationError
                ? $this->trans('flash.load.misconfigured')
                : $this->trans('flash.load.remote_error', ['%error%' => $exception->getMessage()]));

            $event->setResponse(new RedirectResponse($this->urlGenerator->generate('admin_credential')));
        }
    }

    private function flash(ExceptionEvent $event, string $type, string $message): void
    {
        $request = $event->getRequest();
        if (!$request->hasSession()) {
            return;
        }

        $session = $request->getSession();
        if ($session instanceof FlashBagAwareSessionInterface) {
            $session->getFlashBag()->add($type, $message);
        }
    }

    private function trans(string $key, array $parameters = []): string
    {
        return $this->translator->trans($key, $parameters, 'CredentialBundle');
    }
}
