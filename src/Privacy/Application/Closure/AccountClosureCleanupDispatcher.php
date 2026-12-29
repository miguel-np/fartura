<?php

declare(strict_types=1);

namespace App\Privacy\Application\Closure;

interface AccountClosureCleanupDispatcher
{
    public function dispatch(string $userId): void;
}
