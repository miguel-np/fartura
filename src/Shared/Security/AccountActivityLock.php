<?php

declare(strict_types=1);

namespace App\Shared\Security;

interface AccountActivityLock
{
    /**
     * Execute bounded work while the account is active and locked against closure.
     *
     * @template T
     * @param callable(): T $work
     * @return T|null
     */
    public function whileActive(string $userId, callable $work): mixed;
}
