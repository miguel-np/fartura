<?php

declare(strict_types=1);

namespace App\User\Application\Security;

enum EditorialRoleChange
{
    case UnknownAccount;
    case NotDesignated;
    case Inactive;
    case Unverified;
    case Unchanged;
    case Preview;
    case Applied;
}
