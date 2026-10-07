<?php

declare(strict_types=1);

namespace App\Recipe\Infrastructure\Persistence\Doctrine;

use App\Recipe\Application\Query\HomeDiscoveryQuery;
use App\Recipe\Application\ReadModel\HomeDiscovery;
use App\Recipe\Application\ReadModel\HomeRecipeCard;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;

final readonly class DoctrineHomeDiscoveryQuery implements HomeDiscoveryQuery
{
    private const int LATEST_LIMIT = 6;
    private const int TOP_RATED_LIMIT = 6;
    private const int DIFFERENT_LIMIT = 3;
    private const int MINIMUM_RATINGS = 3;

    public function __construct(
        private Connection $connection,
    ) {}

    public function find(string $locale): HomeDiscovery
    {
        if (!in_array($locale, ['es', 'gl'], true)) {
            throw new InvalidArgumentException('Recipe locale must be es or gl.');
        }

        /** @var list<array{
         *     section: string,
         *     id: string,
         *     slug: string,
         *     title: string,
         *     content_locale: string,
         *     description: string|null,
         *     prep_minutes: int|string|null,
         *     cook_minutes: int|string|null,
         *     servings: int|string|null,
         *     difficulty: string|null,
         *     average_rating: float|int|string|null,
         *     rating_count: int|string,
         * }> $rows */
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
            WITH review_stats AS (
                SELECT
                    recipe_id,
                    AVG(rating) AS average_rating,
                    COUNT(*) AS rating_count
                FROM recipe_review
                WHERE status = 'approved'
                  AND NOT EXISTS (
                      SELECT 1
                      FROM content_moderation cm
                      WHERE cm.target_type = 'review'
                        AND cm.target_id = recipe_review.id
                        AND cm.visibility = 'hidden'
                  )
                GROUP BY recipe_id
            ),
            published AS (
                SELECT
                    r.id,
                    s.slug,
                    l.locale AS content_locale,
                    l.title,
                    l.description,
                    COALESCE(l.modified_at, l.published_at) AS discovery_at,
                    v.prep_minutes,
                    v.cook_minutes,
                    v.servings,
                    v.difficulty,
                    rs.average_rating,
                    COALESCE(rs.rating_count, 0) AS rating_count
                FROM recipe r
                INNER JOIN (
                    SELECT
                        s.*,
                        ROW_NUMBER() OVER (
                            PARTITION BY s.recipe_id
                            ORDER BY CASE WHEN s.locale = :locale THEN 0 ELSE 1 END, s.locale ASC
                        ) AS locale_rank
                    FROM recipe_localized_slug s
                    WHERE s.is_current = TRUE
                      AND s.is_public = TRUE
                ) s
                    ON s.recipe_id = r.id
                   AND s.locale_rank = 1
                INNER JOIN recipe_localization l
                    ON l.recipe_id = s.recipe_id
                   AND l.locale = s.locale
                   AND l.slug = s.slug
                   AND l.is_published = TRUE
                INNER JOIN recipe_version v
                    ON v.id = l.version_id
                   AND v.status = 'published'
                LEFT JOIN review_stats rs
                    ON rs.recipe_id = r.id
                WHERE NOT EXISTS (
                    SELECT 1
                    FROM content_moderation cm
                    WHERE cm.target_type = 'recipe'
                      AND cm.target_id = r.id
                      AND cm.visibility = 'hidden'
                )
            ),
            latest AS (
                SELECT
                    p.*,
                    ROW_NUMBER() OVER (
                        ORDER BY p.discovery_at DESC NULLS LAST, p.title ASC, p.id ASC
                    ) AS position
                FROM published p
                ORDER BY p.discovery_at DESC NULLS LAST, p.title ASC, p.id ASC
                LIMIT :latest_limit
            ),
            top_rated AS (
                SELECT
                    p.*,
                    ROW_NUMBER() OVER (
                        ORDER BY p.average_rating DESC, p.rating_count DESC, p.discovery_at DESC NULLS LAST, p.title ASC, p.id ASC
                    ) AS position
                FROM published p
                WHERE p.rating_count >= :minimum_ratings
                ORDER BY p.average_rating DESC, p.rating_count DESC, p.discovery_at DESC NULLS LAST, p.title ASC, p.id ASC
                LIMIT :top_rated_limit
            ),
            different AS (
                SELECT
                    p.*,
                    ROW_NUMBER() OVER (
                        ORDER BY p.rating_count ASC, p.discovery_at DESC NULLS LAST, p.title ASC, p.id ASC
                    ) AS position
                FROM published p
                WHERE NOT EXISTS (
                    SELECT 1
                    FROM latest l
                    WHERE l.id = p.id
                )
                  AND NOT EXISTS (
                      SELECT 1
                      FROM top_rated tr
                      WHERE tr.id = p.id
                  )
                ORDER BY p.rating_count ASC, p.discovery_at DESC NULLS LAST, p.title ASC, p.id ASC
                LIMIT :different_limit
            ),
            discovery AS (
                SELECT 'latest' AS section, id, slug, title, content_locale, description, prep_minutes, cook_minutes, servings, difficulty, average_rating, rating_count, position
                FROM latest
                UNION ALL
                SELECT 'top_rated' AS section, id, slug, title, content_locale, description, prep_minutes, cook_minutes, servings, difficulty, average_rating, rating_count, position
                FROM top_rated
                UNION ALL
                SELECT 'different' AS section, id, slug, title, content_locale, description, prep_minutes, cook_minutes, servings, difficulty, average_rating, rating_count, position
                FROM different
            )
            SELECT section, id, slug, title, content_locale, description, prep_minutes, cook_minutes, servings, difficulty, average_rating, rating_count, position
            FROM discovery
            ORDER BY CASE section
                WHEN 'latest' THEN 1
                WHEN 'top_rated' THEN 2
                ELSE 3
            END, position
            SQL,
            [
                'locale' => $locale,
                'latest_limit' => self::LATEST_LIMIT,
                'top_rated_limit' => self::TOP_RATED_LIMIT,
                'different_limit' => self::DIFFERENT_LIMIT,
                'minimum_ratings' => self::MINIMUM_RATINGS,
            ],
            [
                'latest_limit' => ParameterType::INTEGER,
                'top_rated_limit' => ParameterType::INTEGER,
                'different_limit' => ParameterType::INTEGER,
                'minimum_ratings' => ParameterType::INTEGER,
            ],
        );

        $sections = [
            'latest' => [],
            'top_rated' => [],
            'different' => [],
        ];

        foreach ($rows as $row) {
            $section = (string) $row['section'];
            if (!array_key_exists($section, $sections)) {
                continue;
            }

            $sections[$section][] = new HomeRecipeCard(
                id: (string) $row['id'],
                slug: (string) $row['slug'],
                title: (string) $row['title'],
                contentLocale: (string) $row['content_locale'],
                description: null === $row['description'] ? null : (string) $row['description'],
                prepMinutes: null === $row['prep_minutes'] ? null : (int) $row['prep_minutes'],
                cookMinutes: null === $row['cook_minutes'] ? null : (int) $row['cook_minutes'],
                servings: null === $row['servings'] ? null : (int) $row['servings'],
                difficulty: null === $row['difficulty'] ? null : (string) $row['difficulty'],
                averageRating: null === $row['average_rating'] ? null : (float) $row['average_rating'],
                ratingCount: (int) $row['rating_count'],
            );
        }

        return new HomeDiscovery(
            latest: $sections['latest'],
            topRated: $sections['top_rated'],
            different: $sections['different'],
        );
    }
    public function related(string $locale, string $excludeRecipeId): array
    {
        if (!in_array($locale, ['es', 'gl'], true)) {
            throw new InvalidArgumentException('Recipe locale must be es or gl.');
        }

        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
            WITH review_stats AS (
                SELECT
                    recipe_id,
                    AVG(rating) AS average_rating,
                    COUNT(*) AS rating_count
                FROM recipe_review
                WHERE status IN ('published', 'approved')
                  AND NOT EXISTS (
                      SELECT 1
                      FROM content_moderation cm
                      WHERE cm.target_type = 'review'
                        AND cm.target_id = recipe_review.id
                        AND cm.visibility = 'hidden'
                  )
                GROUP BY recipe_id
            ),
            localized AS (
                SELECT
                    r.id,
                    s.slug,
                    l.locale AS content_locale,
                    l.title,
                    l.description,
                    COALESCE(l.modified_at, l.published_at) AS discovery_at,
                    v.prep_minutes,
                    v.cook_minutes,
                    v.servings,
                    v.difficulty,
                    rs.average_rating,
                    COALESCE(rs.rating_count, 0) AS rating_count,
                    ROW_NUMBER() OVER (
                        PARTITION BY r.id
                        ORDER BY CASE WHEN l.locale = :locale THEN 0 ELSE 1 END, l.locale ASC
                    ) AS locale_rank
                FROM recipe r
                INNER JOIN recipe_localized_slug s
                    ON s.recipe_id = r.id
                   AND s.is_current = TRUE
                   AND s.is_public = TRUE
                INNER JOIN recipe_localization l
                    ON l.recipe_id = s.recipe_id
                   AND l.locale = s.locale
                   AND l.slug = s.slug
                   AND l.is_published = TRUE
                INNER JOIN recipe_version v
                    ON v.id = l.version_id
                   AND v.status = 'published'
                LEFT JOIN review_stats rs
                    ON rs.recipe_id = r.id
                WHERE r.id <> :exclude_recipe
                  AND NOT EXISTS (
                      SELECT 1
                      FROM content_moderation cm
                      WHERE cm.target_type = 'recipe'
                        AND cm.target_id = r.id
                        AND cm.visibility = 'hidden'
                  )
            )
            SELECT id, slug, title, content_locale, description,
                   prep_minutes, cook_minutes, servings, difficulty,
                   average_rating, rating_count
            FROM localized
            WHERE locale_rank = 1
            ORDER BY rating_count DESC,
                     average_rating DESC NULLS LAST,
                     discovery_at DESC NULLS LAST,
                     title ASC,
                     id ASC
            LIMIT 3
            SQL,
            ['locale' => $locale, 'exclude_recipe' => $excludeRecipeId],
        );

        return array_map(
            static fn(array $row): HomeRecipeCard => new HomeRecipeCard(
                id: (string) $row['id'],
                slug: (string) $row['slug'],
                title: (string) $row['title'],
                contentLocale: (string) $row['content_locale'],
                description: null === $row['description'] ? null : (string) $row['description'],
                prepMinutes: null === $row['prep_minutes'] ? null : (int) $row['prep_minutes'],
                cookMinutes: null === $row['cook_minutes'] ? null : (int) $row['cook_minutes'],
                servings: null === $row['servings'] ? null : (int) $row['servings'],
                difficulty: null === $row['difficulty'] ? null : (string) $row['difficulty'],
                averageRating: null === $row['average_rating'] ? null : (float) $row['average_rating'],
                ratingCount: (int) $row['rating_count'],
            ),
            $rows,
        );
    }

}
