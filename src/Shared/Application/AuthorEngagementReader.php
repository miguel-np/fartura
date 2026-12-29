<?php

declare(strict_types=1);

namespace App\Shared\Application;

use DateTimeImmutable;

interface AuthorEngagementReader
{
    /**
     * Returns private, aggregated activity for the authenticated author's publicly visible recipes.
     *
     * @return array{
     *     summary: array{published_recipes:int, impressions:int, opens:int, saves:int, shares:int, cooking_starts:int, completed_steps:int, related_clicks:int, author_recipe_clicks:int},
     *     recipes: array<string, array{impressions:int, opens:int, saves:int, shares:int, cooking_starts:int, completed_steps:int, related_clicks:int, author_recipe_clicks:int}>
     * }
     */
    public function forAuthor(string $authorId, DateTimeImmutable $from, DateTimeImmutable $to): array;
}
