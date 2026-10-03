<?php

declare(strict_types=1);

namespace App\Recipe\Application\Query;

interface EditorialRecipeListQuery
{
    /** @return list<EditorialRecipeListItem> */
    public function forAuthor(string $authorId): array;
}
