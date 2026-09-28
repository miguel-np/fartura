<?php

declare(strict_types=1);

namespace App\User\UI\Http;

use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Security;

final class AdminTwoFactorSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly Security $security,
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {
    }

    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();

        if (!$event->isMainRequest() || !str_starts_with($request->getPathInfo(), '/admin')) {
            return;
        }

        $path = $request->getPathInfo();

        if ('/admin/2fa/setup' === $path || '/admin/2fa/verify' === $path) {
            return;
        }

        $user = $this->security->getUser();

        if (!$user instanceof UserRecord || !$this->security->isGranted('ROLE_ADMIN')) {
            return;
        }

        if (!$user->isTwoFactorEnabled()) {
            $event->setResponse(new RedirectResponse($this->urlGenerator->generate('app_admin_2fa_setup')));

            return;
        }

        if (!$request->getSession()->get('_fartura_2fa_verified', false)) {
            $event->setResponse(new RedirectResponse($this->urlGenerator->generate('app_admin_2fa_verify')));
        }
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => 'onRequest'];
    }
}
