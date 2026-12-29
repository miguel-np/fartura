<?php

declare(strict_types=1);

namespace App\Review\Application\Query;

interface FavoriteRecipeReadRepository
{
    /** @return list<array{recipe_id: string, slug: string, title: string, content_locale: string}> */
    public function listForOwner(string $ownerId, string $locale, string $query = ''): array;
}
