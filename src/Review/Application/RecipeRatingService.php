<?php

declare(strict_types=1);

namespace App\Review\Application;

use App\Review\Application\Port\RecipeRatingRepository;
use App\Shared\Security\AccountActivityLock;
use App\Shared\Security\ActiveAccountIdentity;
use InvalidArgumentException;
use Symfony\Component\Uid\Uuid;

final readonly class RecipeRatingService
{
    public function __construct(
        private RecipeRatingRepository $ratings,
        private ActiveAccountIdentity $accounts,
        private AccountActivityLock $activityLock,
    ) {}

    public function save(string $actorId, string $recipeId, int $rating): void
    {
        if ($rating < 1 || $rating > 5) {
            throw new InvalidArgumentException('Rating must be between 1 and 5.');
        }
        if (!Uuid::isValid($recipeId)) {
            throw new UnavailableRecipeInteraction();
        }
        $userId = $this->accounts->requireActive($actorId);
        if (true !== $this->activityLock->whileActive($userId, fn(): bool => $this->ratings->save($userId, $recipeId, $rating))) {
            throw new UnavailableRecipeInteraction();
        }
    }

    public function find(string $actorId, string $recipeId): ?int
    {
        return $this->ratings->find($this->accounts->requireActive($actorId), $recipeId);
    }
}
