<?php

declare(strict_types=1);

namespace App\Discovery\Application\Ranking;

enum RankingSignal: string
{
    case TextRelevance = 'text_relevance';
    case LocaleMatch = 'locale_match';
    case Quality = 'quality';
    case Freshness = 'freshness';
    case Popularity = 'popularity';
    case Favorites = 'favorites';
    case Interaction = 'interaction';
    case TaxonomyRelation = 'taxonomy_relation';
    case Context = 'context';
    case Exploration = 'exploration';
    case PublicationOrder = 'publication_order';
}
