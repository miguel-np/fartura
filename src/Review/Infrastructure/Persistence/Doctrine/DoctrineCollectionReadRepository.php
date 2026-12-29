<?php

declare(strict_types=1);

namespace App\Review\Infrastructure\Persistence\Doctrine;

use App\Review\Application\Query\CollectionReadRepository;
use Doctrine\DBAL\Connection;
use UnexpectedValueException;

final readonly class DoctrineCollectionReadRepository implements CollectionReadRepository
{
    private const string VISIBLE_RECIPE_RELATION = <<<'SQL'
        FROM recipe_collection_item i
        INNER JOIN recipe r ON r.id = i.recipe_id
        INNER JOIN recipe_localized_slug s
            ON s.recipe_id = r.id
           AND s.is_current = TRUE
           AND s.is_public = TRUE
        INNER JOIN recipe_localization l
            ON l.recipe_id = s.recipe_id
           AND l.locale = s.locale
           AND l.slug = s.slug
           AND l.is_published = TRUE
        INNER JOIN recipe_version v
            ON v.id = l.version_id
           AND v.status = 'published'
        WHERE r.deleted_at IS NULL
          AND NOT EXISTS (
              SELECT 1 FROM content_moderation cm
              WHERE cm.target_type = 'recipe'
                AND cm.target_id = r.id
                AND cm.visibility = 'hidden'
          )
        SQL;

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
                'item_count' => self::itemCount($row['item_count'] ?? null),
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
                'recipe_id' => self::stringColumn($row, 'recipe_id'),
                'slug' => self::stringColumn($row, 'slug'),
                'title' => self::stringColumn($row, 'title'),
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
            'id' => self::stringColumn($row, 'id'),
            'name' => self::stringColumn($row, 'name'),
            'created_at' => self::stringColumn($row, 'created_at'),
        ];
    }

    /** @param array<string, mixed> $row */
    private static function stringColumn(array $row, string $key): string
    {
        $value = $row[$key] ?? null;
        if (!is_string($value)) {
            throw new UnexpectedValueException(sprintf('Invalid collection read column "%s".', $key));
        }

        return $value;
    }

    private static function itemCount(mixed $value): int
    {
        if (!is_int($value) && !is_string($value)) {
            throw new UnexpectedValueException('Invalid collection item count.');
        }

        $count = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if (false === $count) {
            throw new UnexpectedValueException('Invalid collection item count.');
        }

        return $count;
    }
}
