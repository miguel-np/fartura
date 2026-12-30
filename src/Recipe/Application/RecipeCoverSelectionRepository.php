<?php

declare(strict_types=1);

namespace App\Recipe\Application;

use App\Recipe\Domain\Model\RecipeId;

interface RecipeCoverSelectionRepository
{
    public function read(RecipeId $recipeId, string $authorId): ?RecipeCoverSelection;

    public function title(RecipeId $recipeId, string $authorId): ?string;
    public function stage(RecipeId $recipeId, string $authorId, string $assetId, RecipeCoverSelection $expected): bool;
    public function apply(RecipeId $recipeId, string $authorId, string $assetId, RecipeCoverSelection $expected): bool;
    public function clearPending(RecipeId $recipeId, string $authorId, RecipeCoverSelection $expected): bool;
    public function removeCover(RecipeId $recipeId, string $authorId, RecipeCoverSelection $expected): bool;
}
