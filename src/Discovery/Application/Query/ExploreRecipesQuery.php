<?php

declare(strict_types=1);

namespace App\Discovery\Application\Query;

use App\Discovery\Application\ReadModel\ExploreRecipeCard;

interface ExploreRecipesQuery
{
    /** @return list<ExploreRecipeCard> */
    public function explore(string $locale): array;
}
