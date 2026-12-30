<?php

declare(strict_types=1);

namespace App\User\UI\Http;

use App\Shared\Security\LocalReturnPath;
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

        $session = $event->getRequest()->getSession();
        $session->set('_fartura_session_version', $user->getSessionVersion());
        $session->remove('_fartura_2fa_return');

        if (!$user->isTwoFactorEnabled()) {
            if ($user->isAdmin()) {
                $session->set('_fartura_2fa_verified', false);
                $event->setResponse(new RedirectResponse($this->urlGenerator->generate('app_admin_2fa_setup')));
            }

            return;
        }

        $session->set('_fartura_2fa_verified', false);
        $response = $event->getResponse();
        if (!$user->isAdmin() && $response instanceof RedirectResponse) {
            $url = $response->getTargetUrl();
            $origin = $event->getRequest()->getSchemeAndHttpHost();
            $path = LocalReturnPath::sanitize(str_starts_with($url, $origin . '/') ? substr($url, strlen($origin)) : $url);
            if (1 === preg_match('~^/(?:es|gl)/(?:favoritos|colecciones|coleccions|perfil)(?:\?[^#]*)?$~D', $path)
                || 1 === preg_match('~^/(?:es/recetas|gl/receitas)/[^/?#]+(?:\?[^#]*)?(?:#community-reviews)?$~D', $path)) {
                $session->set('_fartura_2fa_return', $path);
            }
        }
        $route = $user->isAdmin() ? 'app_admin_2fa_verify' : 'account_2fa_verify';
        $event->setResponse(new RedirectResponse($this->urlGenerator->generate($route)));
    }

    public static function getSubscribedEvents(): array
    {
        return [LoginSuccessEvent::class => 'onLoginSuccess'];
    }
}
