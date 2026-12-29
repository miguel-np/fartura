<?php

declare(strict_types=1);

namespace App\Privacy\Application\Closure;

final readonly class AccountClosureCleanupMessage
{
    public function __construct(public string $userId) {}
}
