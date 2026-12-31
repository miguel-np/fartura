<?php

declare(strict_types=1);

namespace App\Review\Infrastructure\Persistence\Doctrine;

use App\Review\Application\Port\PublicRecipeInteractionWrites;
use App\Shared\Infrastructure\Persistence\Doctrine\PublicRecipeReadRelation;
use Doctrine\DBAL\Connection;

final readonly class DoctrinePublicRecipeInteractionWrites implements PublicRecipeInteractionWrites
{
    // Check recipe availability within the INSERT itself, using the same public
    // relation as reads. A stale form cannot insert against an already hidden recipe.
    private const string AVAILABLE = 'EXISTS (SELECT 1 ' . PublicRecipeReadRelation::FROM . ' WHERE ' . PublicRecipeReadRelation::VISIBLE . ' AND r.id = :recipe)';

    public function __construct(private Connection $connection) {}

    public function insertFavorite(string $userId, string $recipeId): bool
    {
        return 1 === $this->connection->executeStatement(
            'INSERT INTO recipe_favorite (user_id, recipe_id, created_at)
             SELECT :user, :recipe, CURRENT_TIMESTAMP WHERE ' . self::AVAILABLE . '
             ON CONFLICT (user_id, recipe_id) DO NOTHING',
            ['user' => $userId, 'recipe' => $recipeId],
        );
    }

    public function insertCollectionItem(string $userId, string $collectionId, string $recipeId): bool
    {
        return 1 === $this->connection->executeStatement(
            'INSERT INTO recipe_collection_item (collection_id, recipe_id, created_at)
             SELECT :collection, :recipe, CURRENT_TIMESTAMP
             FROM recipe_collection
             WHERE id = :collection AND user_id = :user AND ' . self::AVAILABLE . '
             ON CONFLICT (collection_id, recipe_id) DO NOTHING',
            ['user' => $userId, 'collection' => $collectionId, 'recipe' => $recipeId],
        );
    }

    public function insertReview(string $id, string $userId, string $recipeId, ?int $rating, string $body): bool
    {
        return 1 === $this->connection->executeStatement(
            "INSERT INTO recipe_review (id, user_id, recipe_id, rating, body, status, created_at)
             SELECT :id, :user, :recipe, :rating, :body, 'published', CURRENT_TIMESTAMP
             WHERE " . self::AVAILABLE . ' AND EXISTS (SELECT 1 FROM recipe WHERE id = :recipe AND comments_enabled = TRUE)',
            ['id' => $id, 'user' => $userId, 'recipe' => $recipeId, 'rating' => $rating, 'body' => $body],
        );
    }
}
