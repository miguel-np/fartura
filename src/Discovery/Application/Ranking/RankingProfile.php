<?php

declare(strict_types=1);

namespace App\Discovery\Application\Ranking;

enum RankingProfile: string
{
    case Search = 'search';
    case HomepageLatest = 'homepage_latest';
    case HomepageTopRated = 'homepage_top_rated';
    case HomepageDifferent = 'homepage_different';
    case Related = 'related';

    /**
     * @return array<string, float>
     */
    public function weights(): array
    {
        return match ($this) {
            self::Search => [
                RankingSignal::TextRelevance->value => 0.60,
                RankingSignal::LocaleMatch->value => 0.10,
                RankingSignal::Quality->value => 0.10,
                RankingSignal::Popularity->value => 0.08,
                RankingSignal::Favorites->value => 0.04,
                RankingSignal::Freshness->value => 0.03,
                RankingSignal::Interaction->value => 0.05,
            ],
            self::HomepageLatest => [
                RankingSignal::PublicationOrder->value => 0.995,
                RankingSignal::Freshness->value => 0.002,
                RankingSignal::Quality->value => 0.001,
                RankingSignal::Popularity->value => 0.001,
                RankingSignal::Favorites->value => 0.0005,
                RankingSignal::LocaleMatch->value => 0.0005,
            ],
            self::HomepageTopRated => [
                RankingSignal::Quality->value => 0.60,
                RankingSignal::Popularity->value => 0.25,
                RankingSignal::Freshness->value => 0.10,
                RankingSignal::LocaleMatch->value => 0.05,
            ],
            self::HomepageDifferent => [
                RankingSignal::Exploration->value => 0.60,
                RankingSignal::Freshness->value => 0.15,
                RankingSignal::Quality->value => 0.15,
                RankingSignal::Favorites->value => 0.05,
                RankingSignal::LocaleMatch->value => 0.05,
            ],
            self::Related => [
                RankingSignal::TaxonomyRelation->value => 0.40,
                RankingSignal::Context->value => 0.20,
                RankingSignal::Quality->value => 0.15,
                RankingSignal::Popularity->value => 0.10,
                RankingSignal::Freshness->value => 0.10,
                RankingSignal::LocaleMatch->value => 0.05,
            ],
        };
    }
}
