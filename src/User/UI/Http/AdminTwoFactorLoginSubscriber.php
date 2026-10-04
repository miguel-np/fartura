<?php

declare(strict_types=1);

namespace App\User\UI\Http;

use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Http\Event\LoginSuccessEvent;

final class AdminTwoFactorLoginSubscriber implements EventSubscriberInterface
{
    public function __construct(private readonly UrlGeneratorInterface $urlGenerator) {}

    public function onLoginSuccess(LoginSuccessEvent $event): void
    {
        $user = $event->getUser();
        if (!$user instanceof UserRecord) {
            return;
        }

        $event->getRequest()->getSession()->set('_fartura_session_version', $user->getSessionVersion());

        if (!$user->isAdmin()) {
            return;
        }

        $event->getRequest()->getSession()->set('_fartura_2fa_verified', false);
        $route = $user->isTwoFactorEnabled() ? 'app_admin_2fa_verify' : 'app_admin_2fa_setup';
        $event->setResponse(new RedirectResponse($this->urlGenerator->generate($route)));
    }

    public static function getSubscribedEvents(): array
    {
        return [LoginSuccessEvent::class => 'onLoginSuccess'];
    }
}
