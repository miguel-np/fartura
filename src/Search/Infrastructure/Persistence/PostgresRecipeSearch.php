<?php

declare(strict_types=1);

namespace App\Search\Infrastructure\Persistence;

use App\Search\Application\Port\SearchEngine;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;

final class PostgresRecipeSearch implements SearchEngine
{
    public function __construct(
        private readonly Connection $connection,
    ) {}

    public function search(string $query, string $locale = 'es', int $limit = 20): array
    {
        if (!in_array($locale, ['es', 'gl'], true)) {
            throw new InvalidArgumentException('Recipe locale must be es or gl.');
        }

        $query = trim($query);
        if ('' === $query) {
            return [];
        }

        $limit = max(1, min($limit, 50));

        $rows = $this->connection->fetchAllAssociative(
            'WITH ranked AS (
                SELECT
                    l.recipe_id,
                    s.slug,
                    l.title,
                    l.description,
                    l.locale,
                    ROW_NUMBER() OVER (
                        PARTITION BY l.recipe_id
                        ORDER BY
                            CASE WHEN l.locale = :interface_locale THEN 0 ELSE 1 END,
                            l.locale ASC
                    ) AS row_number
                FROM recipe_localized_slug s
                INNER JOIN recipe_localization l
                    ON l.recipe_id = s.recipe_id AND l.locale = s.locale AND l.slug = s.slug
                INNER JOIN recipe_version v
                    ON v.id = l.version_id AND v.status = :status
                WHERE s.is_current = TRUE
                  AND s.is_public = TRUE
                  AND l.is_published = TRUE
                  AND NOT EXISTS (
                      SELECT 1
                      FROM content_moderation cm
                      WHERE cm.target_type = \'recipe\'
                        AND cm.target_id = l.recipe_id
                        AND cm.visibility = \'hidden\'
                  )
                  AND (position(lower(:query) in lower(l.title)) > 0 OR position(lower(:query) in lower(coalesce(l.description, \'\'))) > 0)
            )
            SELECT recipe_id, slug, title, description, locale
            FROM ranked
            WHERE row_number = 1
            ORDER BY title ASC
            LIMIT ' . $limit,
            ['status' => 'published', 'interface_locale' => $locale, 'query' => $query],
        );

        return array_map(static fn(array $row): array => [
            'recipe_id' => (string) $row['recipe_id'],
            'slug' => (string) $row['slug'],
            'title' => (string) $row['title'],
            'description' => null === $row['description'] ? null : (string) $row['description'],
            'locale' => (string) $row['locale'],
        ], $rows);
    }
}
