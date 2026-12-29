<?php

declare(strict_types=1);

namespace App\Shared\Security;

/** Resolves only the immutable authenticated account identifier, never a mutable login name. */
interface ActiveAccountIdentity
{
    public function requireActive(string $userId): string;
}
