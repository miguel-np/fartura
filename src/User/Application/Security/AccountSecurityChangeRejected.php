<?php

declare(strict_types=1);

namespace App\User\Application\Security;

use DomainException;

final class AccountSecurityChangeRejected extends DomainException
{
    public function __construct(public readonly AccountSecurityRejection $reason)
    {
        parent::__construct($reason->value);
    }
}
