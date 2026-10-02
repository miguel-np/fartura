<?php

declare(strict_types=1);

namespace App\User\Infrastructure\Security;

use App\User\Infrastructure\Persistence\Doctrine\Entity\UserRecord;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

final class FarturaUserChecker implements UserCheckerInterface
{
    public function checkPreAuth(UserInterface $user): void
    {
        if ($user instanceof UserRecord && !$user->isActive()) {
            throw new CustomUserMessageAccountStatusException('Esta cuenta está desactivada.');
        }

        if ($user instanceof UserRecord && !$user->isEmailVerified()) {
            throw new CustomUserMessageAccountStatusException('Debes verificar tu correo electrónico antes de acceder.');
        }
    }

    public function checkPostAuth(UserInterface $user): void {}
}
