<?php

declare(strict_types=1);

namespace App\Recipe\Application\Query;

use App\Recipe\Application\ReadModel\EditorialRecipeListItem;

interface EditorialRecipeListQuery
{
    /** @return list<EditorialRecipeListItem> */
    public function findByAuthor(string $authorId): array;

    /** @return list<EditorialRecipeListItem> */
    public function findAll(): array;
}
