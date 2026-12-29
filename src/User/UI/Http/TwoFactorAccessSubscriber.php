<?php

declare(strict_types=1);

namespace App\User\UI\Http;

use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

final class TwoFactorAccessSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly Security $security,
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {}

    public function onRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();
        if (!$event->isMainRequest()) {
            return;
        }

        $user = $this->security->getUser();
        if (!$user instanceof UserRecord || (!$user->isAdmin() && !$user->isTwoFactorEnabled())) {
            return;
        }

        if ($user->isTwoFactorEnabled() && true === $request->getSession()->get('_fartura_2fa_verified', false)) {
            return;
        }

        $challenge = $user->isAdmin()
            ? ($user->isTwoFactorEnabled() ? 'app_admin_2fa_verify' : 'app_admin_2fa_setup')
            : 'account_2fa_verify';

        if (in_array($request->attributes->get('_route'), [$challenge, 'app_logout'], true)) {
            return;
        }

        if (str_starts_with($request->getPathInfo(), '/api/')) {
            throw new AccessDeniedHttpException('Second factor is required.');
        }

        $event->setResponse(new RedirectResponse($this->urlGenerator->generate($challenge)));
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::REQUEST => ['onRequest', 5]];
    }
}
