<?php

declare(strict_types=1);

namespace App\Shared\Security;

interface PublicUserProfileReader
{
    public function publicDisplayNameFor(string $userId): ?string;

    public function publicProfileAvailableFor(string $userId): bool;
}
