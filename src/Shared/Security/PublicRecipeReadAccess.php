<?php

declare(strict_types=1);

namespace App\Shared\Security;

interface PublicRecipeReadAccess
{
    public function canRead(string $recipeId): bool;
}
