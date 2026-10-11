<?php

declare(strict_types=1);

namespace App\Recipe\Infrastructure\Persistence\Doctrine;

use App\Recipe\Application\Query\PublicAuthorRecipesQuery;
use App\Recipe\Application\ReadModel\HomeRecipeCard;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;

final readonly class DoctrinePublicAuthorRecipesQuery implements PublicAuthorRecipesQuery
{
    public function __construct(private Connection $connection) {}

    public function countVisiblePublished(string $authorId): int
    {
        return (int) $this->connection->fetchOne(
            <<<'SQL'
            SELECT COUNT(*)
            FROM recipe r
            WHERE r.author_id = :author_id
              AND r.deleted_at IS NULL
              AND NOT EXISTS (
                  SELECT 1
                  FROM content_moderation moderation
                  WHERE moderation.target_type = 'recipe'
                    AND moderation.target_id = r.id
                    AND moderation.visibility = 'hidden'
              )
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
                    AND localization.version_id = published_version.id
                    AND published_version.status = 'published'
                    AND published_version.version_number = (
                        SELECT MAX(latest_version.version_number)
                        FROM recipe_version latest_version
                        WHERE latest_version.recipe_id = r.id
                          AND latest_version.status = 'published'
                    )
                    AND localization.is_published = TRUE
              )
            SQL,
            ['author_id' => $authorId],
        );
    }

    public function findVisiblePublished(string $authorId, string $locale, int $limit, int $offset): array
    {
        if (!in_array($locale, ['es', 'gl'], true)) {
            throw new InvalidArgumentException('Author profile locale must be es or gl.');
        }
        if ($limit < 1 || $limit > 100 || $offset < 0) {
            throw new InvalidArgumentException('Author profile pagination bounds are invalid.');
        }

        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
            SELECT
                r.id::text AS id,
                localization.slug,
                localization.locale AS content_locale,
                localization.title,
                localization.description,
                r.cover_media_id::text AS cover_media_id,
                published_version.prep_minutes,
                published_version.cook_minutes,
                published_version.servings,
                published_version.difficulty
            FROM recipe r
            INNER JOIN LATERAL (
                SELECT version.id, version.version_number, version.prep_minutes,
                       version.cook_minutes, version.servings, version.difficulty
                FROM recipe_version version
                WHERE version.recipe_id = r.id
                  AND version.status = 'published'
                ORDER BY version.version_number DESC
                LIMIT 1
            ) published_version ON TRUE
            INNER JOIN LATERAL (
                SELECT localization.locale, localization.slug, localization.title,
                       localization.description, localization.published_at, localization.modified_at
                FROM recipe_localization localization
                INNER JOIN recipe_localized_slug public_slug
                    ON public_slug.recipe_id = localization.recipe_id
                   AND public_slug.locale = localization.locale
                   AND public_slug.slug = localization.slug
                   AND public_slug.is_current = TRUE
                   AND public_slug.is_public = TRUE
                WHERE localization.recipe_id = r.id
                  AND localization.version_id = published_version.id
                  AND localization.is_published = TRUE
                ORDER BY CASE WHEN localization.locale = :locale THEN 0 ELSE 1 END,
                         localization.locale ASC
                LIMIT 1
            ) localization ON TRUE
            WHERE r.author_id = :author_id
              AND r.deleted_at IS NULL
              AND NOT EXISTS (
                  SELECT 1
                  FROM content_moderation moderation
                  WHERE moderation.target_type = 'recipe'
                    AND moderation.target_id = r.id
                    AND moderation.visibility = 'hidden'
              )
            ORDER BY COALESCE(localization.modified_at, localization.published_at) DESC NULLS LAST,
                     LOWER(localization.title) ASC,
                     r.id ASC
            LIMIT :limit OFFSET :offset
            SQL,
            [
                'author_id' => $authorId,
                'locale' => $locale,
                'limit' => $limit,
                'offset' => $offset,
            ],
            ['limit' => ParameterType::INTEGER, 'offset' => ParameterType::INTEGER],
        );

        return array_map(
            static fn (array $row): HomeRecipeCard => new HomeRecipeCard(
                id: (string) $row['id'],
                slug: (string) $row['slug'],
                title: (string) $row['title'],
                contentLocale: (string) $row['content_locale'],
                description: null === $row['description'] ? null : (string) $row['description'],
                prepMinutes: null === $row['prep_minutes'] ? null : (int) $row['prep_minutes'],
                cookMinutes: null === $row['cook_minutes'] ? null : (int) $row['cook_minutes'],
                servings: null === $row['servings'] ? null : (int) $row['servings'],
                difficulty: null === $row['difficulty'] ? null : (string) $row['difficulty'],
                averageRating: null,
                ratingCount: 0,
                coverMediaId: null === $row['cover_media_id'] ? null : (string) $row['cover_media_id'],
            ),
            $rows,
        );
    }
}
