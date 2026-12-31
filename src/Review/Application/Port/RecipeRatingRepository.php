<?php

declare(strict_types=1);

namespace App\Review\Application\Port;

interface RecipeRatingRepository
{
    public function save(string $userId, string $recipeId, int $rating): bool;

    public function find(string $userId, string $recipeId): ?int;
}
