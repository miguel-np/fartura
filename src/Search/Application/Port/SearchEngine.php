<?php

declare(strict_types=1);

namespace App\Search\Application\Port;

interface SearchEngine
{
    /**
     * Search public recipes across all content languages.
     *
     * The locale parameter represents the interface language and only affects
     * which translation is preferred when a recipe has multiple matches.
     *
     * @return list<array{
     *     recipe_id: string,
     *     slug: string,
     *     title: string,
     *     description: ?string,
     *     locale: string,
     *     minutes: int,
     *     servings: ?int,
     *     cover_media_id: ?string
     * }>
     */
    public function search(string $query, string $locale = 'es', int $limit = 20): array;
}
