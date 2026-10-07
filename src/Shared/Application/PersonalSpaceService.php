<?php

declare(strict_types=1);

namespace App\Shared\Application;

use Doctrine\DBAL\Connection;
use RuntimeException;

final class PersonalSpaceService
{
    public function __construct(
        private readonly Connection $connection,
    ) {}

    /** @return array{favorites: int, collections: int, reviews: int, recipes: int} */
    public function summary(string $userEmail): array
    {
        $userId = $this->connection->fetchOne(
            'SELECT id FROM app_user WHERE email = :email',
            ['email' => $userEmail],
        );

        if (!is_string($userId) || '' === $userId) {
            throw new RuntimeException('Authenticated user record was not found.');
        }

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
                'SELECT COUNT(*) FROM recipe_review WHERE user_id = :user',
                ['user' => $userId],
            ),
            'recipes' => (int) $this->connection->fetchOne(
                'SELECT COUNT(*) FROM recipe WHERE author_id = :user',
                ['user' => $userId],
            ),
        ];
    }
}
