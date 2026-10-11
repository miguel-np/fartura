<?php

declare(strict_types=1);

namespace App\Analytics\Application;

use Doctrine\DBAL\Connection;

final class ProductAnalyticsReport
{
    public function __construct(
        private readonly Connection $connection,
    ) {}

    /**
     * @return array<string, int|float>
     */
    public function summarize(\DateTimeImmutable $from, \DateTimeImmutable $to): array
    {
        $row = $this->connection->fetchAssociative(
            <<<'SQL'
            SELECT
                COUNT(DISTINCT session_hash) AS sessions,
                COUNT(*) FILTER (WHERE event_name = 'search_started') AS searches_started,
                COUNT(*) FILTER (WHERE event_name = 'search_no_results') AS searches_without_results,
                COUNT(*) FILTER (WHERE event_name = 'recipe_opened') AS recipe_opens,
                COUNT(*) FILTER (WHERE event_name = 'recipe_impression') AS recipe_impressions,
                COUNT(*) FILTER (WHERE event_name = 'search_result_clicked') AS search_result_clicks,
                COUNT(*) FILTER (
                    WHERE event_name = 'recipe_impression'
                      AND properties->>'surface' = 'search'
                ) AS search_recipe_impressions,
                COUNT(*) FILTER (WHERE event_name = 'homepage_recipe_clicked') AS homepage_recipe_clicks,
                COUNT(*) FILTER (
                    WHERE event_name = 'recipe_impression'
                      AND properties->>'surface' = 'home'
                ) AS homepage_recipe_impressions,
                COUNT(*) FILTER (WHERE event_name = 'favorite_added') AS favorites_added,
                COUNT(*) FILTER (WHERE event_name = 'author_profile_opened') AS author_profile_opens,
                COUNT(*) FILTER (WHERE event_name = 'author_recipe_clicked') AS author_profile_recipe_clicks
            FROM product_analytics_event
            WHERE occurred_at >= :from
              AND occurred_at < :to
            SQL,
            [
                'from' => $from->format('Y-m-d H:i:s'),
                'to' => $to->format('Y-m-d H:i:s'),
            ],
        );

        $sessions = (int) ($row['sessions'] ?? 0);
        $searchesStarted = (int) ($row['searches_started'] ?? 0);
        $searchesWithoutResults = (int) ($row['searches_without_results'] ?? 0);
        $recipeOpens = (int) ($row['recipe_opens'] ?? 0);
        $recipeImpressions = (int) ($row['recipe_impressions'] ?? 0);
        $searchClicks = (int) ($row['search_result_clicks'] ?? 0);
        $searchImpressions = (int) ($row['search_recipe_impressions'] ?? 0);
        $homepageClicks = (int) ($row['homepage_recipe_clicks'] ?? 0);
        $homepageImpressions = (int) ($row['homepage_recipe_impressions'] ?? 0);
        $favoritesAdded = (int) ($row['favorites_added'] ?? 0);
        $authorProfileOpens = (int) ($row['author_profile_opens'] ?? 0);
        $authorProfileRecipeClicks = (int) ($row['author_profile_recipe_clicks'] ?? 0);

        return [
            'sessions' => $sessions,
            'searches_started' => $searchesStarted,
            'searches_without_results' => $searchesWithoutResults,
            'search_no_result_rate' => $this->rate($searchesWithoutResults, $searchesStarted),
            'recipe_impressions' => $recipeImpressions,
            'recipe_opens' => $recipeOpens,
            'recipe_open_rate' => $this->rate($recipeOpens, $recipeImpressions),
            'search_recipe_impressions' => $searchImpressions,
            'search_result_clicks' => $searchClicks,
            'search_ctr' => $this->rate($searchClicks, $searchImpressions),
            'homepage_recipe_impressions' => $homepageImpressions,
            'homepage_recipe_clicks' => $homepageClicks,
            'homepage_ctr' => $this->rate($homepageClicks, $homepageImpressions),
            'favorites_added' => $favoritesAdded,
            'save_rate' => $this->rate($favoritesAdded, $recipeOpens),
            'author_profile_opens' => $authorProfileOpens,
            'author_profile_recipe_clicks' => $authorProfileRecipeClicks,
            'author_profile_recipe_click_rate' => $this->rate($authorProfileRecipeClicks, $authorProfileOpens),
        ];
    }

    private function rate(int $numerator, int $denominator): float
    {
        return 0 === $denominator ? 0.0 : round(($numerator / $denominator) * 100, 2);
    }
}
