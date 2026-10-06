<?php

declare(strict_types=1);

namespace App\Shared\Security;

interface PublicContentVisibility
{
    public function isVisible(string $targetType, string $targetId): bool;
}
