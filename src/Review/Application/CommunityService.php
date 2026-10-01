<?php

declare(strict_types=1);

namespace App\Review\Application;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Uid\Uuid;

final class CommunityService
{
    public function __construct(
        private readonly Connection $connection,
    ) {}

    public function toggleFavorite(string $userEmail, string $recipeId): bool
    {
        $userId = $this->userId($userEmail);
        $inserted = $this->connection->executeStatement(
            'INSERT INTO recipe_favorite (user_id, recipe_id, created_at)
             VALUES (:user, :recipe, CURRENT_TIMESTAMP)
             ON CONFLICT (user_id, recipe_id) DO NOTHING',
            ['user' => $userId, 'recipe' => $recipeId],
        );

        if (1 === $inserted) {
            return true;
        }

        $this->connection->delete('recipe_favorite', [
            'user_id' => $userId,
            'recipe_id' => $recipeId,
        ]);

        return false;
    }

    public function createCollection(string $userEmail, string $name): string
    {
        $id = Uuid::v7()->toRfc4122();
        $this->connection->insert('recipe_collection', [
            'id' => $id,
            'user_id' => $this->userId($userEmail),
            'name' => trim($name),
            'created_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);

        return $id;
    }

    public function addReview(string $userEmail, string $recipeId, int $rating, ?string $body): string
    {
        if ($rating < 1 || $rating > 5) {
            throw new InvalidArgumentException('Rating must be between 1 and 5.');
        }

        $id = Uuid::v7()->toRfc4122();
        $this->connection->insert('recipe_review', [
            'id' => $id,
            'user_id' => $this->userId($userEmail),
            'recipe_id' => $recipeId,
            'rating' => $rating,
            'body' => null === $body ? null : trim($body),
            'status' => 'pending',
            'created_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);

        return $id;
    }


    /**
     * @return list<array{id: string, rating: int, body: ?string, status: string, created_at: string}>
     */
    public function myReviewsForRecipe(string $userEmail, string $recipeId): array
    {
        /** @var list<array{id: string, rating: int, body: ?string, status: string, created_at: string}> */
        return $this->connection->fetchAllAssociative(
            'SELECT rv.id, rv.rating, rv.body, rv.status, rv.created_at
             FROM recipe_review rv
             WHERE rv.user_id = :user AND rv.recipe_id = :recipe
             ORDER BY rv.created_at DESC',
            ['user' => $this->userId($userEmail), 'recipe' => $recipeId],
        );
    }

    public function updateReview(string $userEmail, string $reviewId, string $recipeId, int $rating, ?string $body): void
    {
        if ($rating < 1 || $rating > 5) {
            throw new InvalidArgumentException('Rating must be between 1 and 5.');
        }

        $updated = $this->connection->executeStatement(
            "UPDATE recipe_review
             SET rating = :rating, body = :body, status = 'pending'
             WHERE id = :id AND recipe_id = :recipe AND user_id = :user",
            [
                'rating' => $rating,
                'body' => null === $body ? null : trim($body),
                'id' => $reviewId,
                'recipe' => $recipeId,
                'user' => $this->userId($userEmail),
            ],
        );

        if (1 !== $updated) {
            throw new InvalidArgumentException('Review not found or not owned by the current user.');
        }
    }

    public function deleteReview(string $userEmail, string $reviewId, string $recipeId): void
    {
        $deleted = $this->connection->executeStatement(
            'DELETE FROM recipe_review WHERE id = :id AND recipe_id = :recipe AND user_id = :user',
            [
                'id' => $reviewId,
                'recipe' => $recipeId,
                'user' => $this->userId($userEmail),
            ],
        );

        if (1 !== $deleted) {
            throw new InvalidArgumentException('Review not found or not owned by the current user.');
        }
    }

    public function moderateReview(string $reviewId, string $status): void
    {
        if (!in_array($status, ['approved', 'rejected'], true)) {
            throw new InvalidArgumentException('Unsupported moderation status.');
        }

        $this->connection->update('recipe_review', ['status' => $status], ['id' => $reviewId]);
    }

    public function isFavorite(string $userEmail, string $recipeId): bool
    {
        return (bool) $this->connection->fetchOne(
            'SELECT 1 FROM recipe_favorite WHERE user_id = :user AND recipe_id = :recipe',
            ['user' => $this->userId($userEmail), 'recipe' => $recipeId],
        );
    }

    /** @return list<array{recipe_id: string, slug: string, title: string}> */
    public function listFavoriteRecipes(string $userEmail): array
    {
        /** @var list<array{recipe_id: string, slug: string, title: string}> */
        return $this->connection->fetchAllAssociative(
            "SELECT f.recipe_id, r.slug, v.title
             FROM recipe_favorite f
             INNER JOIN recipe r ON r.id = f.recipe_id
             INNER JOIN recipe_version v ON v.recipe_id = r.id AND v.status = 'published'
             WHERE f.user_id = :user
             ORDER BY f.created_at DESC",
            ['user' => $this->userId($userEmail)],
        );
    }

    /** @return list<array{id: string, name: string, created_at: string}> */
    public function listCollections(string $userEmail): array
    {
        /** @var list<array{id: string, name: string, created_at: string}> */
        return $this->connection->fetchAllAssociative(
            'SELECT id, name, created_at
             FROM recipe_collection
             WHERE user_id = :user
             ORDER BY created_at DESC',
            ['user' => $this->userId($userEmail)],
        );
    }

    /** @return list<array{rating: int, body: ?string, created_at: string}> */
    public function approvedReviewsForRecipe(string $recipeId): array
    {
        /** @var list<array{rating: int, body: ?string, created_at: string}> */
        return $this->connection->fetchAllAssociative(
            "SELECT rating, body, created_at
             FROM recipe_review
             WHERE recipe_id = :recipe AND status = 'approved'
             ORDER BY created_at DESC
             LIMIT 50",
            ['recipe' => $recipeId],
        );
    }

    /** @return list<array{id: string, rating: int, body: ?string, created_at: string, author_email: string, slug: ?string, title: ?string}> */
    public function pendingReviews(): array
    {
        /** @var list<array{id: string, rating: int, body: ?string, created_at: string, author_email: string, slug: ?string, title: ?string}> */
        return $this->connection->fetchAllAssociative(
            "SELECT rv.id, rv.rating, rv.body, rv.created_at, u.email AS author_email, r.slug, v.title
             FROM recipe_review rv
             INNER JOIN app_user u ON u.id = rv.user_id
             LEFT JOIN recipe r ON r.id = rv.recipe_id
             LEFT JOIN recipe_version v ON v.recipe_id = r.id AND v.status = 'published'
             WHERE rv.status = 'pending'
             ORDER BY rv.created_at ASC
             LIMIT 100",
        );
    }

    private function userId(string $email): string
    {
        $id = $this->connection->fetchOne('SELECT id FROM app_user WHERE email = :email', ['email' => $email]);
        if (!is_string($id) || '' === $id) {
            throw new RuntimeException('Authenticated user record was not found.');
        }

        return $id;
    }
}
