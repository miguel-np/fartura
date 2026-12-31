<?php

declare(strict_types=1);

namespace App\Review\Application\Query;

interface RecipeReviewReadRepository
{
    /** @return list<array{id: string, rating: ?int, body: ?string, status: string, is_public: bool, created_at: string}> */
    public function findForReviewer(string $userId, string $recipeId): array;

    /** @return list<array{id: string, recipe_id: string, slug: string, title: string, content_locale: string, rating: ?int, body: ?string, status: string, is_public: bool, created_at: string}> */
    public function listForReviewer(string $userId, string $locale): array;

    /** @return array{count: int, average: ?float} */
    public function summary(string $recipeId): array;

    /** @return list<array{id: string, rating: ?int, body: ?string, created_at: string, author_name: ?string}> */
    public function findPublic(string $recipeId): array;
}
