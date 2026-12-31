<?php

declare(strict_types=1);

namespace App\Review\Application\Port;

interface PublicRecipeInteractionWrites
{
    /** Returns true only if a new favorite was inserted on an available recipe. */
    public function insertFavorite(string $userId, string $recipeId): bool;

    public function insertCollectionItem(string $userId, string $collectionId, string $recipeId): bool;

    public function insertReview(string $id, string $userId, string $recipeId, ?int $rating, string $body): bool;
}
