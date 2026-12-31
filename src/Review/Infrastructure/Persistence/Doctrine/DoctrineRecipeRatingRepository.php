<?php

declare(strict_types=1);

namespace App\Review\Infrastructure\Persistence\Doctrine;

use App\Review\Application\Port\RecipeRatingRepository;
use App\Shared\Infrastructure\Persistence\Doctrine\PublicRecipeReadRelation;
use App\Shared\Infrastructure\Persistence\Doctrine\ReadRow;
use Doctrine\DBAL\Connection;

final readonly class DoctrineRecipeRatingRepository implements RecipeRatingRepository
{
    public function __construct(private Connection $connection) {}

    public function save(string $userId, string $recipeId, int $rating): bool
    {
        $available = 'EXISTS (SELECT 1 ' . PublicRecipeReadRelation::FROM . ' WHERE ' . PublicRecipeReadRelation::VISIBLE . ' AND r.id = :recipe)';

        return 1 === $this->connection->executeStatement(
            'INSERT INTO recipe_rating (user_id, recipe_id, rating, created_at, updated_at)
             SELECT :user, :recipe, :rating, CURRENT_TIMESTAMP, CURRENT_TIMESTAMP WHERE ' . $available . '
             ON CONFLICT (user_id, recipe_id) DO UPDATE SET rating = EXCLUDED.rating, updated_at = EXCLUDED.updated_at',
            ['user' => $userId, 'recipe' => $recipeId, 'rating' => $rating],
        );
    }

    public function find(string $userId, string $recipeId): ?int
    {
        $result = $this->connection->fetchAssociative(
            'SELECT rating FROM recipe_rating WHERE user_id = :user AND recipe_id = :recipe',
            ['user' => $userId, 'recipe' => $recipeId],
        );

        return false === $result ? null : ReadRow::integer($result, 'rating', 1);
    }
}
