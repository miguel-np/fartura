<?php

declare(strict_types=1);

namespace App\Review\Application;

use App\Review\Application\Port\PublicRecipeInteractionWrites;
use App\Review\Application\Query\CollectionReadRepository;
use App\Review\Application\Query\FavoriteRecipeReadRepository;
use App\Review\Application\Query\RecipeReviewReadRepository;
use App\Shared\Security\ActiveAccountIdentity;
use App\Shared\Security\PublicRecipeReadAccess;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use Symfony\Component\Uid\Uuid;

final class CommunityService
{
    public function __construct(
        private readonly Connection $connection,
        private readonly CollectionReadRepository $collectionReads,
        private readonly FavoriteRecipeReadRepository $favoriteReads,
        private readonly RecipeReviewReadRepository $reviewReads,
        private readonly ActiveAccountIdentity $accounts,
        private readonly PublicRecipeReadAccess $recipeReadAccess,
        private readonly PublicRecipeInteractionWrites $interactionWrites,
    ) {}

    public function isFavorite(string $actorId, string $recipeId): bool
    {
        return false !== $this->connection->fetchOne(
            'SELECT 1 FROM recipe_favorite WHERE user_id = :user AND recipe_id = :recipe',
            ['user' => $this->accounts->requireActive($actorId), 'recipe' => $recipeId],
        );
    }

    public function toggleFavorite(string $actorId, string $recipeId): bool
    {
        $userId = $this->accounts->requireActive($actorId);
        if (!Uuid::isValid($recipeId)) {
            throw new UnavailableRecipeInteraction();
        }
        if ($this->interactionWrites->insertFavorite($userId, $recipeId)) {
            return true;
        }

        // Existing personal data remains removable even if the recipe is no longer available.
        $deleted = $this->connection->delete('recipe_favorite', [
            'user_id' => $userId,
            'recipe_id' => $recipeId,
        ]);
        if (1 !== $deleted && !$this->recipeReadAccess->canRead($recipeId)) {
            throw new UnavailableRecipeInteraction();
        }

        return false;
    }

    public function createCollection(string $actorId, string $name): string
    {
        $name = trim($name);
        if ('' === $name || mb_strlen($name) > 120) {
            throw new InvalidArgumentException('Collection name is invalid.');
        }

        $id = Uuid::v7()->toRfc4122();
        $this->connection->insert('recipe_collection', [
            'id' => $id,
            'user_id' => $this->accounts->requireActive($actorId),
            'name' => $name,
            'created_at' => (new DateTimeImmutable())->format('Y-m-d H:i:s'),
        ]);

        return $id;
    }

    public function addRecipeToCollection(string $actorId, string $collectionId, string $recipeId): void
    {
        if (!Uuid::isValid($collectionId)) {
            throw new InvalidArgumentException('Collection not found or not owned by the current user.');
        }
        if (!Uuid::isValid($recipeId)) {
            throw new UnavailableRecipeInteraction();
        }
        $userId = $this->accounts->requireActive($actorId);
        if (!$this->interactionWrites->insertCollectionItem($userId, $collectionId, $recipeId)) {
            $exists = $this->connection->fetchOne(
                'SELECT 1 FROM recipe_collection WHERE id = :collection AND user_id = :user',
                ['collection' => $collectionId, 'user' => $userId],
            );
            if (false === $exists) {
                throw new InvalidArgumentException('Collection not found or not owned by the current user.');
            }
            if (!$this->recipeReadAccess->canRead($recipeId)) {
                throw new UnavailableRecipeInteraction();
            }
        }
    }

    public function removeRecipeFromCollection(string $actorId, string $collectionId, string $recipeId): void
    {
        $deleted = $this->connection->executeStatement(
            'DELETE FROM recipe_collection_item
             WHERE collection_id = :collection
               AND recipe_id = :recipe
               AND EXISTS (
                   SELECT 1 FROM recipe_collection
                   WHERE id = :collection AND user_id = :user
               )',
            [
                'collection' => $collectionId,
                'recipe' => $recipeId,
                'user' => $this->accounts->requireActive($actorId),
            ],
        );

        if (1 !== $deleted) {
            throw new InvalidArgumentException('Collection item not found or collection not owned by the current user.');
        }
    }

    public function addReview(string $actorId, string $recipeId, int $rating, ?string $body): string
    {
        if ($rating < 1 || $rating > 5) {
            throw new InvalidArgumentException('Rating must be between 1 and 5.');
        }

        $body = trim((string) $body);
        if ('' === $body) {
            throw new InvalidArgumentException('Review body is required.');
        }
        if (mb_strlen($body) > 5000) {
            throw new InvalidArgumentException('Review body exceeds 5000 characters.');
        }

        if (!Uuid::isValid($recipeId)) {
            throw new UnavailableRecipeInteraction();
        }
        $id = Uuid::v7()->toRfc4122();
        if (!$this->interactionWrites->insertReview($id, $this->accounts->requireActive($actorId), $recipeId, $rating, $body)) {
            throw new UnavailableRecipeInteraction();
        }

        return $id;
    }

    /** @return list<array{id: string, rating: int, body: ?string, status: string, is_public: bool, created_at: string}> */
    public function myReviewsForRecipe(string $actorId, string $recipeId): array
    {
        return $this->reviewReads->findForReviewer($this->accounts->requireActive($actorId), $recipeId);
    }

    /** @return list<array{id: string, recipe_id: string, slug: string, title: string, content_locale: string, rating: int, body: ?string, status: string, is_public: bool, created_at: string}> */
    public function listUserReviews(string $actorId, string $locale): array
    {
        return $this->reviewReads->listForReviewer($this->accounts->requireActive($actorId), $locale);
    }

    public function updateReview(string $actorId, string $reviewId, string $recipeId, int $rating, ?string $body): void
    {
        if ($rating < 1 || $rating > 5) {
            throw new InvalidArgumentException('Rating must be between 1 and 5.');
        }

        $body = trim((string) $body);
        if ('' === $body) {
            throw new InvalidArgumentException('Review body is required.');
        }
        if (mb_strlen($body) > 5000) {
            throw new InvalidArgumentException('Review body exceeds 5000 characters.');
        }

        $updated = $this->connection->executeStatement(
            "UPDATE recipe_review
             SET rating = :rating,
                 body = :body,
                 status = CASE WHEN status = 'rejected' THEN 'rejected' ELSE 'published' END
             WHERE id = :id AND recipe_id = :recipe AND user_id = :user",
            [
                'rating' => $rating,
                'body' => $body,
                'id' => $reviewId,
                'recipe' => $recipeId,
                'user' => $this->accounts->requireActive($actorId),
            ],
        );

        if (1 !== $updated) {
            throw new InvalidArgumentException('Review not found or not owned by the current user.');
        }
    }

    public function deleteReview(string $actorId, string $reviewId, string $recipeId): void
    {
        $deleted = $this->connection->executeStatement(
            'DELETE FROM recipe_review WHERE id = :id AND recipe_id = :recipe AND user_id = :user',
            [
                'id' => $reviewId,
                'recipe' => $recipeId,
                'user' => $this->accounts->requireActive($actorId),
            ],
        );

        if (1 !== $deleted) {
            throw new InvalidArgumentException('Review not found or not owned by the current user.');
        }
    }

    public function isRecipeOwner(string $actorId, string $recipeId): bool
    {
        return false !== $this->connection->fetchOne(
            'SELECT 1 FROM recipe WHERE id = :recipe AND author_id = :owner',
            ['recipe' => $recipeId, 'owner' => $this->accounts->requireActive($actorId)],
        );
    }

    public function rejectReviewAsRecipeOwner(string $actorId, string $recipeId, string $reviewId): void
    {
        $updated = $this->connection->executeStatement(
            "UPDATE recipe_review rv
             SET status = 'rejected'
             WHERE rv.id = :review
               AND rv.recipe_id = :recipe
               AND rv.status IN ('published', 'approved')
               AND EXISTS (
                   SELECT 1
                   FROM recipe r
                   WHERE r.id = rv.recipe_id
                     AND r.author_id = :owner
               )",
            [
                'review' => $reviewId,
                'recipe' => $recipeId,
                'owner' => $this->accounts->requireActive($actorId),
            ],
        );

        if (1 !== $updated) {
            throw new InvalidArgumentException('Review not found or current user is not the recipe owner.');
        }
    }

    /** @return array{count: int, average: ?float} */
    public function reviewSummary(string $recipeId): array
    {
        return $this->reviewReads->summary($recipeId);
    }

    /** @return list<array{id: string, rating: int, body: ?string, created_at: string, author_name: ?string}> */
    public function approvedReviewsForRecipe(string $recipeId): array
    {
        return $this->reviewReads->findPublic($recipeId);
    }

    /** @return list<array{id: string, name: string, created_at: string, item_count: int}> */
    public function listCollections(string $actorId): array
    {
        return $this->collectionReads->listForOwner($this->accounts->requireActive($actorId));
    }

    /** @return array{id: string, name: string, created_at: string, items: list<array{recipe_id: string, slug: string, title: string, content_locale: string}>}|null */
    public function getCollectionForUser(string $actorId, string $collectionId, string $locale): ?array
    {
        return $this->collectionReads->findForOwner($this->accounts->requireActive($actorId), $collectionId, $locale);
    }

    /** @return list<array{id: string, name: string, created_at: string, item_count: int}> */
    public function listCollectionsForRecipeManager(string $actorId): array
    {
        return $this->listCollections($actorId);
    }

    /** @return list<array{recipe_id: string, slug: string, title: string, content_locale: string}> */
    public function listFavoriteRecipes(string $actorId, string $locale, string $query = ''): array
    {
        return $this->favoriteReads->listForOwner($this->accounts->requireActive($actorId), $locale, $query);
    }

}
