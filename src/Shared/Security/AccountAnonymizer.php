<?php

declare(strict_types=1);

namespace App\Shared\Security;

interface AccountAnonymizer
{
    /** Lock and anonymize the account in the caller's transaction; false if confirmation is stale. */
    public function anonymize(string $userId, int $expectedSessionVersion): bool;
}
