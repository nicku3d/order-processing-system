<?php

declare(strict_types=1);

namespace App\Security;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Enforces stateless Bearer token authentication on all /api routes.
 */
final class ApiAuthSubscriber implements EventSubscriberInterface
{
    public const string USER_ATTRIBUTE = '_api_user';

    public function __construct(
        private readonly ApiTokenAuthenticator $authenticator,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onKernelRequest', 100],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!str_starts_with($request->getPathInfo(), '/api')) {
            return;
        }

        $user = $this->authenticator->authenticateHeader($request->headers->get('Authorization'));
        if ($user === null || (!$user->hasRole('ROLE_USER') && !$user->isAdmin())) {
            $event->setResponse(new JsonResponse(
                ['error' => 'Authentication required'],
                Response::HTTP_UNAUTHORIZED,
                ['WWW-Authenticate' => 'Bearer'],
            ));

            return;
        }

        $request->attributes->set(self::USER_ATTRIBUTE, $user);
    }
}
