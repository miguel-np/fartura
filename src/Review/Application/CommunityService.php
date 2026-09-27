<?php

declare(strict_types=1);

namespace App\Review\Application;

use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

final class CommunityService
{
    public function __construct(
        private readonly Connection $connection,
    ) {}

    public function toggleFavorite(string $userEmail, string $recipeId): bool
    {
        $userId = $this->userId($userEmail);
        $exists = $this->connection->fetchOne(
            'SELECT 1 FROM recipe_favorite WHERE user_id = :user AND recipe_id = :recipe',
            ['user' => $userId, 'recipe' => $recipeId],
        );

        if (false !== $exists) {
            $this->connection->delete('recipe_favorite', ['user_id' => $userId, 'recipe_id' => $recipeId]);

            return false;
        }

        $this->connection->insert('recipe_favorite', [
            'user_id' => $userId,
            'recipe_id' => $recipeId,
            'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);

        return true;
    }

    public function createCollection(string $userEmail, string $name): string
    {
        $id = Uuid::v7()->toRfc4122();
        $this->connection->insert('recipe_collection', [
            'id' => $id,
            'user_id' => $this->userId($userEmail),
            'name' => trim($name),
            'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);

        return $id;
    }

    public function addReview(string $userEmail, string $recipeId, int $rating, ?string $body): string
    {
        if ($rating < 1 || $rating > 5) {
            throw new \InvalidArgumentException('Rating must be between 1 and 5.');
        }

        $id = Uuid::v7()->toRfc4122();
        $this->connection->insert('recipe_review', [
            'id' => $id,
            'user_id' => $this->userId($userEmail),
            'recipe_id' => $recipeId,
            'rating' => $rating,
            'body' => null === $body ? null : trim($body),
            'status' => 'pending',
            'created_at' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);

        return $id;
    }

    public function moderateReview(string $reviewId, string $status): void
    {
        if (!in_array($status, ['approved', 'rejected'], true)) {
            throw new \InvalidArgumentException('Unsupported moderation status.');
        }

        $this->connection->update('recipe_review', ['status' => $status], ['id' => $reviewId]);
    }

    private function userId(string $email): string
    {
        $id = $this->connection->fetchOne('SELECT id FROM app_user WHERE email = :email', ['email' => $email]);
        if (!is_string($id) || '' === $id) {
            throw new \RuntimeException('Authenticated user record was not found.');
        }

        return $id;
    }
}
