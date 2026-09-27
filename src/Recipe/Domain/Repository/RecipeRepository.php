<?php

declare(strict_types=1);

namespace App\Recipe\Domain\Repository;

use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;

interface RecipeRepository
{
    public function save(Recipe $recipe): void;

    public function get(RecipeId $id): ?Recipe;

    public function findPublishedBySlug(string $slug): ?Recipe;

    /** @return list<Recipe> */
    public function findPublished(): array;
}
