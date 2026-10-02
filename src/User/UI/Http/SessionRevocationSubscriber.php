<?php

declare(strict_types=1);

namespace App\User\UI\Http;

use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Security\Core\Exception\AuthenticationException;

final class SessionRevocationSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly Security $security,
        private readonly EntityManagerInterface $entityManager,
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
        }
    }

    public function onControllerArguments(ControllerArgumentsEvent $event): void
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

        $version = $request->getSession()->get('_fartura_session_version');
        $persistedUser = $this->entityManager->getRepository(UserRecord::class)->find($user->getUserId());
        if (!$persistedUser instanceof UserRecord || !is_int($version) || $version === $persistedUser->getSessionVersion()) {
            return;
        }

        $request->getSession()->clear();
        throw new AuthenticationException('Authenticated session has been revoked.');
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onRequest', -10],
            KernelEvents::CONTROLLER_ARGUMENTS => ['onControllerArguments', 0],
        ];
    }
}
