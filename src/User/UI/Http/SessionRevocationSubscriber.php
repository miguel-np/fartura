<?php

declare(strict_types=1);

namespace App\User\UI\Http;

use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final class SessionRevocationSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly Security $security,
        private readonly EntityManagerInterface $entityManager,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly UrlGeneratorInterface $urlGenerator,
    ) {}

    public function onRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        if (!$request->hasSession()) {
            return;
        }

        $user = $this->security->getUser();
        if (!$user instanceof UserRecord) {
            return;
        }

        $session = $request->getSession();
        $version = $session->get('_fartura_session_version');
        if (!is_int($version)) {
            $session->set('_fartura_session_version', $user->getSessionVersion());

            return;
        }

        $persistedUser = $this->entityManager->getRepository(UserRecord::class)->find($user->getUserId());
        if (!$persistedUser instanceof UserRecord || $version === $persistedUser->getSessionVersion()) {
            return;
        }

        $session->clear();
        $this->tokenStorage->setToken(null);
        $event->setResponse(new RedirectResponse($this->urlGenerator->generate('app_login')));
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onRequest', -64],
        ];
    }
}
