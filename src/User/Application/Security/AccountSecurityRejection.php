<?php

declare(strict_types=1);

namespace App\User\Application\Security;

enum AccountSecurityRejection: string
{
    case StaleSession = 'session_expired';
    case CurrentPasswordInvalid = 'current_password_invalid';
    case PasswordPolicyInvalid = 'password_policy_invalid';
    case EmailInvalid = 'email_invalid';
    case EmailUnchanged = 'email_unchanged';
    case EmailInUse = 'email_in_use';
    case SecondFactorInvalid = 'second_factor_invalid';
}
