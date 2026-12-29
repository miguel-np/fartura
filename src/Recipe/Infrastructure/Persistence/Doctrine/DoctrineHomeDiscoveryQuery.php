<?php

declare(strict_types=1);

namespace App\Recipe\Infrastructure\Persistence\Doctrine;

use App\Discovery\Application\Query\ExploreRecipesQuery;
use App\Discovery\Application\Ranking\RankingCandidate;
use App\Discovery\Application\Ranking\RankingPolicy;
use App\Discovery\Application\Ranking\RankingProfile;
use App\Discovery\Application\ReadModel\ExploreRecipeCard;
use App\Recipe\Application\Query\HomeDiscoveryQuery;
use App\Recipe\Application\ReadModel\HomeDiscovery;
use App\Recipe\Application\ReadModel\HomeRecipeCard;
use App\Shared\Infrastructure\Persistence\Doctrine\PublicRecipeReadRelation;
use App\Shared\Infrastructure\Persistence\Doctrine\ReadRow;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;
use Symfony\Contracts\Cache\CacheInterface;
use Symfony\Contracts\Cache\ItemInterface;

final readonly class DoctrineHomeDiscoveryQuery implements HomeDiscoveryQuery, ExploreRecipesQuery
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
        private CacheInterface $cache,
    ) {}

    public function find(string $locale): HomeDiscovery
    {
        $this->assertLocale($locale);
        return $this->remember('home', $locale, fn(): HomeDiscovery => $this->buildHome($locale));
    }

    public function explore(string $locale): array
    {
        $home = $this->find($locale);

        return array_map(
            static fn(HomeRecipeCard $card): ExploreRecipeCard => new ExploreRecipeCard(
                id: $card->id,
                slug: $card->slug,
                title: $card->title,
                contentLocale: $card->contentLocale,
                description: $card->description,
                totalMinutes: $card->getTotalMinutes(),
                servings: $card->servings,
                difficulty: $card->difficulty,
                averageRating: $card->averageRating,
                ratingCount: $card->ratingCount,
                coverMediaId: $card->coverMediaId,
            ),
            [...$home->latest, ...$home->topRated, ...$home->different],
        );
    }

    private function buildHome(string $locale): HomeDiscovery
    {
        $rows = $this->fetchCandidateRows($locale, false);

        $rowsById = [];
        foreach ($rows as $row) {
            $rowsById[ReadRow::string($row, 'id')] = $row;
        }

        $candidates = array_map(
            fn(array $row): RankingCandidate => $this->toCandidate($row),
            $rows,
        );

        $topRatedPool = array_values(array_filter(
            $candidates,
            static fn(RankingCandidate $candidate): bool => ReadRow::integer($rowsById[$candidate->id], 'rating_count', 0) >= self::TOP_RATED_MINIMUM,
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
        $cards = $this->remember('related', $locale, fn(): array => $this->buildRelated($locale));

        return array_slice(array_filter(
            $cards,
            static fn(HomeRecipeCard $card): bool => $card->id !== $excludeRecipeId,
        ), 0, self::RELATED_LIMIT);
    }

    /** @return list<HomeRecipeCard> */
    private function buildRelated(string $locale): array
    {
        $rows = $this->fetchCandidateRows($locale, true);

        $rowsById = [];
        foreach ($rows as $row) {
            $rowsById[ReadRow::string($row, 'id')] = $row;
        }

        $candidates = array_map(
            fn(array $row): RankingCandidate => $this->toCandidate($row),
            $rows,
        );

        return $this->cards(
            $this->rankingPolicy->rank($candidates, RankingProfile::Related),
            $rowsById,
            self::RELATED_LIMIT + 1,
        );
    }

    /**
     * @template T
     * @param callable(): T $build
     * @return T
     */
    private function remember(string $section, string $locale, callable $build): mixed
    {
        // Never publish uncommitted data to a shared cache.
        if ($this->connection->isTransactionActive()) {
            return $build();
        }

        // Writers update one slot per backend to avoid a single global write lock.
        $revision = $this->connection->fetchOne(
            <<<'SQL'
                SELECT CASE
                    WHEN COUNT(*) = 64 AND MIN(slot) = 0 AND MAX(slot) = 63
                    THEN string_agg(revision::text, ',' ORDER BY slot)
                    ELSE NULL
                END
                FROM discovery_cache_revision
                SQL,
        );
        // An incomplete revision inventory cannot establish freshness. Bypass shared cache.
        if (!is_string($revision)) {
            return $build();
        }

        return $this->cache->get(
            "discovery.v1.$section.$locale." . hash('sha256', $revision),
            static function (ItemInterface $item) use ($build): mixed {
                $item->expiresAfter(30);

                return $build();
            },
        );
    }

    private function assertLocale(string $locale): void
    {
        if (!in_array($locale, ['es', 'gl'], true)) {
            throw new InvalidArgumentException('Recipe locale must be es or gl.');
        }
    }

    /** @return list<array<string, mixed>> */
    private function fetchCandidateRows(string $locale, bool $includePublishedReviews): array
    {
        $reviewStatuses = $includePublishedReviews ? "'published', 'approved'" : "'approved'";
        $publicRelation = PublicRecipeReadRelation::FROM;
        $publicVisibility = PublicRecipeReadRelation::VISIBLE;
        $localeRank = PublicRecipeReadRelation::PREFERRED_LOCALE_RANK;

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
            eligible AS (
                SELECT
                    r.id,
                    s.slug,
                    r.cover_media_id,
                    l.locale AS content_locale,
                    l.title,
                    l.description,
                    COALESCE(l.modified_at, l.published_at) AS discovery_at,
                    v.id AS version_id,
                    v.prep_minutes,
                    v.cook_minutes,
                    v.servings,
                    v.difficulty,
                    $localeRank
                $publicRelation
                WHERE $publicVisibility
            ),
            published AS (
                SELECT
                    e.id,
                    e.slug,
                    e.cover_media_id,
                    e.content_locale,
                    e.title,
                    e.description,
                    e.discovery_at,
                    e.prep_minutes,
                    e.cook_minutes,
                    e.servings,
                    e.difficulty,
                    rs.average_rating,
                    COALESCE(rs.rating_count, 0) AS rating_count,
                    (
                        0.45 * (
                            (
                                CASE WHEN btrim(COALESCE(e.description, '')) <> '' THEN 1 ELSE 0 END
                                + CASE WHEN e.prep_minutes IS NOT NULL OR e.cook_minutes IS NOT NULL THEN 1 ELSE 0 END
                                + CASE WHEN e.servings IS NOT NULL THEN 1 ELSE 0 END
                                + CASE WHEN e.difficulty IS NOT NULL THEN 1 ELSE 0 END
                                + CASE WHEN COALESCE(ic.ingredient_count, 0) > 0 THEN 1 ELSE 0 END
                                + CASE WHEN COALESCE(sc.step_count, 0) > 0 THEN 1 ELSE 0 END
                            ) / 6.0
                        )
                        + 0.55 * COALESCE(rs.average_rating / 5.0, 0.0)
                    ) AS quality_score,
                    LEAST(1.0, COALESCE(rs.rating_count, 0) / 20.0) AS popularity_score,
                    LEAST(1.0, COALESCE(fs.favorite_count, 0) / 20.0) AS favorites_score,
                    CASE
                        WHEN e.discovery_at IS NULL THEN NULL
                        ELSE GREATEST(
                            0.0,
                            LEAST(
                                1.0,
                                1.0 - EXTRACT(
                                    EPOCH FROM (
                                        CURRENT_TIMESTAMP::timestamp - e.discovery_at
                                    )
                                ) / 2592000.0
                            )
                        )
                    END AS freshness_score,
                    CASE WHEN e.content_locale = :locale THEN 1.0 ELSE 0.0 END AS locale_match
                FROM eligible e
                LEFT JOIN review_stats rs
                    ON rs.recipe_id = e.id
                LEFT JOIN favorite_stats fs
                    ON fs.recipe_id = e.id
                LEFT JOIN ingredient_counts ic
                    ON ic.version_id = e.version_id
                LEFT JOIN step_counts sc
                    ON sc.version_id = e.version_id
                WHERE e.locale_rank = 1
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
            id: ReadRow::string($row, 'id'),
            tieBreaker: ReadRow::string($row, 'title'),
            signals: [
                'locale_match' => ReadRow::float($row, 'locale_match'),
                'quality' => ReadRow::float($row, 'quality_score'),
                'freshness' => ReadRow::nullableFloat($row, 'freshness_score'),
                'popularity' => ReadRow::float($row, 'popularity_score'),
                'favorites' => ReadRow::float($row, 'favorites_score'),
                'exploration' => 1.0 / (1.0 + ReadRow::integer($row, 'rating_count', 0)),
                'publication_order' => ReadRow::float($row, 'publication_order_score'),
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
                id: ReadRow::string($row, 'id'),
                slug: ReadRow::string($row, 'slug'),
                title: ReadRow::string($row, 'title'),
                contentLocale: ReadRow::string($row, 'content_locale'),
                description: ReadRow::nullableString($row, 'description'),
                prepMinutes: ReadRow::nullableInteger($row, 'prep_minutes', 0),
                cookMinutes: ReadRow::nullableInteger($row, 'cook_minutes', 0),
                servings: ReadRow::nullableInteger($row, 'servings', 0),
                difficulty: ReadRow::nullableString($row, 'difficulty'),
                averageRating: ReadRow::nullableFloat($row, 'average_rating'),
                ratingCount: ReadRow::integer($row, 'rating_count', 0),
                coverMediaId: ReadRow::nullableString($row, 'cover_media_id'),
            );
        }

        return $cards;
    }
}
