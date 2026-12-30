<?php

declare(strict_types=1);

namespace App\Recipe\Domain\Repository;

use App\Recipe\Domain\Model\Recipe;
use App\Recipe\Domain\Model\RecipeId;
use App\Recipe\Domain\Model\RecipeLocalization;

interface RecipeRepository
{
    public function save(Recipe $recipe): void;

    /**
     * Persist a new version only if the stored latest version is the expected one.
     * If a publication locale is provided, saving and publication must commit together.
     */
    public function saveNewVersion(Recipe $recipe, int $expectedLatestVersion, ?string $publishLocale = null): void;

    /** Save the localization of the current stored version and optionally publish it atomically. */
    public function saveTranslation(Recipe $recipe, RecipeLocalization $translation, bool $publishImmediately = false): void;

    public function publish(Recipe $recipe, int $versionNumber, string $locale): void;

    /** Change only the optional cover of an active recipe owned by the author. */
    public function updateCoverMedia(RecipeId $id, string $authorId, ?string $mediaAssetId): bool;

    public function softDelete(RecipeId $id, string $authorId): bool;

    public function get(RecipeId $id): ?Recipe;

    public function findPublishedBySlug(string $slug): ?Recipe;

    /** Whether the slug is already reserved by a recipe or its Spanish URL history. */
    public function slugExists(string $slug): bool;

    /** @return list<Recipe> */
    public function findPublished(): array;

    /** @return list<Recipe> */
    public function findByAuthor(string $authorId): array;

    /** @return list<string> */
    public function findPublishedSlugs(int $limit = 50000, int $offset = 0): array;
}
