<?php

declare(strict_types=1);

namespace App\Analytics\Infrastructure\Persistence\Doctrine;

use App\Analytics\Application\Query\AuthorEngagementReadRepository;
use App\Shared\Infrastructure\Persistence\Doctrine\PublicRecipeReadRelation;
use App\Shared\Infrastructure\Persistence\Doctrine\ReadRow;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;

final readonly class DoctrineAuthorEngagementReadRepository implements AuthorEngagementReadRepository
{
    public function __construct(private Connection $connection) {}

    public function findForAuthor(string $authorId, DateTimeImmutable $from, DateTimeImmutable $to): array
    {
        $visibleRecipes = PublicRecipeReadRelation::RECIPE_IDS;
        $rows = $this->connection->fetchAllAssociative(
            <<<SQL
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
              AND r.id IN ($visibleRecipes)
            GROUP BY r.id
            ORDER BY r.id
            SQL,
            [
                'author_id' => $authorId,
                'from' => $from->format('Y-m-d H:i:s.u'),
                'to' => $to->format('Y-m-d H:i:s.u'),
            ],
        );

        $recipes = [];
        foreach ($rows as $row) {
            $recipes[ReadRow::string($row, 'id')] = [
                'impressions' => ReadRow::integer($row, 'impressions', 0),
                'opens' => ReadRow::integer($row, 'opens', 0),
                'saves' => ReadRow::integer($row, 'saves', 0),
                'shares' => ReadRow::integer($row, 'shares', 0),
                'cooking_starts' => ReadRow::integer($row, 'cooking_starts', 0),
                'completed_steps' => ReadRow::integer($row, 'completed_steps', 0),
                'related_clicks' => ReadRow::integer($row, 'related_clicks', 0),
                'author_recipe_clicks' => ReadRow::integer($row, 'author_recipe_clicks', 0),
            ];
        }

        return $recipes;
    }
}
