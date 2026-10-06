<?php

declare(strict_types=1);

namespace App\User\UI\Http;

use App\Shared\Infrastructure\Session\SessionRegistry;
use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;

final class SessionRevocationSubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly TokenStorageInterface $tokenStorage,
        private readonly UrlGeneratorInterface $urlGenerator,
        #[Autowire(service: 'monolog.logger.security')]
        private readonly LoggerInterface $securityLogger,
        private readonly ?SessionRegistry $sessionRegistry = null,
    ) {}

    public function onResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }

        $request = $event->getRequest();
        if (!$request->hasSession()) {
            return;
        }

        $token = $this->tokenStorage->getToken();
        $user = $token?->getUser();
        if (!$user instanceof UserRecord) {
            return;
        }

        $session = $request->getSession();
        $handle = null;
        if (null !== $this->sessionRegistry) {
            $handle = $this->sessionRegistry->register(
                $session->getId(),
                $user->getUserId(),
                $request->headers->get('User-Agent'),
            );
        }

        $version = $session->get('_fartura_session_version');
        if (!is_int($version)) {
            return;
        }

        $persistedUser = $this->entityManager->getRepository(UserRecord::class)->find($user->getUserId());
        if (!$persistedUser instanceof UserRecord || $version === $persistedUser->getSessionVersion()) {
            return;
        }

        $this->securityLogger->notice('security.session_invalidated', [
            'user_id' => $user->getUserId(),
        ]);

        if (null !== $handle && null !== $this->sessionRegistry) {
            $this->sessionRegistry->revoke($user->getUserId(), $handle);
        }

        $session->clear();
        $this->tokenStorage->setToken(null);
        $event->setResponse(new RedirectResponse($this->urlGenerator->generate('app_login')));
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::RESPONSE => ['onResponse', -64],
        ];
    }
}
