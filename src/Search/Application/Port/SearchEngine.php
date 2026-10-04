<?php

declare(strict_types=1);

namespace App\Search\Application\Port;

interface SearchEngine
{
    /** @return list<array{slug: string, title: string, description: ?string}> */
    public function search(string $query, string $locale = 'es', int $limit = 20): array;
}
