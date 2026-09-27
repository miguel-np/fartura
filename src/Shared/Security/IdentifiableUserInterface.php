<?php

declare(strict_types=1);

namespace App\Shared\Security;

use Symfony\Component\Security\Core\User\UserInterface;

interface IdentifiableUserInterface extends UserInterface
{
    public function getUserId(): string;
}
