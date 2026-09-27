<?php

declare(strict_types=1);

namespace App\Search\Infrastructure\Persistence;

use App\Search\Application\Port\SearchEngine;
use Doctrine\DBAL\Connection;

final class PostgresRecipeSearch implements SearchEngine
{
    public function __construct(
        private readonly Connection $connection,
    ) {}

    public function search(string $query, int $limit = 20): array
    {
        $query = trim($query);
        if ('' === $query) {
            return [];
        }

        $limit = max(1, min($limit, 50));
        $like = '%' . addcslashes($query, '%_\\') . '%';

        $rows = $this->connection->fetchAllAssociative(
            'SELECT r.slug, v.title, v.description
             FROM recipe r
             INNER JOIN recipe_version v ON v.recipe_id = r.id
             WHERE v.status = :status
               AND (v.title ILIKE :query ESCAPE '\\' OR v.description ILIKE :query ESCAPE '\\')
             ORDER BY v.title ASC
             LIMIT ' . $limit,
            ['status' => 'published', 'query' => $like],
        );

        return array_map(static fn(array $row): array => [
            'slug' => (string) $row['slug'],
            'title' => (string) $row['title'],
            'description' => null === $row['description'] ? null : (string) $row['description'],
        ], $rows);
    }
}
