<?php

declare(strict_types=1);

namespace App\Privacy\Application\Closure;

interface AccountClosureRepository
{
    /** Anonymize the account and persist cleanup obligations in one transaction. */
    public function close(string $userId, int $expectedSessionVersion): void;
}
