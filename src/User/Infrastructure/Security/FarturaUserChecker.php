<?php

declare(strict_types=1);

namespace App\User\Infrastructure\Security;

use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

final class FarturaUserChecker implements UserCheckerInterface
{
    public function __construct(private readonly RequestStack $requestStack) {}

    public function checkPreAuth(UserInterface $user): void
    {
        if ($user instanceof UserRecord && !$user->isActive()) {
            throw new CustomUserMessageAccountStatusException('Esta cuenta está desactivada.');
        }

        if ($user instanceof UserRecord && !$user->isEmailVerified()) {
            throw new CustomUserMessageAccountStatusException('Debes verificar tu correo electrónico antes de acceder.');
        }
    }

    public function checkPostAuth(UserInterface $user): void
    {
        if (!$user instanceof UserRecord) {
            return;
        }

        $request = $this->requestStack->getCurrentRequest();
        if (null === $request || !$request->hasSession()) {
            return;
        }

        $version = $request->getSession()->get('_fartura_session_version');
        if (is_int($version) && $version !== $user->getSessionVersion()) {
            $request->getSession()->clear();
            throw new AuthenticationException('Authenticated session has been revoked.');
        }
    }
}
