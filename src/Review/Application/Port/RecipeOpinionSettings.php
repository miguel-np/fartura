<?php

declare(strict_types=1);

namespace App\Review\Application\Port;

interface RecipeOpinionSettings
{
    public function isOpen(string $recipeId): bool;

    /** Must be called in a transaction; locks against editorial changes. */
    public function lockState(string $recipeId): ?bool;

    public function ownedState(string $recipeId, string $ownerId): ?bool;

    public function setOwned(string $recipeId, string $ownerId, bool $enabled): bool;
}
