<?php

declare(strict_types=1);

namespace App\Analytics\Application;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;

final class AuthorEngagementReport
{
    public function __construct(
        private readonly Connection $connection,
    ) {}

    /**
     * Returns private, aggregated activity for the authenticated author's publicly visible recipes.
     *
     * @return array{
     *     summary: array{published_recipes:int, impressions:int, opens:int, saves:int, shares:int, cooking_starts:int, completed_steps:int, related_clicks:int, author_recipe_clicks:int},
     *     recipes: array<string, array{impressions:int, opens:int, saves:int, shares:int, cooking_starts:int, completed_steps:int, related_clicks:int, author_recipe_clicks:int}>
     * }
     */
    public function forAuthor(string $authorId, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        /** @var list<array{id: string, impressions: int|string, opens: int|string, saves: int|string, shares: int|string, cooking_starts: int|string, completed_steps: int|string, related_clicks: int|string, author_recipe_clicks: int|string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
            SELECT
                r.id::text AS id,
                COUNT(e.id) FILTER (WHERE e.event_name = 'recipe_impression') AS impressions,
                COUNT(e.id) FILTER (WHERE e.event_name = 'recipe_opened') AS opens,
                COUNT(e.id) FILTER (WHERE e.event_name = 'favorite_added') AS saves,
                COUNT(e.id) FILTER (WHERE e.event_name = 'recipe_shared') AS shares,
                COUNT(e.id) FILTER (WHERE e.event_name = 'cooking_mode_started') AS cooking_starts,
                COUNT(e.id) FILTER (WHERE e.event_name = 'cooking_step_completed') AS completed_steps,
                COUNT(e.id) FILTER (WHERE e.event_name = 'related_recipe_clicked' AND e.properties ->> 'surface' = 'related') AS related_clicks,
                COUNT(e.id) FILTER (WHERE e.event_name = 'author_recipe_clicked' AND e.properties ->> 'surface' = 'author_profile') AS author_recipe_clicks
            FROM recipe r
            LEFT JOIN product_analytics_event e
                ON e.properties ->> 'recipe_id' = r.id::text
                AND e.occurred_at >= :from
                AND e.occurred_at < :to
                AND e.event_name IN (
                    'recipe_impression',
                    'recipe_opened',
                    'favorite_added',
                    'recipe_shared',
                    'cooking_mode_started',
                    'cooking_step_completed',
                    'related_recipe_clicked',
                    'author_recipe_clicked'
                )
            WHERE r.author_id = :author_id
              AND r.deleted_at IS NULL
              AND EXISTS (
                  SELECT 1
                  FROM recipe_version published_version
                  INNER JOIN recipe_localization localization
                      ON localization.version_id = published_version.id
                     AND localization.recipe_id = r.id
                  INNER JOIN recipe_localized_slug public_slug
                      ON public_slug.recipe_id = localization.recipe_id
                     AND public_slug.locale = localization.locale
                     AND public_slug.slug = localization.slug
                     AND public_slug.is_current = TRUE
                     AND public_slug.is_public = TRUE
                  WHERE published_version.recipe_id = r.id
                    AND published_version.status = 'published'
                    AND published_version.version_number = (
                        SELECT MAX(latest_version.version_number)
                        FROM recipe_version latest_version
                        WHERE latest_version.recipe_id = r.id
                          AND latest_version.status = 'published'
                    )
                    AND localization.is_published = TRUE
              )
              AND NOT EXISTS (
                  SELECT 1
                  FROM content_moderation moderation
                  WHERE moderation.target_type = 'recipe'
                    AND moderation.target_id = r.id
                    AND moderation.visibility = 'hidden'
              )
            GROUP BY r.id
            ORDER BY r.id
            SQL,
            [
                'author_id' => $authorId,
                'from' => $from->format('Y-m-d H:i:s.u'),
                'to' => $to->format('Y-m-d H:i:s.u'),
            ],
        );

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
        $recipes = [];

        foreach ($rows as $row) {
            $metrics = [
                'impressions' => (int) $row['impressions'],
                'opens' => (int) $row['opens'],
                'saves' => (int) $row['saves'],
                'shares' => (int) $row['shares'],
                'cooking_starts' => (int) $row['cooking_starts'],
                'completed_steps' => (int) $row['completed_steps'],
                'related_clicks' => (int) $row['related_clicks'],
                'author_recipe_clicks' => (int) $row['author_recipe_clicks'],
            ];
            $recipes[$row['id']] = $metrics;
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
