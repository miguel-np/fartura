<?php

declare(strict_types=1);

namespace App\Privacy\Application\Closure;

interface AccountSessionRevoker
{
    public function revokeAll(string $userId): void;
}
