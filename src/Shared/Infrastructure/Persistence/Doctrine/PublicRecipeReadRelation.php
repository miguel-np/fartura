<?php

declare(strict_types=1);

namespace App\Shared\Infrastructure\Persistence\Doctrine;

final class PublicRecipeReadRelation
{
    public const string FROM = <<<'SQL'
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
           AND v.recipe_id = r.id
           AND v.status = 'published'
        SQL;

    public const string VISIBLE = <<<'SQL'
        r.deleted_at IS NULL
        AND NOT EXISTS (
            SELECT 1 FROM content_moderation cm
            WHERE cm.target_type = 'recipe'
              AND cm.target_id = r.id
              AND cm.visibility = 'hidden'
        )
        SQL;

    public const string PREFERRED_LOCALE_RANK = <<<'SQL'
        ROW_NUMBER() OVER (
            PARTITION BY r.id
            ORDER BY CASE WHEN l.locale = :locale THEN 0 ELSE 1 END, l.locale ASC
        ) AS locale_rank
        SQL;

    public const string RECIPE_IDS = 'SELECT r.id ' . self::FROM . ' WHERE ' . self::VISIBLE;

    private function __construct() {}
}
