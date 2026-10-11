<?php

declare(strict_types=1);

namespace App\Recipe\Application\Query;

use App\Recipe\Application\ReadModel\HomeRecipeCard;

interface PublicAuthorRecipesQuery
{
    public function countVisiblePublished(string $authorId): int;

    /**
     * @return list<HomeRecipeCard>
     */
    public function findVisiblePublished(string $authorId, string $locale, int $limit, int $offset): array;
}
