<?php

declare(strict_types=1);

namespace App\Analytics\Application;

use App\Analytics\Application\Query\AuthorEngagementReadRepository;
use App\Shared\Application\AuthorEngagementReader;
use DateTimeImmutable;

final class AuthorEngagementReport implements AuthorEngagementReader
{
    public function __construct(
        private readonly AuthorEngagementReadRepository $reads,
    ) {}

    public function forAuthor(string $authorId, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $recipes = $this->reads->findForAuthor($authorId, $from, $to);

        $summary = [
            'published_recipes' => 0,
            'impressions' => 0,
            'opens' => 0,
            'saves' => 0,
            'shares' => 0,
            'cooking_starts' => 0,
            'completed_steps' => 0,
            'related_clicks' => 0,
            'author_recipe_clicks' => 0,
        ];
        foreach ($recipes as $metrics) {
            ++$summary['published_recipes'];
            foreach ($metrics as $metric => $count) {
                $summary[$metric] += $count;
            }
        }

        return [
            'summary' => $summary,
            'recipes' => $recipes,
        ];
    }
}
