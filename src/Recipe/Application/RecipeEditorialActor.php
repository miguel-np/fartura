<?php

declare(strict_types=1);

namespace App\Recipe\Application;

use App\Recipe\Domain\Model\Recipe;
use InvalidArgumentException;

/** Capability resolved by the authenticated entry point, independent of HTTP. */
final readonly class RecipeEditorialActor
{
    public function __construct(public string $userId, private bool $canManageCatalogue)
    {
        if ('' === trim($userId)) {
            throw new InvalidArgumentException('Editorial actor id is required.');
        }
    }

    public function canManage(Recipe $recipe): bool
    {
        return $this->canManageCatalogue || $recipe->authorId() === $this->userId;
    }

    public function assertMayManage(Recipe $recipe): void
    {
        if (!$this->canManage($recipe)) {
            throw new RecipeEditorialAccessDenied('The actor cannot manage this recipe.');
        }
    }
}
