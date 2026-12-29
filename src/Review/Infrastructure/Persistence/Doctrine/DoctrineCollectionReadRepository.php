<?php

declare(strict_types=1);

namespace App\Review\Infrastructure\Persistence\Doctrine;

use App\Review\Application\Query\CollectionReadRepository;
use App\Shared\Infrastructure\Persistence\Doctrine\PublicRecipeReadRelation;
use App\Shared\Infrastructure\Persistence\Doctrine\ReadRow;
use Doctrine\DBAL\Connection;

final readonly class DoctrineCollectionReadRepository implements CollectionReadRepository
{
    private const string VISIBLE_RECIPE_RELATION = PublicRecipeReadRelation::FROM . '
        INNER JOIN recipe_collection_item i ON i.recipe_id = r.id
        WHERE ' . PublicRecipeReadRelation::VISIBLE;

    public function __construct(
        private Connection $connection,
    ) {}

    public function listForOwner(string $ownerId): array
    {
        $sql = 'SELECT c.id, c.name, c.created_at, visible.item_count
            FROM recipe_collection c
            CROSS JOIN LATERAL (
                SELECT COUNT(DISTINCT r.id) AS item_count ' . self::VISIBLE_RECIPE_RELATION . '
                  AND i.collection_id = c.id
            ) visible
            WHERE c.user_id = :user
            ORDER BY c.created_at DESC';

        return array_map(
            static fn(array $row): array => [
                ...self::collectionFields($row),
                'item_count' => ReadRow::integer($row, 'item_count', 0),
            ],
            $this->connection->fetchAllAssociative($sql, ['user' => $ownerId]),
        );
    }

    public function findForOwner(string $ownerId, string $collectionId, string $locale): ?array
    {
        $collection = $this->connection->fetchAssociative(
            'SELECT id, name, created_at
             FROM recipe_collection
             WHERE id = :collection AND user_id = :user',
            ['collection' => $collectionId, 'user' => $ownerId],
        );

        if (false === $collection) {
            return null;
        }

        $sql = 'WITH localized AS (
                SELECT r.id AS recipe_id, s.slug, l.title,
                    ROW_NUMBER() OVER (
                        PARTITION BY r.id
                        ORDER BY CASE WHEN l.locale = :locale THEN 0 ELSE 1 END, l.locale ASC
                    ) AS locale_rank ' . self::VISIBLE_RECIPE_RELATION . '
                  AND i.collection_id = :collection
            )
            SELECT recipe_id, slug, title
            FROM localized
            WHERE locale_rank = 1
            ORDER BY title ASC';

        $items = array_map(
            static fn(array $row): array => [
                'recipe_id' => ReadRow::string($row, 'recipe_id'),
                'slug' => ReadRow::string($row, 'slug'),
                'title' => ReadRow::string($row, 'title'),
            ],
            $this->connection->fetchAllAssociative($sql, ['collection' => $collectionId, 'locale' => $locale]),
        );

        return [
            ...self::collectionFields($collection),
            'items' => $items,
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array{id: string, name: string, created_at: string}
     */
    private static function collectionFields(array $row): array
    {
        return [
            'id' => ReadRow::string($row, 'id'),
            'name' => ReadRow::string($row, 'name'),
            'created_at' => ReadRow::string($row, 'created_at'),
        ];
    }
}
