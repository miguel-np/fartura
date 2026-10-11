<?php

declare(strict_types=1);

namespace App\Recipe\Infrastructure\Persistence\Doctrine;

use App\Discovery\Application\Ranking\RankingCandidate;
use App\Discovery\Application\Ranking\RankingPolicy;
use App\Discovery\Application\Ranking\RankingProfile;
use App\Recipe\Application\Query\HomeDiscoveryQuery;
use App\Recipe\Application\ReadModel\HomeDiscovery;
use App\Recipe\Application\ReadModel\HomeRecipeCard;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;

final readonly class DoctrineHomeDiscoveryQuery implements HomeDiscoveryQuery
{
    private const int CANDIDATE_WINDOW = 1000;
    private const int TOP_RATED_MINIMUM = 3;
    private const int LATEST_LIMIT = 6;
    private const int TOP_RATED_LIMIT = 6;
    private const int DIFFERENT_LIMIT = 3;
    private const int RELATED_LIMIT = 3;

    public function __construct(
        private Connection $connection,
        private RankingPolicy $rankingPolicy,
    ) {}

    public function find(string $locale): HomeDiscovery
    {
        $this->assertLocale($locale);
        $rows = $this->fetchCandidateRows($locale, false);

        $rowsById = [];
        foreach ($rows as $row) {
            $rowsById[(string) $row['id']] = $row;
        }

        $candidates = array_map(
            fn(array $row): RankingCandidate => $this->toCandidate($row),
            $rows,
        );

        $topRatedPool = array_values(array_filter(
            $candidates,
            static fn(RankingCandidate $candidate): bool => (int) $rowsById[$candidate->id]['rating_count'] >= self::TOP_RATED_MINIMUM,
        ));
        $topRatedCandidates = array_slice(
            $this->rankingPolicy->rank($topRatedPool, RankingProfile::HomepageTopRated),
            0,
            self::TOP_RATED_LIMIT,
        );
        $topRatedIds = $this->ids($topRatedCandidates);

        $latestPool = array_values(array_filter(
            $candidates,
            static fn(RankingCandidate $candidate): bool => !isset($topRatedIds[$candidate->id]),
        ));
        $latestCandidates = array_slice(
            $this->rankingPolicy->rank($latestPool, RankingProfile::HomepageLatest),
            0,
            self::LATEST_LIMIT,
        );
        $latestIds = $this->ids($latestCandidates);

        $differentPool = array_values(array_filter(
            $candidates,
            static fn(RankingCandidate $candidate): bool => !isset($latestIds[$candidate->id])
                && !isset($topRatedIds[$candidate->id]),
        ));
        $differentCandidates = $this->rankingPolicy->rank($differentPool, RankingProfile::HomepageDifferent);

        return new HomeDiscovery(
            latest: $this->cards($latestCandidates, $rowsById, self::LATEST_LIMIT),
            topRated: $this->cards($topRatedCandidates, $rowsById, self::TOP_RATED_LIMIT),
            different: $this->cards($differentCandidates, $rowsById, self::DIFFERENT_LIMIT),
        );
    }

    public function related(string $locale, string $excludeRecipeId): array
    {
        $this->assertLocale($locale);
        $rows = $this->fetchCandidateRows($locale, true);

        $rowsById = [];
        foreach ($rows as $row) {
            $rowsById[(string) $row['id']] = $row;
        }

        $relatedRows = array_values(array_filter(
            $rows,
            static fn(array $row): bool => (string) $row['id'] !== $excludeRecipeId,
        ));

        $candidates = array_map(
            fn(array $row): RankingCandidate => $this->toCandidate($row),
            $relatedRows,
        );

        return $this->cards(
            $this->rankingPolicy->rank($candidates, RankingProfile::Related),
            $rowsById,
            self::RELATED_LIMIT,
        );
    }

    private function assertLocale(string $locale): void
    {
        if (!in_array($locale, ['es', 'gl'], true)) {
            throw new InvalidArgumentException('Recipe locale must be es or gl.');
        }
    }

    /**
     * @return list<array{
     *     id: string,
     *     slug: string,
     *     cover_media_id: string|null,
     *     title: string,
     *     content_locale: string,
     *     description: string|null,
     *     prep_minutes: int|string|null,
     *     cook_minutes: int|string|null,
     *     servings: int|string|null,
     *     difficulty: string|null,
     *     average_rating: float|int|string|null,
     *     rating_count: int|string,
     *     quality_score: float|int|string,
     *     popularity_score: float|int|string,
     *     favorites_score: float|int|string,
     *     freshness_score: float|int|string|null,
     *     locale_match: float|int|string,
     *     publication_order_score: float|int|string
     * }>
     */
    private function fetchCandidateRows(string $locale, bool $includePublishedReviews): array
    {
        $reviewStatuses = $includePublishedReviews ? "'published', 'approved'" : "'approved'";
        /** @var list<array{
         *     id: string,
         *     slug: string,
         *     cover_media_id: string|null,
         *     title: string,
         *     content_locale: string,
         *     description: string|null,
         *     prep_minutes: int|string|null,
         *     cook_minutes: int|string|null,
         *     servings: int|string|null,
         *     difficulty: string|null,
         *     average_rating: float|int|string|null,
         *     rating_count: int|string,
         *     quality_score: float|int|string,
         *     popularity_score: float|int|string,
         *     favorites_score: float|int|string,
         *     freshness_score: float|int|string|null,
         *     locale_match: float|int|string,
         *     publication_order_score: float|int|string
         * }> $rows */
        $rows = $this->connection->fetchAllAssociative(
            <<<SQL
            WITH review_stats AS (
                SELECT
                    recipe_id,
                    AVG(rating) AS average_rating,
                    COUNT(*) AS rating_count
                FROM recipe_review
                WHERE status IN ($reviewStatuses)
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
                GROUP BY recipe_id
            ),
            ingredient_counts AS (
                SELECT version_id, COUNT(*) AS ingredient_count
                FROM recipe_ingredient
                GROUP BY version_id
            ),
            step_counts AS (
                SELECT version_id, COUNT(*) AS step_count
                FROM recipe_step
                GROUP BY version_id
            ),
            published AS (
                SELECT
                    r.id,
                    s.slug,
                    r.cover_media_id,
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
                    (
                        0.45 * (
                            (
                                CASE WHEN btrim(COALESCE(l.description, '')) <> '' THEN 1 ELSE 0 END
                                + CASE WHEN v.prep_minutes IS NOT NULL OR v.cook_minutes IS NOT NULL THEN 1 ELSE 0 END
                                + CASE WHEN v.servings IS NOT NULL THEN 1 ELSE 0 END
                                + CASE WHEN v.difficulty IS NOT NULL THEN 1 ELSE 0 END
                                + CASE WHEN COALESCE(ic.ingredient_count, 0) > 0 THEN 1 ELSE 0 END
                                + CASE WHEN COALESCE(sc.step_count, 0) > 0 THEN 1 ELSE 0 END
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
                    END AS freshness_score,
                    CASE WHEN l.locale = :locale THEN 1.0 ELSE 0.0 END AS locale_match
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
                LEFT JOIN favorite_stats fs
                    ON fs.recipe_id = r.id
                LEFT JOIN ingredient_counts ic
                    ON ic.version_id = v.id
                LEFT JOIN step_counts sc
                    ON sc.version_id = v.id
                WHERE r.deleted_at IS NULL
                  AND NOT EXISTS (
                    SELECT 1
                    FROM content_moderation cm
                    WHERE cm.target_type = 'recipe'
                      AND cm.target_id = r.id
                      AND cm.visibility = 'hidden'
                  )
            ),
            candidate_ids AS (
                (SELECT id FROM published
                 ORDER BY discovery_at DESC NULLS LAST, title ASC, id ASC
                 LIMIT :candidate_window)
                UNION
                (SELECT id FROM published
                 ORDER BY quality_score DESC, popularity_score DESC, discovery_at DESC NULLS LAST, title ASC, id ASC
                 LIMIT :candidate_window)
                UNION
                (SELECT id FROM published
                 ORDER BY favorites_score DESC, quality_score DESC, discovery_at DESC NULLS LAST, title ASC, id ASC
                 LIMIT :candidate_window)
                UNION
                (SELECT id FROM published
                 ORDER BY average_rating DESC NULLS LAST, rating_count DESC, discovery_at DESC NULLS LAST, title ASC, id ASC
                 LIMIT :candidate_window)
                UNION
                (SELECT id FROM published
                 ORDER BY rating_count ASC, discovery_at DESC NULLS LAST, title ASC, id ASC
                 LIMIT :candidate_window)
                UNION
                (SELECT id FROM published
                 ORDER BY rating_count ASC, discovery_at ASC NULLS LAST, title ASC, id ASC
                 LIMIT :candidate_window)
            )
            , candidate_pool AS (
                SELECT
                    p.*,
                    ROW_NUMBER() OVER (
                        ORDER BY p.discovery_at DESC NULLS LAST, p.title ASC, p.id ASC
                    ) AS publication_position,
                    COUNT(*) OVER () AS candidate_count
                FROM published p
                INNER JOIN candidate_ids c
                    ON c.id = p.id
            )
            SELECT
                id,
                slug,
                cover_media_id,
                title,
                content_locale,
                description,
                prep_minutes,
                cook_minutes,
                servings,
                difficulty,
                average_rating,
                rating_count,
                quality_score,
                popularity_score,
                favorites_score,
                freshness_score,
                locale_match,
                CASE
                    WHEN candidate_count <= 1 THEN 1.0
                    ELSE 1.0 - (
                        (publication_position - 1)::numeric
                        / NULLIF(candidate_count - 1, 0)
                    )
                END AS publication_order_score
            FROM candidate_pool
            ORDER BY title ASC, id ASC
            SQL,
            [
                'locale' => $locale,
                'candidate_window' => self::CANDIDATE_WINDOW,
            ],
            [
                'candidate_window' => ParameterType::INTEGER,
            ],
        );

        return $rows;
    }

    /** @param array<string, mixed> $row */
    private function toCandidate(array $row): RankingCandidate
    {
        return new RankingCandidate(
            id: (string) $row['id'],
            tieBreaker: (string) $row['title'],
            signals: [
                'locale_match' => (float) $row['locale_match'],
                'quality' => (float) $row['quality_score'],
                'freshness' => null === $row['freshness_score'] ? null : (float) $row['freshness_score'],
                'popularity' => (float) $row['popularity_score'],
                'favorites' => (float) $row['favorites_score'],
                'exploration' => 1.0 / (1.0 + (int) $row['rating_count']),
                'publication_order' => (float) $row['publication_order_score'],
                'taxonomy_relation' => null,
                'context' => null,
            ],
        );
    }

    /**
     * @param list<RankingCandidate> $candidates
     * @return array<string, bool>
     */
    private function ids(array $candidates): array
    {
        $ids = [];
        foreach ($candidates as $candidate) {
            $ids[$candidate->id] = true;
        }

        return $ids;
    }

    /**
     * @param list<RankingCandidate> $candidates
     * @param array<string, array<string, mixed>> $rowsById
     *
     * @return list<HomeRecipeCard>
     */
    private function cards(array $candidates, array $rowsById, int $limit): array
    {
        $cards = [];

        foreach (array_slice($candidates, 0, $limit) as $candidate) {
            $row = $rowsById[$candidate->id];
            $cards[] = new HomeRecipeCard(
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
                coverMediaId: null === $row['cover_media_id'] ? null : (string) $row['cover_media_id'],
            );
        }

        return $cards;
    }
}
