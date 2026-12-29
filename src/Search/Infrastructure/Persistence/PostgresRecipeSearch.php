<?php

declare(strict_types=1);

namespace App\Search\Infrastructure\Persistence;

use App\Discovery\Application\Ranking\RankingCandidate;
use App\Discovery\Application\Ranking\RankingPolicy;
use App\Discovery\Application\Ranking\RankingProfile;
use App\Search\Application\Port\SearchEngine;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;

final class PostgresRecipeSearch implements SearchEngine
{
    public function __construct(
        private readonly Connection $connection,
        private readonly RankingPolicy $rankingPolicy,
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

        /** @var list<array{
         *     recipe_id: string,
         *     slug: string,
         *     title: string,
         *     description: string|null,
         *     locale: string,
         *     text_relevance: float|int|string,
         *     locale_match: float|int|string,
         *     quality_score: float|int|string,
         *     popularity_score: float|int|string,
         *     favorites_score: float|int|string,
         *     freshness_score: float|int|string|null
         * }> $rows */
        $rows = $this->connection->fetchAllAssociative(
            <<<'SQL'
            WITH matching_localizations AS MATERIALIZED (
                SELECT recipe_id, version_id, locale, slug, title, description, modified_at, published_at
                FROM recipe_localization
                WHERE is_published
                  AND (
                      lower(title) LIKE lower(:pattern) ESCAPE '!'
                      OR lower(description) LIKE lower(:pattern) ESCAPE '!'
                  )
            ),
            matching_ids AS (
                SELECT DISTINCT recipe_id FROM matching_localizations
            ),
            review_stats AS (
                SELECT
                    recipe_id,
                    AVG(rating) AS average_rating,
                    COUNT(*) AS rating_count
                FROM recipe_review
                INNER JOIN matching_ids USING (recipe_id)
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
            favorite_stats AS (
                SELECT recipe_id, COUNT(*) AS favorite_count
                FROM recipe_favorite
                INNER JOIN matching_ids USING (recipe_id)
                GROUP BY recipe_id
            ),
            matches AS (
                SELECT
                    l.recipe_id,
                    s.slug,
                    l.title,
                    l.description,
                    l.locale,
                    CASE
                        WHEN lower(l.title) = lower(:query) THEN 1.0
                        WHEN left(lower(l.title), char_length(lower(:query))) = lower(:query) THEN 0.9
                        WHEN position(lower(:query) in lower(l.title)) > 0 THEN 0.75
                        ELSE 0.40
                    END AS text_relevance,
                    CASE WHEN l.locale = :interface_locale THEN 1.0 ELSE 0.0 END AS locale_match,
                    (
                        0.45 * (
                            (
                                CASE WHEN btrim(COALESCE(l.description, '')) <> '' THEN 1 ELSE 0 END
                                + CASE WHEN v.prep_minutes IS NOT NULL OR v.cook_minutes IS NOT NULL THEN 1 ELSE 0 END
                                + CASE WHEN v.servings IS NOT NULL THEN 1 ELSE 0 END
                                + CASE WHEN v.difficulty IS NOT NULL THEN 1 ELSE 0 END
                                + CASE WHEN EXISTS (SELECT 1 FROM recipe_ingredient WHERE version_id = v.id) THEN 1 ELSE 0 END
                                + CASE WHEN EXISTS (SELECT 1 FROM recipe_step WHERE version_id = v.id) THEN 1 ELSE 0 END
                            ) / 6.0
                        )
                        + 0.55 * COALESCE(rs.average_rating / 5.0, 0.0)
                    ) AS quality_score,
                    LEAST(1.0, COALESCE(rs.rating_count, 0) / 20.0) AS popularity_score,
                    LEAST(1.0, COALESCE(fs.favorite_count, 0) / 20.0) AS favorites_score,
                    CASE
                        WHEN COALESCE(l.modified_at, l.published_at) IS NULL THEN NULL
                        ELSE GREATEST(
                            0.0,
                            LEAST(
                                1.0,
                                1.0 - EXTRACT(
                                    EPOCH FROM (
                                        CURRENT_TIMESTAMP::timestamp
                                        - COALESCE(l.modified_at, l.published_at)
                                    )
                                ) / 2592000.0
                            )
                        )
                    END AS freshness_score
                FROM recipe_localized_slug s
                INNER JOIN recipe r
                    ON r.id = s.recipe_id
                   AND r.deleted_at IS NULL
                INNER JOIN matching_localizations l
                    ON l.recipe_id = s.recipe_id
                   AND l.locale = s.locale
                   AND l.slug = s.slug
                INNER JOIN recipe_version v
                    ON v.id = l.version_id
                   AND v.status = 'published'
                LEFT JOIN review_stats rs
                    ON rs.recipe_id = l.recipe_id
                LEFT JOIN favorite_stats fs
                    ON fs.recipe_id = l.recipe_id
                WHERE s.is_current = TRUE
                  AND s.is_public = TRUE
                  AND NOT EXISTS (
                      SELECT 1
                      FROM content_moderation cm
                      WHERE cm.target_type = 'recipe'
                        AND cm.target_id = l.recipe_id
                        AND cm.visibility = 'hidden'
                  )
            ),
            localized AS (
                SELECT DISTINCT ON (recipe_id) *
                FROM matches
                ORDER BY recipe_id, text_relevance DESC, locale_match DESC, locale ASC
            )
            SELECT
                recipe_id,
                slug,
                title,
                description,
                locale,
                text_relevance,
                locale_match,
                quality_score,
                popularity_score,
                favorites_score,
                freshness_score
            FROM localized
            ORDER BY
                text_relevance DESC,
                locale_match DESC,
                quality_score DESC,
                popularity_score DESC,
                favorites_score DESC,
                title ASC,
                recipe_id ASC
            LIMIT :limit
            SQL,
            [
                'query' => $query,
                'pattern' => '%' . strtr($query, ['!' => '!!', '%' => '!%', '_' => '!_']) . '%',
                'interface_locale' => $locale,
                'limit' => $limit,
            ],
            [
                'limit' => ParameterType::INTEGER,
            ],
        );

        $candidates = array_map(
            static fn(array $row): RankingCandidate => new RankingCandidate(
                id: (string) $row['recipe_id'],
                tieBreaker: (string) $row['title'],
                signals: [
                    'text_relevance' => (float) $row['text_relevance'],
                    'locale_match' => (float) $row['locale_match'],
                    'quality' => (float) $row['quality_score'],
                    'popularity' => (float) $row['popularity_score'],
                    'favorites' => (float) $row['favorites_score'],
                    'freshness' => null === $row['freshness_score'] ? null : (float) $row['freshness_score'],
                    'interaction' => null,
                ],
            ),
            $rows,
        );

        $ranked = $this->rankingPolicy->rank($candidates, RankingProfile::Search);
        $byId = [];

        foreach ($rows as $row) {
            $byId[(string) $row['recipe_id']] = [
                'recipe_id' => (string) $row['recipe_id'],
                'slug' => (string) $row['slug'],
                'title' => (string) $row['title'],
                'description' => null === $row['description'] ? null : (string) $row['description'],
                'locale' => (string) $row['locale'],
            ];
        }

        return array_map(
            static fn(RankingCandidate $candidate): array => $byId[$candidate->id],
            $ranked,
        );
    }
}
