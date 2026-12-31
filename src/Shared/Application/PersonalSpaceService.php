<?php

declare(strict_types=1);

namespace App\Shared\Application;

use App\Shared\Security\ActiveAccountIdentity;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

final class PersonalSpaceService
{
    public function __construct(
        private readonly Connection $connection,
        private readonly ActiveAccountIdentity $accounts,
    ) {}

    /** @return array{favorites: int, collections: int, reviews: int, recipes: int} */
    public function summary(string $actorId): array
    {
        $userId = $this->accounts->requireActive($actorId);

        return [
            'favorites' => (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM recipe_favorite WHERE user_id = :user',
                ['user' => $userId],
            ),
            'collections' => (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM recipe_collection WHERE user_id = :user',
                ['user' => $userId],
            ),
            'reviews' => (int) $this->connection->fetchOne(
                "SELECT COUNT(*) FROM recipe_review WHERE user_id = :user AND body ~ '[^[:space:]]'",
                ['user' => $userId],
            ),
            'recipes' => (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM recipe WHERE author_id = :user',
                ['user' => $userId],
            ),
        ];
    }
    /**
     * @param list<string> $recipeIds
     *
     * @return list<string>
     */
    public function favoriteRecipeIds(string $actorId, array $recipeIds): array
    {
        if ([] === $recipeIds) {
            return [];
        }

        $userId = $this->accounts->requireActive($actorId);

        $rows = $this->connection->fetchAllAssociative(
            'SELECT recipe_id FROM recipe_favorite WHERE user_id = :user AND recipe_id IN (:ids)',
            ['user' => $userId, 'ids' => $recipeIds],
            ['ids' => ArrayParameterType::STRING],
        );

        return array_map(
            static fn(array $row): string => (string) $row['recipe_id'],
            $rows,
        );
    }

}
