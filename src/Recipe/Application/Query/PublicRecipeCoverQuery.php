<?php

declare(strict_types=1);

namespace App\Recipe\Application\Query;

use App\Recipe\Domain\Model\RecipeId;

interface PublicRecipeCoverQuery
{
    /** Return the cover identifier only for an eligible public recipe. */
    public function findMediaId(RecipeId $recipeId): ?string;
}
