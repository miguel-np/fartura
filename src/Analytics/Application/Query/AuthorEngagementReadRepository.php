<?php

declare(strict_types=1);

namespace App\Analytics\Application\Query;

use DateTimeImmutable;

interface AuthorEngagementReadRepository
{
    /** @return array<string, array{impressions:int, opens:int, saves:int, shares:int, cooking_starts:int, completed_steps:int, related_clicks:int, author_recipe_clicks:int}> */
    public function findForAuthor(string $authorId, DateTimeImmutable $from, DateTimeImmutable $to): array;
}
