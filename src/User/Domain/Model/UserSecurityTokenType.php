<?php

declare(strict_types=1);

namespace App\User\Domain\Model;

enum UserSecurityTokenType: string
{
    case EmailVerification = 'email_verification';
    case PasswordReset = 'password_reset';
}
