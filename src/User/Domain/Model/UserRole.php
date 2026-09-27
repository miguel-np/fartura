<?php

declare(strict_types=1);

namespace App\User\Domain\Model;

enum UserRole: string
{
    case User = 'ROLE_USER';
    case Editor = 'ROLE_EDITOR';
    case Admin = 'ROLE_ADMIN';
}
