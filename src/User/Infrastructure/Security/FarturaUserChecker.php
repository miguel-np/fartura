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
        // Do not reveal account status before the authenticator verifies credentials.
    }

    public function checkPostAuth(UserInterface $user): void
    {
        if (!$user instanceof UserRecord) {
            return;
        }

        if (!$user->isActive()) {
            throw new CustomUserMessageAccountStatusException('Account is disabled.');
        }

        if (!$user->isEmailVerified()) {
            throw new CustomUserMessageAccountStatusException('Email is not verified.');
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
