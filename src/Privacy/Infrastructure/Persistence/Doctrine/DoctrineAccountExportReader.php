<?php

declare(strict_types=1);

namespace App\Privacy\Infrastructure\Persistence\Doctrine;

use App\Privacy\Application\Query\AccountExportReader;
use App\Shared\Infrastructure\Persistence\Doctrine\ReadRow;
use Doctrine\DBAL\Connection;
use UnexpectedValueException;

final readonly class DoctrineAccountExportReader implements AccountExportReader
{
    public function __construct(private Connection $connection) {}

    public function read(string $userId): array
    {
        $parameters = ['user_id' => $userId];

        return [
            'recipes' => $this->recipes($userId),
            'favorites' => $this->connection->fetchAllAssociative(
                'SELECT recipe_id::text AS recipe_id, created_at FROM recipe_favorite WHERE user_id = :user_id ORDER BY created_at',
                $parameters,
            ),
            'collections' => $this->collections($userId),
            'reviews' => $this->connection->fetchAllAssociative(
                'SELECT id::text AS id, recipe_id::text AS recipe_id, rating, body, status, created_at
                 FROM recipe_review WHERE user_id = :user_id ORDER BY created_at',
                $parameters,
            ),
            'ratings' => $this->connection->fetchAllAssociative(
                'SELECT recipe_id::text AS recipe_id, rating, created_at, updated_at FROM recipe_rating WHERE user_id = :user_id ORDER BY created_at, recipe_id',
                $parameters,
            ),
            'reports' => $this->connection->fetchAllAssociative(
                'SELECT id::text AS id, target_type, target_id::text AS target_id, reason, status, resolution_note, created_at, resolved_at
                 FROM content_report WHERE reporter_id = :user_id ORDER BY created_at',
                $parameters,
            ),
            'media' => $this->media($userId),
        ];
    }

    /** @return list<array<string, mixed>> */
    private function recipes(string $userId): array
    {
        $parameters = ['user_id' => $userId];
        $recipes = $this->connection->fetchAllAssociative(
            'SELECT id::text AS id, slug, author_id::text AS author_id FROM recipe WHERE author_id = :user_id ORDER BY id',
            $parameters,
        );
        if ([] === $recipes) {
            return [];
        }

        $localizations = $this->groupBy($this->connection->fetchAllAssociative(
            'SELECT l.recipe_id::text AS recipe_id, l.version_id::text AS version_id, l.locale, l.slug, l.title, l.description,
                    l.ingredient_text, l.step_text, l.is_published, l.published_at, l.modified_at
             FROM recipe_localization l INNER JOIN recipe r ON r.id = l.recipe_id
             WHERE r.author_id = :user_id ORDER BY l.recipe_id, l.locale, l.version_id',
            $parameters,
        ), 'recipe_id');
        $slugs = $this->groupBy($this->connection->fetchAllAssociative(
            'SELECT s.recipe_id::text AS recipe_id, s.locale, s.slug, s.is_current, s.is_public, s.created_at
             FROM recipe_localized_slug s INNER JOIN recipe r ON r.id = s.recipe_id
             WHERE r.author_id = :user_id ORDER BY s.recipe_id, s.locale, s.created_at',
            $parameters,
        ), 'recipe_id');

        foreach ($recipes as &$recipe) {
            $id = ReadRow::string($recipe, 'id');
            $recipe['localizations'] = $localizations[$id] ?? [];
            $recipe['slug_history'] = $slugs[$id] ?? [];
        }

        return $recipes;
    }

    /** @return list<array<string, mixed>> */
    private function collections(string $userId): array
    {
        $parameters = ['user_id' => $userId];
        $collections = $this->connection->fetchAllAssociative(
            'SELECT id::text AS id, name, created_at FROM recipe_collection WHERE user_id = :user_id ORDER BY created_at',
            $parameters,
        );
        if ([] === $collections) {
            return [];
        }

        $items = $this->groupBy($this->connection->fetchAllAssociative(
            'SELECT i.collection_id::text AS collection_id, i.recipe_id::text AS recipe_id, i.created_at
             FROM recipe_collection_item i INNER JOIN recipe_collection c ON c.id = i.collection_id
             WHERE c.user_id = :user_id ORDER BY i.collection_id, i.created_at',
            $parameters,
        ), 'collection_id', true);

        foreach ($collections as &$collection) {
            $collection['items'] = $items[ReadRow::string($collection, 'id')] ?? [];
        }

        return $collections;
    }

    /** @return list<array<string, mixed>> */
    private function media(string $userId): array
    {
        $media = $this->connection->fetchAllAssociative(
            'SELECT id::text AS id, original_path, mime_type, width, height, byte_size, status, variants, created_at, updated_at
             FROM media_asset WHERE uploader_id = :user_id ORDER BY created_at',
            ['user_id' => $userId],
        );
        foreach ($media as &$asset) {
            $variants = json_decode(ReadRow::string($asset, 'variants'), true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($variants)) {
                throw new UnexpectedValueException('Invalid exported media variants.');
            }
            $asset['variants'] = $variants;
        }

        return $media;
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return array<string, list<array<string, mixed>>>
     */
    private function groupBy(array $rows, string $key, bool $omitKey = false): array
    {
        $groups = [];
        foreach ($rows as $row) {
            $id = ReadRow::string($row, $key);
            if ($omitKey) {
                unset($row[$key]);
            }
            $groups[$id][] = $row;
        }

        return $groups;
    }

}
