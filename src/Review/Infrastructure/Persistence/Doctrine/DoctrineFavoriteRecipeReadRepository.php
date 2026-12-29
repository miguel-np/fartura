<?php

declare(strict_types=1);

namespace App\Review\Infrastructure\Persistence\Doctrine;

use App\Review\Application\Query\FavoriteRecipeReadRepository;
use App\Shared\Infrastructure\Persistence\Doctrine\PublicRecipeReadRelation;
use App\Shared\Infrastructure\Persistence\Doctrine\ReadRow;
use Doctrine\DBAL\Connection;

final readonly class DoctrineFavoriteRecipeReadRepository implements FavoriteRecipeReadRepository
{
    public function __construct(private Connection $connection) {}

    public function listForOwner(string $ownerId, string $locale, string $query = ''): array
    {
        $sql = 'WITH localized AS (
                SELECT r.id AS recipe_id, s.slug, l.title, l.locale AS content_locale,
                    ' . PublicRecipeReadRelation::PREFERRED_LOCALE_RANK . ' ' . PublicRecipeReadRelation::FROM . '
                INNER JOIN recipe_favorite f ON f.recipe_id = r.id
                WHERE f.user_id = :user AND ' . PublicRecipeReadRelation::VISIBLE . '
            )
            SELECT recipe_id, slug, title, content_locale
            FROM localized
            WHERE locale_rank = 1 AND (:query = \'\' OR title ILIKE :like_query)
            ORDER BY title ASC';

        return array_map(
            static fn(array $row): array => [
                'recipe_id' => ReadRow::string($row, 'recipe_id'),
                'slug' => ReadRow::string($row, 'slug'),
                'title' => ReadRow::string($row, 'title'),
                'content_locale' => ReadRow::string($row, 'content_locale'),
            ],
            $this->connection->fetchAllAssociative($sql, [
                'user' => $ownerId,
                'locale' => $locale,
                'query' => $query,
                'like_query' => '%' . $query . '%',
            ]),
        );
    }
}
