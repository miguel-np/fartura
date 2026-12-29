<?php

declare(strict_types=1);

namespace App\Privacy\Infrastructure\Session;

use App\Privacy\Application\Closure\AccountSessionRevoker;
use App\Shared\Infrastructure\Session\SessionRegistry;

final readonly class RegistryAccountSessionRevoker implements AccountSessionRevoker
{
    public function __construct(private SessionRegistry $registry) {}

    public function revokeAll(string $userId): void
    {
        $this->registry->revokeAllForClosure($userId);
    }
}
